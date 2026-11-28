<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Services\StripeBalanceSubscriptionService;
use App\Services\StripeConnectedAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use RuntimeException;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * A gym taking money through the platform already has a Stripe balance. This
 * is the platform billing its own subscription out of that balance instead of
 * asking the owner for a card.
 *
 * Isolated per test: this exercises the real Stripe SDK, and several older
 * tests in the suite mock Stripe classes by alias, which Mockery can only do
 * while the real class has not been loaded into the process.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class StripeBalanceSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        GymPaymentConnection::flushStorageReadyMemo();

        $this->stripe = FakeStripeHttpClient::install();

        config()->set('services.stripe_accounts.enabled', true);
        config()->set('services.stripe.secret', 'sk_test_platform');
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    public function test_it_points_the_subscription_at_the_accounts_balance(): void
    {
        [$gym, $package] = $this->createGymOnPlatformAccount();
        $this->stubBalanceBilling();

        $result = app(StripeBalanceSubscriptionService::class)->subscribeGym($gym, $package);

        $setup = $this->stripe->assertCalled('POST', '/v1/setup_intents')['params'];
        $this->assertSame(['stripe_balance'], $setup['payment_method_types']);
        $this->assertSame('stripe_balance', $setup['payment_method_data']['type']);
        $this->assertSame('acct_test_123', $setup['customer_account']);
        $this->assertSame('off_session', $setup['usage']);
        // v1 requests are form-encoded, so the SDK hands booleans over as
        // "true"/"false" strings. v2 requests are JSON and keep real booleans.
        $this->assertTrue(filter_var($setup['confirm'], FILTER_VALIDATE_BOOLEAN));

        $subscription = $this->stripe->assertCalled('POST', '/v1/subscriptions')['params'];
        $this->assertSame('acct_test_123', $subscription['customer_account']);
        $this->assertSame('pm_balance_1', $subscription['default_payment_method']);
        $this->assertSame('price_platform_monthly', $subscription['items'][0]['price']);
        $this->assertSame(1, $subscription['items'][0]['quantity']);
        $this->assertSame(['stripe_balance'], $subscription['payment_settings']['payment_method_types']);
        $this->assertSame((string) $gym->id, $subscription['metadata']['gym_id']);

        $this->assertSame('sub_test_1', $result['subscription_id']);
        $this->assertSame('pm_balance_1', $result['payment_method_id']);
    }

    public function test_it_records_the_subscription_on_the_gym(): void
    {
        [$gym, $package] = $this->createGymOnPlatformAccount();
        $this->stubBalanceBilling();

        app(StripeBalanceSubscriptionService::class)->subscribeGym($gym, $package);

        $gym->refresh();

        $this->assertSame('sub_test_1', $gym->stripe_subscription_id);
        $this->assertSame('active', $gym->subscription_status);
        $this->assertSame('USD', $gym->billing_currency);
        $this->assertNotNull($gym->subscription_ends_at);
        $this->assertSame((int) $package->id, (int) $gym->gym_package_id);

        // No Stripe Customer exists here — the account is the customer — so
        // the column everything else retrieves as a Customer stays empty.
        $this->assertNull($gym->stripe_customer_id);
    }

    public function test_it_creates_a_platform_price_when_the_package_has_none_and_remembers_it(): void
    {
        [$gym, $package] = $this->createGymOnPlatformAccount(stripePriceId: '');
        $this->stubBalanceBilling(priceId: 'price_made_for_the_package');
        $this->stripe->stub('POST', '/v1/products', [
            'id' => 'prod_1',
            'default_price' => 'price_made_for_the_package',
        ]);

        app(StripeBalanceSubscriptionService::class)->subscribeGym($gym, $package);

        $product = $this->stripe->assertCalled('POST', '/v1/products')['params'];
        $this->assertSame('usd', $product['default_price_data']['currency']);
        $this->assertSame('month', $product['default_price_data']['recurring']['interval']);
        $this->assertSame(14900, $product['default_price_data']['unit_amount']);

        // Reused next time rather than making a second product every renewal.
        $this->assertSame('price_made_for_the_package', $package->fresh()->stripe_price_id);
    }

    public function test_a_yearly_subscription_asks_stripe_for_a_yearly_price(): void
    {
        [$gym, $package] = $this->createGymOnPlatformAccount(stripePriceId: '');
        $package->forceFill(['annual_price' => 1490.00])->save();

        $this->stubBalanceBilling(priceId: 'price_yearly');
        $this->stripe->stub('POST', '/v1/products', ['id' => 'prod_2', 'default_price' => 'price_yearly']);

        app(StripeBalanceSubscriptionService::class)->subscribeGym($gym, $package->fresh(), 'yearly');

        $product = $this->stripe->assertCalled('POST', '/v1/products')['params'];
        $this->assertSame('year', $product['default_price_data']['recurring']['interval']);
        $this->assertSame(149000, $product['default_price_data']['unit_amount']);
        $this->assertSame('price_yearly', $package->fresh()->annual_stripe_price_id);
    }

    public function test_a_gym_on_its_own_stripe_account_has_no_balance_to_bill(): void
    {
        [$gym, $package] = $this->createGymOnPlatformAccount();

        GymPaymentConnection::query()
            ->where('gym_id', $gym->id)
            ->update(['connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_OAUTH]);

        $service = app(StripeBalanceSubscriptionService::class);

        $this->assertFalse($service->isAvailableForGym($gym->fresh()));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no platform-created Stripe account');
        $service->subscribeGym($gym->fresh(), $package);
    }

    public function test_it_refuses_to_start_a_second_subscription(): void
    {
        [$gym, $package] = $this->createGymOnPlatformAccount();
        $gym->forceFill(['stripe_subscription_id' => 'sub_already_there'])->save();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('already on subscription sub_already_there');

        app(StripeBalanceSubscriptionService::class)->subscribeGym($gym->fresh(), $package);
    }

    public function test_the_command_reports_what_it_set_up(): void
    {
        [$gym, $package] = $this->createGymOnPlatformAccount();
        $this->stubBalanceBilling();

        $this->artisan('billing:subscribe-gym-from-balance', ['gym' => (string) $gym->id])
            ->assertSuccessful();

        $this->assertSame('sub_test_1', $gym->fresh()->stripe_subscription_id);
        $this->assertSame((int) $package->id, (int) $gym->fresh()->gym_package_id);
    }

    public function test_the_command_refuses_a_gym_without_a_platform_account(): void
    {
        [$gym] = $this->createGymOnPlatformAccount();
        GymPaymentConnection::query()->where('gym_id', $gym->id)->delete();

        $this->artisan('billing:subscribe-gym-from-balance', ['gym' => (string) $gym->id])
            ->assertFailed();

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions');
    }

    private function stubBalanceBilling(string $priceId = 'price_platform_monthly'): void
    {
        $this->stripe
            ->stub('POST', '/v1/setup_intents', [
                'id' => 'seti_1',
                'object' => 'setup_intent',
                'status' => 'succeeded',
                'payment_method' => 'pm_balance_1',
            ])
            ->stub('POST', '/v1/subscriptions', [
                'id' => 'sub_test_1',
                'object' => 'subscription',
                'status' => 'active',
                'items' => [
                    'object' => 'list',
                    'data' => [[
                        'id' => 'si_1',
                        'object' => 'subscription_item',
                        'current_period_end' => 1788700000,
                        'price' => ['id' => $priceId, 'object' => 'price'],
                    ]],
                ],
            ]);
    }

    /**
     * @return array{0: Gym, 1: GymPackage}
     */
    private function createGymOnPlatformAccount(string $stripePriceId = 'price_platform_monthly'): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(Str::random(8)),
            'name' => 'Growth',
            'description' => 'Growth',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'USD',
            'price' => 149,
            'stripe_price_id' => $stripePriceId !== '' ? $stripePriceId : null,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'country' => 'US',
            'currency' => 'USD',
            'billing_currency' => null,
            'stripe_subscription_id' => null,
            'stripe_customer_id' => null,
        ]);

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
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'details_submitted' => true,
            ],
        ]);

        return [$gym->fresh(), $package->fresh()];
    }
}
