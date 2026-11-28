<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use App\Support\Billing\PlatformCurrency;
use Database\Seeders\GymPackageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GymPackageSeederTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Canonical catalogue pricing from docs/platform-catalogue-2026-09.md:
     * code => currency => [monthly, yearly].
     *
     * @var array<string, array<string, array{0: float, 1: float}>>
     */
    private const EXPECTED_PRICES = [
        'basic' => [
            'GBP' => [50.0, 500.0],
            'EUR' => [59.0, 590.0],
            'USD' => [68.0, 680.0],
            'CAD' => [94.0, 940.0],
            'AED' => [248.0, 2480.0],
            'AUD' => [95.0, 950.0],
            'NZD' => [117.0, 1170.0],
            'SGD' => [86.0, 860.0],
            'HKD' => [528.0, 5280.0],
            'INR' => [6500.0, 65000.0],
        ],
        'scale' => [
            'GBP' => [250.0, 2500.0],
            'EUR' => [292.0, 2920.0],
            'USD' => [337.0, 3370.0],
            'CAD' => [469.0, 4690.0],
            'AED' => [1237.0, 12370.0],
            'AUD' => [472.0, 4720.0],
            'NZD' => [585.0, 5850.0],
            'SGD' => [429.0, 4290.0],
            'HKD' => [2639.0, 26390.0],
            'INR' => [32300.0, 323000.0],
        ],
        'pro' => [
            'GBP' => [420.0, 4200.0],
            'EUR' => [490.0, 4900.0],
            'USD' => [567.0, 5670.0],
            'CAD' => [788.0, 7880.0],
            'AED' => [2078.0, 20780.0],
            'AUD' => [793.0, 7930.0],
            'NZD' => [982.0, 9820.0],
            'SGD' => [720.0, 7200.0],
            'HKD' => [4436.0, 44360.0],
            'INR' => [54300.0, 543000.0],
        ],
    ];

    public function test_it_seeds_the_platform_package_catalog(): void
    {
        $this->seed(GymPackageSeeder::class);

        $packages = GymPackage::query()
            ->orderBy('display_order')
            ->get()
            ->keyBy('code');

        // The public catalogue is three tiers: BASIC, SCALE, PRO.
        $this->assertSame(['basic', 'scale', 'pro'], $packages->keys()->all());

        // USD is the base currency on the row's own columns.
        $this->assertSame('68.00', (string) $packages['basic']->price);
        $this->assertSame('337.00', (string) $packages['scale']->price);
        $this->assertSame('567.00', (string) $packages['pro']->price);

        $this->assertSame('680.00', (string) $packages['basic']->annual_price);
        $this->assertSame('3370.00', (string) $packages['scale']->annual_price);
        $this->assertSame('5670.00', (string) $packages['pro']->annual_price);

        // Features and limits are unchanged by the reprice.
        $this->assertSame(100, $packages['basic']->limit('max_members'));
        $this->assertSame(1500, $packages['scale']->limit('max_members'));
        $this->assertSame(10000, $packages['pro']->limit('max_members'));

        $this->assertSame(500, $packages['basic']->limit('monthly_email_limit'));
        $this->assertSame(5500, $packages['scale']->limit('monthly_email_limit'));
        $this->assertSame(30000, $packages['pro']->limit('monthly_email_limit'));

        $this->assertSame(1, $packages['basic']->limit('kiosk_licenses'));
        $this->assertSame(8, $packages['scale']->limit('kiosk_licenses'));
        $this->assertSame(20, $packages['pro']->limit('kiosk_licenses'));

        $this->assertSame('Essential tools for small gyms.', $packages['basic']->description);
        $this->assertSame('Maximum capacity for serious operators.', $packages['pro']->description);

        $this->assertFalse($packages['basic']->hasFeature('classes_enabled'));
        $this->assertSame(1, $packages['scale']->limit('max_classes'));
        $this->assertSame(20, $packages['pro']->limit('max_classes'));

        foreach ($packages as $code => $package) {
            $this->assertTrue($package->is_active);
            $this->assertTrue($package->is_public);
            $this->assertSame('USD', $package->currency);
            $this->assertSame('monthly', $package->billing_period);
            $this->assertSame(1, $package->limit('max_gyms'));
            $this->assertTrue($package->hasFeature('kiosk'));
            $this->assertTrue($package->hasFeature('reports_enabled'));

            // Every supported currency is priced, monthly and yearly; the USD
            // base never appears inside `prices`.
            $available = $package->availableCurrencies();
            sort($available);
            $supported = PlatformCurrency::SUPPORTED;
            sort($supported);
            $this->assertSame($supported, $available);
            $this->assertArrayNotHasKey('USD', $package->additionalPrices());

            foreach (self::EXPECTED_PRICES[$code] as $currency => [$monthly, $yearly]) {
                $monthlyEntry = $package->priceFor($currency);
                $this->assertSame($currency, $monthlyEntry['currency'], "{$code} monthly {$currency}");
                $this->assertSame($monthly, $monthlyEntry['price'], "{$code} monthly {$currency}");

                $yearlyEntry = $package->priceForPeriod($currency, 'yearly');
                $this->assertNotNull($yearlyEntry, "{$code} yearly {$currency}");
                $this->assertSame($currency, $yearlyEntry['currency'], "{$code} yearly {$currency}");
                $this->assertSame($yearly, $yearlyEntry['price'], "{$code} yearly {$currency}");
            }
        }
    }

    public function test_seeding_is_idempotent(): void
    {
        $this->seed(GymPackageSeeder::class);
        $this->seed(GymPackageSeeder::class);

        $this->assertSame(3, GymPackage::query()->count());
        $this->assertSame('337.00', (string) GymPackage::query()->where('code', 'scale')->firstOrFail()->price);
    }
}
