<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\Pos\PosSaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A member registers at the kiosk and pays at reception a few days later.
 * Their billing starts on the day they paid: the next charge is one billing
 * period from then, not the old gap carried over as a number of days, which
 * lands days out around month ends.
 */
class KioskRegistrationPaidLaterBillingDateTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function paying_on_2_march_for_a_registration_on_27_february_is_next_charged_on_2_april(): void
    {
        $membership = $this->registration(startDate: '2026-02-27', nextBilling: '2026-03-27');

        $this->travelTo(Carbon::parse('2026-03-02 11:00:00'));
        app(PosSaleService::class)->alignDeferredRegistrationMembershipWindowToPaymentDate($membership);

        $membership->refresh();
        $this->assertSame('2026-03-02', $membership->start_date?->toDateString());
        $this->assertSame('2026-04-02', $membership->next_billing_date?->toDateString());
        $this->assertSame(2, (int) $membership->billing_day);
    }

    #[Test]
    public function paying_on_1_february_for_a_registration_on_29_january_is_next_charged_on_1_march(): void
    {
        $membership = $this->registration(startDate: '2026-01-29', nextBilling: '2026-02-28');

        $this->travelTo(Carbon::parse('2026-02-01 11:00:00'));
        app(PosSaleService::class)->alignDeferredRegistrationMembershipWindowToPaymentDate($membership);

        $this->assertSame('2026-03-01', $membership->fresh()->next_billing_date?->toDateString());
    }

    #[Test]
    public function a_next_charge_set_some_other_way_keeps_its_gap(): void
    {
        // Not one billing period after the start, so it was set on purpose.
        $membership = $this->registration(startDate: '2026-02-27', nextBilling: '2026-03-09');

        $this->travelTo(Carbon::parse('2026-03-02 11:00:00'));
        app(PosSaleService::class)->alignDeferredRegistrationMembershipWindowToPaymentDate($membership);

        $membership->refresh();
        $this->assertSame('2026-03-12', $membership->next_billing_date?->toDateString());
        // Billed on the day of the new due date, not the registration day.
        $this->assertSame(12, (int) $membership->billing_day);
    }

    #[Test]
    public function paying_for_a_yearly_plan_after_signing_up_on_a_monthly_one_gets_a_full_year(): void
    {
        $membership = $this->registration(startDate: '2026-09-20', nextBilling: '2026-10-20');
        $signedUpPlanId = (int) $membership->membership_plan_id;
        $yearly = MembershipPlan::factory()->create([
            'gym_id' => $membership->gym_id,
            'price' => 400,
            'billing_period' => 'yearly',
            'billing_interval' => 1,
            'auto_renew' => true,
        ]);
        // The kiosk or till moves the membership onto the plan paid for first.
        $membership->update(['membership_plan_id' => $yearly->id]);
        $membership->unsetRelation('membershipPlan');

        $this->travelTo(Carbon::parse('2026-09-27 11:00:00'));
        app(PosSaleService::class)->alignDeferredRegistrationMembershipWindowToPaymentDate($membership, $signedUpPlanId);

        $membership->refresh();
        $this->assertSame('2026-09-27', $membership->start_date?->toDateString());
        // Not the monthly plan's 30 days carried over.
        $this->assertSame('2027-09-27', $membership->next_billing_date?->toDateString());
        $this->assertSame(27, (int) $membership->billing_day);
    }

    private function registration(string $startDate, string $nextBilling): Membership
    {
        $gym = Gym::factory()->create(['currency' => 'GBP']);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'auto_renew' => true,
        ]);

        return Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_PENDING,
            'auto_renew' => true,
            'start_date' => $startDate,
            'end_date' => null,
            'billing_day' => Carbon::parse($startDate)->day,
            'next_billing_date' => $nextBilling,
            'notes' => 'Registered via kiosk',
        ]);
    }
}
