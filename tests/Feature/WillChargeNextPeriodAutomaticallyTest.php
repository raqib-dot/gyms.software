<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\MembershipRenewalChargeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The sign-in screen says "Renews on" a date only when a card (Stripe) or
 * Direct Debit (GoCardless) will take the next payment by itself. Saying it to anyone else tells them they are covered
 * when their membership is about to lapse.
 */
class WillChargeNextPeriodAutomaticallyTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function an_automatic_membership_with_a_saved_card_renews(): void
    {
        $membership = $this->membership();
        $this->saveCard($membership);

        $this->assertTrue($this->service()->willChargeNextPeriodAutomatically($membership));
    }

    #[Test]
    public function a_membership_paid_at_the_gym_expires_even_with_a_card_on_file(): void
    {
        $membership = $this->membership(['auto_renew' => false]);
        $this->saveCard($membership);

        $this->assertFalse($this->service()->willChargeNextPeriodAutomatically($membership));
    }

    #[Test]
    public function an_automatic_membership_with_nothing_to_charge_expires(): void
    {
        $this->assertFalse($this->service()->willChargeNextPeriodAutomatically($this->membership()));
    }

    #[Test]
    public function an_automatic_membership_on_direct_debit_renews(): void
    {
        $membership = $this->membership();
        $this->saveMandate($membership, 'active');

        $this->assertTrue($this->service()->willChargeNextPeriodAutomatically($membership));
    }

    #[Test]
    public function a_cancelled_mandate_expires(): void
    {
        $membership = $this->membership();
        $this->saveMandate($membership, 'cancelled');

        $this->assertFalse($this->service()->willChargeNextPeriodAutomatically($membership));
    }

    #[Test]
    public function a_membership_behind_on_payments_expires(): void
    {
        $membership = $this->membership(['billing_state' => Membership::BILLING_PAST_DUE, 'past_due_since' => now()->subDay()]);
        $this->saveCard($membership);

        $this->assertFalse($this->service()->willChargeNextPeriodAutomatically($membership->fresh()));
    }

    private function service(): MembershipRenewalChargeService
    {
        return app(MembershipRenewalChargeService::class);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function membership(array $attributes = []): Membership
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30.00,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'renewal_collection' => MembershipPlan::RENEWAL_COLLECTION_MEMBER_CHOICE,
        ]);
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);

        return Membership::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'end_date' => null,
            'next_billing_date' => now()->addMonth()->toDateString(),
        ], $attributes));
    }

    private function saveMandate(Membership $membership, string $status): void
    {
        MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_1',
            'provider_mandate_id' => 'MD_1',
            'mandate_status' => $status,
        ]);
    }

    private function saveCard(Membership $membership): void
    {
        MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_1',
            'metadata' => ['payment_method_id' => 'pm_1', 'brand' => 'visa', 'last4' => '4242'],
        ]);
    }
}
