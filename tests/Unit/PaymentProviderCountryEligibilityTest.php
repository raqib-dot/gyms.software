<?php

namespace Tests\Unit;

use App\Support\Payments\PaymentProviderCountryEligibility;
use Tests\TestCase;

class PaymentProviderCountryEligibilityTest extends TestCase
{
    public function test_stripe_and_gocardless_are_available_for_gb(): void
    {
        $eligibility = new PaymentProviderCountryEligibility();

        $this->assertTrue($eligibility->stripeSupported('GB'));
        $this->assertTrue($eligibility->goCardlessSupported('GB'));
    }

    public function test_cash_is_always_available_even_when_country_is_missing_or_unsupported(): void
    {
        $eligibility = new PaymentProviderCountryEligibility();

        $this->assertTrue($eligibility->cashAtReceptionSupported(null));
        $this->assertTrue($eligibility->cashAtReceptionSupported('ZZ'));
        $this->assertFalse($eligibility->stripeSupported(null));
        $this->assertFalse($eligibility->goCardlessSupported('ZZ'));
    }

    public function test_country_names_and_common_aliases_normalize_to_iso_codes(): void
    {
        $eligibility = new PaymentProviderCountryEligibility();

        $this->assertSame('GB', $eligibility->normalizeCountryCode('United Kingdom'));
        $this->assertSame('US', $eligibility->normalizeCountryCode('usa'));
        $this->assertSame('IE', $eligibility->normalizeCountryCode('Republic of Ireland'));
    }
}
