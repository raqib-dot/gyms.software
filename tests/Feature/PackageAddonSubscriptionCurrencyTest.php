<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\PackageAddon;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\StripeBillingConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Stripe pins a subscription to the currency it first invoiced in and refuses
 * an item priced in any other. A UK gym that subscribed in dollars before
 * gyms.billing_currency was written down is quoted in pounds from its
 * country, so buying (or re-buying) an add-on sent Stripe a GBP price for a
 * USD subscription and the owner only saw "Unable to enable this add-on".
 * The add-on must be priced in the subscription's currency, and that
 * currency written down so the Shop and Billing pages quote it too.
 */
class PackageAddonSubscriptionCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro'])->delete();

        $this->stripe = FakeStripeHttpClient::install()
            ->stub('POST', '/v1/subscription_items', [
                'id' => 'si_kiosk',
                'object' => 'subscription_item',
                'quantity' => 2,
            ]);

        PackageAddon::query()->where('key', PackageAddonConfigService::EXTRA_KIOSK)->update([
            'stripe_price_id' => 'price_kiosk_usd',
            'unit_amount_pence' => 1900,
            'currency' => 'USD',
            'prices' => [
                'GBP' => ['unit_amount_minor' => 1500, 'stripe_price_id' => 'price_kiosk_gbp'],
            ],
        ]);
        app(PackageAddonConfigService::class)->flush();

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_addon_currency',
            'secret' => 'sk_test_addon_currency',
            'webhook_secret' => 'whsec_addon_currency',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_gym_subscribed_in_dollars_buys_the_add_on_in_dollars_whatever_its_country_says(): void
    {
        $gym = $this->ukGymOnUsdSubscription(billingCurrency: null);
        $this->stripe->stub('GET', '/v1/subscriptions/sub_kiosk_currency', $this->usdSubscription());

        app(PackageAddonBillingService::class)->enable($gym, PackageAddonConfigService::EXTRA_KIOSK, 2);

        $create = $this->stripe->assertCalled('POST', '/v1/subscription_items');
        $this->assertSame('price_kiosk_usd', $create['params']['price'] ?? null);
        $this->assertSame(2, (int) ($create['params']['quantity'] ?? 0));

        $addon = $this->addonRow($gym);
        $this->assertSame('active', (string) $addon->status);
        $this->assertSame('USD', (string) $addon->currency);
        $this->assertSame('price_kiosk_usd', (string) $addon->stripe_price_id);
        $this->assertSame(1900, (int) $addon->unit_amount_pence);

        // Written down, so the next change and the Shop need not ask Stripe.
        $this->assertSame('USD', (string) $gym->fresh()->billing_currency);
    }

    #[Test]
    public function a_gym_whose_billing_currency_is_written_down_is_not_looked_up_on_stripe(): void
    {
        $gym = $this->ukGymOnUsdSubscription(billingCurrency: 'GBP');

        app(PackageAddonBillingService::class)->enable($gym, PackageAddonConfigService::EXTRA_KIOSK, 2);

        $this->stripe->assertNotCalled('GET', '/v1/subscriptions/sub_kiosk_currency');
        $create = $this->stripe->assertCalled('POST', '/v1/subscription_items');
        $this->assertSame('price_kiosk_gbp', $create['params']['price'] ?? null);
        $this->assertSame('GBP', (string) $gym->fresh()->billing_currency);
    }

    #[Test]
    public function a_failed_subscription_lookup_does_not_write_a_currency_down(): void
    {
        $gym = $this->ukGymOnUsdSubscription(billingCurrency: null);
        $this->stripe->stubError('GET', '/v1/subscriptions/sub_kiosk_currency', [
            'type' => 'api_error',
            'message' => 'Stripe had a problem.',
        ], 500);

        app(PackageAddonBillingService::class)->enable($gym, PackageAddonConfigService::EXTRA_KIOSK, 2);

        // Nothing learned, so nothing recorded: the next change asks again.
        $this->assertNull($gym->fresh()->billing_currency);
        $this->stripe->assertCalled('POST', '/v1/subscription_items');
    }

    private function ukGymOnUsdSubscription(?string $billingCurrency): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'addon-currency-basic',
            'name' => 'Basic',
            'description' => 'Package for add-on currency tests',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'USD',
            'price' => 49,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_package_usd',
            'features' => ['kiosk' => true],
            'limits' => [],
        ]);

        return Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'country' => 'GB',
            'currency' => 'GBP',
            'billing_currency' => $billingCurrency,
            'stripe_customer_id' => 'cus_kiosk_currency',
            'stripe_subscription_id' => 'sub_kiosk_currency',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function usdSubscription(): array
    {
        return [
            'id' => 'sub_kiosk_currency',
            'object' => 'subscription',
            'status' => 'active',
            'currency' => 'usd',
            'items' => [
                'object' => 'list',
                'data' => [[
                    'id' => 'si_package',
                    'object' => 'subscription_item',
                    'quantity' => 1,
                    'price' => ['id' => 'price_package_usd', 'object' => 'price', 'currency' => 'usd'],
                    'metadata' => [],
                ]],
            ],
        ];
    }

    private function addonRow(Gym $gym): GymPackageAddon
    {
        return GymPackageAddon::query()
            ->where('gym_id', $gym->id)
            ->where('key', PackageAddonConfigService::EXTRA_KIOSK)
            ->firstOrFail();
    }
}
