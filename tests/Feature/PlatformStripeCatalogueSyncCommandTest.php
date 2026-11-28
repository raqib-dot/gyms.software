<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use App\Models\PackageAddon;
use App\Support\Billing\PlatformCatalogueStripeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Tests\TestCase;

class PlatformStripeCatalogueSyncCommandTest extends TestCase
{
    use RefreshDatabase;

    protected FakeCatalogueStripeGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = new FakeCatalogueStripeGateway;
        $this->app->instance(PlatformCatalogueStripeGateway::class, $this->gateway);

        config([
            'services.stripe.billing_enabled' => true,
            'services.stripe.secret' => 'sk_test_fake',
        ]);

        // The catalogue migrations seed real plan/add-on rows; each test here
        // builds its own catalogue from scratch.
        PackageAddon::query()->delete();
        GymPackage::query()->delete();
    }

    public function test_dry_run_makes_no_stripe_calls_and_no_db_writes(): void
    {
        config(['services.stripe.billing_enabled' => false, 'services.stripe.secret' => '']);

        $package = GymPackage::create([
            'code' => 'basic',
            'name' => 'Basic',
            'currency' => 'USD',
            'price' => 49.00,
            'annual_price' => 490.00,
            'is_active' => true,
            'is_public' => true,
            'prices' => ['GBP' => ['price' => 39.0, 'stripe_price_id' => '', 'annual_price' => 390.0, 'annual_stripe_price_id' => '']],
        ]);

        $this->artisan('platform:sync-stripe-catalogue', ['--dry-run' => true])
            ->assertExitCode(0);

        $this->assertSame([], $this->gateway->calls);

        $package->refresh();
        $this->assertNull($package->stripe_price_id);
        $this->assertNull($package->annual_stripe_price_id);
        $this->assertSame('', $package->additionalPrices()['GBP']['stripe_price_id']);
        $this->assertSame('', $package->additionalPrices()['GBP']['annual_stripe_price_id']);
    }

    public function test_fails_fast_when_billing_is_disabled_or_secret_missing(): void
    {
        config(['services.stripe.billing_enabled' => false]);

        $this->artisan('platform:sync-stripe-catalogue')->assertExitCode(1);

        config(['services.stripe.billing_enabled' => true, 'services.stripe.secret' => '']);

        $this->artisan('platform:sync-stripe-catalogue')->assertExitCode(1);

        $this->assertSame([], $this->gateway->calls);
    }

    public function test_entries_with_existing_stripe_price_ids_are_skipped(): void
    {
        $package = GymPackage::create([
            'code' => 'scale',
            'name' => 'Scale',
            'currency' => 'USD',
            'price' => 99.00,
            'stripe_price_id' => 'price_existing_monthly',
            'is_active' => true,
            'is_public' => true,
        ]);

        $this->artisan('platform:sync-stripe-catalogue')->assertExitCode(0);

        $this->assertSame([], $this->gateway->callsOfType('createPrice'));
        $this->assertSame([], $this->gateway->callsOfType('findPriceByLookupKey'));

        $this->assertSame('price_existing_monthly', $package->refresh()->stripe_price_id);
    }

    public function test_write_back_lands_in_column_for_base_currency_and_prices_json_for_others(): void
    {
        $package = GymPackage::create([
            'code' => 'pro',
            'name' => 'Pro',
            'currency' => 'USD',
            'price' => 149.00,
            'annual_price' => 1490.00,
            'is_active' => true,
            'is_public' => true,
            'prices' => ['GBP' => ['price' => 119.0, 'stripe_price_id' => '', 'annual_price' => null, 'annual_stripe_price_id' => '']],
        ]);

        $this->artisan('platform:sync-stripe-catalogue')->assertExitCode(0);

        $package->refresh();

        // Base currency (USD) → the columns.
        $this->assertSame(
            $this->gateway->priceIdsByLookupKey['platform_package_pro_usd_monthly'] ?? null,
            $package->stripe_price_id
        );
        $this->assertNotNull($package->stripe_price_id);
        $this->assertSame(
            $this->gateway->priceIdsByLookupKey['platform_package_pro_usd_yearly'] ?? null,
            $package->annual_stripe_price_id
        );

        // GBP is not the base currency → the prices JSON entry, and only the
        // monthly key since no GBP annual price is configured.
        $gbp = $package->additionalPrices()['GBP'];
        $this->assertSame(
            $this->gateway->priceIdsByLookupKey['platform_package_pro_gbp_monthly'] ?? null,
            $gbp['stripe_price_id']
        );
        $this->assertSame('', $gbp['annual_stripe_price_id']);

        // Stripe received minor units, lowercase currency, recurring interval and lookup key.
        $usdMonthly = $this->gateway->lastCreatePriceCall('platform_package_pro_usd_monthly');
        $this->assertSame(14900, $usdMonthly['unit_amount_minor']);
        $this->assertSame('USD', $usdMonthly['currency']);
        $this->assertSame('month', $usdMonthly['interval']);
        // Every create asks for the lookup key, even when nothing is known to
        // hold it: an archived price could, and the lookup cannot see those.
        $this->assertTrue($usdMonthly['transfer_lookup_key']);
        $this->assertSame('package', $usdMonthly['metadata']['catalogue']);
        $this->assertSame('pro', $usdMonthly['metadata']['code']);
        $this->assertSame('gym.software', $usdMonthly['metadata']['platform']);

        $usdYearly = $this->gateway->lastCreatePriceCall('platform_package_pro_usd_yearly');
        $this->assertSame(149000, $usdYearly['unit_amount_minor']);
        $this->assertSame('year', $usdYearly['interval']);

        // One product per package, reused across currencies/periods.
        $this->assertCount(1, $this->gateway->callsOfType('createProduct'));
        $this->assertSame(
            $usdMonthly['product_id'],
            $usdYearly['product_id']
        );
    }

    public function test_package_billed_yearly_gets_a_yearly_stripe_price_for_its_base_price(): void
    {
        // A yearly package keeps its per-year amount in price/stripe_price_id,
        // and signup reads that pair for it. The GBP entry carries a stray
        // annual price, which nothing serves for a yearly package.
        $package = GymPackage::create([
            'code' => 'pro_annual',
            'name' => 'Pro Annual',
            'currency' => 'USD',
            'billing_period' => 'yearly',
            'price' => 1490.00,
            'is_active' => true,
            'is_public' => true,
            'prices' => ['GBP' => ['price' => 1190.0, 'stripe_price_id' => '', 'annual_price' => 9999.0, 'annual_stripe_price_id' => '']],
        ]);

        $this->artisan('platform:sync-stripe-catalogue')->assertExitCode(0);

        $package->refresh();

        $created = $this->gateway->callsOfType('createPrice');
        $this->assertCount(2, $created);
        $this->assertSame(['year', 'year'], array_column($created, 'interval'));

        $usd = $this->gateway->lastCreatePriceCall('platform_package_pro_annual_usd_yearly');
        $this->assertNotNull($usd);
        $this->assertSame(149000, $usd['unit_amount_minor']);
        $this->assertSame('yearly', $usd['metadata']['period']);
        $this->assertSame(
            $this->gateway->priceIdsByLookupKey['platform_package_pro_annual_usd_yearly'],
            $package->stripe_price_id
        );
        $this->assertNull($package->annual_stripe_price_id);

        $gbp = $package->additionalPrices()['GBP'];
        $this->assertSame(119000, $this->gateway->lastCreatePriceCall('platform_package_pro_annual_gbp_yearly')['unit_amount_minor']);
        $this->assertSame(
            $this->gateway->priceIdsByLookupKey['platform_package_pro_annual_gbp_yearly'],
            $gbp['stripe_price_id']
        );
        $this->assertSame('', $gbp['annual_stripe_price_id']);

        // The id signup and plan switches charge is the yearly one.
        $this->assertSame($package->stripe_price_id, $package->priceForPeriod('USD', 'yearly')['stripe_price_id']);
        $this->assertSame('year', $this->gateway->priceDetailsById[$package->stripe_price_id]['interval']);
    }

    public function test_lookup_key_reuse_avoids_creating_a_duplicate_price(): void
    {
        $addon = PackageAddon::create([
            'key' => 'qr_access',
            'label' => 'QR Access',
            'currency' => 'GBP',
            'unit_amount_pence' => 3900,
            'is_active' => true,
        ]);

        // A previous run created the price but died before writing the DB.
        // Stripe reports currencies in lower case.
        $this->gateway->seedPrice('platform_addon_qr_access_gbp_monthly', 'price_recovered', 3900, 'gbp', 'month');

        $this->artisan('platform:sync-stripe-catalogue')->assertExitCode(0);

        $this->assertSame([], $this->gateway->callsOfType('createPrice'));
        $this->assertSame([], $this->gateway->callsOfType('createProduct'));
        $this->assertSame('price_recovered', $addon->refresh()->stripe_price_id);
    }

    public function test_lookup_key_price_with_a_different_amount_is_replaced_not_reused(): void
    {
        $addon = PackageAddon::create([
            'key' => 'classes',
            'label' => 'Classes',
            'currency' => 'USD',
            'unit_amount_pence' => 6800,
            'is_active' => true,
        ]);

        // The add-on was repriced after its first Stripe price was created, so
        // the lookup key still points at the old amount.
        $this->gateway->seedPrice('platform_addon_classes_usd_monthly', 'price_old_amount', 4900, 'usd', 'month');

        $exitCode = Artisan::call('platform:sync-stripe-catalogue');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, $output);

        $created = $this->gateway->callsOfType('createPrice');
        $this->assertCount(1, $created);
        $this->assertSame('platform_addon_classes_usd_monthly', $created[0]['lookup_key']);
        $this->assertSame(6800, $created[0]['unit_amount_minor']);
        $this->assertSame('month', $created[0]['interval']);
        $this->assertTrue($created[0]['transfer_lookup_key']);

        $newId = $this->gateway->priceIdsByLookupKey['platform_addon_classes_usd_monthly'];
        $this->assertNotSame('price_old_amount', $newId);
        $this->assertSame($newId, $addon->refresh()->stripe_price_id);

        $this->assertStringContainsString('created (replaced price_old_amount)', $output);

        // The old price is only read. Gyms subscribed to it keep paying on it.
        $this->assertSame(
            [],
            array_values(array_diff(
                array_column($this->gateway->calls, 'type'),
                ['findPriceByLookupKey', 'findProductId', 'createProduct', 'createPrice']
            ))
        );
        $this->assertSame(4900, $this->gateway->priceDetailsById['price_old_amount']['unit_amount']);
    }

    public function test_lookup_key_price_in_another_currency_or_interval_is_replaced(): void
    {
        $addon = PackageAddon::create([
            'key' => 'classes',
            'label' => 'Classes',
            'currency' => 'USD',
            'unit_amount_pence' => 6800,
            'annual_unit_amount_pence' => 68000,
            'is_active' => true,
        ]);

        // Right amount, wrong currency.
        $this->gateway->seedPrice('platform_addon_classes_usd_monthly', 'price_wrong_currency', 6800, 'gbp', 'month');
        // Right amount and currency, but billed monthly instead of yearly.
        $this->gateway->seedPrice('platform_addon_classes_usd_yearly', 'price_wrong_interval', 68000, 'usd', 'month');

        $this->artisan('platform:sync-stripe-catalogue')->assertExitCode(0);

        $addon->refresh();

        $this->assertCount(2, $this->gateway->callsOfType('createPrice'));
        $this->assertTrue($this->gateway->lastCreatePriceCall('platform_addon_classes_usd_monthly')['transfer_lookup_key']);
        $this->assertTrue($this->gateway->lastCreatePriceCall('platform_addon_classes_usd_yearly')['transfer_lookup_key']);
        $this->assertNotSame('price_wrong_currency', $addon->stripe_price_id);
        $this->assertNotSame('price_wrong_interval', $addon->annual_stripe_price_id);
        $this->assertSame(
            $this->gateway->priceIdsByLookupKey['platform_addon_classes_usd_yearly'],
            $addon->annual_stripe_price_id
        );
    }

    public function test_stale_lookup_key_price_for_a_prices_json_currency_is_replaced(): void
    {
        $addon = PackageAddon::create([
            'key' => 'classes',
            'label' => 'Classes',
            'currency' => 'USD',
            'unit_amount_pence' => 6800,
            'stripe_price_id' => 'price_usd_already_stored',
            'is_active' => true,
            'prices' => ['GBP' => [
                'unit_amount_minor' => 5000,
                'stripe_price_id' => '',
                'annual_unit_amount_minor' => null,
                'annual_stripe_price_id' => '',
            ]],
        ]);

        // The pound price was 49.00 when its Stripe price was first created.
        $this->gateway->seedPrice('platform_addon_classes_gbp_monthly', 'price_gbp_old_amount', 4900, 'gbp', 'month');

        $exitCode = Artisan::call('platform:sync-stripe-catalogue');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, $output);

        $created = $this->gateway->callsOfType('createPrice');
        $this->assertCount(1, $created);
        $this->assertSame('platform_addon_classes_gbp_monthly', $created[0]['lookup_key']);
        $this->assertSame('GBP', $created[0]['currency']);
        $this->assertSame(5000, $created[0]['unit_amount_minor']);
        $this->assertTrue($created[0]['transfer_lookup_key']);

        $addon->refresh();
        $newId = $this->gateway->priceIdsByLookupKey['platform_addon_classes_gbp_monthly'];
        $gbp = PackageAddon::normalizePrices($addon->prices, 'USD')['GBP'];

        $this->assertNotSame('price_gbp_old_amount', $newId);
        $this->assertSame($newId, $gbp['stripe_price_id']);
        $this->assertSame('', $gbp['annual_stripe_price_id']);
        $this->assertSame('price_usd_already_stored', $addon->stripe_price_id);

        $this->assertStringContainsString('created (replaced price_gbp_old_amount)', $output);
    }

    public function test_lookup_key_held_by_an_archived_price_is_taken_over(): void
    {
        $addon = PackageAddon::create([
            'key' => 'classes',
            'label' => 'Classes',
            'currency' => 'USD',
            'unit_amount_pence' => 6800,
            'is_active' => true,
        ]);

        // Someone archived the old price in the Stripe dashboard. It still
        // holds the lookup key, but the lookup only returns active prices.
        $this->gateway->seedPrice('platform_addon_classes_usd_monthly', 'price_archived', 6800, 'usd', 'month', false);

        $exitCode = Artisan::call('platform:sync-stripe-catalogue');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, $output);

        $created = $this->gateway->callsOfType('createPrice');
        $this->assertCount(1, $created);
        $this->assertTrue($created[0]['transfer_lookup_key']);

        // An archived price is never reused, even at the right amount.
        $newId = $this->gateway->priceIdsByLookupKey['platform_addon_classes_usd_monthly'];
        $this->assertNotSame('price_archived', $newId);
        $this->assertSame($newId, $addon->refresh()->stripe_price_id);

        // The command never saw the archived price, so it reports a plain
        // create, and the archived price stays archived.
        $this->assertStringNotContainsString('replaced', $output);
        $this->assertFalse($this->gateway->priceDetailsById['price_archived']['active']);
    }

    public function test_addon_sync_writes_columns_and_prices_json_for_both_periods(): void
    {
        $addon = PackageAddon::create([
            'key' => 'extra_kiosk',
            'label' => 'Extra Kiosks',
            'currency' => 'GBP',
            'unit_amount_pence' => 1900,
            'annual_unit_amount_pence' => 19000,
            'is_active' => true,
            'prices' => ['USD' => [
                'unit_amount_minor' => 2500,
                'stripe_price_id' => '',
                'annual_unit_amount_minor' => 25000,
                'annual_stripe_price_id' => '',
            ]],
        ]);

        $this->artisan('platform:sync-stripe-catalogue')->assertExitCode(0);

        $addon->refresh();

        $this->assertSame(
            $this->gateway->priceIdsByLookupKey['platform_addon_extra_kiosk_gbp_monthly'] ?? null,
            $addon->stripe_price_id
        );
        $this->assertSame(
            $this->gateway->priceIdsByLookupKey['platform_addon_extra_kiosk_gbp_yearly'] ?? null,
            $addon->annual_stripe_price_id
        );

        $prices = PackageAddon::normalizePrices($addon->prices, 'GBP');
        $this->assertSame(
            $this->gateway->priceIdsByLookupKey['platform_addon_extra_kiosk_usd_monthly'] ?? null,
            $prices['USD']['stripe_price_id']
        );
        $this->assertSame(
            $this->gateway->priceIdsByLookupKey['platform_addon_extra_kiosk_usd_yearly'] ?? null,
            $prices['USD']['annual_stripe_price_id']
        );

        // Add-on amounts are already minor units on the model; they must pass
        // through to Stripe unchanged.
        $usdMonthly = $this->gateway->lastCreatePriceCall('platform_addon_extra_kiosk_usd_monthly');
        $this->assertSame(2500, $usdMonthly['unit_amount_minor']);
        $this->assertSame('addon', $usdMonthly['metadata']['catalogue']);
        $this->assertSame('extra_kiosk', $usdMonthly['metadata']['key']);

        $this->assertCount(4, $this->gateway->callsOfType('createPrice'));
        $this->assertCount(1, $this->gateway->callsOfType('createProduct'));
    }

    public function test_retired_and_trial_packages_are_not_synced(): void
    {
        GymPackage::create([
            'code' => 'starter',
            'name' => 'Starter',
            'currency' => 'USD',
            'price' => 29.00,
            'is_active' => true,
            'is_public' => false, // retired tier — existing subscribers keep old prices
        ]);
        GymPackage::create([
            'code' => 'trial',
            'name' => 'Trial',
            'currency' => 'USD',
            'price' => 0,
            'is_active' => true,
            'is_public' => true,
        ]);

        $this->artisan('platform:sync-stripe-catalogue')->assertExitCode(0);

        $this->assertSame([], $this->gateway->calls);
        $this->assertNull(GymPackage::where('code', 'starter')->first()->stripe_price_id);
    }
}

/**
 * In-memory PlatformCatalogueStripeGateway double. Records every call and
 * mints deterministic ids, modelling how Stripe treats lookup keys: one
 * price per key whether that price is active or archived, a lookup that only
 * returns active prices, and a new price that can only take a key that is
 * already held when it asks for the key to be transferred.
 */
class FakeCatalogueStripeGateway implements PlatformCatalogueStripeGateway
{
    /** @var array<int, array<string, mixed>> */
    public array $calls = [];

    /** Which remote price id holds each lookup key. */
    public array $priceIdsByLookupKey = [];

    /**
     * Every remote price, keyed by id. A replaced price stays here: Stripe
     * keeps it, it only loses the lookup key.
     *
     * @var array<string, array{unit_amount: int, currency: string, interval: string, active: bool}>
     */
    public array $priceDetailsById = [];

    /** Pre-existing remote products, keyed by "catalogue:code". */
    public array $productIdsByKey = [];

    protected int $createdProducts = 0;

    protected int $createdPrices = 0;

    /** Put a price in the remote account before the command runs. */
    public function seedPrice(
        string $lookupKey,
        string $id,
        int $unitAmount,
        string $currency,
        string $interval,
        bool $active = true
    ): void {
        $this->priceIdsByLookupKey[$lookupKey] = $id;
        $this->priceDetailsById[$id] = [
            'unit_amount' => $unitAmount,
            'currency' => $currency,
            'interval' => $interval,
            'active' => $active,
        ];
    }

    public function findPriceByLookupKey(string $lookupKey): ?array
    {
        $this->calls[] = ['type' => 'findPriceByLookupKey', 'lookup_key' => $lookupKey];

        $id = $this->priceIdsByLookupKey[$lookupKey] ?? null;
        if ($id === null || ! $this->priceDetailsById[$id]['active']) {
            return null;
        }

        $details = $this->priceDetailsById[$id];

        return [
            'id' => $id,
            'unit_amount' => $details['unit_amount'],
            'currency' => $details['currency'],
            'interval' => $details['interval'],
        ];
    }

    public function findProductId(string $catalogue, string $code): ?string
    {
        $this->calls[] = ['type' => 'findProductId', 'catalogue' => $catalogue, 'code' => $code];

        return $this->productIdsByKey["{$catalogue}:{$code}"] ?? null;
    }

    public function createProduct(string $name, string $catalogue, string $code): string
    {
        $this->calls[] = ['type' => 'createProduct', 'name' => $name, 'catalogue' => $catalogue, 'code' => $code];

        return $this->productIdsByKey["{$catalogue}:{$code}"] ??= 'prod_fake_'.++$this->createdProducts;
    }

    public function createPrice(
        string $productId,
        string $currency,
        int $unitAmountMinor,
        string $interval,
        string $lookupKey,
        array $metadata,
        bool $transferLookupKey = false
    ): string {
        $this->calls[] = [
            'type' => 'createPrice',
            'product_id' => $productId,
            'currency' => $currency,
            'unit_amount_minor' => $unitAmountMinor,
            'interval' => $interval,
            'lookup_key' => $lookupKey,
            'metadata' => $metadata,
            'transfer_lookup_key' => $transferLookupKey,
        ];

        if (isset($this->priceIdsByLookupKey[$lookupKey]) && ! $transferLookupKey) {
            throw new RuntimeException("A price with the lookup key {$lookupKey} already exists.");
        }

        $id = 'price_fake_'.++$this->createdPrices;
        $this->priceIdsByLookupKey[$lookupKey] = $id;
        $this->priceDetailsById[$id] = [
            'unit_amount' => $unitAmountMinor,
            'currency' => strtolower($currency),
            'interval' => $interval,
            'active' => true,
        ];

        return $id;
    }

    /** @return array<int, array<string, mixed>> */
    public function callsOfType(string $type): array
    {
        return array_values(array_filter($this->calls, fn (array $call): bool => $call['type'] === $type));
    }

    /** @return array<string, mixed>|null */
    public function lastCreatePriceCall(string $lookupKey): ?array
    {
        $matches = array_values(array_filter(
            $this->callsOfType('createPrice'),
            fn (array $call): bool => $call['lookup_key'] === $lookupKey
        ));

        return $matches === [] ? null : $matches[count($matches) - 1];
    }
}
