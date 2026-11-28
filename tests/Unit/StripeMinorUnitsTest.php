<?php

namespace Tests\Unit;

use App\Services\StripeApplicationFeeService;
use App\Support\Geo\CountryLocales;
use App\Support\Payments\StripeMinorUnits;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Stripe counts money in the smallest unit of the currency. For yen and won
 * that is the whole yen or won, so multiplying by a hundred charged members a
 * hundred times the price.
 */
class StripeMinorUnitsTest extends TestCase
{
    #[Test]
    public function most_currencies_go_to_stripe_in_hundredths(): void
    {
        $this->assertSame(1250, StripeMinorUnits::fromAmount(12.50, 'GBP'));
        $this->assertSame(3999, StripeMinorUnits::fromAmount('39.99', 'eur'));
        $this->assertSame(1250, StripeMinorUnits::fromAmount(12.50, null));
        $this->assertSame(12.5, StripeMinorUnits::toAmount(1250, 'GBP'));
        $this->assertSame(39.99, StripeMinorUnits::toAmount('3999', 'eur'));
    }

    #[Test]
    public function yen_and_won_go_to_stripe_as_they_are(): void
    {
        $this->assertSame(5000, StripeMinorUnits::fromAmount(5000, 'JPY'));
        $this->assertSame(55000, StripeMinorUnits::fromAmount('55000.00', 'krw'));
        $this->assertSame(250000, StripeMinorUnits::fromAmount(250000, 'VND'));
        $this->assertSame(5000.0, StripeMinorUnits::toAmount(5000, 'jpy'));
        $this->assertSame(55000.0, StripeMinorUnits::toAmount(55000, 'KRW'));
    }

    #[Test]
    public function forint_rupiah_and_krona_stay_in_hundredths_as_stripe_wants(): void
    {
        // They have no coins in use, but Stripe still takes them in hundredths.
        foreach (['HUF', 'IDR', 'ISK'] as $currency) {
            $this->assertFalse(CountryLocales::isZeroDecimalCurrency($currency), $currency);
            $this->assertSame(1000000, StripeMinorUnits::fromAmount(10000, $currency), $currency);
            $this->assertSame(10000.0, StripeMinorUnits::toAmount(1000000, $currency), $currency);
        }
    }

    #[Test]
    public function the_platform_fee_on_a_forint_charge_is_worked_out_on_the_same_units_as_the_charge(): void
    {
        config()->set('services.stripe_accounts.application_fee_percent', 1.0);
        config()->set('services.stripe_accounts.application_fee_fixed_minor', 0);
        config()->set('services.stripe_accounts.application_fee_max_minor', 0);

        // 10,000 HUF goes to Stripe as 1,000,000. One per cent of that is
        // 10,000, not the 100 a whole-forint count gave.
        $this->assertSame(10000, (new StripeApplicationFeeService())->feeMinorForAmount(10000, 'HUF'));
        $this->assertSame(50, (new StripeApplicationFeeService())->feeMinorForAmount(5000, 'JPY'));
    }
}
