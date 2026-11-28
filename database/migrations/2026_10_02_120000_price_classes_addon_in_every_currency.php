<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prices the Classes add-on in every platform currency, monthly and yearly,
 * at the Basic plan's price point (docs/platform-catalogue-2026-09.md):
 * GBP 50 a month and GBP 500 a year, with the published amounts for the other
 * nine currencies.
 *
 * All amounts are minor units. The base currency columns are USD; the other
 * nine currencies live in the `prices` JSON.
 *
 * A Stripe price id is kept only where the row already stores this exact
 * amount for that currency and period. Anywhere the amount changes the id is
 * dropped, because it points at a Stripe price for the old amount. The
 * platform:sync-stripe-catalogue command then creates the missing Stripe
 * prices and writes their ids back. This makes the migration safe to run on a
 * node that already has the new prices synced, and safe to run twice.
 *
 * Per-gym billing records (gym_package_addons) are not touched: a gym already
 * paying for Classes keeps its current Stripe price.
 */
return new class extends Migration
{
    private const KEY = 'classes';

    private const BASE_CURRENCY = 'USD';

    /**
     * currency => [monthly minor, yearly minor]
     *
     * @var array<string, array{0: int, 1: int}>
     */
    private const PRICES = [
        'GBP' => [5000, 50000],
        'EUR' => [5900, 59000],
        'USD' => [6800, 68000],
        'CAD' => [9400, 94000],
        'AED' => [24800, 248000],
        'AUD' => [9500, 95000],
        'NZD' => [11700, 117000],
        'SGD' => [8600, 86000],
        'HKD' => [52800, 528000],
        'INR' => [650000, 6500000],
    ];

    /**
     * Written only when the row has to be created. An existing row keeps its
     * own label, description and placement, which an admin may have edited.
     *
     * @var array<string, mixed>
     */
    private const NEW_ROW = [
        'key' => self::KEY,
        'label' => 'Classes',
        'description' => 'Run classes with schedules, trainer accounts and member bookings. Includes up to 35 classes and 10 trainers.',
        'price_suffix' => '/month',
        'category' => 'Operations',
        'category_tone' => 'blue',
        'icon' => 'addon',
        'grants_feature' => 'classes',
        'eligibility_rule' => 'paid_package',
        'quantity_mode' => 'fixed',
        'is_system' => false,
        'sort_order' => 80,
    ];

    public function up(): void
    {
        if (! Schema::hasTable('package_addons')) {
            return;
        }

        // A very old node may not have the yearly columns yet.
        $hasAnnualColumns = Schema::hasColumn('package_addons', 'annual_unit_amount_pence')
            && Schema::hasColumn('package_addons', 'annual_stripe_price_id');

        $row = DB::table('package_addons')->where('key', self::KEY)->first();
        $stored = $row !== null ? $this->storedPrices($row) : [];

        [$monthly, $yearly] = self::PRICES[self::BASE_CURRENCY];
        $now = now();

        $attributes = [
            'currency' => self::BASE_CURRENCY,
            'unit_amount_pence' => $monthly,
            'stripe_price_id' => $this->keptPriceId($stored, self::BASE_CURRENCY, 'monthly', $monthly),
            'prices' => json_encode($this->pricesJson($stored)),
            'is_active' => true,
            'updated_at' => $now,
        ];

        if ($hasAnnualColumns) {
            $attributes['annual_unit_amount_pence'] = $yearly;
            $attributes['annual_stripe_price_id'] = $this->keptPriceId($stored, self::BASE_CURRENCY, 'yearly', $yearly);
        }

        if ($row !== null) {
            DB::table('package_addons')->where('key', self::KEY)->update($attributes);

            return;
        }

        DB::table('package_addons')->insert([
            ...self::NEW_ROW,
            ...$attributes,
            'created_at' => $now,
        ]);
    }

    /**
     * Nothing to undo. The amounts this replaced differ from node to node, and
     * gyms already billed for Classes are recorded in gym_package_addons,
     * which neither direction touches.
     */
    public function down(): void {}

    /**
     * The non-base currencies in the shape PackageAddon::normalizePrices
     * stores them, sorted by currency code.
     *
     * @param  array<string, array<string, array{amount: int|null, id: string}>>  $stored
     * @return array<string, array{unit_amount_minor: int, stripe_price_id: string, annual_unit_amount_minor: int, annual_stripe_price_id: string}>
     */
    private function pricesJson(array $stored): array
    {
        $prices = [];

        foreach (self::PRICES as $currency => [$monthly, $yearly]) {
            if ($currency === self::BASE_CURRENCY) {
                continue;
            }

            $prices[$currency] = [
                'unit_amount_minor' => $monthly,
                'stripe_price_id' => $this->keptPriceId($stored, $currency, 'monthly', $monthly) ?? '',
                'annual_unit_amount_minor' => $yearly,
                'annual_stripe_price_id' => $this->keptPriceId($stored, $currency, 'yearly', $yearly) ?? '',
            ];
        }

        ksort($prices);

        return $prices;
    }

    /**
     * The Stripe price id already stored for this currency and period, but
     * only when it was stored against exactly this amount.
     *
     * @param  array<string, array<string, array{amount: int|null, id: string}>>  $stored
     */
    private function keptPriceId(array $stored, string $currency, string $period, int $amount): ?string
    {
        $entry = $stored[$currency][$period] ?? null;

        if ($entry === null || $entry['amount'] !== $amount || $entry['id'] === '') {
            return null;
        }

        return $entry['id'];
    }

    /**
     * What the row holds right now, per currency and period. The base columns
     * are read as the row's own stored currency, which on an older row may be
     * GBP rather than USD, and they win over a `prices` entry for the same
     * currency.
     *
     * @return array<string, array<string, array{amount: int|null, id: string}>>
     */
    private function storedPrices(object $row): array
    {
        $stored = [];

        $decoded = is_string($row->prices ?? null) ? json_decode($row->prices, true) : null;
        foreach (is_array($decoded) ? $decoded : [] as $code => $entry) {
            $code = strtoupper(trim((string) $code));
            if ($code === '' || ! is_array($entry)) {
                continue;
            }

            $stored[$code] = [
                'monthly' => [
                    'amount' => $this->minorAmount(
                        $entry['unit_amount_minor'] ?? $entry['unit_amount_pence'] ?? $entry['amount_minor'] ?? null
                    ),
                    'id' => trim((string) ($entry['stripe_price_id'] ?? '')),
                ],
                'yearly' => [
                    'amount' => $this->minorAmount(
                        $entry['annual_unit_amount_minor'] ?? $entry['annual_unit_amount_pence'] ?? $entry['annual_amount_minor'] ?? null
                    ),
                    'id' => trim((string) ($entry['annual_stripe_price_id'] ?? '')),
                ],
            ];
        }

        // An empty currency column means the platform default, which is USD.
        $base = strtoupper(trim((string) ($row->currency ?? ''))) ?: self::BASE_CURRENCY;

        $stored[$base] = [
            'monthly' => [
                'amount' => $this->minorAmount($row->unit_amount_pence ?? null),
                'id' => trim((string) ($row->stripe_price_id ?? '')),
            ],
            'yearly' => [
                'amount' => $this->minorAmount($row->annual_unit_amount_pence ?? null),
                'id' => trim((string) ($row->annual_stripe_price_id ?? '')),
            ],
        ];

        return $stored;
    }

    private function minorAmount(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
};
