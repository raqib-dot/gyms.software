<?php

namespace Tests\Feature;

use App\Exceptions\PaymentException;
use App\Exceptions\ProductException;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\PosRegister;
use App\Models\PosRegisterUser;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\Pos\PosCartPricingService;
use App\Services\ProductService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The till cannot be talked into selling for less, losing stock, or giving
 * the same money back twice.
 *
 *   - a membership line is priced from its plan, not from the request
 *   - a product allowed to go below zero can, and stock moves atomically
 *   - a manager's PIN approval actually lets the cashier do the one thing it
 *     was given for, on that till, for a few minutes
 *   - two refunds of one payment cannot both pass the "how much is left" check
 */
class PosSaleIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $owner;

    private PosRegister $till;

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

        $this->till = $this->makeTill('Front desk', 'FD1');
    }

    // ─────────────────────────────────────────────────────────────────────
    // Bug A: membership lines are priced from the plan
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_membership_line_costs_what_the_plan_costs_whatever_the_request_says(): void
    {
        $plan = $this->plan(35.00);

        $priced = app(PosCartPricingService::class)->price($this->gym, [[
            'membership_plan_id' => $plan->id,
            'name' => 'Monthly',
            'item_type' => 'membership',
            'quantity' => 1,
            'unit_price' => 0.01,
        ]]);

        $this->assertSame(35.0, (float) $priced['lines'][0]['unit_price']);
        $this->assertSame(35.0, (float) $priced['totals']['total']);
    }

    #[Test]
    public function money_off_a_membership_still_goes_through_the_discount_path(): void
    {
        $plan = $this->plan(35.00);

        $priced = app(PosCartPricingService::class)->price($this->gym, [[
            'membership_plan_id' => $plan->id,
            'name' => 'Monthly',
            'quantity' => 1,
            'unit_price' => 35.00,
            'discount_amount' => 5.00,
        ]]);

        $this->assertSame(35.0, (float) $priced['lines'][0]['unit_price']);
        $this->assertSame(5.0, (float) $priced['totals']['discount_total']);
        $this->assertSame(30.0, (float) $priced['totals']['total']);
    }

    #[Test]
    public function another_gyms_plan_cannot_be_rung_up(): void
    {
        $foreign = MembershipPlan::factory()->create(['price' => 99.00]);

        $this->expectException(\RuntimeException::class);

        app(PosCartPricingService::class)->price($this->gym, [[
            'membership_plan_id' => $foreign->id,
            'name' => 'Not ours',
            'quantity' => 1,
            'unit_price' => 0.01,
        ]]);
    }

    #[Test]
    public function a_penny_membership_posted_to_the_till_is_refused_and_sells_nothing(): void
    {
        $plan = $this->plan(35.00);
        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);

        $this->actingAs($this->owner)->postJson(
            '/pos/register/'.$this->till->id.'/orders/checkout',
            [
                'cart_id' => 'cart-'.Str::random(10),
                'customer_id' => $member->id,
                'items' => [[
                    'membership_plan_id' => $plan->id,
                    'product_name' => 'Monthly',
                    'quantity' => 1,
                    'unit_price' => 0.01,
                    'tax_rate_percent' => 0,
                ]],
                'payments' => [['method' => 'cash', 'amount' => 0.01, 'tendered' => 0.01]],
                'total' => 0.01,
            ]
        )->assertStatus(409)->assertJson(['reason' => 'price_mismatch', 'server_total' => 35.0]);

        $this->assertFalse(
            Membership::query()->withoutGlobalScopes()->where('user_id', $member->id)->exists(),
            'A membership was handed out for a penny.'
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // Bugs B and C: stock
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_product_allowed_to_backorder_can_go_below_zero(): void
    {
        $product = $this->product(['stock_quantity' => 1, 'allow_backorder' => true]);

        $after = app(ProductService::class)->adjustStock($product->id, -3, 'sale');

        $this->assertSame(-2, (int) $after->stock_quantity);
        $this->assertSame(-2, (int) $product->fresh()->stock_quantity);

        // And a refund on a product that is still below zero puts it back
        // rather than refusing because the shelf is still short.
        app(ProductService::class)->adjustStock($product->id, 1, 'refund');
        $this->assertSame(-1, (int) $product->fresh()->stock_quantity);
    }

    #[Test]
    public function a_product_that_cannot_backorder_still_refuses_to_go_below_zero(): void
    {
        $product = $this->product(['stock_quantity' => 1, 'allow_backorder' => false]);

        try {
            app(ProductService::class)->adjustStock($product->id, -3, 'sale');
            $this->fail('Stock went below zero on a product that does not allow it.');
        } catch (ProductException) {
            // expected
        }

        $this->assertSame(1, (int) $product->fresh()->stock_quantity);
    }

    #[Test]
    public function a_sale_on_another_till_between_the_read_and_the_write_is_not_lost(): void
    {
        $product = $this->product(['stock_quantity' => 10, 'allow_backorder' => false]);

        // The other till sells three the moment this one has read the row.
        $fired = false;
        Product::retrieved(function (Product $retrieved) use ($product, &$fired): void {
            if ($fired || (int) $retrieved->id !== (int) $product->id) {
                return;
            }

            $fired = true;
            DB::table('products')->where('id', $product->id)->update([
                'stock_quantity' => DB::raw('stock_quantity - 3'),
            ]);
        });

        app(ProductService::class)->adjustStock($product->id, -2, 'sale');

        $this->assertTrue($fired);
        $this->assertSame(5, (int) $product->fresh()->stock_quantity);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Bug D: a manager's approval takes effect, and only where it was given
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_manager_approval_lets_the_cashier_give_the_discount_it_was_given_for(): void
    {
        $cashier = $this->cashier($this->till);
        $this->manager('4321');

        $this->discountedSale($cashier, $this->till)->assertStatus(403);

        $this->approve($cashier, $this->till, '4321', ['scope' => 'cart-discount', 'type' => 'amount', 'value' => 1]);

        $this->discountedSale($cashier, $this->till)->assertOk()->assertJson(['ok' => true]);
    }

    #[Test]
    public function an_approval_given_to_another_cashier_does_not_count(): void
    {
        $cashier = $this->cashier($this->till);
        $colleague = $this->cashier($this->till);
        $this->manager('4321');

        $this->approve($colleague, $this->till, '4321', ['scope' => 'cart-discount']);

        $this->discountedSale($cashier, $this->till)->assertStatus(403);
    }

    #[Test]
    public function an_approval_on_another_till_does_not_count(): void
    {
        $otherTill = $this->makeTill('Cafe', 'CF1');
        $cashier = $this->cashier($this->till);
        $this->grantTill($cashier, $otherTill);
        $this->manager('4321');

        $this->approve($cashier, $otherTill, '4321', ['scope' => 'cart-discount']);

        $this->discountedSale($cashier, $this->till)->assertStatus(403);
    }

    #[Test]
    public function an_approval_runs_out(): void
    {
        $cashier = $this->cashier($this->till);
        $this->manager('4321');

        $this->approve($cashier, $this->till, '4321', ['scope' => 'cart-discount']);

        $this->travel(6)->minutes();

        $this->discountedSale($cashier, $this->till)->assertStatus(403);
    }

    #[Test]
    public function a_discount_approval_is_not_a_refund_approval(): void
    {
        $cashier = $this->cashier($this->till);
        $this->manager('4321');
        $payment = $this->paidCashSale(20.00);

        $this->approve($cashier, $this->till, '4321', ['scope' => 'cart-discount']);

        $this->refund($cashier, $payment, 5.00)->assertStatus(403);

        $this->approve($cashier, $this->till, '4321', ['scope' => 'refund']);

        $this->refund($cashier, $payment, 5.00)->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(5.0, (float) $payment->fresh()->refund_amount);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Bug E: one payment, two refunds at once
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_second_refund_read_before_the_first_landed_cannot_give_the_money_back_twice(): void
    {
        $payment = $this->paidCashSale(20.00);

        // Both tills loaded the payment before either refund went through.
        $firstTill = Payment::query()->withoutGlobalScopes()->findOrFail($payment->id);
        $secondTill = Payment::query()->withoutGlobalScopes()->findOrFail($payment->id);

        $service = app(PaymentService::class);
        $service->refundPaymentRecord($firstTill, 15.00, 'first', $this->owner);

        try {
            $service->refundPaymentRecord($secondTill, 15.00, 'second', $this->owner);
            $this->fail('The same payment was refunded past what was paid.');
        } catch (PaymentException) {
            // expected
        }

        $this->assertSame(15.0, (float) $payment->fresh()->refund_amount);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────

    private function makeTill(string $name, string $code): PosRegister
    {
        return PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => $name,
            'code' => $code,
            'is_active' => true,
        ]);
    }

    private function plan(float $price): MembershipPlan
    {
        return MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Monthly',
            'price' => $price,
            'renewal_collection' => 'at_gym',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(array $attributes): Product
    {
        return Product::factory()->create($attributes + [
            'gym_id' => $this->gym->id,
            'price' => 2.50,
            'is_active' => true,
            'track_inventory' => true,
        ]);
    }

    private function cashier(PosRegister $till): User
    {
        $cashier = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_GYM_FRONT_DESK,
        ]);

        $this->grantTill($cashier, $till);

        return $cashier;
    }

    private function grantTill(User $cashier, PosRegister $till): void
    {
        PosRegisterUser::query()->create([
            'gym_id' => $this->gym->id,
            'pos_register_id' => $till->id,
            'user_id' => $cashier->id,
            'can_discount' => false,
            'can_refund' => false,
        ]);
    }

    private function manager(string $pin): User
    {
        $manager = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_GYM_MANAGER,
            'is_active' => true,
        ]);

        $manager->forceFill(['till_pin_hash' => Hash::make($pin)])->save();

        return $manager;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function approve(User $cashier, PosRegister $till, string $pin, array $context): void
    {
        $this->actingAs($cashier)
            ->postJson('/pos/register/'.$till->id.'/manager-override', [
                'pin' => $pin,
                'reason' => 'Approval at the counter',
                'context' => $context,
            ])
            ->assertOk()
            ->assertJson(['ok' => true]);
    }

    private function discountedSale(User $cashier, PosRegister $till): \Illuminate\Testing\TestResponse
    {
        $product = $this->product(['stock_quantity' => 50, 'price' => 10.00]);

        return $this->actingAs($cashier)->postJson(
            '/pos/register/'.$till->id.'/orders/checkout',
            [
                'cart_id' => 'cart-'.Str::random(10),
                'items' => [[
                    'product_id' => $product->id,
                    'product_name' => (string) $product->name,
                    'quantity' => 1,
                    'unit_price' => 10.00,
                ]],
                'discount' => ['type' => 'amount', 'value' => 1.00],
                'payments' => [['method' => 'cash', 'amount' => 9.00, 'tendered' => 9.00]],
                'total' => 9.00,
            ]
        );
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

    private function refund(User $cashier, Payment $payment, float $amount): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($cashier)->postJson(
            '/pos/register/'.$this->till->id.'/payments/'.$payment->id.'/refund',
            ['amount' => $amount, 'reason' => 'changed their mind']
        );
    }
}
