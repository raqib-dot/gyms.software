<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\UnpaidContractReminderNotification;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The unpaid-contract reminder names what the member owes: the payment that
 * did not go through, not the plan's price today.
 */
class UnpaidContractReminderAmountTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_reminder_names_the_unpaid_payment_not_the_raised_plan_price(): void
    {
        [$member, $membership] = $this->contractSignedAt30ThenRaisedTo35();

        Payment::factory()->forMembership($membership)->create([
            'amount' => 30.00,
            'currency' => 'GBP',
            'status' => 'failed',
            'is_recurring' => true,
        ]);

        $notification = new UnpaidContractReminderNotification($membership);
        $mail = $notification->toMail($member);

        $this->assertStringContainsString('payment of £30.00', implode(' ', $mail->introLines));
        $this->assertStringNotContainsString('£35.00', implode(' ', $mail->introLines));
        $this->assertSame('£30.00', $notification->toArray($member)['amount']);
    }

    public function test_the_amount_is_found_while_another_gym_is_set_on_the_worker(): void
    {
        [$member, $membership] = $this->contractSignedAt30ThenRaisedTo35();

        // A part-period charge: neither the plan price nor the signed price.
        Payment::factory()->forMembership($membership)->create([
            'amount' => 28.50,
            'currency' => 'GBP',
            'status' => 'failed',
            'is_recurring' => true,
        ]);

        // The queue worker's last job was for another gym.
        $otherGym = Gym::factory()->create();
        TenantContext::setCurrentGym((int) $otherGym->id);

        try {
            $amount = (new UnpaidContractReminderNotification($membership))->toArray($member)['amount'];
            $contextAfter = (int) app('current_gym');
        } finally {
            TenantContext::clearCurrentGym();
        }

        $this->assertSame('£28.50', $amount);
        $this->assertSame((int) $otherGym->id, $contextAfter);
    }

    public function test_without_a_payment_row_it_names_the_price_the_contract_was_signed_at(): void
    {
        [$member, $membership] = $this->contractSignedAt30ThenRaisedTo35();

        $notification = new UnpaidContractReminderNotification($membership);

        $this->assertSame('£30.00', $notification->toArray($member)['amount']);
    }

    /**
     * @return array{0: User, 1: Membership}
     */
    private function contractSignedAt30ThenRaisedTo35(): array
    {
        $gym = Gym::factory()->create(['currency' => 'GBP']);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Gold',
            'price' => 35.00,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
            'auto_renew' => true,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'price_paid' => 30.00,
            'currency' => 'GBP',
            'start_date' => today()->subMonths(2)->toDateString(),
            'contract_ends_at' => today()->addMonths(10)->toDateString(),
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now()->subDays(3),
        ]);

        return [$member, $membership->fresh(['membershipPlan', 'gym'])];
    }
}
