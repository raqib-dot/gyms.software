<?php

namespace Tests\Feature;

use App\Models\PackageAddon;
use App\Models\Setting;
use App\Services\PackageAddonConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Add-ons carry a price per platform currency: USD for American gyms, GBP for
 * British gyms and EUR for European gyms.
 */
class PackageAddonMultiCurrencyPricingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');

        PackageAddon::query()->where('key', PackageAddonConfigService::POS)->update([
            'stripe_price_id' => 'price_pos_gbp',
            'unit_amount_pence' => 9900,
            'currency' => 'GBP',
            'prices' => [
                'USD' => ['unit_amount_minor' => 12900, 'stripe_price_id' => 'price_pos_usd'],
                'EUR' => ['unit_amount_minor' => 11900, 'stripe_price_id' => ''],
            ],
        ]);
    }

    private function service(): PackageAddonConfigService
    {
        return $this->app->make(PackageAddonConfigService::class);
    }

    public function test_the_base_price_is_used_without_a_currency(): void
    {
        $service = $this->service();

        $this->assertSame('price_pos_gbp', $service->configuredStripePriceId('pos'));
        $this->assertSame(9900, $service->unitAmountPence('pos'));
        $this->assertSame('£99/month', $service->formattedUnitAmountLabel('pos', '/month'));
        $this->assertSame(['GBP', 'EUR', 'USD'], $service->availableCurrencies('pos'));
    }

    public function test_a_gym_billed_in_usd_gets_the_usd_price(): void
    {
        $service = $this->service();

        $this->assertSame('price_pos_usd', $service->configuredStripePriceId('pos', 'USD'));
        $this->assertSame(12900, $service->unitAmountPence('pos', 'usd'));
        $this->assertSame('$129/month', $service->formattedUnitAmountLabel('pos', '/month', 'USD'));
        $this->assertTrue($service->hasPriceFor('pos', 'USD'));

        $addon = $service->addon('pos', 'USD');
        $this->assertSame('USD', $addon['currency']);
        $this->assertFalse($addon['is_base']);
    }

    public function test_a_currency_with_an_amount_but_no_stripe_price_cannot_be_billed(): void
    {
        $service = $this->service();

        $this->assertSame('€119/month', $service->formattedUnitAmountLabel('pos', '/month', 'EUR'));
        $this->assertSame('', $service->configuredStripePriceId('pos', 'EUR'));
    }

    public function test_a_currency_without_a_price_falls_back_to_the_base_price_for_display_but_not_for_billing(): void
    {
        PackageAddon::query()->where('key', PackageAddonConfigService::POS)->update(['prices' => null]);
        $service = $this->service();

        $price = $service->priceFor('pos', 'USD');
        $this->assertSame('GBP', $price['currency']);
        $this->assertTrue($price['is_base']);
        $this->assertSame('£99/month', $service->formattedUnitAmountLabel('pos', '/month', 'USD'));
        $this->assertFalse($service->hasPriceFor('pos', 'USD'));

        // A subscription cannot mix currencies, so no Stripe price for USD.
        $this->assertSame('', $service->configuredStripePriceId('pos', 'USD'));
        $this->assertSame('price_pos_gbp', $service->configuredStripePriceId('pos', 'GBP'));
    }

    public function test_the_billing_projection_carries_the_other_currency_prices(): void
    {
        $config = $this->service()->resolveConfig();

        $this->assertSame('GBP', $config['pos']['currency']);
        $this->assertSame(12900, $config['pos']['prices']['USD']['unit_amount_minor']);
        $this->assertSame('price_pos_usd', $config['pos']['prices']['USD']['stripe_price_id']);
    }

    public function test_the_fallback_definitions_read_the_mirrored_prices_setting(): void
    {
        // A mirrored entry has to be in a currency other than the shipped
        // base, which is USD — priceFor answers a request for the base
        // currency from the definition itself.
        Setting::set('services.package_addons.pos.prices', [
            'GBP' => ['unit_amount_minor' => 8900, 'stripe_price_id' => 'price_pos_gbp_mirror'],
        ], 'json');

        // Force the shipped-fallback path (no catalogue rows).
        PackageAddon::query()->delete();
        $service = $this->service();

        $this->assertSame('USD', $service->priceFor('pos')['currency']);
        $this->assertSame('price_pos_gbp_mirror', $service->configuredStripePriceId('pos', 'GBP'));
        $this->assertSame(8900, $service->unitAmountPence('pos', 'GBP'));
    }

    public function test_annual_addon_prices_resolve_per_currency(): void
    {
        $service = $this->service();

        // QR Access: yearly == monthly per the September 2026 catalogue…
        $this->assertSame(2200, $service->unitAmountPence('qr_access', 'USD', 'yearly'));
        $this->assertSame(2200, $service->unitAmountPence('qr_access', 'USD'));

        // …except INR, which has a real annual price.
        $inr = $service->priceFor('qr_access', 'INR', 'yearly');
        $this->assertSame('INR', $inr['currency']);
        $this->assertSame(2100000, $inr['unit_amount_minor']);
        $this->assertFalse($inr['is_base']);

        // Monthly INR stays monthly.
        $this->assertSame(210000, $service->priceFor('qr_access', 'INR')['unit_amount_minor']);

        // A requested currency without any entry falls back to the base
        // annual price (callers read `currency` from the result).
        $fallback = $service->priceFor('qr_access', 'EUR', 'yearly');
        $this->assertSame('EUR', $fallback['currency']);
        $this->assertSame(1900, $fallback['unit_amount_minor']);
    }

    public function test_an_addon_without_annual_pricing_has_no_yearly_price(): void
    {
        PackageAddon::query()->where('key', PackageAddonConfigService::POS)->update([
            'annual_unit_amount_pence' => null,
            'annual_stripe_price_id' => null,
        ]);
        $service = $this->service();

        $this->assertNull($service->priceFor('pos', 'GBP', 'yearly'));
        $this->assertNull($service->addon('pos', 'GBP', 'yearly'));
        $this->assertSame('', $service->configuredStripePriceId('pos', 'GBP', 'yearly'));
        $this->assertFalse($service->hasPriceFor('pos', 'GBP', 'yearly'));
        $this->assertSame('', $service->formattedUnitAmountLabel('pos', '/year', 'GBP', 'yearly'));

        // Monthly resolution is unaffected.
        $this->assertSame('price_pos_gbp', $service->configuredStripePriceId('pos', 'GBP'));
        $this->assertSame(9900, $service->unitAmountPence('pos', 'GBP'));
    }

    public function test_formatted_unit_amount_label_supports_the_yearly_period(): void
    {
        $service = $this->service();

        $this->assertSame('$260/year/kiosk', $service->formattedUnitAmountLabel('extra_kiosk', '/year/kiosk', 'USD', 'yearly'));
        $this->assertSame('$26/month/kiosk', $service->formattedUnitAmountLabel('extra_kiosk', '/month/kiosk', 'USD'));
        $this->assertSame('£19/month/kiosk', $service->formattedUnitAmountLabel('extra_kiosk', '/month/kiosk', 'GBP'));
        $this->assertSame('₹2,500/month/kiosk', $service->formattedUnitAmountLabel('extra_kiosk', '/month/kiosk', 'INR'));
    }

    public function test_the_catalogue_contains_the_new_telephone_app_addon(): void
    {
        $service = $this->service();

        $definition = $service->definition(PackageAddonConfigService::TELEPHONE_APP);
        $this->assertNotNull($definition);
        $this->assertSame('Telephone Management App', $definition['label']);
        $this->assertSame('USD', $definition['currency']);
        $this->assertSame(33700, $definition['unit_amount_pence']);
        $this->assertSame(337000, $definition['annual_unit_amount_pence']);
        $this->assertTrue($definition['is_active']);
        $this->assertTrue($definition['is_system']);
        $this->assertNull($definition['grants_feature']);
        $this->assertSame(PackageAddon::RULE_PAID_PACKAGE, $definition['eligibility_rule']);
        $this->assertSame(PackageAddon::QUANTITY_FIXED, $definition['quantity_mode']);
        $this->assertSame(80, $definition['sort_order']);

        // Full multi-currency pricing, monthly and annual.
        $this->assertSame(250000, $definition['prices']['GBP']['annual_unit_amount_minor']);
        $this->assertSame(29200, $definition['prices']['EUR']['unit_amount_minor']);
        $this->assertSame(32300000, $definition['prices']['INR']['annual_unit_amount_minor']);
    }
}
