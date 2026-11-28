<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * System-wide outbound SMS switches, managed from
 * Software Admin → System Settings → SMS.
 *
 * Each category maps to a real send path: the code that sends checks
 * `enabled()` before handing the message to Twilio, and every send is
 * blocked while the whole outbound service is disabled (enforced
 * centrally in TwilioService::sendMessage).
 *
 * Phone verification codes are deliberately in no category, so they can
 * never be switched off from this page — only by disabling the whole
 * SMS service from the Danger Zone.
 *
 * The switches are saved on the admin node only. A client node sends its
 * gyms' texts through the platform's Twilio account too, so it keeps a copy
 * of them from the admin node (platformSnapshot / applyPlatformSnapshot).
 * The copy comes with the Twilio account that every send already fetches,
 * and a read asks again when the copy is more than a minute old.
 *
 * So on a client node a change can take up to a minute to apply. The Danger
 * Zone switch is the exception: TwilioService::sendMessage checks it again
 * after fetching the account, so it stops the very next text. Member
 * Messages and Unicode are checked before that fetch and can lag by up to a
 * minute. When the admin node cannot be reached, the node does not ask again
 * for a minute either (TwilioConfigService notes the attempt), so an inbound
 * text from Twilio waits on one slow request, not two.
 */
class SmsNotificationSettingsService
{
    public const SETTING_PREFIX = 'sms.notifications.';

    public const OUTBOUND_DISABLED_KEY = 'sms.outbound.disabled';

    /**
     * Set while a client node's copy of the admin's SMS settings is recent.
     */
    public const REFRESHED_MARKER_KEY = 'sms.platform_settings.refreshed';

    public const REFRESH_SECONDS = 60;

    /**
     * How long a client node waits for the admin node when it only wants
     * fresh SMS settings. Kept short: an inbound text from Twilio waits on it.
     */
    private const REFRESH_TIMEOUT_SECONDS = 5;

    /**
     * @var array<string, array{label: string, description: string, default: bool}>
     */
    public const CATEGORIES = [
        'member_messages' => [
            'label' => 'Member Messages',
            'description' => 'Let gym staff send SMS to members from conversations',
            'default' => true,
        ],
        'platform_broadcasts' => [
            'label' => 'Platform Broadcasts',
            'description' => 'Let software admins send Reach SMS to gym owners and staff',
            'default' => true,
        ],
    ];

    public function enabled(string $category): bool
    {
        $meta = self::CATEGORIES[$category] ?? null;
        if ($meta === null) {
            return true;
        }

        $this->refreshFromAdminNode();

        try {
            return filter_var(
                Setting::get(self::SETTING_PREFIX.$category, $meta['default']),
                FILTER_VALIDATE_BOOLEAN
            );
        } catch (\Throwable) {
            return $meta['default'];
        }
    }

    public function setEnabled(string $category, bool $enabled): void
    {
        if (! isset(self::CATEGORIES[$category])) {
            throw new \InvalidArgumentException("Unknown SMS notification category {$category}.");
        }

        Setting::set(self::SETTING_PREFIX.$category, $enabled, 'boolean');
    }

    public function outboundDisabled(): bool
    {
        $this->refreshFromAdminNode();

        try {
            return filter_var(Setting::get(self::OUTBOUND_DISABLED_KEY, false), FILTER_VALIDATE_BOOLEAN);
        } catch (\Throwable) {
            return false;
        }
    }

    public function setOutboundDisabled(bool $disabled): void
    {
        Setting::set(self::OUTBOUND_DISABLED_KEY, $disabled, 'boolean');
    }

    /**
     * Every setting a client node copies from the admin node: the Danger
     * Zone switch, the categories above and the message rules in
     * SmsSendingPolicyService (opt-out and opt-in words, quiet hours,
     * Unicode).
     *
     * @return list<string>
     */
    public static function platformSettingKeys(): array
    {
        $keys = [self::OUTBOUND_DISABLED_KEY];
        foreach (array_keys(self::CATEGORIES) as $category) {
            $keys[] = self::SETTING_PREFIX.$category;
        }

        return array_merge($keys, [
            SmsSendingPolicyService::OPT_OUT_KEYWORDS_KEY,
            SmsSendingPolicyService::OPT_IN_KEYWORD_KEY,
            SmsSendingPolicyService::QUIET_HOURS_ENABLED_KEY,
            SmsSendingPolicyService::QUIET_HOURS_FROM_KEY,
            SmsSendingPolicyService::QUIET_HOURS_TO_KEY,
            SmsSendingPolicyService::UNICODE_ENABLED_KEY,
        ]);
    }

    /**
     * The admin node's SMS settings as stored, for client nodes. A key with
     * no saved row is sent as null, so the client drops its copy and uses
     * the same default the admin node does.
     *
     * @return array<string, array{value: string, type: string}|null>
     */
    public function platformSnapshot(): array
    {
        $rows = Setting::query()
            ->whereIn('key', self::platformSettingKeys())
            ->get(['key', 'value', 'type'])
            ->keyBy('key');

        $snapshot = [];
        foreach (self::platformSettingKeys() as $key) {
            $row = $rows->get($key);
            $snapshot[$key] = $row === null ? null : [
                'value' => (string) $row->value,
                'type' => (string) $row->type === 'boolean' ? 'boolean' : 'string',
            ];
        }

        return $snapshot;
    }

    /**
     * Save the admin node's SMS settings on this client node. Only the keys
     * in platformSettingKeys() are written, and only when they changed.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function applyPlatformSnapshot(array $snapshot): void
    {
        if ($this->isAdminNode()) {
            return;
        }

        $keys = self::platformSettingKeys();
        $local = Setting::query()->whereIn('key', $keys)->get(['key', 'value', 'type'])->keyBy('key');

        foreach ($keys as $key) {
            // An admin node running older code may not send every key. Keep
            // what this node has rather than drop a switch it never sent.
            if (! array_key_exists($key, $snapshot)) {
                continue;
            }

            $incoming = $snapshot[$key];
            $row = $local->get($key);

            if ($incoming === null) {
                if ($row !== null) {
                    Setting::forget($key);
                }

                continue;
            }

            if (! is_array($incoming) || ! array_key_exists('value', $incoming)) {
                continue;
            }

            $type = ($incoming['type'] ?? 'string') === 'boolean' ? 'boolean' : 'string';
            $value = $type === 'boolean'
                ? (filter_var($incoming['value'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0')
                : mb_substr((string) $incoming['value'], 0, 1000);

            if ($row !== null && (string) $row->value === $value && (string) $row->type === $type) {
                continue;
            }

            Setting::set($key, $type === 'boolean' ? $value === '1' : $value, $type);
        }

        try {
            Cache::put(self::REFRESHED_MARKER_KEY, true, self::REFRESH_SECONDS);
        } catch (\Throwable) {
            // Without a cache the next read asks the admin node again.
        }
    }

    /**
     * On a client node, fetch the admin's SMS settings when this node's copy
     * is more than a minute old. It is the same Twilio account request a
     * send makes, and TwilioConfigService saves the settings that come with
     * it. When the admin node cannot be reached, the last copy stays in force.
     */
    public function refreshFromAdminNode(): void
    {
        if ($this->isAdminNode()) {
            return;
        }

        try {
            // add() only sets the marker when it is missing, so one request a
            // minute asks the admin node, not every text in a bulk send.
            if (! Cache::add(self::REFRESHED_MARKER_KEY, true, self::REFRESH_SECONDS)) {
                return;
            }

            app(TwilioConfigService::class)->resolveConfig(self::REFRESH_TIMEOUT_SECONDS);
        } catch (\Throwable $e) {
            Log::warning('Could not refresh SMS settings from the admin node', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Current state of every category, for the settings page payload.
     *
     * @return array<int, array{key: string, label: string, description: string, enabled: bool}>
     */
    public function states(): array
    {
        $states = [];
        foreach (self::CATEGORIES as $key => $meta) {
            $states[] = [
                'key' => $key,
                'label' => $meta['label'],
                'description' => $meta['description'],
                'enabled' => $this->enabled($key),
            ];
        }

        return $states;
    }

    private function isAdminNode(): bool
    {
        return (string) config('cluster.node_role', 'admin') === 'admin';
    }
}
