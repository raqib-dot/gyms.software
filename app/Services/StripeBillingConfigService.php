<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Log;

class StripeBillingConfigService
{
    public function __construct(
        private readonly ServerConnector $serverConnector,
    ) {
    }

    /**
     * @return array{billing_enabled: bool, key: string, secret: string, webhook_secret: string}
     */
    public function resolveConfig(): array
    {
        $localConfig = $this->shouldUseLocalConfig()
            ? $this->adminLocalConfig()
            : $this->clientCachedConfig();

        $localConfig = $this->normalizeClientBillingState($localConfig);
        $this->applyRuntimeConfig($localConfig);

        if ($this->shouldUseLocalConfig()) {
            if ($localConfig['secret'] === '') {
                Log::warning('Stripe config unresolved in local-node mode', [
                    'node_role' => (string) config('cluster.node_role', 'admin'),
                ]);
            }

            return $localConfig;
        }

        try {
            $response = $this->serverConnector
                ->toAdmin()
                ->timeout(15)
                ->get('/api/internal/config/stripe');
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch Stripe config from admin node', [
                'message' => $e->getMessage(),
            ]);

            return $localConfig;
        }

        if (!$response->successful() || !(bool) $response->json('success')) {
            Log::warning('Admin node returned non-success Stripe config response', [
                'status' => $response->status(),
                'message' => (string) ($response->json('message') ?? 'unknown error'),
            ]);

            return $localConfig;
        }

        $payload = $response->json('stripe');
        if (!is_array($payload)) {
            Log::warning('Admin node Stripe config response missing stripe payload');

            return $localConfig;
        }

        $remoteConfig = $this->normalizeClientBillingState($this->normalizeConfig($payload));

        $this->applyRuntimeConfig($remoteConfig);
        $this->persistCachedConfig($remoteConfig);

        return $remoteConfig;
    }

    /**
     * @return array{billing_enabled: bool, key: string, secret: string, webhook_secret: string}
     */
    private function adminLocalConfig(): array
    {
        $config = $this->normalizeConfig([
            'billing_enabled' => $this->settingBoolean(
                'services.stripe.billing_enabled',
                (bool) config('services.stripe.billing_enabled', false)
            ),
            'key' => $this->settingString(
                'services.stripe.key',
                (string) config('services.stripe.key', '')
            ),
            'secret' => $this->settingString(
                'services.stripe.secret',
                (string) config('services.stripe.secret', '')
            ),
            'webhook_secret' => $this->settingString(
                'services.stripe.webhook_secret',
                (string) config('services.stripe.webhook_secret', '')
            ),
        ]);

        $envConfig = $this->stripeConfigFromEnvFile();
        if ($envConfig !== null) {
            if (!$config['billing_enabled'] && $envConfig['billing_enabled']) {
                $config['billing_enabled'] = true;
            }
            if ($config['key'] === '' && $envConfig['key'] !== '') {
                $config['key'] = $envConfig['key'];
            }
            if ($config['secret'] === '' && $envConfig['secret'] !== '') {
                $config['secret'] = $envConfig['secret'];
            }
            if ($config['webhook_secret'] === '' && $envConfig['webhook_secret'] !== '') {
                $config['webhook_secret'] = $envConfig['webhook_secret'];
            }
        }

        return $config;
    }

    /**
     * @return array{billing_enabled: bool, key: string, secret: string, webhook_secret: string}
     */
    private function clientCachedConfig(): array
    {
        return $this->normalizeConfig([
            'billing_enabled' => $this->settingBoolean('services.stripe.billing_enabled', false),
            'key' => $this->settingString('services.stripe.key'),
            'secret' => $this->settingString('services.stripe.secret'),
            'webhook_secret' => $this->settingString('services.stripe.webhook_secret'),
        ]);
    }

    /**
     * @return array{billing_enabled: bool, key: string, secret: string, webhook_secret: string}|null
     */
    private function stripeConfigFromEnvFile(): ?array
    {
        $envPath = base_path('.env');
        if (!file_exists($envPath)) {
            return null;
        }

        $envContent = file_get_contents($envPath);
        if (!is_string($envContent) || $envContent === '') {
            return null;
        }

        $getEnv = function (string $key) use ($envContent): string {
            if (preg_match('/^' . preg_quote($key, '/') . '=(.*)$/m', $envContent, $m) !== 1) {
                return '';
            }

            return trim((string) ($m[1] ?? ''));
        };

        $enabledRaw = $getEnv('STRIPE_BILLING_ENABLED');

        return [
            'billing_enabled' => filter_var($enabledRaw, FILTER_VALIDATE_BOOLEAN),
            'key' => $getEnv('STRIPE_KEY'),
            'secret' => $getEnv('STRIPE_SECRET'),
            'webhook_secret' => $getEnv('STRIPE_WEBHOOK_SECRET'),
        ];
    }

    private function shouldUseLocalConfig(): bool
    {
        return (string) config('cluster.node_role', 'admin') === 'admin';
    }

    /**
     * @param  array{billing_enabled: bool, key: string, secret: string, webhook_secret: string}  $config
     * @return array{billing_enabled: bool, key: string, secret: string, webhook_secret: string}
     */
    private function normalizeClientBillingState(array $config): array
    {
        if (!$this->shouldUseLocalConfig() && !$config['billing_enabled'] && $config['secret'] !== '') {
            $config['billing_enabled'] = true;
        }

        return $config;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{billing_enabled: bool, key: string, secret: string, webhook_secret: string}
     */
    private function normalizeConfig(array $payload): array
    {
        $enabledRaw = $payload['billing_enabled'] ?? false;
        $enabled = is_bool($enabledRaw)
            ? $enabledRaw
            : filter_var((string) $enabledRaw, FILTER_VALIDATE_BOOLEAN);

        return [
            'billing_enabled' => (bool) $enabled,
            'key' => (string) ($payload['key'] ?? ''),
            'secret' => (string) ($payload['secret'] ?? ''),
            'webhook_secret' => (string) ($payload['webhook_secret'] ?? ''),
        ];
    }

    /**
     * @param  array{billing_enabled: bool, key: string, secret: string, webhook_secret: string}  $config
     */
    private function applyRuntimeConfig(array $config): void
    {
        config([
            'services.stripe.billing_enabled' => $config['billing_enabled'],
            'services.stripe.key' => $config['key'],
            'services.stripe.secret' => $config['secret'],
            'services.stripe.webhook_secret' => $config['webhook_secret'],
        ]);
    }

    /**
     * @param  array{billing_enabled: bool, key: string, secret: string, webhook_secret: string}  $config
     */
    private function persistCachedConfig(array $config): void
    {
        Setting::set('services.stripe.billing_enabled', $config['billing_enabled'], 'boolean');
        Setting::set('services.stripe.key', $config['key']);
        Setting::set('services.stripe.secret', $config['secret'], 'encrypted');
        Setting::set('services.stripe.webhook_secret', $config['webhook_secret'], 'encrypted');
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

    private function settingBoolean(string $key, bool $fallback = false): bool
    {
        try {
            if (Setting::query()->where('key', $key)->exists()) {
                return (bool) Setting::get($key, $fallback);
            }
        } catch (\Throwable) {
            // Fall back to runtime config.
        }

        return $fallback;
    }
}
