<?php

namespace Tests\Feature;

use App\Exceptions\RefundNotStartedException;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Payment;
use App\Models\PosOfflineEvent;
use App\Models\PosRegister;
use App\Models\PosRegisterUser;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Pos\PosManagerApprovals;
use App\Services\Pos\PosSaleService;
use App\Services\StripeTerminalPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A manager's PIN at the till approves one thing, once.
 *
 * An approval used to stay good for five minutes, so one PIN let a cashier
 * take money off, or give money back on, as many sales as they liked in that
 * time. The queued cash sale path (/sync) also ignored approvals altogether,
 * so an approved discount paid in cash was refused and never recorded.
 */
class PosManagerApprovalOnceTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private PosRegister $till;

    private User $cashier;

    private Product $product;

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

        $this->till = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);

        $this->cashier = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_GYM_FRONT_DESK,
        ]);

        PosRegisterUser::query()->create([
            'gym_id' => $this->gym->id,
            'pos_register_id' => $this->till->id,
            'user_id' => $this->cashier->id,
            'can_discount' => false,
            'can_refund' => false,
        ]);

        $manager = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_GYM_MANAGER,
            'is_active' => true,
        ]);
        $manager->forceFill(['till_pin_hash' => Hash::make('4321')])->save();

        $this->product = Product::factory()->create([
            'gym_id' => $this->gym->id,
            'price' => 10.00,
            'is_active' => true,
            'track_inventory' => true,
            'stock_quantity' => 50,
        ]);
    }

    #[Test]
    public function one_approval_covers_one_discounted_sale(): void
    {
        $this->approve(['scope' => 'cart-discount']);

        $this->checkout($this->discountedSale())->assertOk()->assertJson(['ok' => true]);

        $this->checkout($this->discountedSale())->assertStatus(403);
    }

    #[Test]
    public function sending_an_approved_sale_again_is_answered_as_already_recorded(): void
    {
        $this->approve(['scope' => 'cart-discount']);
        $sale = $this->discountedSale();

        $this->checkout($sale)->assertOk()->assertJson(['duplicate' => false]);

        $this->checkout($sale)->assertOk()->assertJson(['ok' => true, 'duplicate' => true]);
        $this->assertSame(1, $this->sales()->count());
    }

    #[Test]
    public function parking_a_discounted_bill_leaves_the_approval_for_the_checkout(): void
    {
        $this->approve(['scope' => 'cart-discount']);

        $this->actingAs($this->cashier)
            ->postJson('/pos/register/'.$this->till->id.'/orders/hold', $this->discountedSale())
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->checkout($this->discountedSale())->assertOk()->assertJson(['ok' => true]);
    }

    #[Test]
    public function a_parked_bill_keeps_its_approval_when_the_next_customer_uses_another(): void
    {
        // The bill is parked with its approval still waiting.
        $this->approve(['scope' => 'cart-discount']);
        $heldId = (int) $this->actingAs($this->cashier)
            ->postJson('/pos/register/'.$this->till->id.'/orders/hold', $this->discountedSale())
            ->assertOk()
            ->json('sale.id');
        $this->assertGreaterThan(0, $heldId);

        // The next customer has their own approved discount and pays.
        $this->travel(1)->minutes();
        $this->approve(['scope' => 'cart-discount']);
        $this->checkout($this->discountedSale())->assertOk()->assertJson(['ok' => true, 'duplicate' => false]);

        // The parked bill is sold after that, inside its five minutes.
        $this->checkout($this->discountedSale() + ['hold_sale_id' => $heldId])
            ->assertOk()
            ->assertJson(['ok' => true, 'duplicate' => false]);
    }

    #[Test]
    public function a_small_discount_nobody_approved_does_not_take_a_parked_bills_approval(): void
    {
        $water = Product::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Water',
            'price' => 10.00,
            'is_active' => true,
            'track_inventory' => true,
            'stock_quantity' => 50,
        ]);
        $bar = Product::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Protein bar',
            'price' => 10.00,
            'is_active' => true,
            'track_inventory' => true,
            'stock_quantity' => 50,
        ]);

        // Half off the water on a bill that is then parked.
        $this->approve(['scope' => 'line-discount', 'type' => 'percent', 'value' => 50, 'product_name' => 'Water']);
        $parked = $this->saleOf([[$water, 50]]);
        $heldId = (int) $this->actingAs($this->cashier)
            ->postJson('/pos/register/'.$this->till->id.'/orders/hold', $parked)
            ->assertOk()
            ->json('sale.id');
        $this->assertGreaterThan(0, $heldId);

        // The next customer: half off a protein bar, approved, and 10% off a
        // water that the till never asked a manager about.
        $this->travel(1)->minutes();
        $this->approve(['scope' => 'line-discount', 'type' => 'percent', 'value' => 50, 'product_name' => 'Protein bar']);
        $this->checkout($this->saleOf([[$bar, 50], [$water, 10]]))
            ->assertOk()
            ->assertJson(['ok' => true, 'duplicate' => false]);

        // The parked bill still has its own approval when it is sold.
        $this->checkout(['hold_sale_id' => $heldId, 'cart_id' => 'cart-'.Str::random(10)] + $parked)
            ->assertOk()
            ->assertJson(['ok' => true, 'duplicate' => false]);
    }

    #[Test]
    public function an_unexpected_error_before_the_sale_is_recorded_hands_the_approval_back(): void
    {
        $this->approve(['scope' => 'cart-discount']);

        $this->mock(StripeTerminalPaymentService::class, function ($mock): void {
            $mock->shouldReceive('findByReference')->andThrow(new \LogicException('Stripe is not set up.'));
        });

        $sale = $this->discountedSale();
        $sale['payments'] = [['method' => 'card', 'amount' => 9.00, 'stripe_payment_intent_id' => 'pi_test_breaks']];
        $this->checkout($sale)->assertStatus(500);

        $this->checkout($this->discountedSale())->assertOk()->assertJson(['ok' => true]);
    }

    #[Test]
    public function a_card_sale_refused_for_want_of_an_approval_says_the_card_was_charged(): void
    {
        $sale = $this->discountedSale();
        $sale['payments'] = [['method' => 'card', 'amount' => 9.00, 'stripe_payment_intent_id' => 'pi_test_unapproved_discount']];

        $response = $this->checkout($sale)
            ->assertStatus(403)
            ->assertJson(['ok' => false, 'reason' => 'discount_not_approved', 'card_charged' => true]);

        $this->assertStringContainsString('The card has already been charged', (string) $response->json('message'));
    }

    #[Test]
    public function a_cash_sale_refused_for_want_of_an_approval_says_nothing_about_a_card(): void
    {
        $response = $this->checkout($this->discountedSale())
            ->assertStatus(403)
            ->assertJson(['ok' => false, 'reason' => 'discount_not_approved', 'card_charged' => false]);

        $this->assertStringNotContainsString('card', strtolower((string) $response->json('message')));
    }

    #[Test]
    public function a_sale_refused_for_another_reason_hands_the_approval_back(): void
    {
        $this->approve(['scope' => 'cart-discount']);

        // Rung at a total the server does not agree with: refused, nothing sold.
        $wrongTotal = $this->discountedSale();
        $wrongTotal['total'] = 7.00;
        $wrongTotal['payments'] = [['method' => 'cash', 'amount' => 7.00, 'tendered' => 7.00]];
        $this->checkout($wrongTotal)->assertStatus(409);

        $this->checkout($this->discountedSale())->assertOk()->assertJson(['ok' => true]);
    }

    #[Test]
    public function a_refused_sale_sent_again_and_again_writes_its_handed_back_approval_down_once(): void
    {
        $this->approve(['scope' => 'cart-discount']);

        $wrongTotal = $this->discountedSale();
        $wrongTotal['total'] = 7.00;
        $wrongTotal['payments'] = [['method' => 'cash', 'amount' => 7.00, 'tendered' => 7.00]];

        // Each try takes the approval and hands it back.
        $this->checkout($wrongTotal)->assertStatus(409);
        $this->checkout($wrongTotal)->assertStatus(409);
        $this->checkout($wrongTotal)->assertStatus(409);

        $givenBack = AuditLog::query()->withoutGlobalScopes()
            ->where('event', PosManagerApprovals::EVENT_GIVEN_BACK)
            ->get();

        // The trail says once that it was used and handed back, not once for
        // every retry.
        $this->assertCount(1, $givenBack);
        $this->assertSame('Discount on a till sale', $givenBack->first()->new_values['spent_on']);

        $approval = AuditLog::query()->withoutGlobalScopes()
            ->where('event', PosManagerApprovals::EVENT)
            ->sole();
        $this->assertSame((int) $approval->id, $givenBack->first()->new_values['approval_id']);
        $this->assertNull($approval->new_values['spent_at'] ?? null, 'the approval is free to use again');

        $this->checkout($this->discountedSale())->assertOk()->assertJson(['ok' => true]);
    }

    #[Test]
    public function a_queued_cash_sale_with_an_approved_discount_is_recorded_and_uses_the_approval(): void
    {
        $this->approve(['scope' => 'cart-discount']);

        $first = $this->queue($this->discountedSale() + ['occurred_at' => now()->toIso8601String()]);
        $this->assertSame(PosOfflineEvent::STATUS_APPLIED, $first['status'] ?? null, (string) ($first['error'] ?? ''));

        $second = $this->queue($this->discountedSale() + ['occurred_at' => now()->toIso8601String()]);
        $this->assertSame(PosOfflineEvent::STATUS_CONFLICT, $second['status'] ?? null, 'One approval let two queued sales through.');

        $this->assertSame(1, $this->sales()->count());
    }

    #[Test]
    public function a_queued_sale_with_no_approval_is_still_refused(): void
    {
        $ack = $this->queue($this->discountedSale());

        $this->assertSame(PosOfflineEvent::STATUS_CONFLICT, $ack['status'] ?? null);
        $this->assertSame(0, $this->sales()->count());
    }

    #[Test]
    public function sending_an_approved_queued_sale_again_is_answered_as_a_duplicate(): void
    {
        $this->approve(['scope' => 'cart-discount']);
        $sale = $this->discountedSale() + [
            'local_sale_id' => 'local-sent-twice',
            'occurred_at' => now()->toIso8601String(),
        ];

        $first = $this->queue($sale);
        $this->assertSame(PosOfflineEvent::STATUS_APPLIED, $first['status'] ?? null, (string) ($first['error'] ?? ''));

        // The reply was lost, so the till sends the same sale under a new
        // event id. Its approval is used, but it is the same sale.
        $again = $this->queue($sale);
        $this->assertSame(PosOfflineEvent::STATUS_DUPLICATE, $again['status'] ?? null, (string) ($again['error'] ?? ''));

        $this->assertSame(1, $this->sales()->count());
    }

    #[Test]
    public function a_queued_sale_finds_its_approval_by_when_it_was_rung_up(): void
    {
        $this->approve(['scope' => 'cart-discount']);
        $rungUpAt = now()->addMinute()->toIso8601String();

        // The till was offline and sends the sale seven minutes after the
        // manager approved it.
        $this->travel(7)->minutes();

        $ack = $this->queue($this->discountedSale() + ['occurred_at' => $rungUpAt]);

        $this->assertSame(PosOfflineEvent::STATUS_APPLIED, $ack['status'] ?? null, (string) ($ack['error'] ?? ''));
        $this->assertSame(1, $this->sales()->count());
    }

    #[Test]
    public function two_approved_queued_sales_sent_together_are_both_recorded(): void
    {
        $this->approve(['scope' => 'cart-discount']);
        $firstRungUp = now()->addSeconds(20)->toIso8601String();

        $this->travel(1)->minutes();
        $this->approve(['scope' => 'cart-discount']);
        $secondRungUp = now()->addSeconds(20)->toIso8601String();

        $this->travel(1)->minutes();

        $acks = $this->queueMany([
            $this->discountedSale() + ['occurred_at' => $firstRungUp],
            $this->discountedSale() + ['occurred_at' => $secondRungUp],
        ]);

        $this->assertCount(2, $acks);
        foreach ($acks as $ack) {
            $this->assertSame(PosOfflineEvent::STATUS_APPLIED, $ack['status'] ?? null, (string) ($ack['error'] ?? ''));
        }

        $this->assertSame(2, $this->sales()->count());
    }

    #[Test]
    public function a_late_queued_sale_cannot_take_the_approval_for_the_cart_on_screen(): void
    {
        // Rung up offline ten minutes ago, with a discount nobody approved.
        $rungUpAt = now()->subMinutes(10)->toIso8601String();

        // The manager has just approved the discount on the cart in front of
        // the cashier now.
        $this->approve(['scope' => 'cart-discount']);

        $ack = $this->queue($this->discountedSale() + ['occurred_at' => $rungUpAt]);
        $this->assertSame(PosOfflineEvent::STATUS_CONFLICT, $ack['status'] ?? null);

        $this->checkout($this->discountedSale())->assertOk()->assertJson(['ok' => true]);
    }

    #[Test]
    public function a_queued_sale_rung_up_hours_ago_cannot_use_an_approval(): void
    {
        $this->approve(['scope' => 'cart-discount']);
        $rungUpAt = now()->toIso8601String();

        // The till says when the sale was rung up, so a made-up time must not
        // reach back to an approval from much earlier in the day.
        $this->travel(5)->hours();

        $ack = $this->queue($this->discountedSale() + ['occurred_at' => $rungUpAt]);

        $this->assertSame(PosOfflineEvent::STATUS_CONFLICT, $ack['status'] ?? null);
        $this->assertSame(0, $this->sales()->count());
    }

    #[Test]
    public function a_till_whose_clock_is_out_still_finds_its_approval(): void
    {
        $this->approve(['scope' => 'cart-discount']);

        // The tablet's clock is ten minutes slow. It rang the sale up half a
        // minute after the approval and sent it a minute after.
        $tabletRungUp = now()->addSeconds(30)->subMinutes(10)->toIso8601String();
        $this->travel(1)->minutes();
        $tabletNow = now()->subMinutes(10)->toIso8601String();

        $ack = $this->queue($this->discountedSale() + ['occurred_at' => $tabletRungUp], ['sent_at' => $tabletNow]);

        $this->assertSame(PosOfflineEvent::STATUS_APPLIED, $ack['status'] ?? null, (string) ($ack['error'] ?? ''));
    }

    #[Test]
    public function one_refund_approval_covers_one_refund(): void
    {
        $payment = $this->paidCashSale(20.00);

        $this->approve(['scope' => 'refund']);

        $this->refund($payment, 5.00)->assertOk()->assertJson(['ok' => true]);
        $this->refund($payment, 5.00)->assertStatus(403);

        $this->assertSame(5.0, (float) $payment->fresh()->refund_amount);
    }

    #[Test]
    public function a_refund_the_payment_cannot_cover_hands_the_approval_back(): void
    {
        $payment = $this->paidCashSale(20.00);

        $this->approve(['scope' => 'refund']);

        // More than was paid: refused before any money moved.
        $this->refund($payment, 25.00)->assertStatus(422);

        $this->refund($payment, 5.00)->assertOk()->assertJson(['ok' => true]);
    }

    #[Test]
    public function a_refund_that_never_started_hands_the_approval_back(): void
    {
        $payment = $this->paidCashSale(20.00);

        $this->approve(['scope' => 'refund']);

        $this->mock(PosSaleService::class, function ($mock): void {
            $mock->shouldReceive('refundPaymentLeg')
                ->andThrow(new RefundNotStartedException('Enter how much to refund.'));
        });

        $this->refund($payment, 5.00)->assertStatus(422)->assertJsonPath('message', 'Enter how much to refund.');

        // Not refused for want of an approval: it was handed back.
        $this->refund($payment, 5.00)->assertStatus(422)->assertJsonPath('message', 'Enter how much to refund.');
    }

    #[Test]
    public function a_refund_that_fails_part_way_keeps_the_approval_used(): void
    {
        $payment = $this->paidCashSale(20.00);

        $this->approve(['scope' => 'refund']);

        // Not a refusal: the money may already have gone back when this
        // breaks, so the approval must not cover another go.
        $this->mock(PosSaleService::class, function ($mock): void {
            $mock->shouldReceive('refundPaymentLeg')->andThrow(new \RuntimeException('The database went away.'));
        });

        $this->refund($payment, 5.00)->assertStatus(422);
        $this->refund($payment, 5.00)->assertStatus(403);
    }

    // Helpers.

    /**
     * @param  array<string, mixed>  $context
     */
    private function approve(array $context): void
    {
        $this->actingAs($this->cashier)
            ->postJson('/pos/register/'.$this->till->id.'/manager-override', [
                'pin' => '4321',
                'reason' => 'Approval at the counter',
                'context' => $context,
            ])
            ->assertOk()
            ->assertJson(['ok' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function discountedSale(): array
    {
        return [
            'cart_id' => 'cart-'.Str::random(10),
            'items' => [[
                'product_id' => $this->product->id,
                'product_name' => (string) $this->product->name,
                'quantity' => 1,
                'unit_price' => 10.00,
            ]],
            'discount' => ['type' => 'amount', 'value' => 1.00],
            'payments' => [['method' => 'cash', 'amount' => 9.00, 'tendered' => 9.00]],
            'total' => 9.00,
        ];
    }

    /**
     * A cash sale of one of each product, each with the line discount given
     * (a percentage).
     *
     * @param  array<int, array{0: Product, 1: int}>  $lines
     * @return array<string, mixed>
     */
    private function saleOf(array $lines): array
    {
        $items = [];
        $total = 0.0;

        foreach ($lines as [$product, $percent]) {
            $items[] = [
                'product_id' => $product->id,
                'product_name' => (string) $product->name,
                'quantity' => 1,
                'unit_price' => 10.00,
                'discount_percent' => $percent,
            ];
            $total += round(10.00 * (100 - $percent) / 100, 2);
        }

        return [
            'cart_id' => 'cart-'.Str::random(10),
            'items' => $items,
            'payments' => [['method' => 'cash', 'amount' => $total, 'tendered' => $total]],
            'total' => $total,
        ];
    }

    /**
     * @param  array<string, mixed>  $sale
     */
    private function checkout(array $sale): TestResponse
    {
        return $this->actingAs($this->cashier)
            ->postJson('/pos/register/'.$this->till->id.'/orders/checkout', $sale);
    }

    /**
     * @param  array<string, mixed>  $sale
     * @param  array<string, mixed>  $envelope  extra fields on the flush itself
     * @return array<string, mixed>
     */
    private function queue(array $sale, array $envelope = []): array
    {
        return $this->queueMany([$sale], $envelope)[0] ?? [];
    }

    /**
     * Several queued sales in one flush, in the order given.
     *
     * @param  array<int, array<string, mixed>>  $sales
     * @param  array<string, mixed>  $envelope
     * @return array<int, array<string, mixed>>
     */
    private function queueMany(array $sales, array $envelope = []): array
    {
        $events = [];
        foreach (array_values($sales) as $i => $sale) {
            $events[] = [
                'event_id' => 'evt-'.Str::random(10),
                'event_type' => 'sale.checkout',
                'sequence_no' => $i + 1,
                'payload' => $sale + ['local_sale_id' => 'local-'.Str::random(10)],
            ];
        }

        $response = $this->actingAs($this->cashier)
            ->postJson('/pos/register/'.$this->till->id.'/sync', $envelope + [
                'device_id' => 'dev-1',
                'events' => $events,
            ])
            ->assertOk();

        return array_values((array) $response->json('acks'));
    }

    private function paidCashSale(float $amount): Payment
    {
        $sale = Transaction::factory()->create([
            'gym_id' => $this->gym->id,
            'source' => 'pos',
            'status' => 'completed',
            'payment_status' => 'paid',
            'total_amount' => $amount,
            'amount_paid' => $amount,
        ]);

        return Payment::query()->create([
            'gym_id' => $this->gym->id,
            'transaction_id' => $sale->id,
            'payment_method' => 'cash',
            'payment_provider' => 'manual',
            'amount' => $amount,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'processed_at' => now(),
            'refund_amount' => 0,
        ]);
    }

    private function refund(Payment $payment, float $amount): TestResponse
    {
        return $this->actingAs($this->cashier)->postJson(
            '/pos/register/'.$this->till->id.'/payments/'.$payment->id.'/refund',
            ['amount' => $amount, 'reason' => 'changed their mind']
        );
    }

    private function sales()
    {
        return Transaction::query()->withoutGlobalScopes()
            ->where('gym_id', $this->gym->id)
            ->where('type', 'sale')
            ->where('is_held', false);
    }
}
