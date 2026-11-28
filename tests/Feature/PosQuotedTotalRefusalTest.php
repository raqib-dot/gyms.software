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
use App\Models\TransactionItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * When the till and the server disagree what a sale costs, nobody sells
 * anything.
 *
 * The till quotes a figure on the Pay button and the cashier collects it. The
 * server prices the same cart again from the product rows. Those two used to be
 * allowed to differ: a member's three tubs quoted at 104.97 and priced at 95.97
 * returned HTTP 200, stored 95.97, and wrote the 9.00 gap into change_given —
 * money the books say went back across the counter and that nobody counted out.
 *
 * Every entry point that prices a cart gets the same treatment here: the
 * staffed till's checkout endpoint, the offline queue it flushes when the wifi
 * comes back, and the tablet kiosk on its token. In each case the divergence is
 * refused and the transactions table is left exactly as it was.
 *
 * The rest of the file covers the two ways the divergence was produced in the
 * first place, so they cannot come back: a recalled bill and a re-order now
 * carry the member-pricing facts on the line, instead of the till looking them
 * up in a catalogue snapshot that does not have every product in it.
 */
class PosQuotedTotalRefusalTest extends TestCase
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
    public function the_till_endpoint_refuses_a_sale_it_prices_differently_and_writes_nothing(): void
    {
        // The exact basket that produced the 9.00 of phantom change: a member,
        // three tubs, and a till quoting the walk-in price because the product
        // is not in its catalogue snapshot. The server prices 95.97.
        $product = $this->product(34.99, memberPrice: 31.99, showOnPos: false);
        $member = $this->member();
        $before = $this->tableState();

        $response = $this->actingAs($this->staff)->postJson(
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
                ]],
                'total' => 104.97,
                'payments' => [['method' => 'cash', 'amount' => 104.97, 'tendered' => 104.97]],
            ]
        );

        $response->assertStatus(409)->assertJson([
            'ok' => false,
            'reason' => 'price_mismatch',
            'quoted_total' => 104.97,
            'server_total' => 95.97,
        ]);

        // Words a receptionist can act on, and the two figures they are about
        // to go and compare.
        $this->assertStringContainsString('The price of an item changed', $response->json('message'));
        $this->assertStringContainsString('104.97', $response->json('message'));
        $this->assertStringContainsString('95.97', $response->json('message'));
        // On a card sale the card is charged before this request, so the
        // message must not say that nothing was.
        $this->assertStringNotContainsString('nothing has been charged', $response->json('message'));

        $this->assertTableUnchanged($before);
    }

    #[Test]
    public function the_till_endpoint_still_sells_when_the_two_sides_agree(): void
    {
        // The control. Same basket, same member, the till quoting the figure
        // the server prices — which is what it does once the member facts
        // reach the line. The guard has to let this through.
        $product = $this->product(34.99, memberPrice: 31.99, showOnPos: false);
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
                ]],
                'total' => 95.97,
                'payments' => [['method' => 'cash', 'amount' => 95.97, 'tendered' => 100.00]],
            ]
        )->assertOk()->assertJson(['ok' => true]);

        $sale = $this->storedSale();
        $this->assertSame('95.97', (string) $sale->total_amount);
        // 100.00 handed over for a 95.97 sale. The change is the tender over
        // the total and nothing else.
        $this->assertSame('4.03', (string) $sale->change_given);
    }

    #[Test]
    public function a_sale_with_no_quote_on_it_is_still_taken(): void
    {
        // Deliberate: the guard runs on a quote, and a till that prices nothing
        // of its own has none to give. Refusing those would stop the tablet
        // kiosk and the membership pages selling at all.
        $this->actingAs($this->staff)->postJson(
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
                'payments' => [['method' => 'cash', 'amount' => 104.97, 'tendered' => 110.00]],
            ]
        )->assertOk();

        $this->assertSame('104.97', (string) $this->storedSale()->total_amount);
    }

    #[Test]
    public function change_given_is_the_tender_over_the_total_never_a_pricing_difference(): void
    {
        // Belt and braces behind the guard. Even with the payment leg claiming
        // the till's figure, change can only ever be what the customer handed
        // over less what the sale came to — so the 9.00 has nowhere to come
        // from. Here the quote agrees with the price and the tender does not.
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
                'total' => 104.97,
                'payments' => [['method' => 'cash', 'amount' => 104.97, 'tendered' => 120.00]],
            ]
        )->assertOk();

        $sale = $this->storedSale();
        $this->assertSame('104.97', (string) $sale->total_amount);
        $this->assertSame('15.03', (string) $sale->change_given);
    }

    // ── The offline queue the till flushes ───────────────────────────────

    #[Test]
    public function a_queued_sale_the_server_prices_differently_comes_back_as_a_conflict(): void
    {
        $product = $this->product(34.99, memberPrice: 31.99, showOnPos: false);
        $member = $this->member();
        $before = $this->tableState();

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
                        'customer_id' => $member->id,
                        'items' => [[
                            'product_id' => $product->id,
                            'product_name' => $product->name,
                            'quantity' => 3,
                            'unit_price' => 34.99,
                            'tax_rate_percent' => 20,
                            'price_includes_tax' => true,
                        ]],
                        'total' => 104.97,
                        'payments' => [[
                            'method' => 'cash',
                            'amount' => 104.97,
                            'tendered' => 104.97,
                        ]],
                    ],
                ]],
            ]
        );

        $response->assertOk();

        // 'conflict' is the word the till acts on: this will never work, so
        // drop it from the queue and tell the cashier why. 'error' would leave
        // the tablet sending it for ever.
        $this->assertSame('conflict', $response->json('acks.0.status'));
        $this->assertStringContainsString('The price of an item changed', (string) $response->json('acks.0.error'));

        $this->assertTableUnchanged($before);
    }

    #[Test]
    public function a_queued_sale_the_server_prices_the_same_is_still_recorded(): void
    {
        $product = $this->product(34.99, memberPrice: 31.99, showOnPos: false);
        $member = $this->member();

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
                        'customer_id' => $member->id,
                        'items' => [[
                            'product_id' => $product->id,
                            'product_name' => $product->name,
                            'quantity' => 3,
                            'unit_price' => 34.99,
                            'tax_rate_percent' => 20,
                            'price_includes_tax' => true,
                        ]],
                        'total' => 95.97,
                        'payments' => [[
                            'method' => 'cash',
                            'amount' => 95.97,
                            'tendered' => 95.97,
                        ]],
                    ],
                ]],
            ]
        );

        $response->assertOk();
        $this->assertSame('applied', $response->json('acks.0.status'));
        $this->assertSame('95.97', (string) $this->storedSale()->total_amount);
    }

    // ── The tablet kiosk on its token ────────────────────────────────────

    #[Test]
    public function the_kiosk_endpoint_refuses_a_sale_it_prices_differently_and_writes_nothing(): void
    {
        $link = $this->posKioskLink();
        $product = $this->product(34.99, memberPrice: 31.99, showOnPos: false);
        $member = $this->member();
        $before = $this->tableState();

        $response = $this->postJson('/api/kiosk/'.$link->token().'/pos/transactions', [
            'customer_id' => $member->id,
            'items' => [[
                'product_id' => $product->id,
                'item_type' => 'product',
                'name' => $product->name,
                'quantity' => 3,
                'unit_price' => 34.99,
            ]],
            'total' => 104.97,
            'payment_method' => 'cash',
            'amount_tendered' => 104.97,
        ], ['X-Kiosk-Secret' => (string) $link->secret()]);

        $response->assertStatus(409)->assertJson([
            'success' => false,
            'reason' => 'price_mismatch',
            'quoted_total' => 104.97,
            'server_total' => 95.97,
        ]);
        $this->assertStringContainsString('The price of an item changed', (string) $response->json('message'));

        $this->assertTableUnchanged($before);
    }

    #[Test]
    public function the_kiosk_endpoint_still_sells_when_the_two_sides_agree(): void
    {
        $link = $this->posKioskLink();
        $product = $this->product(34.99, memberPrice: 31.99, showOnPos: false);
        $member = $this->member();

        $this->postJson('/api/kiosk/'.$link->token().'/pos/transactions', [
            'customer_id' => $member->id,
            'items' => [[
                'product_id' => $product->id,
                'item_type' => 'product',
                'name' => $product->name,
                'quantity' => 3,
                'unit_price' => 34.99,
            ]],
            'total' => 95.97,
            'payment_method' => 'cash',
            'amount_tendered' => 100.00,
        ], ['X-Kiosk-Secret' => (string) $link->secret()])
            ->assertOk()
            ->assertJson(['success' => true]);

        $sale = $this->storedSale();
        $this->assertSame('95.97', (string) $sale->total_amount);
        $this->assertSame('4.03', (string) $sale->change_given);
    }

    // ── Where the divergence came from: the filtered catalogue ───────────

    #[Test]
    public function a_recalled_bill_carries_the_member_pricing_facts_on_its_lines(): void
    {
        // The product the till's catalogue does not have: show_on_pos is off,
        // and the snapshot is Product::forPos(). The server prices it anyway,
        // so the facts have to travel with the line instead.
        $product = $this->product(34.99, memberPrice: 31.99, showOnPos: false);
        $member = $this->member();
        $held = $this->heldBill($product, $member);

        $response = $this->actingAs($this->staff)
            ->getJson('/pos/register/'.$this->till->id.'/orders/'.$held->id)
            ->assertOk();

        $line = $response->json('sale.items.0');

        $this->assertSame((int) $product->id, (int) $line['product_id']);
        $this->assertTrue($line['eligible_for_member_discount']);
        $this->assertSame(31.99, $line['member_price']);
        $this->assertArrayHasKey('member_discount_percentage', $line);

        // And the member's entitlement comes back with them, so the till has
        // both halves of what the server will charge.
        $this->assertTrue($response->json('sale.customer.member_pricing.active'));
    }

    #[Test]
    public function a_reorder_payload_carries_the_member_pricing_facts_on_its_lines(): void
    {
        $product = $this->product(34.99, memberPrice: 31.99);
        $member = $this->member();
        $sale = $this->heldBill($product, $member);

        $response = $this->actingAs($this->staff)
            ->postJson('/pos/register/'.$this->till->id.'/sales/'.$sale->id.'/reorder', [])
            ->assertOk();

        $line = $response->json('reorder.items.0');

        $this->assertSame((int) $product->id, (int) $line['product_id']);
        $this->assertTrue($line['eligible_for_member_discount']);
        $this->assertSame(31.99, $line['member_price']);
    }

    #[Test]
    public function a_line_with_no_member_pricing_still_publishes_the_facts(): void
    {
        // The plain case, so the till can tell "the server said no member
        // pricing" apart from "the server did not say". A shelf-price-only
        // product publishes the keys with nothing in them.
        $product = $this->product(34.99);
        $held = $this->heldBill($product, $this->member());

        $line = $this->actingAs($this->staff)
            ->getJson('/pos/register/'.$this->till->id.'/orders/'.$held->id)
            ->assertOk()
            ->json('sale.items.0');

        $this->assertFalse($line['eligible_for_member_discount']);
        $this->assertNull($line['member_price']);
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

    /**
     * What the money tables hold right now.
     *
     * A refused sale has to leave these alone — not "leave a pending row", not
     * "leave a row it rolls back later". Nothing.
     *
     * @return array<string, mixed>
     */
    private function tableState(): array
    {
        return [
            'transactions' => Transaction::query()->withoutGlobalScopes()->count(),
            'transaction_items' => TransactionItem::query()->withoutGlobalScopes()->count(),
            'ids' => Transaction::query()->withoutGlobalScopes()->orderBy('id')->pluck('id')->all(),
        ];
    }

    /** @param  array<string, mixed>  $before */
    private function assertTableUnchanged(array $before): void
    {
        $this->assertSame(
            $before,
            $this->tableState(),
            'a refused sale must not write a row'
        );
    }

    private function product(float $price, ?float $memberPrice = null, bool $showOnPos = true): Product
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
            'show_on_pos' => $showOnPos,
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

    /** A bill parked at the till, ready to be recalled or re-ordered. */
    private function heldBill(Product $product, User $member): Transaction
    {
        $this->actingAs($this->staff)->postJson(
            '/pos/register/'.$this->till->id.'/orders/hold',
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
                ]],
            ]
        )->assertOk();

        return $this->storedSale();
    }

    private function posKioskLink(): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $this->gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => $this->staff->id,
        ]);
    }
}
