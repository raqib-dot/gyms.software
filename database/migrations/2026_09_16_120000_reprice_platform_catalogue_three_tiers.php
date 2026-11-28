<?php

use App\Support\Billing\PlatformCurrency;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reprice the platform subscription catalogue to the September 2026 price
 * list (docs/platform-catalogue-2026-09.md): three public tiers — BASIC,
 * SCALE, PRO — each with an explicit monthly and yearly price in all ten
 * supported currencies. USD stays the base currency on the row's own
 * columns; the other nine live in the `prices` JSON map with an annual
 * variant per entry.
 *
 * The retired tiers (starter, growth, business) are not deleted or repriced:
 * they stay active so existing subscribers keep billing and webhook matching
 * keeps working, but is_public flips to false so they disappear from every
 * marketing and signup surface.
 *
 * Every Stripe price ID on a repriced row is archived into
 * legacy_stripe_price_ids (merged with whatever the USD migration already
 * archived there) before the row is overwritten, so a subscription still
 * billing on an old price object stays traceable to its package. The live
 * ID columns are then cleared — they point at price objects Stripe holds at
 * the old amounts — and the platform:sync-stripe-catalogue command creates
 * the new Stripe prices and writes their IDs back.
 *
 * Idempotent: re-running it produces the same rows, and the archive merge
 * only ever adds IDs.
 */
return new class extends Migration
{
    /**
     * Canonical catalogue pricing: code => currency => [monthly, yearly].
     * Mirrors GymPackageSeeder; both read docs/platform-catalogue-2026-09.md.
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
     * Tier metadata (name, description, display order, features, limits) —
     * unchanged by the reprice, written here so a fresh install gets complete
     * rows even when the seeder has not run yet.
     *
     * @var array<string, array<string, mixed>>
     */
    private const TIERS = [
        'basic' => [
            'name' => 'Basic',
            'description' => 'Essential tools for small gyms.',
            'display_order' => 1,
            'features' => [
                'classes_enabled' => false,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signout_enabled' => true,
                'kiosk_register_enabled' => true,
                'reports_enabled' => true,
            ],
            'limits' => [
                'max_members' => 100,
                'monthly_email_limit' => 500,
                'email_sends_monthly' => 500,
                'max_gyms' => 1,
                'max_classes' => 0,
                'kiosk_licenses' => 1,
            ],
        ],
        'scale' => [
            'name' => 'Scale',
            'description' => 'Built for expanding fitness businesses.',
            'display_order' => 2,
            'features' => [
                'classes_enabled' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signout_enabled' => true,
                'kiosk_register_enabled' => true,
                'reports_enabled' => true,
            ],
            'limits' => [
                'max_members' => 1500,
                'monthly_email_limit' => 5500,
                'email_sends_monthly' => 5500,
                'max_gyms' => 1,
                'max_classes' => 1,
                'kiosk_licenses' => 8,
            ],
        ],
        'pro' => [
            'name' => 'Pro',
            'description' => 'Maximum capacity for serious operators.',
            'display_order' => 3,
            'features' => [
                'classes_enabled' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signout_enabled' => true,
                'kiosk_register_enabled' => true,
                'reports_enabled' => true,
            ],
            'limits' => [
                'max_members' => 10000,
                'monthly_email_limit' => 30000,
                'email_sends_monthly' => 30000,
                'max_gyms' => 1,
                'max_classes' => 20,
                'kiosk_licenses' => 20,
            ],
        ],
    ];

    /** Tiers removed from the public catalogue but kept billable. */
    private const RETIRED_TIERS = ['starter', 'growth', 'business'];

    public function up(): void
    {
        if (! Schema::hasTable('gym_packages') || ! Schema::hasColumn('gym_packages', 'currency')) {
            return;
        }

        $this->repricePublicTiers();
        $this->retireLegacyTiers();
    }

    /**
     * Irreversible for pricing. The old six-tier amounts are overwritten, not
     * moved anywhere this could read them back, so restoring them means
     * re-entering the prices in Software Admin. The Stripe price IDs are the
     * exception: they are archived on the row, not dropped, because existing
     * subscriptions still bill on those price objects and must stay matchable.
     */
    public function down(): void {}

    private function repricePublicTiers(): void
    {
        $hasPrices = Schema::hasColumn('gym_packages', 'prices');
        $hasAnnual = Schema::hasColumn('gym_packages', 'annual_price');
        $hasArchive = Schema::hasColumn('gym_packages', 'legacy_stripe_price_ids');

        foreach (self::TIERS as $code => $tier) {
            [$monthly, $yearly] = self::PRICE_TABLE[$code][PlatformCurrency::USD];

            $prices = [];
            foreach (self::PRICE_TABLE[$code] as $currency => [$currencyMonthly, $currencyYearly]) {
                if ($currency === PlatformCurrency::USD) {
                    continue;
                }

                $prices[$currency] = [
                    'price' => $currencyMonthly,
                    'stripe_price_id' => '',
                    'annual_price' => $currencyYearly,
                    'annual_stripe_price_id' => '',
                ];
            }

            $row = [
                'code' => $code,
                'name' => $tier['name'],
                'description' => $tier['description'],
                'display_order' => $tier['display_order'],
                'is_active' => true,
                'is_public' => true,
                'currency' => PlatformCurrency::USD,
                'price' => $monthly,
                'billing_period' => 'monthly',
                'stripe_price_id' => null,
                'features' => json_encode($tier['features']),
                'limits' => json_encode($tier['limits']),
            ];

            if ($hasAnnual) {
                $row['annual_price'] = $yearly;
                $row['annual_stripe_price_id'] = null;
            }

            if ($hasPrices) {
                $row['prices'] = json_encode($prices);
            }

            $existing = DB::table('gym_packages')->where('code', $code)->first();

            if ($existing === null) {
                $row['created_at'] = now();
                $row['updated_at'] = now();
                DB::table('gym_packages')->insert($row);

                continue;
            }

            // Archive every Stripe price ID the row currently carries before
            // overwriting them, merged into whatever is already archived.
            if ($hasArchive) {
                $archive = $this->mergedLegacyArchive($existing);
                $row['legacy_stripe_price_ids'] = $archive !== [] ? json_encode($archive) : null;
            }

            $row['updated_at'] = now();
            DB::table('gym_packages')->where('id', $existing->id)->update($row);
        }
    }

    /**
     * Retired tiers stay active and keep their prices so existing subscribers
     * keep billing; they only stop being offered to new gyms.
     */
    private function retireLegacyTiers(): void
    {
        if (! Schema::hasColumn('gym_packages', 'is_public')) {
            return;
        }

        DB::table('gym_packages')
            ->whereIn('code', self::RETIRED_TIERS)
            ->update(['is_public' => false, 'updated_at' => now()]);
    }

    /**
     * The row's existing archive plus every Stripe price ID it still carries,
     * keyed by currency code: ['GBP' => ['price_…'], 'USD' => ['price_…']].
     *
     * @return array<string, array<int, string>>
     */
    private function mergedLegacyArchive(object $row): array
    {
        $archive = [];

        $existingArchive = is_string($row->legacy_stripe_price_ids ?? null)
            ? json_decode($row->legacy_stripe_price_ids, true)
            : ($row->legacy_stripe_price_ids ?? null);
        foreach (is_array($existingArchive) ? $existingArchive : [] as $code => $ids) {
            $code = strtoupper(trim((string) $code));
            if ($code === '') {
                continue;
            }

            $archive[$code] = array_values(array_filter(array_map('strval', (array) $ids)));
        }

        $base = $this->baseCurrency($row->currency ?? null);
        $archive[$base] = array_merge($archive[$base] ?? [], [
            $this->stripePriceId($row->stripe_price_id ?? null),
            $this->stripePriceId($row->annual_stripe_price_id ?? null),
        ]);

        $decoded = is_string($row->prices ?? null) ? json_decode($row->prices, true) : ($row->prices ?? null);
        foreach (is_array($decoded) ? $decoded : [] as $code => $entry) {
            $code = strtoupper(trim((string) $code));
            if ($code === '' || $code === $base || ! is_array($entry)) {
                continue;
            }

            $archive[$code] = array_merge($archive[$code] ?? [], [
                $this->stripePriceId($entry['stripe_price_id'] ?? null),
                $this->stripePriceId($entry['annual_stripe_price_id'] ?? null),
            ]);
        }

        return array_filter(array_map(
            static fn (array $ids): array => array_values(array_unique(array_filter($ids))),
            $archive
        ));
    }

    /**
     * How the models read the column: an empty currency means the platform
     * default (USD).
     */
    private function baseCurrency(mixed $currency): string
    {
        $normalized = strtoupper(trim((string) $currency));

        return $normalized !== '' ? $normalized : PlatformCurrency::DEFAULT;
    }

    private function stripePriceId(mixed $value): ?string
    {
        $id = trim((string) $value);

        return $id !== '' ? $id : null;
    }
};
