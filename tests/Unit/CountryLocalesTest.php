<?php

namespace Tests\Unit;

use App\Support\Geo\CountryLocales;
use App\Support\Settings\GymGeneralOptions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CountryLocalesTest extends TestCase
{
    #[Test]
    public function asian_countries_carry_currency_locale_languages_dial_code_and_timezone(): void
    {
        $japan = CountryLocales::get('jp');

        $this->assertSame('Japan', $japan['name']);
        $this->assertSame('JPY', $japan['currency']);
        $this->assertSame('ja', $japan['locale']);
        $this->assertSame(['ja', 'en'], $japan['languages']);
        $this->assertSame('+81', $japan['dial']);
        $this->assertSame('Asia/Tokyo', $japan['timezone']);

        $this->assertSame('INR', CountryLocales::currencyFor('IN'));
        $this->assertSame('en', CountryLocales::localeFor('IN'));
        $this->assertContains('hi', CountryLocales::languagesFor('IN'));
        $this->assertSame('zh_TW', CountryLocales::localeFor('HK'));
        $this->assertSame('ms', CountryLocales::localeFor('MY'));
        $this->assertSame('th', CountryLocales::localeFor('TH'));
        $this->assertSame('vi', CountryLocales::localeFor('VN'));
        $this->assertSame('id', CountryLocales::localeFor('ID'));
        $this->assertSame('ko', CountryLocales::localeFor('KR'));
        $this->assertSame('zh_CN', CountryLocales::localeFor('CN'));
        $this->assertSame('Asia/Kolkata', CountryLocales::timezoneFor('IN'));
        $this->assertSame('+65', CountryLocales::dialCodeFor('SG'));
    }

    #[Test]
    public function every_asian_country_is_covered_with_a_known_currency(): void
    {
        $asian = CountryLocales::asian();

        foreach (['JP', 'KR', 'CN', 'TW', 'HK', 'SG', 'MY', 'ID', 'TH', 'VN', 'PH', 'IN', 'PK', 'BD', 'LK', 'NP', 'AE', 'SA'] as $code) {
            $this->assertArrayHasKey($code, $asian, "{$code} missing from the Asian registry");
        }

        foreach ($asian as $code => $country) {
            $this->assertArrayHasKey($country['currency'], CountryLocales::currencies(), "{$code}'s currency {$country['currency']} has no symbol");
            $this->assertNotEmpty($country['languages'], "{$code} lists no languages");
        }
    }

    #[Test]
    public function unknown_countries_fall_back(): void
    {
        $this->assertNull(CountryLocales::get('ZZ'));
        $this->assertSame('GBP', CountryLocales::currencyFor('ZZ'));
        $this->assertSame('en', CountryLocales::localeFor(null));
        $this->assertSame([], CountryLocales::languagesFor(''));
        $this->assertSame('GB', CountryLocales::normalizeCode('uk'));
    }

    #[Test]
    public function currency_symbols_cover_asia(): void
    {
        $this->assertSame('¥', CountryLocales::currencySymbol('JPY'));
        $this->assertSame('₹', CountryLocales::currencySymbol('INR'));
        $this->assertSame('S$', CountryLocales::currencySymbol('SGD'));
        $this->assertSame('₩', CountryLocales::currencySymbol('KRW'));
        $this->assertSame('฿', CountryLocales::currencySymbol('thb'));
        $this->assertSame('XYZ ', CountryLocales::currencySymbol('XYZ'));
        $this->assertTrue(CountryLocales::isZeroDecimalCurrency('JPY'));
        $this->assertFalse(CountryLocales::isZeroDecimalCurrency('INR'));
    }

    #[Test]
    public function gym_settings_offer_asian_currencies_and_countries(): void
    {
        $currencyCodes = GymGeneralOptions::currencyCodes();
        $this->assertSame(['GBP', 'EUR', 'USD', 'AUD', 'CAD'], array_slice($currencyCodes, 0, 5));
        foreach (['JPY', 'INR', 'SGD', 'MYR', 'IDR', 'THB', 'VND', 'PHP', 'KRW', 'CNY', 'HKD', 'TWD', 'AED'] as $code) {
            $this->assertContains($code, $currencyCodes);
        }
        $this->assertSame('₹', GymGeneralOptions::currencySymbols()['INR']);

        $countryCodes = GymGeneralOptions::countryCodes();
        $this->assertSame('GB', $countryCodes[0]);
        foreach (['JP', 'KR', 'CN', 'TW', 'HK', 'SG', 'MY', 'ID', 'TH', 'VN', 'PH', 'IN', 'PK', 'BD', 'LK', 'NP'] as $code) {
            $this->assertContains($code, $countryCodes);
        }
        $this->assertSame('+82', GymGeneralOptions::dialCodeFor('KR'));
    }
}
