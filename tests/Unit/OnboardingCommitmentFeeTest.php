<?php

namespace Tests\Unit;

use App\Support\Billing\OnboardingCommitmentFee;
use App\Support\Billing\PlatformCurrency;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OnboardingCommitmentFeeTest extends TestCase
{
    #[Test]
    public function each_currency_has_its_own_published_fee(): void
    {
        $this->assertSame(999, OnboardingCommitmentFee::minor('GBP'));
        $this->assertSame(1399, OnboardingCommitmentFee::minor('usd'));
        $this->assertSame('1299.00', OnboardingCommitmentFee::display('INR'));
        $this->assertSame('£9.99', OnboardingCommitmentFee::label('GBP'));
        $this->assertSame('$13.99', OnboardingCommitmentFee::label('USD'));
    }

    #[Test]
    public function an_unknown_currency_is_labelled_with_the_default_currency_fee(): void
    {
        // A page that has not resolved a currency yet must quote the amount
        // checkout will actually charge in the default currency, not the GBP
        // base amount behind the default currency's symbol.
        $expected = OnboardingCommitmentFee::label(PlatformCurrency::DEFAULT);

        $this->assertSame($expected, OnboardingCommitmentFee::label(null));
        $this->assertSame($expected, OnboardingCommitmentFee::label(''));
        $this->assertSame($expected, OnboardingCommitmentFee::label('XXX'));
        $this->assertNotSame(PlatformCurrency::formatMinor(OnboardingCommitmentFee::BASE_MINOR, PlatformCurrency::DEFAULT, true), OnboardingCommitmentFee::label(null));
    }
}
