<?php

namespace Tests\Feature;

use App\Services\PackageAddonConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Migration 2026_10_14_130000: the POS Terminal add-on priced in all ten
 * platform currencies, monthly and yearly. Mirrors the Classes repricing.
 */
class PosAddonEveryCurrencyMigrationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * currency => [monthly minor, yearly minor] for the nine currencies kept
     * in the prices JSON. USD is the base and lives in the columns.
     */
    private const OTHER_CURRENCIES = [
        'AED' => [36100, 361000],
        'AUD' => [13800, 138000],
        'CAD' => [13700, 137000],
        'EUR' => [8600, 86000],
        'GBP' => [7300, 73000],
        'HKD' => [76800, 768000],
        'INR' => [950000, 9500000],
        'NZD' => [17000, 170000],
        'SGD' => [12500, 125000],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
    }

    public function test_fresh_database_prices_pos_in_all_ten_currencies(): void
    {
        $row = $this->posRow();

        $this->assertSame('USD', $row->currency);
        $this->assertSame(9900, (int) $row->unit_amount_pence);
        $this->assertSame(99000, (int) $row->annual_unit_amount_pence);
        $this->assertTrue((bool) $row->is_active);
        $this->assertTrue((bool) $row->is_system);

        $prices = $this->storedPrices($row);
        $this->assertSame(array_keys(self::OTHER_CURRENCIES), array_keys($prices));

        foreach (self::OTHER_CURRENCIES as $currency => [$monthly, $yearly]) {
            $this->assertSame($monthly, (int) $prices[$currency]['unit_amount_minor'], $currency);
            $this->assertSame($yearly, (int) $prices[$currency]['annual_unit_amount_minor'], $currency);
        }
    }

    public function test_price_labels_follow_the_gym_currency_and_period(): void
    {
        $service = $this->app->make(PackageAddonConfigService::class);

        $this->assertSame('£73/month', $service->formattedUnitAmountLabel('pos', '/month', 'GBP'));
        $this->assertSame('$99/month', $service->formattedUnitAmountLabel('pos', '/month', 'USD'));
        $this->assertSame('€86/month', $service->formattedUnitAmountLabel('pos', '/month', 'EUR'));
        $this->assertSame('£730/year', $service->formattedUnitAmountLabel('pos', '/year', 'GBP', 'yearly'));
        $this->assertTrue($service->hasPriceFor('pos', 'INR'));
        $this->assertTrue($service->hasPriceFor('pos', 'INR', 'yearly'));
    }

    public function test_usd_monthly_stripe_id_is_kept_and_everything_else_is_created_by_the_sync(): void
    {
        // Production before this migration: USD 99 monthly with its Stripe
        // price, no yearly price, no other currencies.
        DB::table('package_addons')->where('key', 'pos')->update([
            'currency' => 'USD',
            'unit_amount_pence' => 9900,
            'stripe_price_id' => 'price_live_pos_usd_monthly',
            'annual_unit_amount_pence' => null,
            'annual_stripe_price_id' => null,
            'prices' => null,
        ]);

        $this->runMigration();

        $row = $this->posRow();
        $this->assertSame('price_live_pos_usd_monthly', $row->stripe_price_id);
        $this->assertSame(99000, (int) $row->annual_unit_amount_pence);
        $this->assertNull($row->annual_stripe_price_id);

        foreach ($this->storedPrices($row) as $currency => $entry) {
            $this->assertSame('', $entry['stripe_price_id'], $currency);
            $this->assertSame('', $entry['annual_stripe_price_id'], $currency);
        }
    }

    public function test_row_at_a_different_usd_price_loses_its_stripe_id(): void
    {
        DB::table('package_addons')->where('key', 'pos')->update([
            'currency' => 'USD',
            'unit_amount_pence' => 12400,
            'stripe_price_id' => 'price_old_pos',
        ]);

        $this->runMigration();

        $row = $this->posRow();
        $this->assertSame(9900, (int) $row->unit_amount_pence);
        $this->assertNull($row->stripe_price_id);
    }

    public function test_running_twice_keeps_synced_ids(): void
    {
        $this->runMigration();

        $row = $this->posRow();
        $prices = $this->storedPrices($row);
        $prices['GBP']['stripe_price_id'] = 'price_pos_gbp_monthly';
        $prices['GBP']['annual_stripe_price_id'] = 'price_pos_gbp_yearly';

        DB::table('package_addons')->where('key', 'pos')->update([
            'stripe_price_id' => 'price_pos_usd_monthly',
            'annual_stripe_price_id' => 'price_pos_usd_yearly',
            'prices' => json_encode($prices),
        ]);

        $this->runMigration();

        $row = $this->posRow();
        $this->assertSame('price_pos_usd_monthly', $row->stripe_price_id);
        $this->assertSame('price_pos_usd_yearly', $row->annual_stripe_price_id);
        $stored = $this->storedPrices($row);
        $this->assertSame('price_pos_gbp_monthly', $stored['GBP']['stripe_price_id']);
        $this->assertSame('price_pos_gbp_yearly', $stored['GBP']['annual_stripe_price_id']);
    }

    private function runMigration(): void
    {
        $migration = require database_path('migrations/2026_10_14_130000_price_pos_addon_in_every_currency.php');
        $migration->up();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function storedPrices(object $row): array
    {
        $prices = json_decode((string) $row->prices, true);

        $this->assertIsArray($prices);
        ksort($prices);

        return $prices;
    }

    private function posRow(): object
    {
        $row = DB::table('package_addons')->where('key', 'pos')->first();

        $this->assertNotNull($row, 'The pos add-on row is missing.');

        return $row;
    }
}
