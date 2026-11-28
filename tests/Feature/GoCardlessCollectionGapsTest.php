<?php

namespace Tests\Feature;

use App\Events\MembershipCreated;
use App\Exceptions\PaymentException;
use App\Jobs\ProcessBilling;
use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\PosRegister;
use App\Models\User;
use App\Notifications\MembershipPaymentFailedNotification;
use App\Services\CheckInService;
use App\Services\GoCardlessBillingService;
use App\Services\GoCardlessClientFactory;
use App\Services\GoCardlessService;
use App\Services\GoCardlessWebhookService;
use App\Services\MembershipBillingStateService;
use App\Services\MembershipRenewalChargeService;
use App\Services\PaymentService;
use App\Services\StripeMemberBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Direct Debit collections that went missing or were taken twice: a
 * confirmation withdrawing next week's charge, a cancelled renewal leaving the
 * period paid up, a chargeback taken again, a failed first payment handing out
 * a paid-up membership, dead mandates counted as chargeable, and a
 * payment-only checkout wiping the member's mandate.
 */
class GoCardlessCollectionGapsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::flush();

        parent::tearDown();
    }

    #[Test]
    public function a_confirmed_payment_leaves_the_next_periods_pending_direct_debit_alone(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');
        $withdrawn = $this->recordWithdrawals();

        [, , $membership] = $this->directDebitMembership('weekly');
        $periodStart = Carbon::parse('2026-03-02');

        // Last week's charge, still waiting to confirm.
        $current = $this->ourCharge($membership, 'PM_WEEK_1', $periodStart, $periodStart->copy()->addDays(6)->endOfDay());
        // The same week collected a couple of days late by a provider
        // collection: withdrawn, as before.
        $duplicate = $this->ourCharge($membership, 'PM_WEEK_1_DUP', $periodStart->copy()->addDays(2), $periodStart->copy()->addDays(8)->endOfDay(), [
            'source' => 'gocardless_webhook',
        ]);
        // This week's charge, already made by the nightly run, which moved
        // the due date past it.
        $next = $this->ourCharge($membership, 'PM_WEEK_2', $periodStart->copy()->addDays(7), $periodStart->copy()->addDays(13)->endOfDay());
        $membership->forceFill(['next_billing_date' => $periodStart->copy()->addDays(14)])->save();

        (new GoCardlessWebhookService())->handleEvents([[
            'id' => 'EV_WEEK_1_CONFIRMED',
            'resource_type' => 'payments',
            'action' => 'confirmed',
            'links' => ['payment' => 'PM_WEEK_1', 'mandate' => 'MD_LIVE'],
        ]]);

        $this->assertSame('succeeded', $current->fresh()->status);
        $this->assertSame('pending', $next->fresh()->status, 'Next week is still owed and still being collected.');
        $this->assertSame('cancelled', $duplicate->fresh()->status);
        $this->assertSame(['PM_WEEK_1_DUP'], $withdrawn->cancelled, 'Only the same week is withdrawn at GoCardless.');
        $this->assertSame('2026-03-16', $membership->fresh()->next_billing_date?->toDateString());
    }

    #[Test]
    public function a_weekly_charge_moved_past_a_bank_holiday_still_leaves_next_weeks_charge_alone(): void
    {
        Carbon::setTestNow('2026-05-06 09:00:00');
        $withdrawn = $this->recordWithdrawals();

        [, , $membership] = $this->directDebitMembership('weekly');

        // Due on the bank holiday Monday 4 May, collected on the Tuesday, so
        // its window runs to the following Monday.
        $moved = $this->ourCharge($membership, 'PM_MOVED', Carbon::parse('2026-05-05'), Carbon::parse('2026-05-11')->endOfDay(), [
            'source' => 'gocardless_webhook',
        ]);
        $next = $this->ourCharge($membership, 'PM_NEXT', Carbon::parse('2026-05-11'), Carbon::parse('2026-05-17')->endOfDay(), [
            'source' => 'gocardless_webhook',
        ]);

        (new GoCardlessWebhookService())->handleEvents([[
            'id' => 'EV_MOVED_CONFIRMED',
            'resource_type' => 'payments',
            'action' => 'confirmed',
            'links' => ['payment' => 'PM_MOVED'],
        ]]);

        $this->assertSame('succeeded', $moved->fresh()->status);
        $this->assertSame('pending', $next->fresh()->status);
        $this->assertSame([], $withdrawn->cancelled);
    }

    #[Test]
    public function paying_at_the_desk_settles_the_failed_period_and_keeps_the_next_direct_debit(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');
        $withdrawn = $this->recordWithdrawals();

        [, $member, $membership] = $this->directDebitMembership('monthly');
        $failed = $this->ourCharge($membership, 'PM_FEB', Carbon::parse('2026-02-01'), Carbon::parse('2026-02-28')->endOfDay(), [], 'failed');
        $next = $this->ourCharge($membership, 'PM_MAR', Carbon::parse('2026-03-01'), Carbon::parse('2026-03-31')->endOfDay(), [
            'source' => 'gocardless_webhook',
        ]);
        $membership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now()->subDays(20),
            'next_billing_date' => '2026-02-01',
        ])->save();

        $billingState = app(MembershipBillingStateService::class);
        $this->assertSame($failed->id, $billingState->latestOpenRecurringPayment($membership)?->id);

        $desk = $this->deskPayment($membership);
        $billingState->settleOutOfBand($membership->fresh(), $desk);

        $this->assertSame('2026-02-01', $desk->fresh()->billing_period_start?->toDateString());
        $this->assertSame('cancelled', $failed->fresh()->status);
        $this->assertSame('pending', $next->fresh()->status);
        $this->assertNotContains('PM_MAR', $withdrawn->cancelled, 'March is still being collected.');

        // February is paid and March is on its way, so the member is paid up
        // to the end of March. With the due date left on 1 March they were
        // turned away as overdue and offered a renewal, which charged them a
        // second time for March.
        $membership->refresh();
        $this->assertSame('2026-04-01', $membership->next_billing_date?->toDateString());
        $this->assertFalse($membership->isPastDue());
        $this->assertFalse($membership->isOverdue());

        $result = $this->checkIn($member);
        $this->assertTrue($result['allowed'], (string) ($result['reason'] ?? ''));
    }

    #[Test]
    public function a_weekly_member_who_pays_for_a_failed_week_at_the_kiosk_is_let_in_the_same_day(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');
        $withdrawn = $this->recordWithdrawals();

        $gym = $this->stripeReadyGym();
        [, $member, $membership] = $this->directDebitMembership('weekly', 'MD_LIVE', $gym);

        // The nightly run took last week and then this week, and moved the
        // due date past this week.
        $lastWeek = $this->ourCharge($membership, 'PM_LAST_WEEK', Carbon::parse('2026-03-02'), Carbon::parse('2026-03-08')->endOfDay());
        $thisWeek = $this->ourCharge($membership, 'PM_THIS_WEEK', Carbon::parse('2026-03-09'), Carbon::parse('2026-03-15')->endOfDay());
        $membership->forceFill(['next_billing_date' => '2026-03-16'])->save();

        // Last week's Direct Debit fails after this week's was made.
        (new GoCardlessWebhookService())->handleEvents([[
            'id' => 'EV_LAST_WEEK_FAILED',
            'resource_type' => 'payments',
            'action' => 'failed',
            'links' => ['payment' => 'PM_LAST_WEEK', 'mandate' => 'MD_LIVE'],
            'details' => ['origin' => 'bank', 'cause' => 'insufficient_funds', 'description' => 'The customer did not have enough money.'],
        ]]);
        $membership->refresh();
        $this->assertTrue($membership->isPastDue());
        $this->assertSame('2026-03-02', $membership->next_billing_date?->toDateString());

        // They pay for last week by card at the kiosk.
        $this->payAtTheKiosk($gym, $membership, 'cs_last_week', 2500);

        $kiosk = Payment::query()->where('provider_payment_id', 'cs_last_week')->firstOrFail();
        $this->assertSame('2026-03-02', $kiosk->billing_period_start?->toDateString());
        $this->assertSame('cancelled', $lastWeek->fresh()->status);
        $this->assertSame('pending', $thisWeek->fresh()->status, 'This week is still being collected.');
        $this->assertNotContains('PM_THIS_WEEK', $withdrawn->cancelled);

        $membership->refresh();
        $this->assertSame('2026-03-16', $membership->next_billing_date?->toDateString());
        $this->assertFalse($membership->isPastDue());
        $this->assertFalse($membership->isOverdue(), 'Last week is paid and this week is on its way.');
        $this->assertTrue((bool) $membership->auto_renew, 'Still paying by Direct Debit.');
        $this->assertSame('direct_debit', $membership->payment_method);

        $result = $this->checkIn($member);
        $this->assertTrue($result['allowed'], (string) ($result['reason'] ?? ''));

        // The nightly run takes nothing more before next week.
        $this->app->instance(GoCardlessService::class, $this->goCardlessThatMustNotCharge());
        $paymentsBefore = Payment::query()->where('membership_id', $membership->id)->count();
        Carbon::setTestNow('2026-03-12 02:00:00');
        (new ProcessBilling())->handle();

        $this->assertSame($paymentsBefore, Payment::query()->where('membership_id', $membership->id)->count());
        $this->assertSame('2026-03-16', $membership->fresh()->next_billing_date?->toDateString());
    }

    #[Test]
    public function a_chargeback_withdrawn_while_next_month_is_on_its_way_leaves_the_member_paid_up(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');
        $this->recordWithdrawals();

        [, $member, $membership] = $this->directDebitMembership('monthly');
        $this->ourCharge($membership, 'PM_FEB_DISPUTED', Carbon::parse('2026-02-01'), Carbon::parse('2026-02-28')->endOfDay(), [], 'succeeded');
        $march = $this->ourCharge($membership, 'PM_MAR_ON_ITS_WAY', Carbon::parse('2026-03-01'), Carbon::parse('2026-03-31')->endOfDay());
        $membership->forceFill(['next_billing_date' => '2026-04-01'])->save();

        $webhooks = new GoCardlessWebhookService();
        $webhooks->handleEvents([[
            'id' => 'EV_FEB_CHARGED_BACK',
            'resource_type' => 'payments',
            'action' => 'charged_back',
            'links' => ['payment' => 'PM_FEB_DISPUTED', 'mandate' => 'MD_LIVE'],
            'details' => ['cause' => 'authorisation_disputed', 'description' => 'The customer disputed the payment.'],
        ]]);
        $this->assertTrue($membership->fresh()->isPastDue());

        // The bank finds for the gym.
        $webhooks->handleEvents([[
            'id' => 'EV_FEB_CHARGEBACK_CANCELLED',
            'resource_type' => 'payments',
            'action' => 'chargeback_cancelled',
            'links' => ['payment' => 'PM_FEB_DISPUTED', 'mandate' => 'MD_LIVE'],
        ]]);

        $this->assertSame('pending', $march->fresh()->status);
        $membership->refresh();
        $this->assertSame('2026-04-01', $membership->next_billing_date?->toDateString());
        $this->assertFalse($membership->isPastDue());
        $this->assertFalse($membership->isOverdue());

        $result = $this->checkIn($member);
        $this->assertTrue($result['allowed'], (string) ($result['reason'] ?? ''));
    }

    #[Test]
    public function a_later_charge_that_fails_after_the_desk_payment_puts_its_period_back_as_owed(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');
        $this->recordWithdrawals();

        [, , $membership] = $this->directDebitMembership('monthly');
        $this->ourCharge($membership, 'PM_FEB_UNPAID', Carbon::parse('2026-02-01'), Carbon::parse('2026-02-28')->endOfDay(), [], 'failed');
        $this->ourCharge($membership, 'PM_MAR_LATER_FAILS', Carbon::parse('2026-03-01'), Carbon::parse('2026-03-31')->endOfDay());
        $membership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now()->subDays(20),
            'next_billing_date' => '2026-02-01',
        ])->save();

        app(MembershipBillingStateService::class)->settleOutOfBand($membership->fresh(), $this->deskPayment($membership));
        $this->assertSame('2026-04-01', $membership->fresh()->next_billing_date?->toDateString());

        // March, counted as paid while it was on its way, then fails.
        (new GoCardlessWebhookService())->handleEvents([[
            'id' => 'EV_MAR_LATER_FAILED',
            'resource_type' => 'payments',
            'action' => 'failed',
            'links' => ['payment' => 'PM_MAR_LATER_FAILS', 'mandate' => 'MD_LIVE'],
            'details' => ['origin' => 'bank', 'cause' => 'insufficient_funds', 'description' => 'The customer did not have enough money.'],
        ]]);

        $membership->refresh();
        $this->assertTrue($membership->isPastDue());
        $this->assertSame('2026-03-01', $membership->next_billing_date?->toDateString(), 'March is owed again.');
    }

    #[Test]
    public function a_renewal_direct_debit_the_member_cancelled_is_owed_like_a_failed_payment(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        [$gym, $member, $membership] = $this->directDebitMembership('monthly');
        $gym->setSetting('payments.direct_debit.grace_period_days', 3);
        $charge = $this->ourCharge($membership, 'PM_RENEWAL', Carbon::parse('2026-03-09'), Carbon::parse('2026-04-08')->endOfDay());
        $membership->forceFill(['next_billing_date' => '2026-04-09'])->save();

        // The member cancels the mandate at their bank. GoCardless drops the
        // pending charge and then the mandate.
        (new GoCardlessWebhookService())->handleEvents([
            [
                'id' => 'EV_RENEWAL_CANCELLED',
                'resource_type' => 'payments',
                'action' => 'cancelled',
                'links' => ['payment' => 'PM_RENEWAL', 'mandate' => 'MD_LIVE'],
                'details' => ['origin' => 'bank', 'cause' => 'mandate_cancelled', 'description' => 'The mandate for this payment was cancelled at a bank branch.'],
            ],
            [
                'id' => 'EV_MANDATE_CANCELLED',
                'resource_type' => 'mandates',
                'action' => 'cancelled',
                'links' => ['mandate' => 'MD_LIVE'],
                'details' => ['description' => 'Cancelled by the payer at their bank.'],
            ],
        ]);

        $charge->refresh();
        $this->assertSame('failed', $charge->status, 'The period is still owed.');
        $this->assertSame('mandate_cancelled', $charge->failure_code);

        $membership->refresh();
        $this->assertSame('2026-03-09', $membership->next_billing_date?->toDateString(), 'The unpaid period is due again.');
        $this->assertTrue($membership->isPastDue());
        Notification::assertSentTo($member, MembershipPaymentFailedNotification::class);

        // Unpaid, so the gym's grace period applies at the door, as for any
        // failed payment. It is not a hard "overdue" stop.
        $result = $this->checkIn($member);
        $this->assertTrue($result['allowed'], (string) ($result['reason'] ?? ''));

        // Nothing is left to charge: the member pays at the gym or online.
        $this->app->instance(GoCardlessService::class, $this->goCardlessThatMustNotCharge());
        $outcome = app(MembershipRenewalChargeService::class)->retryOutstanding($membership->fresh(), force: true);
        $this->assertSame(MembershipRenewalChargeService::OUTCOME_NO_METHOD, $outcome);
    }

    #[Test]
    public function a_direct_debit_the_gym_cancelled_at_gocardless_is_left_to_the_owner(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        [, $member, $membership] = $this->directDebitMembership('monthly');
        $charge = $this->ourCharge($membership, 'PM_WAIVED', Carbon::parse('2026-03-09'), Carbon::parse('2026-04-08')->endOfDay());
        $membership->forceFill(['next_billing_date' => '2026-04-09'])->save();

        (new GoCardlessWebhookService())->handleEvents([[
            'id' => 'EV_WAIVED_CANCELLED',
            'resource_type' => 'payments',
            'action' => 'cancelled',
            'links' => ['payment' => 'PM_WAIVED', 'mandate' => 'MD_LIVE'],
            'details' => ['origin' => 'api', 'cause' => 'payment_cancelled', 'description' => 'The payment was cancelled.'],
        ]]);

        $this->assertSame('cancelled', $charge->fresh()->status);
        $membership->refresh();
        $this->assertSame('2026-04-09', $membership->next_billing_date?->toDateString());
        $this->assertFalse($membership->isPastDue());
        Notification::assertNotSentTo($member, MembershipPaymentFailedNotification::class);
    }

    #[Test]
    public function a_direct_debit_we_withdrew_ourselves_does_not_move_the_due_date_back(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        [, , $membership] = $this->directDebitMembership('monthly');
        $charge = $this->ourCharge($membership, 'PM_WITHDRAWN', Carbon::parse('2026-03-09'), Carbon::parse('2026-04-08')->endOfDay(), [
            'superseded_by_payment_id' => 999,
        ], 'cancelled');
        $membership->forceFill(['next_billing_date' => '2026-04-09'])->save();

        (new GoCardlessWebhookService())->handleEvents([[
            'id' => 'EV_WITHDRAWN_CANCELLED',
            'resource_type' => 'payments',
            'action' => 'cancelled',
            'links' => ['payment' => 'PM_WITHDRAWN'],
            'details' => ['origin' => 'api', 'cause' => 'mandate_cancelled'],
        ]]);

        $this->assertSame('cancelled', $charge->fresh()->status);
        $this->assertSame('2026-04-09', $membership->fresh()->next_billing_date?->toDateString());
        $this->assertFalse($membership->fresh()->isPastDue());
    }

    #[Test]
    public function a_retry_cancelled_while_unpaid_is_settled_by_paying_at_the_desk(): void
    {
        Carbon::setTestNow('2026-03-01 09:00:00');
        $this->recordWithdrawals();

        [, $member, $membership] = $this->directDebitMembership('monthly');
        $membership->forceFill(['next_billing_date' => '2026-03-01'])->save();

        $goCardless = Mockery::mock(GoCardlessService::class);
        $goCardless->shouldReceive('createPaymentForMandate')
            ->twice()
            ->andReturn((object) ['id' => 'PM_MARCH'], (object) ['id' => 'PM_MARCH_RETRY']);
        $this->app->instance(GoCardlessService::class, $goCardless);
        $webhooks = new GoCardlessWebhookService();

        // The nightly run charges March; it fails.
        $this->assertSame(
            MembershipRenewalChargeService::OUTCOME_CHARGED,
            app(MembershipRenewalChargeService::class)->chargeDueMembership($membership->fresh()),
        );
        $webhooks->handleEvents([[
            'id' => 'EV_MARCH_FAILED',
            'resource_type' => 'payments',
            'action' => 'failed',
            'links' => ['payment' => 'PM_MARCH', 'mandate' => 'MD_LIVE'],
            'details' => ['origin' => 'bank', 'cause' => 'insufficient_funds', 'description' => 'The customer did not have enough money.'],
        ]]);
        $this->assertTrue($membership->fresh()->isPastDue());

        // The retry sweep tries again, which moves the due date past March.
        Carbon::setTestNow('2026-03-05 09:00:00');
        $this->assertSame(
            MembershipRenewalChargeService::OUTCOME_CHARGED,
            app(MembershipRenewalChargeService::class)->retryOutstanding($membership->fresh()),
        );
        $this->assertSame('2026-04-01', $membership->fresh()->next_billing_date?->toDateString());

        // The member cancels their Direct Debit at the bank before the retry
        // is taken.
        $webhooks->handleEvents([
            [
                'id' => 'EV_RETRY_CANCELLED',
                'resource_type' => 'payments',
                'action' => 'cancelled',
                'links' => ['payment' => 'PM_MARCH_RETRY', 'mandate' => 'MD_LIVE'],
                'details' => ['origin' => 'bank', 'cause' => 'mandate_cancelled', 'description' => 'The mandate for this payment was cancelled at a bank branch.'],
            ],
            [
                'id' => 'EV_RETRY_MANDATE_CANCELLED',
                'resource_type' => 'mandates',
                'action' => 'cancelled',
                'links' => ['mandate' => 'MD_LIVE'],
            ],
        ]);

        $retry = Payment::query()->where('provider_payment_id', 'PM_MARCH_RETRY')->firstOrFail();
        $this->assertSame('failed', $retry->status);
        $this->assertSame('2026-03-01', $membership->fresh()->next_billing_date?->toDateString());
        $billingState = app(MembershipBillingStateService::class);
        $this->assertSame($retry->id, $billingState->latestOpenRecurringPayment($membership->fresh())?->id);

        // They pay at the desk.
        Carbon::setTestNow('2026-03-06 09:00:00');
        $desk = $this->deskPayment($membership);
        $billingState->settleOutOfBand($membership->fresh(), $desk);

        $membership->refresh();
        $this->assertSame('2026-03-01', $desk->fresh()->billing_period_start?->toDateString());
        $this->assertSame('2026-04-01', $membership->next_billing_date?->toDateString());
        $this->assertFalse($membership->isPastDue());
        $this->assertFalse($membership->isOverdue(), 'March is paid.');
        $this->assertSame('cancelled', $retry->fresh()->status);

        $result = $this->checkIn($member);
        $this->assertTrue($result['allowed'], (string) ($result['reason'] ?? ''));

        // The nightly run takes nothing more for March.
        $paymentsBefore = Payment::query()->where('membership_id', $membership->id)->count();
        Carbon::setTestNow('2026-03-07 02:00:00');
        (new ProcessBilling())->handle($goCardless);

        $this->assertSame($paymentsBefore, Payment::query()->where('membership_id', $membership->id)->count());
        $this->assertFalse($membership->fresh()->isPastDue());
    }

    #[Test]
    public function a_charged_back_renewal_is_not_taken_again_by_the_retry_sweep(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        [$gym, , $membership] = $this->directDebitMembership('monthly');
        $charge = $this->ourCharge($membership, 'PM_DISPUTED', Carbon::parse('2026-03-01'), Carbon::parse('2026-03-31')->endOfDay(), [], 'succeeded');
        $membership->forceFill(['next_billing_date' => '2026-04-01'])->save();

        (new GoCardlessWebhookService())->handleEvents([[
            'id' => 'EV_CHARGED_BACK',
            'resource_type' => 'payments',
            'action' => 'charged_back',
            'links' => ['payment' => 'PM_DISPUTED', 'mandate' => 'MD_LIVE'],
            'details' => ['cause' => 'authorisation_disputed', 'description' => 'The customer disputed the payment.'],
        ]]);

        $charge->refresh();
        $this->assertSame('failed', $charge->status);
        $this->assertNull($charge->next_retry_at);
        $this->assertTrue($membership->fresh()->isPastDue(), 'The period is still owed.');

        // The owner later allows more attempts. The disputed payment is
        // still not offered for a retry, and the ledger sweep skips it.
        $gym->setSetting('payments.billing.retry_rule', '4_over_14');
        $charge = Payment::query()->findOrFail($charge->id);
        $this->assertFalse($charge->canBeRetried());
        $this->assertFalse(Payment::query()->whereKey($charge->id)->retryable($gym->fresh())->exists());

        $this->app->instance(GoCardlessService::class, $this->goCardlessThatMustNotCharge());

        Carbon::setTestNow('2026-04-20 09:00:00');
        $outcome = app(MembershipRenewalChargeService::class)->retryOutstanding($membership->fresh());

        $this->assertNull($outcome);
        $this->assertSame(1, Payment::query()->where('membership_id', $membership->id)->count());
    }

    #[Test]
    public function saving_a_card_or_switching_to_automatic_does_not_take_charged_back_money_again(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        [, , $membership] = $this->directDebitMembership('monthly');
        $this->ourCharge($membership, 'PM_DISPUTED_FORCED', Carbon::parse('2026-03-01'), Carbon::parse('2026-03-31')->endOfDay(), [], 'succeeded');
        $membership->forceFill(['next_billing_date' => '2026-04-01'])->save();

        (new GoCardlessWebhookService())->handleEvents([[
            'id' => 'EV_CHARGED_BACK_FORCED',
            'resource_type' => 'payments',
            'action' => 'charged_back',
            'links' => ['payment' => 'PM_DISPUTED_FORCED', 'mandate' => 'MD_LIVE'],
            'details' => ['cause' => 'authorisation_disputed', 'description' => 'The customer disputed the payment.'],
        ]]);

        $this->app->instance(GoCardlessService::class, $this->goCardlessThatMustNotCharge());

        // What a card saved in the portal or a switch to automatic renewal
        // runs.
        $this->assertNull(app(MembershipRenewalChargeService::class)->retryOutstanding($membership->fresh(), force: true));

        // The payments ledger does not offer Retry on it either, and asking
        // anyway is refused. The member pays at the gym or in the portal.
        $disputed = Payment::query()->where('provider_payment_id', 'PM_DISPUTED_FORCED')->firstOrFail();
        $this->assertFalse($disputed->canBeRetried());

        try {
            app(PaymentService::class)->retryPayment($disputed);
            $this->fail('A charged-back Direct Debit was taken again from the ledger.');
        } catch (PaymentException) {
        }

        $this->assertSame(1, Payment::query()->where('membership_id', $membership->id)->count());
    }

    #[Test]
    public function a_first_payment_that_failed_before_the_checkout_completed_leaves_the_membership_unpaid(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        [$member, $intent] = $this->newMemberCheckout('BRQ_FIRST_FAILED');

        $this->completeCheckout($intent, 'PM_FIRST', 'failed');

        $payment = Payment::query()->where('provider_payment_id', 'PM_FIRST')->firstOrFail();
        $this->assertSame('failed', $payment->status);
        $this->assertSame('failed', $payment->failure_code);
        $this->assertTrue($payment->is_recurring);
        $this->assertSame('2026-03-11', $payment->billing_period_start?->toDateString());
        $this->assertSame('2026-04-10', $payment->billing_period_end?->toDateString());

        $membership = $payment->membership()->firstOrFail();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertTrue($membership->isPastDue(), 'Nothing was paid, so the member is stopped at the door.');
        $this->assertNull($membership->last_payment_date);

        Notification::assertSentTo($member, MembershipPaymentFailedNotification::class);
    }

    #[Test]
    public function paying_at_the_desk_after_a_failed_first_payment_lets_the_member_in(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');
        $this->recordWithdrawals();

        [$member, $intent] = $this->newMemberCheckout('BRQ_FIRST_FAILED_DESK');
        $this->completeCheckout($intent, 'PM_FIRST_DESK', 'failed');
        $first = Payment::query()->where('provider_payment_id', 'PM_FIRST_DESK')->firstOrFail();
        $membership = $first->membership()->firstOrFail();

        Carbon::setTestNow('2026-03-14 10:00:00');
        $desk = $this->deskPayment($membership);
        app(MembershipBillingStateService::class)->settleOutOfBand($membership->fresh(), $desk);

        $membership->refresh();
        $this->assertSame('2026-03-11', $desk->fresh()->billing_period_start?->toDateString());
        $this->assertSame('2026-04-11', $membership->next_billing_date?->toDateString());
        $this->assertFalse($membership->isPastDue());
        $this->assertFalse($membership->isOverdue(), 'The first month is paid.');
        $this->assertSame('cancelled', $first->fresh()->status);

        $result = $this->checkIn($member);
        $this->assertTrue($result['allowed'], (string) ($result['reason'] ?? ''));
    }

    #[Test]
    public function paying_at_the_desk_after_a_first_payment_fails_late_lets_the_member_in(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');
        $this->recordWithdrawals();

        [$member, $intent] = $this->newMemberCheckout('BRQ_FIRST_LATE');
        $this->completeCheckout($intent, 'PM_FIRST_LATE', 'pending_submission');
        $first = Payment::query()->where('provider_payment_id', 'PM_FIRST_LATE')->firstOrFail();
        $this->assertSame('pending', $first->status);
        $this->assertFalse($first->is_recurring, 'A first payment that goes through is not counted as a renewal.');

        // The failure arrives days after the checkout completed.
        Carbon::setTestNow('2026-03-14 10:00:00');
        (new GoCardlessWebhookService())->handleEvents([[
            'id' => 'EV_FIRST_LATE_FAILED',
            'resource_type' => 'payments',
            'action' => 'failed',
            'links' => ['payment' => 'PM_FIRST_LATE', 'mandate' => 'MD_FIRST'],
            'details' => ['origin' => 'bank', 'cause' => 'insufficient_funds', 'description' => 'The customer did not have enough money.'],
        ]]);

        $membership = $first->membership()->firstOrFail();
        $this->assertTrue($membership->isPastDue());
        $this->assertSame('2026-03-11', $membership->next_billing_date?->toDateString());

        $desk = $this->deskPayment($membership);
        app(MembershipBillingStateService::class)->settleOutOfBand($membership->fresh(), $desk);

        $membership->refresh();
        $this->assertSame('2026-04-11', $membership->next_billing_date?->toDateString());
        $this->assertFalse($membership->isPastDue());
        $this->assertFalse($membership->isOverdue());

        $result = $this->checkIn($member);
        $this->assertTrue($result['allowed'], (string) ($result['reason'] ?? ''));
    }

    #[Test]
    public function nobody_is_told_about_a_failed_first_payment_when_the_checkout_is_rolled_back(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        [$member, $intent] = $this->newMemberCheckout('BRQ_FIRST_ROLLED_BACK');

        try {
            DB::transaction(function () use ($intent): void {
                $this->completeCheckout($intent, 'PM_FIRST_ROLLED_BACK', 'failed');

                throw new \RuntimeException('Something after the checkout failed.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame('pending', $intent->fresh()->status);
        Notification::assertNotSentTo($member, MembershipPaymentFailedNotification::class);
    }

    #[Test]
    public function renewing_an_unpaid_membership_by_direct_debit_keeps_the_payment_just_taken(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');
        $withdrawn = $this->recordWithdrawals();

        [$gym, $member, $membership] = $this->directDebitMembership('monthly');
        $this->connectGoCardless($gym);
        $failed = $this->ourCharge($membership, 'PM_FEB_FAILED', Carbon::parse('2026-02-01'), Carbon::parse('2026-02-28')->endOfDay(), [], 'failed');
        $membership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now()->subDays(20),
            'next_billing_date' => '2026-02-01',
        ])->save();

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $membership->membership_plan_id,
            'provider' => 'gocardless',
            'flow_type' => 'renewal_payment_and_mandate',
            'status' => 'pending',
            'amount' => 25.00,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_RENEW_UNPAID',
        ]);

        (new GoCardlessBillingService($this->fakeClientFactory(['PM_RENEW_NOW' => 'pending_submission'])))->completeBillingIntent($intent, [
            'provider_customer_id' => 'CU_LIVE',
            'provider_mandate_id' => 'MD_LIVE',
            'mandate_status' => 'active',
            'provider_payment_id' => 'PM_RENEW_NOW',
        ]);

        $renewal = Payment::query()->where('provider_payment_id', 'PM_RENEW_NOW')->firstOrFail();
        $this->assertSame('pending', $renewal->status, 'The payment the member has just made is still being collected.');
        $this->assertNotContains('PM_RENEW_NOW', $withdrawn->cancelled);
        $this->assertSame('cancelled', $failed->fresh()->status, 'The unpaid period is settled by the renewal.');
        $this->assertFalse($membership->fresh()->isPastDue());
    }

    #[Test]
    public function blocked_consumed_or_payer_suspended_mandates_are_not_a_payment_method(): void
    {
        [$gym, $member, $membership] = $this->directDebitMembership('monthly');
        $profile = MemberBillingProfile::query()
            ->where('gym_id', $gym->id)
            ->where('user_id', $member->id)
            ->where('provider', 'gocardless')
            ->firstOrFail();
        $billingState = app(MembershipBillingStateService::class);

        $this->assertNotNull($billingState->paymentMethodOnFile($membership));

        foreach (['blocked', 'consumed', 'suspended_by_payer'] as $status) {
            $profile->forceFill(['mandate_status' => $status])->save();

            $this->assertNull($billingState->paymentMethodOnFile($membership->fresh()), "A {$status} mandate cannot be charged.");
        }
    }

    #[Test]
    public function a_payment_only_checkout_keeps_the_members_existing_mandate(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        [$gym, $member, $renewing] = $this->directDebitMembership('monthly');
        $this->connectGoCardless($gym);

        $oneOff = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 12.50,
            'billing_period' => 'monthly',
            'auto_renew' => false,
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $oneOff->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 12.50,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_ONE_OFF',
        ]);

        // What a fulfilled payment-only billing request gives back: no mandate.
        (new GoCardlessBillingService($this->fakeClientFactory(['PM_ONE_OFF' => 'pending_submission'])))
            ->completeBillingIntent($intent, [
                'provider_customer_id' => 'CU_OTHER',
                'mandate_status' => 'pending_submission',
                'provider_payment_id' => 'PM_ONE_OFF',
            ]);

        $profile = MemberBillingProfile::query()
            ->where('gym_id', $gym->id)
            ->where('user_id', $member->id)
            ->where('provider', 'gocardless')
            ->firstOrFail();

        $this->assertSame('MD_LIVE', $profile->provider_mandate_id);
        $this->assertSame('active', $profile->mandate_status);
        $this->assertSame('CU_LIVE', $profile->provider_customer_id);
        $this->assertSame($intent->uuid, data_get($profile->metadata, 'last_intent_uuid'));

        $method = app(MembershipBillingStateService::class)->paymentMethodOnFile($renewing->fresh());
        $this->assertSame('gocardless', $method['provider'] ?? null, 'The renewing membership still has its Direct Debit.');
    }

    #[Test]
    public function the_repair_drops_queued_retries_of_chargebacks_and_puts_wiped_mandates_back(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        [$gym, $member, $membership] = $this->directDebitMembership('monthly');
        MemberBillingProfile::query()
            ->where('gym_id', $gym->id)
            ->where('user_id', $member->id)
            ->update(['provider_mandate_id' => null, 'mandate_status' => 'pending_submission']);

        $disputed = $this->ourCharge($membership, 'PM_OLD_DISPUTE', Carbon::parse('2026-01-01'), Carbon::parse('2026-01-31')->endOfDay(), [
            'gocardless_status' => 'charged_back',
        ], 'failed');
        $disputed->forceFill(['retry_count' => 1, 'next_retry_at' => now()->addDays(3)])->save();

        // The sweep already retried an older disputed payment, and that retry
        // failed and is queued again.
        $claimed = $this->ourCharge($membership, 'PM_OLDER_DISPUTE', Carbon::parse('2026-02-01'), Carbon::parse('2026-02-28')->endOfDay(), [
            'gocardless_status' => 'charged_back',
        ], 'cancelled');
        $retryOfDispute = $this->ourCharge($membership, 'PM_OLDER_DISPUTE_RETRY', Carbon::parse('2026-02-01'), Carbon::parse('2026-02-28')->endOfDay(), [
            'gocardless_status' => 'failed',
            'retry_of_payment_id' => $claimed->id,
        ], 'failed');
        $retryOfDispute->forceFill(['retry_count' => 1, 'next_retry_at' => now()->addDays(3)])->save();

        $declined = $this->ourCharge($membership, 'PM_OLD_DECLINE', Carbon::parse('2026-03-01'), Carbon::parse('2026-03-31')->endOfDay(), [
            'gocardless_status' => 'failed',
        ], 'failed');
        $declined->forceFill(['retry_count' => 1, 'next_retry_at' => now()->addDays(3)])->save();

        // A retry of the disputed payment that GoCardless is still
        // collecting, and an ordinary charge on its way.
        $pendingRetryOfDispute = $this->ourCharge($membership, 'PM_OLD_DISPUTE_RETRY', Carbon::parse('2026-01-01'), Carbon::parse('2026-01-31')->endOfDay(), [
            'retry_of_payment_id' => $disputed->id,
        ]);
        $pendingOrdinary = $this->ourCharge($membership, 'PM_ORDINARY_ON_ITS_WAY', Carbon::parse('2026-04-01'), Carbon::parse('2026-04-30')->endOfDay());

        $migration = require base_path('database/migrations/2026_09_27_120000_repair_gocardless_chargeback_retries_and_wiped_mandates.php');
        $migration->up();
        $migration->up();

        // It cannot be stopped from here, but if it fails it is not tried
        // again.
        $this->assertSame('pending', $pendingRetryOfDispute->fresh()->status);
        $this->assertNotEmpty(data_get($pendingRetryOfDispute->fresh()->metadata, 'charged_back_at'));
        $this->assertEmpty(data_get($pendingOrdinary->fresh()->metadata, 'charged_back_at'));

        $this->assertNull($disputed->fresh()->next_retry_at);
        $this->assertNotEmpty(data_get($disputed->fresh()->metadata, 'charged_back_at'));
        $this->assertNull($retryOfDispute->fresh()->next_retry_at, 'A retry of a disputed payment is not retried again.');
        $this->assertNotEmpty(data_get($retryOfDispute->fresh()->metadata, 'charged_back_at'));
        $this->assertNotNull($declined->fresh()->next_retry_at, 'An ordinary failure keeps its retry.');

        $profile = MemberBillingProfile::query()->where('gym_id', $gym->id)->where('user_id', $member->id)->firstOrFail();
        $this->assertSame('MD_LIVE', $profile->provider_mandate_id);
        $this->assertSame('pending_submission', $profile->mandate_status, 'Its last payment failed, so its status is left for the owner to check.');
        $this->assertNotNull(app(MembershipBillingStateService::class)->paymentMethodOnFile($membership->fresh()));
    }

    #[Test]
    public function the_repair_leaves_a_wiped_mandate_off_when_a_card_was_saved_or_the_mandate_ended(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        // Saved a card after the mandate was wiped.
        [$gym, $cardMember] = $this->directDebitMembership('monthly');
        MemberBillingProfile::query()
            ->where('gym_id', $gym->id)
            ->where('user_id', $cardMember->id)
            ->update(['provider_mandate_id' => null, 'mandate_status' => 'pending_submission']);
        MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $cardMember->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_saved',
            'metadata' => ['payment_method_id' => 'pm_saved'],
        ]);

        // The mandate was cancelled while its webhooks found no profile.
        [$otherGym, $endedMember, $endedMembership] = $this->directDebitMembership('monthly', 'MD_ENDED');
        MemberBillingProfile::query()
            ->where('gym_id', $otherGym->id)
            ->where('user_id', $endedMember->id)
            ->update(['provider_mandate_id' => null, 'mandate_status' => 'pending_submission']);
        $lastCharge = $this->ourCharge($endedMembership, 'PM_ON_ENDED', Carbon::parse('2026-03-01'), Carbon::parse('2026-03-31')->endOfDay(), [], 'cancelled');
        $lastCharge->forceFill([
            'provider_mandate_id' => 'MD_ENDED',
            'webhook_data' => ['action' => 'cancelled', 'details' => ['cause' => 'mandate_cancelled']],
        ])->save();

        $migration = require base_path('database/migrations/2026_09_27_120000_repair_gocardless_chargeback_retries_and_wiped_mandates.php');
        $migration->up();

        $this->assertNull(MemberBillingProfile::query()
            ->where('gym_id', $gym->id)->where('user_id', $cardMember->id)->where('provider', 'gocardless')
            ->value('provider_mandate_id'));
        $this->assertNull(MemberBillingProfile::query()
            ->where('gym_id', $otherGym->id)->where('user_id', $endedMember->id)->where('provider', 'gocardless')
            ->value('provider_mandate_id'));
    }

    #[Test]
    public function a_website_signup_whose_first_direct_debit_was_cancelled_at_the_bank_can_pay_at_the_desk(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');
        $this->recordWithdrawals();

        [$member, $intent] = $this->newMemberCheckout('BRQ_FIRST_CANCELLED');
        $this->completeCheckout($intent, 'PM_FIRST_CANCELLED', 'pending_submission');
        $first = Payment::query()->where('provider_payment_id', 'PM_FIRST_CANCELLED')->firstOrFail();
        $this->assertSame('pending', $first->status);

        // The member cancels the Direct Debit at their bank before the first
        // payment is taken.
        Carbon::setTestNow('2026-03-12 10:00:00');
        (new GoCardlessWebhookService())->handleEvents([
            [
                'id' => 'EV_FIRST_CANCELLED',
                'resource_type' => 'payments',
                'action' => 'cancelled',
                'links' => ['payment' => 'PM_FIRST_CANCELLED', 'mandate' => 'MD_FIRST'],
                'details' => ['origin' => 'bank', 'cause' => 'mandate_cancelled', 'description' => 'The mandate for this payment was cancelled at a bank branch.'],
            ],
            [
                'id' => 'EV_FIRST_MANDATE_CANCELLED',
                'resource_type' => 'mandates',
                'action' => 'cancelled',
                'links' => ['mandate' => 'MD_FIRST'],
                'details' => ['origin' => 'bank', 'cause' => 'mandate_cancelled'],
            ],
        ]);

        $first->refresh();
        $this->assertSame('failed', $first->status);
        $this->assertTrue($first->is_recurring, 'The first month is owed like a failed renewal.');
        $membership = $first->membership()->firstOrFail();
        $this->assertTrue($membership->isPastDue());
        $this->assertSame('2026-03-11', $membership->next_billing_date?->toDateString());

        // They pay at the desk a few days later.
        Carbon::setTestNow('2026-03-14 10:00:00');
        $desk = $this->deskPayment($membership);
        app(MembershipBillingStateService::class)->settleOutOfBand($membership->fresh(), $desk);

        $membership->refresh();
        $this->assertSame('2026-03-11', $desk->fresh()->billing_period_start?->toDateString());
        $this->assertSame('2026-04-11', $membership->next_billing_date?->toDateString());
        $this->assertFalse($membership->isPastDue());
        $this->assertFalse($membership->isOverdue(), 'The first month is paid.');

        $result = $this->checkIn($member);
        $this->assertTrue($result['allowed'], (string) ($result['reason'] ?? ''));

        // The nightly run takes nothing and does not mark them unpaid again.
        $this->app->instance(GoCardlessService::class, $this->goCardlessThatMustNotCharge());
        $paymentsBefore = Payment::query()->where('membership_id', $membership->id)->count();
        Carbon::setTestNow('2026-03-15 02:00:00');
        (new ProcessBilling())->handle();

        $membership->refresh();
        $this->assertSame($paymentsBefore, Payment::query()->where('membership_id', $membership->id)->count());
        $this->assertFalse($membership->isPastDue());
        $this->assertFalse($membership->isOverdue());
        $this->assertSame('2026-04-11', $membership->next_billing_date?->toDateString());
    }

    #[Test]
    public function a_first_payment_already_cancelled_when_the_checkout_completes_can_be_paid_at_the_desk(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');
        $this->recordWithdrawals();

        [$gym, $member, $membership] = $this->directDebitMembership('monthly');
        $this->connectGoCardless($gym);
        $membership->forceFill(['next_billing_date' => '2026-03-11'])->save();

        // The payments.cancelled webhook got here first. It made the row from
        // the member's mandate and cancelled it.
        $cancelled = Payment::factory()->forMembership($membership)->create([
            'provider_payment_id' => 'PM_RENEW_CANCELLED',
            'provider_mandate_id' => 'MD_LIVE',
            'amount' => 25.00,
            'status' => 'cancelled',
            'is_recurring' => true,
            'scheduled_date' => '2026-03-11',
            'billing_period_start' => Carbon::parse('2026-03-11'),
            'billing_period_end' => Carbon::parse('2026-04-10')->endOfDay(),
            'metadata' => ['source' => 'gocardless_webhook'],
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $membership->membership_plan_id,
            'provider' => 'gocardless',
            'flow_type' => 'renewal_payment_and_mandate',
            'status' => 'pending',
            'amount' => 25.00,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_RENEW_CANCELLED',
        ]);

        (new GoCardlessBillingService($this->fakeClientFactory([])))->completeBillingIntent($intent, [
            'provider_customer_id' => 'CU_LIVE',
            'provider_mandate_id' => 'MD_LIVE',
            'mandate_status' => 'active',
            'provider_payment_id' => 'PM_RENEW_CANCELLED',
        ]);

        $cancelled->refresh();
        $this->assertSame('failed', $cancelled->status, 'Nothing was paid, and a cancelled row cannot be settled.');
        $this->assertTrue($membership->fresh()->isPastDue());
        $billingState = app(MembershipBillingStateService::class);
        $this->assertSame($cancelled->id, $billingState->latestOpenRecurringPayment($membership->fresh())?->id);

        Carbon::setTestNow('2026-03-14 10:00:00');
        $desk = $this->deskPayment($membership);
        $billingState->settleOutOfBand($membership->fresh(), $desk);

        $membership->refresh();
        $this->assertSame('2026-04-11', $membership->next_billing_date?->toDateString());
        $this->assertFalse($membership->isPastDue());
        $this->assertFalse($membership->isOverdue());

        $result = $this->checkIn($member);
        $this->assertTrue($result['allowed'], (string) ($result['reason'] ?? ''));
    }

    #[Test]
    public function a_failure_recorded_before_the_checkout_completed_is_not_emailed_twice(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        [$gym, $member, $membership] = $this->directDebitMembership('monthly');
        $this->connectGoCardless($gym);
        $membership->forceFill(['next_billing_date' => '2026-03-11'])->save();

        // The failure webhook reached this payment before the checkout
        // completed, and the member and the owner were told then.
        Payment::factory()->forMembership($membership)->create([
            'provider_payment_id' => 'PM_ALREADY_TOLD',
            'provider_mandate_id' => 'MD_LIVE',
            'amount' => 25.00,
            'status' => 'failed',
            'failure_reason' => 'The customer did not have enough money.',
            'failure_code' => 'insufficient_funds',
            'is_recurring' => true,
            'scheduled_date' => '2026-03-11',
            'billing_period_start' => Carbon::parse('2026-03-11'),
            'billing_period_end' => Carbon::parse('2026-04-10')->endOfDay(),
            'metadata' => [
                'source' => 'gocardless_webhook',
                'failure_recorded_at' => now()->toIso8601String(),
            ],
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $membership->membership_plan_id,
            'provider' => 'gocardless',
            'flow_type' => 'renewal_payment_and_mandate',
            'status' => 'pending',
            'amount' => 25.00,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_ALREADY_TOLD',
        ]);

        (new GoCardlessBillingService($this->fakeClientFactory([])))->completeBillingIntent($intent, [
            'provider_customer_id' => 'CU_LIVE',
            'provider_mandate_id' => 'MD_LIVE',
            'mandate_status' => 'active',
            'provider_payment_id' => 'PM_ALREADY_TOLD',
        ]);

        $this->assertTrue($membership->fresh()->isPastDue());
        Notification::assertNotSentTo($member, MembershipPaymentFailedNotification::class);
    }

    #[Test]
    public function a_failed_pay_and_renew_on_a_membership_that_does_not_renew_leaves_it_as_it_was(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 25.00,
            'billing_period' => 'monthly',
            'auto_renew' => false,
            'has_24_7_access' => true,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'payment_method' => 'cash',
            'auto_renew' => false,
            'start_date' => '2026-02-01',
            'end_date' => '2026-03-01',
            'next_billing_date' => null,
            'renewed_at' => null,
            'billing_state' => Membership::BILLING_OK,
        ]);
        $this->connectGoCardless($gym);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'renewal_payment_and_mandate',
            'status' => 'pending',
            'amount' => 25.00,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_FIXED_TERM_FAILED',
        ]);

        (new GoCardlessBillingService($this->fakeClientFactory(['PM_FIXED_TERM' => 'failed'])))->completeBillingIntent($intent, [
            'provider_customer_id' => 'CU_FIXED',
            'provider_payment_id' => 'PM_FIXED_TERM',
        ]);

        $payment = Payment::query()->where('provider_payment_id', 'PM_FIXED_TERM')->firstOrFail();
        $this->assertSame('failed', $payment->status);
        // Retrying it from the payments ledger took the money and renewed
        // nothing.
        $this->assertFalse($payment->canBeRetried());
        $this->assertFalse($payment->is_recurring);
        $this->assertNull(app(MembershipBillingStateService::class)->latestOpenRecurringPayment($membership->fresh()));

        // Nothing was bought, so the member renews again. Marked active and
        // unpaid, paying at the desk only cleared the unpaid flag and they
        // were still turned away with the old end date.
        $membership->refresh();
        $this->assertSame(Membership::STATUS_EXPIRED, $membership->status);
        $this->assertSame('2026-03-01', $membership->end_date?->toDateString());
        $this->assertNull($membership->renewed_at);
        $this->assertFalse($membership->isPastDue());
        $this->assertSame('cash', $membership->payment_method);
        Notification::assertNotSentTo($member, MembershipPaymentFailedNotification::class);
    }

    #[Test]
    public function a_confirmed_payment_leaves_an_earlier_weeks_success_plus_retry_alone(): void
    {
        Carbon::setTestNow('2026-03-18 09:00:00');
        $withdrawn = $this->recordWithdrawals();

        [, , $membership] = $this->directDebitMembership('weekly');

        // Week one failed and GoCardless is collecting it again (Success+).
        $weekOne = $this->ourCharge($membership, 'PM_WEEK_ONE', Carbon::parse('2026-03-02'), Carbon::parse('2026-03-08')->endOfDay(), [
            'success_plus_retry_pending' => true,
        ]);
        // The nightly run has since taken week two.
        $weekTwo = $this->ourCharge($membership, 'PM_WEEK_TWO', Carbon::parse('2026-03-09'), Carbon::parse('2026-03-15')->endOfDay());
        $membership->forceFill(['next_billing_date' => '2026-03-16'])->save();

        (new GoCardlessWebhookService())->handleEvents([[
            'id' => 'EV_WEEK_TWO_CONFIRMED',
            'resource_type' => 'payments',
            'action' => 'confirmed',
            'links' => ['payment' => 'PM_WEEK_TWO', 'mandate' => 'MD_LIVE'],
        ]]);

        $this->assertSame('succeeded', $weekTwo->fresh()->status);
        $this->assertSame('pending', $weekOne->fresh()->status, 'Week one is still owed and still being collected.');
        $this->assertSame([], $withdrawn->cancelled);
    }

    #[Test]
    public function a_mandate_the_owner_cancelled_leaves_the_pending_charge_to_them(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        [, $member, $membership] = $this->directDebitMembership('monthly');
        $charge = $this->ourCharge($membership, 'PM_OWNER_ENDED', Carbon::parse('2026-03-09'), Carbon::parse('2026-04-08')->endOfDay());
        $membership->forceFill(['next_billing_date' => '2026-04-09'])->save();

        // The owner pressed Cancel mandate. GoCardless drops the pending
        // charge with the mandate as the cause.
        (new GoCardlessWebhookService())->handleEvents([
            [
                'id' => 'EV_OWNER_PAYMENT_CANCELLED',
                'resource_type' => 'payments',
                'action' => 'cancelled',
                'links' => ['payment' => 'PM_OWNER_ENDED', 'mandate' => 'MD_LIVE'],
                'details' => ['origin' => 'api', 'cause' => 'mandate_cancelled', 'description' => 'The mandate for this payment was cancelled at your request.'],
            ],
            [
                'id' => 'EV_OWNER_MANDATE_CANCELLED',
                'resource_type' => 'mandates',
                'action' => 'cancelled',
                'links' => ['mandate' => 'MD_LIVE'],
                'details' => ['origin' => 'api', 'cause' => 'mandate_cancelled'],
            ],
        ]);

        $this->assertSame('cancelled', $charge->fresh()->status);
        $membership->refresh();
        $this->assertSame('2026-04-09', $membership->next_billing_date?->toDateString());
        $this->assertFalse($membership->isPastDue());
        Notification::assertNotSentTo($member, MembershipPaymentFailedNotification::class);
    }

    #[Test]
    public function paying_for_a_charged_back_month_at_the_desk_moves_the_due_date_past_the_months_already_paid(): void
    {
        Carbon::setTestNow('2026-03-20 09:00:00');
        $this->recordWithdrawals();

        [, $member, $membership] = $this->directDebitMembership('monthly');
        $this->ourCharge($membership, 'PM_JAN_PAID', Carbon::parse('2026-01-01'), Carbon::parse('2026-01-31')->endOfDay(), [], 'succeeded');
        $this->ourCharge($membership, 'PM_FEB_PAID', Carbon::parse('2026-02-01'), Carbon::parse('2026-02-28')->endOfDay(), [], 'succeeded');
        $this->ourCharge($membership, 'PM_MAR_PAID', Carbon::parse('2026-03-01'), Carbon::parse('2026-03-31')->endOfDay(), [], 'succeeded');
        $membership->forceFill(['next_billing_date' => '2026-04-01'])->save();

        // January is disputed at the bank.
        (new GoCardlessWebhookService())->handleEvents([[
            'id' => 'EV_JAN_CHARGED_BACK',
            'resource_type' => 'payments',
            'action' => 'charged_back',
            'links' => ['payment' => 'PM_JAN_PAID', 'mandate' => 'MD_LIVE'],
            'details' => ['cause' => 'authorisation_disputed', 'description' => 'The customer disputed the payment.'],
        ]]);
        $this->assertTrue($membership->fresh()->isPastDue());

        $desk = $this->deskPayment($membership);
        app(MembershipBillingStateService::class)->settleOutOfBand($membership->fresh(), $desk);

        $membership->refresh();
        $this->assertSame('2026-01-01', $desk->fresh()->billing_period_start?->toDateString());
        $this->assertSame('2026-04-01', $membership->next_billing_date?->toDateString(), 'February and March are already paid.');
        $this->assertFalse($membership->isPastDue());
        $this->assertFalse($membership->isOverdue());

        $result = $this->checkIn($member);
        $this->assertTrue($result['allowed'], (string) ($result['reason'] ?? ''));
    }

    #[Test]
    public function the_repair_leaves_the_mandate_off_a_member_who_owes_more_than_one_period(): void
    {
        // Unpaid since March: the nightly run found no mandate on the profile.
        Carbon::setTestNow('2026-03-01 02:00:00');
        [$gym, $member, $membership] = $this->directDebitMembership('monthly');
        MemberBillingProfile::query()
            ->where('gym_id', $gym->id)
            ->where('user_id', $member->id)
            ->update(['provider_mandate_id' => null, 'mandate_status' => 'pending_submission']);
        $membership->forceFill(['next_billing_date' => '2026-03-01'])->save();
        app(MembershipBillingStateService::class)->recordMissingPaymentMethod(
            $membership->fresh(),
            Carbon::parse('2026-03-01'),
            Carbon::parse('2026-03-31')->endOfDay(),
            false,
        );
        $this->assertTrue($membership->fresh()->isPastDue());

        // Another member who owes only this month gets theirs back.
        Carbon::setTestNow('2026-09-27 09:00:00');
        [$currentGym, $currentMember, $currentMembership] = $this->directDebitMembership('monthly', 'MD_CURRENT');
        MemberBillingProfile::query()
            ->where('gym_id', $currentGym->id)
            ->where('user_id', $currentMember->id)
            ->update(['provider_mandate_id' => null, 'mandate_status' => 'pending_submission']);
        $this->ourCharge($currentMembership, 'PM_CURRENT_AUG', Carbon::parse('2026-08-10'), Carbon::parse('2026-09-09')->endOfDay(), [], 'succeeded');
        $currentMembership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => '2026-09-10',
            'next_billing_date' => '2026-09-10',
        ])->save();

        $migration = require base_path('database/migrations/2026_09_27_120000_repair_gocardless_chargeback_retries_and_wiped_mandates.php');
        $migration->up();

        $this->assertNull(MemberBillingProfile::query()
            ->where('gym_id', $gym->id)->where('user_id', $member->id)->where('provider', 'gocardless')
            ->value('provider_mandate_id'), 'Taking March to September in a week is for the owner to decide.');

        $current = MemberBillingProfile::query()
            ->where('gym_id', $currentGym->id)->where('user_id', $currentMember->id)->where('provider', 'gocardless')
            ->firstOrFail();
        $this->assertSame('MD_CURRENT', $current->provider_mandate_id);
        $this->assertSame('active', $current->mandate_status, 'Its last payment went through.');

        // The nightly run charges nothing for the member who owes months.
        $goCardless = Mockery::mock(GoCardlessService::class);
        $goCardless->shouldReceive('createPaymentForMandate')
            ->withArgs(fn ($gym, string $mandateId): bool => $mandateId === 'MD_CURRENT')
            ->andReturn((object) ['id' => 'PM_CURRENT_SEP']);
        $this->app->instance(GoCardlessService::class, $goCardless);
        $paymentsBefore = Payment::query()->where('membership_id', $membership->id)->count();

        Carbon::setTestNow('2026-09-28 02:00:00');
        (new ProcessBilling())->handle();

        $this->assertSame($paymentsBefore, Payment::query()->where('membership_id', $membership->id)->count());
        $this->assertSame('2026-03-01', $membership->fresh()->next_billing_date?->toDateString());
        $this->assertTrue($membership->fresh()->isPastDue());
    }

    #[Test]
    public function a_mandate_gocardless_cancelled_at_the_gyms_request_leaves_the_pending_charge_to_them(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        [, $member, $membership] = $this->directDebitMembership('monthly');
        $charge = $this->ourCharge($membership, 'PM_GYM_ASKED_GC', Carbon::parse('2026-03-09'), Carbon::parse('2026-04-08')->endOfDay());
        $membership->forceFill(['next_billing_date' => '2026-04-09'])->save();

        // The gym asked GoCardless to cancel its mandates, for example when
        // it stopped using GoCardless.
        (new GoCardlessWebhookService())->handleEvents([[
            'id' => 'EV_GC_CANCELLED_FOR_GYM',
            'resource_type' => 'payments',
            'action' => 'cancelled',
            'links' => ['payment' => 'PM_GYM_ASKED_GC', 'mandate' => 'MD_LIVE'],
            'details' => ['origin' => 'gocardless', 'cause' => 'mandate_cancelled', 'description' => 'The mandate for this payment was cancelled.'],
        ]]);

        $this->assertSame('cancelled', $charge->fresh()->status);
        $membership->refresh();
        $this->assertSame('2026-04-09', $membership->next_billing_date?->toDateString());
        $this->assertFalse($membership->isPastDue());
        Notification::assertNotSentTo($member, MembershipPaymentFailedNotification::class);
    }

    #[Test]
    public function a_direct_debit_the_payer_stopped_at_their_bank_is_owed(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        [, $member, $membership] = $this->directDebitMembership('monthly');
        $charge = $this->ourCharge($membership, 'PM_STOPPED', Carbon::parse('2026-03-09'), Carbon::parse('2026-04-08')->endOfDay());
        $membership->forceFill(['next_billing_date' => '2026-04-09'])->save();

        (new GoCardlessWebhookService())->handleEvents([[
            'id' => 'EV_PAYMENT_STOPPED',
            'resource_type' => 'payments',
            'action' => 'cancelled',
            'links' => ['payment' => 'PM_STOPPED', 'mandate' => 'MD_LIVE'],
            'details' => ['origin' => 'bank', 'cause' => 'payment_stopped', 'description' => 'The payer or their bank stopped this payment.'],
        ]]);

        $this->assertSame('failed', $charge->fresh()->status);
        $membership->refresh();
        $this->assertSame('2026-03-09', $membership->next_billing_date?->toDateString());
        $this->assertTrue($membership->isPastDue());
        Notification::assertSentTo($member, MembershipPaymentFailedNotification::class);
    }

    #[Test]
    public function a_lapsed_member_whose_direct_debit_renewal_failed_can_pay_at_the_desk_and_come_in(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');
        $this->recordWithdrawals();

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 25.00,
            'billing_period' => 'monthly',
            'auto_renew' => true,
            'has_24_7_access' => true,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'payment_method' => 'cash',
            'auto_renew' => false,
            'start_date' => '2026-02-01',
            'end_date' => '2026-03-01',
            'next_billing_date' => null,
            'renewed_at' => null,
            'billing_state' => Membership::BILLING_OK,
        ]);
        $this->connectGoCardless($gym);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'renewal_payment_and_mandate',
            'status' => 'pending',
            'amount' => 25.00,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_LAPSED_FAILED',
        ]);

        // Pay & Renew by Direct Debit onto a plan that renews by itself. The
        // payment has already failed when the checkout completes.
        (new GoCardlessBillingService($this->fakeClientFactory(['PM_LAPSED' => 'failed'])))->completeBillingIntent($intent, [
            'provider_customer_id' => 'CU_LAPSED',
            'provider_mandate_id' => 'MD_LAPSED',
            'mandate_status' => 'pending_submission',
            'provider_payment_id' => 'PM_LAPSED',
        ]);

        $membership->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertTrue($membership->auto_renew);
        $this->assertNull($membership->end_date, 'It renews by itself now, so the old end date goes.');
        $this->assertTrue($membership->isPastDue());
        $this->assertSame('2026-03-11', $membership->next_billing_date?->toDateString());

        Carbon::setTestNow('2026-03-14 10:00:00');
        app(MembershipBillingStateService::class)->settleOutOfBand($membership->fresh(), $this->deskPayment($membership));

        $membership->refresh();
        $this->assertSame('2026-04-11', $membership->next_billing_date?->toDateString());
        $this->assertFalse($membership->isPastDue());
        $this->assertFalse($membership->isExpired());
        $this->assertFalse($membership->isOverdue());

        $result = $this->checkIn($member);
        $this->assertTrue($result['allowed'], (string) ($result['reason'] ?? ''));
    }

    #[Test]
    public function a_lapsed_member_renewed_by_direct_debit_no_longer_carries_the_date_they_expired(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');
        $this->recordWithdrawals();

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 25.00,
            'billing_period' => 'monthly',
            'auto_renew' => true,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'expired_at' => '2026-03-02 02:00:00',
            'payment_method' => 'cash',
            'auto_renew' => false,
            'start_date' => '2026-02-01',
            'end_date' => '2026-03-01',
            'next_billing_date' => null,
            'renewed_at' => null,
            'billing_state' => Membership::BILLING_OK,
        ]);
        $this->connectGoCardless($gym);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'renewal_payment_and_mandate',
            'status' => 'pending',
            'amount' => 25.00,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_LAPSED_PAID',
        ]);

        (new GoCardlessBillingService($this->fakeClientFactory(['PM_LAPSED_PAID' => 'pending_submission'])))->completeBillingIntent($intent, [
            'provider_customer_id' => 'CU_LAPSED_PAID',
            'provider_mandate_id' => 'MD_LAPSED_PAID',
            'mandate_status' => 'pending_submission',
            'provider_payment_id' => 'PM_LAPSED_PAID',
        ]);

        $membership->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        // The reports count a membership as active on a date only when it has
        // no expiry date or one after it.
        $this->assertNull($membership->expired_at);
    }

    #[Test]
    public function a_direct_debit_signup_who_pays_a_failed_first_month_at_the_kiosk_stays_on_direct_debit(): void
    {
        [$gym, $member, $membership] = $this->directDebitSignupWhoseFirstPaymentFailed('BRQ_FIRST_KIOSK', 'PM_FIRST_KIOSK');

        Carbon::setTestNow('2026-03-14 10:00:00');
        $this->payAtTheKiosk($gym, $membership, 'cs_first_month', 3000);

        $this->assertStillBilledByDirectDebit($member, $membership, '2026-04-11', 'MD_FIRST');
    }

    #[Test]
    public function a_member_sold_a_plan_to_pay_for_later_is_announced_when_they_pay_at_the_kiosk(): void
    {
        Event::fake([MembershipCreated::class]);
        Carbon::setTestNow('2026-03-14 10:00:00');
        $gym = $this->stripeReadyGym();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30.00,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'has_24_7_access' => true,
        ]);

        // Sold by staff to be paid for later: made, never switched on.
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_PENDING,
            'payment_method' => 'cash',
            'auto_renew' => false,
            'activated_at' => null,
            'last_payment_date' => null,
        ]);

        $this->payAtTheKiosk($gym, $membership, 'cs_first_payment', 3000);

        $this->assertSame(Membership::STATUS_ACTIVE, $membership->fresh()->status);
        Event::assertDispatchedTimes(MembershipCreated::class, 1);
    }

    #[Test]
    public function a_direct_debit_signup_who_pays_a_failed_first_month_at_the_till_stays_on_direct_debit(): void
    {
        [$gym, $member, $membership] = $this->directDebitSignupWhoseFirstPaymentFailed('BRQ_FIRST_TILL', 'PM_FIRST_TILL');
        $staff = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
        $till = PosRegister::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);

        Carbon::setTestNow('2026-03-14 10:00:00');
        $this->actingAs($staff)->postJson('/pos/register/'.$till->id.'/orders/checkout', [
            'cart_id' => 'cart-first-month',
            'customer_id' => $member->id,
            'renew_membership_id' => $membership->id,
            'items' => [[
                'membership_plan_id' => $membership->membership_plan_id,
                'product_name' => 'Monthly',
                'quantity' => 1,
                'unit_price' => 30.00,
                'tax_rate_percent' => 0,
                'price_includes_tax' => false,
            ]],
            'payments' => [['method' => 'cash', 'amount' => 30.00]],
            'total' => 30.00,
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertStillBilledByDirectDebit($member, $membership, '2026-04-11', 'MD_FIRST');
    }

    #[Test]
    public function a_direct_debit_signup_sent_from_the_kiosk_to_pay_at_reception_stays_on_direct_debit(): void
    {
        [$gym, $member, $membership] = $this->directDebitSignupWhoseFirstPaymentFailed('BRQ_FIRST_RECEPTION', 'PM_FIRST_RECEPTION');
        $checkInLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => ['enabled' => true],
        ]);
        $posLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner'])->id,
        ]);

        Carbon::setTestNow('2026-03-14 10:00:00');

        // The kiosk sends the member to reception with the month they owe.
        $controller = app(\App\Http\Controllers\KioskController::class);
        $renewalToken = (string) (new \ReflectionMethod($controller, 'withKioskRenewalToken'))
            ->invoke($controller, ['membership' => ['id' => $membership->id]], $gym, $checkInLink->token())['renewal_token'];

        $recallId = (int) $this->postJson('/api/kiosk/'.$checkInLink->token().'/check-in/renewal/pay-at-reception', [
            'membership_id' => $membership->id,
            'membership_plan_id' => $membership->membership_plan_id,
            'renewal_token' => $renewalToken,
        ], ['X-Kiosk-Secret' => (string) $checkInLink->secret()])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->json('pending_recall.id');
        $this->assertGreaterThan(0, $recallId);

        // Reception takes the cash.
        $this->postJson('/api/kiosk/'.$posLink->token().'/pos/transactions', [
            'customer_id' => $member->id,
            'recall_transaction_id' => $recallId,
            'payment_method' => 'cash',
            'amount_tendered' => 30.00,
        ], ['X-Kiosk-Secret' => (string) $posLink->secret()])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertStillBilledByDirectDebit($member, $membership, '2026-04-11', 'MD_FIRST');
    }

    #[Test]
    public function a_failure_reported_after_a_pay_and_renew_that_bought_nothing_chases_nobody(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 25.00,
            'billing_period' => 'monthly',
            'auto_renew' => false,
            'has_24_7_access' => true,
        ]);
        // A fixed-term membership, paid up to the end of the month. The
        // member tried to renew it early.
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'cash',
            'auto_renew' => false,
            'start_date' => '2026-03-01',
            'end_date' => '2026-03-31',
            'next_billing_date' => null,
            'billing_state' => Membership::BILLING_OK,
        ]);
        $this->connectGoCardless($gym);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'renewal_payment_and_mandate',
            'status' => 'pending',
            'amount' => 25.00,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_EARLY_RENEWAL_FAILED',
        ]);

        // The checkout completes first and finds the payment already failed,
        // then the payments.failed event for it is processed.
        (new GoCardlessBillingService($this->fakeClientFactory(['PM_EARLY_RENEWAL' => 'failed'])))->completeBillingIntent($intent, [
            'provider_customer_id' => 'CU_EARLY',
            'provider_payment_id' => 'PM_EARLY_RENEWAL',
        ]);
        (new GoCardlessWebhookService())->handleEvents([[
            'id' => 'EV_EARLY_RENEWAL_FAILED',
            'resource_type' => 'payments',
            'action' => 'failed',
            'links' => ['payment' => 'PM_EARLY_RENEWAL'],
            'details' => ['origin' => 'bank', 'cause' => 'insufficient_funds', 'description' => 'The customer did not have enough money.'],
        ]]);

        // Nothing was bought, so nothing is owed: the paid-up member is not
        // stopped at the door or emailed.
        $membership->refresh();
        $this->assertFalse($membership->isPastDue());
        $this->assertSame('2026-03-31', $membership->end_date?->toDateString());
        Notification::assertNotSentTo($member, MembershipPaymentFailedNotification::class);

        $result = $this->checkIn($member);
        $this->assertTrue($result['allowed'], (string) ($result['reason'] ?? ''));

        // Taking it again would buy nothing, whatever the gym's retry rule.
        $gym->setSetting('payments.billing.retry_rule', '4_over_14');
        $payment = Payment::query()->where('provider_payment_id', 'PM_EARLY_RENEWAL')->firstOrFail();
        $this->assertTrue($payment->boughtNothing());
        $this->assertFalse($payment->canBeRetried());
        $this->assertFalse(Payment::query()->retryable($gym)->whereKey($payment->id)->exists());
    }

    #[Test]
    public function a_payto_mandate_that_expired_before_the_charge_was_taken_leaves_the_period_owed(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        [, $member, $membership] = $this->directDebitMembership('monthly');
        $charge = $this->ourCharge($membership, 'PM_PAYTO_EXPIRED', Carbon::parse('2026-03-09'), Carbon::parse('2026-04-08')->endOfDay());
        $membership->forceFill(['next_billing_date' => '2026-04-09'])->save();

        (new GoCardlessWebhookService())->handleEvents([[
            'id' => 'EV_PAYTO_EXPIRED',
            'resource_type' => 'payments',
            'action' => 'cancelled',
            'links' => ['payment' => 'PM_PAYTO_EXPIRED', 'mandate' => 'MD_LIVE'],
            'details' => [
                'origin' => 'gocardless',
                'cause' => 'mandate_cancelled',
                'scheme' => 'faster_payments',
                'description' => 'The mandate expired before the payment could be collected.',
            ],
        ]]);

        $this->assertSame('failed', $charge->fresh()->status);
        $membership->refresh();
        $this->assertSame('2026-03-09', $membership->next_billing_date?->toDateString());
        $this->assertTrue($membership->isPastDue());
        Notification::assertSentTo($member, MembershipPaymentFailedNotification::class);
    }

    // -----------------------------------------------------------------
    // A member whose Direct Debit or card pays by itself, and who is not
    // behind, is not asked to pay in person: the collection takes the
    // period anyway. Paying at the till switched a Direct Debit signup to
    // pay-at-gym while GoCardless went on collecting.
    // -----------------------------------------------------------------

    #[Test]
    public function the_till_will_not_renew_a_direct_debit_member_who_is_not_behind(): void
    {
        [$gym, $member, $membership] = $this->directDebitSignupPaidUp('BRQ_TILL_UP_TO_DATE', 'PM_TILL_UP_TO_DATE');
        $nextDue = $membership->next_billing_date?->toDateString();

        $this->ringUpRenewalAtTheTill($gym, $member, $membership, withRenewalId: true)
            ->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', 'Direct Debit is active for this member.');

        $this->assertStillOnDirectDebitUntouched($membership, $nextDue);
    }

    #[Test]
    public function the_till_will_not_pick_a_direct_debit_membership_to_renew_when_its_plan_is_rung_up(): void
    {
        [$gym, $member, $membership] = $this->directDebitSignupPaidUp('BRQ_TILL_PLAN_TILE', 'PM_TILL_PLAN_TILE');
        $nextDue = $membership->next_billing_date?->toDateString();

        $this->ringUpRenewalAtTheTill($gym, $member, $membership, withRenewalId: false)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Direct Debit is active for this member.');

        $this->assertStillOnDirectDebitUntouched($membership, $nextDue);
    }

    #[Test]
    public function the_till_will_not_renew_a_member_whose_saved_card_is_charged_automatically(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');
        $gym = $this->stripeReadyGym();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30.00,
            'billing_period' => 'monthly',
            'auto_renew' => true,
            'has_24_7_access' => true,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'auto_renew' => true,
            'start_date' => '2026-02-20',
            'end_date' => null,
            'next_billing_date' => '2026-03-20',
            'billing_state' => Membership::BILLING_OK,
        ]);
        MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_saved_card',
            'metadata' => ['payment_method_id' => 'pm_saved_card'],
        ]);

        $this->ringUpRenewalAtTheTill($gym, $member, $membership, withRenewalId: true)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Automatic card payments are active for this member.');

        $membership->refresh();
        $this->assertTrue((bool) $membership->auto_renew);
        $this->assertSame('card', $membership->payment_method);
        $this->assertNull($membership->end_date);
        $this->assertSame('2026-03-20', $membership->next_billing_date?->toDateString());
    }

    #[Test]
    public function the_kiosk_offers_no_payment_while_a_direct_debit_is_on_its_way(): void
    {
        [$gym, $member, $membership] = $this->directDebitSignupPaidUp('BRQ_KIOSK_ON_ITS_WAY', 'PM_KIOSK_ON_ITS_WAY');
        $nextDue = (string) $membership->next_billing_date?->toDateString();
        $member->forceFill(['pin_code' => User::encodePinForStorage('24680')])->save();

        // The collection for the next period has been taken and GoCardless
        // has not confirmed it yet, so the due date has not moved on.
        Carbon::setTestNow(Carbon::parse($nextDue)->addDay()->setTime(10, 0));
        $this->assertTrue($membership->fresh()->isOverdue());
        $this->assertFalse($membership->fresh()->isPastDue());

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => ['enabled' => true],
        ]);
        $headers = ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'door-1'];

        $this->postJson('/api/kiosk/'.$link->token().'/check-in/pin', ['pin' => '24680'], $headers)
            ->assertStatus(400)
            ->assertJsonPath('failure_reason', 'membership_overdue')
            ->assertJsonPath('requires_renewal', false)
            ->assertJsonPath('renewal', null)
            ->assertJsonPath('message', 'Your Direct Debit is active, but your latest payment has not come through yet. Please see reception.');

        // Nor can the renewal screen be driven by hand.
        $this->postJson('/api/kiosk/'.$link->token().'/check-in/renewal/payment-session', [
            'provider' => 'stripe',
            'membership_id' => $membership->id,
        ], $headers)->assertStatus(422)->assertJsonPath('success', false);

        $controller = app(\App\Http\Controllers\KioskController::class);
        $renewalToken = (string) (new \ReflectionMethod($controller, 'withKioskRenewalToken'))
            ->invoke($controller, ['membership' => ['id' => $membership->id]], $gym, $link->token())['renewal_token'];
        $this->postJson('/api/kiosk/'.$link->token().'/check-in/renewal/pay-at-reception', [
            'membership_id' => $membership->id,
            'membership_plan_id' => $membership->membership_plan_id,
            'renewal_token' => $renewalToken,
        ], $headers)->assertStatus(422)->assertJsonPath('success', false);

        $this->postJson('/api/kiosk/'.$link->token().'/check-in/renewal/complete', [
            'provider' => 'stripe',
            'payment_token' => 'cs_not_used',
            'membership_id' => $membership->id,
        ], $headers)->assertStatus(422)->assertJsonPath('success', false);

        $this->assertStillOnDirectDebitUntouched($membership, $nextDue);
    }

    #[Test]
    public function the_kiosk_till_will_not_start_a_renewal_for_a_direct_debit_member(): void
    {
        [$gym, , $membership] = $this->directDebitSignupPaidUp('BRQ_KIOSK_TILL', 'PM_KIOSK_TILL');
        $posLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner'])->id,
        ]);

        $this->getJson('/api/kiosk/'.$posLink->token().'/pos/renewal-context/'.$membership->id, [
            'X-Kiosk-Secret' => (string) $posLink->secret(),
        ])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Direct Debit is active for this member.');
    }

    #[Test]
    public function staff_pay_and_renew_does_not_start_a_second_direct_debit_payment(): void
    {
        [$gym, , $membership] = $this->directDebitSignupPaidUp('BRQ_STAFF_RENEW', 'PM_STAFF_RENEW');
        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
        $intentsBefore = BillingIntent::query()->count();

        $this->actingAs($owner)
            ->postJson(route('memberships.renew', ['membership' => $membership->id]))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Direct Debit is active for this member.');

        $this->assertSame($intentsBefore, BillingIntent::query()->count());
    }

    #[Test]
    public function the_till_opened_from_a_membership_page_says_the_direct_debit_is_active(): void
    {
        [$gym, , $membership] = $this->directDebitSignupPaidUp('BRQ_TILL_LINK', 'PM_TILL_LINK');

        $opened = app(\App\Services\Pos\PosTillDeepLink::class)->resolve(
            $gym,
            \Illuminate\Http\Request::create('/pos', 'GET', ['renew_membership_id' => $membership->id]),
        );

        $this->assertNull($opened['renewal']);
        $this->assertSame('Direct Debit is active for this member.', $opened['problem']);
    }

    /**
     * Tapping the member's plan tile sends no renewal id, so nothing said
     * the Direct Debit was active until the sale was rung up, after the
     * reader had charged the card. The till now reads it off the member
     * before it opens payment.
     */
    #[Test]
    public function the_till_is_told_a_direct_debit_member_cannot_pay_for_their_plan_before_payment_opens(): void
    {
        [$gym, $member, $membership] = $this->directDebitSignupPaidUp('BRQ_TILL_TILE', 'PM_TILL_TILE');

        $this->memberOnTheTill($gym, $member)
            ->assertOk()
            ->assertJsonPath('customer.till_payment_refusal.membership_plan_id', (int) $membership->membership_plan_id)
            ->assertJsonPath('customer.till_payment_refusal.message', 'Direct Debit is active for this member.');
    }

    #[Test]
    public function the_till_can_still_take_a_missed_direct_debit_payment(): void
    {
        [$gym, $member] = $this->directDebitSignupWhoseFirstPaymentFailed('BRQ_TILL_TILE_DUE', 'PM_TILL_TILE_DUE');

        $this->memberOnTheTill($gym, $member)
            ->assertOk()
            ->assertJsonPath('customer.till_payment_refusal', null);
    }

    /**
     * renewed_at is what the Reach "membership renewal" email, the renewals
     * report and the class-credit period read. Every completed checkout
     * stamped it, so a member who joined by Direct Debit that day was told
     * their membership had renewed.
     */
    #[Test]
    public function joining_by_direct_debit_is_not_recorded_as_a_renewal(): void
    {
        [, , $membership] = $this->directDebitSignupPaidUp('BRQ_JOIN_PAID', 'PM_JOIN_PAID');

        $this->assertNull($membership->renewed_at);
    }

    #[Test]
    public function joining_by_direct_debit_with_a_failed_first_payment_is_not_recorded_as_a_renewal(): void
    {
        [, , $membership] = $this->directDebitSignupWhoseFirstPaymentFailed('BRQ_JOIN_FAILED', 'PM_JOIN_FAILED');

        $this->assertNull($membership->renewed_at);
    }

    #[Test]
    public function moving_a_membership_onto_direct_debit_with_nothing_to_pay_is_not_recorded_as_a_renewal(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30.00,
            'billing_period' => 'monthly',
            'auto_renew' => true,
            'has_24_7_access' => true,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'cash',
            'auto_renew' => false,
            'start_date' => '2026-03-01',
            'end_date' => '2026-04-01',
            'renewed_at' => null,
            'billing_state' => Membership::BILLING_OK,
        ]);
        $this->connectGoCardless($gym);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'mandate_only',
            'status' => 'pending',
            'amount' => 0,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_SWITCH_ONLY',
        ]);

        (new GoCardlessBillingService($this->fakeClientFactory([])))->completeBillingIntent($intent, [
            'provider_customer_id' => 'CU_SWITCH',
            'provider_mandate_id' => 'MD_SWITCH',
            'mandate_status' => 'pending_submission',
        ]);

        $membership->refresh();
        $this->assertSame('direct_debit', $membership->payment_method);
        $this->assertNull($membership->renewed_at);
    }

    #[Test]
    public function pay_and_renew_by_direct_debit_is_still_recorded_as_a_renewal(): void
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 25.00,
            'billing_period' => 'monthly',
            'auto_renew' => false,
            'has_24_7_access' => true,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'payment_method' => 'cash',
            'auto_renew' => false,
            'start_date' => '2026-02-01',
            'end_date' => '2026-03-01',
            'next_billing_date' => null,
            'renewed_at' => null,
            'billing_state' => Membership::BILLING_OK,
        ]);
        $this->connectGoCardless($gym);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'renewal_payment_and_mandate',
            'status' => 'pending',
            'amount' => 25.00,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_PAY_AND_RENEW',
        ]);

        (new GoCardlessBillingService($this->fakeClientFactory(['PM_PAY_AND_RENEW' => 'pending_submission'])))->completeBillingIntent($intent, [
            'provider_customer_id' => 'CU_RENEW',
            'provider_payment_id' => 'PM_PAY_AND_RENEW',
        ]);

        $membership->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertTrue($membership->renewed_at?->equalTo(now()));
    }

    /** What the till loads when the cashier puts this member on a sale. */
    private function memberOnTheTill(Gym $gym, User $member): \Illuminate\Testing\TestResponse
    {
        $staff = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
        $till = PosRegister::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);

        return $this->actingAs($staff)->getJson('/pos/register/'.$till->id.'/customers/'.$member->id.'/detail');
    }

    /**
     * A member who joined through the website's GoCardless checkout and whose
     * first Direct Debit is on its way. The checkout records no renewal
     * choice, as for every website signup.
     *
     * @return array{0: Gym, 1: User, 2: Membership}
     */
    private function directDebitSignupPaidUp(string $billingRequestId, string $paymentId): array
    {
        Carbon::setTestNow('2026-03-11 09:00:00');

        $gym = $this->stripeReadyGym();
        [$member, $intent] = $this->newMemberCheckout($billingRequestId, $gym);
        $this->completeCheckout($intent, $paymentId, 'pending_submission');

        $membership = Payment::query()->where('provider_payment_id', $paymentId)->firstOrFail()->membership()->firstOrFail();
        $this->assertNull($membership->renewal_preference_source);
        $this->assertFalse($membership->isPastDue());
        $this->assertTrue((bool) $membership->auto_renew);
        $this->assertSame('direct_debit', $membership->payment_method);
        $this->assertNotNull($membership->next_billing_date);

        return [$gym, $member, $membership];
    }

    /**
     * Cash for one more period, rung up on the staffed till: either opened
     * from the membership ("renew on the till") or by tapping the plan with
     * the member on the sale.
     */
    private function ringUpRenewalAtTheTill(Gym $gym, User $member, Membership $membership, bool $withRenewalId): \Illuminate\Testing\TestResponse
    {
        $staff = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
        $till = PosRegister::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);
        $price = round((float) $membership->membershipPlan()->value('price'), 2);

        return $this->actingAs($staff)->postJson('/pos/register/'.$till->id.'/orders/checkout', array_filter([
            'cart_id' => 'cart-renew-'.$membership->id,
            'customer_id' => $member->id,
            'renew_membership_id' => $withRenewalId ? $membership->id : null,
            'items' => [[
                'membership_plan_id' => $membership->membership_plan_id,
                'product_name' => 'Monthly',
                'quantity' => 1,
                'unit_price' => $price,
                'tax_rate_percent' => 0,
                'price_includes_tax' => false,
            ]],
            'payments' => [['method' => 'cash', 'amount' => $price]],
            'total' => $price,
        ], static fn ($value): bool => $value !== null));
    }

    /**
     * Nothing was taken and nothing about how the member pays has moved.
     */
    private function assertStillOnDirectDebitUntouched(Membership $membership, ?string $nextDue): void
    {
        $membership->refresh();
        $this->assertTrue((bool) $membership->auto_renew);
        $this->assertSame('direct_debit', $membership->payment_method);
        $this->assertNull($membership->end_date);
        $this->assertSame($nextDue, $membership->next_billing_date?->toDateString());
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertFalse(
            Payment::query()->where('membership_id', $membership->id)->where('payment_provider', '!=', 'gocardless')->exists(),
            'No money was taken in person.',
        );
    }

    /**
     * A member who joined through the website's GoCardless checkout, whose
     * first payment failed. The checkout records no renewal choice, as for
     * every website signup. Their Direct Debit subscription has since ended,
     * so the nightly run takes each month from the mandate.
     *
     * @return array{0: Gym, 1: User, 2: Membership}
     */
    private function directDebitSignupWhoseFirstPaymentFailed(string $billingRequestId, string $paymentId): array
    {
        Carbon::setTestNow('2026-03-11 09:00:00');
        $this->recordWithdrawals();

        $gym = $this->stripeReadyGym();
        [$member, $intent] = $this->newMemberCheckout($billingRequestId, $gym);
        $this->completeCheckout($intent, $paymentId, 'failed');

        $membership = Payment::query()->where('provider_payment_id', $paymentId)->firstOrFail()->membership()->firstOrFail();
        $this->assertNull($membership->renewal_preference_source);
        $this->assertTrue($membership->isPastDue());
        $this->assertSame('direct_debit', $membership->payment_method);

        MemberBillingProfile::query()
            ->where('gym_id', $gym->id)
            ->where('user_id', $member->id)
            ->where('provider', 'gocardless')
            ->update(['provider_subscription_id' => null, 'subscription_status' => null]);

        return [$gym, $member, $membership];
    }

    /**
     * Paying a missed month in person settles that month and nothing else.
     * The member stays on Direct Debit, is let in, and the mandate is
     * charged on the next due date. Switched to paying at the gym instead,
     * an automatic membership has no end date, so they were never due again
     * and the nightly run never charged them again.
     */
    private function assertStillBilledByDirectDebit(User $member, Membership $membership, string $nextDue, string $mandateId): void
    {
        $membership->refresh();
        $this->assertTrue((bool) $membership->auto_renew, 'Paying a missed month in person does not turn Direct Debit off.');
        $this->assertSame('direct_debit', $membership->payment_method);
        $this->assertNull($membership->end_date);
        $this->assertSame($nextDue, $membership->next_billing_date?->toDateString());
        $this->assertFalse($membership->isPastDue());
        $this->assertFalse($membership->isOverdue());
        $this->assertTrue(app(MembershipRenewalChargeService::class)->willChargeNextPeriodAutomatically($membership));

        $result = $this->checkIn($member);
        $this->assertTrue($result['allowed'], (string) ($result['reason'] ?? ''));

        $goCardless = Mockery::mock(GoCardlessService::class);
        $goCardless->shouldReceive('createPaymentForMandate')
            ->once()
            ->withArgs(fn ($gym, string $chargedMandate): bool => $chargedMandate === $mandateId)
            ->andReturn((object) ['id' => 'PM_NEXT_MONTH']);
        $this->app->instance(GoCardlessService::class, $goCardless);

        Carbon::setTestNow($nextDue.' 02:00:00');
        (new ProcessBilling())->handle();

        $charge = Payment::query()->where('provider_payment_id', 'PM_NEXT_MONTH')->firstOrFail();
        $this->assertSame((int) $membership->id, (int) $charge->membership_id);
        $this->assertSame($nextDue, $charge->billing_period_start?->toDateString());
    }

    /**
     * The member pays by card on the sign-in kiosk's renewal screen.
     */
    private function payAtTheKiosk(Gym $gym, Membership $membership, string $sessionId, int $amountInPence): void
    {
        config(['services.stripe.secret' => 'sk_test_gaps_kiosk']);
        $stripe = FakeStripeHttpClient::install();

        try {
            $link = KioskLink::factory()->create([
                'gym_id' => $gym->id,
                'type' => KioskLink::TYPE_CHECK_IN,
                'settings' => ['enabled' => true],
            ]);
            $stripe->stub('GET', '/v1/checkout/sessions/'.$sessionId, [
                'id' => $sessionId,
                'object' => 'checkout.session',
                'payment_status' => 'paid',
                'amount_total' => $amountInPence,
                'currency' => 'gbp',
                'customer' => 'cus_gaps_kiosk',
                'payment_intent' => [
                    'id' => 'pi_'.$sessionId,
                    'object' => 'payment_intent',
                    'payment_method' => [
                        'id' => 'pm_gaps_kiosk',
                        'object' => 'payment_method',
                        'card' => ['brand' => 'visa', 'last4' => '4242'],
                    ],
                ],
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'kiosk_token' => $link->token(),
                    'membership_id' => (string) $membership->id,
                    'membership_plan_id' => (string) $membership->membership_plan_id,
                    'source' => 'kiosk_checkin_renewal',
                    'save_card_for_renewals' => '0',
                    'member_chose_auto_renew' => '0',
                ],
            ]);

            $this->postJson('/api/kiosk/'.$link->token().'/check-in/renewal/complete', [
                'provider' => 'stripe',
                'payment_token' => $sessionId,
                'membership_id' => $membership->id,
                'membership_plan_id' => $membership->membership_plan_id,
            ], ['X-Kiosk-Secret' => (string) $link->secret()])
                ->assertOk()
                ->assertJson(['success' => true]);
        } finally {
            FakeStripeHttpClient::uninstall();
        }
    }

    /**
     * @return array{0: Gym, 1: User, 2: Membership}
     */
    private function directDebitMembership(string $billingPeriod, string $mandateId = 'MD_LIVE', ?Gym $gym = null): array
    {
        $gym ??= Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 25.00,
            'billing_period' => $billingPeriod,
            'billing_interval' => 1,
            'auto_renew' => true,
            'has_24_7_access' => true,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'direct_debit',
            'auto_renew' => true,
            'start_date' => '2026-01-01',
            'end_date' => null,
            'gocardless_mandate_id' => $mandateId,
            'billing_state' => Membership::BILLING_OK,
        ]);

        MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_LIVE',
            'provider_mandate_id' => $mandateId,
            'mandate_status' => 'active',
        ]);

        return [$gym, $member, $membership];
    }

    /**
     * A new member's GoCardless checkout for a monthly plan that renews by
     * itself, ready to complete.
     *
     * @return array{0: User, 1: BillingIntent}
     */
    private function newMemberCheckout(string $billingRequestId, ?Gym $gym = null): array
    {
        $gym ??= Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30.00,
            'billing_period' => 'monthly',
            'auto_renew' => true,
            'has_24_7_access' => true,
        ]);
        $this->connectGoCardless($gym);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 30.00,
            'currency' => 'GBP',
            'provider_billing_request_id' => $billingRequestId,
        ]);

        return [$member, $intent];
    }

    private function completeCheckout(BillingIntent $intent, string $paymentId, string $paymentStatus): void
    {
        (new GoCardlessBillingService($this->fakeClientFactory([$paymentId => $paymentStatus])))->completeBillingIntent($intent, [
            'provider_customer_id' => 'CU_FIRST',
            'provider_mandate_id' => 'MD_FIRST',
            'mandate_status' => 'pending_submission',
            'provider_payment_id' => $paymentId,
        ]);
    }

    /**
     * A renewal charge the nightly run made on the member's mandate.
     *
     * @param array<string, mixed> $metadata
     */
    private function ourCharge(Membership $membership, string $providerId, Carbon $start, Carbon $end, array $metadata = [], string $status = 'pending'): Payment
    {
        return Payment::factory()->forMembership($membership)->create([
            'provider_payment_id' => $providerId,
            'provider_mandate_id' => (string) ($membership->gocardless_mandate_id ?: 'MD_LIVE'),
            'amount' => 25.00,
            'status' => $status,
            'processed_at' => $status === 'succeeded' ? now() : null,
            'is_recurring' => true,
            'scheduled_date' => $start->toDateString(),
            'billing_period_start' => $start->copy()->startOfDay(),
            'billing_period_end' => $end,
            'metadata' => array_merge([
                'charge_mode' => StripeMemberBillingService::CHARGE_MODE_OFF_SESSION,
                'source' => 'process_billing',
            ], $metadata),
        ]);
    }

    /**
     * Cash taken at reception for the period the member owes.
     */
    private function deskPayment(Membership $membership): Payment
    {
        return Payment::factory()->forMembership($membership)->create([
            'payment_method' => 'cash',
            'payment_provider' => 'manual',
            'provider_payment_id' => null,
            'status' => 'succeeded',
            'processed_at' => now(),
            'is_recurring' => true,
            'scheduled_date' => null,
            'billing_period_start' => null,
            'billing_period_end' => null,
            'metadata' => ['source' => 'staff_recorded_payment'],
        ]);
    }

    /**
     * What the door decides for this member right now.
     *
     * @return array<string, mixed>
     */
    private function checkIn(User $member): array
    {
        $method = new \ReflectionMethod(CheckInService::class, 'validateMembership');

        return $method->invoke(app(CheckInService::class), $member->fresh());
    }

    private function goCardlessThatMustNotCharge(): GoCardlessService
    {
        $goCardless = Mockery::mock(GoCardlessService::class);
        $goCardless->shouldNotReceive('createPaymentForMandate');

        return $goCardless;
    }

    private function recordWithdrawals(): object
    {
        $fake = new class(new GoCardlessClientFactory) extends GoCardlessBillingService {
            /** @var array<int, string> */
            public array $cancelled = [];

            public function cancelPendingPayment(Gym $gym, string $providerPaymentId): void
            {
                $this->cancelled[] = $providerPaymentId;
            }
        };

        $this->app->instance(GoCardlessBillingService::class, $fake);

        return $fake;
    }

    /**
     * A gym whose kiosk takes card payments through Stripe.
     */
    private function stripeReadyGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'gaps-kiosk-'.uniqid(),
            'name' => 'Kiosk package',
            'description' => 'Kiosk package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['kiosk' => true, 'kiosk_pin' => true, 'kiosk_qr_code' => true, 'epos' => true],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'country' => 'GB',
            'kiosk_settings' => ['enabled' => true, 'check_in_methods' => ['pin', 'qr_code']],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_test_gaps_kiosk',
            'access_token' => 'sk_test_connected_account',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
            'metadata' => ['details_submitted' => true, 'charges_enabled' => true, 'payouts_enabled' => true],
        ]);

        return $gym;
    }

    private function connectGoCardless(Gym $gym): void
    {
        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_creditor_id' => 'CR_GAPS',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }

    /**
     * Answers the GoCardless calls a checkout completion makes, with each
     * payment's status set by the test. No network.
     *
     * @param array<string, string> $paymentStatuses
     */
    private function fakeClientFactory(array $paymentStatuses): GoCardlessClientFactory
    {
        return new class($paymentStatuses) extends GoCardlessClientFactory {
            /**
             * @param array<string, string> $paymentStatuses
             */
            public function __construct(private readonly array $paymentStatuses) {}

            public function makeForConnection(GymPaymentConnection $connection): object
            {
                $statuses = $this->paymentStatuses;

                return new class($statuses) {
                    /**
                     * @param array<string, string> $statuses
                     */
                    public function __construct(private readonly array $statuses) {}

                    public function payments(): object
                    {
                        return new class($this->statuses) {
                            /**
                             * @param array<string, string> $statuses
                             */
                            public function __construct(private readonly array $statuses) {}

                            public function get(string $paymentId): object
                            {
                                return (object) ['id' => $paymentId, 'status' => $this->statuses[$paymentId] ?? 'pending_submission'];
                            }
                        };
                    }

                    public function subscriptions(): object
                    {
                        return new class {
                            public function create(array $payload): object
                            {
                                return (object) [
                                    'id' => 'SB_GAPS_1',
                                    'status' => 'active',
                                    'start_date' => $payload['params']['start_date'] ?? null,
                                ];
                            }
                        };
                    }
                };
            }
        };
    }
}
