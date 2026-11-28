<?php

namespace Tests\Feature\TenantWebsite;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Before the invoice webhook matched a website subscription's first invoice
 * to the checkout's payment, that first payment was written twice: by the
 * return page (cs_...) and by the webhook (in_...). The repair marks the
 * later row of each such pair as a copy and deletes nothing.
 */
class DoubledWebsiteStripeFirstPaymentRepairTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_09_27_150000_mark_doubled_website_stripe_first_payments.php';

    #[Test]
    public function the_invoice_copy_of_a_first_payment_is_marked_and_the_checkout_row_keeps_the_money(): void
    {
        [$gym, $member, $membership] = $this->member();
        $signedUp = Carbon::parse('2026-09-01 10:00:00');

        $checkout = $this->checkoutPayment($gym, $member, $membership, 'cs_live_pair', 'sub_pair', 50.00, $signedUp);
        $copy = $this->invoicePayment($gym, $member, $membership, 'in_pair_1', 'sub_pair', 50.00, $signedUp->copy()->addMinutes(2));
        $renewal = $this->invoicePayment($gym, $member, $membership, 'in_pair_2', 'sub_pair', 30.00, $signedUp->copy()->addMonth());

        $this->runRepair();

        $copy->refresh();
        $this->assertSame('cancelled', $copy->status);
        $this->assertSame((int) $checkout->id, (int) data_get($copy->metadata, 'duplicate_of_payment_id'));
        $this->assertSame('in_pair_1', $copy->provider_payment_id);

        $checkout->refresh();
        $this->assertSame('succeeded', $checkout->status);
        $this->assertSame('in_pair_1', data_get($checkout->metadata, 'stripe_invoice_id'));
        $this->assertSame((int) $copy->id, (int) data_get($checkout->metadata, 'duplicate_payment_id'));
        $this->assertNotNull($checkout->billing_period_start);

        $this->assertSame('succeeded', $renewal->fresh()->status);
        $this->assertSame(3, Payment::query()->count());

        // Running it again changes nothing.
        $markedAt = data_get($copy->metadata, 'duplicate_marked_at');
        $this->runRepair();
        $this->assertSame($markedAt, data_get($copy->fresh()->metadata, 'duplicate_marked_at'));
        $this->assertSame('succeeded', $checkout->fresh()->status);
        $this->assertSame('succeeded', $renewal->fresh()->status);
    }

    #[Test]
    public function rows_that_are_not_the_same_payment_twice_are_left_alone(): void
    {
        [$gym, $member, $membership] = $this->member();
        $signedUp = Carbon::parse('2026-09-01 10:00:00');

        // Different amounts: not the same charge.
        $this->checkoutPayment($gym, $member, $membership, 'cs_live_amount', 'sub_amount', 50.00, $signedUp);
        $otherAmount = $this->invoicePayment($gym, $member, $membership, 'in_amount_1', 'sub_amount', 30.00, $signedUp->copy()->addMinute());

        // Hours apart: too far to be sure.
        $this->checkoutPayment($gym, $member, $membership, 'cs_live_late', 'sub_late', 50.00, $signedUp);
        $hoursLater = $this->invoicePayment($gym, $member, $membership, 'in_late_1', 'sub_late', 50.00, $signedUp->copy()->addHours(3));

        // Staff already refunded one of the two.
        $this->checkoutPayment($gym, $member, $membership, 'cs_live_refunded', 'sub_refunded', 50.00, $signedUp);
        $refunded = $this->invoicePayment($gym, $member, $membership, 'in_refunded_1', 'sub_refunded', 50.00, $signedUp->copy()->addMinute(), 'refunded');

        // Another member's subscription.
        [, $otherMember, $otherMembership] = $this->member($gym);
        $this->checkoutPayment($gym, $member, $membership, 'cs_live_member', 'sub_member', 50.00, $signedUp);
        $someoneElse = $this->invoicePayment($gym, $otherMember, $otherMembership, 'in_member_1', 'sub_member', 50.00, $signedUp->copy()->addMinute());

        $this->runRepair();

        $this->assertSame('succeeded', $otherAmount->fresh()->status);
        $this->assertSame('succeeded', $hoursLater->fresh()->status);
        $this->assertSame('refunded', $refunded->fresh()->status);
        $this->assertSame('succeeded', $someoneElse->fresh()->status);
        $this->assertSame(0, Payment::query()->where('status', 'cancelled')->count());
    }

    private function runRepair(): void
    {
        // RefreshDatabase ran the migration on an empty schema; run it again
        // on the seeded rows, the way it runs on a node that has data.
        (require base_path(self::MIGRATION))->up();
    }

    /**
     * @return array{0: Gym, 1: User, 2: Membership}
     */
    private function member(?Gym $gym = null): array
    {
        $gym ??= Gym::factory()->create();
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $membership = Membership::factory()->create(['gym_id' => $gym->id, 'user_id' => $member->id]);

        return [$gym, $member, $membership];
    }

    private function checkoutPayment(Gym $gym, User $member, Membership $membership, string $sessionId, string $subscriptionId, float $amount, Carbon $at): Payment
    {
        return $this->payment($gym, $member, $membership, $sessionId, $amount, $at, 'succeeded', [
            'source' => 'public_website_checkout',
            'stripe_checkout_session_id' => $sessionId,
            'stripe_subscription_id' => $subscriptionId,
        ], periodStart: null);
    }

    private function invoicePayment(Gym $gym, User $member, Membership $membership, string $invoiceId, string $subscriptionId, float $amount, Carbon $at, string $status = 'succeeded'): Payment
    {
        return $this->payment($gym, $member, $membership, $invoiceId, $amount, $at, $status, [
            'source' => 'stripe_connect_invoice',
            'stripe_invoice_id' => $invoiceId,
            'stripe_subscription_id' => $subscriptionId,
        ], periodStart: $at->copy()->startOfDay());
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function payment(Gym $gym, User $member, Membership $membership, string $providerId, float $amount, Carbon $at, string $status, array $metadata, ?Carbon $periodStart): Payment
    {
        $payment = Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'provider_payment_id' => $providerId,
            'amount' => $amount,
            'currency' => 'GBP',
            'status' => $status,
            'processed_at' => $at,
            'is_recurring' => true,
            'billing_period_start' => $periodStart,
            'billing_period_end' => $periodStart?->copy()->addMonth()->subDay()->endOfDay(),
            'metadata' => $metadata,
        ]);

        // When the row was written is what pairs it, so set it as it was.
        DB::table('payments')->where('id', $payment->id)->update(['created_at' => $at, 'updated_at' => $at]);

        return $payment->fresh();
    }
}
