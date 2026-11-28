<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Support\Payments\GymPaymentMethods;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Throwable;

/**
 * Stripe accounts the platform creates on a gym's behalf.
 *
 * StripePartnerService covers the other route in: the owner presses Connect,
 * signs in to a Stripe account they already have and hands back an access
 * token. Here the platform creates the account itself through the Accounts v2
 * API, then sends the owner to a Stripe-hosted page to supply the business
 * and identity details Stripe needs before it will let the account take money.
 *
 * Both routes end up in the same gym_payment_connections row, so everything
 * that already asks "has this gym got Stripe connected?" keeps working. What
 * differs is connection_type: an account created here has no access token,
 * because the platform key plus a Stripe-Account header is what charges it.
 */
class StripeConnectedAccountService
{
    public const CONNECTION_TYPE_OAUTH = 'oauth';

    public const CONNECTION_TYPE_PLATFORM = 'platform_managed';

    /**
     * The configurations returned with a freshly created account. Merchant is
     * what lets the gym take card payments; customer is what lets the platform
     * bill the gym; recipient carries the balance and payout capabilities.
     *
     * @var array<int, string>
     */
    protected const ACCOUNT_INCLUDES = [
        'configuration.merchant',
        'configuration.recipient',
        'configuration.customer',
        'identity',
        'defaults',
    ];

    /**
     * Onboarding collects both at once, so the gym comes back able to take
     * payments and able to be billed.
     *
     * @var array<int, string>
     */
    protected const ONBOARDING_CONFIGURATIONS = ['merchant', 'customer'];

    public function __construct(
        protected StripeBillingConfigService $billingConfig,
    ) {}

    /**
     * Whether this node can create platform-managed accounts at all: the
     * feature has to be switched on and a platform secret key has to resolve.
     */
    public function isEnabled(): bool
    {
        if (!(bool) config('services.stripe_accounts.enabled', false)) {
            return false;
        }

        return $this->platformSecret() !== '';
    }

    public function connectionForGym(Gym $gym): ?GymPaymentConnection
    {
        return GymPaymentConnection::findForGym((int) $gym->id, 'stripe');
    }

    public function findConnectionByAccountId(string $accountId): ?GymPaymentConnection
    {
        $accountId = trim($accountId);
        if ($accountId === '' || !GymPaymentConnection::storageReady()) {
            return null;
        }

        return GymPaymentConnection::query()
            ->where('provider', 'stripe')
            ->where('connection_type', self::CONNECTION_TYPE_PLATFORM)
            ->where('provider_account_id', $accountId)
            ->first();
    }

    public static function isPlatformManaged(?GymPaymentConnection $connection): bool
    {
        return $connection !== null
            && (string) ($connection->connection_type ?? self::CONNECTION_TYPE_OAUTH) === self::CONNECTION_TYPE_PLATFORM;
    }

    /**
     * Create the gym's Stripe account and record it.
     *
     * A gym that already has an account keeps it — a second one would split
     * its takings across two places. If that account was disconnected, this
     * reconnects it rather than stranding the owner: the account still exists
     * at Stripe, so there is nothing to create and everything to restore.
     */
    public function createAccountForGym(Gym $gym): GymPaymentConnection
    {
        GymPaymentConnection::requireStorage();

        if (!$this->isEnabled()) {
            throw new RuntimeException('Stripe account creation is switched off on this node, or the platform Stripe key is missing.');
        }

        $existing = $this->connectionForGym($gym);

        // An account of the owner's own that they have disconnected no longer
        // counts. Disconnect leaves its id on the row, and that alone must not
        // stop the platform creating one.
        $ownAccountDisconnected = $existing instanceof GymPaymentConnection
            && !self::isPlatformManaged($existing)
            && (string) $existing->status === 'disconnected';

        if ($existing instanceof GymPaymentConnection && trim((string) $existing->provider_account_id) !== '' && !$ownAccountDisconnected) {
            if (!self::isPlatformManaged($existing)) {
                throw new RuntimeException('This gym is connected to a Stripe account of its own. Disconnect that first.');
            }

            if ((string) $existing->status !== 'connected') {
                $existing->forceFill([
                    'status' => 'connected',
                    'connected_at' => $existing->connected_at ?? now(),
                ])->save();

                app(GymPaymentMethods::class)->switchOnAfterConnecting($gym, GymPaymentMethods::STRIPE);
            }

            return $this->refreshAccountStatus($existing);
        }

        $contactEmail = trim((string) ($gym->email ?? ''));
        if ($contactEmail === '') {
            throw new RuntimeException('Add a contact email address for this gym before creating its Stripe account.');
        }

        try {
            $account = $this->client()->v2->core->accounts->create($this->accountPayload($gym));
        } catch (ApiErrorException $e) {
            throw new RuntimeException('Stripe could not create this gym\'s account: ' . $this->readableApiError($e));
        } catch (Throwable $e) {
            Log::warning('Stripe account creation failed', [
                'gym_id' => $gym->id,
                'error' => $e->getMessage(),
            ]);

            throw new RuntimeException('Stripe could not create this gym\'s account. Try again in a moment.');
        }

        $accountId = trim((string) ($account->id ?? ''));
        if ($accountId === '') {
            throw new RuntimeException('Stripe created an account without returning its ID.');
        }

        $connection = GymPaymentConnection::query()->updateOrCreate(
            [
                'gym_id' => (int) $gym->id,
                'provider' => 'stripe',
            ],
            [
                'connection_type' => self::CONNECTION_TYPE_PLATFORM,
                'environment' => $this->environment(),
                'status' => 'connected',
                'provider_account_id' => $accountId,
                'access_token' => null,
                'refresh_token' => null,
                'token_expires_at' => null,
                'connected_at' => now(),
                'last_verified_at' => now(),
                'metadata' => $this->metadataFromAccount($account, []),
            ]
        );

        app(GymPaymentMethods::class)->switchOnAfterConnecting($gym, GymPaymentMethods::STRIPE);

        return $this->syncFromAccount($connection, $account);
    }

    /**
     * A single-use URL that takes the owner through Stripe's own onboarding
     * flow. Stripe expires these quickly, so mint one per visit rather than
     * storing it and handing the same link out twice.
     */
    public function createOnboardingLink(GymPaymentConnection $connection, string $returnUrl, string $refreshUrl): string
    {
        $accountId = trim((string) ($connection->provider_account_id ?? ''));
        if ($accountId === '') {
            throw new RuntimeException('This gym has no Stripe account to onboard yet.');
        }

        try {
            $link = $this->client()->v2->core->accountLinks->create([
                'account' => $accountId,
                'use_case' => [
                    'type' => 'account_onboarding',
                    'account_onboarding' => [
                        'configurations' => self::ONBOARDING_CONFIGURATIONS,
                        'refresh_url' => $refreshUrl,
                        'return_url' => $returnUrl,
                    ],
                ],
            ]);
        } catch (ApiErrorException $e) {
            throw new RuntimeException('Stripe could not start onboarding: ' . $this->readableApiError($e));
        } catch (Throwable $e) {
            Log::warning('Stripe account link creation failed', [
                'gym_id' => $connection->gym_id,
                'account' => $accountId,
                'error' => $e->getMessage(),
            ]);

            throw new RuntimeException('Stripe could not start onboarding. Try again in a moment.');
        }

        $url = trim((string) ($link->url ?? ''));
        if ($url === '') {
            throw new RuntimeException('Stripe returned an onboarding link without a URL.');
        }

        $metadata = is_array($connection->metadata) ? $connection->metadata : [];
        $metadata['onboarding_url'] = $url;
        $metadata['onboarding_started_at'] = now()->toIso8601String();

        $connection->forceFill(['metadata' => $metadata])->save();

        return $url;
    }

    /**
     * Re-read the account from Stripe and write what it says onto the
     * connection. Called after onboarding and whenever Stripe tells us a
     * capability changed.
     */
    public function refreshAccountStatus(GymPaymentConnection $connection): GymPaymentConnection
    {
        $accountId = trim((string) ($connection->provider_account_id ?? ''));
        if ($accountId === '' || !self::isPlatformManaged($connection)) {
            return $connection;
        }

        try {
            return $this->readAccountStatus($connection);
        } catch (Throwable $e) {
            Log::warning('Stripe account status refresh failed', [
                'gym_id' => $connection->gym_id,
                'account' => $accountId,
                'error' => $e->getMessage(),
            ]);

            return $connection;
        }
    }

    /**
     * The same read, for a caller that has to know when it failed: the
     * "Test integration" button reports the failure rather than passing on
     * what was stored last time.
     *
     * @throws Throwable when Stripe could not be read
     */
    public function readAccountStatus(GymPaymentConnection $connection): GymPaymentConnection
    {
        $account = $this->client()->v2->core->accounts->retrieve(
            trim((string) ($connection->provider_account_id ?? '')),
            ['include' => self::ACCOUNT_INCLUDES]
        );

        return $this->syncFromAccount($connection, $account);
    }

    /**
     * Write an account object onto the connection. Kept separate from the
     * fetch so a webhook that already holds the account can reuse it.
     */
    public function syncFromAccount(GymPaymentConnection $connection, object $account): GymPaymentConnection
    {
        $existing = is_array($connection->metadata) ? $connection->metadata : [];

        $connection->forceFill([
            'metadata' => $this->metadataFromAccount($account, $existing),
            'last_verified_at' => now(),
        ])->save();

        return $connection->fresh() ?? $connection;
    }

    /**
     * The account Stripe is asked to create, filled in from the gym record.
     *
     * @return array<string, mixed>
     */
    protected function accountPayload(Gym $gym): array
    {
        // Ask for the two capabilities the gym needs: taking cards, and
        // holding a Stripe balance. Without the first the account exists but
        // refuses every payment; without the second there is no balance for
        // the platform subscription to come out of.
        $merchant = [
            'capabilities' => [
                'card_payments' => ['requested' => true],
            ],
        ];

        $recipient = [
            'capabilities' => [
                'stripe_balance' => [
                    'stripe_transfers' => ['requested' => true],
                ],
            ],
        ];

        // Accepting Stripe's terms on someone else's behalf is a sandbox
        // convenience for testing the flow end to end. In live mode the owner
        // accepts them during onboarding, which is the only lawful way round.
        // Stripe takes this without it appearing in the SDK's typed shape.
        if ($this->isTestMode()) {
            $merchant['simulate_accept_tos_obo'] = true;
        }

        $businessDetails = array_filter([
            'phone' => $this->nullableString($gym->phone),
        ], static fn (mixed $value): bool => $value !== null);

        $identity = array_filter([
            'country' => strtoupper(trim((string) ($gym->country ?: 'GB'))),
            'business_details' => $businessDetails === [] ? null : $businessDetails,
        ], static fn (mixed $value): bool => $value !== null);

        return array_filter([
            'display_name' => trim((string) $gym->name),
            'contact_email' => trim((string) $gym->email),
            'dashboard' => 'full',
            'identity' => $identity,
            // The customer configuration — what lets the platform bill this
            // account — is applied by the onboarding link, which asks for
            // merchant and customer together.
            'configuration' => [
                'merchant' => $merchant,
                'recipient' => $recipient,
            ],
            'defaults' => [
                'responsibilities' => [
                    'losses_collector' => 'stripe',
                    'fees_collector' => 'stripe',
                ],
            ],
            'include' => self::ACCOUNT_INCLUDES,
            'metadata' => [
                'gym_id' => (string) $gym->id,
                'gym_uuid' => (string) $gym->uuid,
            ],
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Translate a v2 account into the metadata keys the rest of the app
     * already reads, so one status summary covers both connection types.
     *
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    protected function metadataFromAccount(object $account, array $existing): array
    {
        $cardPayments = $this->capabilityStatus($account, 'configuration.merchant.capabilities.card_payments.status');
        $payouts = $this->capabilityStatus($account, 'configuration.merchant.capabilities.stripe_balance.payouts.status');
        $requirements = $this->outstandingRequirements($account);

        $metadata = $existing;
        unset($metadata['access_revoked']);

        $metadata['connection_type'] = self::CONNECTION_TYPE_PLATFORM;
        $metadata['charges_enabled'] = $cardPayments === 'active';
        $metadata['payouts_enabled'] = $payouts === 'active';
        // Stripe has no "details submitted" flag on a v2 account. What matters
        // to the same question — has the owner finished? — is whether Stripe
        // is still waiting on anything.
        $metadata['details_submitted'] = $requirements === [];
        $metadata['merchant_capability_status'] = $cardPayments;
        $metadata['payouts_capability_status'] = $payouts;
        $metadata['requirements'] = [
            'currently_due' => $requirements,
            'disabled_reason' => null,
        ];
        $metadata['country'] = $this->nullableString(data_get($account, 'identity.country'));
        $metadata['default_currency'] = $this->nullableString(data_get($account, 'defaults.currency'));
        $metadata['dashboard'] = $this->nullableString(data_get($account, 'dashboard'));
        $metadata['last_capability_sync_at'] = now()->toIso8601String();

        return $metadata;
    }

    protected function capabilityStatus(object $account, string $path): ?string
    {
        return $this->nullableString(data_get($account, $path));
    }

    /**
     * What Stripe is still waiting for, in the words Stripe uses. Only the
     * entries the account itself has to act on: anything awaiting Stripe is
     * not something the owner can clear.
     *
     * @return array<int, string>
     */
    protected function outstandingRequirements(object $account): array
    {
        $entries = data_get($account, 'requirements.entries');
        if (!is_array($entries)) {
            return [];
        }

        $descriptions = [];
        foreach ($entries as $entry) {
            $awaiting = strtolower(trim((string) data_get($entry, 'awaiting_action_from', '')));
            if ($awaiting !== '' && $awaiting !== 'account') {
                continue;
            }

            $description = trim((string) data_get($entry, 'description', ''));
            if ($description !== '') {
                $descriptions[] = $description;
            }
        }

        return array_values(array_unique($descriptions));
    }

    public function client(): StripeClient
    {
        $secret = $this->platformSecret();
        if ($secret === '') {
            throw new RuntimeException('The platform Stripe key is not configured on this node.');
        }

        return new StripeClient($secret);
    }

    public function platformSecret(): string
    {
        $secret = trim((string) config('services.stripe.secret', ''));
        if ($secret !== '') {
            return $secret;
        }

        try {
            return trim((string) ($this->billingConfig->resolveConfig()['secret'] ?? ''));
        } catch (Throwable $e) {
            Log::warning('Could not resolve the platform Stripe key', [
                'error' => $e->getMessage(),
            ]);

            return '';
        }
    }

    public function isTestMode(): bool
    {
        return !str_starts_with($this->platformSecret(), 'sk_live_');
    }

    public function environment(): string
    {
        return $this->isTestMode() ? 'sandbox' : 'live';
    }

    protected function readableApiError(ApiErrorException $e): string
    {
        $message = trim((string) ($e->getError()?->message ?? $e->getMessage()));

        return $message !== '' ? $message : 'Stripe rejected the request.';
    }

    protected function nullableString(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $resolved = trim((string) $value);

        return $resolved === '' ? null : $resolved;
    }
}
