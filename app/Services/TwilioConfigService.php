<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class TwilioConfigService
{
    public function __construct(
        private readonly ServerConnector $serverConnector,
    ) {
    }

    /**
     * @return array{account_sid: string, auth_token: string, webhook_base_url: string}
     */
    public function resolveConfig(int $timeoutSeconds = 15): array
    {
        $localConfig = $this->shouldUseLocalConfig()
            ? $this->adminLocalConfig()
            : $this->clientCachedConfig();

        $this->applyRuntimeConfig($localConfig);

        if ($this->shouldUseLocalConfig()) {
            return $localConfig;
        }

        try {
            $response = $this->serverConnector
                ->toAdmin()
                ->timeout(max(1, $timeoutSeconds))
                ->get('/api/internal/config/twilio');
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch Twilio config from admin node', [
                'message' => $e->getMessage(),
            ]);
            $this->noteAdminNodeAsked();

            return $localConfig;
        }

        if (! $response->successful() || !(bool) $response->json('success')) {
            Log::warning('Admin node returned non-success Twilio config response', [
                'status' => $response->status(),
                'message' => (string) ($response->json('message') ?? 'unknown error'),
            ]);
            $this->noteAdminNodeAsked();

            return $localConfig;
        }

        // The admin's SMS switches come with the account: the Danger Zone
        // switch, Member Messages, opt-out words and the rest are saved on
        // the admin node only, and this node's texts go out through the same
        // Twilio account, so it must follow them too.
        $smsSettings = $response->json('sms_settings');
        if (is_array($smsSettings)) {
            try {
                app(SmsNotificationSettingsService::class)->applyPlatformSnapshot($smsSettings);
            } catch (\Throwable $e) {
                Log::warning('Could not save the SMS settings from the admin node', [
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $payload = $response->json('twilio');
        if (! is_array($payload)) {
            Log::warning('Admin node Twilio config response missing twilio payload');

            return $localConfig;
        }

        $remoteConfig = $this->normalizeConfig($payload);

        $this->persistCachedConfig($remoteConfig);
        $this->applyRuntimeConfig($remoteConfig);

        return $remoteConfig;
    }

    /**
     * The admin node was just asked and did not answer. Reading the SMS
     * settings would otherwise ask it again straight away: an inbound text
     * from Twilio checks the signature (one request) and then the opt-out
     * words (a second), and with the admin node hanging that took longer
     * than Twilio waits. The last copy stays in force for up to a minute.
     */
    private function noteAdminNodeAsked(): void
    {
        try {
            Cache::add(
                SmsNotificationSettingsService::REFRESHED_MARKER_KEY,
                true,
                SmsNotificationSettingsService::REFRESH_SECONDS,
            );
        } catch (\Throwable) {
            // Without a cache the next read asks again.
        }
    }

    /**
     * @return array{account_sid: string, auth_token: string, webhook_base_url: string}
     */
    private function adminLocalConfig(): array
    {
        return $this->normalizeConfig([
            'account_sid' => $this->settingString(
                'services.twilio.account_sid',
                (string) config('services.twilio.account_sid', '')
            ),
            'auth_token' => $this->settingString(
                'services.twilio.auth_token',
                (string) config('services.twilio.auth_token', '')
            ),
            'webhook_base_url' => $this->settingString(
                'services.twilio.webhook_base_url',
                (string) config('services.twilio.webhook_base_url', '')
            ),
        ]);
    }

    /**
     * @return array{account_sid: string, auth_token: string, webhook_base_url: string}
     */
    private function clientCachedConfig(): array
    {
        return $this->normalizeConfig([
            'account_sid' => $this->settingString('services.twilio.account_sid'),
            'auth_token' => $this->settingString('services.twilio.auth_token'),
            'webhook_base_url' => $this->settingString('services.twilio.webhook_base_url'),
        ]);
    }

    private function shouldUseLocalConfig(): bool
    {
        return (string) config('cluster.node_role', 'admin') === 'admin';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{account_sid: string, auth_token: string, webhook_base_url: string}
     */
    private function normalizeConfig(array $payload): array
    {
        return [
            'account_sid' => trim((string) ($payload['account_sid'] ?? '')),
            'auth_token' => trim((string) ($payload['auth_token'] ?? '')),
            'webhook_base_url' => rtrim(trim((string) ($payload['webhook_base_url'] ?? '')), '/'),
        ];
    }

    /**
     * @param  array{account_sid: string, auth_token: string, webhook_base_url: string}  $config
     */
    private function applyRuntimeConfig(array $config): void
    {
        config([
            'services.twilio.account_sid' => $config['account_sid'],
            'services.twilio.auth_token' => $config['auth_token'],
            'services.twilio.webhook_base_url' => $config['webhook_base_url'],
        ]);
    }

    /**
     * @param  array{account_sid: string, auth_token: string, webhook_base_url: string}  $config
     */
    private function persistCachedConfig(array $config): void
    {
        Setting::set('services.twilio.account_sid', $config['account_sid']);
        Setting::set('services.twilio.auth_token', $config['auth_token'], 'encrypted');
        Setting::set('services.twilio.webhook_base_url', $config['webhook_base_url']);
    }

    private function settingString(string $key, string $fallback = ''): string
    {
        try {
            if (Setting::query()->where('key', $key)->exists()) {
                return trim((string) Setting::get($key, ''));
            }
        } catch (\Throwable) {
            // Fall back to runtime config.
        }

        return trim($fallback);
    }
}
