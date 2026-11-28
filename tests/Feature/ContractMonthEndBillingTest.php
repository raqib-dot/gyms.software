<?php

namespace Tests\Feature;

use App\Jobs\ProcessBilling;
use App\Models\Gym;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\GoCardlessBillingService;
use App\Services\GoCardlessWebhookService;
use App\Services\MembershipRenewalChargeService;
use App\Services\StripeMemberBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Members who join on the 29th, 30th or 31st. February cuts their due date
 * short; the billing day has to come back afterwards, or a 12-month contract
 * that ends when its term is up takes a 13th payment a few days before the
 * end.
 */
class ContractMonthEndBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
        ]);

        Notification::fake();
    }

    #[Test]
    public function the_billing_day_comes_back_after_a_short_month_and_nowhere_else(): void
    {
        $monthly = new MembershipPlan(['billing_period' => 'monthly', 'billing_interval' => 1]);

        // Cut to 28 Feb for a member who pays on the 31st: back to 31 Mar.
        [, $end] = $monthly->billingPeriodWindow(Carbon::parse('2026-02-28'), 31);
        $this->assertSame('2026-03-30', $end->toDateString());

        // 30 Apr is as far as April goes; May has a 31st again.
        [, $end] = $monthly->billingPeriodWindow(Carbon::parse('2026-04-30'), 31);
        $this->assertSame('2026-05-30', $end->toDateString());

        // A due date moved by a pause or a plan change stays where it is.
        [, $end] = $monthly->billingPeriodWindow(Carbon::parse('2026-03-15'), 31);
        $this->assertSame('2026-04-14', $end->toDateString());

        // Without a billing day, as before.
        [, $end] = $monthly->billingPeriodWindow(Carbon::parse('2026-02-28'));
        $this->assertSame('2026-03-27', $end->toDateString());

        $weekly = new MembershipPlan(['billing_period' => 'weekly', 'billing_interval' => 1]);
        [, $end] = $weekly->billingPeriodWindow(Carbon::parse('2026-02-28'), 31);
        $this->assertSame('2026-03-06', $end->toDateString());
    }

    #[Test]
    public function a_twelve_month_contract_started_on_the_31st_is_paid_twelve_times_in_all(): void
    {
        $this->travelTo(Carbon::parse('2026-01-31 10:00:00'));
        [$membership] = $this->contract(startDate: '2026-01-31', nextBilling: '2026-02-28', contractEnds: '2027-01-31');

        $charged = [];
        $this->fakeCardCharges($charged);
        $service = app(MembershipRenewalChargeService::class);

        $outcome = null;
        for ($night = 0; $night < 20; $night++) {
            $membership->refresh();
            if ($membership->status !== Membership::STATUS_ACTIVE || $membership->next_billing_date === null) {
                break;
            }

            $this->travelTo($membership->next_billing_date->copy()->setTime(3, 0));
            $outcome = $service->chargeDueMembership($membership->fresh());
        }

        // The first month was paid at sign-up, so eleven more make twelve.
        $this->assertSame([
            '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30', '2026-07-31',
            '2026-08-31', '2026-09-30', '2026-10-31', '2026-11-30', '2026-12-31',
        ], $charged);
        $this->assertSame(MembershipRenewalChargeService::OUTCOME_ENDED, $outcome);
        $this->assertSame(Membership::STATUS_EXPIRED, $membership->fresh()->status);
    }

    #[Test]
    public function a_contract_already_moved_to_the_28th_is_not_charged_a_13th_time(): void
    {
        // Charged on the 28th all year under the old rule. 28 Jan would be
        // a 13th payment: on the billing day it is the contract end.
        $this->travelTo(Carbon::parse('2027-01-28 03:00:00'));
        [$membership] = $this->contract(startDate: '2026-01-31', nextBilling: '2027-01-28', contractEnds: '2027-01-31');

        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldNotReceive('chargeSavedCard');
        $this->app->instance(StripeMemberBillingService::class, $stripe);
        $service = app(MembershipRenewalChargeService::class);

        // The sign-in screen must not say it renews on the 28th either.
        $this->assertFalse($service->willChargeNextPeriodAutomatically($membership));

        $this->assertSame(MembershipRenewalChargeService::OUTCOME_SKIPPED, $service->chargeDueMembership($membership));

        $membership->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status, 'The member still gets in until the contract ends.');
        $this->assertSame('2027-01-31', $membership->next_billing_date?->toDateString());
        $this->assertSame(0, Payment::query()->where('membership_id', $membership->id)->count());

        $this->travelTo(Carbon::parse('2027-01-31 03:00:00'));
        $this->assertSame(MembershipRenewalChargeService::OUTCOME_ENDED, $service->chargeDueMembership($membership->fresh()));
        $this->assertSame(Membership::STATUS_EXPIRED, $membership->fresh()->status);
        $this->assertSame(0, Payment::query()->where('membership_id', $membership->id)->count());
    }

    #[Test]
    public function a_13th_direct_debit_an_old_subscription_already_took_keeps_the_member_in_for_that_month(): void
    {
        // A GoCardless subscription made before the billing day rule counted
        // twelve collections, so GoCardless takes a 13th on 28 Jan whatever
        // the nightly run does. Its webhook has already written it down.
        $this->travelTo(Carbon::parse('2027-01-28 03:00:00'));
        [$membership] = $this->contract(startDate: '2026-01-31', nextBilling: '2027-01-28', contractEnds: '2027-01-31');
        $this->liveDirectDebitSubscription($membership);
        $this->goCardlessCollection($membership, chargeDate: '2027-01-28', periodEnd: '2027-02-27 23:59:59');

        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldNotReceive('chargeSavedCard');
        $this->app->instance(StripeMemberBillingService::class, $stripe);
        $service = app(MembershipRenewalChargeService::class);

        $this->assertSame(MembershipRenewalChargeService::OUTCOME_SKIPPED, $service->chargeDueMembership($membership));

        // Paid to 27 Feb, so not let go on 31 Jan: the contract is closed
        // when the paid month runs out.
        $membership->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertSame('2027-02-28', $membership->next_billing_date?->toDateString());
        $this->assertSame(1, Payment::query()->where('membership_id', $membership->id)->count(), 'Nothing is charged on top.');
        $this->assertFalse($service->willChargeNextPeriodAutomatically($membership));

        // Cancels the subscription as GoCardless would: the contract ends
        // only once nothing is collecting.
        $goCardless = $this->mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()
            ->andReturnUsing(function (Gym $gym, MemberBillingProfile $profile): void {
                $profile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();
            });

        // The nightly run on the contract end date leaves the paid month be.
        $this->travelTo(Carbon::parse('2027-01-31 02:00:00'));
        (new ProcessBilling())->handle();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->fresh()->status);

        // It ends when the month runs out, and says so.
        $this->travelTo(Carbon::parse('2027-02-28 02:00:00'));
        (new ProcessBilling())->handle();

        $membership->refresh();
        $this->assertSame(Membership::STATUS_EXPIRED, $membership->status);
        $this->assertSame('2027-02-28', $membership->end_date?->toDateString());
    }

    #[Test]
    public function the_last_direct_debit_a_contract_owes_cancels_the_subscription_so_the_13th_is_not_taken(): void
    {
        // December's collection, the last the contract owes, is confirmed.
        // A subscription made before the billing day rule has already made
        // a 13th payment for 28 Jan, not yet sent to the bank.
        $this->travelTo(Carbon::parse('2026-12-30 10:00:00'));
        [$membership] = $this->contract(startDate: '2026-01-31', nextBilling: '2027-01-28', contractEnds: '2027-01-31');
        $this->liveDirectDebitSubscription($membership);
        $december = $this->goCardlessCollection($membership, chargeDate: '2026-12-28', periodEnd: '2027-01-27 23:59:59', goCardlessStatus: 'submitted');
        $thirteenth = $this->goCardlessCollection($membership, chargeDate: '2027-01-28', periodEnd: '2027-02-27 23:59:59', goCardlessStatus: 'pending_submission');

        $goCardless = $this->mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->atLeast()->once()
            ->andReturnUsing(function (Gym $gym, MemberBillingProfile $profile): void {
                $profile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();
            });

        $this->confirmCollection($membership, $december);

        $this->assertSame('succeeded', $december->fresh()->status);
        $this->assertSame('cancelled', MemberBillingProfile::query()->where('user_id', $membership->user_id)->where('provider', 'gocardless')->value('subscription_status'));
        // GoCardless drops the 13th with the subscription, so it pays for
        // nothing, and the member is due again from 28 Jan.
        $this->assertSame('cancelled', $thirteenth->fresh()->status);
        $this->assertSame('2027-01-28', $membership->fresh()->next_billing_date?->toDateString());

        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldNotReceive('chargeSavedCard');
        $this->app->instance(StripeMemberBillingService::class, $stripe);
        $service = app(MembershipRenewalChargeService::class);

        // Held to the contract end, then ended on it.
        $this->travelTo(Carbon::parse('2027-01-28 03:00:00'));
        $this->assertSame(MembershipRenewalChargeService::OUTCOME_SKIPPED, $service->chargeDueMembership($membership->fresh()));
        $this->travelTo(Carbon::parse('2027-01-31 03:00:00'));
        $this->assertSame(MembershipRenewalChargeService::OUTCOME_ENDED, $service->chargeDueMembership($membership->fresh()));

        $membership->refresh();
        $this->assertSame('2027-01-31', $membership->end_date?->toDateString());
        $this->assertSame(1, Payment::query()->where('membership_id', $membership->id)->where('status', 'succeeded')->count());
    }

    #[Test]
    public function the_subscription_keeps_running_while_a_collection_the_contract_owes_is_still_on_its_way(): void
    {
        // November's collection is confirmed while December's, still owed,
        // waits to go to the bank. Cancelling the subscription now would
        // cancel December's with it.
        $this->travelTo(Carbon::parse('2026-11-30 10:00:00'));
        [$membership] = $this->contract(startDate: '2026-01-31', nextBilling: '2026-12-28', contractEnds: '2027-01-31');
        $this->liveDirectDebitSubscription($membership);
        $november = $this->goCardlessCollection($membership, chargeDate: '2026-11-28', periodEnd: '2026-12-27 23:59:59', goCardlessStatus: 'submitted');
        $december = $this->goCardlessCollection($membership, chargeDate: '2026-12-28', periodEnd: '2027-01-27 23:59:59', goCardlessStatus: 'pending_submission');

        $goCardless = $this->mock(GoCardlessBillingService::class);
        $goCardless->shouldNotReceive('cancelSubscriptionForProfile');

        $this->confirmCollection($membership, $november);

        $this->assertSame('succeeded', $november->fresh()->status);
        $this->assertSame('pending', $december->fresh()->status);
        $this->assertSame('active', MemberBillingProfile::query()->where('user_id', $membership->user_id)->where('provider', 'gocardless')->value('subscription_status'));
    }

    #[Test]
    public function a_direct_debit_member_who_pays_on_the_31st_is_due_when_gocardless_collects(): void
    {
        // GoCardless collects on the 28th at the latest. Moving the member
        // on to the 31st said "Renews on 31 Mar" for money the bank takes
        // on 28 Mar.
        $this->travelTo(Carbon::parse('2026-02-28 03:00:00'));
        [$membership] = $this->contract(startDate: '2026-01-31', nextBilling: '2026-02-28', contractEnds: '2027-01-31');
        $this->liveDirectDebitSubscription($membership);
        $this->goCardlessCollection($membership, chargeDate: '2026-02-28', periodEnd: '2026-03-27 23:59:59');

        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldNotReceive('chargeSavedCard');
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        $outcome = app(MembershipRenewalChargeService::class)->chargeDueMembership($membership);

        $this->assertSame(MembershipRenewalChargeService::OUTCOME_SKIPPED, $outcome);
        $this->assertSame('2026-03-28', $membership->fresh()->next_billing_date?->toDateString());
    }

    #[Test]
    public function a_contract_that_rolls_on_is_still_charged_on_the_28th(): void
    {
        $this->travelTo(Carbon::parse('2027-01-28 03:00:00'));
        [$membership] = $this->contract(startDate: '2026-01-31', nextBilling: '2027-01-28', contractEnds: '2027-01-31', endBehaviour: 'roll_monthly');

        $charged = [];
        $this->fakeCardCharges($charged);

        $outcome = app(MembershipRenewalChargeService::class)->chargeDueMembership($membership);

        $this->assertSame(MembershipRenewalChargeService::OUTCOME_CHARGED, $outcome);
        $this->assertSame(['2027-01-28'], $charged);
    }

    #[Test]
    public function a_direct_debit_contract_started_on_the_31st_asks_gocardless_for_eleven_more_collections(): void
    {
        $this->travelTo(Carbon::parse('2026-01-31 10:00:00'));
        [$membership, $plan] = $this->contract(startDate: '2026-01-31', nextBilling: '2026-02-28', contractEnds: '2027-01-31');

        $count = new \ReflectionMethod(GoCardlessBillingService::class, 'remainingContractCollections');
        $count->setAccessible(true);
        $service = app(GoCardlessBillingService::class);

        // GoCardless collects on the 28th at the latest. The 28 Jan
        // collection stands for 31 Jan, the day the contract ends.
        $this->assertSame(11, $count->invoke($service, $membership, $plan, Carbon::parse('2026-02-28')));

        // The Direct Debit sign-up never saved a billing day: the start day
        // stands in for it.
        $membership->forceFill(['billing_day' => null])->save();
        $this->assertSame(11, $count->invoke($service, $membership->fresh(), $plan, Carbon::parse('2026-02-28')));

        // The same count as a member who joined mid-month.
        $this->travelTo(Carbon::parse('2026-01-15 10:00:00'));
        [$midMonth, $midPlan] = $this->contract(startDate: '2026-01-15', nextBilling: '2026-02-15', contractEnds: '2027-01-15');
        $this->assertSame(11, $count->invoke($service, $midMonth, $midPlan, Carbon::parse('2026-02-15')));
    }

    /**
     * @return array{0: Membership, 1: MembershipPlan}
     */
    private function contract(string $startDate, string $nextBilling, string $contractEnds, string $endBehaviour = 'end'): array
    {
        $gym = Gym::factory()->create(['currency' => 'GBP', 'is_active' => true]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'approved_at' => now()]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => '12 month contract',
            'price' => 39.99,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
            'contract_end_behaviour' => $endBehaviour,
            'auto_renew' => true,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'payment_method' => 'card',
            'price_paid' => 39.99,
            'start_date' => $startDate,
            'billing_day' => Carbon::parse($startDate)->day,
            'next_billing_date' => $nextBilling,
            'contract_ends_at' => $contractEnds,
            'end_date' => null,
        ]);

        MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_month_end_'.$membership->id,
            'metadata' => ['payment_method_id' => 'pm_month_end', 'card_brand' => 'visa', 'card_last4' => '4242'],
        ]);

        return [$membership->fresh(['membershipPlan', 'user', 'gym']), $plan];
    }

    private function liveDirectDebitSubscription(Membership $membership): void
    {
        MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_MONTH_END_'.$membership->id,
            'provider_mandate_id' => 'MD_MONTH_END_'.$membership->id,
            'provider_subscription_id' => 'SB_MONTH_END_'.$membership->id,
            'mandate_status' => 'active',
            'subscription_status' => 'active',
        ]);

        $membership->forceFill(['payment_method' => 'direct_debit'])->save();
    }

    /**
     * A subscription collection as GoCardless's payments.created webhook
     * records it: its period worked out from the charge date.
     */
    private function goCardlessCollection(Membership $membership, string $chargeDate, string $periodEnd, ?string $goCardlessStatus = null): Payment
    {
        return Payment::query()->create([
            'gym_id' => $membership->gym_id,
            'membership_id' => $membership->id,
            'user_id' => $membership->user_id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'provider_payment_id' => 'PM_MONTH_END_'.$chargeDate,
            'provider_mandate_id' => 'MD_MONTH_END_'.$membership->id,
            'amount' => 39.99,
            'currency' => 'GBP',
            'status' => 'pending',
            'scheduled_date' => $chargeDate,
            'is_recurring' => true,
            'billing_period_start' => $chargeDate.' 00:00:00',
            'billing_period_end' => $periodEnd,
            'metadata' => array_filter([
                'source' => 'gocardless_webhook',
                'provider_subscription_id' => 'SB_MONTH_END_'.$membership->id,
                'gocardless_status' => $goCardlessStatus,
            ]),
        ]);
    }

    /**
     * GoCardless's payments.confirmed webhook for a collection.
     */
    private function confirmCollection(Membership $membership, Payment $payment): void
    {
        (new GoCardlessWebhookService())->handleEvents([[
            'id' => 'EV_CONFIRMED_'.$payment->provider_payment_id,
            'resource_type' => 'payments',
            'action' => 'confirmed',
            'links' => [
                'payment' => $payment->provider_payment_id,
                'mandate' => 'MD_MONTH_END_'.$membership->id,
                'subscription' => 'SB_MONTH_END_'.$membership->id,
            ],
        ]]);
    }

    /**
     * @param  array<int, string>  $charged  the day each charge was taken
     */
    private function fakeCardCharges(array &$charged): void
    {
        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('chargeSavedCard')
            ->andReturnUsing(function (Membership $membership, Payment $payment) use (&$charged): bool {
                $charged[] = today()->toDateString();
                $payment->forceFill([
                    'status' => 'succeeded',
                    'processed_at' => now(),
                    'provider_payment_id' => 'pi_month_end_'.count($charged),
                ])->save();

                return true;
            });

        $this->app->instance(StripeMemberBillingService::class, $stripe);
    }
}
