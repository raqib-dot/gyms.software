<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\Setting;
use App\Models\User;
use App\Support\Payments\GymPaymentMethods;
use App\Support\Payments\PaymentProviderCountryEligibility;
use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use RuntimeException;

class GoCardlessPartnerService
{
    public const CREDITOR_VERIFICATION_STATUS_NOT_CONNECTED = 'not_connected';

    public const CREDITOR_VERIFICATION_STATUS_UNKNOWN = 'unknown';

    public const CREDITOR_VERIFICATION_STATUS_SUCCESSFUL = 'successful';

    public const CREDITOR_VERIFICATION_STATUS_IN_REVIEW = 'in_review';

    public const CREDITOR_VERIFICATION_STATUS_ACTION_REQUIRED = 'action_required';

    public const CONNECTION_METADATA_VERIFICATION_STATUS = 'creditor_verification_status';

    public const CONNECTION_METADATA_ONBOARDING_URL = 'creditor_onboarding_url';

    public const CONNECTION_METADATA_VERIFICATION_CHECKED_AT = 'creditor_verification_checked_at';

    public const CONNECTION_METADATA_CUSTOM_PAYMENT_PAGES_ENABLED = 'creditor_custom_payment_pages_enabled';

    public const CONNECTION_METADATA_SCHEME_IDENTIFIER_TOTAL = 'creditor_scheme_identifier_total';

    public const CONNECTION_METADATA_ACTIVE_SCHEME_IDENTIFIER_COUNT = 'creditor_active_scheme_identifier_count';

    /**
     * Canonical platform GoCardless settings replicated from admin to client nodes.
     * Includes partner OAuth/webhook config plus advanced product-flow toggles.
     *
     * @var array<string, string>
     */
    private const PARTNER_SETTING_DEFAULTS = [
        'services.gocardless.partner_client_id' => '',
        'services.gocardless.partner_client_secret' => '',
        'services.gocardless.partner_scope' => 'read_write',
        'services.gocardless.webhook_secret' => '',
        'services.gocardless.webhook_secret_sandbox' => '',
        'services.gocardless.webhook_secret_live' => '',
        'services.gocardless.authorize_base_sandbox' => 'https://connect-sandbox.gocardless.com/oauth/authorize',
        'services.gocardless.authorize_base_live' => 'https://connect.gocardless.com/oauth/authorize',
        'services.gocardless.access_token_url_sandbox' => 'https://connect-sandbox.gocardless.com/oauth/access_token',
        'services.gocardless.access_token_url_live' => 'https://connect.gocardless.com/oauth/access_token',
        'services.gocardless.onboarding_base_sandbox' => 'https://verify-sandbox.gocardless.com',
        'services.gocardless.onboarding_base_live' => 'https://verify.gocardless.com',
        'services.gocardless.app_fees_enabled' => '0',
        'services.gocardless.app_fee_percent' => '0',
        'services.gocardless.app_fee_fixed_minor' => '0',
        'services.gocardless.app_fee_max_minor' => '0',
        'services.gocardless.success_plus_enabled' => '0',
        'services.gocardless.protect_plus_enabled' => '0',
        'services.gocardless.protect_plus_mandate_verify' => 'recommended',
        'services.gocardless.outbound_payments_enabled' => '0',
    ];

    private const ENCRYPTED_PARTNER_SETTING_KEYS = [
        'services.gocardless.partner_client_secret',
        'services.gocardless.webhook_secret',
        'services.gocardless.webhook_secret_sandbox',
        'services.gocardless.webhook_secret_live',
    ];

    private bool $attemptedAdminConfigSync = false;

    public function __construct(
        protected GoCardlessClientFactory $clientFactory,
        protected ServerConnector $serverConnector,
    ) {}

    /**
     * @return array{
     *   ready: bool,
     *   oauth_ready: bool,
     *   webhook_ready: bool,
     *   values: array<string, string>,
     *   missing: array<int, string>,
     *   oauth_missing: array<int, string>
     * }
     */
    public function configurationStatus(): array
    {
        $values = $this->partnerConfigValues();

        $oauthRequired = [
            'partner_client_id' => 'Partner OAuth client ID',
            'partner_client_secret' => 'Partner OAuth client secret',
            'authorize_base_sandbox' => 'Sandbox authorize endpoint',
            'authorize_base_live' => 'Live authorize endpoint',
            'access_token_url_sandbox' => 'Sandbox token endpoint',
            'access_token_url_live' => 'Live token endpoint',
        ];

        $oauthMissing = collect($oauthRequired)
            ->filter(fn (string $label, string $key): bool => ($values[$key] ?? '') === '')
            ->values()
            ->all();

        $hasWebhookSecret = $this->hasAnyWebhookSecret($values);
        $missing = $oauthMissing;

        if (!$hasWebhookSecret) {
            $missing[] = 'Webhook signing secret (legacy, sandbox, or live)';
        }

        return [
            'ready' => $missing === [],
            'oauth_ready' => $oauthMissing === [],
            'webhook_ready' => $hasWebhookSecret,
            'values' => $values,
            'missing' => $missing,
            'oauth_missing' => $oauthMissing,
        ];
    }

    public function isConfigured(): bool
    {
        return (bool) $this->configurationStatus()['ready'];
    }

    public function isConnectReady(): bool
    {
        return (bool) $this->configurationStatus()['oauth_ready'];
    }

    public function onboardingFlowUrlForEnvironment(string $environment): string
    {
        $values = $this->partnerConfigValues();
        $environment = $this->normalizeEnvironment($environment);
        $fallback = $environment === 'live'
            ? 'https://verify.gocardless.com'
            : 'https://verify-sandbox.gocardless.com';
        $url = $environment === 'live'
            ? ($values['onboarding_base_live'] ?? $fallback)
            : ($values['onboarding_base_sandbox'] ?? $fallback);

        $normalized = trim((string) $url);

        return $normalized !== '' ? rtrim($normalized, '/') : $fallback;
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
                'status' => self::CREDITOR_VERIFICATION_STATUS_NOT_CONNECTED,
                'badge_label' => __('settings.integration.statuses.not_connected'),
                'is_ready_for_payments' => false,
                'message' => null,
                'onboarding_url' => null,
            ];
        }

        $environment = $this->normalizeEnvironment((string) $connection->environment);
        $accessToken = $this->stringOrNull($connection->access_token);
        $creditorId = $this->stringOrNull($connection->provider_creditor_id);
        $metadata = is_array($connection->metadata) ? $connection->metadata : [];
        $status = $this->normalizeVerificationStatus((string) data_get($metadata, self::CONNECTION_METADATA_VERIFICATION_STATUS, ''));
        $onboardingUrl = $this->stringOrNull(data_get($metadata, self::CONNECTION_METADATA_ONBOARDING_URL));
        $customPaymentPagesEnabled = $this->normalizeNullableBoolean(
            data_get($metadata, self::CONNECTION_METADATA_CUSTOM_PAYMENT_PAGES_ENABLED)
        );
        $schemeIdentifierTotal = $this->normalizeNullableInt(
            data_get($metadata, self::CONNECTION_METADATA_SCHEME_IDENTIFIER_TOTAL)
        );
        $activeSchemeIdentifierCount = $this->normalizeNullableInt(
            data_get($metadata, self::CONNECTION_METADATA_ACTIVE_SCHEME_IDENTIFIER_COUNT)
        );

        if (
            in_array($status, [
                self::CREDITOR_VERIFICATION_STATUS_ACTION_REQUIRED,
                self::CREDITOR_VERIFICATION_STATUS_UNKNOWN,
            ], true)
            && $onboardingUrl === null
        ) {
            $onboardingUrl = $this->onboardingFlowUrlForEnvironment($environment);
        }

        if ($accessToken === null) {
            return [
                'status' => self::CREDITOR_VERIFICATION_STATUS_ACTION_REQUIRED,
                'badge_label' => __('settings.integration.statuses.setup_required'),
                'is_ready_for_payments' => false,
                'message' => __('settings.integration.verification_messages.gocardless_missing_access_token'),
                'onboarding_url' => $onboardingUrl,
            ];
        }

        if ($creditorId === null) {
            return [
                'status' => self::CREDITOR_VERIFICATION_STATUS_ACTION_REQUIRED,
                'badge_label' => __('settings.integration.statuses.setup_required'),
                'is_ready_for_payments' => false,
                'message' => __('settings.integration.verification_messages.gocardless_missing_creditor_id'),
                'onboarding_url' => $onboardingUrl,
            ];
        }

        if ($status === self::CREDITOR_VERIFICATION_STATUS_UNKNOWN) {
            return [
                'status' => $status,
                'badge_label' => __('settings.integration.statuses.setup_pending'),
                'is_ready_for_payments' => false,
                'message' => __('settings.integration.verification_messages.gocardless_pending'),
                'onboarding_url' => $onboardingUrl,
            ];
        }

        if ($status === self::CREDITOR_VERIFICATION_STATUS_SUCCESSFUL && $customPaymentPagesEnabled === false) {
            if ($onboardingUrl === null) {
                $onboardingUrl = $this->onboardingFlowUrlForEnvironment($environment);
            }

            return [
                'status' => self::CREDITOR_VERIFICATION_STATUS_ACTION_REQUIRED,
                'badge_label' => __('settings.integration.statuses.setup_required'),
                'is_ready_for_payments' => false,
                'message' => __('settings.integration.verification_messages.gocardless_additional_onboarding'),
                'onboarding_url' => $onboardingUrl,
            ];
        }

        if (
            $status === self::CREDITOR_VERIFICATION_STATUS_SUCCESSFUL
            && $schemeIdentifierTotal !== null
            && $activeSchemeIdentifierCount !== null
            && $activeSchemeIdentifierCount <= 0
        ) {
            if ($onboardingUrl === null) {
                $onboardingUrl = $this->onboardingFlowUrlForEnvironment($environment);
            }

            return [
                'status' => self::CREDITOR_VERIFICATION_STATUS_ACTION_REQUIRED,
                'badge_label' => __('settings.integration.statuses.setup_required'),
                'is_ready_for_payments' => false,
                'message' => __('settings.integration.verification_messages.gocardless_no_active_scheme_identifiers'),
                'onboarding_url' => $onboardingUrl,
            ];
        }

        if ($status === self::CREDITOR_VERIFICATION_STATUS_SUCCESSFUL) {
            return [
                'status' => $status,
                'badge_label' => __('settings.integration.statuses.connected'),
                'is_ready_for_payments' => true,
                'message' => null,
                'onboarding_url' => $onboardingUrl,
            ];
        }

        if ($status === self::CREDITOR_VERIFICATION_STATUS_IN_REVIEW) {
            return [
                'status' => $status,
                'badge_label' => __('settings.integration.statuses.verification_in_review'),
                'is_ready_for_payments' => false,
                'message' => __('settings.integration.verification_messages.gocardless_in_review'),
                // GoCardless's verification page shows what it is checking
                // and anything it still needs from the gym.
                'onboarding_url' => $onboardingUrl ?? $this->onboardingFlowUrlForEnvironment($environment),
            ];
        }

        return [
            'status' => self::CREDITOR_VERIFICATION_STATUS_ACTION_REQUIRED,
            'badge_label' => __('settings.integration.statuses.setup_required'),
            'is_ready_for_payments' => false,
            'message' => __('settings.integration.verification_messages.gocardless_more_details_required'),
            'onboarding_url' => $onboardingUrl,
        ];
    }

    /**
     * @param  array<string, string|null>  $prefill
     */
    public function buildAuthorizationUrl(
        string $redirectUri,
        string $state,
        string $environment = 'sandbox',
        string $initialView = 'login',
        array $prefill = [],
    ): string {
        $values = $this->partnerConfigValues();
        $clientId = $values['partner_client_id'] ?? '';
        if ($clientId === '') {
            throw new RuntimeException('GoCardless partner client ID is not configured.');
        }

        $scope = $values['partner_scope'] ?? 'read_write';
        $authorizeBaseUrl = $environment === 'live'
            ? ($values['authorize_base_live'] ?? '')
            : ($values['authorize_base_sandbox'] ?? '');

        if (trim($authorizeBaseUrl) === '') {
            throw new RuntimeException('GoCardless authorize endpoint is not configured.');
        }

        $query = [
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => $scope,
            'state' => $state,
            'initial_view' => $initialView === 'signup' ? 'signup' : 'login',
        ];

        $prefill = $this->normalizeAuthorizationPrefill($prefill);
        if ($prefill !== []) {
            $query['prefill'] = $prefill;
        }

        return rtrim($authorizeBaseUrl, '/') . '?' . http_build_query($query);
    }

    /**
     * Details GoCardless can pre-fill on its sign-in and sign-up screens.
     *
     * @return array<string, string>
     */
    public function authorizationPrefillFor(Gym $gym, ?User $user): array
    {
        $givenName = trim((string) ($user?->first_name ?? ''));
        $familyName = trim((string) ($user?->last_name ?? ''));
        if ($givenName === '' && $familyName === '' && trim((string) ($user?->name ?? '')) !== '') {
            $parts = preg_split('/\s+/', trim((string) $user->name), 2) ?: [];
            $givenName = (string) ($parts[0] ?? '');
            $familyName = (string) ($parts[1] ?? '');
        }

        return $this->normalizeAuthorizationPrefill([
            'email' => (string) ($user?->email ?? ''),
            'given_name' => $givenName,
            'family_name' => $familyName,
            'organisation_name' => (string) ($gym->name ?? ''),
            'country_code' => (string) (app(PaymentProviderCountryEligibility::class)->normalizeCountryCode((string) ($gym->country ?? '')) ?? ''),
        ]);
    }

    /**
     * @param  array<string, string|null>  $prefill
     * @return array<string, string>
     */
    private function normalizeAuthorizationPrefill(array $prefill): array
    {
        $allowed = ['email', 'given_name', 'family_name', 'organisation_name', 'country_code'];
        $clean = [];
        foreach ($allowed as $key) {
            $value = trim((string) ($prefill[$key] ?? ''));
            if ($value === '') {
                continue;
            }
            if ($key === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            if ($key === 'country_code') {
                $value = strtoupper($value);
                if (!preg_match('/^[A-Z]{2}$/', $value)) {
                    continue;
                }
            }
            $clean[$key] = mb_substr($value, 0, 255);
        }

        return $clean;
    }

    /**
     * @return array<string, mixed>
     */
    public function exchangeCodeForToken(string $code, string $redirectUri, string $environment = 'sandbox'): array
    {
        $values = $this->partnerConfigValues();
        $clientId = $values['partner_client_id'] ?? '';
        $clientSecret = $values['partner_client_secret'] ?? '';

        if ($clientId === '' || $clientSecret === '') {
            throw new RuntimeException('GoCardless partner credentials are not configured.');
        }

        $tokenUrl = $environment === 'live'
            ? ($values['access_token_url_live'] ?? '')
            : ($values['access_token_url_sandbox'] ?? '');

        if (trim($tokenUrl) === '') {
            throw new RuntimeException('GoCardless token endpoint is not configured.');
        }

        $response = Http::asForm()
            ->acceptJson()
            ->post($tokenUrl, [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $redirectUri,
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
            ]);

        if ($response->failed()) {
            throw new RuntimeException('GoCardless token exchange failed.');
        }

        $payload = $response->json();

        return is_array($payload) ? $payload : [];
    }

    /**
     * @param array<string, mixed> $tokenPayload
     */
    public function persistConnection(Gym $gym, string $environment, array $tokenPayload): GymPaymentConnection
    {
        GymPaymentConnection::requireStorage();

        $accessToken = $this->stringOrNull($tokenPayload['access_token'] ?? null);
        $organisationId = $this->firstNonEmptyString([
            $tokenPayload['organisation_id'] ?? null,
            data_get($tokenPayload, 'links.organisation'),
        ]);
        $creditorId = $this->firstNonEmptyString([
            $tokenPayload['creditor_id'] ?? null,
            data_get($tokenPayload, 'creditor_id'),
            data_get($tokenPayload, 'creditor.id'),
            data_get($tokenPayload, 'links.creditor'),
        ]);

        if ($creditorId === null) {
            $creditorId = $this->resolveCreditorIdViaApi($accessToken, $environment, $organisationId);
        }

        $alreadyConnected = GymPaymentConnection::query()
            ->where('gym_id', $gym->id)
            ->where('provider', 'gocardless')
            ->where('status', 'connected')
            ->exists();

        $connection = GymPaymentConnection::query()->updateOrCreate(
            [
                'gym_id' => $gym->id,
                'provider' => 'gocardless',
            ],
            [
                'environment' => $environment,
                'status' => 'connected',
                'provider_account_id' => $this->stringOrNull($tokenPayload['merchant_id'] ?? $tokenPayload['account_id'] ?? null),
                'provider_organisation_id' => $organisationId,
                'provider_creditor_id' => $creditorId,
                'access_token' => $accessToken,
                'refresh_token' => $this->stringOrNull($tokenPayload['refresh_token'] ?? null),
                'token_expires_at' => isset($tokenPayload['expires_in']) && is_numeric($tokenPayload['expires_in'])
                    ? now()->addSeconds((int) $tokenPayload['expires_in'])
                    : null,
                'connected_at' => now(),
                'last_verified_at' => now(),
                'metadata' => [
                    'scope' => $tokenPayload['scope'] ?? null,
                    'token_type' => $tokenPayload['token_type'] ?? null,
                    'partner_user_reference' => (string) Str::uuid(),
                ],
            ]
        );

        $this->clearLegacySettings($gym);

        // Connecting again on a connection that was already live leaves the
        // owner's own on/off choice alone.
        if (! $alreadyConnected) {
            app(GymPaymentMethods::class)->switchOnAfterConnecting($gym, GymPaymentMethods::GOCARDLESS);
        }

        return $this->refreshConnectionVerificationStatus($connection);
    }

    public function refreshConnectionVerificationStatus(GymPaymentConnection $connection): GymPaymentConnection
    {
        if ((string) $connection->status !== 'connected') {
            return $connection;
        }

        $accessToken = $this->stringOrNull($connection->access_token);
        if ($accessToken === null) {
            return $connection;
        }

        $environment = $this->normalizeEnvironment((string) $connection->environment);
        $creditor = $this->resolveCreditorPayloadViaApi(
            $accessToken,
            $environment,
            $this->stringOrNull($connection->provider_creditor_id),
            $this->stringOrNull($connection->provider_organisation_id)
        );

        if ($creditor === null) {
            return $connection;
        }

        $resolvedCreditorId = $this->firstNonEmptyString([
            data_get($creditor, 'id'),
            data_get($creditor, 'creditor_id'),
        ]);
        $verificationStatus = $this->normalizeVerificationStatus(
            $this->firstNonEmptyString([
                data_get($creditor, 'verification_status'),
                data_get($creditor, 'verification.status'),
            ]) ?? ''
        );
        $customPaymentPagesEnabled = $this->normalizeNullableBoolean(
            data_get($creditor, 'custom_payment_pages_enabled')
        );
        if ($customPaymentPagesEnabled === null) {
            $customPaymentPagesEnabled = $this->normalizeNullableBoolean(
                data_get($creditor, 'custom_payment_pages.enabled')
            );
        }
        [$schemeIdentifiersPresent, $schemeIdentifierTotal, $activeSchemeIdentifierCount] = $this->extractSchemeIdentifierStats($creditor);

        $metadata = is_array($connection->metadata) ? $connection->metadata : [];
        $metadata[self::CONNECTION_METADATA_VERIFICATION_STATUS] = $verificationStatus;
        $metadata[self::CONNECTION_METADATA_VERIFICATION_CHECKED_AT] = now()->toIso8601String();
        if ($customPaymentPagesEnabled !== null) {
            $metadata[self::CONNECTION_METADATA_CUSTOM_PAYMENT_PAGES_ENABLED] = $customPaymentPagesEnabled;
        }
        if ($schemeIdentifiersPresent) {
            $metadata[self::CONNECTION_METADATA_SCHEME_IDENTIFIER_TOTAL] = $schemeIdentifierTotal;
            $metadata[self::CONNECTION_METADATA_ACTIVE_SCHEME_IDENTIFIER_COUNT] = $activeSchemeIdentifierCount;
        }

        if ($verificationStatus === self::CREDITOR_VERIFICATION_STATUS_ACTION_REQUIRED) {
            $metadata[self::CONNECTION_METADATA_ONBOARDING_URL] = $this->onboardingFlowUrlForEnvironment($environment);
        } else {
            unset($metadata[self::CONNECTION_METADATA_ONBOARDING_URL]);
        }

        $updates = [
            'metadata' => $metadata,
            'last_verified_at' => now(),
        ];

        if ($resolvedCreditorId !== null) {
            $updates['provider_creditor_id'] = $resolvedCreditorId;
        }

        $connection->forceFill($updates)->save();

        return $connection->fresh() ?? $connection;
    }

    /**
     * Re-read the creditor's verification status when the saved copy is more
     * than a few minutes old. If GoCardless no longer accepts the token, the
     * connection is marked revoked instead of staying "connected".
     */
    public function refreshConnectionVerificationStatusIfStale(GymPaymentConnection $connection, int $maxAgeSeconds = 300): GymPaymentConnection
    {
        if ((string) $connection->status !== 'connected') {
            return $connection;
        }

        $checkedAt = data_get($connection->metadata, self::CONNECTION_METADATA_VERIFICATION_CHECKED_AT);
        if (is_string($checkedAt) && $checkedAt !== '') {
            try {
                if (Carbon::parse($checkedAt)->greaterThan(now()->subSeconds($maxAgeSeconds))) {
                    return $connection;
                }
            } catch (Throwable) {
                // An unreadable timestamp is treated as stale.
            }
        }

        $previousCheckedAt = $checkedAt;

        try {
            $connection = $this->refreshConnectionVerificationStatus($connection);
        } catch (Throwable $e) {
            Log::warning('GoCardless verification refresh failed.', [
                'gym_id' => $connection->gym_id,
                'error' => $e->getMessage(),
            ]);

            return $connection;
        }

        // The creditor lookup did not succeed; find out whether the token is gone.
        if (data_get($connection->metadata, self::CONNECTION_METADATA_VERIFICATION_CHECKED_AT) === $previousCheckedAt) {
            $inspection = $this->inspectConnectionAccessToken($connection);
            if (($inspection['checked'] ?? false) && ($inspection['active'] ?? null) === false) {
                return $this->markConnectionRevoked($connection, 'token_inactive');
            }
        }

        return $connection;
    }

    /**
     * The gym removed this app's access from its GoCardless account (or the
     * token stopped working). Nothing can be collected until it reconnects.
     */
    public function markConnectionRevoked(GymPaymentConnection $connection, string $reason): GymPaymentConnection
    {
        if ((string) $connection->status === 'revoked') {
            return $connection;
        }

        $metadata = is_array($connection->metadata) ? $connection->metadata : [];
        $metadata['revoked_at'] = now()->toIso8601String();
        $metadata['revoked_reason'] = $reason;

        $connection->forceFill([
            'status' => 'revoked',
            'access_token' => null,
            'refresh_token' => null,
            'token_expires_at' => null,
            'metadata' => $metadata,
        ])->save();

        Log::warning('GoCardless connection access revoked.', [
            'gym_id' => $connection->gym_id,
            'organisation_id' => $connection->provider_organisation_id,
            'reason' => $reason,
        ]);

        return $connection->fresh() ?? $connection;
    }

    public function ensureConnectionCreditorId(GymPaymentConnection $connection): GymPaymentConnection
    {
        $existing = $this->stringOrNull($connection->provider_creditor_id);
        if ($existing !== null) {
            return $connection;
        }

        $resolved = $this->resolveCreditorIdViaApi(
            $this->stringOrNull($connection->access_token),
            $this->normalizeEnvironment((string) $connection->environment),
            $this->stringOrNull($connection->provider_organisation_id)
        );

        if ($resolved === null) {
            return $connection;
        }

        $connection->forceFill([
            'provider_creditor_id' => $resolved,
            'last_verified_at' => now(),
        ])->save();

        return $connection->fresh() ?? $connection;
    }

    public function disconnect(Gym $gym): void
    {
        GymPaymentConnection::requireStorage();

        $connection = GymPaymentConnection::query()
            ->where('gym_id', $gym->id)
            ->where('provider', 'gocardless')
            ->first();

        if ($connection instanceof GymPaymentConnection) {
            $this->revokeConnectionAccessTokenOrFail($connection);
        }

        GymPaymentConnection::query()
            ->where('gym_id', $gym->id)
            ->where('provider', 'gocardless')
            ->update([
                'status' => 'disconnected',
                'access_token' => null,
                'refresh_token' => null,
                'token_expires_at' => null,
                'last_sync_at' => null,
            ]);

        $this->clearLegacySettings($gym);
    }

    /**
     * @return array{
     *     checked: bool,
     *     active: ?bool,
     *     organisation_id: ?string,
     *     scope: ?string,
     *     error: ?string
     * }
     */
    public function inspectConnectionAccessToken(GymPaymentConnection $connection): array
    {
        $accessToken = $this->stringOrNull($connection->access_token);
        if ($accessToken === null) {
            return [
                'checked' => false,
                'active' => null,
                'organisation_id' => null,
                'scope' => null,
                'error' => null,
            ];
        }

        try {
            $payload = $this->introspectPartnerAccessTokenOrFail(
                $accessToken,
                $this->normalizeEnvironment((string) $connection->environment)
            );
        } catch (RuntimeException $e) {
            return [
                'checked' => true,
                'active' => null,
                'organisation_id' => null,
                'scope' => null,
                'error' => $e->getMessage(),
            ];
        }

        return [
            'checked' => true,
            'active' => array_key_exists('active', $payload) ? (bool) $payload['active'] : null,
            'organisation_id' => $this->stringOrNull($payload['organisation_id'] ?? null),
            'scope' => $this->stringOrNull($payload['scope'] ?? null),
            'error' => null,
        ];
    }

    private function stringOrNull(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value !== '' ? $value : null;
    }

    /**
     * @param  array<int, mixed>  $values
     */
    private function firstNonEmptyString(array $values): ?string
    {
        foreach ($values as $value) {
            $normalized = $this->stringOrNull($value);
            if ($normalized !== null) {
                return $normalized;
            }
        }

        return null;
    }

    private function normalizeEnvironment(string $environment): string
    {
        $environment = strtolower(trim($environment));

        return $environment === 'live' ? 'live' : 'sandbox';
    }

    private function revokeConnectionAccessTokenOrFail(GymPaymentConnection $connection): void
    {
        $accessToken = $this->stringOrNull($connection->access_token);
        if ($accessToken === null) {
            return;
        }

        $environment = $this->normalizeEnvironment((string) $connection->environment);
        $payload = $this->introspectPartnerAccessTokenOrFail($accessToken, $environment);
        $isActive = array_key_exists('active', $payload) ? (bool) $payload['active'] : null;

        if ($isActive === false) {
            return;
        }

        $this->revokePartnerAccessTokenOrFail($accessToken, $environment);
    }

    /**
     * @return array<string, mixed>
     */
    private function introspectPartnerAccessTokenOrFail(string $accessToken, string $environment): array
    {
        [$clientId, $clientSecret] = $this->partnerOAuthCredentialsOrFail();
        $endpoint = $this->partnerOAuthEndpointForEnvironment($environment, 'introspect');

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(12)
                ->withBasicAuth($clientId, $clientSecret)
                ->post($endpoint, [
                    'token' => $accessToken,
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                ]);
        } catch (Throwable $e) {
            throw new RuntimeException('GoCardless token check failed: unable to reach the partner introspection endpoint.');
        }

        if (!$response->successful()) {
            $message = $this->oauthErrorMessage($response);
            throw new RuntimeException(
                'GoCardless token check failed (HTTP ' . $response->status() . ')' . ($message !== '' ? ': ' . $message : '.')
            );
        }

        $payload = $response->json();

        if (!is_array($payload)) {
            throw new RuntimeException('GoCardless token check failed: received an invalid JSON payload.');
        }

        return $payload;
    }

    private function revokePartnerAccessTokenOrFail(string $accessToken, string $environment): void
    {
        [$clientId, $clientSecret] = $this->partnerOAuthCredentialsOrFail();
        $endpoint = $this->partnerOAuthEndpointForEnvironment($environment, 'revoke');

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(12)
                ->withBasicAuth($clientId, $clientSecret)
                ->post($endpoint, [
                    'token' => $accessToken,
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                ]);
        } catch (Throwable $e) {
            throw new RuntimeException('GoCardless disconnect failed: unable to reach the partner revoke endpoint.');
        }

        if ($response->successful()) {
            return;
        }

        $message = $this->oauthErrorMessage($response);

        throw new RuntimeException(
            'GoCardless disconnect failed (HTTP ' . $response->status() . ')' . ($message !== '' ? ': ' . $message : '.')
        );
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function partnerOAuthCredentialsOrFail(): array
    {
        $values = $this->partnerConfigValues();
        $clientId = trim((string) ($values['partner_client_id'] ?? ''));
        $clientSecret = trim((string) ($values['partner_client_secret'] ?? ''));

        if ($clientId === '' || $clientSecret === '') {
            throw new RuntimeException('GoCardless disconnect is blocked: platform partner OAuth credentials are missing.');
        }

        return [$clientId, $clientSecret];
    }

    private function partnerOAuthEndpointForEnvironment(string $environment, string $operation): string
    {
        $values = $this->partnerConfigValues();
        $tokenEndpoint = $environment === 'live'
            ? trim((string) ($values['access_token_url_live'] ?? ''))
            : trim((string) ($values['access_token_url_sandbox'] ?? ''));

        if ($tokenEndpoint === '') {
            throw new RuntimeException('GoCardless disconnect is blocked: partner token endpoint is missing.');
        }

        $origin = $this->originFromUrl($tokenEndpoint);
        if ($origin === null) {
            throw new RuntimeException('GoCardless disconnect is blocked: partner token endpoint is invalid.');
        }

        return rtrim($origin, '/') . '/oauth/' . trim($operation, '/');
    }

    private function originFromUrl(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts)) {
            return null;
        }

        $scheme = strtolower(trim((string) ($parts['scheme'] ?? '')));
        $host = strtolower(trim((string) ($parts['host'] ?? '')));

        if ($scheme === '' || $host === '') {
            return null;
        }

        $origin = $scheme . '://' . $host;

        if (isset($parts['port']) && is_numeric($parts['port'])) {
            $origin .= ':' . (int) $parts['port'];
        }

        return $origin;
    }

    private function oauthErrorMessage(Response $response): string
    {
        $message = trim((string) (
            $response->json('error_description')
            ?? $response->json('error.message')
            ?? $response->json('errors.0.message')
            ?? ''
        ));

        if ($message !== '') {
            return $message;
        }

        $body = trim((string) $response->body());

        return mb_substr($body, 0, 240);
    }

    private function goCardlessApiBaseUrlForEnvironment(string $environment): string
    {
        $sandboxUrl = trim((string) config('services.gocardless.api_base_sandbox', 'https://api-sandbox.gocardless.com'));
        $liveUrl = trim((string) config('services.gocardless.api_base_live', 'https://api.gocardless.com'));

        return $environment === 'live' ? $liveUrl : $sandboxUrl;
    }

    private function resolveCreditorIdViaApi(?string $accessToken, string $environment, ?string $organisationId = null): ?string
    {
        $creditor = $this->resolveCreditorPayloadViaApi($accessToken, $environment, null, $organisationId);
        if (!is_array($creditor)) {
            return null;
        }

        return $this->firstNonEmptyString([
            data_get($creditor, 'id'),
            data_get($creditor, 'creditor_id'),
        ]);
    }

    private function resolveCreditorPayloadViaApi(
        ?string $accessToken,
        string $environment,
        ?string $creditorId = null,
        ?string $organisationId = null,
    ): ?array {
        if ($accessToken === null) {
            return null;
        }

        $baseUrl = rtrim($this->goCardlessApiBaseUrlForEnvironment($environment), '/');
        if ($baseUrl === '') {
            return null;
        }

        if ($creditorId !== null) {
            try {
                $response = Http::acceptJson()
                    ->timeout(12)
                    ->withToken($accessToken)
                    ->withHeaders([
                        'GoCardless-Version' => '2015-07-06',
                    ])
                    ->get($baseUrl . '/creditors/' . urlencode($creditorId));
            } catch (Throwable) {
                $response = null;
            }

            if ($response !== null && $response->ok()) {
                $resolved = $this->extractCreditorFromPayload($response->json(), $organisationId);
                if ($resolved !== null) {
                    return $resolved;
                }
            }
        }

        $queries = [['limit' => 1]];
        if ($organisationId !== null) {
            array_unshift($queries, ['limit' => 1, 'organisation' => $organisationId]);
        }

        foreach ($queries as $query) {
            try {
                $response = Http::acceptJson()
                    ->timeout(12)
                    ->withToken($accessToken)
                    ->withHeaders([
                        'GoCardless-Version' => '2015-07-06',
                    ])
                    ->get($baseUrl . '/creditors', $query);
            } catch (Throwable) {
                continue;
            }

            if (!$response->ok()) {
                continue;
            }

            $resolved = $this->extractCreditorFromPayload($response->json(), $organisationId);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        return null;
    }

    private function extractCreditorFromPayload(mixed $payload, ?string $organisationId = null): ?array
    {
        if (!is_array($payload)) {
            return null;
        }

        $creditors = data_get($payload, 'creditors');
        if (!is_array($creditors)) {
            return null;
        }

        if (!array_is_list($creditors)) {
            return $creditors;
        }

        if ($organisationId !== null) {
            foreach ($creditors as $creditor) {
                if (!is_array($creditor)) {
                    continue;
                }

                $candidateOrganisationId = $this->firstNonEmptyString([
                    data_get($creditor, 'links.organisation'),
                    data_get($creditor, 'organisation'),
                    data_get($creditor, 'organisation_id'),
                ]);

                if ($candidateOrganisationId === null || $candidateOrganisationId !== $organisationId) {
                    continue;
                }

                $candidateCreditorId = $this->firstNonEmptyString([
                    data_get($creditor, 'id'),
                    data_get($creditor, 'creditor_id'),
                ]);

                if ($candidateCreditorId !== null) {
                    return $creditor;
                }
            }
        }

        foreach ($creditors as $creditor) {
            if (!is_array($creditor)) {
                continue;
            }

            $candidateCreditorId = $this->firstNonEmptyString([
                data_get($creditor, 'id'),
                data_get($creditor, 'creditor_id'),
            ]);

            if ($candidateCreditorId !== null) {
                return $creditor;
            }
        }

        return null;
    }

    private function normalizeVerificationStatus(string $status): string
    {
        $status = strtolower(trim($status));

        return match ($status) {
            self::CREDITOR_VERIFICATION_STATUS_SUCCESSFUL => self::CREDITOR_VERIFICATION_STATUS_SUCCESSFUL,
            self::CREDITOR_VERIFICATION_STATUS_IN_REVIEW => self::CREDITOR_VERIFICATION_STATUS_IN_REVIEW,
            self::CREDITOR_VERIFICATION_STATUS_ACTION_REQUIRED => self::CREDITOR_VERIFICATION_STATUS_ACTION_REQUIRED,
            default => self::CREDITOR_VERIFICATION_STATUS_UNKNOWN,
        };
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

    /**
     * @return array{0: bool, 1: int, 2: int}
     */
    private function extractSchemeIdentifierStats(array $creditor): array
    {
        $schemeIdentifiers = data_get($creditor, 'scheme_identifiers');
        if (!is_array($schemeIdentifiers)) {
            return [false, 0, 0];
        }

        if (!array_is_list($schemeIdentifiers)) {
            $schemeIdentifiers = [$schemeIdentifiers];
        }

        $total = count($schemeIdentifiers);
        $active = 0;

        foreach ($schemeIdentifiers as $identifier) {
            $status = strtolower(trim((string) data_get($identifier, 'status', 'active')));
            if ($status === '' || $status === 'active') {
                $active++;
            }
        }

        return [true, $total, $active];
    }

    private function normalizeNullableInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) $value;
        }

        if (is_string($value) && trim($value) !== '' && is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }

    private function clearLegacySettings(Gym $gym): void
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $legacySettings = data_get($settings, 'integrations.gocardless');

        if (!is_array($legacySettings)) {
            return;
        }

        data_forget($settings, 'integrations.gocardless.access_token');
        data_forget($settings, 'integrations.gocardless.sandbox');
        data_forget($settings, 'integrations.gocardless.webhook_secret');

        $remaining = data_get($settings, 'integrations.gocardless');
        if (is_array($remaining) && $remaining === []) {
            data_forget($settings, 'integrations.gocardless');
        }

        $integrations = data_get($settings, 'integrations');
        if (is_array($integrations) && $integrations === []) {
            data_forget($settings, 'integrations');
        }

        $gym->forceFill(['settings' => $settings])->save();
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
        return [
            'partner_client_id' => $this->readSettingOrConfig('services.gocardless.partner_client_id', ''),
            'partner_client_secret' => $this->readSettingOrConfig('services.gocardless.partner_client_secret', ''),
            'partner_scope' => $this->readSettingOrConfig('services.gocardless.partner_scope', 'read_write'),
            'webhook_secret' => $this->readSettingOrConfig('services.gocardless.webhook_secret', ''),
            'webhook_secret_sandbox' => $this->readSettingOrConfig('services.gocardless.webhook_secret_sandbox', ''),
            'webhook_secret_live' => $this->readSettingOrConfig('services.gocardless.webhook_secret_live', ''),
            'authorize_base_sandbox' => $this->readSettingOrConfig('services.gocardless.authorize_base_sandbox', 'https://connect-sandbox.gocardless.com/oauth/authorize'),
            'authorize_base_live' => $this->readSettingOrConfig('services.gocardless.authorize_base_live', 'https://connect.gocardless.com/oauth/authorize'),
            'access_token_url_sandbox' => $this->readSettingOrConfig('services.gocardless.access_token_url_sandbox', 'https://connect-sandbox.gocardless.com/oauth/access_token'),
            'access_token_url_live' => $this->readSettingOrConfig('services.gocardless.access_token_url_live', 'https://connect.gocardless.com/oauth/access_token'),
            'onboarding_base_sandbox' => $this->readSettingOrConfig('services.gocardless.onboarding_base_sandbox', 'https://verify-sandbox.gocardless.com'),
            'onboarding_base_live' => $this->readSettingOrConfig('services.gocardless.onboarding_base_live', 'https://verify.gocardless.com'),
            'app_fees_enabled' => $this->readSettingOrConfig('services.gocardless.app_fees_enabled', '0'),
            'app_fee_percent' => $this->readSettingOrConfig('services.gocardless.app_fee_percent', '0'),
            'app_fee_fixed_minor' => $this->readSettingOrConfig('services.gocardless.app_fee_fixed_minor', '0'),
            'app_fee_max_minor' => $this->readSettingOrConfig('services.gocardless.app_fee_max_minor', '0'),
            'success_plus_enabled' => $this->readSettingOrConfig('services.gocardless.success_plus_enabled', '0'),
            'protect_plus_enabled' => $this->readSettingOrConfig('services.gocardless.protect_plus_enabled', '0'),
            'protect_plus_mandate_verify' => $this->readSettingOrConfig('services.gocardless.protect_plus_mandate_verify', 'recommended'),
            'outbound_payments_enabled' => $this->readSettingOrConfig('services.gocardless.outbound_payments_enabled', '0'),
        ];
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
            'access_token_url_sandbox',
            'access_token_url_live',
        ] as $requiredKey) {
            if (trim((string) ($values[$requiredKey] ?? '')) === '') {
                return true;
            }
        }

        return !$this->hasAnyWebhookSecret($values);
    }

    private function syncPartnerConfigFromAdmin(): bool
    {
        $this->attemptedAdminConfigSync = true;

        try {
            $response = $this->serverConnector
                ->toAdmin()
                ->timeout(15)
                ->get('/api/internal/config/gocardless');
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch GoCardless partner config from admin node', [
                'message' => $e->getMessage(),
            ]);

            return false;
        }

        if (!$response->successful() || !(bool) $response->json('success')) {
            Log::warning('Admin node returned non-success GoCardless partner config response', [
                'status' => $response->status(),
                'message' => (string) ($response->json('message') ?? 'unknown error'),
            ]);

            return false;
        }

        $settingsPayload = $response->json('settings');
        if (!is_array($settingsPayload)) {
            Log::warning('Admin node GoCardless partner config response missing settings payload');

            return false;
        }

        $settingsUpdates = $this->normalizePartnerSettingsPayload($settingsPayload);
        if ($settingsUpdates === []) {
            return false;
        }

        try {
            foreach ($settingsUpdates as $key => $value) {
                $type = in_array($key, self::ENCRYPTED_PARTNER_SETTING_KEYS, true) ? 'encrypted' : 'string';
                Setting::set($key, $value, $type);
            }

            config($settingsUpdates);
        } catch (\Throwable $e) {
            Log::warning('Failed to persist GoCardless partner config fetched from admin node', [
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
    private function normalizePartnerSettingsPayload(array $payload): array
    {
        $settings = [];

        foreach (array_keys(self::PARTNER_SETTING_DEFAULTS) as $key) {
            $value = (string) (self::PARTNER_SETTING_DEFAULTS[$key] ?? '');
            if (array_key_exists($key, $payload)) {
                $raw = $payload[$key];
                $value = is_scalar($raw) ? trim((string) $raw) : '';
            } else {
                $nested = data_get($payload, $key);
                if (is_scalar($nested)) {
                    $value = trim((string) $nested);
                }
            }

            $settings[$key] = $value;
        }

        return $settings;
    }

    private function readSettingOrConfig(string $key, string $default = ''): string
    {
        $isClientNode = (string) config('cluster.node_role', 'admin') !== 'admin';

        try {
            $hasSetting = Setting::query()
                ->where('key', $key)
                ->exists();

            if ($hasSetting) {
                return trim((string) Setting::get($key, ''));
            }
        } catch (\Throwable) {
            // Ignore DB/read failures.
        }

        // Client nodes must not silently fall back to local env/config values.
        // They must sync canonical partner config from the admin node.
        if ($isClientNode) {
            return '';
        }

        return trim((string) config($key, $default));
    }

    /**
     * @param  array<string, string>  $values
     */
    private function hasAnyWebhookSecret(array $values): bool
    {
        foreach ([
            'webhook_secret',
            'webhook_secret_sandbox',
            'webhook_secret_live',
        ] as $key) {
            if (trim((string) ($values[$key] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }
}
