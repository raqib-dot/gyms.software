<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * September 2026 catalogue reprice (docs/platform-catalogue-2026-09.md):
 * relabels and reprices the add-ons in every supported platform currency,
 * adds yearly add-on pricing, and introduces the telephone_app add-on.
 *
 * All amounts are minor units. The base currency columns are USD; the other
 * nine platform currencies live in the `prices` JSON, now carrying both
 * `unit_amount_minor` and `annual_unit_amount_minor` per entry.
 *
 * Stripe price IDs on the repriced rows are cleared — the
 * platform:sync-stripe-catalogue command creates the new Stripe prices and
 * writes the IDs back. Per-gym billing records (gym_package_addons) are NOT
 * touched here. The `pos` and `classes` rows are intentionally left as-is.
 */
return new class extends Migration
{
    /**
     * Canonical price table from docs/platform-catalogue-2026-09.md.
     * currency => [monthly minor, yearly minor]
     *
     * @var array<string, array<string, array{0: int, 1: int}>>
     */
    private const PRICES = [
        'extra_kiosk' => [
            'GBP' => [1900, 19000],
            'EUR' => [2300, 23000],
            'USD' => [2600, 26000],
            'CAD' => [3600, 36000],
            'AED' => [9400, 94000],
            'AUD' => [3600, 36000],
            'NZD' => [4500, 45000],
            'SGD' => [3300, 33000],
            'HKD' => [20100, 201000],
            'INR' => [250000, 2500000],
        ],
        'custom_website' => [
            'GBP' => [4900, 49000],
            'EUR' => [5800, 58000],
            'USD' => [6600, 66000],
            'CAD' => [9200, 92000],
            'AED' => [24300, 243000],
            'AUD' => [9300, 93000],
            'NZD' => [11500, 115000],
            'SGD' => [8400, 84000],
            'HKD' => [51800, 518000],
            'INR' => [640000, 6400000],
        ],
        'qr_access' => [
            // Yearly == monthly for every currency except INR, per the spec.
            'GBP' => [1600, 1600],
            'EUR' => [1900, 1900],
            'USD' => [2200, 2200],
            'CAD' => [3000, 3000],
            'AED' => [8000, 8000],
            'AUD' => [3100, 3100],
            'NZD' => [3800, 3800],
            'SGD' => [2800, 2800],
            'HKD' => [16900, 16900],
            'INR' => [210000, 2100000],
        ],
        'fingerprint_access' => [
            'GBP' => [1600, 1600],
            'EUR' => [1900, 1900],
            'USD' => [2200, 2200],
            'CAD' => [3000, 3000],
            'AED' => [8000, 8000],
            'AUD' => [3100, 3100],
            'NZD' => [3800, 3800],
            'SGD' => [2800, 2800],
            'HKD' => [16900, 16900],
            'INR' => [210000, 2100000],
        ],
        'rfid_access' => [
            'GBP' => [1600, 1600],
            'EUR' => [1900, 1900],
            'USD' => [2200, 2200],
            'CAD' => [3000, 3000],
            'AED' => [8000, 8000],
            'AUD' => [3100, 3100],
            'NZD' => [3800, 3800],
            'SGD' => [2800, 2800],
            'HKD' => [16900, 16900],
            'INR' => [210000, 2100000],
        ],
        'branded_app' => [
            'GBP' => [25000, 250000],
            'EUR' => [29200, 292000],
            'USD' => [33700, 337000],
            'CAD' => [46900, 469000],
            'AED' => [123700, 1237000],
            'AUD' => [47200, 472000],
            'NZD' => [58400, 584000],
            'SGD' => [42900, 429000],
            'HKD' => [263800, 2638000],
            'INR' => [3230000, 32300000],
        ],
        'telephone_app' => [
            'GBP' => [25000, 250000],
            'EUR' => [29200, 292000],
            'USD' => [33700, 337000],
            'CAD' => [46900, 469000],
            'AED' => [123700, 1237000],
            'AUD' => [47200, 472000],
            'NZD' => [58400, 584000],
            'SGD' => [42900, 429000],
            'HKD' => [263800, 2638000],
            'INR' => [3230000, 32300000],
        ],
    ];

    /**
     * New labels and descriptions per the spec.
     *
     * @var array<string, array{label: string, description: string}>
     */
    private const COPY = [
        'extra_kiosk' => [
            'label' => 'Extra Kiosks Including POS',
            'description' => 'Add more kiosk terminals, with POS included, without changing your package.',
        ],
        'custom_website' => [
            'label' => 'Your own domain + Pick a design',
            'description' => 'A public website on your own domain with a design you pick, membership sign-up and contact enquiries.',
        ],
        'qr_access' => [
            'label' => 'QR Access',
            'description' => 'Let members check in from QR codes on their own device. BYOD required.',
        ],
        'fingerprint_access' => [
            'label' => 'Fingerprint Access',
            'description' => 'Enable fingerprint check-in for supported terminals. Fingerprint scanner and internet connection required.',
        ],
        'rfid_access' => [
            'label' => 'RFID Access',
            'description' => 'Enable RFID card or fob check-in. Internet connection and custom app required.',
        ],
        'branded_app' => [
            'label' => 'Custom App (Android + iOS + Web)',
            'description' => 'A gym-branded custom app across Android, iOS and web.',
        ],
        'telephone_app' => [
            'label' => 'Telephone Management App',
            'description' => 'A gym-branded telephone management app across Android, iOS and web. Provisioned manually after purchase.',
        ],
    ];

    /**
     * Full row attributes for the brand-new telephone_app add-on (mirrors
     * branded_app: generic paid-package rule, no feature gate — the app is
     * provisioned manually).
     *
     * @var array<string, mixed>
     */
    private const TELEPHONE_APP_ROW = [
        'key' => 'telephone_app',
        'price_suffix' => '/month',
        'category' => 'Engagement',
        'category_tone' => 'pink',
        'icon' => 'mobile',
        'grants_feature' => null,
        'eligibility_rule' => 'paid_package',
        'quantity_mode' => 'fixed',
        'is_active' => true,
        'is_system' => true,
        'sort_order' => 80,
    ];

    public function up(): void
    {
        if (! Schema::hasTable('package_addons')) {
            return;
        }

        $hasAnnualColumns = Schema::hasColumn('package_addons', 'annual_unit_amount_pence')
            && Schema::hasColumn('package_addons', 'annual_stripe_price_id');

        $now = now();

        foreach (self::PRICES as $key => $pricesByCurrency) {
            $usd = $pricesByCurrency['USD'];

            $attributes = [
                'label' => self::COPY[$key]['label'],
                'description' => self::COPY[$key]['description'],
                'currency' => 'USD',
                'unit_amount_pence' => $usd[0],
                // Repriced: the old Stripe prices no longer match. New prices
                // are created by platform:sync-stripe-catalogue and written back.
                'stripe_price_id' => null,
                'prices' => json_encode($this->pricesJson($pricesByCurrency)),
                'updated_at' => $now,
            ];

            if ($hasAnnualColumns) {
                $attributes['annual_unit_amount_pence'] = $usd[1];
                $attributes['annual_stripe_price_id'] = null;
            }

            $exists = DB::table('package_addons')->where('key', $key)->exists();

            if ($exists) {
                DB::table('package_addons')->where('key', $key)->update($attributes);

                continue;
            }

            // Only the new add-on is inserted here; the shipped add-ons are
            // seeded by their own migrations, but a fresh database running the
            // migrations in order still needs the row to exist.
            if ($key !== 'telephone_app') {
                DB::table('package_addons')->insert([
                    'key' => $key,
                    ...$attributes,
                    'price_suffix' => $key === 'extra_kiosk' ? '/month/kiosk' : '/month',
                    'category' => 'General',
                    'category_tone' => 'blue',
                    'icon' => 'addon',
                    'grants_feature' => $key === 'custom_website' ? 'website' : null,
                    'eligibility_rule' => 'paid_package',
                    'quantity_mode' => $key === 'extra_kiosk' ? 'variable' : 'fixed',
                    'is_active' => true,
                    'is_system' => in_array($key, ['extra_kiosk', 'qr_access', 'fingerprint_access', 'rfid_access', 'branded_app'], true),
                    'sort_order' => 0,
                    'created_at' => $now,
                ]);

                continue;
            }

            DB::table('package_addons')->insert([
                ...self::TELEPHONE_APP_ROW,
                ...$attributes,
                'created_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // No-op: re-running the previous catalogue state would need the old
        // prices, which are intentionally superseded. Restoring is a deploy
        // rollback concern, not a migration concern.
    }

    /**
     * The non-base (non-USD) currencies with monthly and annual minor amounts;
     * Stripe price IDs start empty and are filled by the sync command.
     *
     * @param  array<string, array{0: int, 1: int}>  $pricesByCurrency
     * @return array<string, array{unit_amount_minor: int, stripe_price_id: string, annual_unit_amount_minor: int, annual_stripe_price_id: string}>
     */
    private function pricesJson(array $pricesByCurrency): array
    {
        $prices = [];

        foreach ($pricesByCurrency as $currency => [$monthly, $yearly]) {
            if ($currency === 'USD') {
                continue;
            }

            $prices[$currency] = [
                'unit_amount_minor' => $monthly,
                'stripe_price_id' => '',
                'annual_unit_amount_minor' => $yearly,
                'annual_stripe_price_id' => '',
            ];
        }

        ksort($prices);

        return $prices;
    }
};
