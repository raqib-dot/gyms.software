<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\MemberBillingPayload;
use App\Services\MemberPayNowRecorder;
use App\Services\MembershipRenewalChargeService;
use App\Services\MembershipRenewalPreferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Renewal choices the portal, the kiosk and the staff page must refuse,
 * because taking them left the member's access and their money disagreeing.
 */
class RenewalPreferenceGuardsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function a_lapsed_day_pass_cannot_be_switched_to_automatic_renewal(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        $pass = $this->dayPass(['start_date' => '2026-03-01', 'end_date' => '2026-03-01']);
        $this->assertTrue($pass->isLapsedOneOffPass());

        foreach ([
            MembershipRenewalPreferenceService::SOURCE_MEMBER_PORTAL,
            MembershipRenewalPreferenceService::SOURCE_KIOSK,
            MembershipRenewalPreferenceService::SOURCE_STAFF,
        ] as $source) {
            $this->assertRefused($pass, Membership::RENEWAL_MODE_AUTOMATIC, $source, 'does not renew');
        }

        // Still a pass that ran out on 1 March: no due date, no way in.
        $fresh = $pass->fresh();
        $this->assertFalse((bool) $fresh->auto_renew);
        $this->assertSame('2026-03-01', $fresh->end_date->toDateString());
        $this->assertNull($fresh->next_billing_date);
        $this->assertFalse($fresh->canAccessNow());
    }

    #[Test]
    public function a_pass_still_in_date_cannot_have_its_renewal_changed_either(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        $pass = $this->dayPass(['start_date' => '2026-03-15', 'end_date' => '2026-03-15']);
        $preferences = app(MembershipRenewalPreferenceService::class);

        $this->assertTrue($preferences->isLocked($pass));
        $this->assertRefused($pass, Membership::RENEWAL_MODE_AUTOMATIC, MembershipRenewalPreferenceService::SOURCE_KIOSK, 'does not renew');
        $this->assertRefused($pass, Membership::RENEWAL_MODE_AT_GYM, MembershipRenewalPreferenceService::SOURCE_MEMBER_PORTAL, 'does not renew');

        $fresh = $pass->fresh();
        $this->assertFalse((bool) $fresh->auto_renew);
        $this->assertSame('2026-03-15', $fresh->end_date->toDateString());
    }

    #[Test]
    public function a_pass_whose_plan_the_gym_has_deleted_is_still_refused(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        $pass = $this->dayPass(['start_date' => '2026-03-01', 'end_date' => '2026-03-01']);
        $pass->membershipPlan->delete();

        $this->assertRefused($pass, Membership::RENEWAL_MODE_AUTOMATIC, MembershipRenewalPreferenceService::SOURCE_MEMBER_PORTAL, 'does not renew');

        $this->assertFalse($pass->fresh()->canAccessNow());
    }

    #[Test]
    public function a_cancelled_pass_whose_plan_was_deleted_has_no_cancellation_for_staff_to_take_back(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        $pass = $this->dayPass([
            'start_date' => '2026-03-15',
            'end_date' => '2026-03-15',
            'cancelled_at' => '2026-03-15 09:00:00',
            'cancellation_requested_at' => '2026-03-15 09:00:00',
        ]);
        $pass->membershipPlan->delete();
        $pass = $pass->fresh();
        $this->assertTrue($pass->hasScheduledCancellation());
        $this->assertNull($pass->membershipPlan);

        // Used to call isContract() on the missing plan and fail the staff
        // membership page.
        $preferences = app(MembershipRenewalPreferenceService::class);
        $this->assertFalse($preferences->staffCanWithdrawCancellation($pass));
        $this->assertTrue($preferences->isLocked($pass));

        $this->assertRefused($pass, Membership::RENEWAL_MODE_AUTOMATIC, MembershipRenewalPreferenceService::SOURCE_STAFF, 'does not renew');

        $fresh = $pass->fresh();
        $this->assertNotNull($fresh->cancellation_requested_at);
        $this->assertSame('2026-03-15', $fresh->end_date->toDateString());
    }

    #[Test]
    public function a_pass_already_on_automatic_can_be_moved_to_paying_at_the_gym_and_stays_there(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        $pass = $this->dayPass([
            'start_date' => '2026-03-14',
            'auto_renew' => true,
            'end_date' => null,
            'next_billing_date' => '2026-03-16',
        ]);
        $preferences = app(MembershipRenewalPreferenceService::class);

        // Not locked, so the staff page still shows the switch that stops it.
        $this->assertFalse($preferences->isLocked($pass));

        foreach ([
            MembershipRenewalPreferenceService::SOURCE_MEMBER_PORTAL,
            MembershipRenewalPreferenceService::SOURCE_KIOSK,
            MembershipRenewalPreferenceService::SOURCE_STAFF,
        ] as $source) {
            $this->assertRefused($pass, Membership::RENEWAL_MODE_AUTOMATIC, $source, 'does not renew');
        }

        $result = $preferences->setMode($pass->fresh(), Membership::RENEWAL_MODE_AT_GYM, MembershipRenewalPreferenceService::SOURCE_STAFF);
        $this->assertSame(Membership::RENEWAL_MODE_AT_GYM, $result['mode']);

        // It ends where the paid days end and the nightly run leaves it alone.
        $fresh = $pass->fresh();
        $this->assertFalse((bool) $fresh->auto_renew);
        $this->assertSame('2026-03-15', $fresh->end_date->toDateString());
        $this->assertNull($fresh->next_billing_date);
        $this->assertSame(
            MembershipRenewalChargeService::OUTCOME_SKIPPED,
            app(MembershipRenewalChargeService::class)->chargeDueMembership($fresh),
        );

        // From here it is a pass like any other.
        $this->assertTrue($preferences->isLocked($fresh));
        $this->assertRefused($fresh, Membership::RENEWAL_MODE_AUTOMATIC, MembershipRenewalPreferenceService::SOURCE_STAFF, 'does not renew');
        $this->assertRefused($fresh, Membership::RENEWAL_MODE_AT_GYM, MembershipRenewalPreferenceService::SOURCE_STAFF, 'does not renew');
    }

    #[Test]
    public function a_member_who_owes_a_payment_cannot_switch_to_paying_at_the_gym_until_it_is_paid(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        $membership = $this->memberWithMissedPayment();
        $member = $membership->user;

        $this->assertRefused(
            $membership,
            Membership::RENEWAL_MODE_AT_GYM,
            MembershipRenewalPreferenceService::SOURCE_MEMBER_PORTAL,
            __('member_portal.billing.renewal_pay_missed_first'),
        );
        $this->assertRefused(
            $membership,
            Membership::RENEWAL_MODE_AT_GYM,
            MembershipRenewalPreferenceService::SOURCE_KIOSK,
            __('member_portal.billing.renewal_pay_missed_first'),
        );

        // Nothing is stopped at the provider for a switch that is refused.
        $this->mock(MembershipRenewalChargeService::class, function ($mock): void {
            $mock->shouldNotReceive('cancelProviderSubscriptions');
        });
        $this->assertRefused(
            $membership,
            Membership::RENEWAL_MODE_AT_GYM,
            MembershipRenewalPreferenceService::SOURCE_STAFF,
            'Record that payment first',
        );
        $this->app->forgetInstance(MembershipRenewalChargeService::class);

        $fresh = $membership->fresh();
        $this->assertTrue((bool) $fresh->auto_renew);
        $this->assertNull($fresh->end_date);
        $this->assertSame('2026-03-12', $fresh->next_billing_date->toDateString());

        // The portal says so instead of offering a choice it would refuse.
        $panel = app(MemberBillingPayload::class)->build($member->fresh())['renewal'];
        $this->assertFalse($panel['can_choose']);
        $this->assertSame(__('member_portal.billing.renewal_pay_missed_first'), $panel['locked_reason']);

        // Pay now then buys the period that was owed, and the member is let in.
        app(MemberPayNowRecorder::class)->record($fresh, [
            'session_id' => 'cs_paynow_owed',
            'payment_intent_id' => 'pi_paynow_owed',
            'customer_id' => '',
            'amount' => 30.0,
            'currency' => 'GBP',
        ]);

        $paid = $membership->fresh();
        $this->assertFalse($paid->isPastDue());
        $this->assertSame('2026-04-12', $paid->next_billing_date->toDateString());
        $this->assertTrue($paid->canAccessNow());

        // Paid up, the member can make the switch.
        $panel = app(MemberBillingPayload::class)->build($member->fresh())['renewal'];
        $this->assertTrue($panel['can_choose']);
    }

    /**
     * A rolling member whose card was declined on 12 March for the month to
     * 11 April.
     */
    private function memberWithMissedPayment(): Membership
    {
        $gym = Gym::factory()->create(['is_active' => true, 'timezone' => 'UTC']);
        $membership = $this->membershipOn($this->plan($gym), [
            'payment_method' => 'card',
            'start_date' => '2026-01-12',
            'next_billing_date' => '2026-03-12',
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => '2026-03-12 02:00:00',
            'last_payment_failure_reason' => 'Your card was declined.',
        ]);

        Payment::factory()->forMembership($membership)->create([
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'provider_payment_id' => null,
            'amount' => 30,
            'status' => 'failed',
            'is_recurring' => true,
            'scheduled_date' => '2026-03-12',
            'billing_period_start' => '2026-03-12',
            'billing_period_end' => '2026-04-11',
        ]);

        return $membership;
    }

    private function assertRefused(Membership $membership, string $mode, string $source, string $expected): void
    {
        try {
            app(MembershipRenewalPreferenceService::class)->setMode($membership->fresh(), $mode, $source);
            $this->fail("The switch to {$mode} from {$source} should have been refused.");
        } catch (ValidationException $e) {
            $this->assertStringContainsString($expected, $e->errors()['mode'][0]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function dayPass(array $attributes = []): Membership
    {
        $gym = Gym::factory()->create(['is_active' => true, 'timezone' => 'UTC']);
        $plan = $this->plan($gym, [
            'price' => 8,
            'billing_period' => 'daily',
            'commitment_type' => MembershipPlan::COMMITMENT_ONE_OFF,
        ]);

        return $this->membershipOn($plan, array_merge([
            'auto_renew' => false,
            'payment_method' => 'card',
            'next_billing_date' => null,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function plan(Gym $gym, array $attributes = []): MembershipPlan
    {
        return MembershipPlan::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'is_active' => true,
            'is_visible' => true,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function membershipOn(MembershipPlan $plan, array $attributes = []): Membership
    {
        $member = User::factory()->member()->create(['gym_id' => $plan->gym_id]);

        return Membership::factory()->create(array_merge([
            'gym_id' => $plan->gym_id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'payment_method' => 'direct_debit',
            'price_paid' => $plan->price,
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => null,
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ], $attributes));
    }
}
