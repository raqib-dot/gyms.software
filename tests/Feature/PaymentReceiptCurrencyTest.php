<?php

namespace Tests\Feature;

use App\Events\PaymentFailed;
use App\Events\PaymentSucceeded;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Payment and sale amounts were written with a pound sign whatever the
 * currency, so a euro gym's receipts and payment emails said "£50.00" for a
 * payment taken in euros.
 */
class PaymentReceiptCurrencyTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_payment_is_written_in_its_own_currency(): void
    {
        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $payment = Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => User::factory()->member()->create(['gym_id' => $gym->id])->id,
            'amount' => 50,
            'refund_amount' => 12.5,
            'currency' => 'EUR',
        ]);

        $this->assertSame('€50.00', $payment->formatted_amount);
        $this->assertSame('€12.50', $payment->formatted_refund_amount);
        $this->assertSame('€37.50', $payment->formatted_net_amount);

        $payment->currency = 'GBP';
        $this->assertSame('£50.00', $payment->formatted_amount);

        $payment->currency = 'SEK';
        $this->assertSame('SEK 50.00', $payment->formatted_amount);
    }

    #[Test]
    public function a_receipt_is_written_in_the_payments_currency(): void
    {
        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $transaction = Transaction::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'subtotal' => 40,
            'tax_amount' => 8,
            'discount_amount' => 3,
            'total_amount' => 45,
            'currency' => 'EUR',
        ]);
        TransactionItem::query()->create([
            'transaction_id' => $transaction->id,
            'name' => 'Protein bar',
            'item_type' => 'product',
            'quantity' => 2,
            'unit_price' => 20,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'line_total' => 40,
        ]);
        $payment = Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'transaction_id' => $transaction->id,
            'amount' => 45,
            'currency' => 'EUR',
            'status' => 'succeeded',
        ]);

        $receipt = app(PaymentService::class)->generateReceipt($payment->fresh());

        $this->assertSame('€20.00', $receipt['items'][0]['unit_price']);
        $this->assertSame('€40.00', $receipt['items'][0]['total']);
        $this->assertSame('€40.00', $receipt['subtotal']);
        // The receipt asked for names the sale did not answer to, so tax and
        // discount always read "£0.00".
        $this->assertSame('€8.00', $receipt['tax']);
        $this->assertSame('€3.00', $receipt['discount']);
        $this->assertSame('€45.00', $receipt['total']);
    }

    #[Test]
    public function a_receipt_with_no_sale_behind_it_still_uses_the_payments_currency(): void
    {
        $gym = Gym::factory()->create(['currency' => 'USD']);
        $payment = Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => User::factory()->member()->create(['gym_id' => $gym->id])->id,
            'amount' => 30,
            'currency' => 'USD',
            'status' => 'succeeded',
        ]);

        $receipt = app(PaymentService::class)->generateReceipt($payment->fresh());

        $this->assertSame('$30.00', $receipt['total']);
        $this->assertSame('$0.00', $receipt['tax']);
        $this->assertSame('$0.00', $receipt['discount']);
    }

    #[Test]
    public function a_receipt_looks_up_the_sale_once_not_once_per_line(): void
    {
        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $transaction = Transaction::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'subtotal' => 30,
            'total_amount' => 30,
            'currency' => 'EUR',
        ]);
        foreach (['Water', 'Towel', 'Shaker'] as $name) {
            TransactionItem::query()->create([
                'transaction_id' => $transaction->id,
                'name' => $name,
                'item_type' => 'product',
                'quantity' => 1,
                'unit_price' => 10,
                'tax_amount' => 0,
                'discount_amount' => 0,
                'line_total' => 10,
            ]);
        }
        $payment = Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'transaction_id' => $transaction->id,
            'amount' => 30,
            'currency' => 'EUR',
            'status' => 'succeeded',
        ])->fresh();

        DB::enableQueryLog();
        $receipt = app(PaymentService::class)->generateReceipt($payment);
        $saleLookups = collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_contains($query['query'], 'from `transactions`'))
            ->count();
        DB::disableQueryLog();

        $this->assertSame(['€10.00', '€10.00', '€10.00'], array_column($receipt['items'], 'unit_price'));
        $this->assertSame(1, $saleLookups);
    }

    #[Test]
    public function a_till_receipt_writes_cash_tendered_and_change_in_the_sales_currency(): void
    {
        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $transaction = Transaction::factory()->create([
            'gym_id' => $gym->id,
            'subtotal' => 45,
            'total_amount' => 45,
            'change_given' => 5,
            'currency' => 'EUR',
        ]);
        TransactionItem::query()->create([
            'transaction_id' => $transaction->id,
            'name' => 'Day pass',
            'item_type' => 'product',
            'quantity' => 1,
            'unit_price' => 45,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'line_total' => 45,
        ]);
        $transaction = $transaction->fresh();
        // Handed in by the till, not stored on the sale.
        $transaction->amount_tendered = 50;

        $receipt = app(TransactionService::class)->generateReceipt($transaction);

        $this->assertSame('€45.00', $receipt['items'][0]['unit_price']);
        $this->assertSame('€45.00', $receipt['total']);
        $this->assertSame('€50.00', $receipt['amount_tendered']);
        $this->assertSame('€5.00', $receipt['change']);
    }

    #[Test]
    public function a_printed_till_receipt_is_written_in_the_sales_currency(): void
    {
        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $transaction = Transaction::factory()->create([
            'gym_id' => $gym->id,
            'subtotal' => 40,
            'tax_amount' => 8,
            'discount_amount' => 3,
            'total_amount' => 45,
            'currency' => 'EUR',
        ]);
        TransactionItem::query()->create([
            'transaction_id' => $transaction->id,
            'name' => 'Protein bar',
            'item_type' => 'product',
            'quantity' => 2,
            'unit_price' => 20,
            'tax_rate' => 20,
            'tax_amount' => 8,
            'discount_amount' => 0,
            'line_total' => 40,
        ]);
        Payment::factory()->create([
            'gym_id' => $gym->id,
            'transaction_id' => $transaction->id,
            'payment_method' => 'cash',
            'amount' => 45,
            'currency' => 'EUR',
            'status' => 'succeeded',
            'metadata' => ['amount_tendered' => 50, 'change' => 5],
        ]);

        $html = view('pos.receipt', [
            'transaction' => $transaction->fresh(['items', 'gym', 'staff', 'user', 'payment']),
            'receiptData' => [],
        ])->render();

        $this->assertStringNotContainsString('£', $html);
        foreach (['€40.00', '@ €20.00 each', '€40.00', '-€3.00', '€8.00', '€45.00', '€50.00', '€5.00'] as $amount) {
            $this->assertStringContainsString($amount, $html);
        }
    }

    #[Test]
    public function a_payment_taken_for_a_membership_is_recorded_in_the_plans_currency(): void
    {
        Event::fake([PaymentSucceeded::class, PaymentFailed::class]);

        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'currency' => 'EUR']);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
        ]);

        // Staff taking the first payment at the desk. It used to be filed as
        // GBP, so a saved card was charged in pounds and the receipt said so.
        $payment = app(PaymentService::class)->processPayment(
            $gym->id,
            (int) $membership->user_id,
            50,
            'cash',
            ['membership_id' => $membership->id, 'type' => 'initial'],
        );

        $this->assertSame('EUR', $payment->currency);
        $this->assertSame('€50.00', $payment->formatted_amount);
    }

    #[Test]
    public function a_payment_follows_its_plan_where_the_plan_is_still_in_the_old_currency(): void
    {
        Event::fake([PaymentSucceeded::class, PaymentFailed::class]);

        // Plans that members still pay on in pounds stay in pounds when the
        // gym changes currency. Their payments must match their renewals.
        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        DB::table('membership_plans')->where('id', $plan->id)->update(['currency' => 'GBP']);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
        ]);

        $payment = app(PaymentService::class)->processPayment(
            $gym->id,
            (int) $membership->user_id,
            20,
            'cash',
            ['membership_id' => $membership->id, 'type' => 'proration'],
        );

        $this->assertSame('GBP', $payment->currency);
    }

    #[Test]
    public function a_till_sale_payment_is_recorded_in_the_sales_currency_and_anything_else_in_the_gyms(): void
    {
        Event::fake([PaymentSucceeded::class, PaymentFailed::class]);

        $gym = Gym::factory()->create(['currency' => 'USD']);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $transaction = Transaction::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'total_amount' => 12,
            'currency' => 'USD',
        ]);

        $service = app(PaymentService::class);
        $sale = $service->processPayment($gym->id, $member->id, 12, 'cash', ['transaction_id' => $transaction->id]);
        $other = $service->processPayment($gym->id, $member->id, 5, 'cash');

        $this->assertSame('USD', $sale->currency);
        $this->assertSame('USD', $other->currency);
    }
}
