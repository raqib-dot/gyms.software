<?php

namespace Tests\Unit;

use App\Models\GymPackage;
use Tests\TestCase;

/**
 * Annual package pricing: the plan picker's Monthly/Yearly switch must charge
 * the admin-configured annual price (and its Stripe price) per currency.
 */
class GymPackageAnnualPricingTest extends TestCase
{
    private function makePackage(array $attributes = []): GymPackage
    {
        $package = new GymPackage;
        $package->forceFill(array_merge([
            'name' => 'Growth',
            'currency' => 'GBP',
            'price' => 199.0,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_growth_gbp',
            'annual_price' => 1990.0,
            'annual_stripe_price_id' => 'price_growth_gbp_annual',
            'prices' => [
                'USD' => [
                    'price' => 249.0,
                    'stripe_price_id' => 'price_growth_usd',
                    'annual_price' => 2490.0,
                    'annual_stripe_price_id' => 'price_growth_usd_annual',
                ],
            ],
        ], $attributes));

        return $package;
    }

    public function test_monthly_period_returns_the_base_price(): void
    {
        $entry = $this->makePackage()->priceForPeriod('GBP', 'monthly');

        $this->assertSame(199.0, $entry['price']);
        $this->assertSame('price_growth_gbp', $entry['stripe_price_id']);
    }

    public function test_yearly_period_returns_the_annual_price_for_the_currency(): void
    {
        $entry = $this->makePackage()->priceForPeriod('USD', 'yearly');

        $this->assertSame('USD', $entry['currency']);
        $this->assertSame(2490.0, $entry['price']);
        $this->assertSame('price_growth_usd_annual', $entry['stripe_price_id']);
    }

    public function test_yearly_period_falls_back_to_the_base_annual_price(): void
    {
        $package = $this->makePackage([
            'prices' => [
                'USD' => ['price' => 249.0, 'stripe_price_id' => 'price_growth_usd'],
            ],
        ]);

        $entry = $package->priceForPeriod('USD', 'yearly');

        $this->assertSame('GBP', $entry['currency']);
        $this->assertSame(1990.0, $entry['price']);
        $this->assertSame('price_growth_gbp_annual', $entry['stripe_price_id']);
    }

    public function test_yearly_period_is_null_when_no_annual_price_exists(): void
    {
        $package = $this->makePackage([
            'annual_price' => null,
            'annual_stripe_price_id' => null,
            'prices' => [],
        ]);

        $this->assertNull($package->priceForPeriod('GBP', 'yearly'));
    }

    public function test_yearly_billed_package_serves_its_base_price_for_the_yearly_period(): void
    {
        $package = $this->makePackage([
            'billing_period' => 'yearly',
            'annual_price' => null,
            'annual_stripe_price_id' => null,
        ]);

        $entry = $package->priceForPeriod('GBP', 'yearly');

        $this->assertSame(199.0, $entry['price']);
        $this->assertSame('price_growth_gbp', $entry['stripe_price_id']);
    }

    public function test_annual_stripe_price_ids_resolve_back_to_their_currency(): void
    {
        $package = $this->makePackage();

        $this->assertSame('GBP', $package->currencyForStripePriceId('price_growth_gbp_annual'));
        $this->assertSame('USD', $package->currencyForStripePriceId('price_growth_usd_annual'));
        $this->assertTrue($package->matchesStripePriceId('price_growth_usd_annual'));
    }

    public function test_annual_only_currency_entry_does_not_claim_the_monthly_price(): void
    {
        $package = $this->makePackage([
            'prices' => [
                'USD' => ['annual_price' => 2490.0, 'annual_stripe_price_id' => 'price_growth_usd_annual'],
            ],
        ]);

        // Monthly USD falls back to the GBP base price; annual USD is served.
        $monthly = $package->priceFor('USD');
        $this->assertSame('GBP', $monthly['currency']);
        $this->assertSame('price_growth_gbp', $monthly['stripe_price_id']);

        $yearly = $package->priceForPeriod('USD', 'yearly');
        $this->assertSame('USD', $yearly['currency']);
        $this->assertSame('price_growth_usd_annual', $yearly['stripe_price_id']);
    }
}
