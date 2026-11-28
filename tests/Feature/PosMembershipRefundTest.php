<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\PosRegister;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\Pos\PosSaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Giving back all the money for a membership sold at the till takes the
 * membership back too.
 *
 * A renewal refunded in full used to leave the extra month on the membership,
 * so the member had their money and the time. Where the till cannot safely
 * undo it (a part refund, or the membership has changed since), it leaves the
 * membership alone and tells the cashier to check it.
 */
class PosMembershipRefundTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $owner;

    private PosRegister $till;

    private MembershipPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Till package',
            'description' => 'Till package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['epos' => true],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'currency' => 'GBP',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $this->owner = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'gym_owner',
        ]);

        $this->till = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);

        $this->plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Iron Foundation',
            'price' => 39.00,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'renewal_collection' => 'at_gym',
        ]);
    }

    #[Test]
    public function a_renewal_refunded_in_full_takes_the_extra_time_back_off(): void
    {
        $member = $this->member();
        $endsOn = now()->addDays(30)->toDateString();
        $membership = $this->runningMembership($member, $endsOn);

        $this->sell($member, $membership->id)->assertOk()->assertJson(['ok' => true, 'membership_renewed' => true]);

        $this->assertNotSame($endsOn, $membership->fresh()->end_date?->toDateString(), 'The renewal did not add any time.');

        $this->refund($this->paymentFor($member), 39.00)
            ->assertOk()
            ->assertJsonPath('membership.outcome', 'reversed');

        $after = $membership->fresh();
        $this->assertSame($endsOn, $after->end_date?->toDateString(), 'The member kept the month they were refunded for.');
        $this->assertSame(Membership::STATUS_ACTIVE, $after->status);
        $this->assertSame(0, (int) $after->renewal_count);
    }

    #[Test]
    public function a_new_membership_refunded_in_full_is_cancelled(): void
    {
        $member = $this->member();

        $response = $this->sell($member)->assertOk()->assertJson(['ok' => true]);

        $membership = Membership::query()->withoutGlobalScopes()->where('user_id', $member->id)->firstOrFail();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);

        $this->refund($this->paymentFor($member), 39.00)
            ->assertOk()
            ->assertJsonPath('membership.outcome', 'cancelled');

        $this->assertSame(Membership::STATUS_CANCELLED, $membership->fresh()->status);
        $this->assertNotNull($response->json('sale.id'));
    }

    #[Test]
    public function a_part_refund_leaves_the_membership_alone_and_says_so(): void
    {
        $member = $this->member();
        $membership = $this->runningMembership($member, now()->addDays(30)->toDateString());

        $this->sell($member, $membership->id)->assertOk();
        $extendedTo = $membership->fresh()->end_date?->toDateString();

        $response = $this->refund($this->paymentFor($member), 10.00)
            ->assertOk()
            ->assertJsonPath('membership.outcome', 'kept');

        $this->assertStringContainsString('membership', strtolower((string) $response->json('membership.message')));
        $this->assertSame($extendedTo, $membership->fresh()->end_date?->toDateString());
    }

    #[Test]
    public function a_part_refund_then_the_rest_takes_the_extra_time_back_off(): void
    {
        $member = $this->member();
        $endsOn = now()->addDays(30)->toDateString();
        $membership = $this->runningMembership($member, $endsOn);

        $this->sell($member, $membership->id)->assertOk();
        $payment = $this->paymentFor($member);

        $this->refund($payment, 10.00)->assertOk()->assertJsonPath('membership.outcome', 'kept');
        $this->assertNotSame($endsOn, $membership->fresh()->end_date?->toDateString());

        $this->refund($payment, 29.00)->assertOk()->assertJsonPath('membership.outcome', 'reversed');

        $this->assertSame($endsOn, $membership->fresh()->end_date?->toDateString(), 'Refunding the rest left the member with the month.');
    }

    #[Test]
    public function a_sale_that_settled_a_missed_payment_is_kept_when_refunded(): void
    {
        $member = $this->member();
        $membership = $this->runningMembership($member, now()->addDays(3)->toDateString());
        $membership->forceFill(['billing_state' => Membership::BILLING_PAST_DUE])->save();

        $this->sell($member, $membership->id)->assertOk()->assertJson(['ok' => true, 'membership_renewed' => true]);
        $settledTo = $membership->fresh()->end_date?->toDateString();

        // Settling a missed payment moved the billing state as well as the
        // dates, so the till cannot put it back on its own. It leaves it and
        // says so.
        $this->refund($this->paymentFor($member), 39.00)
            ->assertOk()
            ->assertJsonPath('membership.outcome', 'kept');

        $this->assertSame($settledTo, $membership->fresh()->end_date?->toDateString());
    }

    #[Test]
    public function a_refund_from_the_payment_page_takes_the_time_back_too(): void
    {
        $member = $this->member();
        $endsOn = now()->addDays(30)->toDateString();
        $membership = $this->runningMembership($member, $endsOn);

        $this->sell($member, $membership->id)->assertOk();
        $payment = $this->paymentFor($member);

        // The payment page refunds through PaymentService, not the till.
        app(PaymentService::class)->refundPaymentRecord($payment, 39.00, 'changed their mind', $this->owner);

        $this->assertSame($endsOn, $membership->fresh()->end_date?->toDateString(), 'A refund made off the till left the member with the month.');

        $sale = Transaction::query()->withoutGlobalScopes()->findOrFail($payment->transaction_id);
        $this->assertStringContainsString('Membership time taken back off', (string) $sale->staff_notes);
    }

    #[Test]
    public function refunding_the_whole_sale_keeps_the_membership_note_on_it(): void
    {
        $member = $this->member();
        $membership = $this->runningMembership($member, now()->addDays(30)->toDateString());

        $this->sell($member, $membership->id)->assertOk();

        $sale = Transaction::query()->withoutGlobalScopes()
            ->where('gym_id', $this->gym->id)
            ->where('user_id', $member->id)
            ->latest('id')
            ->firstOrFail();
        $item = $sale->items()->firstOrFail();

        app(PosSaleService::class)->refundSale($this->gym, $sale, $this->owner, [(int) $item->id => 1], 'changed their mind');

        // Both notes: the one the refund wrote when it took the month back,
        // and the refund's own.
        $notes = (string) Transaction::query()->withoutGlobalScopes()->findOrFail($sale->id)->staff_notes;
        $this->assertStringContainsString('Membership time taken back off', $notes);
        $this->assertStringContainsString('Refunded 39.00', $notes);
    }

    #[Test]
    public function refunding_the_whole_sale_says_who_cancelled_the_membership(): void
    {
        $member = $this->member();

        $this->sell($member)->assertOk();
        $membership = Membership::query()->withoutGlobalScopes()->where('user_id', $member->id)->firstOrFail();

        $sale = Transaction::query()->withoutGlobalScopes()
            ->where('gym_id', $this->gym->id)
            ->where('user_id', $member->id)
            ->latest('id')
            ->firstOrFail();
        $item = $sale->items()->firstOrFail();

        app(PosSaleService::class)->refundSale($this->gym, $sale, $this->owner, [(int) $item->id => 1], 'changed their mind');

        $membership = $membership->fresh();
        $this->assertSame(Membership::STATUS_CANCELLED, $membership->status);
        $this->assertSame((int) $this->owner->id, (int) $membership->cancelled_by, 'The cancelled membership does not say who refunded it.');

        $notes = (string) Transaction::query()->withoutGlobalScopes()->findOrFail($sale->id)->staff_notes;
        $this->assertStringContainsString($this->owner->name.'] Membership cancelled', $notes);
    }

    #[Test]
    public function the_payment_page_tells_the_owner_what_the_refund_did_to_the_membership(): void
    {
        $member = $this->member();
        $membership = $this->runningMembership($member, now()->addDays(30)->toDateString());

        $this->sell($member, $membership->id)->assertOk();
        $payment = $this->paymentFor($member);

        $response = $this->actingAs($this->owner)
            ->postJson(route('payments.refund', $payment), ['amount' => 39.00, 'reason' => 'changed their mind'])
            ->assertOk()
            ->assertJsonPath('membership.outcome', 'reversed');

        $this->assertStringContainsString('has been taken off', (string) $response->json('message'));
    }

    #[Test]
    public function refunding_one_payment_of_a_split_renewal_at_the_till_keeps_the_extra_time(): void
    {
        $member = $this->member();
        $endsOn = now()->addDays(30)->toDateString();
        $membership = $this->runningMembership($member, $endsOn);

        $this->sell($member, $membership->id, $this->splitPayments())->assertOk();
        $extendedTo = $membership->fresh()->end_date?->toDateString();
        $this->assertNotSame($endsOn, $extendedTo, 'The renewal did not add any time.');

        [$cashLeg, $otherLeg] = $this->paymentsFor($member);

        // One payment back in full, the other still kept: the member has not
        // been refunded everything, so the renewal stays.
        $this->refund($otherLeg, 20.00)
            ->assertOk()
            ->assertJsonPath('membership.outcome', 'kept');

        $this->assertSame($extendedTo, $membership->fresh()->end_date?->toDateString(), 'Refunding one payment of two took the renewal back.');

        $this->refund($cashLeg, 19.00)
            ->assertOk()
            ->assertJsonPath('membership.outcome', 'reversed');

        $this->assertSame($endsOn, $membership->fresh()->end_date?->toDateString(), 'Refunding the second payment left the member with the month.');
    }

    #[Test]
    public function refunding_one_payment_of_a_split_renewal_from_the_payment_page_keeps_the_extra_time(): void
    {
        $member = $this->member();
        $endsOn = now()->addDays(30)->toDateString();
        $membership = $this->runningMembership($member, $endsOn);

        $this->sell($member, $membership->id, $this->splitPayments())->assertOk();
        $extendedTo = $membership->fresh()->end_date?->toDateString();

        [$cashLeg, $otherLeg] = $this->paymentsFor($member);

        app(PaymentService::class)->refundPaymentRecord($otherLeg, 20.00, 'changed their mind', $this->owner);

        $this->assertSame($extendedTo, $membership->fresh()->end_date?->toDateString(), 'Refunding one payment of two took the renewal back.');

        app(PaymentService::class)->refundPaymentRecord($cashLeg->fresh(), 19.00, 'changed their mind', $this->owner);

        $this->assertSame($endsOn, $membership->fresh()->end_date?->toDateString(), 'Refunding the second payment left the member with the month.');
    }

    #[Test]
    public function refunding_one_payment_of_a_split_new_membership_does_not_cancel_it(): void
    {
        $member = $this->member();

        $this->sell($member, null, $this->splitPayments())->assertOk();
        $membership = Membership::query()->withoutGlobalScopes()->where('user_id', $member->id)->firstOrFail();

        [$cashLeg, $otherLeg] = $this->paymentsFor($member);

        $this->refund($otherLeg, 20.00)
            ->assertOk()
            ->assertJsonPath('membership.outcome', 'kept');

        $this->assertSame(Membership::STATUS_ACTIVE, $membership->fresh()->status, 'Refunding one payment of two cancelled the membership.');

        $this->refund($cashLeg, 19.00)
            ->assertOk()
            ->assertJsonPath('membership.outcome', 'cancelled');

        $this->assertSame(Membership::STATUS_CANCELLED, $membership->fresh()->status);
    }

    #[Test]
    public function undoing_a_renewal_warns_when_the_next_card_or_direct_debit_payment_is_due(): void
    {
        $member = $this->member();
        $endsOn = now()->addDays(2)->toDateString();
        $membership = $this->runningMembership($member, $endsOn);
        $membership->forceFill([
            'auto_renew' => true,
            'payment_method' => 'card',
            'next_billing_date' => now()->subDay()->toDateString(),
        ])->save();

        $this->sell($member, $membership->id)->assertOk();

        $response = $this->refund($this->paymentFor($member), 39.00)
            ->assertOk()
            ->assertJsonPath('membership.outcome', 'reversed');

        $this->assertStringContainsString('may be charged straight away', (string) $response->json('membership.message'));
        $this->assertTrue((bool) $membership->fresh()->auto_renew);
    }

    #[Test]
    public function a_membership_changed_since_the_sale_is_not_touched(): void
    {
        $member = $this->member();
        $membership = $this->runningMembership($member, now()->addDays(30)->toDateString());

        $this->sell($member, $membership->id)->assertOk();

        // Somebody changed the end date by hand after the sale.
        $movedTo = now()->addDays(90)->toDateString();
        $membership->fresh()->update(['end_date' => $movedTo]);

        $this->refund($this->paymentFor($member), 39.00)
            ->assertOk()
            ->assertJsonPath('membership.outcome', 'kept');

        $this->assertSame($movedTo, $membership->fresh()->end_date?->toDateString());
    }

    #[Test]
    public function a_refund_on_a_sale_with_no_membership_says_nothing_about_one(): void
    {
        $sale = Transaction::factory()->create([
            'gym_id' => $this->gym->id,
            'source' => 'pos',
            'status' => 'completed',
            'payment_status' => 'paid',
            'total_amount' => 5.00,
            'amount_paid' => 5.00,
        ]);

        $payment = Payment::query()->create([
            'gym_id' => $this->gym->id,
            'transaction_id' => $sale->id,
            'payment_method' => 'cash',
            'payment_provider' => 'manual',
            'amount' => 5.00,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'processed_at' => now(),
            'refund_amount' => 0,
        ]);

        $response = $this->refund($payment, 5.00)->assertOk();

        $this->assertNull($response->json('membership'));
    }

    // Helpers.

    private function member(): User
    {
        return User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'member',
            'date_of_birth' => now()->subYears(30)->toDateString(),
        ]);
    }

    private function runningMembership(User $member, string $endsOn): Membership
    {
        return Membership::query()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $this->plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subDays(5)->toDateString(),
            'end_date' => $endsOn,
            'auto_renew' => false,
            'payment_method' => 'cash',
            'last_payment_date' => now()->subDays(5),
        ]);
    }

    /**
     * 19 in cash and 20 by a second tender, for a 39 plan. Both are recorded
     * by hand, so each can be given back at the till without a card provider.
     *
     * @return array<int, array<string, mixed>>
     */
    private function splitPayments(): array
    {
        return [
            ['method' => 'cash', 'amount' => 19.00, 'tendered' => 19.00],
            ['method' => 'cash', 'amount' => 20.00, 'tendered' => 20.00],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $payments
     */
    private function sell(User $member, ?int $renewMembershipId = null, ?array $payments = null): TestResponse
    {
        return $this->actingAs($this->owner)->postJson(
            '/pos/register/'.$this->till->id.'/orders/checkout',
            array_filter([
                'cart_id' => 'cart-'.Str::random(10),
                'customer_id' => $member->id,
                'renew_membership_id' => $renewMembershipId,
                'items' => [[
                    'membership_plan_id' => $this->plan->id,
                    'item_type' => 'membership',
                    'product_name' => 'Iron Foundation',
                    'quantity' => 1,
                    'unit_price' => 39.00,
                    'tax_rate_percent' => 0,
                ]],
                'payments' => $payments ?? [['method' => 'cash', 'amount' => 39.00, 'tendered' => 39.00]],
                'total' => 39.00,
            ], static fn ($value) => $value !== null)
        );
    }

    /**
     * The payments the member's latest sale took, in the order they were
     * taken. Refund ledger rows are left out.
     *
     * @return array<int, Payment>
     */
    private function paymentsFor(User $member): array
    {
        $sale = Transaction::query()->withoutGlobalScopes()
            ->where('gym_id', $this->gym->id)
            ->where('user_id', $member->id)
            ->latest('id')
            ->firstOrFail();

        $payments = Payment::query()->withoutGlobalScopes()
            ->where('transaction_id', $sale->id)
            ->where('amount', '>', 0)
            ->orderBy('id')
            ->get()
            ->all();

        $this->assertCount(2, $payments, 'The split sale did not record two payments.');

        return $payments;
    }

    private function paymentFor(User $member): Payment
    {
        $sale = Transaction::query()->withoutGlobalScopes()
            ->where('gym_id', $this->gym->id)
            ->where('user_id', $member->id)
            ->latest('id')
            ->firstOrFail();

        return Payment::query()->withoutGlobalScopes()
            ->where('transaction_id', $sale->id)
            ->where('amount', '>', 0)
            ->firstOrFail();
    }

    private function refund(Payment $payment, float $amount): TestResponse
    {
        return $this->actingAs($this->owner)->postJson(
            '/pos/register/'.$this->till->id.'/payments/'.$payment->id.'/refund',
            ['amount' => $amount, 'reason' => 'changed their mind']
        );
    }
}
