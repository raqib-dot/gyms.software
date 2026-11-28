<?php

namespace Tests\Feature;

use App\Events\FeedbackReceived;
use App\Events\MembershipCreated;
use App\Events\MembershipExpiring;
use App\Exceptions\CheckInException;
use App\Exceptions\MembershipException;
use App\Jobs\ProcessBilling;
use App\Jobs\ResumeDuePausedMemberships;
use App\Models\BillingIntent;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\CheckInService;
use App\Services\GoCardlessBillingService;
use App\Services\FeedbackService;
use App\Services\GoCardlessClientFactory;
use App\Services\GoCardlessInstalmentScheduleService;
use App\Services\GoCardlessWebhookService;
use App\Services\MemberDeletionService;
use App\Services\MembershipBillingStateService;
use App\Services\MembershipRenewalChargeService;
use App\Services\MembershipRenewalPreferenceService;
use App\Services\MembershipService;
use App\Services\StripeMemberBillingService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Money and dates across a membership's life: switching how it renews,
 * changing plan, pausing, renewing and moving onto Direct Debit.
 */
class MembershipLifecycleBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function switching_a_till_paid_membership_to_automatic_starts_charging_after_the_paid_period(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-03-15 10:00:00');

        [, , $plan] = $this->gymMemberPlan(['price' => 30, 'billing_period' => 'monthly']);

        // Joined 1 Jan and paid at the till for Jan, Feb and March. The till
        // only moves end_date, so next_billing_date is still the one written
        // when the membership was created.
        $membership = $this->membershipOn($plan, [
            'auto_renew' => false,
            'payment_method' => 'cash',
            'start_date' => '2026-01-01',
            'end_date' => '2026-03-31',
            'next_billing_date' => '2026-02-01',
        ]);

        app(MembershipRenewalPreferenceService::class)
            ->setMode($membership, Membership::RENEWAL_MODE_AUTOMATIC, MembershipRenewalPreferenceService::SOURCE_STAFF);

        $fresh = $membership->fresh();
        $this->assertTrue((bool) $fresh->auto_renew);
        $this->assertSame('2026-04-01', $fresh->next_billing_date->toDateString());
        $this->assertFalse($fresh->isOverdue());
    }

    #[Test]
    public function switching_to_pay_at_the_gym_is_refused_when_the_direct_debit_could_not_be_stopped(): void
    {
        [, $member, $plan] = $this->gymMemberPlan();
        $membership = $this->membershipOn($plan, ['gocardless_subscription_id' => 'SB_LIVE_1'], $member);
        $this->directDebitProfile($membership);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()
            ->andThrow(new \RuntimeException('GoCardless timed out'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        try {
            app(MembershipRenewalPreferenceService::class)
                ->setMode($membership, Membership::RENEWAL_MODE_AT_GYM, MembershipRenewalPreferenceService::SOURCE_MEMBER_PORTAL);
            $this->fail('The switch should have been refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('could not stop that just now', $e->errors()['mode'][0]);
        }

        $fresh = $membership->fresh();
        $this->assertTrue((bool) $fresh->auto_renew);
        $this->assertNull($fresh->end_date);
        $this->assertSame('SB_LIVE_1', $fresh->gocardless_subscription_id);
    }

    #[Test]
    public function switching_to_pay_at_the_gym_goes_ahead_once_the_direct_debit_is_stopped(): void
    {
        [, $member, $plan] = $this->gymMemberPlan();
        $membership = $this->membershipOn($plan, ['gocardless_subscription_id' => 'SB_LIVE_1'], $member);
        $this->directDebitProfile($membership);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()
            ->andReturnUsing(function ($gym, MemberBillingProfile $profile): void {
                $profile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();
            });
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $result = app(MembershipRenewalPreferenceService::class)
            ->setMode($membership, Membership::RENEWAL_MODE_AT_GYM, MembershipRenewalPreferenceService::SOURCE_MEMBER_PORTAL);

        $this->assertSame(Membership::RENEWAL_MODE_AT_GYM, $result['mode']);
        $this->assertFalse((bool) $membership->fresh()->auto_renew);
    }

    #[Test]
    public function moving_a_yearly_member_to_a_cheaper_monthly_plan_gives_no_free_years(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        [, $member, $yearly] = $this->gymMemberPlan(['price' => 300, 'billing_period' => 'yearly']);
        $monthly = MembershipPlan::factory()->create([
            'gym_id' => $yearly->gym_id,
            'price' => 30,
            'billing_period' => 'monthly',
            'is_active' => true,
            'is_visible' => true,
        ]);

        $membership = $this->membershipOn($yearly, [
            'payment_method' => 'card',
            'price_paid' => 300,
            'start_date' => '2025-10-01',
            'last_payment_date' => '2025-10-01',
            'next_billing_date' => '2026-10-01',
        ], $member);

        app(MembershipService::class)->changePlan($membership, $monthly, true);

        $fresh = $membership->fresh();
        $this->assertSame($monthly->id, (int) $fresh->membership_plan_id);
        // £164 of unused yearly time buys about five months at £30 a month,
        // less than the 200 days already paid for: nothing is added.
        $this->assertSame('2026-10-01', $fresh->next_billing_date->toDateString());
    }

    #[Test]
    public function moving_to_a_cheaper_plan_on_the_same_cycle_still_turns_the_credit_into_days(): void
    {
        Carbon::setTestNow('2026-04-16 10:00:00');
        [, $member, $dear] = $this->gymMemberPlan(['price' => 40, 'billing_period' => 'monthly']);
        $cheap = MembershipPlan::factory()->create([
            'gym_id' => $dear->gym_id,
            'price' => 20,
            'billing_period' => 'monthly',
            'is_active' => true,
            'is_visible' => true,
        ]);

        $membership = $this->membershipOn($dear, [
            'payment_method' => 'card',
            'price_paid' => 40,
            'start_date' => '2026-03-01',
            'last_payment_date' => '2026-04-01',
            'next_billing_date' => '2026-05-01',
        ], $member);

        app(MembershipService::class)->changePlan($membership, $cheap, true);

        // Half a £40 month left is £20, a whole month on the £20 plan: about
        // two more weeks on top of the fortnight already paid for.
        $next = $membership->fresh()->next_billing_date;
        $this->assertTrue($next->between(Carbon::parse('2026-05-14'), Carbon::parse('2026-05-18')), $next->toDateString());
    }

    #[Test]
    public function a_member_who_paid_late_gets_days_only_for_what_is_left_of_the_period(): void
    {
        Carbon::setTestNow('2026-03-26 10:00:00');
        [, $member, $dear] = $this->gymMemberPlan(['price' => 60, 'billing_period' => 'monthly']);
        $cheap = MembershipPlan::factory()->create([
            'gym_id' => $dear->gym_id, 'price' => 20, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);

        // Due on the 1st, the card failed, and staff recorded the missed
        // payment on the 25th.
        $membership = $this->membershipOn($dear, [
            'payment_method' => 'card',
            'price_paid' => 60,
            'start_date' => '2026-01-01',
            'last_payment_date' => '2026-03-25 10:00:00',
            'next_billing_date' => '2026-04-01',
        ], $member);

        app(MembershipService::class)->changePlan($membership, $cheap, true);

        // Under six days of a £60 month are left, about £11: sixteen days at
        // £20 a month, ten more than the member already has.
        $next = $membership->fresh()->next_billing_date;
        $this->assertTrue($next->between(Carbon::parse('2026-04-09'), Carbon::parse('2026-04-13')), $next->toDateString());
    }

    #[Test]
    public function moving_a_member_up_and_back_down_before_they_pay_again_adds_no_days(): void
    {
        Carbon::setTestNow('2026-03-21 10:00:00');
        [, $member, $cheap] = $this->gymMemberPlan(['price' => 20, 'billing_period' => 'monthly']);
        $dear = MembershipPlan::factory()->create([
            'gym_id' => $cheap->gym_id, 'price' => 60, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);

        $membership = $this->membershipOn($cheap, [
            'payment_method' => 'card',
            'price_paid' => 20,
            'start_date' => '2026-02-01',
            'last_payment_date' => '2026-03-01',
            'next_billing_date' => '2026-04-01',
        ], $member);

        // Moving up is not charged for, so the member has still only paid £20.
        app(MembershipService::class)->changePlan($membership, $dear, true);
        $this->assertSame('2026-04-01', $membership->fresh()->next_billing_date->toDateString());

        Carbon::setTestNow('2026-03-21 10:05:00');
        app(MembershipService::class)->changePlan($membership->fresh(), $cheap, true);

        $fresh = $membership->fresh();
        $this->assertSame($cheap->id, (int) $fresh->membership_plan_id);
        $this->assertSame('2026-04-01', $fresh->next_billing_date->toDateString());
    }

    #[Test]
    public function a_member_who_has_paid_the_dearer_price_still_gets_days_for_moving_down(): void
    {
        Carbon::setTestNow('2026-03-21 10:00:00');
        [$gym, $member, $cheap] = $this->gymMemberPlan(['price' => 20, 'billing_period' => 'monthly']);
        $dear = MembershipPlan::factory()->create([
            'gym_id' => $gym->id, 'price' => 60, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);

        $membership = $this->membershipOn($cheap, [
            'payment_method' => 'card',
            'price_paid' => 20,
            'start_date' => '2026-03-01',
            'last_payment_date' => '2026-03-01',
            'next_billing_date' => '2026-04-01',
        ], $member);

        app(MembershipService::class)->changePlan($membership, $dear, true);

        // The nightly run takes £60 for April.
        Carbon::setTestNow('2026-04-01 02:00:00');
        Payment::query()->create([
            'gym_id' => $gym->id,
            'membership_id' => $membership->id,
            'user_id' => $member->id,
            'payment_method' => 'card',
            'amount' => 60,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'is_recurring' => true,
        ]);
        $membership->fresh()->update(['next_billing_date' => '2026-05-01', 'last_billing_date' => '2026-04-01']);

        Carbon::setTestNow('2026-04-16 10:00:00');
        app(MembershipService::class)->changePlan($membership->fresh(), $cheap, true);

        $this->assertTrue($membership->fresh()->next_billing_date->gt(Carbon::parse('2026-05-01')));
    }

    #[Test]
    public function renewing_a_lapsed_membership_clears_the_date_it_expired(): void
    {
        Carbon::setTestNow('2026-09-20 10:00:00');
        [, $member, $plan] = $this->gymMemberPlan(['price' => 30, 'billing_period' => 'monthly']);

        $membership = $this->membershipOn($plan, [
            'status' => Membership::STATUS_EXPIRED,
            'expired_at' => '2026-09-01 02:00:00',
            'auto_renew' => false,
            'payment_method' => 'cash',
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
            'next_billing_date' => null,
        ], $member);

        $renewed = app(MembershipService::class)->renewMembership($membership);

        $this->assertSame(Membership::STATUS_ACTIVE, $renewed->status);
        // The reports count a membership as active on a date only when it has
        // no expiry date or one after it.
        $this->assertNull($renewed->expired_at);
    }

    #[Test]
    public function changing_the_price_of_a_direct_debit_member_stops_the_old_subscription(): void
    {
        [, $member, $dear] = $this->gymMemberPlan(['price' => 40]);
        $cheap = MembershipPlan::factory()->create([
            'gym_id' => $dear->gym_id, 'price' => 25, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);
        $membership = $this->membershipOn($dear, ['gocardless_subscription_id' => 'SB_LIVE_1'], $member);
        $profile = $this->directDebitProfile($membership);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()
            ->andReturnUsing(function ($gym, MemberBillingProfile $profile): void {
                $profile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();
            });
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        app(MembershipService::class)->changePlan($membership, $cheap, true);

        $this->assertSame($cheap->id, (int) $membership->fresh()->membership_plan_id);
        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
        // The mandate stays, so the nightly run charges the new price.
        $this->assertSame('MD_LIFE_1', $profile->fresh()->provider_mandate_id);
    }

    #[Test]
    public function a_plan_change_is_refused_when_the_old_subscription_cannot_be_stopped(): void
    {
        [, $member, $dear] = $this->gymMemberPlan(['price' => 40]);
        $cheap = MembershipPlan::factory()->create([
            'gym_id' => $dear->gym_id, 'price' => 25, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);
        $membership = $this->membershipOn($dear, ['gocardless_subscription_id' => 'SB_LIVE_1'], $member);
        $this->directDebitProfile($membership);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()->andThrow(new \RuntimeException('down'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        try {
            app(MembershipService::class)->changePlan($membership, $cheap, true);
            $this->fail('The plan change should have been refused.');
        } catch (MembershipException $e) {
            $this->assertStringContainsString('could not stop', $e->getMessage());
        }

        $this->assertSame($dear->id, (int) $membership->fresh()->membership_plan_id);
        $this->assertSame('SB_LIVE_1', $membership->fresh()->gocardless_subscription_id);
    }

    #[Test]
    public function a_plan_change_that_keeps_the_same_price_and_cycle_leaves_the_subscription_alone(): void
    {
        [, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $twin = MembershipPlan::factory()->create([
            'gym_id' => $plan->gym_id, 'price' => 40, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);
        $membership = $this->membershipOn($plan, [], $member);
        $this->directDebitProfile($membership);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldNotReceive('cancelSubscriptionForProfile');
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        app(MembershipService::class)->changePlan($membership, $twin, true);

        $this->assertSame($twin->id, (int) $membership->fresh()->membership_plan_id);
    }

    #[Test]
    public function a_plan_change_scheduled_for_the_next_period_is_made_by_the_nightly_run(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-03-15 10:00:00');
        [, $member, $dear] = $this->gymMemberPlan(['price' => 40]);
        $cheap = MembershipPlan::factory()->create([
            'gym_id' => $dear->gym_id, 'price' => 25, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);
        $membership = $this->membershipOn($dear, [
            'payment_method' => 'card',
            'start_date' => '2026-02-01',
            'next_billing_date' => '2026-04-01',
        ], $member);

        app(MembershipService::class)->changePlan($membership, $cheap, false);

        $fresh = $membership->fresh();
        $this->assertSame($dear->id, (int) $fresh->membership_plan_id);
        $this->assertSame($cheap->id, (int) $fresh->pending_plan_id);
        $this->assertSame('2026-04-01', $fresh->plan_change_effective_date->toDateString());

        // The day before: nothing yet.
        Carbon::setTestNow('2026-03-31 02:00:00');
        (new ProcessBilling)->handle();
        $this->assertSame($dear->id, (int) $membership->fresh()->membership_plan_id);

        // The due date: the new plan, at its price, before anything is charged.
        Carbon::setTestNow('2026-04-01 02:00:00');
        (new ProcessBilling)->handle();

        $fresh = $membership->fresh();
        $this->assertSame($cheap->id, (int) $fresh->membership_plan_id);
        $this->assertSame(25.0, (float) $fresh->price_paid);
        $this->assertNull($fresh->pending_plan_id);
        $this->assertNull($fresh->plan_change_effective_date);
    }

    #[Test]
    public function a_scheduled_change_for_a_pay_at_the_gym_member_waits_for_the_end_of_the_paid_period(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        [, $member, $dear] = $this->gymMemberPlan(['price' => 40]);
        $cheap = MembershipPlan::factory()->create([
            'gym_id' => $dear->gym_id, 'price' => 25, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);
        $membership = $this->membershipOn($dear, [
            'auto_renew' => false,
            'payment_method' => 'cash',
            'end_date' => '2026-04-30',
            'next_billing_date' => '2026-02-01',
        ], $member);

        app(MembershipService::class)->changePlan($membership, $cheap, false);

        $this->assertSame('2026-05-01', $membership->fresh()->plan_change_effective_date->toDateString());
    }

    #[Test]
    public function staff_pay_and_renew_by_direct_debit_extends_a_lapsed_fixed_term(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40, 'auto_renew' => false]);
        $this->connectGoCardless($gym);

        $membership = $this->membershipOn($plan, [
            'auto_renew' => false,
            'start_date' => '2026-02-05',
            'end_date' => '2026-03-05',
            'next_billing_date' => '2026-03-05',
        ], $member);
        $this->assertTrue($membership->isExpired());

        $service = app(GoCardlessBillingService::class);
        $intent = $service->startMemberRenewal($membership, 'flexfitness.gyms.software', ['surface' => 'staff_portal']);
        $this->assertSame('renewal_payment_and_mandate', $intent->flow_type);

        $service->completeBillingIntent($intent, $this->providerData(['provider_payment_id' => 'PM_RENEW_1']));

        $fresh = $membership->fresh();
        $this->assertSame('2026-04-15', $fresh->end_date->toDateString());
        $this->assertFalse($fresh->isExpired());
        $this->assertTrue($fresh->canAccessNow());
        $this->assertCount(0, $factory->calls['subscriptions.create'] ?? []);
    }

    #[Test]
    public function paying_to_renew_a_lapsed_rolling_membership_by_direct_debit_lets_the_member_back_in(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);

        // A Direct Debit member whose subscription ended, never asked how
        // they want to renew, and whose end date has now passed.
        $membership = $this->membershipOn($plan, [
            'auto_renew' => false,
            'end_date' => '2026-03-01',
            'next_billing_date' => null,
            'renewal_preference_source' => null,
        ], $member);
        $this->directDebitProfile($membership, ['subscription_status' => 'cancelled', 'next_billing_date' => null]);

        $service = app(GoCardlessBillingService::class);
        $intent = $service->startMemberRenewal($membership, 'flexfitness.gyms.software', ['surface' => 'staff_portal']);
        $service->completeBillingIntent($intent, $this->providerData(['provider_payment_id' => 'PM_RENEW_2']));

        $fresh = $membership->fresh();
        $this->assertNull($fresh->end_date);
        $this->assertTrue((bool) $fresh->auto_renew);
        $this->assertTrue($fresh->next_billing_date->isFuture());
        $this->assertFalse($fresh->isExpired());
        $this->assertFalse($fresh->isOverdue());
        // The old subscription had been cancelled, so a new one collects the plan.
        $this->assertCount(1, $factory->calls['subscriptions.create'] ?? []);
    }

    #[Test]
    public function a_direct_debit_member_is_let_in_and_billed_from_the_moved_date_after_a_pause_that_skipped_a_charge(): void
    {
        Carbon::setTestNow('2026-03-01 09:00:00');
        $factory = $this->fakeGoCardless();
        $factory->nextPossibleChargeDate = '2026-03-26';
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        // Due on the 12th; paused 1 to 21 March, so the 12 March charge
        // falls inside the pause.
        $membership = $this->membershipOn($plan, [
            'start_date' => '2026-02-12',
            'next_billing_date' => '2026-03-12',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
            'gocardless_subscription_id' => 'SB_LIVE_1',
        ], $member);
        $profile = $this->directDebitProfile($membership);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-03-21'), 'Injury');

        // Stopped for the pause, not paused at GoCardless: a resumed
        // subscription carries on from its old dates.
        $this->assertSame(['SB_LIVE_1'], $factory->calls['subscriptions.cancel'] ?? []);
        $this->assertArrayNotHasKey('subscriptions.pause', $factory->calls);
        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
        $this->assertSame('paused', $membership->fresh()->status);

        Carbon::setTestNow('2026-03-21 09:00:00');
        app(MembershipService::class)->resumeMembership($membership->fresh());

        // Twenty paused days move the 12 March due date to 1 April, and the
        // new subscription collects on that date, not on 12 April.
        $params = $factory->calls['subscriptions.create'][0]['params'];
        $this->assertSame('2026-04-01', $params['start_date']);
        $this->assertSame('MD_LIFE_1', $params['links']['mandate']);
        $this->assertSame('SB_NEW_1', $profile->fresh()->provider_subscription_id);
        $this->assertSame('2026-04-01', $profile->fresh()->next_billing_date->toDateString());

        $fresh = $membership->fresh();
        $this->assertSame('2026-04-01', $fresh->next_billing_date->toDateString());
        $this->assertSame('SB_NEW_1', $fresh->gocardless_subscription_id);

        // The day after the resume, and the day before the collection.
        Carbon::setTestNow('2026-03-22 09:00:00');
        $this->assertTrue($membership->fresh()->canAccessNow());
        Carbon::setTestNow('2026-03-31 09:00:00');
        $this->assertTrue($membership->fresh()->canAccessNow());
    }

    #[Test]
    public function a_pause_with_no_charge_inside_it_gives_the_paused_days_back(): void
    {
        Carbon::setTestNow('2026-03-01 09:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'next_billing_date' => '2026-03-25',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $member);
        $this->directDebitProfile($membership);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-03-11'), 'Holiday');
        Carbon::setTestNow('2026-03-11 09:00:00');
        app(MembershipService::class)->resumeMembership($membership->fresh());

        $this->assertSame('2026-04-04', $factory->calls['subscriptions.create'][0]['params']['start_date']);
        $this->assertSame('2026-04-04', $membership->fresh()->next_billing_date->toDateString());
    }

    #[Test]
    public function a_contract_restarted_after_a_pause_keeps_the_price_it_was_signed_at(): void
    {
        Carbon::setTestNow('2026-03-01 09:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan([
            'price' => 40,
            'commitment_type' => MembershipPlan::COMMITMENT_CONTRACT,
            'minimum_contract_months' => 12,
        ]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'start_date' => '2026-01-25',
            'contract_ends_at' => '2027-01-25',
            'next_billing_date' => '2026-03-25',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $member);
        $this->directDebitProfile($membership);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-03-11'), 'Holiday');

        // The owner raises the plan's price while the member is away. The new
        // Direct Debit is set up at the price the contract was signed at, the
        // same as the nightly run would take.
        $plan->update(['price' => 45]);

        Carbon::setTestNow('2026-03-11 09:00:00');
        app(MembershipService::class)->resumeMembership($membership->fresh());

        $this->assertSame(4000, (int) $factory->calls['subscriptions.create'][0]['params']['amount']);
    }

    #[Test]
    public function a_resumed_member_due_before_gocardless_can_collect_is_not_shown_as_overdue(): void
    {
        Carbon::setTestNow('2026-03-01 09:00:00');
        $factory = $this->fakeGoCardless();
        $factory->nextPossibleChargeDate = '2026-03-26';
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'next_billing_date' => '2026-03-02',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $member);
        $this->directDebitProfile($membership);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-03-21'), 'Injury');
        Carbon::setTestNow('2026-03-21 09:00:00');
        app(MembershipService::class)->resumeMembership($membership->fresh());

        // Due 22 March after the pause, but the mandate cannot be charged
        // before 26 March.
        $this->assertSame('2026-03-26', $factory->calls['subscriptions.create'][0]['params']['start_date']);
        $this->assertSame('2026-03-26', $membership->fresh()->next_billing_date->toDateString());

        Carbon::setTestNow('2026-03-24 09:00:00');
        $this->assertFalse($membership->fresh()->isOverdue());
        $this->assertTrue($membership->fresh()->canAccessNow());
    }

    #[Test]
    public function a_contract_member_on_direct_debit_can_be_paused_and_their_remaining_collections_carry_on_after(): void
    {
        Carbon::setTestNow('2026-03-01 09:00:00');
        $factory = $this->fakeGoCardless();
        $factory->nextPossibleChargeDate = '2026-03-19';
        [$gym, $member, $plan] = $this->gymMemberPlan([
            'price' => 35,
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
            'contract_end_behaviour' => 'end',
        ]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'start_date' => '2026-01-10',
            'contract_ends_at' => '2027-01-10',
            'next_billing_date' => '2026-03-10',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $member);
        $this->directDebitProfile($membership);

        // GoCardless refuses to pause a subscription with a fixed number of
        // collections unless told for how long. Nothing is paused there now.
        $factory->failures['subscriptions.pause'] = 'pause_cycles must be provided for subscriptions with a count';

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-03-15'), 'Injury');

        $this->assertSame('paused', $membership->fresh()->status);
        $this->assertSame(['SB_LIVE_1'], $factory->calls['subscriptions.cancel'] ?? []);

        Carbon::setTestNow('2026-03-15 09:00:00');
        app(MembershipService::class)->resumeMembership($membership->fresh());

        $fresh = $membership->fresh();
        $this->assertSame('2027-01-24', $fresh->contract_ends_at->toDateString());
        $params = $factory->calls['subscriptions.create'][0]['params'];
        $this->assertSame('2026-03-24', $params['start_date']);
        // 24 March 2026 to 24 December 2026: ten collections before the
        // contract ends on 24 January 2027.
        $this->assertSame('10', $params['count']);
    }

    #[Test]
    public function a_contract_back_from_a_pause_with_no_collection_left_gets_no_new_subscription(): void
    {
        Carbon::setTestNow('2027-01-01 09:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan([
            'price' => 35,
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
            'contract_end_behaviour' => 'end',
        ]);
        $this->connectGoCardless($gym);

        // December's collection was the last one the contract owes.
        $membership = $this->membershipOn($plan, [
            'start_date' => '2026-01-15',
            'billing_day' => 15,
            'contract_ends_at' => '2027-01-15',
            'next_billing_date' => '2027-01-15',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $member);
        $this->directDebitProfile($membership);
        $factory->failures['subscriptions.pause'] = 'pause_cycles must be provided for subscriptions with a count';

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2027-01-06'), 'Holiday');
        Carbon::setTestNow('2027-01-06 09:00:00');
        app(MembershipService::class)->resumeMembership($membership->fresh());

        // Both dates move on by the pause, to 20 Jan. GoCardless needs a
        // count of at least one, so a new subscription would collect on the
        // day the contract ends, after the member is let go.
        $fresh = $membership->fresh();
        $this->assertSame('2027-01-20', $fresh->contract_ends_at->toDateString());
        $this->assertSame('2027-01-20', $fresh->next_billing_date->toDateString());
        $this->assertArrayNotHasKey('subscriptions.create', $factory->calls);

        $profile = MemberBillingProfile::query()->where('user_id', $member->id)->where('provider', 'gocardless')->sole();
        $this->assertArrayNotHasKey(MembershipService::SUBSCRIPTION_RESTART_PENDING, $profile->metadata ?? []);
    }

    #[Test]
    public function a_pause_is_refused_when_gocardless_will_not_stop_the_subscription(): void
    {
        $factory = $this->fakeGoCardless();
        $factory->failures['subscriptions.cancel'] = 'GoCardless is unavailable';
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, ['pause_days_allowed' => 30, 'pause_days_used' => 0], $member);
        $this->directDebitProfile($membership);

        try {
            app(MembershipService::class)->pauseMembership($membership, now()->addDays(10), 'Holiday');
            $this->fail('The pause should have been refused.');
        } catch (MembershipException $e) {
            $this->assertStringContainsString('has not been paused', $e->getMessage());
        }

        $this->assertSame('active', $membership->fresh()->status);
    }

    #[Test]
    public function a_direct_debit_member_cannot_buy_a_second_plan_in_the_portal(): void
    {
        $this->fakeGoCardless();
        [$gym, $member, $planA] = $this->gymMemberPlan(['price' => 40]);
        $planB = MembershipPlan::factory()->create([
            'gym_id' => $gym->id, 'price' => 25, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($planA, [], $member);
        $this->directDebitProfile($membership);

        try {
            app(GoCardlessBillingService::class)->startMemberPortalPlanPurchase($gym, $member, $planB, 'flexfitness.gyms.software');
            $this->fail('The purchase should have been refused.');
        } catch (MembershipException $e) {
            $this->assertStringContainsString('ask at reception', $e->getMessage());
        }

        $this->assertSame(0, BillingIntent::query()->where('user_id', $member->id)->count());
    }

    #[Test]
    public function the_member_portal_explains_why_a_second_direct_debit_plan_was_refused(): void
    {
        config([
            'cluster.node_role' => 'client',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.url' => 'https://gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
        $this->fakeGoCardless();
        [$gym, $member, $planA] = $this->gymMemberPlan(['price' => 40]);
        $gym->forceFill(['subdomain' => 'flexfitness'])->save();
        $member->forceFill(['approved_at' => now()])->save();
        $planB = MembershipPlan::factory()->create([
            'gym_id' => $gym->id, 'price' => 25, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($planA, [], $member);
        $this->directDebitProfile($membership);

        $this->actingAs($member)
            ->post('https://flexfitness.gyms.software/member/billing/setup', ['plan_id' => $planB->id])
            ->assertRedirect()
            ->assertSessionHasErrors('billing');

        $this->assertSame(0, BillingIntent::query()->where('user_id', $member->id)->count());
    }

    #[Test]
    public function a_member_coming_back_to_direct_debit_gets_a_new_subscription_for_their_plan(): void
    {
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'auto_renew' => false,
            'payment_method' => 'cash',
            'end_date' => now()->addDays(20)->toDateString(),
            'next_billing_date' => null,
        ], $member);
        $profile = $this->directDebitProfile($membership, ['provider_subscription_id' => 'SB_OLD', 'subscription_status' => 'cancelled']);

        $service = app(GoCardlessBillingService::class);
        $intent = $service->startMemberSwitchToDirectDebit($membership, 'flexfitness.gyms.software');
        $service->completeBillingIntent($intent, $this->providerData());

        $this->assertCount(1, $factory->calls['subscriptions.create'] ?? []);
        $this->assertSame('SB_NEW_1', $profile->fresh()->provider_subscription_id);
    }

    #[Test]
    public function a_paid_up_member_moving_onto_direct_debit_is_first_collected_on_their_due_date(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);

        // Paid at the gym up to 4 April; next_billing_date is the stale one
        // from when the membership was created.
        $membership = $this->membershipOn($plan, [
            'auto_renew' => false,
            'payment_method' => 'cash',
            'end_date' => '2026-04-04',
            'next_billing_date' => '2026-02-01',
        ], $member);

        $service = app(GoCardlessBillingService::class);
        $intent = $service->startMemberSwitchToDirectDebit($membership, 'flexfitness.gyms.software');
        $this->assertSame('mandate_only', $intent->flow_type);
        $this->assertStringContainsString('from 2026-04-05', (string) data_get($factory->calls['billing_requests.create'][0], 'params.mandate_request.description'));

        $service->completeBillingIntent($intent, $this->providerData());

        $params = $factory->calls['subscriptions.create'][0]['params'];
        $this->assertSame('2026-04-05', $params['start_date']);
        $this->assertSame('5', $params['day_of_month']);
        $this->assertSame('2026-04-05', $membership->fresh()->next_billing_date->toDateString());

        // The Direct Debit renews it from here. Keeping the paid-up-to date
        // as an end date turned the member away from 5 April while
        // GoCardless went on collecting.
        $this->assertTrue($membership->fresh()->auto_renew);
        $this->assertNull($membership->fresh()->end_date);

        Carbon::setTestNow('2026-04-05 10:00:00');
        $this->assertFalse($membership->fresh()->isExpired());
        $this->assertTrue($membership->fresh()->canAccessNow());
    }

    #[Test]
    public function a_membership_cancelled_for_its_end_date_keeps_that_date_when_moved_onto_direct_debit(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);

        $membership = $this->membershipOn($plan, [
            'auto_renew' => false,
            'payment_method' => 'cash',
            'end_date' => '2026-04-04',
            'next_billing_date' => null,
        ], $member);
        $membership->forceFill([
            'cancellation_requested_at' => now()->subDay(),
            'cancelled_at' => '2026-04-04 00:00:00',
        ])->save();

        $service = app(GoCardlessBillingService::class);
        $intent = $service->startMemberSwitchToDirectDebit($membership, 'flexfitness.gyms.software');
        $service->completeBillingIntent($intent, $this->providerData());

        $this->assertSame('2026-04-04', $membership->fresh()->end_date->toDateString());
    }

    #[Test]
    public function a_euro_gyms_member_is_asked_for_a_euro_direct_debit_not_a_pounds_one(): void
    {
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40, 'currency' => 'EUR']);
        $this->connectGoCardless($gym);

        // Sold at the desk before memberships were saved in the plan's
        // currency: the row still says GBP.
        $membership = $this->membershipOn($plan, [
            'auto_renew' => false,
            'payment_method' => 'cash',
            'end_date' => now()->addDays(20)->toDateString(),
            'next_billing_date' => null,
            'currency' => 'GBP',
        ], $member);

        $service = app(GoCardlessBillingService::class);
        $switch = $service->startMemberSwitchToDirectDebit($membership, 'flexfitness.gyms.software');

        $this->assertSame('EUR', $switch->currency);
        $mandateRequest = data_get($factory->calls['billing_requests.create'][0], 'params.mandate_request');
        $this->assertSame('EUR', $mandateRequest['currency']);
        $this->assertSame('sepa_core', $mandateRequest['scheme']);

        // Staff Pay & Renew goes through the same place.
        $renewal = $service->startMemberRenewal($membership, 'flexfitness.gyms.software', ['surface' => 'staff_portal']);

        $this->assertSame('EUR', $renewal->currency);
        $this->assertSame('EUR', data_get($factory->calls['billing_requests.create'][1], 'params.payment_request.currency'));
        $this->assertSame('EUR', data_get($factory->calls['billing_requests.create'][1], 'params.mandate_request.currency'));
    }

    #[Test]
    public function a_membership_sold_at_the_desk_is_saved_in_its_plans_currency(): void
    {
        Event::fake([MembershipCreated::class]);
        [, $member, $plan] = $this->gymMemberPlan(['price' => 40, 'currency' => 'EUR']);

        $membership = app(MembershipService::class)->createMembership($member, $plan, [
            'payment_method' => 'cash',
            'activate_without_payment' => true,
        ]);

        $this->assertSame('EUR', $membership->fresh()->currency);
    }

    #[Test]
    public function staff_are_told_when_a_direct_debit_renewal_cannot_be_started(): void
    {
        $factory = $this->fakeGoCardless();
        $factory->failures['billing_requests.create'] = 'GoCardless is unavailable';
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $package = GymPackage::query()->create([
            'code' => 'lifecycle-'.uniqid(),
            'name' => 'Lifecycle package',
            'description' => 'Lifecycle package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);
        $gym->forceFill(['gym_package_id' => $package->id, 'subscription_status' => 'active', 'trial_ends_at' => null])->save();
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'auto_renew' => false,
            'end_date' => now()->subDays(3)->toDateString(),
            'next_billing_date' => null,
        ], $member);
        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);

        $this->actingAs($owner)
            ->postJson(route('memberships.renew', ['membership' => $membership->id]))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Unable to start the GoCardless renewal flow right now.');

        $this->assertSame(0, BillingIntent::query()->where('user_id', $member->id)->count());
    }

    #[Test]
    public function a_member_is_told_when_their_direct_debit_setup_cannot_be_started(): void
    {
        config([
            'cluster.node_role' => 'client',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.url' => 'https://gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
        $factory = $this->fakeGoCardless();
        $factory->failures['billing_requests.create'] = 'GoCardless is unavailable';
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $gym->forceFill(['subdomain' => 'flexfitness'])->save();
        $member->forceFill(['approved_at' => now()])->save();
        $this->connectGoCardless($gym);
        $this->membershipOn($plan, [
            'auto_renew' => false,
            'payment_method' => 'cash',
            'end_date' => now()->addDays(20)->toDateString(),
            'next_billing_date' => null,
        ], $member);

        $this->actingAs($member)
            ->post('https://flexfitness.gyms.software/member/billing/setup')
            ->assertRedirect()
            ->assertSessionHasErrors(['billing' => 'We could not start your Direct Debit setup right now.']);

        $this->assertSame(1, $factory->attempted['billing_requests.create'] ?? 0);
    }

    #[Test]
    public function a_contract_in_its_last_days_gets_no_subscription_that_would_collect_after_it_ends(): void
    {
        Carbon::setTestNow('2027-01-15 10:00:00');
        $factory = $this->fakeGoCardless();
        $factory->nextPossibleChargeDate = '2027-01-20';
        [$gym, $member, $plan] = $this->gymMemberPlan([
            'price' => 35,
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
            'contract_end_behaviour' => 'end',
        ]);
        $this->connectGoCardless($gym);

        // Joined on the 30th and moved to the 28th in February. The 28 Jan
        // due date stands for 30 Jan: the day the contract ends.
        $membership = $this->membershipOn($plan, [
            'payment_method' => 'card',
            'start_date' => '2026-01-30',
            'billing_day' => 30,
            'contract_ends_at' => '2027-01-30',
            'next_billing_date' => '2027-01-28',
        ], $member);

        $service = app(GoCardlessBillingService::class);
        $intent = $service->startMemberSwitchToDirectDebit($membership, 'flexfitness.gyms.software');
        $service->completeBillingIntent($intent, $this->providerData());

        // GoCardless needs a count of at least one, so asking for none meant
        // a collection for a month after the contract.
        $this->assertArrayNotHasKey('subscriptions.create', $factory->calls);
        $fresh = $membership->fresh();
        $this->assertSame('direct_debit', $fresh->payment_method);
        $this->assertSame('2027-01-28', $fresh->next_billing_date->toDateString());
    }

    #[Test]
    public function a_yearly_member_paid_for_months_ahead_is_not_given_the_rest_of_a_year_free(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 300, 'billing_period' => 'yearly']);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'payment_method' => 'card',
            'next_billing_date' => '2026-06-01',
        ], $member);

        $service = app(GoCardlessBillingService::class);
        $intent = $service->startMemberSwitchToDirectDebit($membership, 'flexfitness.gyms.software');
        $service->completeBillingIntent($intent, $this->providerData());

        $this->assertSame('2026-06-01', $factory->calls['subscriptions.create'][0]['params']['start_date']);
    }

    #[Test]
    public function a_due_date_only_days_away_moves_to_the_first_date_gocardless_can_collect(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, ['payment_method' => 'card', 'next_billing_date' => '2026-03-18'], $member);

        $service = app(GoCardlessBillingService::class);
        $intent = $service->startMemberSwitchToDirectDebit($membership, 'flexfitness.gyms.software');
        $service->completeBillingIntent($intent, $this->providerData());

        $this->assertSame('2026-03-25', $factory->calls['subscriptions.create'][0]['params']['start_date']);
    }

    #[Test]
    public function completing_a_checkout_keeps_the_members_instalment_plans_and_outbound_payments(): void
    {
        $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, ['payment_method' => 'card'], $member);
        $profile = $this->directDebitProfile($membership, [
            'provider_subscription_id' => null,
            'subscription_status' => null,
            'metadata' => [
                'instalment_schedules' => ['IS_1' => ['id' => 'IS_1', 'status' => 'active']],
                'outbound_payments' => ['OUT_1' => ['id' => 'OUT_1', 'status' => 'pending_approval']],
            ],
        ]);

        $service = app(GoCardlessBillingService::class);
        $intent = $service->startMemberSwitchToDirectDebit($membership, 'flexfitness.gyms.software');
        $service->completeBillingIntent($intent, $this->providerData());

        $metadata = $profile->fresh()->metadata;
        $this->assertSame('active', $metadata['instalment_schedules']['IS_1']['status'] ?? null);
        $this->assertSame('pending_approval', $metadata['outbound_payments']['OUT_1']['status'] ?? null);
        $this->assertSame($intent->uuid, $metadata['last_intent_uuid'] ?? null);
    }

    #[Test]
    public function an_instalment_plan_on_a_mandate_in_another_currency_than_the_gyms_is_refused(): void
    {
        // Staff type the total in the gym's currency. Sending those numbers
        // on a pounds mandate at a euro gym would collect £40 x3, not €40 x3.
        $factory = $this->fakeGoCardless();
        $factory->mandateScheme = 'bacs';
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $gym->forceFill(['currency' => 'EUR'])->save();
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [], $member);
        $profile = $this->directDebitProfile($membership);
        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);

        try {
            app(GoCardlessInstalmentScheduleService::class)->create(
                $profile, 'Annual in 3 parts', 120.0, 3, 'monthly', 1, Carbon::today()->addDays(10), $owner,
            );
            $this->fail('A plan on a GBP mandate at a EUR gym was set up.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString("Direct Debit is in GBP, but your gym's currency is EUR", $exception->getMessage());
        }

        $this->assertArrayNotHasKey('instalment_schedules.create', $factory->calls);
        $this->assertArrayNotHasKey('instalment_schedules', (array) $profile->fresh()->metadata);
    }

    #[Test]
    public function an_instalment_plan_on_a_mandate_in_the_gyms_currency_is_set_up_in_that_currency(): void
    {
        $factory = $this->fakeGoCardless();
        $factory->mandateScheme = 'bacs';
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $gym->forceFill(['currency' => 'GBP'])->save();
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [], $member);
        $profile = $this->directDebitProfile($membership);
        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);

        $entry = app(GoCardlessInstalmentScheduleService::class)->create(
            $profile, 'Annual in 3 parts', 120.0, 3, 'monthly', 1, Carbon::today()->addDays(10), $owner,
        );

        $params = $factory->calls['instalment_schedules.create'][0]['params'];
        $this->assertSame('GBP', $params['currency']);
        $this->assertSame(12000, $params['total_amount']);
        $this->assertSame('GBP', $entry['currency']);
    }

    #[Test]
    public function staff_are_alerted_when_a_membership_is_about_to_expire(): void
    {
        Event::fake([MembershipExpiring::class]);
        Notification::fake();
        [, $member, $plan] = $this->gymMemberPlan(['price' => 30]);
        $membership = $this->membershipOn($plan, [
            'auto_renew' => false,
            'payment_method' => 'cash',
            'end_date' => now()->addDays(5)->toDateString(),
            'next_billing_date' => null,
        ], $member);

        $this->artisan('memberships:send-expiry-reminders', ['--days' => 7])->assertSuccessful();
        Event::assertDispatched(MembershipExpiring::class, fn (MembershipExpiring $event): bool => $event->membership->is($membership));

        // Once per end date, not every morning.
        $this->artisan('memberships:send-expiry-reminders', ['--days' => 7])->assertSuccessful();
        Event::assertDispatchedTimes(MembershipExpiring::class, 1);
    }

    #[Test]
    public function staff_are_alerted_when_feedback_comes_in(): void
    {
        Event::fake([FeedbackReceived::class]);
        [$gym, $member] = $this->gymMemberPlan();

        $feedback = app(FeedbackService::class)->submit($gym->id, $member->id, 'facilities', 2, 'The showers are cold');

        Event::assertDispatched(FeedbackReceived::class, fn (FeedbackReceived $event): bool => $event->feedback->is($feedback));
    }

    #[Test]
    public function a_scheduled_change_survives_a_night_when_the_direct_debit_cannot_be_stopped(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-03-15 10:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $dear] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $cheap = MembershipPlan::factory()->create([
            'gym_id' => $gym->id, 'price' => 25, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);
        $membership = $this->membershipOn($dear, [
            'start_date' => '2026-02-01',
            'last_payment_date' => '2026-03-01',
            'next_billing_date' => '2026-04-01',
            'gocardless_subscription_id' => 'SB_LIVE_1',
        ], $member);
        $profile = $this->directDebitProfile($membership);

        app(MembershipService::class)->changePlan($membership, $cheap, false);
        $this->assertSame('2026-04-01', $membership->fresh()->plan_change_effective_date->toDateString());

        // More than a week out: nothing yet.
        Carbon::setTestNow('2026-03-24 02:00:00');
        (new ProcessBilling)->handle();
        $this->assertSame($cheap->id, (int) $membership->fresh()->pending_plan_id);
        $this->assertArrayNotHasKey('subscriptions.cancel', $factory->calls);

        // A week before the due date, before GoCardless sends the old price
        // to the bank. GoCardless is down tonight.
        $factory->failures['subscriptions.cancel'] = 'GoCardless is unavailable';
        Carbon::setTestNow('2026-03-25 02:00:00');
        (new ProcessBilling)->handle();

        $fresh = $membership->fresh();
        $this->assertSame($dear->id, (int) $fresh->membership_plan_id);
        $this->assertSame($cheap->id, (int) $fresh->pending_plan_id);
        $this->assertSame('2026-04-01', $fresh->plan_change_effective_date->toDateString());
        $this->assertSame('active', $profile->fresh()->subscription_status);

        // Back the next night: the change is made.
        unset($factory->failures['subscriptions.cancel']);
        Carbon::setTestNow('2026-03-26 02:00:00');
        (new ProcessBilling)->handle();

        $fresh = $membership->fresh();
        $this->assertSame($cheap->id, (int) $fresh->membership_plan_id);
        $this->assertNull($fresh->pending_plan_id);
        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
        // It starts with the next period: no credit is turned into free days.
        $this->assertSame('2026-04-01', $fresh->next_billing_date->toDateString());
    }

    #[Test]
    public function a_scheduled_change_to_a_plan_that_is_no_longer_sold_is_dropped(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        [, $member, $dear] = $this->gymMemberPlan(['price' => 40]);
        $cheap = MembershipPlan::factory()->create([
            'gym_id' => $dear->gym_id, 'price' => 25, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);
        $membership = $this->membershipOn($dear, ['payment_method' => 'card', 'next_billing_date' => '2026-03-20'], $member);
        app(MembershipService::class)->changePlan($membership, $cheap, false);
        $cheap->forceFill(['is_active' => false])->save();

        Carbon::setTestNow('2026-03-20 02:00:00');
        $this->assertSame(0, app(MembershipService::class)->applyDuePendingPlanChanges((int) $dear->gym_id));

        $fresh = $membership->fresh();
        $this->assertSame($dear->id, (int) $fresh->membership_plan_id);
        $this->assertNull($fresh->pending_plan_id);
    }

    #[Test]
    public function the_nightly_run_does_not_charge_again_for_a_period_the_old_subscription_already_collected(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-03-30 10:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $monthly] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $weekly = MembershipPlan::factory()->create([
            'gym_id' => $gym->id, 'price' => 12, 'billing_period' => 'weekly', 'is_active' => true, 'is_visible' => true,
        ]);
        $membership = $this->membershipOn($monthly, [
            'start_date' => '2026-02-04',
            'last_payment_date' => '2026-03-04',
            'next_billing_date' => '2026-04-04',
            'gocardless_subscription_id' => 'SB_LIVE_1',
        ], $member);
        $this->directDebitProfile($membership);

        // GoCardless already sent the old plan's 4 April collection to the
        // bank. 4 April is a Saturday, so it is charged on Monday 6 April,
        // and the webhook worked out its period from that date.
        Payment::query()->create([
            'gym_id' => $gym->id,
            'membership_id' => $membership->id,
            'user_id' => $member->id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'provider_payment_id' => 'PM_OLD_PLAN',
            'amount' => 40,
            'currency' => 'GBP',
            'status' => 'pending',
            'scheduled_date' => '2026-04-06',
            'is_recurring' => true,
            'billing_period_start' => '2026-04-06 00:00:00',
            'billing_period_end' => '2026-05-05 23:59:59',
            'metadata' => ['source' => 'gocardless_webhook', 'provider_subscription_id' => 'SB_LIVE_1'],
        ]);

        // Staff change the plan straight away, too late to stop that payment.
        app(MembershipService::class)->changePlan($membership, $weekly, true);
        $this->assertSame($weekly->id, (int) $membership->fresh()->membership_plan_id);

        Carbon::setTestNow('2026-04-04 02:00:00');
        (new ProcessBilling)->handle();

        $this->assertArrayNotHasKey('payments.create', $factory->calls);
        $this->assertSame(1, Payment::query()->where('membership_id', $membership->id)->count());
        // Paid up to the end of the month the old payment covers.
        $this->assertSame('2026-05-06', $membership->fresh()->next_billing_date->toDateString());
    }

    #[Test]
    public function a_payment_whose_period_runs_over_the_due_date_counts_as_paid(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-04-01 02:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $weekly] = $this->gymMemberPlan(['price' => 12, 'billing_period' => 'weekly']);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($weekly, ['next_billing_date' => '2026-04-01'], $member);
        $this->directDebitProfile($membership, ['provider_subscription_id' => null, 'subscription_status' => null]);

        // A monthly collection made under the old plan: 1 to 30 April.
        Payment::query()->create([
            'gym_id' => $gym->id,
            'membership_id' => $membership->id,
            'user_id' => $member->id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'amount' => 40,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'scheduled_date' => '2026-04-01',
            'is_recurring' => true,
            'billing_period_start' => '2026-04-01 00:00:00',
            'billing_period_end' => '2026-04-30 23:59:59',
            'metadata' => ['source' => 'gocardless_webhook'],
        ]);

        (new ProcessBilling)->handle();

        $this->assertArrayNotHasKey('payments.create', $factory->calls);
        $this->assertSame('2026-05-01', $membership->fresh()->next_billing_date->toDateString());
    }

    #[Test]
    public function last_periods_payment_does_not_stop_this_periods_charge(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-04-08 02:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $weekly] = $this->gymMemberPlan(['price' => 12, 'billing_period' => 'weekly']);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($weekly, ['next_billing_date' => '2026-04-08'], $member);
        $this->directDebitProfile($membership, ['provider_subscription_id' => null, 'subscription_status' => null]);

        Payment::query()->create([
            'gym_id' => $gym->id,
            'membership_id' => $membership->id,
            'user_id' => $member->id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'amount' => 12,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'scheduled_date' => '2026-04-01',
            'is_recurring' => true,
            'billing_period_start' => '2026-04-01 00:00:00',
            'billing_period_end' => '2026-04-07 23:59:59',
            'metadata' => ['source' => 'gocardless_webhook'],
        ]);

        (new ProcessBilling)->handle();

        $this->assertCount(1, $factory->calls['payments.create'] ?? []);
        $this->assertSame('2026-04-15', $membership->fresh()->next_billing_date->toDateString());
    }

    #[Test]
    public function a_plan_change_keeps_the_card_of_a_member_who_pays_by_a_stripe_subscription(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-03-15 10:00:00');
        [$gym, $member, $dear] = $this->gymMemberPlan(['price' => 40]);
        $cheap = MembershipPlan::factory()->create([
            'gym_id' => $gym->id, 'price' => 25, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);
        $membership = $this->membershipOn($dear, ['payment_method' => 'card', 'next_billing_date' => '2026-04-01'], $member);
        // Joined through the website checkout: a Stripe subscription, and no
        // saved card of our own.
        $card = $this->stripeSubscriptionProfile($membership);

        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('retrieveForDisplay')->once()
            ->with(Mockery::type(Gym::class), 'subscriptions', 'sub_WEB_1', Mockery::type('array'))
            ->andReturn((object) [
                'id' => 'sub_WEB_1',
                'customer' => 'cus_WEB_1',
                'default_payment_method' => (object) ['id' => 'pm_WEB_1', 'object' => 'payment_method', 'type' => 'card', 'card' => (object) ['brand' => 'visa', 'last4' => '4242']],
            ]);
        $stripe->shouldReceive('cancelSubscription')->once()->with(Mockery::type(Gym::class), 'sub_WEB_1');
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        app(MembershipService::class)->changePlan($membership, $cheap, true);

        $this->assertSame($cheap->id, (int) $membership->fresh()->membership_plan_id);
        $this->assertSame('cancelled', $card->fresh()->subscription_status);
        $this->assertSame('pm_WEB_1', data_get($card->fresh()->metadata, 'payment_method_id'));

        // So the nightly run has a card to take the new price from.
        $method = app(MembershipBillingStateService::class)->paymentMethodOnFile($membership->fresh());
        $this->assertSame('stripe', $method['provider'] ?? null);
    }

    #[Test]
    public function a_plan_change_is_refused_when_a_stripe_subscription_has_no_card_we_can_keep(): void
    {
        [$gym, $member, $dear] = $this->gymMemberPlan(['price' => 40]);
        $cheap = MembershipPlan::factory()->create([
            'gym_id' => $gym->id, 'price' => 25, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);
        $membership = $this->membershipOn($dear, ['payment_method' => 'card'], $member);
        $card = $this->stripeSubscriptionProfile($membership);

        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('retrieveForDisplay')->once()->andReturn((object) [
            'id' => 'sub_WEB_1',
            'customer' => (object) ['id' => 'cus_WEB_1', 'invoice_settings' => (object) ['default_payment_method' => null]],
            'default_payment_method' => null,
        ]);
        $stripe->shouldNotReceive('cancelSubscription');
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        try {
            app(MembershipService::class)->changePlan($membership, $cheap, true);
            $this->fail('The plan change should have been refused.');
        } catch (MembershipException $e) {
            $this->assertStringContainsString('add a card', $e->getMessage());
        }

        $this->assertSame($dear->id, (int) $membership->fresh()->membership_plan_id);
        $this->assertSame('active', $card->fresh()->subscription_status);
    }

    #[Test]
    public function a_plan_change_does_not_keep_a_bacs_debit_as_the_members_card(): void
    {
        [$gym, $member, $dear] = $this->gymMemberPlan(['price' => 40]);
        $cheap = MembershipPlan::factory()->create([
            'gym_id' => $gym->id, 'price' => 25, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);
        $membership = $this->membershipOn($dear, ['payment_method' => 'card'], $member);
        $card = $this->stripeSubscriptionProfile($membership);

        // The subscription collects by Bacs Direct Debit through Stripe. The
        // nightly run charges a saved card off-session, so keeping this as
        // the "card" failed the charge on the due date.
        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('retrieveForDisplay')->once()->andReturn((object) [
            'id' => 'sub_WEB_1',
            'customer' => (object) ['id' => 'cus_WEB_1', 'invoice_settings' => (object) ['default_payment_method' => null], 'default_source' => null],
            'default_payment_method' => (object) ['id' => 'pm_BACS_1', 'object' => 'payment_method', 'type' => 'bacs_debit', 'bacs_debit' => (object) ['last4' => '2345']],
            'default_source' => null,
        ]);
        $stripe->shouldNotReceive('cancelSubscription');
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        try {
            app(MembershipService::class)->changePlan($membership, $cheap, true);
            $this->fail('The plan change should have been refused.');
        } catch (MembershipException $e) {
            $this->assertStringContainsString('add a card', $e->getMessage());
        }

        $this->assertSame($dear->id, (int) $membership->fresh()->membership_plan_id);
        $this->assertSame('', (string) data_get($card->fresh()->metadata, 'payment_method_id', ''));
        $this->assertSame('active', $card->fresh()->subscription_status);
    }

    #[Test]
    public function a_plan_change_keeps_an_older_subscriptions_default_source_card(): void
    {
        Notification::fake();
        [$gym, $member, $dear] = $this->gymMemberPlan(['price' => 40]);
        $cheap = MembershipPlan::factory()->create([
            'gym_id' => $gym->id, 'price' => 25, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);
        $membership = $this->membershipOn($dear, ['payment_method' => 'card'], $member);
        $card = $this->stripeSubscriptionProfile($membership);

        // A Link wallet is the default payment method; the card Stripe falls
        // back to is the subscription's default source.
        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('retrieveForDisplay')->once()
            ->with(Mockery::type(Gym::class), 'subscriptions', 'sub_WEB_1', Mockery::on(fn (array $expand): bool => in_array('default_source', $expand, true)))
            ->andReturn((object) [
                'id' => 'sub_WEB_1',
                'customer' => 'cus_WEB_1',
                'default_payment_method' => (object) ['id' => 'pm_LINK_1', 'object' => 'payment_method', 'type' => 'link'],
                'default_source' => (object) ['id' => 'card_OLD_1', 'object' => 'card', 'brand' => 'Visa', 'last4' => '4444'],
            ]);
        $stripe->shouldReceive('cancelSubscription')->once()->with(Mockery::type(Gym::class), 'sub_WEB_1');
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        app(MembershipService::class)->changePlan($membership, $cheap, true);

        $metadata = $card->fresh()->metadata;
        $this->assertSame('card_OLD_1', data_get($metadata, 'payment_method_id'));
        $this->assertSame('4444', data_get($metadata, 'card_last4'));
        $this->assertSame($cheap->id, (int) $membership->fresh()->membership_plan_id);
    }

    #[Test]
    public function a_subscription_restart_that_timed_out_stops_the_nightly_run_charging_the_mandate(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-03-01 09:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'next_billing_date' => '2026-03-25',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $member);
        $profile = $this->directDebitProfile($membership);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-03-11'), 'Holiday');

        // GoCardless does not answer. It may have made the subscription all
        // the same, and that subscription would collect on 4 April.
        $factory->failures['subscriptions.create'] = 'cURL error 28: Operation timed out';
        Carbon::setTestNow('2026-03-11 09:00:00');
        app(MembershipService::class)->resumeMembership($membership->fresh());
        $this->assertSame('active', $membership->fresh()->status);
        $this->assertSame('2026-04-04', $membership->fresh()->next_billing_date->toDateString());

        // Still down on the due date: the mandate is not charged on top.
        Carbon::setTestNow('2026-04-04 02:00:00');
        (new ProcessBilling)->handle();
        $this->assertArrayNotHasKey('payments.create', $factory->calls);
        $this->assertSame(0, Payment::query()->where('membership_id', $membership->id)->count());

        // Back the next night: the same request again, with the same key,
        // so GoCardless hands back the one it made.
        unset($factory->failures['subscriptions.create']);
        $factory->nextPossibleChargeDate = '2026-04-09';
        Carbon::setTestNow('2026-04-05 02:00:00');
        (new ProcessBilling)->handle();

        $this->assertCount(1, $factory->calls['subscriptions.create'] ?? []);
        $this->assertSame('subscription-after-pause:SB_LIVE_1', $factory->calls['subscriptions.create'][0]['headers']['Idempotency-Key']);
        $this->assertArrayNotHasKey('payments.create', $factory->calls);
        $this->assertSame('SB_NEW_1', $profile->fresh()->provider_subscription_id);
        $this->assertArrayNotHasKey(MembershipService::SUBSCRIPTION_RESTART_PENDING, $profile->fresh()->metadata ?? []);
        $this->assertSame('2026-04-09', $membership->fresh()->next_billing_date->toDateString());

        // And the night after, nothing more is asked of GoCardless.
        Carbon::setTestNow('2026-04-06 02:00:00');
        (new ProcessBilling)->handle();
        $this->assertCount(1, $factory->calls['subscriptions.create']);
        $this->assertArrayNotHasKey('payments.create', $factory->calls);
    }

    #[Test]
    public function a_member_who_owed_a_period_before_a_pause_is_not_charged_twice_for_it_after(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-03-05 09:00:00');
        $factory = $this->fakeGoCardless();
        $factory->nextPossibleChargeDate = '2026-03-20';
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'start_date' => '2026-02-01',
            'next_billing_date' => '2026-03-01',
            'billing_state' => Membership::BILLING_PAST_DUE,
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $member);
        $profile = $this->directDebitProfile($membership);
        $failed = Payment::query()->create([
            'gym_id' => $gym->id,
            'membership_id' => $membership->id,
            'user_id' => $member->id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'amount' => 40,
            'currency' => 'GBP',
            'status' => 'failed',
            'scheduled_date' => '2026-03-01',
            'is_recurring' => true,
            'billing_period_start' => '2026-03-01 00:00:00',
            'billing_period_end' => '2026-03-31 23:59:59',
            'retry_count' => 0,
            'next_retry_at' => '2026-03-16 00:00:00',
            'metadata' => ['charge_mode' => StripeMemberBillingService::CHARGE_MODE_OFF_SESSION, 'source' => 'process_billing'],
        ]);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-03-15'), 'Injury');
        Carbon::setTestNow('2026-03-15 09:00:00');
        app(MembershipService::class)->resumeMembership($membership->fresh());

        // March is still owed. A subscription started now would collect
        // from 20 March, for days the March retry also charges.
        $this->assertArrayNotHasKey('subscriptions.create', $factory->calls);

        // The retry takes March.
        Carbon::setTestNow('2026-03-16 02:00:00');
        (new ProcessBilling)->handle();
        $this->assertCount(1, $factory->calls['payments.create'] ?? []);
        $this->assertArrayNotHasKey('subscriptions.create', $factory->calls);
        $retry = Payment::query()->where('membership_id', $membership->id)->whereKeyNot($failed->id)->sole();
        $this->assertSame('2026-03-31', $retry->billing_period_end->toDateString());

        // March is paid: the subscription starts with April.
        $retry->markAsSuccessful();
        $this->assertFalse($membership->fresh()->isPastDue());
        Carbon::setTestNow('2026-03-17 02:00:00');
        (new ProcessBilling)->handle();

        $this->assertCount(1, $factory->calls['subscriptions.create'] ?? []);
        $this->assertSame('2026-04-01', $factory->calls['subscriptions.create'][0]['params']['start_date']);
        $this->assertCount(1, $factory->calls['payments.create']);
        $this->assertSame('2026-04-01', $membership->fresh()->next_billing_date->toDateString());
        $this->assertSame('SB_NEW_1', $profile->fresh()->provider_subscription_id);
    }

    #[Test]
    public function a_member_who_pays_old_arrears_after_a_pause_is_charged_for_the_months_since_before_the_subscription_restarts(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-03-05 09:00:00');
        $factory = $this->fakeGoCardless();
        $factory->nextPossibleChargeDate = '2026-06-03';
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'start_date' => '2026-02-01',
            'next_billing_date' => '2026-03-01',
            'billing_state' => Membership::BILLING_PAST_DUE,
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $member);
        $profile = $this->directDebitProfile($membership);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-03-15'), 'Injury');
        Carbon::setTestNow('2026-03-15 09:00:00');
        app(MembershipService::class)->resumeMembership($membership->fresh());

        // March is only paid at the end of May.
        Carbon::setTestNow('2026-05-28 12:00:00');
        $march = Payment::query()->create([
            'gym_id' => $gym->id,
            'membership_id' => $membership->id,
            'user_id' => $member->id,
            'payment_method' => 'cash',
            'payment_provider' => 'manual',
            'amount' => 40,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'is_recurring' => true,
            'billing_period_start' => '2026-03-01 00:00:00',
            'billing_period_end' => '2026-03-31 23:59:59',
            'processed_at' => now(),
        ]);
        app(MembershipBillingStateService::class)->recordSuccess($membership->fresh(), $march, fireEvent: false);
        $this->assertSame('2026-04-01', $membership->fresh()->next_billing_date->toDateString());

        // April and May are taken from the mandate first, one a night.
        // Starting the subscription from June straight away left both unpaid.
        Carbon::setTestNow('2026-05-29 02:00:00');
        (new ProcessBilling)->handle();
        $this->assertArrayNotHasKey('subscriptions.create', $factory->calls);
        $this->assertCount(1, $factory->calls['payments.create'] ?? []);
        $this->assertSame('2026-05-01', $membership->fresh()->next_billing_date->toDateString());

        Carbon::setTestNow('2026-05-30 02:00:00');
        (new ProcessBilling)->handle();
        $this->assertArrayNotHasKey('subscriptions.create', $factory->calls);
        $this->assertCount(2, $factory->calls['payments.create']);
        $this->assertSame('2026-06-01', $membership->fresh()->next_billing_date->toDateString());

        // Caught up: the subscription starts with June.
        Carbon::setTestNow('2026-05-31 02:00:00');
        (new ProcessBilling)->handle();
        $this->assertCount(1, $factory->calls['subscriptions.create'] ?? []);
        $this->assertSame('2026-06-03', $factory->calls['subscriptions.create'][0]['params']['start_date']);
        $this->assertCount(2, $factory->calls['payments.create']);
        $this->assertSame('SB_NEW_1', $profile->fresh()->provider_subscription_id);
        $this->assertSame(['2026-04-01', '2026-05-01'], Payment::query()
            ->where('membership_id', $membership->id)
            ->where('payment_provider', 'gocardless')
            ->orderBy('billing_period_start')
            ->get()
            ->map(fn (Payment $payment): string => $payment->billing_period_start->toDateString())
            ->all());
    }

    #[Test]
    public function a_restart_that_keeps_failing_is_tried_once_a_night_and_flagged_for_staff(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-03-01 09:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'next_billing_date' => '2026-03-25',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $member);
        $profile = $this->directDebitProfile($membership);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-03-11'), 'Holiday');

        // The gym's GoCardless access has stopped working.
        $factory->failures['subscriptions.create'] = 'The access token is invalid';
        $factory->failures['subscriptions.list'] = 'The access token is invalid';

        // The nightly run resumes the member, then runs its restart step:
        // GoCardless is asked once, not twice.
        Carbon::setTestNow('2026-03-11 02:00:00');
        (new ProcessBilling)->handle();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->fresh()->status);
        $this->assertSame(1, $factory->attempted['subscriptions.create'] ?? 0);
        $this->assertSame(1, data_get($profile->fresh()->metadata, MembershipService::SUBSCRIPTION_RESTART_PENDING.'.attempts'));
        $this->assertFalse((bool) $profile->fresh()->action_required);

        // Still failing the next night: staff are told, and the kiosk no
        // longer says the membership renews.
        Carbon::setTestNow('2026-03-12 02:00:00');
        (new ProcessBilling)->handle();
        $this->assertSame(2, $factory->attempted['subscriptions.create']);
        $this->assertSame(2, data_get($profile->fresh()->metadata, MembershipService::SUBSCRIPTION_RESTART_PENDING.'.attempts'));
        $this->assertTrue((bool) $profile->fresh()->action_required);
        $this->assertSame(MembershipService::SUBSCRIPTION_RESTART_FAILING_REASON, $profile->fresh()->action_reason);
        $this->assertFalse(app(MembershipRenewalChargeService::class)->willChargeNextPeriodAutomatically($membership->fresh()));

        // Working again: the subscription starts and the flag goes.
        $factory->failures = [];
        Carbon::setTestNow('2026-03-13 02:00:00');
        (new ProcessBilling)->handle();
        $this->assertSame('SB_NEW_1', $profile->fresh()->provider_subscription_id);
        $this->assertFalse((bool) $profile->fresh()->action_required);
        $this->assertNull($profile->fresh()->action_reason);
        $this->assertTrue(app(MembershipRenewalChargeService::class)->willChargeNextPeriodAutomatically($membership->fresh()));
    }

    #[Test]
    public function a_subscription_an_earlier_restart_made_without_our_hearing_back_is_taken_not_made_again(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-03-01 09:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'next_billing_date' => '2026-03-25',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $member);
        $profile = $this->directDebitProfile($membership);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-03-11'), 'Holiday');
        $factory->failures['subscriptions.create'] = 'cURL error 28: Operation timed out';
        Carbon::setTestNow('2026-03-11 09:00:00');
        app(MembershipService::class)->resumeMembership($membership->fresh());

        // GoCardless made it all the same. Weeks on, it has forgotten the
        // key, so asking again would make a second subscription.
        $factory->failures = [];
        $factory->listedSubscriptions = [
            (object) ['id' => 'SB_LIVE_1', 'status' => 'cancelled', 'metadata' => (object) ['membership_uuid' => $membership->uuid]],
            (object) ['id' => 'SB_TIMED_OUT', 'status' => 'active', 'metadata' => (object) ['membership_uuid' => $membership->uuid], 'upcoming_payments' => [(object) ['charge_date' => '2026-04-06']]],
            (object) ['id' => 'SB_SOMEONE_ELSE', 'status' => 'active', 'metadata' => (object) ['membership_uuid' => 'another-membership']],
        ];
        Carbon::setTestNow('2026-04-20 02:00:00');
        (new ProcessBilling)->handle();

        $this->assertArrayNotHasKey('subscriptions.create', $factory->calls);
        $this->assertArrayNotHasKey('payments.create', $factory->calls);
        $this->assertSame('SB_TIMED_OUT', $profile->fresh()->provider_subscription_id);
        $this->assertSame('SB_TIMED_OUT', $membership->fresh()->gocardless_subscription_id);
        $this->assertArrayNotHasKey(MembershipService::SUBSCRIPTION_RESTART_PENDING, $profile->fresh()->metadata ?? []);
        $this->assertSame(['SB_LIVE_1'], $factory->calls['subscriptions.cancel']);
    }

    #[Test]
    public function a_subscription_an_earlier_restart_may_have_made_is_stopped_when_the_member_pauses_again_or_cancels(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-03-01 09:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'next_billing_date' => '2026-03-25',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $member);
        $profile = $this->directDebitProfile($membership);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-03-11'), 'Holiday');
        $factory->failures['subscriptions.create'] = 'cURL error 28: Operation timed out';
        Carbon::setTestNow('2026-03-11 09:00:00');
        app(MembershipService::class)->resumeMembership($membership->fresh());
        $factory->failures = [];
        $factory->listedSubscriptions = [
            (object) ['id' => 'SB_TIMED_OUT', 'status' => 'active', 'metadata' => (object) ['membership_uuid' => $membership->uuid]],
        ];

        // Paused again: the subscription the timed-out request made would
        // collect through this pause. It is stopped, and the next resume
        // asks with a new key, so GoCardless cannot hand it back.
        Carbon::setTestNow('2026-03-12 09:00:00');
        app(MembershipService::class)->pauseMembership($membership->fresh(), Carbon::parse('2026-03-20'), 'Holiday again');

        $this->assertSame(Membership::STATUS_PAUSED, $membership->fresh()->status);
        $this->assertSame(['SB_LIVE_1', 'SB_TIMED_OUT'], $factory->calls['subscriptions.cancel']);
        $pending = data_get($profile->fresh()->metadata, MembershipService::SUBSCRIPTION_RESTART_PENDING);
        $this->assertSame(0, $pending['attempts']);
        $this->assertNotSame('subscription-after-pause:SB_LIVE_1', $pending['idempotency_key']);

        // Back, the request times out again, and then the member cancels.
        // The nightly run stops what that request may have made before it
        // lets go of the restart.
        $factory->failures['subscriptions.create'] = 'cURL error 28: Operation timed out';
        Carbon::setTestNow('2026-03-20 09:00:00');
        app(MembershipService::class)->resumeMembership($membership->fresh());
        $factory->failures = [];
        app(MembershipService::class)->cancelMembership($membership->fresh(), 'Moving away', immediate: true);
        $factory->listedSubscriptions = [
            (object) ['id' => 'SB_TIMED_OUT_2', 'status' => 'pending_customer_approval', 'metadata' => (object) ['membership_uuid' => $membership->uuid]],
        ];

        Carbon::setTestNow('2026-03-21 02:00:00');
        (new ProcessBilling)->handle();

        $this->assertSame(['SB_LIVE_1', 'SB_TIMED_OUT', 'SB_TIMED_OUT_2'], $factory->calls['subscriptions.cancel']);
        $this->assertArrayNotHasKey(MembershipService::SUBSCRIPTION_RESTART_PENDING, $profile->fresh()->metadata ?? []);
    }

    #[Test]
    public function a_member_deleted_during_a_pause_is_not_resumed_or_put_back_on_direct_debit(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-03-01 09:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'next_billing_date' => '2026-03-25',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $member);
        $this->directDebitProfile($membership);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-03-11'), 'Holiday');

        // The member leaves during the pause and staff delete them.
        Carbon::setTestNow('2026-03-05 09:00:00');
        app(MemberDeletionService::class)->deleteMember($member);

        // The resume date. The hourly and nightly runs read deleted rows
        // too, so the membership came back and GoCardless was asked for a
        // new subscription on a mandate nobody could see in the app.
        Carbon::setTestNow('2026-03-11 00:05:00');
        (new ResumeDuePausedMemberships)->handle();
        Carbon::setTestNow('2026-03-11 02:00:00');
        (new ProcessBilling)->handle();

        $deleted = $membership->fresh();
        $this->assertTrue($deleted->trashed());
        $this->assertSame(Membership::STATUS_PAUSED, $deleted->status);
        $this->assertSame('2026-03-25', $deleted->next_billing_date->toDateString());
        $this->assertSame(0, $factory->attempted['subscriptions.create'] ?? 0);

        // Nor by a direct call.
        try {
            app(MembershipService::class)->resumeMembership($deleted);
            $this->fail('A deleted membership was resumed.');
        } catch (MembershipException) {
            $this->assertSame(Membership::STATUS_PAUSED, $membership->fresh()->status);
        }
    }

    #[Test]
    public function a_member_deleted_while_waiting_for_a_new_direct_debit_after_a_pause_does_not_get_one(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-03-01 09:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'next_billing_date' => '2026-03-25',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $member);
        $profile = $this->directDebitProfile($membership);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-03-11'), 'Holiday');
        $factory->failures['subscriptions.create'] = 'cURL error 28: Operation timed out';
        Carbon::setTestNow('2026-03-11 09:00:00');
        app(MembershipService::class)->resumeMembership($membership->fresh());

        // GoCardless made the subscription all the same, and staff delete
        // the member that afternoon.
        $factory->failures = [];
        $factory->listedSubscriptions = [
            (object) ['id' => 'SB_TIMED_OUT', 'status' => 'active', 'metadata' => (object) ['membership_uuid' => $membership->uuid]],
        ];
        Carbon::setTestNow('2026-03-11 15:00:00');
        app(MemberDeletionService::class)->deleteMember($member);

        // The nightly run stops what the timed-out request made and lets go
        // of the restart. It used to take that subscription as the member's.
        Carbon::setTestNow('2026-03-12 02:00:00');
        (new ProcessBilling)->handle();

        $this->assertSame(1, $factory->attempted['subscriptions.create']);
        $this->assertSame(['SB_LIVE_1', 'SB_TIMED_OUT'], $factory->calls['subscriptions.cancel']);
        $this->assertSame('SB_LIVE_1', $profile->fresh()->provider_subscription_id);
        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
        $this->assertArrayNotHasKey(MembershipService::SUBSCRIPTION_RESTART_PENDING, $profile->fresh()->metadata ?? []);
    }

    #[Test]
    public function a_member_deleted_while_their_restart_was_waiting_gets_no_new_subscription(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-03-01 09:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'next_billing_date' => '2026-03-25',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $member);
        $profile = $this->directDebitProfile($membership);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-03-11'), 'Holiday');
        $factory->failures['subscriptions.create'] = 'cURL error 28: Operation timed out';
        Carbon::setTestNow('2026-03-11 09:00:00');
        app(MembershipService::class)->resumeMembership($membership->fresh());
        $this->assertSame(1, data_get($profile->fresh()->metadata, MembershipService::SUBSCRIPTION_RESTART_PENDING.'.attempts'));

        // Staff delete the member the next day. GoCardless is answering
        // again, and the request that timed out did make a subscription.
        $factory->failures = [];
        Carbon::setTestNow('2026-03-12 09:00:00');
        app(MemberDeletionService::class)->deleteMember($member->fresh());
        $this->assertSoftDeleted('memberships', ['id' => $membership->id]);
        $factory->listedSubscriptions = [
            (object) ['id' => 'SB_TIMED_OUT', 'status' => 'active', 'metadata' => (object) ['membership_uuid' => $membership->uuid]],
        ];

        Carbon::setTestNow('2026-03-13 02:00:00');
        (new ProcessBilling)->handle();

        // Nothing new is started on the deleted member's mandate, and the
        // one the timed-out request made is stopped.
        $this->assertArrayNotHasKey('subscriptions.create', $factory->calls);
        $this->assertContains('SB_TIMED_OUT', $factory->calls['subscriptions.cancel'] ?? []);
        $this->assertArrayNotHasKey(MembershipService::SUBSCRIPTION_RESTART_PENDING, $profile->fresh()->metadata ?? []);
        $this->assertNotSame('SB_TIMED_OUT', $profile->fresh()->provider_subscription_id);
    }

    #[Test]
    public function a_plan_change_booked_on_a_deleted_membership_is_not_made(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-03-15 10:00:00');
        [, $member, $dear] = $this->gymMemberPlan(['price' => 40]);
        $cheap = MembershipPlan::factory()->create([
            'gym_id' => $dear->gym_id, 'price' => 25, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);
        $membership = $this->membershipOn($dear, [
            'payment_method' => 'card',
            'start_date' => '2026-02-01',
            'next_billing_date' => '2026-04-01',
        ], $member);
        app(MembershipService::class)->changePlan($membership, $cheap, false);
        $membership->fresh()->delete();

        Carbon::setTestNow('2026-04-01 02:00:00');
        (new ProcessBilling)->handle();

        $deleted = Membership::withTrashed()->findOrFail($membership->id);
        $this->assertSame($dear->id, (int) $deleted->membership_plan_id);
        $this->assertSame($cheap->id, (int) $deleted->pending_plan_id);
    }

    #[Test]
    public function a_second_membership_coming_back_from_a_pause_leaves_anothers_waiting_restart_alone(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-03-11 09:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        // Came back from a pause with its new subscription still waiting,
        // then paused again: the next resume picks the restart up. It is not
        // active, so the second membership is allowed to come back (two
        // active memberships would both be billed).
        $first = $this->membershipOn($plan, [
            'status' => Membership::STATUS_PAUSED,
            'paused_at' => '2026-03-09 09:00:00',
            'pause_resume_date' => '2026-03-30',
            'next_billing_date' => '2026-04-04',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $member);
        $second = $this->membershipOn($plan, [
            'status' => Membership::STATUS_PAUSED,
            'paused_at' => '2026-03-01 09:00:00',
            'pause_resume_date' => '2026-03-11',
            'next_billing_date' => '2026-03-25',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $member);
        $profile = $this->directDebitProfile($first, [
            'subscription_status' => 'cancelled',
            'metadata' => [
                MembershipService::SUBSCRIPTION_RESTART_PENDING => [
                    'membership_id' => $first->id,
                    'idempotency_key' => 'subscription-after-pause:SB_LIVE_1',
                    'attempts' => 1,
                    'at' => now()->subHour()->toIso8601String(),
                    'last_attempt_at' => now()->subHour()->toIso8601String(),
                ],
                'subscription_stopped_for_pause' => [
                    'membership_id' => $second->id,
                    'subscription_id' => 'SB_LIVE_2',
                    'at' => now()->subDays(10)->toIso8601String(),
                ],
            ],
        ]);

        app(MembershipService::class)->resumeMembership($second);
        $this->assertSame(Membership::STATUS_ACTIVE, $second->fresh()->status);

        $pending = data_get($profile->fresh()->metadata, MembershipService::SUBSCRIPTION_RESTART_PENDING);
        $this->assertSame($first->id, $pending['membership_id']);
        $this->assertSame('subscription-after-pause:SB_LIVE_1', $pending['idempotency_key']);
        $this->assertArrayNotHasKey('subscriptions.create', $factory->calls);
        $this->assertTrue(app(MembershipService::class)->subscriptionRestartHoldsCharges($first->fresh()));
    }

    #[Test]
    public function staff_pay_and_renew_for_a_member_who_chose_to_pay_at_the_gym_keeps_them_paying_at_the_gym(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);

        // Used to pay by Direct Debit, then chose to pay at the gym; the paid
        // period has run out.
        $membership = $this->membershipOn($plan, [
            'auto_renew' => false,
            'end_date' => '2026-03-01',
            'next_billing_date' => null,
            'renewal_preference_asked_at' => '2026-02-01 10:00:00',
            'renewal_preference_source' => MembershipRenewalPreferenceService::SOURCE_MEMBER_PORTAL,
        ], $member);
        $this->directDebitProfile($membership, ['subscription_status' => 'cancelled', 'next_billing_date' => null]);

        $service = app(GoCardlessBillingService::class);
        $intent = $service->startMemberRenewal($membership, 'flexfitness.gyms.software', ['surface' => 'staff_portal']);
        $service->completeBillingIntent($intent, $this->providerData(['provider_payment_id' => 'PM_RENEW_3']));

        $fresh = $membership->fresh();
        $this->assertArrayNotHasKey('subscriptions.create', $factory->calls);
        $this->assertFalse((bool) $fresh->auto_renew);
        $this->assertSame('2026-04-15', $fresh->end_date->toDateString());
        $this->assertTrue($fresh->canAccessNow());
        $this->assertSame(MembershipRenewalPreferenceService::SOURCE_MEMBER_PORTAL, $fresh->renewal_preference_source);
    }

    #[Test]
    public function a_pay_at_the_gym_member_who_switches_to_direct_debit_themselves_gets_a_subscription(): void
    {
        Carbon::setTestNow('2026-03-15 10:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'auto_renew' => false,
            'payment_method' => 'cash',
            'end_date' => '2026-03-01',
            'next_billing_date' => null,
            'renewal_preference_asked_at' => '2026-02-01 10:00:00',
            'renewal_preference_source' => MembershipRenewalPreferenceService::SOURCE_MEMBER_PORTAL,
        ], $member);

        $service = app(GoCardlessBillingService::class);
        $intent = $service->startMemberSwitchToDirectDebit($membership, 'flexfitness.gyms.software');
        $this->assertSame('renewal_payment_and_mandate', $intent->flow_type);
        $service->completeBillingIntent($intent, $this->providerData(['provider_payment_id' => 'PM_SWITCH_1']));

        $this->assertCount(1, $factory->calls['subscriptions.create'] ?? []);
        $this->assertTrue((bool) $membership->fresh()->auto_renew);
    }

    #[Test]
    public function a_member_whose_card_renews_automatically_cannot_buy_a_direct_debit_plan_in_the_portal(): void
    {
        $this->fakeGoCardless();
        [$gym, $member, $planA] = $this->gymMemberPlan(['price' => 40]);
        $planB = MembershipPlan::factory()->create([
            'gym_id' => $gym->id, 'price' => 25, 'billing_period' => 'monthly', 'is_active' => true, 'is_visible' => true,
        ]);
        $this->connectGoCardless($gym);
        $this->membershipOn($planA, ['payment_method' => 'card', 'auto_renew' => true], $member);

        try {
            app(GoCardlessBillingService::class)->startMemberPortalPlanPurchase($gym, $member, $planB, 'flexfitness.gyms.software');
            $this->fail('The purchase should have been refused.');
        } catch (MembershipException $e) {
            $this->assertStringContainsString('ask at reception', $e->getMessage());
        }

        $this->assertSame(0, BillingIntent::query()->where('user_id', $member->id)->count());
    }

    #[Test]
    public function a_new_mandate_is_first_collected_no_earlier_than_gocardless_allows(): void
    {
        // 18 December: the 10-day rule gives 28 December, but the bank
        // holidays push this mandate's first possible charge to 2 January.
        Carbon::setTestNow('2026-12-18 10:00:00');
        $factory = $this->fakeGoCardless();
        $factory->nextPossibleChargeDate = '2027-01-02';
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, ['payment_method' => 'card', 'next_billing_date' => '2026-12-21'], $member);

        $service = app(GoCardlessBillingService::class);
        $intent = $service->startMemberSwitchToDirectDebit($membership, 'flexfitness.gyms.software');
        $service->completeBillingIntent($intent, $this->providerData());

        $this->assertSame('2027-01-02', $factory->calls['subscriptions.create'][0]['params']['start_date']);
        $this->assertSame('2027-01-02', $membership->fresh()->next_billing_date->toDateString());
    }

    #[Test]
    public function our_own_subscription_cancel_does_not_flag_the_member_as_needing_action(): void
    {
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, ['gocardless_subscription_id' => 'SB_LIVE_1'], $member);
        $profile = $this->directDebitProfile($membership);

        app(GoCardlessBillingService::class)->cancelSubscriptionForProfile($gym, $profile);
        $this->assertSame(['SB_LIVE_1'], $factory->calls['subscriptions.cancel'] ?? []);

        app(GoCardlessWebhookService::class)->handleEvents([[
            'id' => 'EV_OURS_1',
            'resource_type' => 'subscriptions',
            'action' => 'cancelled',
            'links' => ['subscription' => 'SB_LIVE_1'],
            'details' => ['description' => 'The subscription was cancelled.'],
        ]]);

        $this->assertFalse((bool) $profile->fresh()->action_required);
    }

    #[Test]
    public function a_subscription_cancelled_at_gocardless_still_flags_the_member(): void
    {
        $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, ['gocardless_subscription_id' => 'SB_LIVE_1'], $member);
        $profile = $this->directDebitProfile($membership);

        app(GoCardlessWebhookService::class)->handleEvents([[
            'id' => 'EV_THEIRS_1',
            'resource_type' => 'subscriptions',
            'action' => 'cancelled',
            'links' => ['subscription' => 'SB_LIVE_1'],
            'details' => ['description' => 'The customer cancelled the mandate at their bank.'],
        ]]);

        $this->assertTrue((bool) $profile->fresh()->action_required);
    }

    #[Test]
    public function a_membership_that_starts_later_does_not_let_the_member_in_before_it_starts(): void
    {
        Carbon::setTestNow('2026-09-26 10:00:00');
        [$gym, , $plan] = $this->gymMemberPlan(['price' => 30]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'pin_code' => '88777']);
        $membership = $this->membershipOn($plan, [
            'payment_method' => 'cash',
            'auto_renew' => false,
            'start_date' => '2026-10-15',
            'end_date' => '2026-11-14',
            'next_billing_date' => '2026-11-15',
        ], $member);

        $this->assertFalse($membership->fresh()->canAccessNow());

        try {
            app(CheckInService::class)->checkInByPin($gym->id, '88777');
            $this->fail('The member should not have been let in.');
        } catch (CheckInException $e) {
            $this->assertStringContainsString('has not started yet', $e->getMessage());
        }
        $this->assertSame(0, CheckIn::query()->where('user_id', $member->id)->where('status', 'success')->count());

        // On the start date they are let in.
        Carbon::setTestNow('2026-10-15 08:00:00');
        $this->assertTrue($membership->fresh()->canAccessNow());
        $checkIn = app(CheckInService::class)->checkInByPin($gym->id, '88777');
        $this->assertSame((int) $membership->id, (int) $checkIn->membership_id);
    }

    #[Test]
    public function a_website_sign_up_recorded_on_utc_lets_the_member_in_the_same_evening(): void
    {
        // 9pm on 27 Sep in New York is 1am on 28 Sep in UTC. The Stripe
        // webhook runs on UTC, and dated the membership it records 28 Sep.
        Carbon::setTestNow('2026-09-28 01:00:00');
        [$gym, , $plan] = $this->gymMemberPlan(['price' => 30]);
        $gym->forceFill(['timezone' => 'America/New_York'])->save();
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'pin_code' => '88778']);
        $this->assertSame('2026-09-28', today()->toDateString());

        $paid = app(MembershipService::class)->createMembership($member, $plan->fresh(), [
            'payment_method' => 'card',
            'activate_without_payment' => true,
        ]);

        // Dated on the gym's clock, and billed from that day.
        $this->assertSame('2026-09-27', $paid->start_date->toDateString());
        $this->assertSame('2026-10-27', $paid->next_billing_date->toDateString());
        $this->assertSame(27, (int) $paid->billing_day);

        try {
            TenantContext::applyGymTimezone('America/New_York');
            $this->assertSame('2026-09-27', today()->toDateString());

            $this->assertFalse($paid->fresh()->hasNotStarted());
            $this->assertTrue($paid->fresh()->canAccessNow());
            $checkIn = app(CheckInService::class)->checkInByPin($gym->id, '88778');
            $this->assertSame((int) $paid->id, (int) $checkIn->membership_id);

            // Sold at the desk the same evening to start tomorrow. Its row was
            // made after midnight UTC, so it carries tomorrow's UTC date, and
            // guessing from that let the member in tonight.
            $tomorrowMember = User::factory()->member()->create(['gym_id' => $gym->id]);
            $soldForTomorrow = app(MembershipService::class)->createMembership($tomorrowMember, $plan->fresh(), [
                'payment_method' => 'cash',
                'auto_renew' => false,
                'start_date' => '2026-09-28',
                'activate_without_payment' => true,
            ]);
            $this->assertSame('2026-09-28', $soldForTomorrow->start_date->toDateString());
            $this->assertSame('2026-09-28', $soldForTomorrow->created_at->copy()->utc()->toDateString());

            $this->assertTrue($soldForTomorrow->fresh()->hasNotStarted());
            $this->assertFalse($soldForTomorrow->fresh()->canAccessNow());

            // Sold two days ago to start on 28 Sep: not yet either.
            $soldAhead = $this->membershipOn($plan, [
                'payment_method' => 'cash',
                'auto_renew' => false,
                'start_date' => '2026-09-28',
                'end_date' => '2026-10-27',
                'next_billing_date' => '2026-10-28',
                'created_at' => '2026-09-26 15:00:00',
            ]);
            $this->assertTrue($soldAhead->fresh()->hasNotStarted());
        } finally {
            TenantContext::applyGymTimezone('UTC');
        }
    }

    #[Test]
    public function a_direct_debit_sign_up_finished_by_the_webhook_starts_on_the_gyms_day(): void
    {
        // GoCardless's billing_requests.fulfilled webhook runs on UTC, at
        // 9pm in New York.
        Carbon::setTestNow('2026-09-28 01:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 30]);
        $gym->forceFill(['timezone' => 'America/New_York'])->save();
        $this->connectGoCardless($gym);

        $service = app(GoCardlessBillingService::class);
        $intent = $service->completeBillingIntent(
            $this->newMemberIntent($gym, $member, $plan, 'BRQ_EVENING'),
            $this->providerData(['provider_payment_id' => 'PM_EVENING_1']),
        );

        $membership = Membership::query()->findOrFail((int) $intent->membership_id);
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertSame('2026-09-27', $membership->start_date->toDateString());
        $this->assertTrue($membership->canAccessNow(), 'The member who has just paid gets in tonight.');

        // The next due date is the subscription's first collection, so the
        // membership and GoCardless agree on when the member pays next.
        $firstCollection = $factory->calls['subscriptions.create'][0]['params']['start_date'];
        $this->assertSame($firstCollection, $membership->next_billing_date->toDateString());
    }

    #[Test]
    public function a_fixed_term_direct_debit_sign_up_finished_by_the_webhook_ends_a_term_after_the_gyms_day(): void
    {
        // 9pm on 27 Sep in New York is 28 Sep in UTC. A month bought then
        // runs to 27 Oct, not 28 Oct.
        Carbon::setTestNow('2026-09-28 01:00:00');
        $factory = $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 30, 'auto_renew' => false]);
        $gym->forceFill(['timezone' => 'America/New_York'])->save();
        $this->connectGoCardless($gym);

        $service = app(GoCardlessBillingService::class);
        $intent = $service->completeBillingIntent(
            $this->newMemberIntent($gym, $member, $plan, 'BRQ_EVENING_FIXED'),
            $this->providerData(['provider_payment_id' => 'PM_EVENING_FIXED']),
        );

        $membership = Membership::query()->findOrFail((int) $intent->membership_id);
        $this->assertSame('2026-09-27', $membership->start_date->toDateString());
        $this->assertSame('2026-10-27', $membership->end_date->toDateString());
        $this->assertArrayNotHasKey('subscriptions.create', $factory->calls);
    }

    #[Test]
    public function a_member_who_joins_by_direct_debit_is_announced_as_a_new_member(): void
    {
        Event::fake([MembershipCreated::class]);
        $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 30]);
        $this->connectGoCardless($gym);

        $service = app(GoCardlessBillingService::class);
        $intent = $service->completeBillingIntent(
            $this->newMemberIntent($gym, $member, $plan, 'BRQ_WELCOME'),
            $this->providerData(['provider_payment_id' => 'PM_WELCOME_1']),
        );

        // The welcome email and the staff alert both hang off this event.
        Event::assertDispatchedTimes(MembershipCreated::class, 1);
        Event::assertDispatched(
            MembershipCreated::class,
            fn (MembershipCreated $event): bool => (int) $event->membership->id === (int) $intent->membership_id
                && $event->membership->status === Membership::STATUS_ACTIVE,
        );

        // The browser return and the webhook both finish the checkout.
        $service->completeBillingIntent($intent->fresh(), $this->providerData(['provider_payment_id' => 'PM_WELCOME_1']));
        Event::assertDispatchedTimes(MembershipCreated::class, 1);
    }

    #[Test]
    public function an_existing_member_moving_onto_direct_debit_is_not_announced_as_a_new_member(): void
    {
        Event::fake([MembershipCreated::class]);
        $this->fakeGoCardless();
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $this->connectGoCardless($gym);
        $service = app(GoCardlessBillingService::class);

        // Paid up and switching: only the mandate is set up.
        $paidUp = $this->membershipOn($plan, [
            'auto_renew' => false,
            'payment_method' => 'cash',
            'end_date' => now()->addDays(20)->toDateString(),
            'next_billing_date' => null,
        ], $member);
        $service->completeBillingIntent(
            $service->startMemberSwitchToDirectDebit($paidUp, 'flexfitness.gyms.software'),
            $this->providerData(),
        );

        // Lapsed and renewed by staff with Pay & Renew.
        $lapsed = $this->membershipOn($plan, [
            'status' => Membership::STATUS_EXPIRED,
            'auto_renew' => false,
            'end_date' => now()->subDays(3)->toDateString(),
            'next_billing_date' => null,
        ]);
        $service->completeBillingIntent(
            $service->startMemberRenewal($lapsed, 'flexfitness.gyms.software', ['surface' => 'staff_portal']),
            $this->providerData(['provider_customer_id' => 'CU_LIFE_2', 'provider_mandate_id' => 'MD_LIFE_3', 'provider_payment_id' => 'PM_RENEW_1']),
        );

        $this->assertSame(Membership::STATUS_ACTIVE, $lapsed->fresh()->status);
        Event::assertNotDispatched(MembershipCreated::class);
    }

    private function newMemberIntent(Gym $gym, User $member, MembershipPlan $plan, string $billingRequestId): BillingIntent
    {
        return BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => (float) $plan->price,
            'currency' => 'GBP',
            'provider_billing_request_id' => $billingRequestId,
        ]);
    }

    private function stripeSubscriptionProfile(Membership $membership): MemberBillingProfile
    {
        return MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_WEB_1',
            'provider_subscription_id' => 'sub_WEB_1',
            'subscription_status' => 'active',
            'metadata' => [],
        ]);
    }

    private function fakeGoCardless(): LifecycleFakeGoCardlessClientFactory
    {
        config([
            'services.gocardless.success_plus_enabled' => false,
            'services.gocardless.app_fees_enabled' => false,
        ]);

        $factory = new LifecycleFakeGoCardlessClientFactory;
        $this->app->instance(GoCardlessClientFactory::class, $factory);
        $this->app->forgetInstance(GoCardlessBillingService::class);

        return $factory;
    }

    private function connectGoCardless(Gym $gym): void
    {
        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_creditor_id' => 'CR_LIFE_1',
            'metadata' => ['creditor_verification_status' => 'successful'],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function providerData(array $overrides = []): array
    {
        return array_merge([
            'provider_customer_id' => 'CU_LIFE_1',
            'provider_mandate_id' => 'MD_LIFE_2',
            'mandate_status' => 'active',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function directDebitProfile(Membership $membership, array $attributes = []): MemberBillingProfile
    {
        return MemberBillingProfile::query()->create(array_merge([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_LIFE_1',
            'provider_mandate_id' => 'MD_LIFE_1',
            'provider_subscription_id' => 'SB_LIVE_1',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
            'next_billing_date' => $membership->next_billing_date?->toDateString(),
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $planAttributes
     * @return array{0: Gym, 1: User, 2: MembershipPlan}
     */
    private function gymMemberPlan(array $planAttributes = []): array
    {
        $gym = Gym::factory()->create(['is_active' => true, 'timezone' => 'UTC']);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'is_active' => true,
            'is_visible' => true,
        ], $planAttributes));

        return [$gym, $member, $plan];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function membershipOn(MembershipPlan $plan, array $attributes = [], ?User $member = null): Membership
    {
        $member ??= User::factory()->member()->create(['gym_id' => $plan->gym_id]);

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

/**
 * A GoCardless client that records every call. A name in $failures makes
 * that call throw.
 */
class LifecycleFakeGoCardlessClientFactory extends GoCardlessClientFactory
{
    /** @var array<string, array<int, mixed>> */
    public array $calls = [];

    /** @var array<string, string> */
    public array $failures = [];

    /**
     * Every call made, including ones set to fail.
     *
     * @var array<string, int>
     */
    public array $attempted = [];

    /**
     * What listing the mandate's subscriptions returns.
     *
     * @var array<int, object>
     */
    public array $listedSubscriptions = [];

    public string $mandateScheme = 'bacs';

    /** The mandate's next_possible_charge_date; null leaves it out. */
    public ?string $nextPossibleChargeDate = null;

    public function makeForConnection(GymPaymentConnection $connection): object
    {
        $factory = $this;

        return new class($factory) {
            public function __construct(private LifecycleFakeGoCardlessClientFactory $factory) {}

            public function billingRequests(): object
            {
                return new class($this->factory) {
                    public function __construct(private LifecycleFakeGoCardlessClientFactory $factory) {}

                    public function create(array $payload): object
                    {
                        $this->factory->record('billing_requests.create', $payload);

                        return (object) ['id' => 'BRQ_LIFE_'.count($this->factory->calls['billing_requests.create'])];
                    }
                };
            }

            public function billingRequestFlows(): object
            {
                return new class($this->factory) {
                    public function __construct(private LifecycleFakeGoCardlessClientFactory $factory) {}

                    public function create(array $payload): object
                    {
                        $this->factory->record('billing_request_flows.create', $payload);
                        $n = count($this->factory->calls['billing_request_flows.create']);

                        return (object) [
                            'id' => 'BRF_LIFE_'.$n,
                            'authorisation_url' => 'https://pay-sandbox.gocardless.com/flow/life-'.$n,
                            'expires_at' => now()->addDays(7)->toIso8601String(),
                        ];
                    }
                };
            }

            public function subscriptions(): object
            {
                return new class($this->factory) {
                    public function __construct(private LifecycleFakeGoCardlessClientFactory $factory) {}

                    public function create(array $payload): object
                    {
                        $this->factory->record('subscriptions.create', $payload);

                        return (object) [
                            'id' => 'SB_NEW_'.count($this->factory->calls['subscriptions.create']),
                            'status' => 'active',
                            'next_payment_date' => $payload['params']['start_date'] ?? null,
                        ];
                    }

                    public function cancel(string $id, array $payload = []): object
                    {
                        $this->factory->record('subscriptions.cancel', $id);

                        return (object) ['id' => $id, 'status' => 'cancelled'];
                    }

                    public function list(array $payload = []): object
                    {
                        $this->factory->record('subscriptions.list', $payload);

                        return (object) ['records' => $this->factory->listedSubscriptions];
                    }

                    public function pause(string $id, array $payload = []): object
                    {
                        $this->factory->record('subscriptions.pause', $id);

                        return (object) ['id' => $id, 'status' => 'paused'];
                    }

                    public function resume(string $id, array $payload = []): object
                    {
                        $this->factory->record('subscriptions.resume', $id);

                        return (object) ['id' => $id, 'status' => 'active'];
                    }
                };
            }

            public function payments(): object
            {
                return new class($this->factory) {
                    public function __construct(private LifecycleFakeGoCardlessClientFactory $factory) {}

                    public function get(string $id): object
                    {
                        $this->factory->record('payments.get', $id);

                        return (object) ['id' => $id, 'status' => 'pending_submission'];
                    }

                    public function create(array $payload): object
                    {
                        $this->factory->record('payments.create', $payload);

                        return (object) ['id' => 'PM_SWEEP_'.count($this->factory->calls['payments.create']), 'status' => 'pending_submission'];
                    }
                };
            }

            public function mandates(): object
            {
                return new class($this->factory) {
                    public function __construct(private LifecycleFakeGoCardlessClientFactory $factory) {}

                    public function get(string $id): object
                    {
                        $this->factory->record('mandates.get', $id);

                        return (object) array_filter([
                            'id' => $id,
                            'status' => 'active',
                            'scheme' => $this->factory->mandateScheme,
                            'next_possible_charge_date' => $this->factory->nextPossibleChargeDate,
                        ], static fn ($value): bool => $value !== null);
                    }
                };
            }

            public function instalmentSchedules(): object
            {
                return new class($this->factory) {
                    public function __construct(private LifecycleFakeGoCardlessClientFactory $factory) {}

                    public function createWithSchedule(array $payload = []): object
                    {
                        $this->factory->record('instalment_schedules.create', $payload);

                        return (object) ['id' => 'IS_LIFE_1', 'status' => 'pending'];
                    }
                };
            }
        };
    }

    public function record(string $call, mixed $payload): void
    {
        $this->attempted[$call] = ($this->attempted[$call] ?? 0) + 1;

        if (isset($this->failures[$call])) {
            throw new \RuntimeException($this->failures[$call]);
        }

        $this->calls[$call][] = $payload;
    }
}
