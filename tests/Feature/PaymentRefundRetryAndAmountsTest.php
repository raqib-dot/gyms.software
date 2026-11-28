<?php

namespace Tests\Feature;

use App\Events\PaymentSucceeded;
use App\Exceptions\PaymentException;
use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\MembershipBillingStateService;
use App\Services\MembershipRenewalChargeService;
use App\Services\PaymentService;
use App\Services\StripeMemberBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Money amounts on the payments ledger and its Retry and Refund buttons.
 *
 * - A refund compares pounds and pence exactly, so the last penny of a part
 *   refunded payment can still be given back.
 * - Amounts smaller than a penny are refused rather than saved as £0.00.
 * - Retry on a nightly card charge makes a new attempt, because Stripe
 *   replays the first answer for a request key it has already seen.
 */
class PaymentRefundRetryAndAmountsTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $owner;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureGymHasCurrentPlan::class]);
        $this->travelTo(Carbon::parse('2026-09-26 10:00:00'));

        $this->gym = Gym::factory()->create(['currency' => 'GBP', 'country' => 'GB']);
        $this->owner = User::factory()->gymOwner()->create(['gym_id' => $this->gym->id]);
        $this->member = User::factory()->member()->create(['gym_id' => $this->gym->id]);
    }

    // -----------------------------------------------------------------
    // Refunds
    // -----------------------------------------------------------------

    #[Test]
    public function the_rest_of_a_part_refunded_payment_can_be_refunded_to_the_penny(): void
    {
        $payment = $this->cashPayment(25.56);

        $this->refund($payment, 10)->assertOk();
        // 25.56 - 10.00 is 15.559999... in floating point.
        $this->refund($payment, 15.56)->assertOk();

        $payment->refresh();
        $this->assertSame('refunded', $payment->status);
        $this->assertSame('25.56', (string) $payment->refund_amount);
    }

    #[Test]
    public function the_last_penny_can_be_refunded_and_the_payment_then_reads_as_refunded(): void
    {
        $payment = $this->cashPayment(25.56);

        $this->refund($payment, 10)->assertOk();
        $this->refund($payment, 15.55)->assertOk();
        $this->assertSame('succeeded', $payment->fresh()->status);

        $this->refund($payment, 0.01)->assertOk();

        $payment->refresh();
        $this->assertSame('refunded', $payment->status);
        $this->assertSame('25.56', (string) $payment->refund_amount);

        // Nothing is left, so a further penny is refused.
        $this->refund($payment, 0.01)->assertStatus(422);
    }

    #[Test]
    public function a_refund_one_penny_over_what_is_left_is_still_refused(): void
    {
        $payment = $this->cashPayment(25.56);

        $this->refund($payment, 10)->assertOk();
        $this->refund($payment, 15.57)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Refund amount exceeds payment amount');

        $this->assertSame('10.00', (string) $payment->fresh()->refund_amount);
    }

    #[Test]
    public function the_payment_model_marks_a_full_refund_made_in_parts_as_refunded(): void
    {
        $payment = $this->cashPayment(0.30);

        $this->assertTrue($payment->processRefund(0.10, 'first'));
        $this->assertTrue($payment->fresh()->processRefund(0.20, 'second'));

        // 0.10 + 0.20 is 0.30000000000000004 in floating point.
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertSame(0.0, $payment->fresh()->net_amount);
    }

    #[Test]
    public function a_refund_smaller_than_a_penny_is_refused(): void
    {
        $payment = $this->cashPayment(20.00);

        $this->refund($payment, 0.004)->assertStatus(422)->assertJsonValidationErrors('amount');

        $this->assertSame('0.00', (string) $payment->fresh()->refund_amount);
        $this->assertSame(1, Payment::query()->count(), 'No refund ledger row is written.');
    }

    // -----------------------------------------------------------------
    // Cash taken from the ledger
    // -----------------------------------------------------------------

    #[Test]
    public function cash_smaller_than_a_penny_is_refused_not_saved_as_nothing(): void
    {
        $this->actingAs($this->owner)
            ->postJson(route('payments.collect'), ['member_id' => $this->member->id, 'amount' => 0.004])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->actingAs($this->owner)
            ->postJson(route('payments.collect'), ['member_id' => $this->member->id, 'amount' => 12.345])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertSame(0, Payment::query()->count());
    }

    #[Test]
    public function cash_in_pounds_and_pence_is_still_recorded(): void
    {
        $this->actingAs($this->owner)
            ->postJson(route('payments.collect'), ['member_id' => $this->member->id, 'amount' => '12.50'])
            ->assertOk()
            ->assertJsonPath('message', 'Payment recorded.');

        $this->assertSame('12.50', (string) Payment::query()->sole()->amount);
    }

    // -----------------------------------------------------------------
    // Retry
    // -----------------------------------------------------------------

    #[Test]
    public function retrying_a_declined_nightly_card_charge_makes_a_new_attempt_with_its_own_stripe_key(): void
    {
        Event::fake([PaymentSucceeded::class]);

        [$membership, $failed] = $this->declinedNightlyCharge();
        $charged = $this->fakeStripeCharge(succeeds: true);

        $this->actingAs($this->owner)
            ->postJson(route('payments.retry', $failed))
            ->assertOk()
            ->assertJsonPath('message', 'Payment collected.');

        $this->assertCount(1, $charged, 'The card is charged once.');
        $attempt = $charged[0];
        $this->assertNotSame((int) $failed->id, (int) $attempt->id, 'Retry must not charge the declined row again.');
        $this->assertNotSame((string) $failed->uuid, (string) $attempt->uuid, 'Stripe\'s key follows the row\'s uuid.');

        $failed->refresh();
        $this->assertSame('cancelled', $failed->status);
        $this->assertSame((int) $attempt->id, (int) data_get($failed->metadata, 'superseded_by_payment_id'));

        $attempt->refresh();
        $this->assertSame('succeeded', $attempt->status);
        $this->assertSame((int) $membership->id, (int) $attempt->membership_id);
        $this->assertSame('39.99', (string) $attempt->amount);

        $this->assertSame(Membership::BILLING_OK, $membership->fresh()->billing_state);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    }

    #[Test]
    public function a_retry_that_is_declined_again_uses_up_one_attempt_not_two(): void
    {
        [, $failed] = $this->declinedNightlyCharge();
        $charged = $this->fakeStripeCharge(succeeds: false);

        $this->actingAs($this->owner)
            ->postJson(route('payments.retry', $failed))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Payment collection failed: The card was declined.');

        $this->assertCount(1, $charged);
        $attempt = $charged[0]->fresh();
        $this->assertNotSame((int) $failed->id, (int) $attempt->id);
        $this->assertSame('failed', $attempt->status);
        $this->assertSame(2, (int) $attempt->retry_count, 'The nightly attempt plus this one.');
        $this->assertSame('cancelled', $failed->fresh()->status);

        // The superseded row cannot be pressed again; the new one can.
        $this->actingAs($this->owner)
            ->postJson(route('payments.retry', $failed))
            ->assertStatus(422);
        $this->assertCount(1, $charged, 'Pressing Retry on the old row charges nothing.');
        $this->assertTrue($attempt->canBeRetried());
    }

    #[Test]
    public function a_retry_whose_new_payment_cannot_be_saved_leaves_the_failed_one_to_try_again(): void
    {
        [$membership, $failed] = $this->declinedNightlyCharge();
        $charged = $this->fakeStripeCharge(succeeds: true);

        // A database hiccup during the nightly sweep: the new row is never
        // written. (Not worded as a deadlock: Laravel leaves those for the
        // outer transaction to undo, and this test already runs inside one.)
        Payment::creating(function (): void {
            throw new \RuntimeException('Could not write the new payment row');
        });

        try {
            app(MembershipRenewalChargeService::class)->retryOutstanding($membership, force: true);
            $this->fail('The insert should have failed.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Could not write', $e->getMessage());
        }

        $this->assertCount(0, $charged, 'Nothing is charged.');

        // Still failed, with its retry date, so the nightly sweep, the portal
        // and the ledger's Retry button can all still find it.
        $failed->refresh();
        $this->assertSame('failed', $failed->status);
        $this->assertNotNull($failed->next_retry_at);
        $this->assertNull(data_get($failed->metadata, 'superseded_by_payment_id'));
        $this->assertTrue(
            app(MembershipBillingStateService::class)->openRecurringPayments($membership)
                ->contains(fn (Payment $payment): bool => (int) $payment->id === (int) $failed->id)
        );
    }

    #[Test]
    public function a_failed_charge_someone_else_retried_in_the_meantime_is_not_charged_again(): void
    {
        [$membership, $failed] = $this->declinedNightlyCharge();

        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldNotReceive('chargeSavedCard');
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        // The row is read while still failed, and another retry (a second
        // press of Retry, or the nightly sweep) claims it straight after.
        $state = Mockery::mock(MembershipBillingStateService::class)->makePartial();
        $state->shouldReceive('openRecurringPayments')
            ->andReturnUsing(function (Membership $membership) use ($failed) {
                $stale = (new MembershipBillingStateService)->openRecurringPayments($membership);
                Payment::query()->withoutGlobalScopes()->whereKey($failed->id)->update(['status' => 'cancelled']);

                return $stale;
            });
        $this->app->instance(MembershipBillingStateService::class, $state);
        $this->app->forgetInstance(MembershipRenewalChargeService::class);

        $this->assertNull(app(MembershipRenewalChargeService::class)->retryOutstanding($membership, force: true));
        $this->assertSame(1, Payment::query()->withoutGlobalScopes()->where('membership_id', $membership->id)->count(), 'No new attempt row.');
    }

    #[Test]
    public function a_retried_card_charge_still_going_through_does_not_mention_the_bank(): void
    {
        [, $failed] = $this->declinedNightlyCharge();

        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('chargeSavedCard')->once()
            ->andReturnUsing(function (Membership $membership, Payment $payment): bool {
                $payment->forceFill(['status' => 'processing'])->save();

                return false;
            });
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        $this->actingAs($this->owner)
            ->postJson(route('payments.retry', $failed))
            ->assertOk()
            ->assertJsonPath('message', 'The card payment is still going through. It will show as paid once the card company confirms it.');
    }

    #[Test]
    public function a_refund_given_in_fractions_of_a_penny_asks_the_provider_for_whole_pence(): void
    {
        $payment = $this->cashPayment(25.56);
        $payment->forceFill(['refund_amount' => 10.00])->save();

        $service = new class extends PaymentService
        {
            /** @var array<int, float> */
            public array $asked = [];

            protected function processProviderRefund(Payment $payment, float $amount): array
            {
                $this->asked[] = $amount;

                return ['success' => true, 'refund_id' => 're_test_1'];
            }
        };

        // 15.564 against 15.56 left passes the check in pence. The provider,
        // the payment and the ledger row must all get 15.56.
        $service->refundPaymentRecord($payment, 15.564, 'Requested by member', $this->owner);

        $this->assertSame([15.56], $service->asked);
        $this->assertSame('refunded', $payment->fresh()->status);
        $entry = Payment::query()->withoutGlobalScopes()->where('metadata->refund_for_payment_id', $payment->id)->sole();
        $this->assertSame('-15.56', (string) $entry->amount);
        $this->assertSame(15.56, data_get($payment->fresh()->metadata, 'refund_events.0.amount'));
    }

    #[Test]
    public function a_refund_that_rounds_to_nothing_is_refused_before_the_provider_is_asked(): void
    {
        $payment = $this->cashPayment(20.00);

        $service = new class extends PaymentService
        {
            /** @var array<int, float> */
            public array $asked = [];

            protected function processProviderRefund(Payment $payment, float $amount): array
            {
                $this->asked[] = $amount;

                return ['success' => true, 'refund_id' => 're_test_2'];
            }
        };

        try {
            $service->refundPaymentRecord($payment, 0.004, 'Requested by member', $this->owner);
            $this->fail('A refund of less than a penny should be refused.');
        } catch (PaymentException $e) {
            $this->assertStringContainsString('at least 0.01', $e->getMessage());
        }

        $this->assertSame([], $service->asked);
        $this->assertSame('succeeded', $payment->fresh()->status);
    }

    #[Test]
    public function retry_does_not_mark_a_failed_stripe_invoice_paid_without_taking_money(): void
    {
        Event::fake([PaymentSucceeded::class]);

        // The member's membership is on the row, so the refusal below comes
        // from the charge-mode check alone, not from a missing membership.
        $membership = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'payment_method' => 'card',
        ]);

        // A Stripe subscription invoice the webhook recorded as failed. There
        // is no charge we can make for it from the ledger.
        $invoice = Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'membership_id' => $membership->id,
            'is_recurring' => true,
            'user_id' => $this->member->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'provider_payment_id' => 'in_test_1',
            'amount' => 39.99,
            'status' => 'failed',
            'retry_count' => 0,
            'metadata' => ['source' => 'stripe_connect_invoice', 'stripe_invoice_id' => 'in_test_1'],
        ]);
        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldNotReceive('chargeSavedCard');
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        $this->actingAs($this->owner)
            ->postJson(route('payments.retry', $invoice))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Payment collection failed: This card payment cannot be taken again from here. Ask the member to pay at the desk or from their account.');

        $invoice->refresh();
        $this->assertSame('failed', $invoice->status);
        $this->assertSame('in_test_1', $invoice->provider_payment_id);
        $this->assertSame(0, (int) $invoice->retry_count);
        Event::assertNotDispatched(PaymentSucceeded::class);
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    private function cashPayment(float $amount): Payment
    {
        return Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member->id,
            'payment_method' => 'cash',
            'payment_provider' => 'manual',
            'amount' => $amount,
            'refund_amount' => 0,
            'status' => 'succeeded',
            'processed_at' => now(),
            'metadata' => [],
        ]);
    }

    private function refund(Payment $payment, float $amount): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->owner)->postJson(route('payments.refund', $payment), [
            'amount' => $amount,
            'reason' => 'Requested by member',
        ]);
    }

    /**
     * An active automatic membership with a saved card, whose nightly
     * charge was declined: the row the ledger offers Retry on.
     *
     * @return array{0: Membership, 1: Payment}
     */
    private function declinedNightlyCharge(): array
    {
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Gold',
            'price' => 39.99,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'auto_renew' => true,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'payment_method' => 'card',
            'start_date' => today()->subMonths(2)->toDateString(),
            'next_billing_date' => today()->toDateString(),
        ]);

        MemberBillingProfile::query()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_test_1',
            'metadata' => ['payment_method_id' => 'pm_test_1', 'card_brand' => 'visa', 'card_last4' => '4242'],
        ]);

        $failed = Payment::query()->create([
            'gym_id' => $this->gym->id,
            'membership_id' => $membership->id,
            'user_id' => $this->member->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'provider_customer_id' => 'cus_test_1',
            'amount' => 39.99,
            'currency' => 'GBP',
            'status' => 'failed',
            'failure_reason' => 'The card was declined.',
            'failure_code' => 'card_declined',
            'scheduled_date' => today()->toDateString(),
            'is_recurring' => true,
            'billing_period_start' => today()->startOfDay(),
            'billing_period_end' => today()->addMonthNoOverflow()->subDay(),
            'retry_count' => 1,
            'next_retry_at' => now()->addDay(),
            'metadata' => [
                'charge_mode' => StripeMemberBillingService::CHARGE_MODE_OFF_SESSION,
                'source' => 'process_billing',
                'attempt' => 1,
            ],
        ]);

        $membership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now(),
        ])->save();

        return [$membership->fresh(), $failed->fresh()];
    }

    /**
     * Stands in for Stripe and keeps every Payment row it was asked to charge.
     *
     * @return \ArrayObject<int, Payment>
     */
    private function fakeStripeCharge(bool $succeeds): \ArrayObject
    {
        $charged = new \ArrayObject();

        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('chargeSavedCard')
            ->andReturnUsing(function (Membership $membership, Payment $payment) use ($succeeds, $charged): bool {
                $charged[] = $payment;

                if ($succeeds) {
                    $payment->markAsSuccessful('pi_test_'.$payment->id);

                    return true;
                }

                $payment->markAsFailed('The card was declined.', 'card_declined');

                return false;
            });

        $this->app->instance(StripeMemberBillingService::class, $stripe);

        return $charged;
    }
}
