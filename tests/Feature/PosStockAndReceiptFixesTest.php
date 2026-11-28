<?php

namespace Tests\Feature;

use App\Exceptions\ProductException;
use App\Exceptions\TransactionException;
use App\Http\Controllers\DashboardController;
use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Payment;
use App\Models\PosRegister;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Pos\PosCartPricingService;
use App\Services\ProductService;
use App\Services\ReportingService;
use App\Services\StripeTerminalPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Stock, removed products and receipts on the staffed till.
 *
 *   - a sale whose money is already taken is recorded even when the count is
 *     short, offline or online, cash or card, and the count goes below zero
 *   - a product whose count went below zero can still be edited
 *   - two lines of one product are checked against the shelf together
 *   - a removed product still sells and still takes a refund
 *   - refunding the tip after the goods does not restock the goods twice
 *   - an archived product's SKU is refused politely, not with a server error
 *   - managers and front desk can remove the products they manage
 *   - switched-off products do not keep the dashboard's low-stock alert up
 *   - a receipt shows the name the item was sold under and every payment,
 *     the tip, and the change the drawer actually gave
 */
class PosStockAndReceiptFixesTest extends TestCase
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
            'role' => User::ROLE_GYM_OWNER,
        ]);

        $this->till = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);
    }

    // ── A sale whose money is already taken ──────────────────────────────

    #[Test]
    public function a_cash_sale_queued_offline_is_recorded_when_another_till_sold_the_last_ones(): void
    {
        // Till A sold the last 2 from its cached count while offline. The
        // front desk sold them too, so the server's count is already 0.
        $bar = $this->product(['name' => 'Protein Bar', 'price' => 2.50, 'stock_quantity' => 0]);

        $response = $this->queueSale([
            'items' => [$this->line($bar, 2)],
            'total' => 5.00,
            'payments' => [['method' => 'cash', 'amount' => 5.00, 'tendered' => 5.00]],
        ]);

        $response->assertOk();
        $this->assertSame('applied', $response->json('acks.0.status'), (string) $response->json('acks.0.error'));

        $sale = $this->latestSale();
        $this->assertSame('5.00', (string) $sale->total_amount);
        $this->assertSame('completed', (string) $sale->status);

        // The count was wrong, not the sale. It now says so.
        $this->assertSame(-2, (int) $bar->fresh()->stock_quantity);
    }

    #[Test]
    public function a_sale_already_paid_at_the_till_is_recorded_when_the_count_is_short(): void
    {
        $bar = $this->product(['name' => 'Protein Bar', 'price' => 2.50, 'stock_quantity' => 0]);

        $this->checkout([
            'items' => [$this->line($bar, 1)],
            'total' => 2.50,
            'payments' => [['method' => 'cash', 'amount' => 2.50, 'tendered' => 2.50]],
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertSame(-1, (int) $bar->fresh()->stock_quantity);
    }

    #[Test]
    public function a_card_sale_already_charged_at_the_reader_is_recorded_when_the_count_is_zero(): void
    {
        $bar = $this->product(['name' => 'Protein Bar', 'price' => 2.50, 'stock_quantity' => 0]);
        $intent = $this->paidReaderIntent('pi_test_short_shelf', 2.50);

        $this->checkout([
            'items' => [$this->line($bar, 1)],
            'total' => 2.50,
            'payments' => [[
                'method' => 'card_present',
                'amount' => 2.50,
                'stripe_payment_intent_id' => (string) $intent->uuid,
            ]],
        ])->assertOk()->assertJson(['ok' => true]);

        $sale = $this->latestSale();
        $this->assertSame('completed', (string) $sale->status);
        $this->assertTrue(
            $sale->payments()->where('provider_payment_id', 'pi_test_short_shelf')->where('status', 'succeeded')->exists(),
            'The card payment is not on the sale.'
        );
        $this->assertSame(-1, (int) $bar->fresh()->stock_quantity);
    }

    #[Test]
    public function a_product_whose_count_went_below_zero_can_still_be_renamed_and_repriced(): void
    {
        $bar = $this->product(['name' => 'Protein Bar', 'price' => 2.50, 'stock_quantity' => -2]);

        // The edit form sends the count it loaded on every save, although it
        // never shows that field.
        $this->actingAs($this->owner)->postJson('/pos/products/'.$bar->id, [
            'name' => 'Protein Bar Choc',
            'price' => 2.75,
            'tax_rate' => 0,
            'track_inventory' => true,
            'stock_quantity' => -2,
            'low_stock_threshold' => 5,
            'show_on_pos' => true,
            'is_active' => true,
        ])->assertOk()->assertJson(['ok' => true]);

        $bar->refresh();
        $this->assertSame('Protein Bar Choc', (string) $bar->name);
        $this->assertSame(2.75, (float) $bar->price);
        $this->assertSame(-2, (int) $bar->stock_quantity, 'Saving the form changed the count.');

        // A new product still cannot start below zero.
        $this->actingAs($this->owner)->postJson('/pos/products', [
            'name' => 'Flapjack',
            'price' => 1.50,
            'tax_rate' => 0,
            'track_inventory' => true,
            'stock_quantity' => -1,
        ])->assertStatus(422);

        $this->assertFalse(
            Product::query()->withoutGlobalScopes()->where('gym_id', $this->gym->id)->where('name', 'Flapjack')->exists()
        );
    }

    #[Test]
    public function stock_is_still_protected_outside_a_sale_already_made(): void
    {
        $bar = $this->product(['stock_quantity' => 1]);

        try {
            app(ProductService::class)->adjustStock($bar->id, -3, 'sale');
            $this->fail('Stock went below zero outside a sale that had already happened.');
        } catch (ProductException) {
            // expected
        }

        $this->assertSame(1, (int) $bar->fresh()->stock_quantity);
    }

    // ── Two lines of one product ─────────────────────────────────────────

    #[Test]
    public function two_lines_of_the_last_one_are_refused_on_stock_together(): void
    {
        // One left. The cashier discounted the first line, then tapped the
        // product again, so it came through as two lines of one each.
        $bar = $this->product(['name' => 'Protein Bar', 'price' => 2.50, 'stock_quantity' => 1]);

        try {
            app(PosCartPricingService::class)->price($this->gym, [
                ['product_id' => $bar->id, 'quantity' => 1, 'discount_amount' => 0.50],
                ['product_id' => $bar->id, 'quantity' => 1],
            ]);
            $this->fail('Two lines of the last one were both priced.');
        } catch (TransactionException $e) {
            $this->assertStringContainsString('Protein Bar', $e->getMessage());
        }

        // Two on the shelf is enough for both lines.
        $bar->forceFill(['stock_quantity' => 2])->save();
        $priced = app(PosCartPricingService::class)->price($this->gym, [
            ['product_id' => $bar->id, 'quantity' => 1, 'discount_amount' => 0.50],
            ['product_id' => $bar->id, 'quantity' => 1],
        ]);
        $this->assertSame(4.5, (float) $priced['totals']['total']);
    }

    // ── A removed product ────────────────────────────────────────────────

    #[Test]
    public function a_removed_product_a_till_still_had_is_recorded_when_its_queued_sale_arrives(): void
    {
        $water = $this->product(['name' => 'Water', 'price' => 1.00, 'stock_quantity' => 10]);
        $untracked = $this->product(['name' => 'Towel hire', 'price' => 2.00, 'track_inventory' => false]);

        // Removed after the till had them in its catalogue. Never sold, so
        // both are archived rather than switched off.
        app(ProductService::class)->deleteProduct($water);
        app(ProductService::class)->deleteProduct($untracked);
        $this->assertSoftDeleted('products', ['id' => $water->id]);

        $response = $this->queueSale([
            'items' => [$this->line($water, 1), $this->line($untracked, 1)],
            'total' => 3.00,
            'payments' => [['method' => 'cash', 'amount' => 3.00, 'tendered' => 3.00]],
        ]);

        $this->assertSame('applied', $response->json('acks.0.status'), (string) $response->json('acks.0.error'));
        $this->assertSame('3.00', (string) $this->latestSale()->total_amount);
        $this->assertSame(9, (int) Product::withTrashed()->findOrFail($water->id)->stock_quantity);
    }

    // ── Refunds ──────────────────────────────────────────────────────────

    #[Test]
    public function refunding_the_tip_after_the_goods_does_not_put_the_stock_back_twice(): void
    {
        $shake = $this->product(['name' => 'Shake', 'price' => 10.00, 'stock_quantity' => 5]);

        // 10.00 of goods and a 1.00 tip on one leg: the payment is 11.00, the
        // sale's amount_paid is 10.00.
        $this->checkout([
            'items' => [$this->line($shake, 1)],
            'total' => 10.00,
            'tip_total' => 1.00,
            'payments' => [['method' => 'cash', 'amount' => 11.00, 'tip_amount' => 1.00, 'tendered' => 11.00]],
        ])->assertOk();

        $this->assertSame(4, (int) $shake->fresh()->stock_quantity);

        $payment = $this->latestSale()->payments()->where('amount', '>', 0)->firstOrFail();

        $this->refund($payment, 10.00)->assertOk();
        $this->assertSame(5, (int) $shake->fresh()->stock_quantity, 'The goods refund should put the shake back.');

        $this->refund($payment, 1.00)->assertOk();
        $this->assertSame(5, (int) $shake->fresh()->stock_quantity, 'The tip refund put the shake back a second time.');
    }

    // ── Product codes ────────────────────────────────────────────────────

    #[Test]
    public function the_code_of_an_archived_product_is_refused_politely_not_with_a_server_error(): void
    {
        $service = app(ProductService::class);

        $old = $service->createProduct($this->gym->id, ['name' => 'Water 500ml', 'sku' => 'WATER-500', 'price' => 1.00]);
        $service->deleteProduct($old);
        $this->assertSoftDeleted('products', ['id' => $old->id]);

        try {
            $service->createProduct($this->gym->id, ['name' => 'Still water', 'sku' => 'WATER-500', 'price' => 1.00]);
            $this->fail('A new product took the code an archived one still holds.');
        } catch (ProductException $e) {
            $this->assertStringContainsString('SKU', $e->getMessage());
        }

        $other = $service->createProduct($this->gym->id, ['name' => 'Sparkling water', 'sku' => 'FIZZ-500', 'price' => 1.00]);

        try {
            $service->updateProduct($other, ['sku' => 'WATER-500']);
            $this->fail('An edited product took the code an archived one still holds.');
        } catch (ProductException $e) {
            $this->assertStringContainsString('SKU', $e->getMessage());
        }

        $this->assertSame('FIZZ-500', (string) $other->fresh()->sku);

        // Through the edit form: a message the owner can act on, which says
        // where the code may be, since archived products are not listed.
        $this->actingAs($this->owner)->postJson('/pos/products/'.$other->id, [
            'name' => 'Sparkling water',
            'sku' => 'WATER-500',
            'price' => 1.00,
            'tax_rate' => 0,
        ])->assertStatus(422)->assertJson([
            'ok' => false,
            'message' => 'Another product already uses that product code. It may be one you archived. Change the code and save again.',
        ]);

        $this->assertSame('FIZZ-500', (string) $other->fresh()->sku);
    }

    // ── Who can remove a product ─────────────────────────────────────────

    #[Test]
    public function managers_and_front_desk_can_remove_the_products_they_manage_and_coaches_cannot(): void
    {
        $product = $this->product(['name' => 'Chalk']);
        $otherGymProduct = Product::factory()->create(['gym_id' => Gym::factory()->create()->id]);

        foreach ([User::ROLE_GYM_OWNER, User::ROLE_GYM_MANAGER, User::ROLE_GYM_FRONT_DESK] as $role) {
            $staff = User::factory()->create(['gym_id' => $this->gym->id, 'role' => $role]);

            $this->assertTrue($staff->can('manage-products'), "{$role} cannot manage products.");
            $this->assertTrue($staff->can('delete', $product), "{$role} cannot remove a product.");
            $this->assertFalse($staff->can('delete', $otherGymProduct), "{$role} can remove another gym's product.");
        }

        $coach = User::factory()->create(['gym_id' => $this->gym->id, 'role' => User::ROLE_GYM_COACH]);
        $this->assertFalse($coach->can('manage-products'), 'A coach can manage products.');
        $this->assertFalse($coach->can('delete', $product), 'A coach can remove a product.');

        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => User::ROLE_MEMBER]);
        $this->assertFalse($member->can('delete', $product), 'A member can remove a product.');
    }

    // ── The dashboard's low-stock alert ──────────────────────────────────

    #[Test]
    public function a_switched_off_product_does_not_keep_the_low_stock_alert_up(): void
    {
        $gone = $this->product(['name' => 'Old flavour', 'stock_quantity' => 0, 'low_stock_threshold' => 5, 'is_active' => false]);

        $alerts = $this->dashboardAlerts();
        $this->assertNotContains('Low Stock Alert', array_column($alerts, 'title'));

        $pulse = app(ReportingService::class)->getOwnerPulse($this->gym->id);
        $this->assertSame(0, (int) $pulse['low_stock_count']);
        $this->assertNotContains($gone->id, array_column($pulse['low_stock_products'], 'id'));

        // A product still on sale and running low is still counted.
        $this->product(['name' => 'New flavour', 'stock_quantity' => 1, 'low_stock_threshold' => 5]);

        $alert = collect($this->dashboardAlerts())->firstWhere('title', 'Low Stock Alert');
        $this->assertNotNull($alert);
        $this->assertStringStartsWith('1 product(s)', (string) $alert['message']);
    }

    // ── Receipts ─────────────────────────────────────────────────────────

    #[Test]
    public function a_reprinted_receipt_keeps_the_sold_name_and_shows_a_part_refund_as_a_part_refund(): void
    {
        $shake = $this->product(['name' => 'Protein Shake', 'price' => 20.00, 'stock_quantity' => 5]);

        $this->checkout([
            'items' => [$this->line($shake, 1)],
            'total' => 20.00,
            'payments' => [['method' => 'cash', 'amount' => 20.00, 'tendered' => 25.00]],
        ])->assertOk();

        $sale = $this->latestSale();
        $payment = $sale->payments()->where('amount', '>', 0)->firstOrFail();

        $this->refund($payment, 2.00)->assertOk();
        $shake->forceFill(['name' => 'Vanilla Protein Shake'])->save();

        $receipt = $this->actingAs($this->owner)->get('/pos/sales/'.$sale->id.'/receipt');

        $receipt->assertOk()
            ->assertSee('Protein Shake')
            ->assertDontSee('Vanilla Protein Shake')
            ->assertSee('Paid by cash:')
            ->assertSee('Tendered:')
            ->assertSee('£25.00')
            ->assertSee('Change:')
            ->assertSee('£5.00')
            ->assertSee('Refunded:')
            ->assertSee('-£2.00')
            ->assertSee('<span>PART REFUNDED</span>', false)
            ->assertDontSee('<span>REFUNDED</span>', false);
    }

    #[Test]
    public function a_tipped_cash_sale_receipt_prints_the_change_the_drawer_gave(): void
    {
        $shake = $this->product(['name' => 'Shake', 'price' => 10.00, 'stock_quantity' => 5]);

        // 10.00 of goods and a 1.00 tip, paid with a 20.00 note: 9.00 back.
        $this->checkout([
            'items' => [$this->line($shake, 1)],
            'total' => 10.00,
            'tip_total' => 1.00,
            'payments' => [['method' => 'cash', 'amount' => 11.00, 'tip_amount' => 1.00, 'tendered' => 20.00]],
        ])->assertOk();

        $sale = $this->latestSale();
        $payment = $sale->payments()->where('amount', '>', 0)->firstOrFail();
        $this->assertSame(9.0, (float) $sale->change_given);
        $this->assertSame(9.0, (float) $payment->cash_change, 'The payment row recorded the tip as change.');

        $html = $this->receiptHtml($sale);
        $this->assertSame('£10.00', $this->receiptRow($html, 'TOTAL:'));
        $this->assertSame('£1.00', $this->receiptRow($html, 'Tip:'));
        $this->assertSame('£11.00', $this->receiptRow($html, 'Paid by cash:'));
        $this->assertSame('£20.00', $this->receiptRow($html, 'Tendered:'));
        $this->assertSame('£9.00', $this->receiptRow($html, 'Change:'));

        // A sale written before the payment row was fixed still carries the
        // tip as change there. Its receipt must still print what went back.
        $payment->forceFill(['cash_change' => 10.00])->save();
        $this->assertSame('£9.00', $this->receiptRow($this->receiptHtml($sale), 'Change:'));

        // Exact money for goods and tip: nothing back.
        $this->checkout([
            'items' => [$this->line($shake, 1)],
            'total' => 10.00,
            'tip_total' => 1.00,
            'payments' => [['method' => 'cash', 'amount' => 11.00, 'tip_amount' => 1.00, 'tendered' => 11.00]],
        ])->assertOk();

        $this->assertSame('£0.00', $this->receiptRow($this->receiptHtml($this->latestSale()), 'Change:'));
    }

    #[Test]
    public function a_card_payment_prints_as_card_whichever_reader_took_it(): void
    {
        $bar = $this->product(['name' => 'Protein Bar', 'price' => 2.50, 'stock_quantity' => 5]);
        $intent = $this->paidReaderIntent('pi_test_receipt_card', 2.50);

        $this->checkout([
            'items' => [$this->line($bar, 1)],
            'total' => 2.50,
            'payments' => [[
                'method' => 'card_present',
                'amount' => 2.50,
                'stripe_payment_intent_id' => (string) $intent->uuid,
            ]],
        ])->assertOk();

        $sale = $this->latestSale();
        $this->assertSame('£2.50', $this->receiptRow($this->receiptHtml($sale), 'Paid by card:'));

        // Kiosk and older sales record the reader under other names.
        foreach (['stripe_reader', 'stripe_terminal', 'card'] as $method) {
            $sale->payments()->where('amount', '>', 0)->update(['payment_method' => $method]);
            $html = $this->receiptHtml($sale);

            $this->assertSame('£2.50', $this->receiptRow($html, 'Paid by card:'), "{$method} did not print as card.");
            $this->assertStringNotContainsString('Change:', $html);
        }
    }

    #[Test]
    public function a_split_sale_receipt_lists_every_payment(): void
    {
        $shake = $this->product(['name' => 'Shake', 'price' => 10.00, 'stock_quantity' => 5]);

        $this->checkout([
            'items' => [$this->line($shake, 1)],
            'total' => 10.00,
            'payments' => [
                ['method' => 'cash', 'amount' => 4.00, 'tendered' => 4.00],
                ['method' => 'bank_transfer', 'amount' => 6.00],
            ],
        ])->assertOk();

        $this->actingAs($this->owner)->get('/pos/sales/'.$this->latestSale()->id.'/receipt')
            ->assertOk()
            ->assertSee('Paid by cash:')
            ->assertSee('£4.00')
            ->assertSee('Paid by bank transfer:')
            ->assertSee('£6.00')
            ->assertSee('<span>PAID</span>', false);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(array $attributes): Product
    {
        return Product::factory()->create($attributes + [
            'gym_id' => $this->gym->id,
            'price' => 2.50,
            'tax_rate' => 0,
            'price_includes_tax' => true,
            'is_active' => true,
            'show_on_pos' => true,
            'track_inventory' => true,
            'allow_backorder' => false,
            'member_price' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function line(Product $product, int $quantity): array
    {
        return [
            'product_id' => $product->id,
            'product_name' => (string) $product->name,
            'quantity' => $quantity,
            'unit_price' => (float) $product->price,
            'tax_rate_percent' => 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $sale
     */
    private function queueSale(array $sale): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->owner)->postJson('/pos/register/'.$this->till->id.'/sync', [
            'device_id' => 'dev-1',
            'events' => [[
                'event_id' => 'evt-'.Str::random(10),
                'event_type' => 'sale.checkout',
                'sequence_no' => 1,
                'payload' => ['local_sale_id' => 'sale-'.Str::random(10)] + $sale,
            ]],
        ]);
    }

    /**
     * @param  array<string, mixed>  $sale
     */
    private function checkout(array $sale): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->owner)->postJson(
            '/pos/register/'.$this->till->id.'/orders/checkout',
            ['cart_id' => 'cart-'.Str::random(10)] + $sale
        );
    }

    private function refund(Payment $payment, float $amount): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->owner)->postJson(
            '/pos/register/'.$this->till->id.'/payments/'.$payment->id.'/refund',
            ['amount' => $amount, 'reason' => 'changed their mind']
        );
    }

    private function receiptHtml(Transaction $sale): string
    {
        return (string) $this->actingAs($this->owner)
            ->get('/pos/sales/'.$sale->id.'/receipt')
            ->assertOk()
            ->getContent();
    }

    /**
     * The figure printed beside one label on a receipt. Fails unless the
     * label is printed exactly once.
     */
    private function receiptRow(string $html, string $label): string
    {
        $count = preg_match_all(
            '/<span>\s*'.preg_quote($label, '/').'\s*<\/span>\s*<span>([^<]*)<\/span>/u',
            $html,
            $matches
        );

        $this->assertSame(1, $count, "The receipt should print \"{$label}\" once.");

        return trim($matches[1][0]);
    }

    /** A reader payment that has gone through, with Stripe mocked out. */
    private function paidReaderIntent(string $stripeId, float $amount): BillingIntent
    {
        $intent = BillingIntent::query()->create([
            'gym_id' => $this->gym->id,
            'provider' => StripeTerminalPaymentService::PROVIDER,
            'flow_type' => 'pos_sale',
            'status' => StripeTerminalPaymentService::STATUS_SUCCEEDED,
            'amount' => $amount,
            'currency' => 'GBP',
            'provider_billing_request_id' => $stripeId,
            'metadata' => ['surface' => 'pos_reader'],
        ]);

        $this->mock(StripeTerminalPaymentService::class, function (MockInterface $mock) use ($intent, $stripeId): void {
            $mock->shouldReceive('findByReference')->andReturnUsing(
                fn (Gym $gym, string $reference) => $reference === (string) $intent->uuid ? $intent : null
            );
            $mock->shouldReceive('refresh')->andReturnUsing(fn (BillingIntent $given) => $given);
            $mock->shouldReceive('providerMetadata')->andReturn([
                'stripe_payment_intent_id' => $stripeId,
                'stripe_card_brand' => 'visa',
                'stripe_card_last4' => '4242',
            ]);
        });

        return $intent;
    }

    private function latestSale(): Transaction
    {
        $sale = Transaction::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $this->gym->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($sale, 'the sale was never stored');

        return $sale;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function dashboardAlerts(): array
    {
        $method = new \ReflectionMethod(DashboardController::class, 'getAlerts');

        return $method->invoke(app(DashboardController::class), $this->gym->id, $this->owner);
    }
}
