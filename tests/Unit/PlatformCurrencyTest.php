<?php

namespace Tests\Unit;

use App\Support\Billing\PlatformCurrency;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class PlatformCurrencyTest extends TestCase
{
    #[Test]
    #[DataProvider('countryCurrencyProvider')]
    public function it_maps_a_visitors_country_to_its_platform_currency(string $country, string $expected): void
    {
        $this->assertSame($expected, PlatformCurrency::forCountry($country));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function countryCurrencyProvider(): array
    {
        return [
            'United States' => ['US', 'USD'],
            'Puerto Rico' => ['PR', 'USD'],
            'United Kingdom' => ['GB', 'GBP'],
            'legacy UK code' => ['UK', 'GBP'],
            'Isle of Man' => ['IM', 'GBP'],
            'Jersey' => ['JE', 'GBP'],
            'Germany' => ['DE', 'EUR'],
            'France' => ['FR', 'EUR'],
            'Ireland' => ['IE', 'EUR'],
            'Sweden (non-eurozone Europe)' => ['SE', 'EUR'],
            'Switzerland' => ['CH', 'EUR'],
            'Poland' => ['pl', 'EUR'],
            'Canada' => ['CA', 'CAD'],
            'United Arab Emirates' => ['AE', 'AED'],
            'Australia' => ['AU', 'AUD'],
            'New Zealand' => ['NZ', 'NZD'],
            'Singapore' => ['SG', 'SGD'],
            'Hong Kong' => ['HK', 'HKD'],
            'India' => ['IN', 'INR'],
            'Japan (no price list → USD)' => ['JP', 'USD'],
            'Brazil (no price list → USD)' => ['BR', 'USD'],
            // An undetectable country gets the platform default.
            'unknown' => ['', PlatformCurrency::DEFAULT],
        ];
    }

    #[Test]
    public function it_normalizes_supported_codes_and_falls_back_otherwise(): void
    {
        $this->assertSame('USD', PlatformCurrency::normalize(' usd '));
        $this->assertSame('EUR', PlatformCurrency::normalize('eur'));
        $this->assertSame('AUD', PlatformCurrency::normalize('aud'));
        $this->assertSame('INR', PlatformCurrency::normalize('INR'));
        $this->assertSame(PlatformCurrency::DEFAULT, PlatformCurrency::normalize('JPY'));
        $this->assertNull(PlatformCurrency::normalize('JPY', null));
        $this->assertNull(PlatformCurrency::normalize(null, null));
        $this->assertTrue(PlatformCurrency::isSupported('gbp'));
        $this->assertTrue(PlatformCurrency::isSupported('hkd'));
        $this->assertFalse(PlatformCurrency::isSupported('JPY'));
    }

    #[Test]
    public function it_formats_amounts_with_the_currency_symbol(): void
    {
        $this->assertSame('£149.00', PlatformCurrency::format(149, 'GBP'));
        $this->assertSame('$149.00', PlatformCurrency::format('149.00', 'usd'));
        $this->assertSame('€1,099.00', PlatformCurrency::format(1099, 'EUR'));
        $this->assertSame('£29', PlatformCurrency::format(29, 'GBP', true));
        $this->assertSame('$9.99', PlatformCurrency::format(9.99, 'USD', true));
        $this->assertSame('€39', PlatformCurrency::formatMinor(3900, 'EUR', true));
        $this->assertSame('A$95.00', PlatformCurrency::format(95, 'AUD'));
        $this->assertSame('₹6,500.00', PlatformCurrency::format(6500, 'INR'));
        $this->assertSame('12.00', PlatformCurrency::format(12, null));
    }

    #[Test]
    public function it_exposes_symbols_locales_and_options(): void
    {
        $this->assertSame('£', PlatformCurrency::symbol('GBP'));
        $this->assertSame('$', PlatformCurrency::symbol('USD'));
        $this->assertSame('€', PlatformCurrency::symbol('EUR'));
        $this->assertSame('₹', PlatformCurrency::symbol('INR'));
        $this->assertSame('en-US', PlatformCurrency::locale('USD'));
        $this->assertSame(
            ['GBP', 'EUR', 'USD', 'CAD', 'AED', 'AUD', 'NZD', 'SGD', 'HKD', 'INR'],
            PlatformCurrency::supported()
        );
        $this->assertSame(PlatformCurrency::SUPPORTED, array_keys(PlatformCurrency::options()));
        $this->assertSame('Europe', PlatformCurrency::options()['EUR']['region']);
        $this->assertSame('India', PlatformCurrency::options()['INR']['region']);
    }
}
