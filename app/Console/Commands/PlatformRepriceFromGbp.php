<?php

namespace App\Console\Commands;

use App\Models\GymPackage;
use App\Models\PackageAddon;
use App\Services\StripeBillingConfigService;
use App\Support\Billing\PlatformCatalogueStripeGateway;
use App\Support\Billing\PlatformCurrency;
use App\Support\Billing\PlatformFxRates;
use App\Support\Billing\StripeFxQuoteRates;
use App\Support\Billing\StripePlatformCatalogueGateway;
use Illuminate\Console\Command;
use Throwable;

/**
 * Works every non-GBP price in the platform catalogue out from its GBP price
 * at today's exchange rate, so a gym billed in EUR, USD or any other platform
 * currency pays what the GBP price is worth on the day it subscribes.
 *
 * A price is only replaced when today's rate moves it by at least the
 * threshold (2% by default), so the price list and Stripe do not change
 * every day by a few pence. A replaced price gets a new Stripe price that
 * takes over the catalogue lookup key; the old one is left active in Stripe
 * for the gyms already subscribed to it, and a package keeps the old id in
 * legacy_stripe_price_ids so those subscriptions still map to it. The new
 * Stripe price is created before the row changes, so a failed create leaves
 * the old price in place rather than a currency with no price at all.
 *
 * Amounts round to whole units, INR to the nearest 100, as the catalogue
 * table does. Runs on the admin node, which owns the catalogue; client
 * nodes mirror it.
 */
class PlatformRepriceFromGbp extends Command
{
    protected $signature = 'platform:reprice-from-gbp
        {--dry-run : Fetch today\'s rates and show what would change, without creating Stripe prices or writing the DB}
        {--threshold=2 : Replace a price only when today\'s rate moves it by at least this many percent}';

    protected $description = 'Re-convert the platform catalogue\'s non-GBP plan and add-on prices from GBP at today\'s Stripe exchange rate.';

    /** @var array<int, array<int, string>> */
    protected array $rows = [];

    /** Product ids resolved this run, keyed by "catalogue:code". */
    protected array $productCache = [];

    protected int $changed = 0;

    protected int $unchanged = 0;

    protected int $errors = 0;

    public function handle(): int
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            $this->error('The platform catalogue lives on the admin node. Run this there.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $threshold = max(0.0, (float) $this->option('threshold'));

        $stripe = app(StripeBillingConfigService::class)->resolveConfig();
        $secret = trim((string) ($stripe['secret'] ?? ''));
        if ($secret === '') {
            $this->error('Platform Stripe secret is missing (services.stripe.secret / STRIPE_SECRET). Aborting.');

            return self::FAILURE;
        }
        if (! $dryRun && ! (bool) ($stripe['billing_enabled'] ?? false)) {
            $this->error('Platform Stripe billing is disabled (services.stripe.billing_enabled / STRIPE_BILLING_ENABLED). Aborting.');

            return self::FAILURE;
        }

        $targets = array_values(array_diff(PlatformCurrency::supported(), [PlatformCurrency::GBP]));

        try {
            $rates = $this->fxRates($secret)->gbpPerUnit($targets);
        } catch (Throwable $e) {
            $this->error('Could not get today\'s exchange rates, so every price stays as it is: '.$e->getMessage());

            return self::FAILURE;
        }

        foreach ($targets as $currency) {
            if (! isset($rates[$currency])) {
                $this->warn("No {$currency} rate today; {$currency} prices stay as they are.");
            }
        }

        $gateway = $dryRun ? null : $this->gateway($secret);

        $this->repricePackages($gateway, $rates, $threshold, $dryRun);
        $this->repriceAddons($gateway, $rates, $threshold, $dryRun);

        $this->table(['Type', 'Code', 'Currency', 'Period', 'Now', 'From GBP', 'Action'], $this->rows);
        $this->info(sprintf(
            '%s changed=%d unchanged=%d errors=%d (threshold %s%%)',
            $dryRun ? 'Dry run complete.' : 'Reprice complete.',
            $this->changed,
            $this->unchanged,
            $this->errors,
            rtrim(rtrim(number_format($threshold, 2, '.', ''), '0'), '.')
        ));

        return $this->errors > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, float>  $rates
     */
    protected function repricePackages(?PlatformCatalogueStripeGateway $gateway, array $rates, float $threshold, bool $dryRun): void
    {
        $packages = GymPackage::query()
            ->where('is_active', true)
            ->where('is_public', true)
            ->orderBy('display_order')
            ->orderBy('id')
            ->get()
            ->reject(fn (GymPackage $package): bool => strtolower(trim((string) $package->code)) === 'trial');

        foreach ($packages as $package) {
            $table = $package->priceTable();
            $gbp = $table[PlatformCurrency::GBP] ?? null;
            if ($gbp === null) {
                $this->rows[] = ['package', (string) $package->code, '-', '-', '-', '-', 'skipped (no GBP price)'];

                continue;
            }

            // Same pairs platform:sync-stripe-catalogue prices: the base pair
            // in the package's own period, and the annual pair for a package
            // billed monthly.
            $basePeriod = strtolower(trim((string) $package->billing_period)) === 'yearly' ? 'yearly' : 'monthly';
            $slots = [['pair' => 'base', 'period' => $basePeriod]];
            if ($basePeriod === 'monthly') {
                $slots[] = ['pair' => 'annual', 'period' => 'yearly'];
            }

            $dirty = false;
            foreach ($slots as $slot) {
                $amountKey = $slot['pair'] === 'annual' ? 'annual_price' : 'price';
                $idKey = $slot['pair'] === 'annual' ? 'annual_stripe_price_id' : 'stripe_price_id';
                $gbpAmount = $gbp[$amountKey] !== null ? (float) $gbp[$amountKey] : null;
                if ($gbpAmount === null || $gbpAmount <= 0) {
                    continue;
                }

                foreach ($rates as $currency => $rate) {
                    $entry = $table[$currency] ?? null;
                    $current = $entry !== null && $entry[$amountKey] !== null ? (float) $entry[$amountKey] : null;
                    $currentId = $entry !== null ? trim((string) $entry[$idKey]) : '';

                    $newId = $this->reprice(
                        $gateway, $dryRun, $threshold,
                        'package', (string) $package->code, "Gyms Software {$package->name} Plan",
                        $currency, $slot['period'], $rate, $gbpAmount, $current, $currentId
                    );
                    if ($newId === null) {
                        continue;
                    }

                    $this->writePackagePrice($package, $currency, $slot['pair'], $this->convert($gbpAmount, $rate, $currency), $newId, $currentId);
                    $dirty = true;
                }
            }

            if ($dirty) {
                $package->save();
            }
        }
    }

    /**
     * @param  array<string, float>  $rates
     */
    protected function repriceAddons(?PlatformCatalogueStripeGateway $gateway, array $rates, float $threshold, bool $dryRun): void
    {
        foreach (PackageAddon::active()->ordered()->get() as $addon) {
            $base = $addon->baseCurrency();
            $entries = [
                $base => [
                    'unit_amount_minor' => (int) ($addon->unit_amount_pence ?? 0),
                    'stripe_price_id' => trim((string) ($addon->stripe_price_id ?? '')),
                    'annual_unit_amount_minor' => $addon->annual_unit_amount_pence !== null ? (int) $addon->annual_unit_amount_pence : null,
                    'annual_stripe_price_id' => trim((string) ($addon->annual_stripe_price_id ?? '')),
                ],
            ];
            foreach (PackageAddon::normalizePrices($addon->prices, $base) as $code => $entry) {
                $entries[$code] = $entry;
            }

            $gbp = $entries[PlatformCurrency::GBP] ?? null;
            if ($gbp === null) {
                $this->rows[] = ['addon', (string) $addon->key, '-', '-', '-', '-', 'skipped (no GBP price)'];

                continue;
            }

            $dirty = false;
            foreach (['monthly', 'yearly'] as $period) {
                $amountKey = $period === 'yearly' ? 'annual_unit_amount_minor' : 'unit_amount_minor';
                $idKey = $period === 'yearly' ? 'annual_stripe_price_id' : 'stripe_price_id';
                $gbpMinor = $gbp[$amountKey] !== null ? (int) $gbp[$amountKey] : 0;
                if ($gbpMinor <= 0) {
                    continue;
                }

                foreach ($rates as $currency => $rate) {
                    $entry = $entries[$currency] ?? null;
                    $currentMinor = $entry !== null && $entry[$amountKey] !== null ? (int) $entry[$amountKey] : 0;
                    $currentId = $entry !== null ? trim((string) $entry[$idKey]) : '';

                    $newId = $this->reprice(
                        $gateway, $dryRun, $threshold,
                        'addon', (string) $addon->key, (string) $addon->label,
                        $currency, $period, $rate, $gbpMinor / 100, $currentMinor > 0 ? $currentMinor / 100 : null, $currentId
                    );
                    if ($newId === null) {
                        continue;
                    }

                    $this->writeAddonPrice($addon, $currency, $period, (int) round($this->convert($gbpMinor / 100, $rate, $currency) * 100), $newId);
                    $dirty = true;
                }
            }

            if ($dirty) {
                $addon->save();
            }
        }
    }

    /**
     * Decide one price and create its Stripe price when it changes. Returns
     * the new Stripe price id to write, or null to leave the entry as it is.
     */
    protected function reprice(
        ?PlatformCatalogueStripeGateway $gateway,
        bool $dryRun,
        float $threshold,
        string $catalogue,
        string $code,
        string $productName,
        string $currency,
        string $period,
        float $rate,
        float $gbpAmount,
        ?float $current,
        string $currentId
    ): ?string {
        $target = $this->convert($gbpAmount, $rate, $currency);
        $now = $current !== null ? $this->format($current, $currency) : '-';
        $row = [$catalogue, $code, $currency, $period, $now, $this->format($target, $currency)];

        $moved = $current === null || $current <= 0 || $currentId === ''
            || abs($target - $current) / $current * 100 >= $threshold;

        if (! $moved) {
            $this->unchanged++;
            $this->rows[] = [...$row, 'unchanged'];

            return null;
        }

        if ($dryRun) {
            $this->changed++;
            $this->rows[] = [...$row, 'would reprice'];

            return null;
        }

        try {
            $interval = $period === 'yearly' ? 'year' : 'month';
            $priceId = $gateway->createPrice(
                $this->productId($gateway, $catalogue, $code, $productName),
                $currency,
                (int) round($target * 100),
                $interval,
                PlatformSyncStripeCatalogue::lookupKeyFor($catalogue, $code, $currency, $period),
                [
                    'platform' => 'gym.software',
                    'catalogue' => $catalogue,
                    $catalogue === 'package' ? 'code' : 'key' => $code,
                    'currency' => $currency,
                    'period' => $period,
                    'converted_from_gbp' => number_format($gbpAmount, 2, '.', ''),
                    'gbp_per_unit' => (string) $rate,
                ],
                true
            );

            usleep(150_000);
        } catch (Throwable $e) {
            $this->errors++;
            $this->rows[] = [...$row, 'ERROR: '.$e->getMessage()];
            $this->warn("Failed to reprice {$catalogue} {$code} {$currency} {$period}: {$e->getMessage()}");

            return null;
        }

        $this->changed++;
        $this->rows[] = [...$row, $currentId !== '' ? "repriced {$priceId} (was {$currentId})" : "priced {$priceId}"];

        return $priceId;
    }

    /**
     * The GBP amount in $currency at $rate (pounds per unit), rounded to
     * whole units, INR to the nearest 100. Never below one unit.
     */
    protected function convert(float $gbpAmount, float $rate, string $currency): float
    {
        $amount = $gbpAmount / $rate;
        $step = $currency === PlatformCurrency::INR ? 100 : 1;

        return (float) max($step, round($amount / $step) * $step);
    }

    /**
     * @param  string  $pair  'base' or 'annual'
     */
    protected function writePackagePrice(GymPackage $package, string $currency, string $pair, float $amount, string $priceId, string $oldPriceId): void
    {
        $amountColumn = $pair === 'annual' ? 'annual_price' : 'price';
        $idColumn = $pair === 'annual' ? 'annual_stripe_price_id' : 'stripe_price_id';

        if ($currency === $package->baseCurrency()) {
            $package->forceFill([$amountColumn => $amount, $idColumn => $priceId]);
        } else {
            $prices = GymPackage::normalizePrices($package->prices, $package->baseCurrency());
            $entry = $prices[$currency] ?? [
                'price' => null,
                'stripe_price_id' => '',
                'annual_price' => null,
                'annual_stripe_price_id' => '',
            ];
            $entry[$amountColumn] = $amount;
            $entry[$idColumn] = $priceId;
            $prices[$currency] = $entry;
            $package->prices = GymPackage::normalizePrices($prices, $package->baseCurrency());
        }

        // Gyms already on the old price keep it; the archive lets their
        // subscriptions still be matched to this package.
        if ($oldPriceId !== '' && $oldPriceId !== $priceId) {
            $archive = (array) ($package->legacy_stripe_price_ids ?? []);
            $ids = array_map('strval', (array) ($archive[$currency] ?? []));
            if (! in_array($oldPriceId, $ids, true)) {
                $ids[] = $oldPriceId;
            }
            $archive[$currency] = $ids;
            $package->forceFill(['legacy_stripe_price_ids' => $archive]);
        }
    }

    protected function writeAddonPrice(PackageAddon $addon, string $currency, string $period, int $amountMinor, string $priceId): void
    {
        if ($currency === $addon->baseCurrency()) {
            $addon->forceFill($period === 'yearly'
                ? ['annual_unit_amount_pence' => $amountMinor, 'annual_stripe_price_id' => $priceId]
                : ['unit_amount_pence' => $amountMinor, 'stripe_price_id' => $priceId]);

            return;
        }

        $prices = PackageAddon::normalizePrices($addon->prices, $addon->baseCurrency());
        $entry = $prices[$currency] ?? [
            'unit_amount_minor' => 0,
            'stripe_price_id' => '',
            'annual_unit_amount_minor' => null,
            'annual_stripe_price_id' => '',
        ];
        if ($period === 'yearly') {
            $entry['annual_unit_amount_minor'] = $amountMinor;
            $entry['annual_stripe_price_id'] = $priceId;
        } else {
            $entry['unit_amount_minor'] = $amountMinor;
            $entry['stripe_price_id'] = $priceId;
        }
        $prices[$currency] = $entry;
        $addon->prices = PackageAddon::normalizePrices($prices, $addon->baseCurrency());
    }

    protected function productId(PlatformCatalogueStripeGateway $gateway, string $catalogue, string $code, string $name): string
    {
        return $this->productCache["{$catalogue}:{$code}"] ??= (
            $gateway->findProductId($catalogue, $code)
            ?? $gateway->createProduct($name, $catalogue, $code)
        );
    }

    protected function fxRates(string $secret): PlatformFxRates
    {
        // Bound in tests; Stripe's FX quotes everywhere else.
        return $this->laravel->bound(PlatformFxRates::class)
            ? $this->laravel->make(PlatformFxRates::class)
            : new StripeFxQuoteRates($secret);
    }

    protected function gateway(string $secret): PlatformCatalogueStripeGateway
    {
        return $this->laravel->bound(PlatformCatalogueStripeGateway::class)
            ? $this->laravel->make(PlatformCatalogueStripeGateway::class)
            : new StripePlatformCatalogueGateway($secret);
    }

    protected function format(float $amount, string $currency): string
    {
        return $currency.' '.number_format($amount, 2, '.', '');
    }
}
