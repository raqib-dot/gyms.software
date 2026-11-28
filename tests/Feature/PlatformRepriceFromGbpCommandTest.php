<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use App\Models\PackageAddon;
use App\Support\Billing\PlatformCatalogueStripeGateway;
use App\Support\Billing\PlatformFxRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class PlatformRepriceFromGbpCommandTest extends TestCase
{
    use RefreshDatabase;

    protected RepriceFakeGateway $gateway;

    protected RepriceFakeRates $rates;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = new RepriceFakeGateway;
        $this->rates = new RepriceFakeRates;
        $this->app->instance(PlatformCatalogueStripeGateway::class, $this->gateway);
        $this->app->instance(PlatformFxRates::class, $this->rates);

        config([
            'cluster.node_role' => 'admin',
            'services.stripe.billing_enabled' => true,
            'services.stripe.secret' => 'sk_test_fake',
        ]);

        PackageAddon::query()->delete();
        GymPackage::query()->delete();
    }

    private function scalePackage(): GymPackage
    {
        return GymPackage::create([
            'code' => 'scale',
            'name' => 'Scale',
            'currency' => 'USD',
            'price' => 337.00,
            'stripe_price_id' => 'price_usd_m',
            'annual_price' => 3370.00,
            'annual_stripe_price_id' => 'price_usd_y',
            'billing_period' => 'monthly',
            'is_active' => true,
            'is_public' => true,
            'prices' => [
                'GBP' => ['price' => 250.0, 'stripe_price_id' => 'price_gbp_m', 'annual_price' => 2500.0, 'annual_stripe_price_id' => 'price_gbp_y'],
                'EUR' => ['price' => 292.0, 'stripe_price_id' => 'price_eur_m', 'annual_price' => 2920.0, 'annual_stripe_price_id' => 'price_eur_y'],
            ],
        ]);
    }

    public function test_prices_move_to_the_gbp_rate_only_past_the_threshold(): void
    {
        // £1 = 1/0.70 USD and 1/0.85 EUR. Scale £250 → $357 (moved 5.9%) and
        // €294 (moved 0.7%, under 2%).
        $this->rates->rates = ['USD' => 0.70, 'EUR' => 0.85];
        $package = $this->scalePackage();

        $this->artisan('platform:reprice-from-gbp')->assertExitCode(0);

        $package->refresh();
        $this->assertSame(357.0, (float) $package->price);
        $this->assertSame(3571.0, (float) $package->annual_price);
        $this->assertStringStartsWith('price_new_', (string) $package->stripe_price_id);
        $this->assertStringStartsWith('price_new_', (string) $package->annual_stripe_price_id);

        // Gyms already on the old USD prices still map to the package.
        $this->assertSame(['USD' => ['price_usd_m', 'price_usd_y']], $package->legacy_stripe_price_ids);
        $this->assertSame('USD', $package->currencyForStripePriceId('price_usd_m'));

        // EUR stayed inside the threshold, GBP is the source.
        $prices = $package->additionalPrices();
        $this->assertSame('price_eur_m', $prices['EUR']['stripe_price_id']);
        $this->assertSame(292.0, $prices['EUR']['price']);
        $this->assertSame('price_gbp_m', $prices['GBP']['stripe_price_id']);

        $created = $this->gateway->created;
        $this->assertCount(2, $created);
        $this->assertSame(['usd', 35700, 'month', 'platform_package_scale_usd_monthly', true], [
            $created[0]['currency'], $created[0]['amount'], $created[0]['interval'], $created[0]['lookup_key'], $created[0]['transfer'],
        ]);
    }

    public function test_a_missing_currency_is_priced_and_inr_rounds_to_the_nearest_hundred(): void
    {
        $this->rates->rates = ['INR' => 0.008];
        $package = $this->scalePackage();

        $this->artisan('platform:reprice-from-gbp')->assertExitCode(0);

        $inr = $package->refresh()->additionalPrices()['INR'];
        $this->assertSame(31300.0, $inr['price']);      // 250 / 0.008 = 31,250
        $this->assertSame(312500.0, $inr['annual_price']);
        $this->assertStringStartsWith('price_new_', $inr['stripe_price_id']);
        $this->assertNull($package->legacy_stripe_price_ids);
    }

    public function test_add_ons_are_repriced_from_gbp(): void
    {
        $this->rates->rates = ['USD' => 0.70, 'EUR' => 0.85];
        $addon = PackageAddon::create([
            'key' => 'extra_kiosk',
            'label' => 'Extra Kiosk',
            'currency' => 'USD',
            'unit_amount_pence' => 2600,
            'stripe_price_id' => 'price_kiosk_usd',
            'is_active' => true,
            'prices' => [
                'GBP' => ['unit_amount_minor' => 1900, 'stripe_price_id' => 'price_kiosk_gbp'],
                'EUR' => ['unit_amount_minor' => 2300, 'stripe_price_id' => 'price_kiosk_eur'],
            ],
        ]);

        $this->artisan('platform:reprice-from-gbp')->assertExitCode(0);

        $addon->refresh();
        // £19 / 0.70 = $27.14 → $27 (3.8% over $26).
        $this->assertSame(2700, (int) $addon->unit_amount_pence);
        $this->assertStringStartsWith('price_new_', (string) $addon->stripe_price_id);
        // £19 / 0.85 = €22.35 → €22 (4.3% under €23).
        $eur = PackageAddon::normalizePrices($addon->prices, 'USD')['EUR'];
        $this->assertSame(2200, $eur['unit_amount_minor']);
        $this->assertStringStartsWith('price_new_', $eur['stripe_price_id']);
    }

    public function test_dry_run_changes_nothing(): void
    {
        $this->rates->rates = ['USD' => 0.70];
        $package = $this->scalePackage();

        $this->artisan('platform:reprice-from-gbp', ['--dry-run' => true])->assertExitCode(0);

        $this->assertSame([], $this->gateway->created);
        $this->assertSame('price_usd_m', $package->refresh()->stripe_price_id);
        $this->assertSame(337.0, (float) $package->price);
    }

    public function test_a_failed_stripe_price_leaves_the_old_price_in_place(): void
    {
        $this->rates->rates = ['USD' => 0.70];
        $this->gateway->fail = true;
        $package = $this->scalePackage();

        $this->artisan('platform:reprice-from-gbp')->assertExitCode(1);

        $package->refresh();
        $this->assertSame('price_usd_m', $package->stripe_price_id);
        $this->assertSame(337.0, (float) $package->price);
        $this->assertNull($package->legacy_stripe_price_ids);
    }

    public function test_no_rates_means_no_changes(): void
    {
        $this->rates->fail = true;
        $package = $this->scalePackage();

        $this->artisan('platform:reprice-from-gbp')->assertExitCode(1);

        $this->assertSame([], $this->gateway->created);
        $this->assertSame('price_usd_m', $package->refresh()->stripe_price_id);
    }

    public function test_client_nodes_refuse(): void
    {
        config(['cluster.node_role' => 'client']);
        $this->rates->rates = ['USD' => 0.70];
        $package = $this->scalePackage();

        $this->artisan('platform:reprice-from-gbp')->assertExitCode(1);

        $this->assertSame('price_usd_m', $package->refresh()->stripe_price_id);
    }
}

class RepriceFakeRates implements PlatformFxRates
{
    /** @var array<string, float> */
    public array $rates = [];

    public bool $fail = false;

    public function gbpPerUnit(array $currencies): array
    {
        if ($this->fail) {
            throw new RuntimeException('FX down');
        }

        return array_intersect_key($this->rates, array_flip($currencies));
    }
}

class RepriceFakeGateway implements PlatformCatalogueStripeGateway
{
    /** @var array<int, array<string, mixed>> */
    public array $created = [];

    public bool $fail = false;

    public function findPriceByLookupKey(string $lookupKey): ?array
    {
        return null;
    }

    public function findProductId(string $catalogue, string $code): ?string
    {
        return "prod_{$catalogue}_{$code}";
    }

    public function createProduct(string $name, string $catalogue, string $code): string
    {
        return "prod_{$catalogue}_{$code}";
    }

    public function createPrice(
        string $productId,
        string $currency,
        int $unitAmountMinor,
        string $interval,
        string $lookupKey,
        array $metadata,
        bool $transferLookupKey = false
    ): string {
        if ($this->fail) {
            throw new RuntimeException('Stripe down');
        }

        $this->created[] = [
            'product' => $productId,
            'currency' => strtolower($currency),
            'amount' => $unitAmountMinor,
            'interval' => $interval,
            'lookup_key' => $lookupKey,
            'transfer' => $transferLookupKey,
        ];

        return 'price_new_'.count($this->created);
    }
}
