<?php

namespace Tests\Feature;

use App\Services\PackageAddonConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class ClassesAddonEveryCurrencyMigrationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * currency => [monthly minor, yearly minor] for the nine currencies kept
     * in the prices JSON. USD is the base and lives in the columns.
     */
    private const OTHER_CURRENCIES = [
        'AED' => [24800, 248000],
        'AUD' => [9500, 95000],
        'CAD' => [9400, 94000],
        'EUR' => [5900, 59000],
        'GBP' => [5000, 50000],
        'HKD' => [52800, 528000],
        'INR' => [650000, 6500000],
        'NZD' => [11700, 117000],
        'SGD' => [8600, 86000],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
    }

    public function test_fresh_database_prices_classes_in_all_ten_currencies(): void
    {
        $row = $this->classesRow();

        $this->assertSame('USD', $row->currency);
        $this->assertSame(6800, (int) $row->unit_amount_pence);
        $this->assertSame(68000, (int) $row->annual_unit_amount_pence);
        $this->assertTrue((bool) $row->is_active);
        $this->assertNull($row->stripe_price_id);
        $this->assertNull($row->annual_stripe_price_id);

        $prices = $this->storedPrices($row);

        // The nine other currencies; the base currency is left out.
        $this->assertSame(array_keys(self::OTHER_CURRENCIES), array_keys($prices));

        foreach (self::OTHER_CURRENCIES as $currency => [$monthly, $yearly]) {
            $this->assertEquals([
                'unit_amount_minor' => $monthly,
                'stripe_price_id' => '',
                'annual_unit_amount_minor' => $yearly,
                'annual_stripe_price_id' => '',
            ], $prices[$currency], $currency);
        }
    }

    public function test_price_labels_read_fifty_pounds_a_month(): void
    {
        $service = $this->app->make(PackageAddonConfigService::class);

        $this->assertSame('£50/month', $service->formattedUnitAmountLabel('classes', '/month', 'GBP'));
        $this->assertSame('$68/month', $service->formattedUnitAmountLabel('classes', '/month', 'USD'));
        $this->assertSame('£500/year', $service->formattedUnitAmountLabel('classes', '/year', 'GBP', 'yearly'));
    }

    public function test_row_at_the_old_price_is_repriced_and_loses_its_stripe_ids(): void
    {
        DB::table('package_addons')->where('key', 'classes')->update([
            'currency' => 'USD',
            'unit_amount_pence' => 4900,
            'annual_unit_amount_pence' => null,
            'stripe_price_id' => 'price_old_monthly',
            'annual_stripe_price_id' => 'price_old_yearly',
            'prices' => null,
            'is_active' => false,
        ]);

        $this->runMigration();

        $row = $this->classesRow();

        $this->assertSame('USD', $row->currency);
        $this->assertSame(6800, (int) $row->unit_amount_pence);
        $this->assertSame(68000, (int) $row->annual_unit_amount_pence);
        $this->assertNull($row->stripe_price_id);
        $this->assertNull($row->annual_stripe_price_id);
        $this->assertTrue((bool) $row->is_active);

        $prices = $this->storedPrices($row);
        $this->assertSame(array_keys(self::OTHER_CURRENCIES), array_keys($prices));
        $this->assertSame(5000, $prices['GBP']['unit_amount_minor']);
        $this->assertSame('', $prices['GBP']['stripe_price_id']);
        $this->assertSame('', $prices['GBP']['annual_stripe_price_id']);
    }

    public function test_row_already_at_the_new_prices_keeps_every_stripe_id(): void
    {
        $prices = [];
        foreach (self::OTHER_CURRENCIES as $currency => [$monthly, $yearly]) {
            $prices[$currency] = [
                'unit_amount_minor' => $monthly,
                'stripe_price_id' => "price_{$currency}_monthly",
                'annual_unit_amount_minor' => $yearly,
                'annual_stripe_price_id' => "price_{$currency}_yearly",
            ];
        }

        DB::table('package_addons')->where('key', 'classes')->update([
            'currency' => 'USD',
            'unit_amount_pence' => 6800,
            'annual_unit_amount_pence' => 68000,
            'stripe_price_id' => 'price_USD_monthly',
            'annual_stripe_price_id' => 'price_USD_yearly',
            'prices' => json_encode($prices),
        ]);

        $this->runMigration();

        $row = $this->classesRow();

        $this->assertSame('price_USD_monthly', $row->stripe_price_id);
        $this->assertSame('price_USD_yearly', $row->annual_stripe_price_id);
        $this->assertEquals($prices, $this->storedPrices($row));
    }

    public function test_only_the_ids_whose_amount_is_unchanged_are_kept(): void
    {
        // A row an admin already moved to £50 a month in pounds: the base
        // columns are GBP here, and the dollar price sits in the JSON.
        DB::table('package_addons')->where('key', 'classes')->update([
            'currency' => 'GBP',
            'unit_amount_pence' => 5000,
            'annual_unit_amount_pence' => 45000,
            'stripe_price_id' => 'price_gbp_monthly',
            'annual_stripe_price_id' => 'price_gbp_yearly_old_amount',
            'prices' => json_encode([
                'USD' => [
                    'unit_amount_minor' => 4900,
                    'stripe_price_id' => 'price_usd_monthly_old_amount',
                    'annual_unit_amount_minor' => 68000,
                    'annual_stripe_price_id' => 'price_usd_yearly',
                ],
            ]),
        ]);

        $this->runMigration();

        $row = $this->classesRow();
        $prices = $this->storedPrices($row);

        $this->assertSame('USD', $row->currency);
        $this->assertSame(6800, (int) $row->unit_amount_pence);
        $this->assertNull($row->stripe_price_id);
        $this->assertSame('price_usd_yearly', $row->annual_stripe_price_id);

        $this->assertSame(5000, $prices['GBP']['unit_amount_minor']);
        $this->assertSame('price_gbp_monthly', $prices['GBP']['stripe_price_id']);
        $this->assertSame(50000, $prices['GBP']['annual_unit_amount_minor']);
        $this->assertSame('', $prices['GBP']['annual_stripe_price_id']);
    }

    public function test_missing_row_is_inserted(): void
    {
        DB::table('package_addons')->where('key', 'classes')->delete();

        $this->runMigration();

        $row = $this->classesRow();

        $this->assertSame('Classes', $row->label);
        $this->assertSame(
            'Run classes with schedules, trainer accounts and member bookings. Includes up to 35 classes and 10 trainers.',
            $row->description
        );
        $this->assertSame('/month', $row->price_suffix);
        $this->assertSame('Operations', $row->category);
        $this->assertSame('blue', $row->category_tone);
        $this->assertSame('addon', $row->icon);
        $this->assertSame('classes', $row->grants_feature);
        $this->assertSame('paid_package', $row->eligibility_rule);
        $this->assertSame('fixed', $row->quantity_mode);
        $this->assertFalse((bool) $row->is_system);
        $this->assertTrue((bool) $row->is_active);
        $this->assertSame(80, (int) $row->sort_order);

        $this->assertSame('USD', $row->currency);
        $this->assertSame(6800, (int) $row->unit_amount_pence);
        $this->assertSame(68000, (int) $row->annual_unit_amount_pence);
        $this->assertNull($row->stripe_price_id);
        $this->assertNull($row->annual_stripe_price_id);
        $this->assertSame(array_keys(self::OTHER_CURRENCIES), array_keys($this->storedPrices($row)));

        $service = $this->app->make(PackageAddonConfigService::class);
        $service->flush();
        $this->assertSame('£50/month', $service->formattedUnitAmountLabel('classes', '/month', 'GBP'));
    }

    public function test_wording_an_admin_edited_survives(): void
    {
        DB::table('package_addons')->where('key', 'classes')->update([
            'label' => 'Group classes',
            'description' => 'Timetables and bookings for your studio.',
            'category' => 'Studio',
            'sort_order' => 15,
            'unit_amount_pence' => 4900,
        ]);

        $this->runMigration();

        $row = $this->classesRow();

        $this->assertSame('Group classes', $row->label);
        $this->assertSame('Timetables and bookings for your studio.', $row->description);
        $this->assertSame('Studio', $row->category);
        $this->assertSame(15, (int) $row->sort_order);
        $this->assertSame(6800, (int) $row->unit_amount_pence);
    }

    public function test_node_without_the_yearly_columns_updates_the_row_without_them(): void
    {
        DB::table('package_addons')->where('key', 'classes')->update([
            'currency' => 'GBP',
            'unit_amount_pence' => 4900,
            'annual_unit_amount_pence' => 12345,
            'stripe_price_id' => 'price_old_monthly',
            'annual_stripe_price_id' => 'price_left_alone',
            'prices' => null,
        ]);

        $this->reportYearlyColumnsMissing();
        $this->runMigration();

        $row = $this->classesRow();

        $this->assertSame('USD', $row->currency);
        $this->assertSame(6800, (int) $row->unit_amount_pence);
        $this->assertNull($row->stripe_price_id);
        $this->assertSame(5000, $this->storedPrices($row)['GBP']['unit_amount_minor']);

        // The yearly columns are not written at all, so a node that lacks
        // them never sees a statement naming them.
        $this->assertSame(12345, (int) $row->annual_unit_amount_pence);
        $this->assertSame('price_left_alone', $row->annual_stripe_price_id);
    }

    public function test_node_without_the_yearly_columns_inserts_the_row_without_them(): void
    {
        DB::table('package_addons')->where('key', 'classes')->delete();

        $this->reportYearlyColumnsMissing();
        $this->runMigration();

        $row = $this->classesRow();

        $this->assertSame('Classes', $row->label);
        $this->assertSame('USD', $row->currency);
        $this->assertSame(6800, (int) $row->unit_amount_pence);
        $this->assertNull($row->annual_unit_amount_pence);
        $this->assertNull($row->annual_stripe_price_id);
        $this->assertSame(array_keys(self::OTHER_CURRENCIES), array_keys($this->storedPrices($row)));
    }

    /**
     * Makes the schema checks answer the way a very old node would: the table
     * is there, the two yearly columns are not. The real table keeps them, so
     * the test can still read what the migration did and did not write.
     */
    private function reportYearlyColumnsMissing(): void
    {
        Schema::shouldReceive('hasTable')->with('package_addons')->andReturn(true);
        Schema::shouldReceive('hasColumn')
            ->with('package_addons', Mockery::anyOf('annual_unit_amount_pence', 'annual_stripe_price_id'))
            ->andReturn(false);
    }

    private function runMigration(): void
    {
        $migration = require database_path('migrations/2026_10_02_120000_price_classes_addon_in_every_currency.php');
        $migration->up();
    }

    /**
     * The prices JSON keyed by currency code in alphabetical order. A JSON
     * column does not promise to hand keys back in the order they were
     * written, so the order is fixed here before comparing.
     *
     * @return array<string, array<string, mixed>>
     */
    private function storedPrices(object $row): array
    {
        $prices = json_decode((string) $row->prices, true);

        $this->assertIsArray($prices);
        ksort($prices);

        return $prices;
    }

    private function classesRow(): object
    {
        $row = DB::table('package_addons')->where('key', 'classes')->first();

        $this->assertNotNull($row, 'The classes add-on row is missing.');

        return $row;
    }
}
