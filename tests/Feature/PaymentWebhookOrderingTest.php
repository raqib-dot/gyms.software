<?php

namespace Tests\Feature;

use App\Events\PaymentSucceeded;
use App\Http\Controllers\Webhooks\StripeWebhookController;
use App\Models\Gym;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\GoCardlessWebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Stripe and GoCardless do not promise to deliver events in order, or once.
 * A late failure must not undo a payment that already went through, and a
 * late "active" must not bring back a mandate that has ended.
 */
class PaymentWebhookOrderingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_stripe_failure_delivered_after_the_invoice_was_paid_leaves_the_member_paid(): void
    {
        [$gym, $membership] = $this->stripeMember();

        $this->deliverStripeInvoice($gym, 'invoice.paid', 'in_ordering_1');
        $this->deliverStripeInvoice($gym, 'invoice.payment_failed', 'in_ordering_1');

        $payment = Payment::query()->where('provider_payment_id', 'in_ordering_1')->sole();
        $this->assertSame('succeeded', $payment->status);
        $this->assertFalse($membership->fresh()->isPastDue());
    }

    #[Test]
    public function a_stripe_invoice_paid_twice_is_recorded_once(): void
    {
        [$gym] = $this->stripeMember();
        Event::fake([PaymentSucceeded::class]);

        $this->deliverStripeInvoice($gym, 'invoice.paid', 'in_ordering_2');
        $this->travel(1)->hours();
        $this->deliverStripeInvoice($gym, 'invoice.payment_succeeded', 'in_ordering_2');
        $this->deliverStripeInvoice($gym, 'invoice.paid', 'in_ordering_2');

        $this->assertCount(1, Payment::query()->where('provider_payment_id', 'in_ordering_2')->get());

        // The gym is told once that the money arrived, not once per delivery.
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    }

    #[Test]
    public function a_direct_debit_failing_after_the_member_paid_at_the_desk_chases_nobody(): void
    {
        $membership = $this->directDebitMember();
        $payment = Payment::factory()->forMembership($membership)->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'provider_payment_id' => 'PM_SUPERSEDED_1',
            'status' => 'cancelled',
            'metadata' => ['superseded_by_payment_id' => 999, 'superseded_at' => now()->toIso8601String()],
        ]);

        app(GoCardlessWebhookService::class)->handleEvents([[
            'id' => 'EV_SUPERSEDED_FAIL_1',
            'resource_type' => 'payments',
            'action' => 'failed',
            'links' => ['payment' => 'PM_SUPERSEDED_1'],
            'details' => ['description' => 'Insufficient funds', 'will_attempt_retry' => false],
        ]]);

        $this->assertSame('cancelled', $payment->fresh()->status);
        $this->assertNull($payment->fresh()->next_retry_at);
        $this->assertFalse($membership->fresh()->isPastDue());
    }

    #[Test]
    public function a_late_active_event_does_not_revive_a_cancelled_mandate(): void
    {
        $membership = $this->directDebitMember();
        $profile = MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_mandate_id' => 'MD_ORDERING_1',
            'mandate_status' => 'active',
        ]);

        $service = app(GoCardlessWebhookService::class);
        $service->handleEvents([[
            'id' => 'EV_MANDATE_CANCEL_1', 'resource_type' => 'mandates', 'action' => 'cancelled',
            'links' => ['mandate' => 'MD_ORDERING_1'], 'details' => ['description' => 'Cancelled by payer'],
        ]]);
        $service->handleEvents([[
            'id' => 'EV_MANDATE_ACTIVE_LATE_1', 'resource_type' => 'mandates', 'action' => 'active',
            'links' => ['mandate' => 'MD_ORDERING_1'],
        ]]);

        $this->assertSame('cancelled', $profile->fresh()->mandate_status);

        // A genuine reinstatement still brings it back.
        $service->handleEvents([[
            'id' => 'EV_MANDATE_REINSTATED_1', 'resource_type' => 'mandates', 'action' => 'reinstated',
            'links' => ['mandate' => 'MD_ORDERING_1'],
        ]]);

        $this->assertSame('active', $profile->fresh()->mandate_status);
    }

    /**
     * @return array{0: Gym, 1: Membership}
     */
    private function stripeMember(): array
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'price' => 30, 'billing_period' => 'monthly']);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'auto_renew' => true,
            'start_date' => now()->subMonth()->toDateString(),
            'next_billing_date' => now()->toDateString(),
        ]);

        MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_ordering',
            'provider_subscription_id' => 'sub_ordering',
            'subscription_status' => 'active',
        ]);

        return [$gym, $membership];
    }

    private function directDebitMember(): Membership
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'price' => 30, 'billing_period' => 'monthly']);

        return Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'direct_debit',
            'auto_renew' => true,
        ]);
    }

    private function deliverStripeInvoice(Gym $gym, string $type, string $invoiceId): void
    {
        $event = json_decode(json_encode([
            'id' => 'evt_'.md5($type.$invoiceId),
            'type' => $type,
            'data' => ['object' => [
                'id' => $invoiceId,
                'subscription' => 'sub_ordering',
                'customer' => 'cus_ordering',
                'currency' => 'gbp',
                'amount_due' => 3000,
                'amount_paid' => $type === 'invoice.payment_failed' ? 0 : 3000,
                'period_start' => now()->startOfDay()->timestamp,
                'period_end' => now()->addMonth()->startOfDay()->timestamp,
                'last_payment_error' => $type === 'invoice.payment_failed' ? ['message' => 'Card declined', 'code' => 'card_declined'] : null,
            ]],
        ]));

        $method = new \ReflectionMethod(StripeWebhookController::class, 'handleConnectMemberInvoice');
        $method->invoke(app(StripeWebhookController::class), $event, $type, [
            'connected_account_id' => 'acct_ordering',
            'connected_gym' => $gym,
        ]);
    }
}
