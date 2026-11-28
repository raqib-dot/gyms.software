<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\PosRegister;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The money a sale is rung at, taken the way a sale is actually taken: over
 * HTTP, through validation, through the normaliser, into the rows.
 *
 * PosCartPenniesTest asks the pricing service directly, which is the right
 * place to pin the arithmetic down but reaches the database through a shape no
 * browser can produce. That left a hole the size of the request: a typed-in
 * tax-inclusive line rang GBP 125.96 instead of GBP 104.97 for months because
 * validation had no rule for `price_includes_tax` and quietly dropped it
 * before anything had a chance to read it. Only a real POST finds that.
 *
 * So every way a sale can reach the server gets one test here: the staffed
 * till's checkout endpoint, the offline queue it flushes when the wifi comes
 * back, and the tablet kiosk on its token.
 */
class PosCheckoutRequestPathTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $staff;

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

        $this->staff = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'gym_owner',
        ]);

        $this->till = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);
    }

    // ── The staffed till ─────────────────────────────────────────────────

    #[Test]
    public function the_till_endpoint_stores_a_typed_in_tax_inclusive_line_at_the_price_on_the_screen(): void
    {
        // A one-off charge the cashier typed in: GBP 34.99 with the VAT
        // already inside it, three of them. The till shows GBP 104.97. If
        // price_includes_tax does not survive validation the server puts the
        // VAT on top instead and stores GBP 125.96.
        $response = $this->actingAs($this->staff)->postJson(
            '/pos/register/'.$this->till->id.'/orders/checkout',
            [
                'cart_id' => 'cart-'.Str::random(10),
                'items' => [[
                    'product_name' => 'Personal training session',
                    'quantity' => 3,
                    'unit_price' => 34.99,
                    'tax_rate_percent' => 20,
                    'price_includes_tax' => true,
                ]],
                'payments' => [[
                    'method' => 'cash',
                    'amount' => 104.97,
                    'tendered' => 110.00,
                ]],
            ]
        );

        $response->assertOk()->assertJson(['ok' => true]);

        $sale = $this->storedSale();

        $this->assertSame('104.97', (string) $sale->total_amount);
        $this->assertSame('17.49', (string) $sale->tax_amount);
        $this->assertSame('87.48', (string) $sale->subtotal);

        $line = $sale->items->first();
        $this->assertSame('34.99', (string) $line->unit_price);
        $this->assertSame('104.97', (string) $line->line_total);
        $this->assertSame('17.49', (string) $line->tax_amount);

        $this->assertRowsReconcile($sale);
    }

    #[Test]
    public function the_till_endpoint_taxes_a_typed_in_net_line_on_top(): void
    {
        // The control for the test above: nothing said means a net price, and
        // 3 x GBP 34.99 plus 20% VAT really is GBP 125.96.
        $this->actingAs($this->staff)->postJson(
            '/pos/register/'.$this->till->id.'/orders/checkout',
            [
                'cart_id' => 'cart-'.Str::random(10),
                'items' => [[
                    'product_name' => 'Personal training session',
                    'quantity' => 3,
                    'unit_price' => 34.99,
                    'tax_rate_percent' => 20,
                ]],
                'payments' => [['method' => 'cash', 'amount' => 125.96]],
            ]
        )->assertOk();

        $sale = $this->storedSale();

        $this->assertSame('125.96', (string) $sale->total_amount);
        $this->assertSame('20.99', (string) $sale->tax_amount);
        $this->assertRowsReconcile($sale);
    }

    #[Test]
    public function the_till_endpoint_charges_a_member_the_member_price(): void
    {
        $product = $this->product(34.99, memberPrice: 31.99);
        $member = $this->member();

        $this->actingAs($this->staff)->postJson(
            '/pos/register/'.$this->till->id.'/orders/checkout',
            [
                'cart_id' => 'cart-'.Str::random(10),
                'customer_id' => $member->id,
                'items' => [[
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'quantity' => 3,
                    'unit_price' => 34.99,
                    'tax_rate_percent' => 20,
                    'price_includes_tax' => true,
                    'member_discount' => 9.00,
                ]],
                // What the till's own Pay button showed. The server prices the
                // basket again from the product row and must land on the same
                // figure, or the cashier takes the wrong money.
                'payments' => [['method' => 'cash', 'amount' => 95.97, 'tendered' => 100.00]],
            ]
        )->assertOk();

        $sale = $this->storedSale();

        $this->assertSame((int) $member->id, (int) $sale->user_id);
        $this->assertSame('95.97', (string) $sale->total_amount);
        $this->assertSame('15.99', (string) $sale->tax_amount);
        $this->assertSame('9.00', (string) $sale->discount_amount);

        $line = $sale->items->first();
        // The shelf price is what the receipt shows; the saving is beside it.
        $this->assertSame('34.99', (string) $line->unit_price);
        $this->assertSame('9.00', (string) $line->discount_amount);
        $this->assertSame('95.97', (string) $line->line_total);

        $this->assertRowsReconcile($sale);
    }

    #[Test]
    public function the_till_endpoint_shares_a_whole_sale_discount_across_the_lines(): void
    {
        $product = $this->product(34.99);

        $this->actingAs($this->staff)->postJson(
            '/pos/register/'.$this->till->id.'/orders/checkout',
            [
                'cart_id' => 'cart-'.Str::random(10),
                'items' => [[
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'quantity' => 3,
                    'unit_price' => 34.99,
                    'tax_rate_percent' => 20,
                    'price_includes_tax' => true,
                ]],
                'discount' => ['type' => 'amount', 'value' => 10.00],
                'payments' => [['method' => 'cash', 'amount' => 94.97]],
            ]
        )->assertOk();

        $sale = $this->storedSale();

        $this->assertSame('94.97', (string) $sale->total_amount);
        $this->assertSame('15.83', (string) $sale->tax_amount);
        $this->assertSame('10.00', (string) $sale->discount_amount);
        $this->assertSame('10.00', (string) $sale->items->first()->discount_amount);

        $this->assertRowsReconcile($sale);
    }

    // ── The offline queue the till flushes ───────────────────────────────

    #[Test]
    public function a_sale_flushed_from_the_offline_queue_stores_the_same_figures(): void
    {
        // Same basket, same words, but arriving as a queued event after the
        // wifi came back. It goes through the same rules, so the same field
        // has to survive here too.
        $response = $this->actingAs($this->staff)->postJson(
            '/pos/register/'.$this->till->id.'/sync',
            [
                'device_id' => 'dev-1',
                'events' => [[
                    'event_id' => 'evt-'.Str::random(10),
                    'event_type' => 'sale.checkout',
                    'sequence_no' => 1,
                    'payload' => [
                        'local_sale_id' => 'sale-'.Str::random(10),
                        'items' => [[
                            'product_name' => 'Personal training session',
                            'quantity' => 3,
                            'unit_price' => 34.99,
                            'tax_rate_percent' => 20,
                            'price_includes_tax' => true,
                        ]],
                        'payments' => [[
                            'method' => 'cash',
                            'amount' => 104.97,
                            'tendered' => 110.00,
                        ]],
                    ],
                ]],
            ]
        );

        $response->assertOk();

        $sale = $this->storedSale();

        $this->assertSame('104.97', (string) $sale->total_amount);
        $this->assertSame('17.49', (string) $sale->tax_amount);
        $this->assertRowsReconcile($sale);
    }

    // ── The tablet kiosk on its token ────────────────────────────────────

    #[Test]
    public function the_kiosk_endpoint_stores_a_typed_in_tax_inclusive_line_at_the_price_on_the_screen(): void
    {
        $link = KioskLink::factory()->create([
            'gym_id' => $this->gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => $this->staff->id,
        ]);

        $this->postJson('/api/kiosk/'.$link->token().'/pos/transactions', [
            'items' => [[
                'item_type' => 'custom',
                'name' => 'Personal training session',
                'quantity' => 3,
                'unit_price' => 34.99,
                'tax_rate' => 20,
                'price_includes_tax' => true,
            ]],
            'payment_method' => 'cash',
            'amount_tendered' => 104.97,
        ], ['X-Kiosk-Secret' => (string) $link->secret()])
            ->assertOk()
            ->assertJson(['success' => true]);

        $sale = $this->storedSale();

        $this->assertSame('104.97', (string) $sale->total_amount);
        $this->assertSame('17.49', (string) $sale->tax_amount);
        $this->assertRowsReconcile($sale);
    }

    #[Test]
    public function the_kiosk_endpoint_stores_a_discounted_basket_that_reconciles(): void
    {
        $link = KioskLink::factory()->create([
            'gym_id' => $this->gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => $this->staff->id,
        ]);
        $product = $this->product(34.99);

        $this->postJson('/api/kiosk/'.$link->token().'/pos/transactions', [
            'items' => [[
                'product_id' => $product->id,
                'item_type' => 'product',
                'name' => $product->name,
                'quantity' => 3,
                'unit_price' => 34.99,
            ]],
            'discount_amount' => 10.00,
            'discount_type' => 'fixed',
            'payment_method' => 'cash',
            'amount_tendered' => 94.97,
        ], ['X-Kiosk-Secret' => (string) $link->secret()])
            ->assertOk()
            ->assertJson(['success' => true]);

        $sale = $this->storedSale();

        // The VAT inside GBP 94.97 at 20% inclusive, not the VAT inside the
        // GBP 104.97 the customer did not pay.
        $this->assertSame('94.97', (string) $sale->total_amount);
        $this->assertSame('15.83', (string) $sale->tax_amount);
        $this->assertSame('10.00', (string) $sale->discount_amount);
        $this->assertSame('10.00', (string) $sale->items->first()->discount_amount);

        $this->assertRowsReconcile($sale);
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    /** The one sale this gym has, with its lines. */
    private function storedSale(): Transaction
    {
        $sale = Transaction::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $this->gym->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($sale, 'the sale was never stored');

        return $sale->load('items');
    }

    /** The line rows add up to the header, and the header adds up to itself. */
    private function assertRowsReconcile(Transaction $sale): void
    {
        $this->assertSame(
            round((float) $sale->total_amount, 2),
            round((float) $sale->items->sum(fn ($item) => (float) $item->line_total), 2),
            'the line totals must add up to total_amount'
        );
        $this->assertSame(
            round((float) $sale->tax_amount, 2),
            round((float) $sale->items->sum(fn ($item) => (float) $item->tax_amount), 2),
            'the line taxes must add up to tax_amount'
        );
        $this->assertSame(
            round((float) $sale->discount_amount, 2),
            round((float) $sale->items->sum(fn ($item) => (float) $item->discount_amount), 2),
            'the line discounts must add up to discount_amount'
        );
        $this->assertSame(
            round((float) $sale->total_amount, 2),
            round(
                (float) $sale->subtotal - (float) $sale->discount_amount + (float) $sale->tax_amount,
                2
            ),
            'subtotal - discount + tax must be the total'
        );
    }

    private function product(float $price, ?float $memberPrice = null): Product
    {
        return Product::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Whey Isolate',
            'price' => $price,
            'member_price' => $memberPrice,
            'eligible_for_member_discount' => $memberPrice !== null,
            'tax_rate' => 20.0,
            'price_includes_tax' => true,
            'is_active' => true,
            'track_inventory' => false,
        ]);
    }

    private function member(): User
    {
        $plan = MembershipPlan::factory()->create(['gym_id' => $this->gym->id]);

        $member = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'member',
        ]);

        Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
        ]);

        return $member->refresh();
    }
}
