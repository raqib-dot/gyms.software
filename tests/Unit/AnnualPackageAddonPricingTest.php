<?php

namespace Tests\Unit;

use App\Models\PackageAddon;
use App\Services\PackageAddonConfigService;
use PHPUnit\Framework\TestCase;

class AnnualPackageAddonPricingTest extends TestCase
{
    private function service(array $overrides = []): PackageAddonConfigService
    {
        $service = (new \ReflectionClass(PackageAddonConfigService::class))->newInstanceWithoutConstructor();
        $property = new \ReflectionProperty($service, 'resolvedDefinitions');
        $property->setValue($service, ['extra_kiosk' => array_replace(['currency' => 'GBP', 'unit_amount_pence' => 1900, 'stripe_price_id' => 'price_month', 'annual_unit_amount_pence' => 19000, 'annual_stripe_price_id' => 'price_year', 'prices' => ['USD' => ['unit_amount_minor' => 2600, 'stripe_price_id' => 'price_us_month', 'annual_unit_amount_minor' => 26000, 'annual_stripe_price_id' => 'price_us_year']]], $overrides)]);

        return $service;
    }

    public function test_yearly_prices_resolve_in_the_requested_currency(): void
    {
        $service = $this->service();
        $this->assertSame('price_year', $service->configuredStripePriceId('extra_kiosk', 'GBP', 'yearly'));
        $this->assertSame(26000, $service->unitAmountMinor('extra_kiosk', 'USD', 'yearly'));
        $this->assertSame('price_us_year', $service->addon('extra_kiosk', 'USD', 'yearly')['stripe_price_id']);
        $this->assertSame('price_month', $service->configuredStripePriceId('extra_kiosk', 'GBP'));
    }

    public function test_missing_annual_prices_never_fall_back_to_monthly(): void
    {
        $service = $this->service(['annual_unit_amount_pence' => null, 'annual_stripe_price_id' => '', 'prices' => []]);
        $this->assertNull($service->priceFor('extra_kiosk', 'GBP', 'yearly'));
        $this->assertNull($service->addon('extra_kiosk', 'GBP', 'yearly'));
        $this->assertSame('', $service->configuredStripePriceId('extra_kiosk', 'GBP', 'yearly'));
        $this->assertSame('', $service->configuredStripePriceId('extra_kiosk', 'EUR', 'yearly'));
    }

    public function test_currency_map_preserves_annual_amounts_and_nullability(): void
    {
        $prices = PackageAddon::normalizePrices(['USD' => ['unit_amount_minor' => 2600, 'annual_unit_amount_minor' => 26000, 'annual_stripe_price_id' => ' price_year '], 'EUR' => ['unit_amount_minor' => 2300]], 'GBP');
        $this->assertSame(26000, $prices['USD']['annual_unit_amount_minor']);
        $this->assertSame('price_year', $prices['USD']['annual_stripe_price_id']);
        $this->assertNull($prices['EUR']['annual_unit_amount_minor']);
    }

    public function test_retired_catalogue_entries_still_identify_existing_feature_entitlements(): void
    {
        $service = $this->service(['is_active' => false, 'grants_feature' => 'classes']);
        $this->assertSame(['extra_kiosk'], $service->keysGrantingFeature('classes'));
    }
}
