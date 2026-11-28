<?php

namespace App\Console\Commands;

use App\Models\GymPackage;
use App\Models\PackageAddon;
use App\Support\Billing\PlatformCatalogueStripeGateway;
use App\Support\Billing\PlatformCurrency;
use App\Support\Billing\StripePlatformCatalogueGateway;
use Illuminate\Console\Command;
use Throwable;

/**
 * Wires the platform's Stripe account to the subscription catalogue: one
 * Stripe Product per public plan / active add-on and a recurring Price per
 * currency × period, with the resulting price IDs written back to the local
 * DB (base currency columns or the prices JSON entries).
 *
 * Safe to re-run: entries that already store a Stripe price id are skipped,
 * and every created price carries a deterministic lookup key so a run that
 * died halfway reuses the prices it already created instead of duplicating
 * them. A price found under the lookup key is reused only while its amount,
 * currency and interval still match the catalogue; after a reprice a new price
 * is created and takes over the key, and the old price is left active for the
 * gyms already subscribed to it. Retired tiers (is_public = false) and the
 * trial plan are left alone — their existing subscribers stay on their old
 * Stripe prices.
 */
class PlatformSyncStripeCatalogue extends Command
{
    protected $signature = 'platform:sync-stripe-catalogue
        {--dry-run : Show what would be created without calling Stripe or writing the DB}
        {--force : Recreate prices even where a stripe price id is already stored}';

    protected $description = 'Create the platform Stripe products and recurring prices for the subscription catalogue (plans + add-ons) and write the price IDs back to the DB.';

    /** Product ids resolved this run, keyed by "catalogue:code". */
    protected array $productCache = [];

    /** @var array<int, array<int, string>> */
    protected array $rows = [];

    protected int $created = 0;

    protected int $reused = 0;

    protected int $existing = 0;

    protected int $skipped = 0;

    protected int $errors = 0;

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $gateway = null;

        if ($dryRun) {
            $this->warn('Dry run: nothing will be created in Stripe and the DB will not be written.');
        } else {
            if (! (bool) config('services.stripe.billing_enabled', false)) {
                $this->error('Platform Stripe billing is disabled (services.stripe.billing_enabled / STRIPE_BILLING_ENABLED). Aborting.');

                return self::FAILURE;
            }

            $secret = trim((string) config('services.stripe.secret', ''));
            if ($secret === '') {
                $this->error('Platform Stripe secret is missing (services.stripe.secret / STRIPE_SECRET). Aborting.');

                return self::FAILURE;
            }

            $gateway = $this->resolveGateway($secret);
        }

        $this->syncPackages($gateway, $dryRun, $force);
        $this->syncAddons($gateway, $dryRun, $force);

        $this->table(
            ['Type', 'Code', 'Currency', 'Period', 'Amount', 'Action', 'Stripe price'],
            $this->rows
        );

        $this->info(sprintf(
            '%s created=%d reused=%d existing=%d skipped=%d errors=%d',
            $dryRun ? 'Dry run complete.' : 'Sync complete.',
            $this->created,
            $this->reused,
            $this->existing,
            $this->skipped,
            $this->errors
        ));

        return $this->errors > 0 ? self::FAILURE : self::SUCCESS;
    }

    protected function resolveGateway(string $secret): PlatformCatalogueStripeGateway
    {
        // Bound in tests; the real Stripe-backed gateway everywhere else.
        if (! $this->laravel->bound(PlatformCatalogueStripeGateway::class)) {
            $this->laravel->instance(
                PlatformCatalogueStripeGateway::class,
                new StripePlatformCatalogueGateway($secret)
            );
        }

        return $this->laravel->make(PlatformCatalogueStripeGateway::class);
    }

    protected function syncPackages(?PlatformCatalogueStripeGateway $gateway, bool $dryRun, bool $force): void
    {
        $packages = GymPackage::query()
            ->where('is_active', true)
            ->where('is_public', true)
            ->orderBy('display_order')
            ->orderBy('id')
            ->get()
            ->reject(fn (GymPackage $package): bool => strtolower(trim((string) $package->code)) === 'trial')
            ->values();

        $this->info(sprintf('Syncing %d public package(s)...', $packages->count()));

        foreach ($packages as $package) {
            $dirty = false;

            // A package billed yearly holds its per-year amount in the base
            // price/stripe_price_id pair, and priceForPeriod() serves that pair
            // for it, so the pair needs a yearly Stripe price. Its separate
            // annual pair is never served and is left alone.
            $basePeriod = strtolower(trim((string) $package->billing_period)) === 'yearly' ? 'yearly' : 'monthly';

            foreach ($package->priceTable() as $currency => $entry) {
                $baseAmount = $entry['price'] !== null ? (float) $entry['price'] : null;
                $yearlyAmount = $entry['annual_price'] !== null ? (float) $entry['annual_price'] : null;

                $result = $this->ensurePrice(
                    $gateway, $dryRun, $force,
                    'package', (string) $package->code, "Gyms Software {$package->name} Plan",
                    $currency, $basePeriod, $baseAmount, (string) $entry['stripe_price_id']
                );
                if ($result !== null) {
                    $this->writePackagePriceId($package, $currency, 'stripe_price_id', $result);
                    $dirty = true;
                }

                if ($basePeriod === 'yearly') {
                    continue;
                }

                $result = $this->ensurePrice(
                    $gateway, $dryRun, $force,
                    'package', (string) $package->code, "Gyms Software {$package->name} Plan",
                    $currency, 'yearly', $yearlyAmount, (string) $entry['annual_stripe_price_id']
                );
                if ($result !== null) {
                    $this->writePackagePriceId($package, $currency, 'annual_stripe_price_id', $result);
                    $dirty = true;
                }
            }

            if ($dirty && ! $dryRun) {
                $package->save();
            }
        }
    }

    protected function syncAddons(?PlatformCatalogueStripeGateway $gateway, bool $dryRun, bool $force): void
    {
        $addons = PackageAddon::active()->ordered()->get();

        $this->info(sprintf('Syncing %d active add-on(s)...', $addons->count()));

        foreach ($addons as $addon) {
            $base = $addon->baseCurrency();
            $dirty = false;

            $entries = [
                $base => [
                    'unit_amount_minor' => (int) ($addon->unit_amount_pence ?? 0),
                    'stripe_price_id' => trim((string) ($addon->stripe_price_id ?? '')),
                    'annual_unit_amount_minor' => $addon->annual_unit_amount_pence !== null
                        ? (int) $addon->annual_unit_amount_pence
                        : null,
                    'annual_stripe_price_id' => trim((string) ($addon->annual_stripe_price_id ?? '')),
                ],
            ];
            foreach (PackageAddon::normalizePrices($addon->prices, $base) as $code => $entry) {
                $entries[$code] = $entry;
            }

            foreach ($entries as $currency => $entry) {
                $monthlyMinor = (int) ($entry['unit_amount_minor'] ?? 0);
                $yearlyMinor = $entry['annual_unit_amount_minor'] !== null
                    ? (int) $entry['annual_unit_amount_minor']
                    : null;

                $result = $this->ensurePrice(
                    $gateway, $dryRun, $force,
                    'addon', (string) $addon->key, (string) $addon->label,
                    $currency, 'monthly',
                    $monthlyMinor > 0 ? $monthlyMinor / 100 : null,
                    (string) $entry['stripe_price_id']
                );
                if ($result !== null) {
                    $this->writeAddonPriceId($addon, $currency, 'monthly', $result);
                    $dirty = true;
                }

                $result = $this->ensurePrice(
                    $gateway, $dryRun, $force,
                    'addon', (string) $addon->key, (string) $addon->label,
                    $currency, 'yearly',
                    $yearlyMinor !== null && $yearlyMinor > 0 ? $yearlyMinor / 100 : null,
                    (string) $entry['annual_stripe_price_id']
                );
                if ($result !== null) {
                    $this->writeAddonPriceId($addon, $currency, 'yearly', $result);
                    $dirty = true;
                }
            }

            if ($dirty && ! $dryRun) {
                $addon->save();
            }
        }
    }

    /**
     * Ensure a Stripe price exists for one catalogue entry/period and record
     * an output row. Returns the price id to write back, or null when there
     * is nothing to write (skipped, already stored, dry-run, or error).
     *
     * @param  float|null  $amountMajor  configured amount in major units; null means "not configured for this period"
     */
    protected function ensurePrice(
        ?PlatformCatalogueStripeGateway $gateway,
        bool $dryRun,
        bool $force,
        string $catalogue,
        string $code,
        string $productName,
        string $currency,
        string $period,
        ?float $amountMajor,
        string $storedPriceId
    ): ?string {
        $label = "{$currency} {$period}";

        if ($amountMajor === null || $amountMajor <= 0) {
            $this->skipped++;
            $this->rows[] = [$catalogue, $code, $currency, $period, '-', 'skipped (no amount)', ''];

            return null;
        }

        $storedPriceId = trim($storedPriceId);
        if ($storedPriceId !== '' && ! $force) {
            $this->existing++;
            $this->rows[] = [$catalogue, $code, $currency, $period, $this->formatAmount($amountMajor, $currency), 'exists', $storedPriceId];

            return null;
        }

        $lookupKey = $this->lookupKey($catalogue, $code, $currency, $period);

        if ($dryRun) {
            $this->created++;
            $this->rows[] = [$catalogue, $code, $currency, $period, $this->formatAmount($amountMajor, $currency), 'would create', $lookupKey];

            return null;
        }

        $amountMinor = $this->toMinorUnits($amountMajor);
        $interval = $period === 'yearly' ? 'year' : 'month';

        try {
            $found = $gateway->findPriceByLookupKey($lookupKey);
            if ($found !== null && $this->priceMatches($found, $amountMinor, $currency, $interval)) {
                $this->reused++;
                $this->rows[] = [$catalogue, $code, $currency, $period, $this->formatAmount($amountMajor, $currency), 'reused (lookup_key)', $found['id']];

                return $found['id'];
            }

            // A price found under the key that no longer matches the catalogue
            // is replaced: the new price takes the lookup key, and the old one
            // is left exactly as it is so gyms subscribed to it keep paying.
            //
            // Every create asks for the key. The lookup above only sees active
            // prices, so the key may still be held by an archived one, and
            // Stripe refuses to create a second price under a held key unless
            // it is told to move it. Asking when nothing holds the key is fine.
            $priceId = $gateway->createPrice(
                $this->productId($gateway, $catalogue, $code, $productName),
                $currency,
                $amountMinor,
                $interval,
                $lookupKey,
                [
                    'platform' => 'gym.software',
                    'catalogue' => $catalogue,
                    $catalogue === 'package' ? 'code' : 'key' => $code,
                    'currency' => strtoupper($currency),
                    'period' => $period,
                ],
                true
            );

            // Sequential creation with a small pause — at most a few hundred
            // prices, so there is no reason to hammer the API.
            usleep(150_000);

            $this->created++;
            $this->rows[] = [
                $catalogue, $code, $currency, $period, $this->formatAmount($amountMajor, $currency),
                $found !== null ? "created (replaced {$found['id']})" : 'created',
                $priceId,
            ];

            return $priceId;
        } catch (Throwable $e) {
            $this->errors++;
            $this->rows[] = [$catalogue, $code, $currency, $period, $this->formatAmount($amountMajor, $currency), 'ERROR: '.$e->getMessage(), ''];
            $this->warn("Failed to sync {$catalogue} {$code} {$label}: {$e->getMessage()}");

            return null;
        }
    }

    /**
     * Whether a Stripe price found by lookup key charges what the catalogue
     * asks for. Reusing one that does not would show the catalogue amount on
     * the site while Stripe bills the old one.
     *
     * @param  array{id: string, unit_amount: int, currency: string, interval: string}  $found
     */
    protected function priceMatches(array $found, int $amountMinor, string $currency, string $interval): bool
    {
        return (int) $found['unit_amount'] === $amountMinor
            && strtoupper(trim((string) $found['currency'])) === strtoupper(trim($currency))
            && strtolower(trim((string) $found['interval'])) === $interval;
    }

    protected function productId(PlatformCatalogueStripeGateway $gateway, string $catalogue, string $code, string $name): string
    {
        $cacheKey = "{$catalogue}:{$code}";

        return $this->productCache[$cacheKey] ??= (
            $gateway->findProductId($catalogue, $code)
            ?? $gateway->createProduct($name, $catalogue, $code)
        );
    }

    /**
     * @param  string  $column  'stripe_price_id' (the base pair) or 'annual_stripe_price_id'
     */
    protected function writePackagePriceId(GymPackage $package, string $currency, string $column, string $priceId): void
    {
        if (strtoupper($currency) === $package->baseCurrency()) {
            $package->forceFill([$column => $priceId]);

            return;
        }

        $prices = GymPackage::normalizePrices($package->prices, $package->baseCurrency());
        $entry = $prices[$currency] ?? [
            'price' => null,
            'stripe_price_id' => '',
            'annual_price' => null,
            'annual_stripe_price_id' => '',
        ];
        $entry[$column] = $priceId;
        $prices[$currency] = $entry;

        // Re-normalize so the stored JSON stays in the canonical shape.
        $package->prices = GymPackage::normalizePrices($prices, $package->baseCurrency());
    }

    protected function writeAddonPriceId(PackageAddon $addon, string $currency, string $period, string $priceId): void
    {
        $column = $period === 'yearly' ? 'annual_stripe_price_id' : 'stripe_price_id';

        if (strtoupper($currency) === $addon->baseCurrency()) {
            $addon->forceFill([$column => $priceId]);

            return;
        }

        $prices = PackageAddon::normalizePrices($addon->prices, $addon->baseCurrency());
        $entry = $prices[$currency] ?? [
            'unit_amount_minor' => 0,
            'stripe_price_id' => '',
            'annual_unit_amount_minor' => null,
            'annual_stripe_price_id' => '',
        ];
        $entry[$column] = $priceId;
        $prices[$currency] = $entry;

        $addon->prices = PackageAddon::normalizePrices($prices, $addon->baseCurrency());
    }

    protected function lookupKey(string $catalogue, string $code, string $currency, string $period): string
    {
        return static::lookupKeyFor($catalogue, $code, $currency, $period);
    }

    /**
     * The lookup key a catalogue price carries in Stripe. Public so
     * platform:reprice-from-gbp hands the key on to the prices it creates.
     */
    public static function lookupKeyFor(string $catalogue, string $code, string $currency, string $period): string
    {
        return strtolower("platform_{$catalogue}_{$code}_{$currency}_{$period}");
    }

    /**
     * Convert a major-unit amount to Stripe minor units. Every currency in
     * PlatformCurrency::SUPPORTED is a two-decimal currency in Stripe (none
     * are zero-decimal), so minor = major × 100.
     */
    protected function toMinorUnits(float $amountMajor): int
    {
        return (int) round($amountMajor * 100);
    }

    protected function formatAmount(float $amountMajor, string $currency): string
    {
        return strtoupper($currency).' '.number_format($amountMajor, 2, '.', '');
    }
}
