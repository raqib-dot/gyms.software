<?php

namespace Database\Seeders;

use App\Models\GymPackage;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Database\Seeder;

class GymPackageSeeder extends Seeder
{
    /**
     * The public catalogue: three tiers, each priced in every supported
     * platform currency. Numbers are the canonical ones from
     * docs/platform-catalogue-2026-09.md (yearly = the yearly column there,
     * billed annually). USD is the base currency carried on the row's own
     * columns; the other nine live in the `prices` JSON map.
     *
     * Shape per tier: code => [currency => [monthly, yearly]].
     *
     * @var array<string, array<string, array{0: float, 1: float}>>
     */
    private const PRICE_TABLE = [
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

    /**
     * @var list<array{
     *     code: string,
     *     name: string,
     *     description: string,
     *     max_members: int,
     *     monthly_email_limit: int,
     *     kiosk_licenses: int,
     *     max_gyms: int,
     *     classes_enabled: bool,
     *     max_classes: int
     * }>
     */
    private const PACKAGES = [
        [
            'code' => 'basic',
            'name' => 'Basic',
            'description' => 'Essential tools for small gyms.',
            'max_members' => 100,
            'monthly_email_limit' => 500,
            'kiosk_licenses' => 1,
            'max_gyms' => 1,
            'classes_enabled' => false,
            'max_classes' => 0,
        ],
        [
            'code' => 'scale',
            'name' => 'Scale',
            'description' => 'Built for expanding fitness businesses.',
            'max_members' => 1500,
            'monthly_email_limit' => 5500,
            'kiosk_licenses' => 8,
            'max_gyms' => 1,
            'classes_enabled' => true,
            'max_classes' => 1,
        ],
        [
            'code' => 'pro',
            'name' => 'Pro',
            'description' => 'Maximum capacity for serious operators.',
            'max_members' => 10000,
            'monthly_email_limit' => 30000,
            'kiosk_licenses' => 20,
            'max_gyms' => 1,
            'classes_enabled' => true,
            'max_classes' => 20,
        ],
    ];

    public function run(): void
    {
        foreach (self::PACKAGES as $index => $package) {
            [$price, $annualPrice, $prices] = $this->pricingFor($package['code']);

            GymPackage::query()->updateOrCreate(
                ['code' => $package['code']],
                [
                    'name' => $package['name'],
                    'description' => $package['description'],
                    'display_order' => $index + 1,
                    'is_active' => true,
                    'is_public' => true,
                    // USD is the base currency on the row's own columns; the
                    // other nine supported currencies each carry an explicit
                    // monthly + yearly price in `prices`. Stripe price IDs are
                    // created by the platform:sync-stripe-catalogue command and
                    // written back here.
                    'currency' => PlatformCurrency::USD,
                    'price' => $price,
                    'annual_price' => $annualPrice,
                    'stripe_price_id' => null,
                    'annual_stripe_price_id' => null,
                    'prices' => $prices,
                    'billing_period' => 'monthly',
                    'features' => [
                        'classes_enabled' => $package['classes_enabled'],
                        'kiosk_signin_register_enabled' => true,
                        'kiosk_signout_enabled' => true,
                        'kiosk_register_enabled' => true,
                        'reports_enabled' => true,
                    ],
                    'limits' => [
                        'max_members' => $package['max_members'],
                        'monthly_email_limit' => $package['monthly_email_limit'],
                        'email_sends_monthly' => $package['monthly_email_limit'],
                        'max_gyms' => $package['max_gyms'],
                        'max_classes' => $package['max_classes'],
                        'kiosk_licenses' => $package['kiosk_licenses'],
                    ],
                ]
            );
        }
    }

    /**
     * The base (USD) monthly price, the base annual price, and the `prices`
     * map for the other supported currencies.
     *
     * @return array{0: float, 1: float, 2: array<string, array{price: float, stripe_price_id: string, annual_price: float, annual_stripe_price_id: string}>}
     */
    private function pricingFor(string $code): array
    {
        $table = self::PRICE_TABLE[$code];
        [$price, $annualPrice] = $table[PlatformCurrency::USD];

        $prices = [];
        foreach ($table as $currency => [$monthly, $yearly]) {
            if ($currency === PlatformCurrency::USD) {
                continue;
            }

            $prices[$currency] = [
                'price' => $monthly,
                'stripe_price_id' => '',
                'annual_price' => $yearly,
                'annual_stripe_price_id' => '',
            ];
        }

        return [$price, $annualPrice, $prices];
    }
}
