<?php

namespace Tests\Feature;

use App\Http\Controllers\Pos\PosCustomersController;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Pos\PosCartPricingService;
use App\Services\Pos\PosMoney;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The till has to ring up pounds and pennies.
 *
 * Iron Paradise prices its stock tax-inclusive: Whey Isolate is GBP 34.99 on
 * the shelf at 20% VAT, so three tubs are GBP 104.97 and nothing else. The
 * pricing service used to turn 34.99 into a net 29.16, multiply THAT by three
 * and add the VAT back, which charged GBP 104.98 — a rounding error multiplied
 * by the quantity.
 *
 * These are the same figures tests/js/pos-cart-totals.test.mjs asserts against
 * the register's own engine. This side is authoritative, so if the two files
 * ever disagree the till is a till that cannot sell.
 */
class PosCartPenniesTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private PosCartPricingService $pricing;

    private ?User $staff = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gym = Gym::factory()->create(['currency' => 'GBP']);
        $this->pricing = app(PosCartPricingService::class);
    }

    #[Test]
    public function three_thirty_four_ninety_nine_tubs_come_to_one_hundred_and_four_ninety_seven(): void
    {
        $product = $this->product(34.99);

        $priced = $this->price([['product_id' => $product->id, 'quantity' => 3]]);

        $this->assertSame(104.97, $priced['totals']['total']);
        $this->assertSame(17.49, $priced['totals']['tax_total']);
        $this->assertSame(87.48, $priced['totals']['subtotal']);

        // What gets written: the shelf price on the line, the exact gross line
        // total, and the VAT that was taken out of it.
        $line = $priced['lines'][0];
        $this->assertSame(34.99, $line['unit_price']);
        $this->assertSame(104.97, $line['line_total']);
        $this->assertSame(17.49, $line['tax_amount']);
        $this->assertSame(0.0, $line['discount_amount']);
        $this->assertTrue($line['price_includes_tax']);
    }

    #[Test]
    public function two_two_sixty_drinks_come_to_five_twenty(): void
    {
        $product = $this->product(2.60);

        $priced = $this->price([['product_id' => $product->id, 'quantity' => 2]]);

        $this->assertSame(5.20, $priced['totals']['total']);
        $this->assertSame(0.87, $priced['totals']['tax_total']);
        $this->assertSame(4.33, $priced['totals']['subtotal']);
    }

    #[Test]
    public function both_in_one_cart_come_to_one_hundred_and_ten_seventeen(): void
    {
        $tub = $this->product(34.99);
        $drink = $this->product(2.60);

        $priced = $this->price([
            ['product_id' => $tub->id, 'quantity' => 3],
            ['product_id' => $drink->id, 'quantity' => 2],
        ]);

        $this->assertSame(110.17, $priced['totals']['total']);
        $this->assertSame(18.36, $priced['totals']['tax_total']);
        $this->assertSame(91.81, $priced['totals']['subtotal']);
    }

    #[Test]
    public function nineteen_ninety_nine_plus_eight_fifty_comes_to_twenty_eight_forty_nine(): void
    {
        $a = $this->product(19.99);
        $b = $this->product(8.50);

        $priced = $this->price([
            ['product_id' => $a->id, 'quantity' => 1],
            ['product_id' => $b->id, 'quantity' => 1],
        ]);

        $this->assertSame(28.49, $priced['totals']['total']);
    }

    #[Test]
    public function seven_two_sixty_drinks_come_to_eighteen_twenty(): void
    {
        $product = $this->product(2.60);

        $priced = $this->price([['product_id' => $product->id, 'quantity' => 7]]);

        $this->assertSame(18.20, $priced['totals']['total']);
    }

    #[Test]
    public function a_tax_exclusive_line_puts_the_tax_on_top(): void
    {
        $product = $this->product(10.00, includesTax: false);

        $priced = $this->price([['product_id' => $product->id, 'quantity' => 3]]);

        $this->assertSame(30.00, $priced['totals']['subtotal']);
        $this->assertSame(6.00, $priced['totals']['tax_total']);
        $this->assertSame(36.00, $priced['totals']['total']);

        $line = $priced['lines'][0];
        $this->assertSame(10.00, $line['unit_price']);
        $this->assertSame(36.00, $line['line_total']);
        $this->assertFalse($line['price_includes_tax']);
    }

    #[Test]
    public function a_zero_rated_line_carries_no_tax(): void
    {
        $product = $this->product(5.00, taxRate: 0.0);

        $priced = $this->price([['product_id' => $product->id, 'quantity' => 3]]);

        $this->assertSame(15.00, $priced['totals']['total']);
        $this->assertSame(0.0, $priced['totals']['tax_total']);
        $this->assertSame(15.00, $priced['totals']['subtotal']);
    }

    #[Test]
    public function a_tax_inclusive_line_is_always_quantity_times_the_shelf_price(): void
    {
        foreach ([34.99, 2.60, 19.99, 8.50, 1.05, 0.99, 12.50, 3.33, 45.00, 7.77] as $shelf) {
            $product = $this->product($shelf);

            for ($quantity = 1; $quantity <= 20; $quantity++) {
                $priced = $this->price([['product_id' => $product->id, 'quantity' => $quantity]]);

                $expected = round($shelf * $quantity, 2);
                $this->assertSame(
                    $expected,
                    $priced['totals']['total'],
                    sprintf('%d x GBP %.2f should be GBP %.2f', $quantity, $shelf, $expected)
                );

                // And the tax still adds back up to the line.
                $this->assertSame(
                    $priced['totals']['total'],
                    round($priced['totals']['subtotal'] + $priced['totals']['tax_total'], 2)
                );
            }
        }
    }

    #[Test]
    public function a_line_discount_comes_off_the_shelf_price_before_the_vat_is_taken_out(): void
    {
        $product = $this->product(34.99);

        // 3 x 34.99 = 104.97, less a GBP 4.97 line discount = 100.00 flat.
        $priced = $this->price([[
            'product_id' => $product->id,
            'quantity' => 3,
            'discount_amount' => 4.97,
        ]]);

        $this->assertSame(100.00, $priced['totals']['total']);
        $this->assertSame(16.67, $priced['totals']['tax_total']);
        $this->assertSame(4.97, $priced['totals']['discount_total']);
        // subtotal - discounts + tax = total: 88.30 - 4.97 + 16.67 = 100.00
        $this->assertSame(88.30, $priced['totals']['subtotal']);

        $line = $priced['lines'][0];
        $this->assertSame(34.99, $line['unit_price']);
        $this->assertSame(4.97, $line['discount_amount']);
        $this->assertSame(100.00, $line['line_total']);
        $this->assertSame(16.67, $line['tax_amount']);
    }

    #[Test]
    public function a_percentage_line_discount_is_taken_on_the_pence(): void
    {
        $product = $this->product(34.99);

        // 10% off 3 x 34.99 = 10.50 (1049.7p rounds half up to 1050p).
        $priced = $this->price([[
            'product_id' => $product->id,
            'quantity' => 3,
            'discount_percent' => 10,
        ]]);

        $this->assertSame(10.50, $priced['totals']['discount_total']);
        $this->assertSame(94.47, $priced['totals']['total']);
    }

    #[Test]
    public function a_cart_discount_is_shared_out_with_no_penny_lost_or_invented(): void
    {
        $tub = $this->product(34.99);
        $drink = $this->product(2.60);
        $shaker = $this->product(19.99);

        $priced = $this->price(
            [
                ['product_id' => $tub->id, 'quantity' => 3],
                ['product_id' => $drink->id, 'quantity' => 2],
                ['product_id' => $shaker->id, 'quantity' => 1],
            ],
            ['type' => 'fixed', 'value' => 10]
        );

        $this->assertSame(10.00, $priced['totals']['cart_discount']);
        $this->assertSame(10.00, $priced['totals']['discount_total']);
        // 104.97 + 5.20 + 19.99 = 130.16, less the tenner.
        $this->assertSame(120.16, $priced['totals']['total']);
        $this->assertSame(20.02, $priced['totals']['tax_total']);
        $this->assertSame(110.14, $priced['totals']['subtotal']);

        // The lines add back up to the header, both ways.
        $this->assertSame(
            $priced['totals']['total'],
            round(array_sum(array_column($priced['lines'], 'line_total')), 2)
        );
        $this->assertSame(
            $priced['totals']['discount_total'],
            round(array_sum(array_column($priced['lines'], 'discount_amount')), 2)
        );
        $this->assertSame(
            $priced['totals']['tax_total'],
            round(array_sum(array_column($priced['lines'], 'tax_amount')), 2)
        );
    }

    #[Test]
    public function a_cart_discount_can_never_take_a_line_below_zero(): void
    {
        $product = $this->product(5.00);

        $priced = $this->price(
            [['product_id' => $product->id, 'quantity' => 1]],
            ['type' => 'fixed', 'value' => 500]
        );

        $this->assertSame(0.0, $priced['totals']['total']);
        $this->assertSame(0.0, $priced['totals']['tax_total']);
        $this->assertSame(5.00, $priced['totals']['cart_discount']);
    }

    #[Test]
    public function a_percentage_cart_discount_taxes_only_what_is_left(): void
    {
        $product = $this->product(2.60);

        // 50% off 2 x 2.60 = 2.60 to pay, VAT 0.43 of it.
        $priced = $this->price(
            [['product_id' => $product->id, 'quantity' => 2]],
            ['type' => 'percentage', 'value' => 50]
        );

        $this->assertSame(2.60, $priced['totals']['cart_discount']);
        $this->assertSame(2.60, $priced['totals']['total']);
        $this->assertSame(0.43, $priced['totals']['tax_total']);
    }

    #[Test]
    public function each_vat_rate_keeps_its_own_line(): void
    {
        $tub = $this->product(34.99);
        $snack = $this->product(5.00, taxRate: 5.0);

        $priced = $this->price([
            ['product_id' => $tub->id, 'quantity' => 3],
            ['product_id' => $snack->id, 'quantity' => 2],
        ]);

        $this->assertSame(114.97, $priced['totals']['total']);
        $this->assertSame(17.97, $priced['totals']['tax_total']);
        $this->assertSame(17.49, $priced['lines'][0]['tax_amount']);
        $this->assertSame(0.48, $priced['lines'][1]['tax_amount']);
    }

    #[Test]
    public function inclusive_and_exclusive_lines_live_in_the_same_cart(): void
    {
        $tub = $this->product(34.99);
        $hire = $this->product(10.00, includesTax: false);

        $priced = $this->price([
            ['product_id' => $tub->id, 'quantity' => 3],
            ['product_id' => $hire->id, 'quantity' => 3],
        ]);

        $this->assertSame(140.97, $priced['totals']['total']);
        $this->assertSame(23.49, $priced['totals']['tax_total']);
        $this->assertSame(117.48, $priced['totals']['subtotal']);
    }


    #[Test]
    public function a_three_thirty_three_discount_on_a_five_twenty_bill_leaves_one_eighty_seven(): void
    {
        // Two GBP 2.60 drinks plus a GBP 5.00 item comped to nothing. The
        // comped line can absorb none of the discount, so the other two take
        // all of it. The old allocation counted each share before clamping it
        // and rang GBP 1.86.
        $drink = $this->product(2.60);
        $comped = $this->product(5.00);

        $priced = $this->price(
            [
                ['product_id' => $drink->id, 'quantity' => 1],
                ['product_id' => $drink->id, 'quantity' => 1],
                ['product_id' => $comped->id, 'quantity' => 1, 'discount_percent' => 100],
            ],
            ['type' => 'fixed', 'value' => 3.33]
        );

        $this->assertSame(1.87, $priced['totals']['total']);
        $this->assertSame(3.33, $priced['totals']['cart_discount']);
        $this->assertTotalsReconcile($priced);
    }

    #[Test]
    public function a_six_penny_discount_on_a_two_hundred_and_fourteen_pound_bill_takes_six_pence(): void
    {
        $priced = $this->price(
            [
                ['product_id' => $this->product(25.26)->id, 'quantity' => 1],
                ['product_id' => $this->product(32.52)->id, 'quantity' => 5],
                ['product_id' => $this->product(21.96)->id, 'quantity' => 1],
                ['product_id' => $this->product(2.45)->id, 'quantity' => 2],
            ],
            ['type' => 'fixed', 'value' => 0.06]
        );

        $this->assertSame(214.66, $priced['totals']['total']);
        $this->assertSame(0.06, $priced['totals']['cart_discount']);
        $this->assertTotalsReconcile($priced);
    }

    #[Test]
    public function a_discount_that_all_but_clears_the_bill_leaves_the_last_six_pence(): void
    {
        $priced = $this->price(
            [
                ['product_id' => $this->product(24.63)->id, 'quantity' => 1],
                ['product_id' => $this->product(10.96)->id, 'quantity' => 3],
                ['product_id' => $this->product(5.16)->id, 'quantity' => 4],
                ['product_id' => $this->product(0.23)->id, 'quantity' => 2],
            ],
            ['type' => 'fixed', 'value' => 78.55]
        );

        $this->assertSame(0.06, $priced['totals']['total']);
        $this->assertSame(78.55, $priced['totals']['cart_discount']);
        $this->assertTotalsReconcile($priced);
    }

    #[Test]
    public function a_discount_bigger_than_the_bill_reports_what_actually_came_off(): void
    {
        $priced = $this->price(
            [['product_id' => $this->product(5.00)->id, 'quantity' => 1]],
            ['type' => 'fixed', 'value' => 500]
        );

        $this->assertSame(0.0, $priced['totals']['total']);
        // GBP 5 came off, not the GBP 500 the cashier typed.
        $this->assertSame(5.00, $priced['totals']['cart_discount']);
        $this->assertSame(5.00, $priced['totals']['discount_total']);
        $this->assertTotalsReconcile($priced);
    }

    #[Test]
    public function a_member_pays_the_product_member_price(): void
    {
        $product = $this->product(34.99);
        $product->forceFill(['member_price' => 31.99, 'eligible_for_member_discount' => true])->save();

        $priced = $this->price(
            [['product_id' => $product->id, 'quantity' => 3]],
            null,
            $this->member()
        );

        // The same figures tests/js/pos-cart-totals.test.mjs asserts for the
        // register, which now prices a member's basket itself.
        $this->assertSame(95.97, $priced['totals']['total']);
        $this->assertSame(15.99, $priced['totals']['tax_total']);
        $this->assertSame(9.00, $priced['totals']['discount_total']);

        $line = $priced['lines'][0];
        $this->assertSame(34.99, $line['unit_price']);
        $this->assertSame(9.00, $line['member_discount']);
        $this->assertSame(95.97, $line['line_total']);
    }

    #[Test]
    public function a_member_with_no_product_member_price_takes_the_bigger_percentage(): void
    {
        $product = $this->product(34.99);
        $product->forceFill(['member_discount_percentage' => 5, 'eligible_for_member_discount' => true])->save();

        // The plan's 10% beats the product's 5%.
        $priced = $this->price(
            [['product_id' => $product->id, 'quantity' => 1]],
            null,
            $this->member(planDiscount: 10)
        );
        $this->assertSame(31.49, $priced['totals']['total']);
        $this->assertSame(3.50, $priced['totals']['discount_total']);

        // The product's 5% stands when the plan offers nothing.
        $priced = $this->price(
            [['product_id' => $product->id, 'quantity' => 1]],
            null,
            $this->member()
        );
        $this->assertSame(33.24, $priced['totals']['total']);
    }

    #[Test]
    public function a_member_percentage_that_lands_on_a_half_penny_rounds_up_as_the_till_does(): void
    {
        // 2.65 less 10% is 2.385, which a float holds as 2.38499…. The till
        // nudges that up to 239p; a bare round() here made it 238p, and the
        // penny between them refused the sale after the card was charged.
        // Same figures as tests/js/pos-cart-totals.test.mjs.
        foreach ([[2.65, 10, 2.39], [1.50, 5, 1.43], [2.01, 50, 1.01]] as [$price, $percent, $charged]) {
            $product = $this->product($price);
            $product->forceFill(['eligible_for_member_discount' => true])->save();
            $member = $this->member(planDiscount: $percent);
            $items = [['product_id' => $product->id, 'quantity' => 1]];

            $priced = $this->price($items, null, $member);
            $this->assertSame($charged, $priced['totals']['total'], "{$price} at {$percent}%");

            // The service's own pricing agrees, so the till's quoted total is
            // accepted rather than thrown out as a price mismatch.
            $sale = app(TransactionService::class)->createTransaction(
                gymId: (int) $this->gym->id,
                customerId: $member->id,
                items: $items,
                staffId: (int) $this->staff()->id,
                options: ['quoted_total' => $charged],
            );
            $this->assertSame(PosMoney::toMinor($charged), PosMoney::toMinor($sale->total_amount), "{$price} at {$percent}%");
        }
    }

    #[Test]
    public function a_product_that_is_not_eligible_charges_a_member_the_shelf_price(): void
    {
        $product = $this->product(34.99);
        $product->forceFill(['member_price' => 19.99, 'eligible_for_member_discount' => false])->save();

        $priced = $this->price(
            [['product_id' => $product->id, 'quantity' => 1]],
            null,
            $this->member(planDiscount: 20)
        );

        $this->assertSame(34.99, $priced['totals']['total']);
        $this->assertSame(0.0, $priced['totals']['discount_total']);
    }

    #[Test]
    public function a_cashier_discount_comes_off_what_is_left_after_the_member_price(): void
    {
        $product = $this->product(34.99);
        $product->forceFill(['member_price' => 31.99, 'eligible_for_member_discount' => true])->save();

        // 34.99 shelf, 31.99 to a member, then 20% off the 31.99 = 6.40.
        $priced = $this->price(
            [['product_id' => $product->id, 'quantity' => 1, 'discount_percent' => 20]],
            null,
            $this->member()
        );

        $this->assertSame(9.40, $priced['lines'][0]['discount_amount']);
        $this->assertSame(25.59, $priced['totals']['total']);
    }

    #[Test]
    public function a_typed_in_line_can_be_priced_tax_inclusive(): void
    {
        $inclusive = $this->pricing->price($this->gym, [[
            'name' => 'Locker key',
            'unit_price' => 34.99,
            'tax_rate' => 20,
            'quantity' => 3,
            'price_includes_tax' => true,
        ]]);

        $this->assertSame(104.97, $inclusive['totals']['total']);
        $this->assertSame(17.49, $inclusive['totals']['tax_total']);
        $this->assertTrue($inclusive['lines'][0]['price_includes_tax']);

        // Nothing said still means a net price, the way these have always
        // arrived.
        $net = $this->pricing->price($this->gym, [[
            'name' => 'Locker key',
            'unit_price' => 34.99,
            'tax_rate' => 20,
            'quantity' => 3,
        ]]);

        $this->assertSame(125.96, $net['totals']['total']);
        $this->assertFalse($net['lines'][0]['price_includes_tax']);
    }

    #[Test]
    public function a_line_with_no_quantity_on_it_is_not_part_of_the_sale(): void
    {
        $tub = $this->product(34.99);
        $drink = $this->product(2.60);

        $priced = $this->price([
            ['product_id' => $tub->id, 'quantity' => 0],
            ['product_id' => $drink->id, 'quantity' => 2],
        ]);

        $this->assertCount(1, $priced['lines']);
        $this->assertSame(5.20, $priced['totals']['total']);
    }

    #[Test]
    public function a_cart_of_nothing_but_empty_lines_is_not_a_sale(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Add something to the sale first.');

        $this->price([['product_id' => $this->product(34.99)->id, 'quantity' => 0]]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // What actually lands in the table
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_rung_up_sale_stores_the_shelf_price_and_rows_that_reconcile(): void
    {
        $tub = $this->product(34.99);
        $drink = $this->product(2.60);

        $transaction = $this->ringUp([
            ['product_id' => $tub->id, 'quantity' => 3],
            ['product_id' => $drink->id, 'quantity' => 2],
        ]);

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'subtotal' => '91.81',
            'tax_amount' => '18.36',
            'discount_amount' => '0.00',
            'total_amount' => '110.17',
        ]);

        // The SHELF price on the line, never the net, and the line total is
        // the quantity times it exactly.
        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $transaction->id,
            'product_id' => $tub->id,
            'quantity' => 3,
            'unit_price' => '34.99',
            'tax_amount' => '17.49',
            'line_total' => '104.97',
        ]);

        $this->assertStoredRowsReconcile($transaction);
    }

    #[Test]
    public function a_discounted_sale_stores_a_discount_that_matches_its_lines(): void
    {
        $drink = $this->product(2.60);
        $comped = $this->product(5.00);

        $transaction = $this->ringUp(
            [
                ['product_id' => $drink->id, 'quantity' => 1],
                ['product_id' => $drink->id, 'quantity' => 1],
                ['product_id' => $comped->id, 'quantity' => 1, 'discount_percent' => 100],
            ],
            ['type' => 'fixed', 'value' => 3.33]
        );

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'total_amount' => '1.87',
        ]);

        $this->assertStoredRowsReconcile($transaction);
    }

    #[Test]
    public function a_member_sale_stores_the_member_saving_as_the_line_discount(): void
    {
        $product = $this->product(34.99);
        $product->forceFill(['member_price' => 31.99, 'eligible_for_member_discount' => true])->save();
        $member = $this->member();

        $transaction = $this->ringUp(
            [['product_id' => $product->id, 'quantity' => 3]],
            null,
            $member
        );

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'user_id' => $member->id,
            'total_amount' => '95.97',
            'discount_amount' => '9.00',
        ]);

        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $transaction->id,
            // The shelf price is what the receipt shows; the member's saving
            // is the discount beside it.
            'unit_price' => '34.99',
            'discount_amount' => '9.00',
            'line_total' => '95.97',
        ]);

        $this->assertStoredRowsReconcile($transaction);
    }

    #[Test]
    public function both_tills_store_the_same_subtotal_for_the_same_basket(): void
    {
        $tub = $this->product(34.99);
        $items = [['product_id' => $tub->id, 'quantity' => 3]];

        // The staffed till prices the cart first and hands the result over.
        $desk = $this->ringUp($items);

        // The kiosk hands the items straight to the service, which prices them
        // itself. Same basket, same figures in the same columns.
        $kiosk = app(TransactionService::class)->createTransaction(
            gymId: (int) $this->gym->id,
            customerId: null,
            items: [['product_id' => $tub->id, 'quantity' => 3]],
            staffId: (int) $this->staff()->id,
        );

        $this->assertSame(
            [$desk->subtotal, $desk->tax_amount, $desk->total_amount],
            [$kiosk->subtotal, $kiosk->tax_amount, $kiosk->total_amount],
        );
        $this->assertSame('87.48', (string) $kiosk->subtotal);
        $this->assertStoredRowsReconcile($kiosk);
    }

    #[Test]
    public function both_tills_store_the_same_figures_for_a_discounted_basket(): void
    {
        $tub = $this->product(34.99);
        $items = [['product_id' => $tub->id, 'quantity' => 3]];
        $discount = ['type' => 'fixed', 'value' => 10.00];

        $desk = $this->ringUp($items, $discount)->refresh()->load('items');
        $kiosk = $this->ringUpLegacy($items, 'fixed', 10.00);

        // GBP 104.97 less GBP 10.00 is GBP 94.97, and the VAT inside GBP 94.97
        // at 20% inclusive is GBP 15.83. The kiosk used to take the discount
        // off the header after the tax was already summed, so it declared the
        // undiscounted GBP 17.49 — VAT on money nobody paid — and printed that
        // on the customer's receipt.
        $this->assertSame(
            [$desk->subtotal, $desk->tax_amount, $desk->discount_amount, $desk->total_amount],
            [$kiosk->subtotal, $kiosk->tax_amount, $kiosk->discount_amount, $kiosk->total_amount],
        );
        $this->assertSame('94.97', (string) $kiosk->total_amount);
        $this->assertSame('15.83', (string) $kiosk->tax_amount);
        $this->assertSame('89.14', (string) $kiosk->subtotal);

        // And the kiosk's own lines add back up to its own header.
        $this->assertStoredRowsReconcile($kiosk);
        $this->assertSame(
            '10.00',
            number_format((float) $kiosk->items->sum(fn ($item) => (float) $item->discount_amount), 2, '.', '')
        );
    }

    #[Test]
    public function both_tills_store_the_same_figures_for_a_discounted_tax_exclusive_basket(): void
    {
        // A net-priced basket is where the two tills were furthest apart: the
        // kiosk took the discount off the gross and left the tax alone, so the
        // same GBP 36.00 basket less GBP 10.00 rang GBP 26.00 at the tablet
        // and GBP 24.00 at the desk.
        $widget = $this->product(10.00, includesTax: false);
        $items = [['product_id' => $widget->id, 'quantity' => 3]];

        $desk = $this->ringUp($items, ['type' => 'fixed', 'value' => 10.00])->refresh()->load('items');
        $kiosk = $this->ringUpLegacy($items, 'fixed', 10.00);

        $this->assertSame(
            [$desk->subtotal, $desk->tax_amount, $desk->discount_amount, $desk->total_amount],
            [$kiosk->subtotal, $kiosk->tax_amount, $kiosk->discount_amount, $kiosk->total_amount],
        );
        $this->assertSame('24.00', (string) $kiosk->total_amount);
        $this->assertSame('4.00', (string) $kiosk->tax_amount);
        $this->assertStoredRowsReconcile($kiosk);
    }

    #[Test]
    public function both_tills_share_a_percentage_discount_across_the_lines_the_same_way(): void
    {
        $tub = $this->product(34.99);
        $drink = $this->product(2.60);
        $items = [
            ['product_id' => $tub->id, 'quantity' => 3],
            ['product_id' => $drink->id, 'quantity' => 2],
        ];

        $desk = $this->ringUp($items, ['type' => 'percentage', 'value' => 10])->refresh()->load('items');
        $kiosk = $this->ringUpLegacy($items, 'percentage', 10);

        $this->assertSame(
            [$desk->subtotal, $desk->tax_amount, $desk->discount_amount, $desk->total_amount],
            [$kiosk->subtotal, $kiosk->tax_amount, $kiosk->discount_amount, $kiosk->total_amount],
        );

        // Line for line, not just in the header.
        $this->assertSame(
            $desk->items->sortBy('unit_price')->map(fn ($item) => [
                (string) $item->discount_amount,
                (string) $item->tax_amount,
                (string) $item->line_total,
            ])->values()->all(),
            $kiosk->items->sortBy('unit_price')->map(fn ($item) => [
                (string) $item->discount_amount,
                (string) $item->tax_amount,
                (string) $item->line_total,
            ])->values()->all(),
        );
        $this->assertStoredRowsReconcile($kiosk);
    }


    #[Test]
    public function the_printed_receipt_names_the_rate_the_basket_was_actually_taxed_at(): void
    {
        // A basket at 5% used to print "VAT (20%)" beside a correct amount:
        // the view read a tax_rate column transactions does not have and fell
        // back to 20 every time.
        $snack = $this->product(2.60, taxRate: 5.0);

        $transaction = $this->ringUp([['product_id' => $snack->id, 'quantity' => 1]]);

        $html = $this->receiptHtml($transaction);

        $this->assertStringContainsString('VAT (5%)', $html);
        $this->assertStringNotContainsString('VAT (20%)', $html);
        $this->assertStringContainsString('£0.12', $html);
    }

    #[Test]
    public function the_printed_receipt_breaks_a_mixed_rate_basket_down_by_rate(): void
    {
        $tub = $this->product(34.99);
        $snack = $this->product(5.00, taxRate: 5.0);

        $transaction = $this->ringUp([
            ['product_id' => $tub->id, 'quantity' => 3],
            ['product_id' => $snack->id, 'quantity' => 2],
        ]);

        $html = $this->receiptHtml($transaction);

        $this->assertStringContainsString('VAT total', $html);
        $this->assertStringContainsString('VAT (20%)', $html);
        $this->assertStringContainsString('VAT (5%)', $html);
        // 17.49 at 20% and 0.48 at 5%.
        $this->assertStringContainsString('£17.49', $html);
        $this->assertStringContainsString('£0.48', $html);
        $this->assertStringContainsString('£17.97', $html);
    }

    #[Test]
    public function the_printed_receipt_rows_add_up_to_the_total_it_prints(): void
    {
        $tub = $this->product(34.99);

        $transaction = $this->ringUp(
            [['product_id' => $tub->id, 'quantity' => 3]],
            ['type' => 'fixed', 'value' => 10]
        );

        $html = $this->receiptHtml($transaction);

        // The one definition, printed: subtotal 89.14 - discount 10.00 + VAT
        // 15.83 = total 94.97, the same identity the till and the pricing
        // service reconcile against.
        $this->assertStringContainsString('£89.14', $html);
        $this->assertStringContainsString('-£10.00', $html);
        $this->assertStringContainsString('£15.83', $html);
        $this->assertStringContainsString('£94.97', $html);
        $this->assertStoredRowsReconcile($transaction);
    }


    #[Test]
    public function the_member_payload_carries_what_the_till_needs_to_price_their_basket(): void
    {
        // The register prices a member's basket itself so the Pay button
        // quotes what the sale will be rung at. These are the two facts
        // Product::getPriceForUser decides on, and they have to reach the till
        // with the member.
        $member = $this->member(planDiscount: 15);

        $row = $this->customerPayload($member);

        $this->assertTrue($row['member_pricing']['active']);
        $this->assertSame(15.0, $row['member_pricing']['plan_discount_percentage']);

        // A walk-in with no membership pays the shelf price.
        $walkIn = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);
        $walkInRow = $this->customerPayload($walkIn);

        $this->assertFalse($walkInRow['member_pricing']['active']);
        $this->assertSame(0.0, $walkInRow['member_pricing']['plan_discount_percentage']);
    }

    /**
     * One member as the register's customer endpoints publish them.
     *
     * @return array<string, mixed>
     */
    private function customerPayload(User $member): array
    {
        $controller = app(PosCustomersController::class);
        $method = new \ReflectionMethod($controller, 'customerRow');
        $method->setAccessible(true);

        return $method->invoke($controller, $member, null, null);
    }

    /** The browser receipt, rendered from the stored sale. */
    private function receiptHtml(Transaction $transaction): string
    {
        $transaction->refresh()->load(['items', 'gym']);

        return view('pos.receipt', [
            'transaction' => $transaction,
            'receiptData' => [],
        ])->render();
    }

    /**
     * Every stored row adds up: the lines to the header, and the header to
     * itself.
     */
    private function assertStoredRowsReconcile(Transaction $transaction): void
    {
        $transaction->refresh()->loadMissing('items');

        $this->assertSame(
            round((float) $transaction->total_amount, 2),
            round((float) $transaction->items->sum(fn ($item) => (float) $item->line_total), 2),
            'the line totals must add up to total_amount'
        );
        $this->assertSame(
            round((float) $transaction->tax_amount, 2),
            round((float) $transaction->items->sum(fn ($item) => (float) $item->tax_amount), 2),
            'the line taxes must add up to tax_amount'
        );
        $this->assertSame(
            round((float) $transaction->discount_amount, 2),
            round((float) $transaction->items->sum(fn ($item) => (float) $item->discount_amount), 2),
            'the line discounts must add up to discount_amount'
        );
        // subtotal - discounts + tax = total, on the stored row.
        $this->assertSame(
            round((float) $transaction->total_amount, 2),
            round(
                (float) $transaction->subtotal
                - (float) $transaction->discount_amount
                + (float) $transaction->tax_amount,
                2
            ),
            'the header columns must reconcile'
        );
    }

    /** The priced totals add back up to the per-line figures. */
    private function assertTotalsReconcile(array $priced): void
    {
        $this->assertSame(
            $priced['totals']['total'],
            round(array_sum(array_column($priced['lines'], 'line_total')), 2)
        );
        $this->assertSame(
            $priced['totals']['discount_total'],
            round(array_sum(array_column($priced['lines'], 'discount_amount')), 2)
        );
        $this->assertSame(
            $priced['totals']['total'],
            round(
                $priced['totals']['subtotal']
                - $priced['totals']['discount_total']
                + $priced['totals']['tax_total'],
                2
            )
        );
    }

    /**
     * Ring the cart up the way the staffed till does — priced first, then
     * written — and hand back the stored sale.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<string, mixed>|null  $discount
     */
    private function ringUp(array $items, ?array $discount = null, ?User $customer = null): Transaction
    {
        $priced = $this->pricing->price($this->gym, $items, array_filter([
            'discount' => $discount,
            'customer' => $customer,
        ]));

        return app(TransactionService::class)->createTransaction(
            gymId: (int) $this->gym->id,
            customerId: $customer?->id,
            items: $items,
            staffId: (int) $this->staff()->id,
            options: ['priced' => $priced],
        );
    }

    /**
     * Ring the cart up the way the kiosk does — items straight to the service,
     * which prices them itself — and hand back the stored sale.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function ringUpLegacy(array $items, string $discountType = 'fixed', float $discountValue = 0): Transaction
    {
        return app(TransactionService::class)->createTransaction(
            gymId: (int) $this->gym->id,
            customerId: null,
            items: $items,
            staffId: (int) $this->staff()->id,
            options: [
                'discount_type' => $discountType,
                'discount_amount' => $discountValue,
            ],
        )->refresh()->load('items');
    }

    private function staff(): User
    {
        return $this->staff ??= User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'staff',
        ]);
    }

    /**
     * A member with an active membership, and a plan that may take a
     * percentage off the shop.
     */
    private function member(float $planDiscount = 0): User
    {
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'has_epos_discount' => $planDiscount > 0,
            'epos_discount_percentage' => $planDiscount,
        ]);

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

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<string, mixed>|null  $discount
     * @return array{currency: string, lines: array<int, array<string, mixed>>, totals: array<string, float>}
     */
    private function price(array $items, ?array $discount = null, ?User $customer = null): array
    {
        return $this->pricing->price($this->gym, $items, array_filter([
            'discount' => $discount,
            'customer' => $customer,
        ]));
    }

    private function product(float $price, float $taxRate = 20.0, bool $includesTax = true): Product
    {
        return Product::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Item '.number_format($price, 2),
            'price' => $price,
            'tax_rate' => $taxRate,
            'price_includes_tax' => $includesTax,
            'is_active' => true,
            'track_inventory' => false,
        ]);
    }
}
