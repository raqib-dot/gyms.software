<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 2026_09_16_120000 reprices the platform catalogue to the September 2026
 * three-tier price list (docs/platform-catalogue-2026-09.md): BASIC, SCALE,
 * PRO, each priced monthly and yearly in all ten supported currencies. The
 * retired tiers stay billable but leave the public catalogue, and every
 * Stripe price ID the repriced rows carried is archived before being cleared.
 */
class RepricePlatformCatalogueThreeTiersMigrationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Spot-check expectations from docs/platform-catalogue-2026-09.md.
     *
     * @var array<string, array<string, array{0: float, 1: float}>>
     */
    private const EXPECTED = [
        'basic' => [
            'USD' => [68.0, 680.0],
            'GBP' => [50.0, 500.0],
            'EUR' => [59.0, 590.0],
            'INR' => [6500.0, 65000.0],
        ],
        'scale' => [
            'USD' => [337.0, 3370.0],
            'GBP' => [250.0, 2500.0],
            'EUR' => [292.0, 2920.0],
            'INR' => [32300.0, 323000.0],
        ],
        'pro' => [
            'USD' => [567.0, 5670.0],
            'GBP' => [420.0, 4200.0],
            'EUR' => [490.0, 4900.0],
            'INR' => [54300.0, 543000.0],
        ],
    ];

    private function runMigration(): void
    {
        $migration = require database_path(
            'migrations/2026_09_16_120000_reprice_platform_catalogue_three_tiers.php'
        );

        $migration->up();
    }

    /**
     * Insert a package row the way the old six-tier USD-only catalogue left it.
     *
     * RefreshDatabase runs the migration under test once against the empty
     * schema before the first test, so the migrate phase has already created
     * the basic/scale/pro rows; each scenario therefore resets the rows it
     * cares about to the pre-migration state first.
     */
    private function insertPackage(string $code, float $price, array $overrides = []): int
    {
        DB::table('gym_packages')->where('code', $code)->delete();

        return DB::table('gym_packages')->insertGetId(array_merge([
            'code' => $code,
            'name' => ucfirst($code),
            'currency' => 'USD',
            'price' => $price,
            'billing_period' => 'monthly',
            'is_active' => true,
            'is_public' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    #[Test]
    public function it_reprices_the_three_public_tiers_in_all_ten_currencies(): void
    {
        $this->insertPackage('basic', 49);
        $this->insertPackage('scale', 479);
        $this->insertPackage('pro', 1099);

        $this->runMigration();

        foreach (self::EXPECTED as $code => $currencies) {
            $package = GymPackage::query()->where('code', $code)->firstOrFail();

            $this->assertTrue($package->is_active, $code);
            $this->assertTrue($package->is_public, $code);
            $this->assertSame(PlatformCurrency::USD, $package->currency, $code);

            [$usdMonthly, $usdYearly] = $currencies['USD'];
            $this->assertSame(number_format($usdMonthly, 2, '.', ''), (string) $package->price, "{$code} USD monthly");
            $this->assertSame(number_format($usdYearly, 2, '.', ''), (string) $package->annual_price, "{$code} USD yearly");

            // Every supported currency has a monthly and a yearly price.
            foreach (PlatformCurrency::SUPPORTED as $currency) {
                $monthly = $package->priceFor($currency);
                $this->assertSame($currency, $monthly['currency'], "{$code} serves {$currency}");
                $this->assertGreaterThan(0, $monthly['price'], "{$code} {$currency} monthly");

                $yearly = $package->priceForPeriod($currency, 'yearly');
                $this->assertNotNull($yearly, "{$code} {$currency} yearly exists");
                $this->assertSame($currency, $yearly['currency'], "{$code} {$currency} yearly");
                $this->assertSame($monthly['price'] * 10, $yearly['price'], "{$code} {$currency} yearly = 10x monthly");
            }

            // Spot-check the spec numbers for GBP, EUR and INR.
            foreach (['GBP', 'EUR', 'INR'] as $currency) {
                [$expectedMonthly, $expectedYearly] = $currencies[$currency];
                $this->assertSame($expectedMonthly, $package->priceFor($currency)['price'], "{$code} {$currency} monthly");
                $this->assertSame($expectedYearly, $package->priceForPeriod($currency, 'yearly')['price'], "{$code} {$currency} yearly");
            }

            $this->assertArrayNotHasKey('USD', $package->additionalPrices(), "{$code} base currency not duplicated in prices");
        }
    }

    #[Test]
    public function it_retires_starter_growth_and_business_from_the_public_catalogue(): void
    {
        $this->insertPackage('starter', 149, ['stripe_price_id' => 'price_starter_monthly']);
        $this->insertPackage('growth', 279);
        $this->insertPackage('business', 799);

        $this->runMigration();

        foreach (['starter' => 149, 'growth' => 279, 'business' => 799] as $code => $price) {
            $package = GymPackage::query()->where('code', $code)->firstOrFail();

            // Existing subscribers keep billing and webhook matching keeps
            // working: active, same price, same Stripe price ID.
            $this->assertTrue($package->is_active, $code);
            $this->assertFalse($package->is_public, $code);
            $this->assertSame(number_format($price, 2, '.', ''), (string) $package->price, "{$code} price unchanged");
        }

        $starter = GymPackage::query()->where('code', 'starter')->firstOrFail();
        $this->assertSame('price_starter_monthly', $starter->stripe_price_id, 'retired tiers keep their live Stripe IDs');
    }

    #[Test]
    public function it_archives_existing_stripe_price_ids_before_clearing_them(): void
    {
        $this->insertPackage('scale', 479, [
            'stripe_price_id' => 'price_scale_usd_monthly',
            'annual_stripe_price_id' => 'price_scale_usd_annual',
            'prices' => json_encode([
                'GBP' => ['price' => 399, 'stripe_price_id' => 'price_scale_gbp_monthly'],
            ]),
            'legacy_stripe_price_ids' => json_encode([
                'EUR' => ['price_scale_eur_retired_earlier'],
            ]),
        ]);

        $this->runMigration();

        $package = GymPackage::query()->where('code', 'scale')->firstOrFail();

        // Live ID columns are cleared — new Stripe prices are created later by
        // the platform:sync-stripe-catalogue command.
        $this->assertNull($package->stripe_price_id);
        $this->assertNull($package->annual_stripe_price_id);
        foreach ($package->additionalPrices() as $currency => $entry) {
            $this->assertSame('', $entry['stripe_price_id'], "{$currency} monthly stripe id cleared");
            $this->assertSame('', $entry['annual_stripe_price_id'], "{$currency} annual stripe id cleared");
        }

        // ...but every old ID, including the earlier archive, survives in the
        // merged legacy archive and still resolves to its currency.
        $archive = $package->legacy_stripe_price_ids;
        $this->assertSame(['price_scale_usd_monthly', 'price_scale_usd_annual'], $archive['USD']);
        $this->assertSame(['price_scale_gbp_monthly'], $archive['GBP']);
        $this->assertSame(['price_scale_eur_retired_earlier'], $archive['EUR']);

        $this->assertSame('USD', $package->currencyForStripePriceId('price_scale_usd_annual'));
        $this->assertSame('GBP', $package->currencyForStripePriceId('price_scale_gbp_monthly'));
        $this->assertSame('EUR', $package->currencyForStripePriceId('price_scale_eur_retired_earlier'));
    }

    #[Test]
    public function it_creates_missing_tiers_on_a_fresh_install_and_is_idempotent(): void
    {
        // Simulate the empty catalogue of a fresh install (see insertPackage).
        DB::table('gym_packages')->whereIn('code', ['basic', 'scale', 'pro'])->delete();

        $this->assertSame(0, GymPackage::query()->count());

        $this->runMigration();

        $this->assertSame(['basic', 'pro', 'scale'], GymPackage::query()->orderBy('code')->pluck('code')->all());

        $basic = GymPackage::query()->where('code', 'basic')->firstOrFail();
        $this->assertSame(100, $basic->limit('max_members'));
        $this->assertSame(500, $basic->limit('monthly_email_limit'));
        $this->assertSame(1, $basic->limit('kiosk_licenses'));
        $this->assertFalse($basic->hasFeature('classes_enabled'));
        $this->assertSame('Essential tools for small gyms.', $basic->description);

        // A second run changes nothing and archives nothing extra.
        $this->runMigration();

        $this->assertSame(3, GymPackage::query()->count());
        $this->assertNull(GymPackage::query()->where('code', 'basic')->firstOrFail()->legacy_stripe_price_ids);
    }
}
