<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The platform quotes one price list, in USD, and lets Stripe adaptive pricing
 * localise it at checkout. Moving the catalogue there retires the GBP and EUR
 * Stripe price IDs — but gyms that subscribed before the move are still billed
 * on those price objects, so the IDs have to stay traceable to their package.
 */
class PlatformCatalogueUsdMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function runUsdMigration(): void
    {
        $migration = require database_path(
            'migrations/2026_09_06_120000_price_the_platform_catalogue_in_usd.php'
        );

        $migration->up();
    }

    #[Test]
    public function it_reprices_a_legacy_gbp_package_in_usd(): void
    {
        $id = DB::table('gym_packages')->insertGetId([
            'code' => 'legacy-growth',
            'name' => 'Legacy Growth',
            'currency' => 'GBP',
            'price' => 149,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_gbp_monthly',
            'prices' => json_encode([
                'USD' => ['price' => 189, 'stripe_price_id' => 'price_usd_monthly'],
            ]),
            'is_active' => true,
            'is_public' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->runUsdMigration();

        $package = GymPackage::query()->findOrFail($id);

        $this->assertSame(PlatformCurrency::USD, $package->currency);
        $this->assertSame('189.00', (string) $package->price, 'the configured USD price wins');
        $this->assertSame('price_usd_monthly', $package->stripe_price_id);
        $this->assertNull($package->prices, 'the other price lists are gone');
    }

    #[Test]
    public function it_keeps_a_retired_stripe_price_id_traceable_to_its_package(): void
    {
        $id = DB::table('gym_packages')->insertGetId([
            'code' => 'legacy-scale',
            'name' => 'Legacy Scale',
            'currency' => 'GBP',
            'price' => 279,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_gbp_monthly',
            'annual_stripe_price_id' => 'price_gbp_annual',
            'prices' => json_encode([
                'EUR' => ['price' => 319, 'stripe_price_id' => 'price_eur_monthly'],
            ]),
            'is_active' => true,
            'is_public' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->runUsdMigration();

        $package = GymPackage::query()->findOrFail($id);

        // The row no longer quotes pounds or euros...
        $this->assertSame(PlatformCurrency::USD, $package->currency);
        $this->assertNotSame('price_gbp_monthly', $package->stripe_price_id);

        // ...but a subscription still billing on either is still recognisable,
        // and reports the currency Stripe actually charges in.
        $this->assertSame('GBP', $package->currencyForStripePriceId('price_gbp_monthly'));
        $this->assertSame('GBP', $package->currencyForStripePriceId('price_gbp_annual'));
        $this->assertSame('EUR', $package->currencyForStripePriceId('price_eur_monthly'));
        $this->assertTrue($package->matchesStripePriceId('price_gbp_monthly'));

        $this->assertNull($package->currencyForStripePriceId('price_never_issued'));
    }

    #[Test]
    public function a_package_that_was_already_usd_archives_nothing(): void
    {
        $id = DB::table('gym_packages')->insertGetId([
            'code' => 'usd-native',
            'name' => 'USD Native',
            'currency' => 'USD',
            'price' => 99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_usd_only',
            'is_active' => true,
            'is_public' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->runUsdMigration();

        $package = GymPackage::query()->findOrFail($id);

        $this->assertSame('price_usd_only', $package->stripe_price_id, 'a USD row is left alone');
        $this->assertNull($package->legacy_stripe_price_ids);
    }
}
