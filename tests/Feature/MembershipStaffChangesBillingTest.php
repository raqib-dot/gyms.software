<?php

namespace Tests\Feature;

use App\Exceptions\MembershipException;
use App\Jobs\ProcessBilling;
use App\Jobs\ResumeDuePausedMemberships;
use App\Models\AuditLog;
use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\GoCardlessBillingService;
use App\Services\MemberBillingPayload;
use App\Services\MembershipRenewalChargeService;
use App\Services\MembershipRenewalPreferenceService;
use App\Services\MembershipService;
use App\Services\StripeMemberBillingService;
use GoCardlessPro\Core\Exception\InvalidApiUsageException;
use GoCardlessPro\Core\Exception\InvalidStateException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Stripe\Exception\InvalidRequestException;
use Tests\TestCase;

/**
 * What staff do to a membership (change its plan, pause it, cancel it, sell
 * another) must leave its money and its door access agreeing with each
 * other.
 */
class MembershipStaffChangesBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function moving_a_direct_debit_member_onto_a_pay_at_the_gym_plan_ends_their_paid_period(): void
    {
        Carbon::setTestNow('2026-09-15 10:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $atGym = $this->plan($gym, ['renewal_collection' => MembershipPlan::RENEWAL_COLLECTION_AT_GYM]);
        $membership = $this->membershipOn($plan, ['next_billing_date' => '2026-09-25'], $member);
        $profile = $this->directDebitProfile($membership);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()->andReturnUsing($this->stopsTheSubscription());
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        app(MembershipService::class)->changePlan($membership, $atGym, true);

        $fresh = $membership->fresh();
        $this->assertFalse((bool) $fresh->auto_renew);
        $this->assertSame('2026-09-24', $fresh->end_date->toDateString());
        $this->assertNull($fresh->next_billing_date);
        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
        $this->assertTrue($fresh->canAccessNow());

        // Once the paid period is over they pay at the gym; they are not let
        // in for nothing.
        Carbon::setTestNow('2026-09-26 10:00:00');
        $this->assertFalse($membership->fresh()->canAccessNow());
    }

    #[Test]
    public function moving_a_till_paid_member_onto_an_automatic_plan_charges_from_after_the_paid_period(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-09-15 10:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $this->connectGoCardless($gym);
        $automatic = $this->plan($gym, ['renewal_collection' => MembershipPlan::RENEWAL_COLLECTION_AUTOMATIC]);

        // Joined in January and paid at the till every month since. The till
        // only moves the end date, so next_billing_date is still February's.
        $membership = $this->membershipOn($plan, [
            'auto_renew' => false,
            'payment_method' => 'cash',
            'start_date' => '2026-01-01',
            'end_date' => '2026-09-30',
            'next_billing_date' => '2026-02-01',
        ], $member);

        app(MembershipService::class)->changePlan($membership, $automatic, true);

        $fresh = $membership->fresh();
        $this->assertTrue((bool) $fresh->auto_renew);
        $this->assertSame('2026-10-01', $fresh->next_billing_date->toDateString());
        // No old end date left to turn them away once it passes.
        $this->assertNull($fresh->end_date);
        // Nothing to charge yet: the portal asks for a card before the due date.
        $this->assertTrue($fresh->needsPaymentMethod());

        Carbon::setTestNow('2026-10-05 10:00:00');
        $this->assertFalse($membership->fresh()->isExpired());
    }

    #[Test]
    public function a_lapsed_till_member_moved_onto_an_automatic_plan_is_not_billed_for_the_weeks_they_had_no_cover(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-09-15 10:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $this->connectGoCardless($gym);
        $contract = $this->plan($gym, [
            'commitment_type' => MembershipPlan::COMMITMENT_CONTRACT,
            'minimum_contract_months' => 12,
        ]);

        $membership = $this->membershipOn($plan, [
            'auto_renew' => false,
            'payment_method' => 'cash',
            'start_date' => '2026-01-01',
            'end_date' => '2026-08-20',
            'next_billing_date' => '2026-02-01',
        ], $member);

        app(MembershipService::class)->changePlan($membership, $contract, true);

        $fresh = $membership->fresh();
        $this->assertTrue((bool) $fresh->auto_renew);
        $this->assertSame('2026-09-15', $fresh->next_billing_date->toDateString());
        $this->assertNull($fresh->end_date);
    }

    #[Test]
    public function pausing_a_member_who_pays_by_a_stripe_subscription_stops_it_and_keeps_their_card(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-09-15 10:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $membership = $this->membershipOn($plan, ['payment_method' => 'card', 'next_billing_date' => '2026-10-01'], $member);
        $card = $this->stripeSubscriptionProfile($membership);

        $charges = [];
        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('retrieveForDisplay')->once()->andReturn((object) [
            'id' => 'sub_WEB_1',
            'customer' => 'cus_WEB_1',
            'default_payment_method' => (object) ['id' => 'pm_WEB_1', 'object' => 'payment_method', 'type' => 'card', 'card' => (object) ['brand' => 'visa', 'last4' => '4242']],
        ]);
        $stripe->shouldReceive('cancelSubscription')->once()->with(Mockery::type(Gym::class), 'sub_WEB_1');
        $stripe->shouldReceive('chargeSavedCard')->andReturnUsing(function (Membership $charged, Payment $payment) use (&$charges): bool {
            $charges[] = [(int) $charged->id, (float) $payment->amount, $payment->scheduled_date?->toDateString()];

            return false;
        });
        $this->app->instance(StripeMemberBillingService::class, $stripe);
        $this->app->forgetInstance(MembershipRenewalChargeService::class);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-10-10'), 'Holiday');

        $this->assertSame(Membership::STATUS_PAUSED, $membership->fresh()->status);
        $this->assertSame('cancelled', $card->fresh()->subscription_status);
        // Kept, so the nightly run charges it from the resumed due date.
        $this->assertSame('pm_WEB_1', data_get($card->fresh()->metadata, 'payment_method_id'));
        $this->assertSame([], app(MembershipRenewalPreferenceService::class)->providersStillCollecting($membership->fresh()));

        // Nothing is taken while the member is away, including on the date
        // Stripe would have charged.
        Carbon::setTestNow('2026-10-01 03:00:00');
        (new ProcessBilling)->handle();
        $this->assertSame([], $charges);

        // Back on the resume date: the next charge moves on by the 25 days
        // paused.
        Carbon::setTestNow('2026-10-10 01:00:00');
        (new ResumeDuePausedMemberships)->handle();
        $resumed = $membership->fresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $resumed->status);
        $this->assertSame('2026-10-26', $resumed->next_billing_date->toDateString());

        Carbon::setTestNow('2026-10-25 03:00:00');
        (new ProcessBilling)->handle();
        $this->assertSame([], $charges);

        // The nightly run charges the kept card once, at the plan's price.
        Carbon::setTestNow('2026-10-26 03:00:00');
        (new ProcessBilling)->handle();
        $this->assertSame([[$membership->id, 30.0, '2026-10-26']], $charges);
    }

    #[Test]
    public function a_pause_goes_ahead_when_stripe_had_already_cancelled_the_subscription(): void
    {
        Carbon::setTestNow('2026-09-15 10:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $this->connectStripe($gym);
        $membership = $this->membershipOn($plan, ['payment_method' => 'card', 'next_billing_date' => '2026-10-01'], $member);
        $card = $this->stripeSubscriptionProfile($membership);

        // Cancelled in Stripe while the webhook was missed: our profile still
        // says active.
        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('retrieveForDisplay')
            ->withArgs(fn (Gym $gym, string $resource, string $id): bool => $resource === 'subscriptions' && $id === 'sub_WEB_1')
            ->andReturn((object) [
                'id' => 'sub_WEB_1',
                'status' => 'canceled',
                'customer' => 'cus_WEB_1',
                'default_payment_method' => (object) ['id' => 'pm_WEB_1', 'object' => 'payment_method', 'type' => 'card', 'card' => (object) ['brand' => 'visa', 'last4' => '4242']],
            ]);
        $stripe->shouldReceive('cancelSubscription')->once()
            ->andThrow(InvalidRequestException::factory('A canceled subscription can only update its cancellation_details and metadata.', 400));
        $this->app->instance(StripeMemberBillingService::class, $stripe);
        $this->app->forgetInstance(MembershipRenewalChargeService::class);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-10-10'), 'Holiday');

        $this->assertSame(Membership::STATUS_PAUSED, $membership->fresh()->status);
        $this->assertSame('cancelled', $card->fresh()->subscription_status);
        $this->assertSame('pm_WEB_1', data_get($card->fresh()->metadata, 'payment_method_id'));
    }

    #[Test]
    public function a_pause_refused_for_a_subscription_in_another_stripe_account_says_what_to_do(): void
    {
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $this->connectStripe($gym);
        $membership = $this->membershipOn($plan, ['payment_method' => 'card'], $member);
        $card = $this->stripeSubscriptionProfile($membership, ['payment_method_id' => 'pm_KEPT', 'card_last4' => '4242']);

        // Set up in the gym's old Stripe account: the connected one has never
        // heard of it, so trying again never works.
        $missing = InvalidRequestException::factory('No such subscription: sub_WEB_1', 404, null, null, null, 'resource_missing');
        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('cancelSubscription')->once()->andThrow($missing);
        $stripe->shouldReceive('retrieveForDisplay')->once()->andThrow($missing);
        $this->app->instance(StripeMemberBillingService::class, $stripe);
        $this->app->forgetInstance(MembershipRenewalChargeService::class);

        try {
            app(MembershipService::class)->pauseMembership($membership, now()->addDays(10), 'Holiday');
            $this->fail('The pause should have been refused.');
        } catch (MembershipException $e) {
            $this->assertStringContainsString('has not been paused', $e->getMessage());
            $this->assertStringContainsString('different Stripe account', $e->getMessage());
            $this->assertStringContainsString('support team', $e->getMessage());
            $this->assertStringNotContainsString('Try again in a few minutes', $e->getMessage());
        }

        $this->assertSame(Membership::STATUS_ACTIVE, $membership->fresh()->status);
        $this->assertSame('active', $card->fresh()->subscription_status);
    }

    #[Test]
    public function a_pause_is_refused_when_the_stripe_subscription_cannot_be_stopped(): void
    {
        [, $member, $plan] = $this->gymMemberPlan();
        $membership = $this->membershipOn($plan, ['payment_method' => 'card'], $member);
        $card = $this->stripeSubscriptionProfile($membership, ['payment_method_id' => 'pm_KEPT', 'card_last4' => '4242']);

        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('cancelSubscription')->once()->andThrow(new \RuntimeException('Stripe is down'));
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        try {
            app(MembershipService::class)->pauseMembership($membership, now()->addDays(10), 'Holiday');
            $this->fail('The pause should have been refused.');
        } catch (MembershipException $e) {
            $this->assertStringContainsString('has not been paused', $e->getMessage());
        }

        $this->assertSame(Membership::STATUS_ACTIVE, $membership->fresh()->status);
        $this->assertSame('active', $card->fresh()->subscription_status);
    }

    #[Test]
    public function a_paused_member_cannot_be_sold_a_second_membership(): void
    {
        [, $member, $plan] = $this->gymMemberPlan();
        $this->membershipOn($plan, [
            'status' => Membership::STATUS_PAUSED,
            'paused_at' => now()->subDays(3),
            'pause_resume_date' => now()->addDays(10)->toDateString(),
        ], $member);

        try {
            app(MembershipService::class)->createMembership($member->fresh(), $plan, [
                'payment_method' => 'cash',
                'activate_without_payment' => true,
            ]);
            $this->fail('A second membership should have been refused.');
        } catch (MembershipException $e) {
            $this->assertStringContainsString('paused', $e->getMessage());
        }

        $this->assertSame(1, Membership::query()->where('user_id', $member->id)->count());
    }

    #[Test]
    public function staff_cannot_send_a_paused_member_to_gocardless_for_a_second_membership(): void
    {
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $this->connectGoCardless($gym);
        $this->membershipOn($plan, [
            'status' => Membership::STATUS_PAUSED,
            'paused_at' => now()->subDays(3),
            'pause_resume_date' => now()->addDays(10)->toDateString(),
        ], $member);
        $other = User::factory()->member()->create(['gym_id' => $gym->id, 'first_name' => 'Nomembership']);
        $owner = $this->ownerOf($gym);

        // Not offered on the create page.
        $this->actingAs($owner)
            ->get(route('memberships.create'))
            ->assertOk()
            ->assertViewHas('membershipCreatePayload', function (array $payload) use ($member, $other): bool {
                $ids = collect($payload['members'])->pluck('id')->all();

                return ! in_array($member->id, $ids, true) && in_array($other->id, $ids, true);
            });

        // And refused before the member hands over their bank details.
        $this->actingAs($owner)
            ->post(route('memberships.store'), [
                'user_id' => $member->id,
                'membership_plan_id' => $plan->id,
                'payment_method' => 'direct_debit',
            ])
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'paused'));

        $this->assertSame(0, BillingIntent::query()->where('user_id', $member->id)->count());
        $this->assertSame(1, Membership::query()->where('user_id', $member->id)->count());
    }

    #[Test]
    public function a_paused_member_cannot_start_a_direct_debit_plan_in_the_member_portal(): void
    {
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $this->connectGoCardless($gym);
        $this->membershipOn($plan, [
            'status' => Membership::STATUS_PAUSED,
            'paused_at' => now()->subDays(3),
            'pause_resume_date' => now()->addDays(10)->toDateString(),
        ], $member);

        try {
            app(GoCardlessBillingService::class)->startMemberPortalPlanPurchase($gym, $member->fresh(), $plan);
            $this->fail('The purchase should have been refused.');
        } catch (MembershipException $e) {
            $this->assertStringContainsString('paused', $e->getMessage());
        }

        $this->assertSame(0, BillingIntent::query()->where('user_id', $member->id)->count());
    }

    #[Test]
    public function a_paused_membership_is_not_resumed_on_top_of_another_active_one(): void
    {
        [, $member, $plan] = $this->gymMemberPlan();
        $paused = $this->membershipOn($plan, [
            'status' => Membership::STATUS_PAUSED,
            'paused_at' => now()->subDays(3),
            'pause_resume_date' => now()->toDateString(),
        ], $member);
        $this->membershipOn($plan, [], $member);

        try {
            app(MembershipService::class)->resumeMembership($paused);
            $this->fail('The resume should have been refused.');
        } catch (MembershipException $e) {
            $this->assertStringContainsString('another active membership', $e->getMessage());
        }

        $this->assertSame(Membership::STATUS_PAUSED, $paused->fresh()->status);
    }

    #[Test]
    public function a_day_pass_bought_during_a_pause_does_not_keep_the_membership_paused(): void
    {
        Carbon::setTestNow('2026-09-15 10:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $dayPass = $this->plan($gym, ['commitment_type' => MembershipPlan::COMMITMENT_ONE_OFF, 'price' => 8, 'duration_days' => 1]);
        $paused = $this->membershipOn($plan, [
            'status' => Membership::STATUS_PAUSED,
            'paused_at' => now()->subDays(10),
            'pause_resume_date' => now()->toDateString(),
        ], $member);
        // A day pass sold at the till while it was paused: it bills nothing
        // after today, so it does not stop the pause ending on its date.
        $this->membershipOn($dayPass, [
            'auto_renew' => false,
            'end_date' => now()->toDateString(),
            'next_billing_date' => null,
        ], $member);

        $this->assertFalse(app(MembershipService::class)->resumeBlockedByAnotherMembership($paused));

        (new ResumeDuePausedMemberships)->handle();

        $this->assertSame(Membership::STATUS_ACTIVE, $paused->fresh()->status);
    }

    #[Test]
    public function a_pause_that_cannot_end_is_shown_to_staff_once(): void
    {
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $paused = $this->membershipOn($plan, [
            'status' => Membership::STATUS_PAUSED,
            'paused_at' => now()->subDays(3),
            'pause_resume_date' => now()->toDateString(),
        ], $member);
        // Sold at the till while it was paused, money already taken.
        $this->membershipOn($plan, [], $member);

        (new ResumeDuePausedMemberships)->handle();
        (new ResumeDuePausedMemberships)->handle();

        $this->assertSame(Membership::STATUS_PAUSED, $paused->fresh()->status);

        $entries = AuditLog::query()
            ->withoutGlobalScopes()
            ->where('auditable_type', Membership::class)
            ->where('auditable_id', $paused->id)
            ->get();
        $this->assertCount(1, $entries);
        $this->assertTrue((bool) data_get($entries->first()->new_values, 'resume_blocked'));

        // The membership page says why it is still paused.
        $owner = $this->ownerOf($gym);
        $this->actingAs($owner)
            ->get(route('memberships.show', $paused))
            ->assertOk()
            ->assertViewHas('membershipShowPayload', function (array $payload): bool {
                return str_contains($payload['membership']['statusNote'], 'another active membership')
                    && collect($payload['timeline'])->contains(fn (array $event): bool => str_contains((string) $event['detail'], 'Not resumed'));
            });
    }

    #[Test]
    public function turning_automatic_renewal_back_on_after_an_end_of_period_cancel_keeps_the_member_and_charges_them(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-09-15 10:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $membership = $this->membershipOn($plan, ['payment_method' => 'card', 'next_billing_date' => '2026-10-01'], $member);
        $this->savedCard($membership);
        $charged = $this->recordSavedCardCharges();

        app(MembershipService::class)->cancelMembership($membership, 'Moving away');
        $cancelled = $membership->fresh();
        $this->assertNotNull($cancelled->cancelled_at);
        $this->assertFalse(app(MembershipRenewalPreferenceService::class)->shouldAskAtKiosk($cancelled));

        // The member cannot undo a cancellation staff made, either way: they
        // are told it ends on its date and to ask at reception.
        foreach ([Membership::RENEWAL_MODE_AT_GYM, Membership::RENEWAL_MODE_AUTOMATIC] as $mode) {
            try {
                app(MembershipRenewalPreferenceService::class)
                    ->setMode($membership->fresh(), $mode, MembershipRenewalPreferenceService::SOURCE_MEMBER_PORTAL);
                $this->fail('The member portal should have been refused.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('ends on 30 Sep 2026', $e->errors()['mode'][0]);
                $this->assertStringContainsString('Ask at reception', $e->errors()['mode'][0]);
            }
        }
        $this->assertNotNull($membership->fresh()->cancellation_requested_at);

        // The portal says so instead of offering a choice it would refuse.
        $panel = app(MemberBillingPayload::class)->build($member->fresh())['renewal'];
        $this->assertFalse($panel['can_choose']);
        $this->assertStringContainsString('ends on 30 Sep 2026', $panel['locked_reason']);

        // The member changes their mind and staff turn automatic renewal back
        // on, and are told that takes the cancellation back.
        $owner = $this->ownerOf($gym);
        $this->actingAs($owner)
            ->postJson(route('memberships.auto-renew', $membership), ['auto_renew' => true])
            ->assertOk()
            ->assertJsonPath('cancellationWithdrawn', true)
            ->assertJsonPath('message', 'Cancellation withdrawn. Auto-renew enabled; the member will be charged on 1 Oct 2026.');

        $fresh = $membership->fresh();
        $this->assertTrue((bool) $fresh->auto_renew);
        $this->assertSame('2026-10-01', $fresh->next_billing_date->toDateString());
        $this->assertNull($fresh->end_date);
        $this->assertNull($fresh->cancelled_at);
        $this->assertNull($fresh->cancellation_requested_at);
        $this->assertNull($fresh->cancellation_reason);

        // What was cleared from the membership is kept, with who took it back.
        $audit = AuditLog::query()
            ->where('auditable_type', Membership::class)
            ->where('auditable_id', $membership->id)
            ->where('event', AuditLog::EVENT_MEMBERSHIP_CHANGE)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('Moving away', $audit->old_values['cancellation_reason']);
        $this->assertSame('2026-09-30', $audit->old_values['end_date']);
        $this->assertSame($owner->id, (int) $audit->user_id);

        // The nightly run takes the payment on the due date.
        Carbon::setTestNow('2026-10-01 03:00:00');
        (new ProcessBilling)->handle();

        $this->assertSame([$membership->id], $charged->ids);
    }

    #[Test]
    public function a_plan_change_booked_before_an_end_of_period_cancel_does_not_keep_the_membership_going(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-09-15 10:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $this->connectGoCardless($gym);
        $contract = $this->plan($gym, [
            'commitment_type' => MembershipPlan::COMMITMENT_CONTRACT,
            'minimum_contract_months' => 12,
        ]);
        $membership = $this->membershipOn($plan, ['payment_method' => 'card', 'next_billing_date' => '2026-10-01'], $member);
        $this->savedCard($membership);
        $charged = $this->recordSavedCardCharges();

        // Staff book a move onto a 12-month contract from the next period,
        // then the member cancels at the end of this one.
        app(MembershipService::class)->changePlan($membership, $contract, false);
        $this->assertSame('2026-10-01', $membership->fresh()->plan_change_effective_date->toDateString());

        app(MembershipService::class)->cancelMembership($membership->fresh(), 'Moving away');
        $this->assertNull($membership->fresh()->pending_plan_id);

        // A change booked before this release is still on the row.
        $membership->fresh()->forceFill([
            'pending_plan_id' => $contract->id,
            'plan_change_effective_date' => '2026-10-01',
        ])->save();

        // The cancellation date: the nightly run makes due plan changes, then
        // charges.
        Carbon::setTestNow('2026-10-01 03:00:00');
        (new ProcessBilling)->handle();

        $fresh = $membership->fresh();
        $this->assertSame($plan->id, (int) $fresh->membership_plan_id);
        $this->assertNull($fresh->pending_plan_id);
        $this->assertFalse((bool) $fresh->auto_renew);
        $this->assertSame('2026-09-30', $fresh->end_date->toDateString());
        $this->assertNull($fresh->next_billing_date);
        $this->assertSame([], $charged->ids);
        $this->assertSame(0, Payment::query()->where('membership_id', $membership->id)->count());

        // It ends: not let in, and not counted as overdue.
        Carbon::setTestNow('2026-10-02 10:00:00');
        $this->assertTrue($membership->fresh()->isExpired());
        $this->assertFalse($membership->fresh()->canAccessNow());
    }

    #[Test]
    public function staff_cannot_move_a_cancelled_member_onto_a_plan_that_renews_by_itself(): void
    {
        Carbon::setTestNow('2026-09-15 10:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $this->connectGoCardless($gym);
        $automatic = $this->plan($gym, ['renewal_collection' => MembershipPlan::RENEWAL_COLLECTION_AUTOMATIC]);
        $cheaper = $this->plan($gym, ['price' => 25]);
        $membership = $this->membershipOn($plan, [
            'auto_renew' => false,
            'end_date' => '2026-09-30',
            'next_billing_date' => null,
            'cancelled_at' => '2026-10-01 00:00:00',
            'cancellation_requested_at' => '2026-09-10 10:00:00',
            'cancellation_reason' => 'Moving away',
        ], $member);

        foreach ([[$automatic, true], [$cheaper, false]] as [$newPlan, $immediate]) {
            try {
                app(MembershipService::class)->changePlan($membership->fresh(), $newPlan, $immediate);
                $this->fail('The plan change should have been refused.');
            } catch (MembershipException $e) {
                $this->assertStringContainsString('ends on 30 Sep 2026', $e->getMessage());
            }
        }

        $fresh = $membership->fresh();
        $this->assertSame($plan->id, (int) $fresh->membership_plan_id);
        $this->assertNull($fresh->pending_plan_id);
        $this->assertFalse((bool) $fresh->auto_renew);

        // A plan that does not renew by itself can still be given now; the
        // membership still ends on its date.
        app(MembershipService::class)->changePlan($membership->fresh(), $cheaper, true);

        $fresh = $membership->fresh();
        $this->assertSame($cheaper->id, (int) $fresh->membership_plan_id);
        $this->assertFalse((bool) $fresh->auto_renew);
        $this->assertSame('2026-09-30', $fresh->end_date->toDateString());
        $this->assertNull($fresh->next_billing_date);
        $this->assertNotNull($fresh->cancellation_requested_at);
    }

    #[Test]
    public function staff_can_take_back_a_cancellation_on_a_plan_that_always_renews_automatically(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-09-15 10:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan(['renewal_collection' => MembershipPlan::RENEWAL_COLLECTION_AUTOMATIC]);
        $membership = $this->membershipOn($plan, ['payment_method' => 'card', 'next_billing_date' => '2026-10-01'], $member);
        $this->savedCard($membership);
        $charged = $this->recordSavedCardCharges();

        app(MembershipService::class)->cancelMembership($membership, 'Moving away');
        $this->assertTrue($membership->fresh()->hasScheduledCancellation());

        // The plan locks the renewal switch, but staff still get it, because
        // turning it on puts back the automatic renewal the plan asks for.
        $owner = $this->ownerOf($gym);
        $this->actingAs($owner)
            ->get(route('memberships.show', $membership))
            ->assertOk()
            ->assertViewHas('membershipShowPayload', fn (array $payload): bool => $payload['permissions']['canToggleAutoRenew'] === true);

        // Only staff: the member is still told to ask at reception.
        try {
            app(MembershipRenewalPreferenceService::class)
                ->setMode($membership->fresh(), Membership::RENEWAL_MODE_AUTOMATIC, MembershipRenewalPreferenceService::SOURCE_MEMBER_PORTAL);
            $this->fail('The member portal should have been refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('always paid automatically', $e->errors()['mode'][0]);
        }

        // Paying at the gym stays locked for staff too.
        try {
            app(MembershipRenewalPreferenceService::class)
                ->setMode($membership->fresh(), Membership::RENEWAL_MODE_AT_GYM, MembershipRenewalPreferenceService::SOURCE_STAFF);
            $this->fail('Paying at the gym should have been refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('always paid automatically', $e->errors()['mode'][0]);
        }

        $this->actingAs($owner)
            ->postJson(route('memberships.auto-renew', $membership), ['auto_renew' => true])
            ->assertOk()
            ->assertJsonPath('cancellationWithdrawn', true)
            ->assertJsonPath('message', 'Cancellation withdrawn. Auto-renew enabled; the member will be charged on 1 Oct 2026.');

        $fresh = $membership->fresh();
        $this->assertTrue((bool) $fresh->auto_renew);
        $this->assertNull($fresh->cancellation_requested_at);
        $this->assertNull($fresh->end_date);
        $this->assertSame('2026-10-01', $fresh->next_billing_date->toDateString());

        // The switch is locked again once the plan's own mode is back.
        $this->assertFalse(app(MembershipRenewalPreferenceService::class)->staffCanWithdrawCancellation($fresh));
        $this->actingAs($owner)
            ->get(route('memberships.show', $membership))
            ->assertViewHas('membershipShowPayload', fn (array $payload): bool => $payload['permissions']['canToggleAutoRenew'] === false);

        Carbon::setTestNow('2026-10-01 03:00:00');
        (new ProcessBilling)->handle();

        $this->assertSame([$membership->id], $charged->ids);
    }

    #[Test]
    public function a_cancelled_member_on_a_plan_always_paid_at_the_gym_is_not_sent_to_a_locked_switch(): void
    {
        Carbon::setTestNow('2026-09-15 10:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan(['renewal_collection' => MembershipPlan::RENEWAL_COLLECTION_AT_GYM]);
        $this->connectGoCardless($gym);
        $automatic = $this->plan($gym, ['renewal_collection' => MembershipPlan::RENEWAL_COLLECTION_AUTOMATIC]);
        $membership = $this->membershipOn($plan, [
            'auto_renew' => false,
            'end_date' => '2026-09-30',
            'next_billing_date' => null,
            'cancelled_at' => '2026-10-01 00:00:00',
            'cancellation_requested_at' => '2026-09-10 10:00:00',
            'cancellation_reason' => 'Moving away',
        ], $member);

        $this->assertFalse(app(MembershipRenewalPreferenceService::class)->staffCanWithdrawCancellation($membership));

        try {
            app(MembershipRenewalPreferenceService::class)
                ->setMode($membership->fresh(), Membership::RENEWAL_MODE_AUTOMATIC, MembershipRenewalPreferenceService::SOURCE_STAFF);
            $this->fail('Automatic renewal should have been refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('always paid at the gym', $e->errors()['mode'][0]);
        }

        try {
            app(MembershipService::class)->changePlan($membership->fresh(), $automatic, true);
            $this->fail('The plan change should have been refused.');
        } catch (MembershipException $e) {
            $this->assertStringContainsString('ends on 30 Sep 2026', $e->getMessage());
            $this->assertStringContainsString('sell them a new membership once this one ends', $e->getMessage());
            $this->assertStringNotContainsString('turn auto-renew back on', $e->getMessage());
        }

        $fresh = $membership->fresh();
        $this->assertSame($plan->id, (int) $fresh->membership_plan_id);
        $this->assertNotNull($fresh->cancellation_requested_at);
    }

    #[Test]
    public function a_scheduled_move_onto_a_pay_at_the_gym_plan_ends_the_paid_period(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-09-15 10:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $atGym = $this->plan($gym, ['renewal_collection' => MembershipPlan::RENEWAL_COLLECTION_AT_GYM]);
        $membership = $this->membershipOn($plan, ['payment_method' => 'card', 'next_billing_date' => '2026-09-25'], $member);
        $this->savedCard($membership);
        $charged = $this->recordSavedCardCharges();

        app(MembershipService::class)->changePlan($membership, $atGym, false);

        Carbon::setTestNow('2026-09-25 03:00:00');
        (new ProcessBilling)->handle();

        $fresh = $membership->fresh();
        $this->assertSame($atGym->id, (int) $fresh->membership_plan_id);
        $this->assertFalse((bool) $fresh->auto_renew);
        // Paid up to the day before it was due; from then on it is paid at
        // the gym, not left open for ever.
        $this->assertSame('2026-09-24', $fresh->end_date->toDateString());
        $this->assertNull($fresh->next_billing_date);
        $this->assertSame([], $charged->ids);
        $this->assertFalse($fresh->canAccessNow());
    }

    #[Test]
    public function a_till_sale_already_paid_for_still_gives_a_paused_member_their_membership(): void
    {
        [, $member, $plan] = $this->gymMemberPlan();
        $paused = $this->membershipOn($plan, [
            'status' => Membership::STATUS_PAUSED,
            'paused_at' => now()->subDays(3),
            'pause_resume_date' => now()->addDays(10)->toDateString(),
        ], $member);

        // The till has taken the money before the membership is made, so it
        // must not be refused, or the member paid for nothing.
        $sold = app(MembershipService::class)->createMembership($member->fresh(), $plan, [
            'start_date' => now(),
            'payment_method' => 'cash',
            'auto_renew' => false,
            'paid_via_pos' => true,
        ]);

        $this->assertSame(Membership::STATUS_ACTIVE, $sold->status);

        // The paused one then stays paused rather than billing on top.
        try {
            app(MembershipService::class)->resumeMembership($paused->fresh());
            $this->fail('The resume should have been refused.');
        } catch (MembershipException $e) {
            $this->assertStringContainsString('another active membership', $e->getMessage());
        }
        $this->assertSame(Membership::STATUS_PAUSED, $paused->fresh()->status);
    }

    #[Test]
    public function a_contract_renewal_is_charged_at_the_signed_price_after_the_plan_price_goes_up(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-10-01 03:00:00');
        [, $member, $plan] = $this->gymMemberPlan([
            'price' => 30,
            'commitment_type' => MembershipPlan::COMMITMENT_CONTRACT,
            'minimum_contract_months' => 12,
        ]);
        $membership = $this->membershipOn($plan, [
            'payment_method' => 'card',
            'price_paid' => 30,
            'start_date' => '2026-06-01',
            'contract_ends_at' => '2027-06-01',
            'next_billing_date' => '2026-10-01',
        ], $member);
        $this->savedCard($membership);

        $plan->update(['price' => 35]);

        // The portal quotes the price that will be taken.
        $panel = app(MemberBillingPayload::class)->build($member->fresh())['renewal'];
        $this->assertStringContainsString('30.00', implode(' ', $panel['summary']));

        $amounts = [];
        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('chargeSavedCard')->andReturnUsing(function (Membership $membership, Payment $payment) use (&$amounts): bool {
            $amounts[] = (float) $payment->amount;

            return false;
        });
        $this->app->instance(StripeMemberBillingService::class, $stripe);
        $this->app->forgetInstance(MembershipRenewalChargeService::class);

        app(MembershipRenewalChargeService::class)->chargeDueMembership($membership->fresh());
        $this->assertSame([30.0], $amounts);

        // A price cut still reaches them.
        $plan->update(['price' => 25]);
        $membership->forceFill(['next_billing_date' => '2026-10-01'])->save();
        Payment::query()->where('membership_id', $membership->id)->delete();

        app(MembershipRenewalChargeService::class)->chargeDueMembership($membership->fresh());
        $this->assertSame([30.0, 25.0], $amounts);

        // Once the term is up, the plan's price is charged.
        $plan->update(['price' => 35]);
        $membership->forceFill(['next_billing_date' => '2026-10-01', 'contract_ends_at' => '2026-09-01'])->save();
        Payment::query()->where('membership_id', $membership->id)->delete();

        app(MembershipRenewalChargeService::class)->chargeDueMembership($membership->fresh());
        $this->assertSame([30.0, 25.0, 35.0], $amounts);
    }

    #[Test]
    public function a_rolling_renewal_is_charged_at_the_plans_current_price(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-10-01 03:00:00');
        [, $member, $plan] = $this->gymMemberPlan(['price' => 30]);
        $membership = $this->membershipOn($plan, [
            'payment_method' => 'card',
            'price_paid' => 30,
            'next_billing_date' => '2026-10-01',
        ], $member);
        $this->savedCard($membership);
        $plan->update(['price' => 35]);
        $charged = $this->recordSavedCardCharges();

        app(MembershipRenewalChargeService::class)->chargeDueMembership($membership->fresh());

        $this->assertSame([35.0], $charged->amounts);
    }

    #[Test]
    public function a_missed_contract_renewal_with_nothing_on_file_is_recorded_at_the_signed_price(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-10-01 03:00:00');
        [, $member, $plan] = $this->gymMemberPlan([
            'price' => 30,
            'commitment_type' => MembershipPlan::COMMITMENT_CONTRACT,
            'minimum_contract_months' => 12,
        ]);
        $membership = $this->membershipOn($plan, [
            'payment_method' => 'card',
            'price_paid' => 30,
            'start_date' => '2026-06-01',
            'contract_ends_at' => '2027-06-01',
            'next_billing_date' => '2026-10-01',
        ], $member);
        $plan->update(['price' => 35]);

        $outcome = app(MembershipRenewalChargeService::class)->chargeDueMembership($membership->fresh());

        $this->assertSame(MembershipRenewalChargeService::OUTCOME_NO_METHOD, $outcome);
        // Retried at this amount once a card is saved.
        $this->assertSame(30.0, (float) Payment::query()->where('membership_id', $membership->id)->value('amount'));
    }

    #[Test]
    public function the_repair_ends_memberships_left_free_or_uncharged_by_the_old_code(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-09-27 10:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $atGym = $this->plan($gym, ['renewal_collection' => MembershipPlan::RENEWAL_COLLECTION_AT_GYM]);
        $complimentary = $this->plan($gym, ['renewal_collection' => MembershipPlan::RENEWAL_COLLECTION_AT_GYM, 'price' => 0]);

        // Moved onto a pay-at-the-gym plan with no end date: in for ever.
        $free = $this->membershipOn($atGym, [
            'auto_renew' => false,
            'end_date' => null,
            'next_billing_date' => '2026-10-15',
            'plan_changed_at' => '2026-09-01 10:00:00',
        ], $member);
        // The same, long ago: gets a week to pay, not a lapse months back.
        $freeLongAgo = $this->membershipOn($atGym, [
            'auto_renew' => false,
            'end_date' => null,
            'next_billing_date' => '2026-06-05',
            'plan_changed_at' => '2026-05-20 10:00:00',
        ]);
        // Moved onto a plan that costs nothing: access for nothing may be
        // what the gym meant, so it is left alone.
        $onComplimentary = $this->membershipOn($complimentary, [
            'auto_renew' => false,
            'end_date' => null,
            'next_billing_date' => '2026-06-05',
            'plan_changed_at' => '2026-05-20 10:00:00',
        ]);
        // Cancelled at the end of the period, then set back to automatic by a
        // plan change (nobody chose it after the cancellation).
        $uncharged = $this->membershipOn($plan, [
            'auto_renew' => true,
            'end_date' => null,
            'next_billing_date' => '2026-10-01',
            'cancelled_at' => '2026-10-01 00:00:00',
            'cancellation_requested_at' => '2026-09-10 10:00:00',
        ]);
        // The same, turned back on by the member in the portal: staff did
        // not take the cancellation back, so it ends.
        $memberChose = $this->membershipOn($plan, [
            'auto_renew' => true,
            'end_date' => null,
            'next_billing_date' => '2026-10-01',
            'cancelled_at' => '2026-10-01 00:00:00',
            'cancellation_requested_at' => '2026-09-10 10:00:00',
            'renewal_preference_source' => MembershipRenewalPreferenceService::SOURCE_MEMBER_PORTAL,
            'renewal_preference_asked_at' => '2026-09-12 10:00:00',
        ]);
        // Staff turned it back on after cancelling: the member is staying.
        // The cancellation is withdrawn and the due date they were given is
        // kept.
        $staffKept = $this->membershipOn($plan, [
            'payment_method' => 'card',
            'auto_renew' => true,
            'end_date' => null,
            'next_billing_date' => '2026-10-01',
            'cancelled_at' => '2026-10-01 00:00:00',
            'cancellation_requested_at' => '2026-09-10 10:00:00',
            'cancellation_reason' => 'Moving away',
            'renewal_preference_source' => MembershipRenewalPreferenceService::SOURCE_STAFF,
            'renewal_preference_asked_at' => '2026-09-12 10:00:00',
        ]);
        $this->savedCard($staffKept);
        // Staff kept it, but there is nothing on file to charge: the member
        // is asked to add a card or Direct Debit before the due date.
        $staffKeptNoMethod = $this->membershipOn($plan, [
            'payment_method' => 'card',
            'auto_renew' => true,
            'end_date' => null,
            'next_billing_date' => '2026-10-02',
            'cancelled_at' => '2026-10-02 00:00:00',
            'cancellation_requested_at' => '2026-09-10 10:00:00',
            'renewal_preference_source' => MembershipRenewalPreferenceService::SOURCE_STAFF,
            'renewal_preference_asked_at' => '2026-09-12 10:00:00',
        ]);
        // Staff kept it too, but its due date has passed: nothing is charged
        // to catch up, so it ends on its last paid day.
        $staffKeptLapsed = $this->membershipOn($plan, [
            'auto_renew' => true,
            'end_date' => null,
            'next_billing_date' => '2026-09-20',
            'cancelled_at' => '2026-09-20 00:00:00',
            'cancellation_requested_at' => '2026-09-01 10:00:00',
            'renewal_preference_source' => MembershipRenewalPreferenceService::SOURCE_STAFF,
            'renewal_preference_asked_at' => '2026-09-05 10:00:00',
        ]);
        // Left alone: a normal automatic member, and a pay-at-gym one with dates.
        $normal = $this->membershipOn($plan, ['next_billing_date' => '2026-10-03']);
        $paidAtGym = $this->membershipOn($atGym, ['auto_renew' => false, 'end_date' => '2026-10-10', 'next_billing_date' => '2026-02-01']);

        // Also cancelled then set back to automatic, but still being paid for:
        // ending them would turn the member away while the money is taken.
        $stillCollecting = $this->membershipOn($plan, [
            'auto_renew' => true,
            'end_date' => null,
            'next_billing_date' => '2026-10-01',
            'cancelled_at' => '2026-10-01 00:00:00',
            'cancellation_requested_at' => '2026-09-10 10:00:00',
        ]);
        $this->directDebitProfile($stillCollecting);
        $paidSince = $this->membershipOn($plan, [
            'auto_renew' => true,
            'end_date' => null,
            'next_billing_date' => '2026-10-20',
            'cancelled_at' => '2026-09-20 00:00:00',
            'cancellation_requested_at' => '2026-09-05 10:00:00',
        ]);
        Payment::factory()->create([
            'gym_id' => $paidSince->gym_id,
            'user_id' => $paidSince->user_id,
            'membership_id' => $paidSince->id,
            'status' => 'succeeded',
            'created_at' => '2026-09-20 03:00:00',
        ]);

        // Moved onto a pay-at-the-gym plan by code that did not stop the
        // Direct Debit: the member still pays every month, and ending the
        // membership would turn them away while the money is still taken.
        $movedStillCollecting = $this->membershipOn($atGym, [
            'auto_renew' => false,
            'end_date' => null,
            'next_billing_date' => '2026-10-10',
            'plan_changed_at' => '2026-09-12 10:00:00',
        ]);
        $this->directDebitProfile($movedStillCollecting);
        // The same with only the subscription id left on the membership.
        $movedSubscriptionOnMembership = $this->membershipOn($atGym, [
            'auto_renew' => false,
            'end_date' => null,
            'next_billing_date' => '2026-10-11',
            'plan_changed_at' => '2026-09-12 10:00:00',
            'gocardless_subscription_id' => 'SB_OLD_1',
        ]);
        // Moved, and paid for since the move.
        $movedPaidSince = $this->membershipOn($atGym, [
            'auto_renew' => false,
            'end_date' => null,
            'next_billing_date' => '2026-10-12',
            'plan_changed_at' => '2026-09-08 10:00:00',
        ]);
        Payment::factory()->create([
            'gym_id' => $movedPaidSince->gym_id,
            'user_id' => $movedPaidSince->user_id,
            'membership_id' => $movedPaidSince->id,
            'status' => 'succeeded',
            'created_at' => '2026-09-12 03:00:00',
        ]);

        // Moved on the member edit page, which also writes a zero-amount cash
        // row as a record of the change. That is not money, so it still ends.
        $movedWithRecordOnly = $this->membershipOn($atGym, [
            'auto_renew' => false,
            'end_date' => null,
            'next_billing_date' => '2026-10-15',
            'plan_changed_at' => '2026-09-01 10:00:00',
        ]);
        Payment::factory()->create([
            'gym_id' => $movedWithRecordOnly->gym_id,
            'user_id' => $movedWithRecordOnly->user_id,
            'membership_id' => $movedWithRecordOnly->id,
            'amount' => 0,
            'payment_method' => 'cash',
            'status' => 'succeeded',
            'created_at' => '2026-09-01 10:00:05',
        ]);

        $migration = require database_path('migrations/2026_09_27_170000_end_pay_at_gym_plan_changes_and_cancelled_renewals.php');
        $migration->up();
        $migration->up();
        // The copy for gyms on their own database does the same, and nothing more.
        $tenantCopy = require database_path('migrations/tenant/2026_09_27_170000_end_pay_at_gym_plan_changes_and_cancelled_renewals.php');
        $tenantCopy->up();

        $history = fn (Membership $membership) => AuditLog::query()
            ->withoutGlobalScopes()
            ->where('auditable_type', Membership::class)
            ->where('auditable_id', $membership->id)
            ->where('event', AuditLog::EVENT_MEMBERSHIP_CHANGE)
            ->get();

        foreach ([$stillCollecting, $paidSince] as $leftAlone) {
            $this->assertTrue((bool) $leftAlone->fresh()->auto_renew);
            $this->assertNull($leftAlone->fresh()->end_date);
            $this->assertNotNull($leftAlone->fresh()->cancellation_requested_at);
            // Staff are asked to look, once, however often it runs.
            $this->assertCount(1, $history($leftAlone));
            $this->assertStringContainsString('may still be paid for', $history($leftAlone)->first()->notes);
        }

        foreach ([
            [$movedStillCollecting, '2026-10-10'],
            [$movedSubscriptionOnMembership, '2026-10-11'],
            [$movedPaidSince, '2026-10-12'],
        ] as [$leftAlone, $nextDue]) {
            $fresh = $leftAlone->fresh();
            $this->assertFalse((bool) $fresh->auto_renew);
            $this->assertNull($fresh->end_date);
            $this->assertSame($nextDue, $fresh->next_billing_date->toDateString());
            // Staff are asked to look, once, however often it runs.
            $this->assertCount(1, $history($leftAlone));
            $this->assertStringContainsString('may still be paid for', $history($leftAlone)->first()->notes);
            $this->assertStringContainsString('move them back to a plan that renews automatically', $history($leftAlone)->first()->notes);
        }

        $this->assertSame('2026-10-14', $free->fresh()->end_date->toDateString());
        $this->assertSame('2026-10-14', $movedWithRecordOnly->fresh()->end_date->toDateString());
        $this->assertNull($movedWithRecordOnly->fresh()->next_billing_date);
        $this->assertNull($free->fresh()->next_billing_date);
        $this->assertSame('2026-10-04', $freeLongAgo->fresh()->end_date->toDateString());
        $this->assertNull($onComplimentary->fresh()->end_date);
        $this->assertSame('2026-06-05', $onComplimentary->fresh()->next_billing_date->toDateString());
        $this->assertCount(0, $history($onComplimentary));

        foreach ([$free, $freeLongAgo] as $ended) {
            $this->assertCount(1, $history($ended));
            $this->assertStringContainsString('ends on', $history($ended)->first()->notes);
        }
        $this->assertStringContainsString('14 Oct 2026', $history($free)->first()->notes);

        foreach ([$uncharged, $memberChose] as $ended) {
            $this->assertFalse((bool) $ended->fresh()->auto_renew);
            $this->assertSame('2026-09-30', $ended->fresh()->end_date->toDateString());
            $this->assertNull($ended->fresh()->next_billing_date);
            $this->assertCount(1, $history($ended));
            $this->assertStringContainsString('Turn auto-renew on before then', $history($ended)->first()->notes);
        }

        $this->assertFalse((bool) $staffKeptLapsed->fresh()->auto_renew);
        $this->assertSame('2026-09-19', $staffKeptLapsed->fresh()->end_date->toDateString());
        $this->assertStringContainsString('Sell a new membership', $history($staffKeptLapsed)->first()->notes);

        $kept = $staffKept->fresh();
        $this->assertTrue((bool) $kept->auto_renew);
        $this->assertSame('2026-10-01', $kept->next_billing_date->toDateString());
        $this->assertNull($kept->end_date);
        $this->assertNull($kept->cancelled_at);
        $this->assertNull($kept->cancellation_requested_at);
        $this->assertNull($kept->cancellation_reason);
        $this->assertCount(1, $history($staffKept));
        $this->assertSame('Moving away', $history($staffKept)->first()->old_values['cancellation_reason']);
        $this->assertStringContainsString('Cancellation withdrawn', $history($staffKept)->first()->notes);
        $this->assertStringNotContainsString('no card or Direct Debit', $history($staffKept)->first()->notes);
        $this->assertSame(Membership::BILLING_OK, $kept->billing_state);

        $keptNoMethod = $staffKeptNoMethod->fresh();
        $this->assertTrue((bool) $keptNoMethod->auto_renew);
        $this->assertNull($keptNoMethod->cancellation_requested_at);
        $this->assertSame('2026-10-02', $keptNoMethod->next_billing_date->toDateString());
        $this->assertSame(Membership::BILLING_PAYMENT_METHOD_REQUIRED, $keptNoMethod->billing_state);
        $this->assertCount(1, $history($staffKeptNoMethod));
        $this->assertStringContainsString('no card or Direct Debit on file', $history($staffKeptNoMethod)->first()->notes);

        $this->assertTrue((bool) $normal->fresh()->auto_renew);
        $this->assertSame('2026-10-03', $normal->fresh()->next_billing_date->toDateString());
        $this->assertSame('2026-10-10', $paidAtGym->fresh()->end_date->toDateString());
        $this->assertSame('2026-02-01', $paidAtGym->fresh()->next_billing_date->toDateString());
        $this->assertCount(0, $history($normal));

        // The one staff kept is charged on its due date; the ones that ended
        // are not.
        $charged = $this->recordSavedCardCharges();
        Carbon::setTestNow('2026-10-01 03:00:00');
        (new ProcessBilling)->handle();

        $this->assertSame([$staffKept->id], $charged->ids);
        $this->assertSame([30.0], $charged->amounts);
    }

    #[Test]
    public function a_pause_goes_ahead_when_gocardless_had_already_stopped_the_direct_debit(): void
    {
        Carbon::setTestNow('2026-09-15 10:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $this->connectGoCardless($gym);
        $membership = $this->membershipOn($plan, [
            'next_billing_date' => '2026-10-01',
            'gocardless_subscription_id' => 'SB_STAFF_1',
        ], $member);
        $profile = $this->directDebitProfile($membership);

        // Cancelled in the gym's GoCardless dashboard and the webhook never
        // reached us: our profile still says active, and GoCardless refuses a
        // second cancel. Trying again would never work.
        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()
            ->andThrow($this->goCardlessError(InvalidStateException::class, 422, 'invalid_state', 'cancellation_failed'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-10-10'), 'Holiday');

        $this->assertSame(Membership::STATUS_PAUSED, $membership->fresh()->status);
        $this->assertNull($membership->fresh()->gocardless_subscription_id);
        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
        // It was not stopped for the pause, so nothing starts it again after.
        $this->assertArrayNotHasKey('subscription_stopped_for_pause', $profile->fresh()->metadata ?? []);

        Carbon::setTestNow('2026-10-10 09:00:00');
        app(MembershipService::class)->resumeMembership($membership->fresh());

        $this->assertSame(Membership::STATUS_ACTIVE, $membership->fresh()->status);
        $this->assertArrayNotHasKey(MembershipService::SUBSCRIPTION_RESTART_PENDING, $profile->fresh()->metadata ?? []);
    }

    #[Test]
    public function a_pause_gocardless_refuses_for_good_tells_staff_what_to_do_instead_of_trying_again(): void
    {
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $membership = $this->membershipOn($plan, [], $member);
        $profile = $this->directDebitProfile($membership);

        // The gym is not connected to GoCardless any more.
        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()
            ->andThrow(new \RuntimeException('GoCardless is not connected for this gym.'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        try {
            app(MembershipService::class)->pauseMembership($membership, now()->addDays(10), 'Holiday');
            $this->fail('The pause should have been refused.');
        } catch (MembershipException $e) {
            $this->assertStringContainsString('has not been paused', $e->getMessage());
            $this->assertStringContainsString('GoCardless is not connected', $e->getMessage());
            $this->assertStringNotContainsString('Try again in a few minutes', $e->getMessage());
        }

        // Connected, but the subscription is in another GoCardless account.
        $this->connectGoCardless($gym);
        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()
            ->andThrow($this->goCardlessError(InvalidApiUsageException::class, 404, 'invalid_api_usage', 'resource_not_found'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        try {
            app(MembershipService::class)->pauseMembership($membership->fresh(), now()->addDays(10), 'Holiday');
            $this->fail('The pause should have been refused.');
        } catch (MembershipException $e) {
            $this->assertStringContainsString('has not been paused', $e->getMessage());
            $this->assertStringContainsString('different GoCardless account', $e->getMessage());
            $this->assertStringContainsString('support team', $e->getMessage());
            $this->assertStringNotContainsString('Try again in a few minutes', $e->getMessage());
        }

        $this->assertSame(Membership::STATUS_ACTIVE, $membership->fresh()->status);
        $this->assertSame('active', $profile->fresh()->subscription_status);
    }

    #[Test]
    public function a_booked_change_to_the_plan_the_member_is_already_on_changes_nothing(): void
    {
        Carbon::setTestNow('2026-09-27 10:00:00');
        [$gym, $member, $contract] = $this->gymMemberPlan([
            'commitment_type' => MembershipPlan::COMMITMENT_CONTRACT,
            'minimum_contract_months' => 12,
        ]);
        $membership = $this->membershipOn($contract, [
            'start_date' => '2026-03-01',
            'contract_ends_at' => '2027-03-01',
            'next_billing_date' => '2026-10-01',
            'pending_plan_id' => $contract->id,
            'plan_change_effective_date' => '2026-10-01',
        ], $member);
        $profile = $this->directDebitProfile($membership);

        // Made by the nightly run, it restarted the contract from today.
        $this->assertSame(0, app(MembershipService::class)->applyDuePendingPlanChanges((int) $gym->id));

        $fresh = $membership->fresh();
        $this->assertNull($fresh->pending_plan_id);
        $this->assertNull($fresh->plan_change_effective_date);
        $this->assertNull($fresh->plan_changed_at);
        $this->assertSame('2027-03-01', $fresh->contract_ends_at->toDateString());
        $this->assertSame('active', $profile->fresh()->subscription_status);

        // Staff cannot book one, or make one straight away.
        foreach ([false, true] as $immediate) {
            try {
                app(MembershipService::class)->changePlan($membership->fresh(), $contract, $immediate);
                $this->fail('A change to the same plan should have been refused.');
            } catch (MembershipException $e) {
                $this->assertStringContainsString('already on this plan', $e->getMessage());
            }
        }

        $fresh = $membership->fresh();
        $this->assertNull($fresh->pending_plan_id);
        $this->assertSame('2027-03-01', $fresh->contract_ends_at->toDateString());
    }

    #[Test]
    public function a_booked_change_whose_date_passed_long_ago_is_dropped_not_made(): void
    {
        Carbon::setTestNow('2026-09-27 10:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $cheap = $this->plan($gym, ['price' => 25]);

        // Booked for June by code that never made it. The member has paid 40
        // every month since.
        $longAgo = $this->membershipOn($plan, [
            'next_billing_date' => '2026-10-01',
            'pending_plan_id' => $cheap->id,
            'plan_change_effective_date' => '2026-06-01',
        ], $member);
        $profile = $this->directDebitProfile($longAgo);
        // Booked with no date: only old code saved those.
        $noDate = $this->membershipOn($plan, [
            'payment_method' => 'card',
            'pending_plan_id' => $cheap->id,
            'plan_change_effective_date' => null,
        ]);
        // Due a week ago and not made yet: still made.
        $lastWeek = $this->membershipOn($plan, [
            'payment_method' => 'card',
            'pending_plan_id' => $cheap->id,
            'plan_change_effective_date' => '2026-09-20',
        ]);

        $this->assertSame(1, app(MembershipService::class)->applyDuePendingPlanChanges((int) $gym->id));

        foreach ([$longAgo, $noDate] as $dropped) {
            $fresh = $dropped->fresh();
            $this->assertSame($plan->id, (int) $fresh->membership_plan_id);
            $this->assertSame(40.0, (float) $fresh->price_paid);
            $this->assertNull($fresh->pending_plan_id);
            $this->assertNull($fresh->plan_change_effective_date);
        }
        // Their Direct Debit was not stopped.
        $this->assertSame('active', $profile->fresh()->subscription_status);

        $this->assertSame($cheap->id, (int) $lastWeek->fresh()->membership_plan_id);
        $this->assertNull($lastWeek->fresh()->pending_plan_id);

        // Staff have no list of booked changes: the membership page says
        // this one was dropped, so they can book it again.
        $entry = AuditLog::query()
            ->withoutGlobalScopes()
            ->where('auditable_type', Membership::class)
            ->where('auditable_id', $longAgo->id)
            ->sole();
        $this->assertStringContainsString('booked for 1 Jun 2026 was never made, so it was dropped', (string) $entry->notes);
        $this->assertSame($cheap->id, (int) data_get($entry->old_values, 'pending_plan_id'));
    }

    #[Test]
    public function a_booked_change_that_keeps_failing_waits_for_the_fix_and_staff_are_told_once(): void
    {
        Carbon::setTestNow('2026-10-01 02:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $cheap = $this->plan($gym, ['price' => 25, 'name' => 'Off Peak']);
        $membership = $this->membershipOn($plan, [
            'next_billing_date' => '2026-10-01',
            'gocardless_subscription_id' => 'SB_STAFF_1',
            'pending_plan_id' => $cheap->id,
            'plan_change_effective_date' => '2026-10-01',
        ], $member);
        $profile = $this->directDebitProfile($membership);

        // The gym's GoCardless is disconnected, so the Direct Debit for the
        // old price cannot be stopped and the change cannot be made.
        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')
            ->andThrow(new \RuntimeException('GoCardless is not connected for this gym.'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $history = fn () => AuditLog::query()
            ->withoutGlobalScopes()
            ->where('auditable_type', Membership::class)
            ->where('auditable_id', $membership->id)
            ->get();

        foreach (['2026-10-01 02:00:00', '2026-10-02 02:00:00', '2026-10-20 02:00:00', '2026-12-01 02:00:00'] as $night) {
            Carbon::setTestNow($night);
            $this->assertSame(0, app(MembershipService::class)->applyDuePendingPlanChanges((int) $gym->id));

            // Still booked, weeks after its date: it was tried and failed,
            // so it is not taken for one old code left behind.
            $fresh = $membership->fresh();
            $this->assertSame($plan->id, (int) $fresh->membership_plan_id);
            $this->assertSame($cheap->id, (int) $fresh->pending_plan_id);
            $this->assertSame('2026-10-01', $fresh->plan_change_effective_date->toDateString());
            $this->assertSame('SB_STAFF_1', $fresh->gocardless_subscription_id);
        }

        // Told once, not every night.
        $entries = $history();
        $this->assertCount(1, $entries);
        $this->assertTrue((bool) data_get($entries->first()->new_values, 'plan_change_failed'));
        $this->assertStringContainsString('the Off Peak plan booked for 1 Oct 2026 could not be made', (string) $entries->first()->notes);
        $this->assertStringContainsString('Direct Debit or card subscription', (string) $entries->first()->notes);

        // GoCardless is reconnected: the change is made on the next run.
        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()->andReturnUsing($this->stopsTheSubscription());
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->assertSame(1, app(MembershipService::class)->applyDuePendingPlanChanges((int) $gym->id));
        $fresh = $membership->fresh();
        $this->assertSame($cheap->id, (int) $fresh->membership_plan_id);
        $this->assertNull($fresh->pending_plan_id);
        $this->assertSame('cancelled', $profile->fresh()->subscription_status);

        // The history no longer reads as stuck: it says when it was made.
        $entries = $history();
        $this->assertCount(2, $entries);
        $this->assertStringContainsString('the Off Peak plan booked for 1 Oct 2026 was made on 1 Dec 2026', (string) $entries->last()->notes);
        $this->assertTrue((bool) data_get($entries->last()->new_values, 'plan_change_made'));
    }

    #[Test]
    public function a_booked_change_waiting_for_a_card_tells_staff_to_ask_the_member_for_one(): void
    {
        Carbon::setTestNow('2026-10-01 02:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $cheap = $this->plan($gym, ['price' => 25, 'name' => 'Off Peak']);
        $membership = $this->membershipOn($plan, [
            'payment_method' => 'card',
            'next_billing_date' => '2026-10-01',
            'pending_plan_id' => $cheap->id,
            'plan_change_effective_date' => '2026-10-01',
        ], $member);
        $card = $this->stripeSubscriptionProfile($membership);

        // The website subscription is paid by a Bacs debit: there is no card
        // to take the new price from. Stripe is connected and answering.
        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('retrieveForDisplay')->andReturn((object) [
            'id' => 'sub_WEB_1',
            'customer' => 'cus_WEB_1',
            'default_payment_method' => (object) ['id' => 'pm_BACS_1', 'object' => 'payment_method', 'type' => 'bacs_debit'],
        ]);
        $stripe->shouldNotReceive('cancelSubscription');
        $this->app->instance(StripeMemberBillingService::class, $stripe);
        $this->app->forgetInstance(MembershipRenewalChargeService::class);

        $this->assertSame(0, app(MembershipService::class)->applyDuePendingPlanChanges((int) $gym->id));

        $fresh = $membership->fresh();
        $this->assertSame($plan->id, (int) $fresh->membership_plan_id);
        $this->assertSame($cheap->id, (int) $fresh->pending_plan_id);
        $this->assertSame('active', $card->fresh()->subscription_status);

        // Checking the connection in Settings would find nothing wrong.
        $notes = (string) AuditLog::query()
            ->withoutGlobalScopes()
            ->where('auditable_type', Membership::class)
            ->where('auditable_id', $membership->id)
            ->sole()
            ->notes;
        $this->assertStringContainsString("no card on the member's Stripe subscription", $notes);
        $this->assertStringContainsString('add a card in the member portal', $notes);
        $this->assertStringNotContainsString('Settings', $notes);
    }

    #[Test]
    public function a_booked_change_keeps_its_place_after_a_missed_payment_and_through_a_pause(): void
    {
        Carbon::setTestNow('2026-09-10 10:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan(['price' => 40]);
        $cheap = $this->plan($gym, ['price' => 25]);

        // Behind on payments: dated today, not the missed due date, so it is
        // made tonight rather than dropped as out of date.
        $late = $this->membershipOn($plan, ['payment_method' => 'card', 'next_billing_date' => '2026-08-20']);
        app(MembershipService::class)->changePlan($late, $cheap, false);
        $this->assertSame('2026-09-10', $late->fresh()->plan_change_effective_date->toDateString());
        $this->assertSame(1, app(MembershipService::class)->applyDuePendingPlanChanges((int) $gym->id));
        $this->assertSame($cheap->id, (int) $late->fresh()->membership_plan_id);

        // Booked from 1 Oct, then paused for 25 days.
        $membership = $this->membershipOn($plan, ['payment_method' => 'card', 'next_billing_date' => '2026-10-01'], $member);
        app(MembershipService::class)->changePlan($membership, $cheap, false);
        app(MembershipService::class)->pauseMembership($membership->fresh(), Carbon::parse('2026-10-05'), 'Holiday');
        Carbon::setTestNow('2026-10-05 09:00:00');
        app(MembershipService::class)->resumeMembership($membership->fresh());

        // The booking moves with the due date, so it is not made mid-period
        // on the night of the resume.
        $fresh = $membership->fresh();
        $this->assertSame('2026-10-26', $fresh->next_billing_date->toDateString());
        $this->assertSame('2026-10-26', $fresh->plan_change_effective_date->toDateString());
        $this->assertSame(0, app(MembershipService::class)->applyDuePendingPlanChanges((int) $gym->id));
        $this->assertSame($plan->id, (int) $membership->fresh()->membership_plan_id);

        Carbon::setTestNow('2026-10-26 02:00:00');
        $this->assertSame(1, app(MembershipService::class)->applyDuePendingPlanChanges((int) $gym->id));
        $this->assertSame($cheap->id, (int) $membership->fresh()->membership_plan_id);
    }

    #[Test]
    public function the_repair_drops_plan_changes_old_code_left_behind(): void
    {
        Carbon::setTestNow('2026-09-27 20:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $offPeak = $this->plan($gym, ['name' => 'Off Peak', 'price' => 20]);
        $premium = $this->plan($gym, ['name' => 'Premium', 'price' => 50]);

        // Booked onto Off Peak, then moved straight onto Premium by the old
        // code, which left the booking behind.
        $superseded = $this->membershipOn($premium, [
            'previous_plan_id' => $plan->id,
            'plan_changed_at' => '2026-09-12 10:00:00',
            'pending_plan_id' => $offPeak->id,
            'plan_change_effective_date' => '2026-10-10',
        ], $member);
        // Moved straight onto Premium in July, then booked onto Off Peak for
        // 20 Oct: dated months after the change, so booked after it.
        $bookedAfterOldChange = $this->membershipOn($premium, [
            'plan_changed_at' => '2026-07-10 10:00:00',
            'pending_plan_id' => $offPeak->id,
            'plan_change_effective_date' => '2026-10-20',
        ]);
        $samePlan = $this->membershipOn($plan, ['pending_plan_id' => $plan->id, 'plan_change_effective_date' => '2026-10-20']);
        $noDate = $this->membershipOn($plan, ['pending_plan_id' => $offPeak->id, 'plan_change_effective_date' => null]);
        // Left alone: a booking with nothing wrong with it, and one booked
        // after a plan change made by today's code.
        $fine = $this->membershipOn($plan, ['pending_plan_id' => $offPeak->id, 'plan_change_effective_date' => '2026-10-20']);
        $bookedSince = $this->membershipOn($premium, [
            'plan_changed_at' => '2026-09-27 12:00:00',
            'pending_plan_id' => $offPeak->id,
            'plan_change_effective_date' => '2026-10-20',
        ]);

        $migration = require database_path('migrations/2026_09_27_191500_drop_scheduled_plan_changes_old_code_left_behind.php');
        $migration->up();
        $migration->up();
        // The copy for gyms on their own database does the same, and nothing more.
        $tenantCopy = require database_path('migrations/tenant/2026_09_27_191500_drop_scheduled_plan_changes_old_code_left_behind.php');
        $tenantCopy->up();

        foreach ([$superseded, $samePlan, $noDate] as $dropped) {
            $this->assertNull($dropped->fresh()->pending_plan_id);
            $this->assertNull($dropped->fresh()->plan_change_effective_date);
        }
        $this->assertSame($premium->id, (int) $superseded->fresh()->membership_plan_id);

        foreach ([$fine, $bookedSince, $bookedAfterOldChange] as $kept) {
            $this->assertSame($offPeak->id, (int) $kept->fresh()->pending_plan_id);
            $this->assertSame('2026-10-20', $kept->fresh()->plan_change_effective_date->toDateString());
        }

        $history = fn (Membership $membership) => AuditLog::query()
            ->withoutGlobalScopes()
            ->where('auditable_type', Membership::class)
            ->where('auditable_id', $membership->id)
            ->where('event', AuditLog::EVENT_MEMBERSHIP_CHANGE)
            ->get();

        // Staff are told once, however often it runs.
        $this->assertCount(1, $history($superseded));
        $this->assertStringContainsString('the Off Peak plan', $history($superseded)->first()->notes);
        $this->assertCount(1, $history($noDate));
        $this->assertCount(0, $history($samePlan));
        $this->assertCount(0, $history($fine));
        $this->assertCount(0, $history($bookedSince));
        $this->assertCount(0, $history($bookedAfterOldChange));
    }

    #[Test]
    public function bookings_the_first_repair_dropped_by_mistake_are_put_back(): void
    {
        Carbon::setTestNow('2026-09-27 21:00:00');
        [$gym, $member, $plan] = $this->gymMemberPlan();
        $offPeak = $this->plan($gym, ['name' => 'Off Peak', 'price' => 20]);
        $premium = $this->plan($gym, ['name' => 'Premium', 'price' => 50]);

        // What the first version of the repair left: the booking gone, and a
        // history entry holding it.
        $dropped = function (Membership $membership, string $effective) use ($offPeak): void {
            AuditLog::query()->withoutGlobalScopes()->forceCreate([
                'uuid' => (string) \Illuminate\Support\Str::uuid(),
                'gym_id' => $membership->gym_id,
                'auditable_type' => Membership::class,
                'auditable_id' => $membership->id,
                'event' => AuditLog::EVENT_MEMBERSHIP_CHANGE,
                'old_values' => ['pending_plan_id' => $offPeak->id, 'plan_change_effective_date' => $effective],
                'new_values' => ['pending_plan_id' => null, 'plan_change_effective_date' => null],
                'user_agent' => 'System: 2026_09_27_191500_drop_scheduled_plan_changes_old_code_left_behind',
                'notes' => 'dropped',
            ]);
        };

        // Moved in July, booked for 20 Oct: dropped by mistake.
        $wronglyDropped = $this->membershipOn($premium, ['plan_changed_at' => '2026-07-10 10:00:00']);
        $dropped($wronglyDropped, '2026-10-20');
        // Moved on 12 Sep, booked for 10 Oct: may have been left over, so it
        // stays dropped.
        $rightlyDropped = $this->membershipOn($premium, ['plan_changed_at' => '2026-09-12 10:00:00']);
        $dropped($rightlyDropped, '2026-10-10');
        // Moved again today: the old booking is out of date.
        $changedSince = $this->membershipOn($premium, ['plan_changed_at' => '2026-09-27 19:00:00']);
        $dropped($changedSince, '2026-10-20');
        // Booked again by staff since: left as they booked it.
        $rebooked = $this->membershipOn($premium, [
            'plan_changed_at' => '2026-07-10 10:00:00',
            'pending_plan_id' => $plan->id,
            'plan_change_effective_date' => '2026-11-01',
        ]);
        $dropped($rebooked, '2026-10-20');

        $migration = require database_path('migrations/2026_09_27_200000_put_back_plan_changes_dropped_by_mistake.php');
        $migration->up();
        $migration->up();
        $tenantCopy = require database_path('migrations/tenant/2026_09_27_200000_put_back_plan_changes_dropped_by_mistake.php');
        $tenantCopy->up();

        $this->assertSame($offPeak->id, (int) $wronglyDropped->fresh()->pending_plan_id);
        $this->assertSame('2026-10-20', $wronglyDropped->fresh()->plan_change_effective_date->toDateString());
        foreach ([$rightlyDropped, $changedSince] as $stays) {
            $this->assertNull($stays->fresh()->pending_plan_id);
        }
        $this->assertSame($plan->id, (int) $rebooked->fresh()->pending_plan_id);
        $this->assertSame('2026-11-01', $rebooked->fresh()->plan_change_effective_date->toDateString());

        $putBack = AuditLog::query()->withoutGlobalScopes()
            ->where('user_agent', 'System: 2026_09_27_200000_put_back_plan_changes_dropped_by_mistake')
            ->get();
        $this->assertCount(1, $putBack);
        $this->assertSame($wronglyDropped->id, (int) $putBack->first()->auditable_id);
        $this->assertStringContainsString('Off Peak', $putBack->first()->notes);

        // The nightly run makes it on the day.
        Carbon::setTestNow('2026-10-20 02:00:00');
        $this->assertSame(1, app(MembershipService::class)->applyDuePendingPlanChanges((int) $gym->id));
        $this->assertSame($offPeak->id, (int) $wronglyDropped->fresh()->membership_plan_id);
    }

    private function goCardlessError(string $class, int $status, string $type, string $reason): \Throwable
    {
        return new $class((object) [
            'body' => (object) [
                'error' => (object) [
                    'message' => 'GoCardless said no',
                    'code' => $status,
                    'type' => $type,
                    'documentation_url' => 'https://developer.gocardless.com/api-reference#'.$reason,
                    'request_id' => 'RQ_STAFF',
                    'errors' => [(object) ['reason' => $reason, 'message' => 'GoCardless said no']],
                ],
            ],
        ]);
    }

    /**
     * Saved-card charges the nightly run makes, answered as declined.
     */
    private function recordSavedCardCharges(): object
    {
        $record = new class
        {
            /** @var list<int> */
            public array $ids = [];

            /** @var list<float> */
            public array $amounts = [];
        };

        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('chargeSavedCard')->andReturnUsing(function (Membership $membership, Payment $payment) use ($record): bool {
            $record->ids[] = (int) $membership->id;
            $record->amounts[] = (float) $payment->amount;

            return false;
        });
        $this->app->instance(StripeMemberBillingService::class, $stripe);
        $this->app->forgetInstance(MembershipRenewalChargeService::class);

        return $record;
    }

    private function stopsTheSubscription(): \Closure
    {
        return function ($gym, MemberBillingProfile $profile): void {
            $profile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();
        };
    }

    /**
     * An owner who can open the staff pages: the gym needs a live
     * subscription and a package, or every page redirects to billing.
     */
    private function ownerOf(Gym $gym): User
    {
        $package = GymPackage::query()->create([
            'code' => 'staff-changes-'.uniqid(),
            'name' => 'Staff Changes',
            'description' => 'Package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym->forceFill([
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'gym_package_id' => $package->id,
            'settings' => array_merge((array) $gym->settings, [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ]),
        ])->save();

        return User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
    }

    private function connectStripe(Gym $gym): void
    {
        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }

    private function connectGoCardless(Gym $gym): void
    {
        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_creditor_id' => 'CR_STAFF_1',
            'metadata' => ['creditor_verification_status' => 'successful'],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }

    private function directDebitProfile(Membership $membership): MemberBillingProfile
    {
        return MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_STAFF_1',
            'provider_mandate_id' => 'MD_STAFF_1',
            'provider_subscription_id' => 'SB_STAFF_1',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
            'next_billing_date' => $membership->next_billing_date?->toDateString(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function stripeSubscriptionProfile(Membership $membership, array $metadata = []): MemberBillingProfile
    {
        return MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_WEB_1',
            'provider_subscription_id' => 'sub_WEB_1',
            'subscription_status' => 'active',
            'metadata' => $metadata,
        ]);
    }

    private function savedCard(Membership $membership): MemberBillingProfile
    {
        return MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_SAVED_1',
            'metadata' => ['payment_method_id' => 'pm_SAVED_1', 'card_brand' => 'visa', 'card_last4' => '4242'],
        ]);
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
     * @param  array<string, mixed>  $planAttributes
     * @return array{0: Gym, 1: User, 2: MembershipPlan}
     */
    private function gymMemberPlan(array $planAttributes = []): array
    {
        $gym = Gym::factory()->create(['is_active' => true, 'timezone' => 'UTC']);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        return [$gym, $member, $this->plan($gym, $planAttributes)];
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
