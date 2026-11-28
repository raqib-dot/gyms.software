<?php

namespace Tests\Feature;

use App\Http\Controllers\Webhooks\StripeAccountEventController;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Services\StripeApplicationFeeService;
use App\Services\StripeConnectedAccountService;
use App\Support\Payments\PaymentMethodAvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Stripe tells us when an account it holds for a gym changes: the moment the
 * merchant capability goes active is the moment that gym can take a payment.
 *
 * Also covers the surfaces that decide whether a gym may charge at all, which
 * used to insist on an OAuth access token that a platform-created account is
 * never given.
 */
class StripeAccountCapabilityWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT_SECRET = 'whsec_account_events';

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        GymPaymentConnection::flushStorageReadyMemo();

        $this->stripe = FakeStripeHttpClient::install();

        config()->set('services.stripe_accounts.enabled', true);
        config()->set('services.stripe_accounts.event_secret', self::EVENT_SECRET);
        config()->set('services.stripe.secret', 'sk_test_platform');
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    public function test_a_merchant_capability_going_active_is_written_to_the_connection(): void
    {
        $gym = $this->createGymWithPlatformAccount(chargesEnabled: false);

        $this->stripe->stub('GET', '/v2/core/accounts/acct_test_123', $this->accountBody(chargesEnabled: true));

        $this->postEvent($this->eventBody())->assertOk();

        $connection = GymPaymentConnection::query()->where('gym_id', $gym->id)->firstOrFail();

        $this->assertTrue((bool) $connection->metadata['charges_enabled']);
        $this->assertSame('active', $connection->metadata['merchant_capability_status']);
        $this->assertNotNull($connection->last_verified_at);
    }

    public function test_it_records_the_delivery_for_the_admin_webhook_history(): void
    {
        $gym = $this->createGymWithPlatformAccount(chargesEnabled: false);

        $this->stripe->stub('GET', '/v2/core/accounts/acct_test_123', $this->accountBody(chargesEnabled: true));

        $this->postEvent($this->eventBody())->assertOk();

        $audit = AuditLog::query()->where('event', 'stripe_webhook')->latest('id')->firstOrFail();

        $this->assertSame('verified', $audit->new_values['verification_status']);
        $this->assertSame(StripeAccountEventController::MERCHANT_CAPABILITY_UPDATED, $audit->new_values['event_type']);
        $this->assertSame('acct_test_123', $audit->new_values['connected_account_id']);
        $this->assertSame((int) $gym->id, (int) $audit->gym_id);
    }

    public function test_an_unsigned_event_is_rejected(): void
    {
        $this->createGymWithPlatformAccount(chargesEnabled: false);

        $this->call(
            'POST',
            route('webhooks.stripe.account-events'),
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 't=1,v1=deadbeef'],
            json_encode($this->eventBody(), JSON_THROW_ON_ERROR)
        )->assertStatus(400);
    }

    public function test_an_event_for_an_account_this_node_does_not_hold_is_acknowledged_not_retried(): void
    {
        $this->createGymWithPlatformAccount(chargesEnabled: false);

        $body = $this->eventBody();
        $body['related_object']['id'] = 'acct_somewhere_else';
        $body['related_object']['url'] = '/v2/core/accounts/acct_somewhere_else';

        // 200 so Stripe stops redelivering something this node can never act on.
        $this->postEvent($body)->assertOk();
        $this->stripe->assertNotCalled('GET', '/v2/core/accounts/acct_somewhere_else');
    }

    public function test_an_event_type_we_do_not_handle_is_acknowledged(): void
    {
        $this->createGymWithPlatformAccount(chargesEnabled: false);

        $body = $this->eventBody();
        $body['type'] = 'v2.core.account[configuration.recipient].capability_status_updated';

        $this->postEvent($body)->assertOk();
        $this->stripe->assertNotCalled('GET', '/v2/core/accounts/acct_test_123');
    }

    public function test_the_endpoint_refuses_to_run_without_a_signing_secret(): void
    {
        config()->set('services.stripe_accounts.event_secret', '');
        $this->createGymWithPlatformAccount(chargesEnabled: false);

        $this->postEvent($this->eventBody())->assertStatus(500);
    }

    public function test_a_platform_created_account_can_take_cards_without_an_access_token(): void
    {
        $gym = $this->createGymWithPlatformAccount(chargesEnabled: true);

        $availability = app(PaymentMethodAvailabilityService::class)->forGym($gym);

        $this->assertTrue((bool) data_get($availability, 'providers.stripe.healthy'));
    }

    public function test_a_platform_created_account_can_take_cards_before_payouts_are_live(): void
    {
        $gym = $this->createGymWithPlatformAccount(chargesEnabled: true, payoutsEnabled: false);

        $availability = app(PaymentMethodAvailabilityService::class)->forGym($gym);

        // Takings sit in the Stripe balance until payouts open, and that
        // balance is what pays the gym's own platform subscription.
        $this->assertTrue((bool) data_get($availability, 'providers.stripe.healthy'));
    }

    public function test_a_gyms_own_stripe_connection_still_needs_its_access_token(): void
    {
        $gym = $this->createGym();

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_OAUTH,
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_owner_owned',
            'access_token' => null,
            'connected_at' => now(),
            'metadata' => [
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'details_submitted' => true,
            ],
        ]);

        $availability = app(PaymentMethodAvailabilityService::class)->forGym($gym->fresh());

        $this->assertFalse((bool) data_get($availability, 'providers.stripe.healthy'));
    }

    public function test_the_platform_fee_applies_only_to_accounts_the_platform_created(): void
    {
        config()->set('services.stripe_accounts.application_fee_enabled', true);
        config()->set('services.stripe_accounts.application_fee_percent', 2.0);

        $managed = $this->createGymWithPlatformAccount(chargesEnabled: true);
        $ownAccount = $this->createGym();

        GymPaymentConnection::query()->create([
            'gym_id' => $ownAccount->id,
            'provider' => 'stripe',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_OAUTH,
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_owner_owned',
            'access_token' => 'sk_test_owner',
            'connected_at' => now(),
        ]);

        $fees = app(StripeApplicationFeeService::class);

        $this->assertTrue($fees->appliesToGym($managed));
        $this->assertFalse($fees->appliesToGym($ownAccount));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postEvent(array $body): TestResponse
    {
        $payload = json_encode($body, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, self::EVENT_SECRET);

        return $this->call(
            'POST',
            route('webhooks.stripe.account-events'),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => 't=' . $timestamp . ',v1=' . $signature,
            ],
            $payload
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function eventBody(): array
    {
        return [
            'id' => 'evt_test_1',
            'object' => 'v2.core.event',
            'type' => StripeAccountEventController::MERCHANT_CAPABILITY_UPDATED,
            'created' => '2026-09-06T15:04:05.000Z',
            'livemode' => false,
            'context' => 'acct_test_123',
            'related_object' => [
                'id' => 'acct_test_123',
                'type' => 'v2.core.account',
                'url' => '/v2/core/accounts/acct_test_123',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function accountBody(bool $chargesEnabled): array
    {
        return [
            'id' => 'acct_test_123',
            'object' => 'v2.core.account',
            'dashboard' => 'full',
            'identity' => ['country' => 'GB'],
            'configuration' => [
                'merchant' => [
                    'applied' => true,
                    'capabilities' => [
                        'card_payments' => ['status' => $chargesEnabled ? 'active' : 'pending'],
                        'stripe_balance' => ['payouts' => ['status' => 'active']],
                    ],
                ],
            ],
            'requirements' => ['entries' => []],
        ];
    }

    private function createGymWithPlatformAccount(bool $chargesEnabled, bool $payoutsEnabled = true): Gym
    {
        $gym = $this->createGym();

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM,
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_test_123',
            'connected_at' => now(),
            'last_verified_at' => now(),
            'metadata' => [
                'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM,
                'charges_enabled' => $chargesEnabled,
                'payouts_enabled' => $payoutsEnabled,
                'details_submitted' => true,
                'requirements' => ['currently_due' => [], 'disabled_reason' => null],
            ],
        ]);

        return $gym->fresh();
    }

    private function createGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(Str::random(8)),
            'name' => 'Stripe Accounts Package',
            'description' => 'Stripe Accounts Package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 79,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'country' => 'GB',
            'settings' => [
                'payments' => [
                    'providers' => ['stripe' => ['enabled' => true]],
                ],
            ],
        ]);
    }
}
