<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Carbon;

/**
 * Message-level SMS policies managed from Software Admin →
 * System Settings → SMS: opt-out/opt-in keywords, quiet hours for
 * broadcast SMS, and whether Unicode message bodies are allowed.
 *
 * Consumers: SmsAddonService (keywords on inbound, Unicode on send)
 * and AdminReachSmsController (quiet hours on broadcasts).
 */
class SmsSendingPolicyService
{
    public const OPT_OUT_KEYWORDS_KEY = 'sms.compliance.opt_out_keywords';

    public const OPT_IN_KEYWORD_KEY = 'sms.compliance.opt_in_keyword';

    public const QUIET_HOURS_ENABLED_KEY = 'sms.compliance.quiet_hours.enabled';

    public const QUIET_HOURS_FROM_KEY = 'sms.compliance.quiet_hours.from';

    public const QUIET_HOURS_TO_KEY = 'sms.compliance.quiet_hours.to';

    public const UNICODE_ENABLED_KEY = 'sms.messaging.unicode_enabled';

    public const DEFAULT_OPT_OUT_KEYWORDS = 'STOP';

    public const DEFAULT_OPT_IN_KEYWORD = 'START';

    public const DEFAULT_QUIET_FROM = '21:00';

    public const DEFAULT_QUIET_TO = '08:00';

    /**
     * @return list<string> Upper-cased keywords, e.g. ['STOP', 'UNSUBSCRIBE'].
     */
    public function optOutKeywords(): array
    {
        $raw = (string) $this->setting(self::OPT_OUT_KEYWORDS_KEY, self::DEFAULT_OPT_OUT_KEYWORDS);
        $keywords = [];

        foreach (explode(',', $raw) as $keyword) {
            $keyword = strtoupper(trim($keyword));
            if ($keyword !== '') {
                $keywords[] = $keyword;
            }
        }

        return $keywords !== [] ? array_values(array_unique($keywords)) : [self::DEFAULT_OPT_OUT_KEYWORDS];
    }

    public function optInKeyword(): string
    {
        $keyword = strtoupper(trim((string) $this->setting(self::OPT_IN_KEYWORD_KEY, self::DEFAULT_OPT_IN_KEYWORD)));

        return $keyword !== '' ? $keyword : self::DEFAULT_OPT_IN_KEYWORD;
    }

    public function matchesOptOut(string $body): bool
    {
        return in_array(strtoupper(trim($body)), $this->optOutKeywords(), true);
    }

    public function matchesOptIn(string $body): bool
    {
        return strtoupper(trim($body)) === $this->optInKeyword();
    }

    public function unicodeEnabled(): bool
    {
        return filter_var($this->setting(self::UNICODE_ENABLED_KEY, true), FILTER_VALIDATE_BOOLEAN);
    }

    public function quietHoursEnabled(): bool
    {
        return filter_var($this->setting(self::QUIET_HOURS_ENABLED_KEY, false), FILTER_VALIDATE_BOOLEAN);
    }

    public function quietHoursFrom(): string
    {
        return $this->timeSetting(self::QUIET_HOURS_FROM_KEY, self::DEFAULT_QUIET_FROM);
    }

    public function quietHoursTo(): string
    {
        return $this->timeSetting(self::QUIET_HOURS_TO_KEY, self::DEFAULT_QUIET_TO);
    }

    /**
     * Whether broadcast SMS is currently paused by quiet hours.
     * Windows that cross midnight (e.g. 21:00 → 08:00) are supported.
     */
    public function inQuietHours(?Carbon $now = null): bool
    {
        if (! $this->quietHoursEnabled()) {
            return false;
        }

        $from = $this->quietHoursFrom();
        $to = $this->quietHoursTo();
        if ($from === $to) {
            return false;
        }

        $time = ($now ?? now())->format('H:i');

        if ($from < $to) {
            return $time >= $from && $time < $to;
        }

        return $time >= $from || $time < $to;
    }

    private function setting(string $key, mixed $default): mixed
    {
        // These are saved on the admin node. A client node reads its copy,
        // refreshed from the admin node when it is more than a minute old,
        // so a new opt-out word works for replies to its gyms too.
        app(SmsNotificationSettingsService::class)->refreshFromAdminNode();

        try {
            return Setting::get($key, $default);
        } catch (\Throwable) {
            return $default;
        }
    }

    private function timeSetting(string $key, string $default): string
    {
        $value = trim((string) $this->setting($key, $default));

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1 ? $value : $default;
    }
}
