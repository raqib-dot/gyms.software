<?php

namespace Tests\Unit;

use App\Models\GymPackage;
use App\Models\PackageAddon;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class GymPackagePricesTest extends TestCase
{
    private function package(array $attributes = []): GymPackage
    {
        $package = new GymPackage;
        $package->forceFill(array_merge([
            'code' => 'growth',
            'name' => 'Growth',
            'currency' => 'GBP',
            'price' => 149,
            'stripe_price_id' => 'price_gbp',
            'prices' => [
                'USD' => ['price' => 179, 'stripe_price_id' => 'price_usd'],
                'EUR' => ['price' => '169.50', 'stripe_price_id' => ''],
            ],
        ], $attributes));

        return $package;
    }

    #[Test]
    public function it_returns_the_base_price_for_the_base_currency_or_no_currency(): void
    {
        $package = $this->package();

        $this->assertSame(['currency' => 'GBP', 'price' => 149.0, 'stripe_price_id' => 'price_gbp', 'is_base' => true], $package->priceFor('GBP'));
        $this->assertSame('GBP', $package->priceFor(null)['currency']);
        $this->assertSame('price_gbp', $package->stripePriceIdFor(null));
    }

    #[Test]
    public function it_returns_the_configured_price_for_another_platform_currency(): void
    {
        $package = $this->package();

        $usd = $package->priceFor('usd');
        $this->assertSame('USD', $usd['currency']);
        $this->assertSame(179.0, $usd['price']);
        $this->assertSame('price_usd', $usd['stripe_price_id']);
        $this->assertFalse($usd['is_base']);

        $eur = $package->priceFor('EUR');
        $this->assertSame(169.5, $eur['price']);
        $this->assertSame('', $eur['stripe_price_id']);
        $this->assertTrue($package->hasPriceFor('EUR'));
    }

    #[Test]
    public function it_falls_back_to_the_base_price_when_the_currency_has_no_entry(): void
    {
        $package = $this->package(['prices' => ['USD' => ['price' => 179, 'stripe_price_id' => 'price_usd']]]);

        $eur = $package->priceFor('EUR');
        $this->assertSame('GBP', $eur['currency']);
        $this->assertSame(149.0, $eur['price']);
        $this->assertTrue($eur['is_base']);
        $this->assertFalse($package->hasPriceFor('EUR'));
        $this->assertSame(['GBP', 'USD'], $package->availableCurrencies());
    }

    #[Test]
    public function it_maps_stripe_price_ids_back_to_a_currency(): void
    {
        $package = $this->package();

        $this->assertSame('GBP', $package->currencyForStripePriceId('price_gbp'));
        $this->assertSame('USD', $package->currencyForStripePriceId('price_usd'));
        $this->assertNull($package->currencyForStripePriceId('price_other'));
        $this->assertNull($package->currencyForStripePriceId(''));
        $this->assertTrue($package->matchesStripePriceId('price_usd'));
        $this->assertFalse($package->matchesStripePriceId(null));
    }

    #[Test]
    public function it_normalizes_submitted_prices_dropping_base_unsupported_and_empty_entries(): void
    {
        $normalized = GymPackage::normalizePrices([
            'GBP' => ['price' => 1, 'stripe_price_id' => 'x'],
            'usd' => ['price' => '179.999', 'stripe_price_id' => ' price_usd '],
            'EUR' => ['price' => '', 'stripe_price_id' => ''],
            'JPY' => ['price' => 20000, 'stripe_price_id' => 'price_jpy'],
            'AUD' => 'not-an-array',
        ], 'GBP');

        $this->assertSame([
            'USD' => [
                'price' => 180.0,
                'stripe_price_id' => 'price_usd',
                'annual_price' => null,
                'annual_stripe_price_id' => '',
            ],
        ], $normalized);

        $this->assertSame([], GymPackage::normalizePrices(null));
        $this->assertSame(
            [
                'EUR' => [
                    'price' => null,
                    'stripe_price_id' => 'price_eur',
                    'annual_price' => null,
                    'annual_stripe_price_id' => '',
                ],
            ],
            GymPackage::normalizePrices('{"EUR":{"stripe_price_id":"price_eur"}}', 'GBP')
        );
    }

    #[Test]
    public function it_normalizes_addon_prices_in_minor_units(): void
    {
        $normalized = PackageAddon::normalizePrices([
            'GBP' => ['unit_amount_minor' => 2900],
            'USD' => ['unit_amount_minor' => '3500', 'stripe_price_id' => 'price_usd'],
            'EUR' => ['unit_amount_pence' => 3300],
            'CAD' => ['unit_amount_minor' => 1],
        ], 'GBP');

        $this->assertSame([
            'CAD' => [
                'unit_amount_minor' => 1,
                'stripe_price_id' => '',
                'annual_unit_amount_minor' => null,
                'annual_stripe_price_id' => '',
            ],
            'EUR' => [
                'unit_amount_minor' => 3300,
                'stripe_price_id' => '',
                'annual_unit_amount_minor' => null,
                'annual_stripe_price_id' => '',
            ],
            'USD' => [
                'unit_amount_minor' => 3500,
                'stripe_price_id' => 'price_usd',
                'annual_unit_amount_minor' => null,
                'annual_stripe_price_id' => '',
            ],
        ], $normalized);
    }
}
