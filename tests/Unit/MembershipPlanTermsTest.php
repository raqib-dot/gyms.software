<?php

namespace Tests\Unit;

use App\Models\MembershipPlan;
use Tests\TestCase;

class MembershipPlanTermsTest extends TestCase
{
    public function test_per_session_billing_period_is_presented_as_one_off(): void
    {
        $plan = MembershipPlan::factory()->make([
            'billing_period' => 'per_session',
            'billing_interval' => 1,
            'commitment_type' => 'rolling',
        ]);

        $this->assertSame('one-off', strtolower((string) $plan->billing_description));
        $this->assertSame(MembershipPlan::COMMITMENT_ONE_OFF, $plan->commitment_type);

        $terms = $plan->payment_terms;
        $this->assertContains('One-off payment', $terms);
        $this->assertContains('One-off membership', $terms);
        $this->assertNotContains('Rolling membership (cancel anytime)', $terms);
    }

    public function test_payment_terms_include_joining_fee_and_contract_minimum_term(): void
    {
        $plan = MembershipPlan::factory()->make([
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'joining_fee' => 25.00,
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
        ]);

        $terms = $plan->payment_terms;

        $this->assertIsArray($terms);
        $this->assertContains('Joining fee £25.00 (one-time)', $terms);
        $this->assertContains('Minimum 12-month contract', $terms);
    }
}
