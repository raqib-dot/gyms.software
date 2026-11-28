<?php

use App\Support\Billing\PlatformCurrency;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Quote the platform's own price list in one currency: USD.
 *
 * 2026_08_26_170000 moved the catalogue defaults to USD but left the existing
 * rows in GBP, so the six shipped add-ons had no USD price at all. Because
 * PackageAddonConfigService::priceFor falls back to a row's base price when
 * the requested currency has no entry, an American visitor read "$49" plan
 * cards above "£99/month" add-on rows on /pricing.
 *
 * Rather than carry three price lists, the platform now publishes one in USD
 * and lets Stripe adaptive pricing localise it at checkout — which is already
 * how the admin package form behaves, since a save there clears the
 * per-currency entries. So every package and add-on moves to a USD base and
 * the other currencies go with it. BillingCurrencyResolver::resolveForCatalogue
 * then reads USD for every visitor without being widened, because USD is the
 * only currency the whole catalogue shares.
 *
 * A row that already carries a USD entry is repriced to it: that is a real USD
 * price somebody configured. A row without one keeps its amount, because the
 * shipped catalogue was priced at parity across the three currencies —
 * GymPackageSeeder writes the same number for GBP, USD and EUR.
 *
 * Stripe price IDs on a row that was not already USD are cleared. They point
 * at price objects Stripe holds in GBP or EUR, and keeping them would quote a
 * gym dollars and charge it pounds. New USD prices have to be created in
 * Stripe and entered in Software Admin → Packages / Add-ons before signup
 * checkout can bill those rows again.
 *
 * gym_package_addons is deliberately left alone: those rows record what
 * individual gyms are already billed, and a gym paying in GBP keeps paying in
 * GBP until its own billing currency changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->addLegacyPriceIdArchive();
        $this->repricePackages();
        $this->repriceAddons();
    }

    /**
     * Irreversible for pricing. The GBP and EUR amounts are removed rather than
     * moved somewhere this could read them back, so restoring them means
     * re-entering the prices in Software Admin.
     *
     * The Stripe price IDs are the exception: they are archived, not dropped.
     * A gym that is already paying subscribes to a Stripe price object held in
     * GBP, and StripeSubscriptionPackageSyncService identifies which package a
     * live subscription belongs to by matching that ID. Clearing the ID off the
     * row is right — checkout must never quote dollars and charge pounds — but
     * forgetting it would leave every existing non-USD subscriber unmatchable.
     */
    public function down(): void {}

    /**
     * Somewhere to keep the Stripe price IDs this migration retires, so a
     * subscription still billing on one can still be traced to its package.
     */
    private function addLegacyPriceIdArchive(): void
    {
        if (! Schema::hasTable('gym_packages')
            || Schema::hasColumn('gym_packages', 'legacy_stripe_price_ids')) {
            return;
        }

        Schema::table('gym_packages', function (Blueprint $table): void {
            $table->json('legacy_stripe_price_ids')->nullable()->after('prices');
        });
    }

    /**
     * Every Stripe price ID on the row that is not the USD one, keyed by the
     * currency Stripe holds it in: ['GBP' => ['price_monthly', 'price_annual']].
     *
     * @return array<string, array<int, string>>|null
     */
    private function retiredPriceIds(object $row): ?array
    {
        $archive = [];

        $base = $this->baseCurrency($row->currency ?? null);
        if ($base !== PlatformCurrency::USD) {
            $archive[$base] = [
                $this->stripePriceId($row->stripe_price_id ?? null),
                $this->stripePriceId($row->annual_stripe_price_id ?? null),
            ];
        }

        $decoded = is_string($row->prices ?? null) ? json_decode($row->prices, true) : ($row->prices ?? null);
        foreach (is_array($decoded) ? $decoded : [] as $code => $entry) {
            $code = strtoupper(trim((string) $code));
            if ($code === '' || $code === PlatformCurrency::USD || ! is_array($entry)) {
                continue;
            }

            $archive[$code] = array_merge($archive[$code] ?? [], [
                $this->stripePriceId($entry['stripe_price_id'] ?? null),
                $this->stripePriceId($entry['annual_stripe_price_id'] ?? null),
            ]);
        }

        $archive = array_filter(array_map(
            static fn (array $ids): array => array_values(array_unique(array_filter($ids))),
            $archive
        ));

        return $archive !== [] ? $archive : null;
    }

    private function repricePackages(): void
    {
        if (! Schema::hasTable('gym_packages') || ! Schema::hasColumn('gym_packages', 'currency')) {
            return;
        }

        $hasPrices = Schema::hasColumn('gym_packages', 'prices');
        $hasAnnual = Schema::hasColumn('gym_packages', 'annual_price');

        foreach (DB::table('gym_packages')->orderBy('id')->get() as $row) {
            $wasUsd = $this->baseCurrency($row->currency ?? null) === PlatformCurrency::USD;
            $usd = $hasPrices ? $this->usdEntry($row->prices ?? null) : null;

            $update = ['currency' => PlatformCurrency::USD];
            if ($hasPrices) {
                $update['prices'] = null;
            }

            // Keep the IDs Stripe still bills existing subscribers on.
            $retired = $this->retiredPriceIds($row);
            $update['legacy_stripe_price_ids'] = $retired !== null ? json_encode($retired) : null;

            if (! $wasUsd) {
                $update['price'] = $this->amount($usd['price'] ?? null) ?? $row->price;
                $update['stripe_price_id'] = $this->stripePriceId($usd['stripe_price_id'] ?? null);

                if ($hasAnnual) {
                    // No annual USD price means no annual price: the base one
                    // is a pound amount and there is nothing to convert it with.
                    $update['annual_price'] = $this->amount($usd['annual_price'] ?? null);
                    $update['annual_stripe_price_id'] = $this->stripePriceId($usd['annual_stripe_price_id'] ?? null);
                }
            }

            DB::table('gym_packages')->where('id', $row->id)->update($update);
        }
    }

    private function repriceAddons(): void
    {
        if (! Schema::hasTable('package_addons') || ! Schema::hasColumn('package_addons', 'currency')) {
            return;
        }

        $hasPrices = Schema::hasColumn('package_addons', 'prices');

        foreach (DB::table('package_addons')->orderBy('id')->get() as $row) {
            $wasUsd = $this->baseCurrency($row->currency ?? null) === PlatformCurrency::USD;
            $usd = $hasPrices ? $this->usdEntry($row->prices ?? null) : null;

            $update = ['currency' => PlatformCurrency::USD];
            if ($hasPrices) {
                $update['prices'] = null;
            }

            if (! $wasUsd) {
                $minor = $usd['unit_amount_minor'] ?? null;
                if (is_numeric($minor)) {
                    $update['unit_amount_pence'] = max(0, (int) $minor);
                }

                $update['stripe_price_id'] = $this->stripePriceId($usd['stripe_price_id'] ?? null);
            }

            DB::table('package_addons')->where('id', $row->id)->update($update);
        }
    }

    /**
     * How the models read the column: an empty currency means the platform
     * default, which has been USD since 2026_08_26_170000.
     */
    private function baseCurrency(mixed $currency): string
    {
        $normalized = strtoupper(trim((string) $currency));

        return $normalized !== '' ? $normalized : PlatformCurrency::DEFAULT;
    }

    /**
     * The USD entry from a `prices` JSON column, or null when the row has none.
     *
     * @return array<string, mixed>|null
     */
    private function usdEntry(mixed $prices): ?array
    {
        $decoded = is_string($prices) ? json_decode($prices, true) : $prices;
        if (! is_array($decoded)) {
            return null;
        }

        foreach ($decoded as $code => $entry) {
            if (is_array($entry) && strtoupper(trim((string) $code)) === PlatformCurrency::USD) {
                return $entry;
            }
        }

        return null;
    }

    private function amount(mixed $value): ?float
    {
        return is_numeric($value) ? max(0.0, round((float) $value, 2)) : null;
    }

    private function stripePriceId(mixed $value): ?string
    {
        $id = trim((string) $value);

        return $id !== '' ? $id : null;
    }
};
