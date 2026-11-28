<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\Setting;
use App\Support\Payments\GymPaymentMethods;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class StripePartnerService
{
    public const ACCOUNT_STATUS_NOT_CONNECTED = 'not_connected';

    public const ACCOUNT_STATUS_CONNECTED = 'connected';

    public const ACCOUNT_STATUS_ACTION_REQUIRED = 'action_required';

    /**
     * Canonical platform Stripe Connect settings replicated from admin to client nodes.
     *
     * @var array<string, string>
     */
    public const PARTNER_SETTING_DEFAULTS = [
        'services.stripe_connect.enabled' => '0',
        'services.stripe_connect.partner_client_id' => '',
        'services.stripe_connect.partner_client_secret' => '',
        'services.stripe_connect.partner_scope' => 'read_write',
        'services.stripe_connect.authorize_base_sandbox' => 'https://connect.stripe.com/oauth/authorize',
        'services.stripe_connect.authorize_base_live' => 'https://connect.stripe.com/oauth/authorize',
        'services.stripe_connect.token_url_sandbox' => 'https://connect.stripe.com/oauth/token',
        'services.stripe_connect.token_url_live' => 'https://connect.stripe.com/oauth/token',
        'services.stripe_connect.webhook_secret_sandbox' => '',
        'services.stripe_connect.webhook_secret_live' => '',
    ];

    /**
     * @var array<int, string>
     */
    public const ENCRYPTED_PARTNER_SETTING_KEYS = [
        'services.stripe_connect.partner_client_secret',
        'services.stripe_connect.webhook_secret_sandbox',
        'services.stripe_connect.webhook_secret_live',
    ];

    private bool $attemptedAdminConfigSync = false;

    public function __construct(
        protected ServerConnector $serverConnector,
    ) {}

    /**
     * @return array{
     *   ready: bool,
     *   oauth_ready: bool,
     *   values: array<string, string>,
     *   missing: array<int, string>,
     *   oauth_missing: array<int, string>
     * }
     */
    public function configurationStatus(): array
    {
        $values = $this->partnerConfigValues();
        $enabled = $this->normalizeBooleanString($values['enabled'] ?? '0') === '1';

        $oauthRequired = [
            'partner_client_id' => 'Partner OAuth client ID',
            'partner_client_secret' => 'Partner OAuth client secret',
            'authorize_base_sandbox' => 'Sandbox authorize endpoint',
            'authorize_base_live' => 'Live authorize endpoint',
            'token_url_sandbox' => 'Sandbox token endpoint',
            'token_url_live' => 'Live token endpoint',
        ];

        $oauthMissing = [];
        if (!$enabled) {
            $oauthMissing[] = 'Stripe Connect is disabled';
        }

        foreach ($oauthRequired as $key => $label) {
            if (trim((string) ($values[$key] ?? '')) === '') {
                $oauthMissing[] = $label;
            }
        }

        return [
            'ready' => $oauthMissing === [],
            'oauth_ready' => $oauthMissing === [],
            'values' => $values,
            'missing' => $oauthMissing,
            'oauth_missing' => $oauthMissing,
        ];
    }

    public function isConnectReady(): bool
    {
        return (bool) $this->configurationStatus()['oauth_ready'];
    }

    /**
     * The signing secrets of the Stripe endpoint that receives events from
     * gyms' own accounts, live first. Stripe gives that endpoint a secret of
     * its own, different from the platform endpoint's, so the webhook has to
     * try these as well.
     *
     * Read from this node's saved settings only: a webhook must not wait on
     * a call to the admin node. A saved setting wins over the env value, even
     * when it was cleared on purpose.
     *
     * @return array<int, string>
     */
    public function connectWebhookSecrets(): array
    {
        $secrets = [];

        foreach ([
            'services.stripe_connect.webhook_secret_live',
            'services.stripe_connect.webhook_secret_sandbox',
        ] as $key) {
            $secret = $this->readSettingValue($key, (string) config($key, ''));
            if ($secret !== '' && !in_array($secret, $secrets, true)) {
                $secrets[] = $secret;
            }
        }

        return $secrets;
    }

    /**
     * @return array<string, string>
     */
    public function currentPartnerSettings(): array
    {
        $values = $this->localPartnerConfigValues();
        $settings = [];

        foreach (array_keys(self::PARTNER_SETTING_DEFAULTS) as $key) {
            $normalizedKey = $this->stripSettingPrefix($key);
            $settings[$key] = trim((string) ($values[$normalizedKey] ?? ''));
        }

        return $settings;
    }

    public function buildAuthorizationUrl(string $redirectUri, string $state, string $environment = 'sandbox'): string
    {
        $values = $this->partnerConfigValues();
        $clientId = trim((string) ($values['partner_client_id'] ?? ''));
        $clientSecret = trim((string) ($values['partner_client_secret'] ?? ''));
        $enabled = $this->normalizeBooleanString($values['enabled'] ?? '0') === '1';

        if (!$enabled || $clientId === '' || $clientSecret === '') {
            throw new RuntimeException('Stripe Connect is not ready on this node yet.');
        }

        $environment = $this->normalizeEnvironment($environment);
        $authorizeUrl = $environment === 'live'
            ? trim((string) ($values['authorize_base_live'] ?? ''))
            : trim((string) ($values['authorize_base_sandbox'] ?? ''));

        if ($authorizeUrl === '') {
            throw new RuntimeException('Stripe Connect authorize endpoint is not configured.');
        }

        $scope = trim((string) ($values['partner_scope'] ?? 'read_write'));
        if ($scope === '') {
            $scope = 'read_write';
        }

        return rtrim($authorizeUrl, '/') . '?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'scope' => $scope,
            'state' => $state,
            'redirect_uri' => $redirectUri,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @return array<string, mixed>
     */
    public function exchangeCodeForToken(string $code, string $redirectUri, string $environment = 'sandbox'): array
    {
        $values = $this->partnerConfigValues();
        $clientId = trim((string) ($values['partner_client_id'] ?? ''));
        $clientSecret = trim((string) ($values['partner_client_secret'] ?? ''));
        $environment = $this->normalizeEnvironment($environment);

        if ($clientId === '' || $clientSecret === '') {
            throw new RuntimeException('Stripe Connect partner credentials are not configured.');
        }

        $tokenUrl = $environment === 'live'
            ? trim((string) ($values['token_url_live'] ?? ''))
            : trim((string) ($values['token_url_sandbox'] ?? ''));

        if ($tokenUrl === '') {
            throw new RuntimeException('Stripe Connect token endpoint is not configured.');
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(15)
                ->post($tokenUrl, [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $redirectUri,
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                ]);
        } catch (Throwable) {
            throw new RuntimeException('Stripe Connect token exchange failed: unable to reach Stripe.');
        }

        if (!$response->successful()) {
            $message = trim((string) (
                $response->json('error_description')
                ?? $response->json('error.message')
                ?? $response->json('error')
                ?? ''
            ));
            throw new RuntimeException(
                'Stripe Connect token exchange failed (HTTP ' . $response->status() . ')' . ($message !== '' ? ': ' . $message : '.')
            );
        }

        $payload = $response->json();

        return is_array($payload) ? $payload : [];
    }

    /**
     * @param  array<string, mixed>  $tokenPayload
     */
    public function persistConnection(Gym $gym, string $environment, array $tokenPayload): GymPaymentConnection
    {
        GymPaymentConnection::requireStorage();

        $providerAccountId = trim((string) (
            $tokenPayload['stripe_user_id']
            ?? $tokenPayload['stripe_account_id']
            ?? $tokenPayload['account_id']
            ?? ''
        ));

        if ($providerAccountId === '') {
            throw new RuntimeException('Stripe Connect callback did not provide a connected account ID.');
        }

        $accessToken = trim((string) ($tokenPayload['access_token'] ?? ''));
        if ($accessToken === '') {
            throw new RuntimeException('Stripe Connect callback did not provide an access token.');
        }

        $accountAlreadyConnected = GymPaymentConnection::query()
            ->where('provider', 'stripe')
            ->where('provider_account_id', $providerAccountId)
            ->where('gym_id', '!=', (int) $gym->id)
            ->exists();

        if ($accountAlreadyConnected) {
            throw new RuntimeException('This Stripe account is already connected to another gym. Disconnect it first before connecting here.');
        }

        // Signing in to an account of the owner's own makes the row theirs,
        // so no platform fee is taken from it. Signing in to the account the
        // platform created for this gym (it has the full Stripe dashboard, so
        // the owner can) leaves it the platform's, fee and all.
        $existing = GymPaymentConnection::query()
            ->where('gym_id', (int) $gym->id)
            ->where('provider', 'stripe')
            ->first();
        $keepsPlatformAccount = $existing instanceof GymPaymentConnection
            && StripeConnectedAccountService::isPlatformManaged($existing)
            && trim((string) $existing->provider_account_id) === $providerAccountId;

        $metadata = [
            'token_type' => $this->nullableString($tokenPayload['token_type'] ?? null),
            'scope' => $this->nullableString($tokenPayload['scope'] ?? null),
            'stripe_publishable_key' => $this->nullableString($tokenPayload['stripe_publishable_key'] ?? null),
            'livemode' => isset($tokenPayload['livemode']) ? (bool) $tokenPayload['livemode'] : null,
            'details_submitted' => isset($tokenPayload['stripe_user']) && is_array($tokenPayload['stripe_user'])
                ? (bool) ($tokenPayload['stripe_user']['details_submitted'] ?? null)
                : null,
            'charges_enabled' => isset($tokenPayload['stripe_user']) && is_array($tokenPayload['stripe_user'])
                ? (bool) ($tokenPayload['stripe_user']['charges_enabled'] ?? null)
                : null,
            'payouts_enabled' => isset($tokenPayload['stripe_user']) && is_array($tokenPayload['stripe_user'])
                ? (bool) ($tokenPayload['stripe_user']['payouts_enabled'] ?? null)
                : null,
        ];

        if ($keepsPlatformAccount) {
            // Keep what the platform account sync wrote (capabilities,
            // requirements, dashboard); the next status refresh reads the
            // account again anyway.
            $metadata = array_merge(
                is_array($existing->metadata) ? $existing->metadata : [],
                array_filter($metadata, static fn (mixed $value): bool => $value !== null),
            );
        }

        try {
            $connection = GymPaymentConnection::query()->updateOrCreate(
                [
                    'gym_id' => (int) $gym->id,
                    'provider' => 'stripe',
                ],
                [
                    // A different account from the one the platform created
                    // is the owner's own: it must stop being treated as the
                    // platform's, or the platform fee would be taken from it.
                    'connection_type' => $keepsPlatformAccount
                        ? StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM
                        : StripeConnectedAccountService::CONNECTION_TYPE_OAUTH,
                    'environment' => $keepsPlatformAccount
                        ? (string) $existing->environment
                        : $this->normalizeEnvironment($environment),
                    'status' => 'connected',
                    'provider_account_id' => $providerAccountId,
                    'provider_organisation_id' => null,
                    'provider_creditor_id' => null,
                    'access_token' => $accessToken,
                    'refresh_token' => $this->nullableString($tokenPayload['refresh_token'] ?? null),
                    'token_expires_at' => isset($tokenPayload['expires_in']) && is_numeric($tokenPayload['expires_in'])
                        ? now()->addSeconds((int) $tokenPayload['expires_in'])
                        : null,
                    'connected_at' => now(),
                    'last_verified_at' => now(),
                    'metadata' => $metadata,
                ]
            );
        } catch (\Illuminate\Database\QueryException $e) {
            $message = trim($e->getMessage());
            if (
                str_contains($message, 'gym_payment_connections_provider_account_unique')
                || str_contains($message, 'Duplicate entry')
            ) {
                throw new RuntimeException('This Stripe account is already connected to another gym. Disconnect it first before connecting here.');
            }

            throw $e;
        }

        $this->clearLegacySettings($gym);

        // Signing in again on a connection that was already live leaves the
        // owner's own on/off choice alone.
        if (! ($existing instanceof GymPaymentConnection && (string) $existing->status === 'connected')) {
            app(GymPaymentMethods::class)->switchOnAfterConnecting($gym, GymPaymentMethods::STRIPE);
        }

        return $connection;
    }

    public function disconnect(Gym $gym): void
    {
        GymPaymentConnection::requireStorage();

        GymPaymentConnection::query()
            ->where('gym_id', (int) $gym->id)
            ->where('provider', 'stripe')
            ->update([
                'status' => 'disconnected',
                'access_token' => null,
                'refresh_token' => null,
                'token_expires_at' => null,
                'last_sync_at' => null,
            ]);
    }

    public function connectedConnectionForGym(Gym $gym): ?GymPaymentConnection
    {
        return GymPaymentConnection::findForGym((int) $gym->id, 'stripe', 'connected', latest: true);
    }

    /**
     * @return array{
     *   status: string,
     *   badge_label: string,
     *   is_ready_for_payments: bool,
     *   message: ?string,
     *   onboarding_url: ?string
     * }
     */
    public function connectionVerificationSummary(?GymPaymentConnection $connection): array
    {
        if (!$connection || (string) $connection->status !== 'connected') {
            return [
                'status' => self::ACCOUNT_STATUS_NOT_CONNECTED,
                'badge_label' => __('settings.integration.statuses.not_connected'),
                'is_ready_for_payments' => false,
                'message' => null,
                'onboarding_url' => null,
            ];
        }

        $providerAccountId = trim((string) ($connection->provider_account_id ?? ''));
        $accessToken = trim((string) ($connection->access_token ?? ''));
        $metadata = is_array($connection->metadata) ? $connection->metadata : [];

        // An account the platform created has no access token by design — the
        // platform key charges it. Only an OAuth connection is broken without
        // one, because the token is the only way in.
        $needsAccessToken = !StripeConnectedAccountService::isPlatformManaged($connection);

        if ($providerAccountId === '' || ($needsAccessToken && $accessToken === '')) {
            return [
                'status' => self::ACCOUNT_STATUS_ACTION_REQUIRED,
                'badge_label' => __('settings.integration.statuses.setup_required'),
                'is_ready_for_payments' => false,
                'message' => __('settings.integration.verification_messages.stripe_incomplete_record'),
                'onboarding_url' => $this->nullableString(data_get($metadata, 'onboarding_url')),
            ];
        }

        if (is_array(data_get($metadata, 'access_revoked'))) {
            return [
                'status' => self::ACCOUNT_STATUS_ACTION_REQUIRED,
                'badge_label' => __('settings.integration.statuses.reconnect_required'),
                'is_ready_for_payments' => false,
                'message' => __('settings.integration.verification_messages.stripe_access_revoked'),
                'onboarding_url' => null,
            ];
        }

        $detailsSubmitted = $this->normalizeNullableBoolean(data_get($metadata, 'details_submitted'));
        $chargesEnabled = $this->normalizeNullableBoolean(data_get($metadata, 'charges_enabled'));
        $payoutsEnabled = $this->normalizeNullableBoolean(data_get($metadata, 'payouts_enabled'));
        $requirementsCurrentlyDue = data_get($metadata, 'requirements.currently_due');
        $disabledReason = trim((string) data_get($metadata, 'requirements.disabled_reason', ''));
        $onboardingUrl = $this->nullableString(data_get($metadata, 'onboarding_url'));

        $hasRequirementsDue = is_array($requirementsCurrentlyDue) && $requirementsCurrentlyDue !== [];

        if (
            $detailsSubmitted === false
            || $chargesEnabled === false
            || $payoutsEnabled === false
            || $hasRequirementsDue
            || $disabledReason !== ''
        ) {
            $message = __('settings.integration.verification_messages.stripe_incomplete_setup');
            if ($disabledReason !== '') {
                $message .= ' ' . __('settings.integration.verification_messages.stripe_reported_reason', ['reason' => $disabledReason]);
            }

            return [
                'status' => self::ACCOUNT_STATUS_ACTION_REQUIRED,
                'badge_label' => __('settings.integration.statuses.setup_required'),
                'is_ready_for_payments' => false,
                'message' => $message,
                'onboarding_url' => $onboardingUrl,
            ];
        }

        return [
            'status' => self::ACCOUNT_STATUS_CONNECTED,
            'badge_label' => __('settings.integration.statuses.connected'),
            'is_ready_for_payments' => true,
            'message' => null,
            'onboarding_url' => $onboardingUrl,
        ];
    }

    public function refreshConnectionVerificationStatus(GymPaymentConnection $connection): GymPaymentConnection
    {
        if ((string) $connection->status !== 'connected') {
            return $connection;
        }

        // Accounts the platform created are read through the Accounts v2 API,
        // which reports capabilities in a different shape.
        // StripeConnectedAccountService::refreshAccountStatus owns those.
        if (StripeConnectedAccountService::isPlatformManaged($connection)) {
            return $connection;
        }

        $providerAccountId = trim((string) ($connection->provider_account_id ?? ''));
        if ($providerAccountId === '') {
            return $connection;
        }

        $secret = trim((string) config('services.stripe.secret', ''));
        $accessToken = trim((string) ($connection->access_token ?? ''));
        if ($secret === '' && $accessToken === '') {
            return $connection;
        }

        $response = null;
        $revokedReason = null;

        if ($secret !== '') {
            try {
                $platformResponse = Http::acceptJson()
                    ->timeout(12)
                    ->withBasicAuth($secret, '')
                    ->get('https://api.stripe.com/v1/accounts/' . urlencode($providerAccountId));

                if ($platformResponse->ok()) {
                    $response = $platformResponse;
                } elseif (
                    in_array($platformResponse->status(), [403, 404], true)
                    || strtolower(trim((string) $platformResponse->json('error.code', ''))) === 'resource_missing'
                ) {
                    // The current platform key is valid but cannot see this account
                    // any more. A 401 would mean the platform key itself is wrong,
                    // which proves nothing about the connection, so it stays unknown.
                    $revokedReason = 'account_unreachable';
                }
            } catch (Throwable) {
                $response = null;
            }
        }

        if ($response === null && $accessToken !== '') {
            try {
                $tokenResponse = Http::acceptJson()
                    ->timeout(12)
                    ->withToken($accessToken)
                    ->get('https://api.stripe.com/v1/account');

                if ($tokenResponse->ok()) {
                    $response = $tokenResponse;
                    $revokedReason = null;
                } elseif ($tokenResponse->status() === 401) {
                    $revokedReason ??= 'token_revoked';
                }
            } catch (Throwable) {
                // If both platform-secret and account-token reads fail, keep current connection metadata unchanged.
            }
        }

        if ($response === null || !$response->ok()) {
            // Only a definite answer from Stripe marks the connection as revoked;
            // network failures and other ambiguous errors change nothing.
            if ($revokedReason !== null) {
                $metadata = is_array($connection->metadata) ? $connection->metadata : [];
                $metadata['access_revoked'] = [
                    'reason' => $revokedReason,
                    'detected_at' => now()->toIso8601String(),
                ];

                $connection->forceFill([
                    'metadata' => $metadata,
                    'last_verified_at' => now(),
                ])->save();

                return $connection->fresh() ?? $connection;
            }

            return $connection;
        }

        $payload = $response->json();
        if (!is_array($payload)) {
            return $connection;
        }

        $returnedAccountId = trim((string) ($payload['id'] ?? ''));
        if ($returnedAccountId !== '' && !hash_equals($providerAccountId, $returnedAccountId)) {
            return $connection;
        }

        $metadata = is_array($connection->metadata) ? $connection->metadata : [];
        unset($metadata['access_revoked']);
        $metadata['details_submitted'] = isset($payload['details_submitted']) ? (bool) $payload['details_submitted'] : null;
        $metadata['charges_enabled'] = isset($payload['charges_enabled']) ? (bool) $payload['charges_enabled'] : null;
        $metadata['payouts_enabled'] = isset($payload['payouts_enabled']) ? (bool) $payload['payouts_enabled'] : null;
        $metadata['requirements'] = [
            'currently_due' => is_array(data_get($payload, 'requirements.currently_due'))
                ? array_values(array_map(static fn (mixed $v): string => (string) $v, data_get($payload, 'requirements.currently_due')))
                : [],
            'disabled_reason' => $this->nullableString(data_get($payload, 'requirements.disabled_reason')),
        ];
        $metadata['country'] = $this->nullableString($payload['country'] ?? null);
        $metadata['default_currency'] = $this->nullableString($payload['default_currency'] ?? null);
        $metadata['last_capability_sync_at'] = now()->toIso8601String();

        $connection->forceFill([
            'metadata' => $metadata,
            'last_verified_at' => now(),
        ])->save();

        return $connection->fresh() ?? $connection;
    }

    public function normalizeEnvironment(string $environment): string
    {
        return strtolower(trim($environment)) === 'live' ? 'live' : 'sandbox';
    }

    /**
     * @return array<string, string>
     */
    private function partnerConfigValues(): array
    {
        $values = $this->localPartnerConfigValues();

        if ($this->shouldPullPartnerConfigFromAdmin($values) && $this->syncPartnerConfigFromAdmin()) {
            $values = $this->localPartnerConfigValues();
        }

        return $values;
    }

    /**
     * @return array<string, string>
     */
    private function localPartnerConfigValues(): array
    {
        $values = [];

        foreach (self::PARTNER_SETTING_DEFAULTS as $key => $default) {
            $values[$this->stripSettingPrefix($key)] = $this->readSettingValue($key, $default);
        }

        $values['enabled'] = $this->normalizeBooleanString($values['enabled'] ?? '0');

        return $values;
    }

    /**
     * @param  array<string, string>  $values
     */
    private function shouldPullPartnerConfigFromAdmin(array $values): bool
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return false;
        }

        if ($this->attemptedAdminConfigSync) {
            return false;
        }

        foreach ([
            'partner_client_id',
            'partner_client_secret',
            'authorize_base_sandbox',
            'authorize_base_live',
            'token_url_sandbox',
            'token_url_live',
        ] as $requiredKey) {
            if (trim((string) ($values[$requiredKey] ?? '')) === '') {
                return true;
            }
        }

        return false;
    }

    private function syncPartnerConfigFromAdmin(): bool
    {
        $this->attemptedAdminConfigSync = true;

        try {
            $response = $this->serverConnector
                ->toAdmin()
                ->timeout(15)
                ->get('/api/internal/config/stripe-connect');
        } catch (Throwable $e) {
            Log::warning('Failed to fetch Stripe Connect partner config from admin node', [
                'message' => $e->getMessage(),
            ]);

            return false;
        }

        if (!$response->successful() || !(bool) $response->json('success')) {
            Log::warning('Admin node returned non-success Stripe Connect config response', [
                'status' => $response->status(),
                'message' => (string) ($response->json('message') ?? 'unknown error'),
            ]);

            return false;
        }

        $settingsPayload = $response->json('settings');
        if (!is_array($settingsPayload)) {
            Log::warning('Admin node Stripe Connect config response missing settings payload');

            return false;
        }

        $settingsUpdates = $this->normalizePartnerSettingsPayload($settingsPayload);
        if ($settingsUpdates === []) {
            return false;
        }

        // The platform fee comes with the partner settings when the admin
        // node knows about it.
        $feeUpdates = StripeApplicationFeeService::settingsFromPayload($settingsPayload);

        try {
            foreach ($settingsUpdates as $key => $value) {
                $type = in_array($key, self::ENCRYPTED_PARTNER_SETTING_KEYS, true) ? 'encrypted' : 'string';
                Setting::set($key, $value, $type);
            }
            foreach ($feeUpdates as $key => $value) {
                Setting::set($key, $value, 'string');
            }
            config($settingsUpdates + $feeUpdates);
        } catch (Throwable $e) {
            Log::warning('Failed to persist Stripe Connect partner config fetched from admin node', [
                'message' => $e->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    public function normalizePartnerSettingsPayload(array $payload): array
    {
        $settings = [];

        foreach (self::PARTNER_SETTING_DEFAULTS as $key => $default) {
            $value = (string) $default;
            if (array_key_exists($key, $payload)) {
                $raw = $payload[$key];
                $value = is_scalar($raw) ? trim((string) $raw) : '';
            } else {
                $nested = data_get($payload, $key);
                if (is_scalar($nested)) {
                    $value = trim((string) $nested);
                }
            }

            $settings[$key] = $key === 'services.stripe_connect.enabled'
                ? $this->normalizeBooleanString($value)
                : $value;
        }

        return $settings;
    }

    private function readSettingValue(string $key, string $default = ''): string
    {
        try {
            $hasSetting = Setting::query()
                ->where('key', $key)
                ->exists();

            if ($hasSetting) {
                return trim((string) Setting::get($key, ''));
            }
        } catch (Throwable) {
            // Explicit default only; no config fallback.
        }

        return trim((string) $default);
    }

    private function stripSettingPrefix(string $key): string
    {
        return str_starts_with($key, 'services.stripe_connect.')
            ? substr($key, strlen('services.stripe_connect.'))
            : $key;
    }

    private function normalizeBooleanString(string $value): string
    {
        $normalized = strtolower(trim($value));

        return in_array($normalized, ['1', 'true', 'yes', 'on'], true) ? '1' : '0';
    }

    private function nullableString(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $resolved = trim((string) $value);

        return $resolved === '' ? null : $resolved;
    }

    private function normalizeNullableBoolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['true', '1', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['false', '0', 'no', 'off'], true)) {
                return false;
            }
        }

        return null;
    }

    private function clearLegacySettings(Gym $gym): void
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $legacy = data_get($settings, 'integrations.stripe');

        if (!is_array($legacy)) {
            return;
        }

        data_forget($settings, 'integrations.stripe.secret');
        data_forget($settings, 'integrations.stripe.account_id');

        $remaining = data_get($settings, 'integrations.stripe');
        if (is_array($remaining) && $remaining === []) {
            data_forget($settings, 'integrations.stripe');
        }

        $integrations = data_get($settings, 'integrations');
        if (is_array($integrations) && $integrations === []) {
            data_forget($settings, 'integrations');
        }

        $gym->forceFill(['settings' => $settings])->save();
    }
}
