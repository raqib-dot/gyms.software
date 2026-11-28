<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Payment;
use App\Models\PosRegister;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A bank transfer or "other" payment taken at the till is not a Stripe payment.
 *
 * Those sales come up the till's queue with no provider on the leg, and every
 * leg that was not cash used to be saved as Stripe. The refund then went to
 * Stripe, found no reference and was refused, so the money could never be
 * given back at the till, and the payments ledger counted it as Stripe money.
 */
class PosQueuedNonCardPaymentProviderTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $owner;

    private PosRegister $till;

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

        $this->product = Product::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Day pass',
            'price' => 30.00,
            'tax_rate' => 20.0,
            'price_includes_tax' => true,
            'is_active' => true,
            'show_on_pos' => true,
            'track_inventory' => false,
        ]);
    }

    #[Test]
    public function a_queued_bank_transfer_is_saved_as_a_manual_payment_and_can_be_refunded(): void
    {
        $this->queueSale([['method' => 'bank_transfer', 'amount' => 30.00, 'tendered' => 30.00]]);

        $payment = $this->paymentBy('bank_transfer');
        $this->assertSame('manual', (string) $payment->payment_provider, 'A bank transfer was saved as a Stripe payment.');

        $this->refund($payment, 30.00)->assertOk();
        $this->assertSame('30.00', number_format((float) $payment->fresh()->refund_amount, 2));
    }

    #[Test]
    public function a_queued_other_payment_is_saved_as_a_manual_payment_and_can_be_refunded(): void
    {
        $this->queueSale([['method' => 'other', 'amount' => 30.00, 'tendered' => 30.00]]);

        $payment = $this->paymentBy('other');
        $this->assertSame('manual', (string) $payment->payment_provider, 'An "other" payment was saved as a Stripe payment.');

        $this->refund($payment, 30.00)->assertOk();
        $this->assertSame('30.00', number_format((float) $payment->fresh()->refund_amount, 2));
    }

    #[Test]
    public function a_split_of_cash_and_bank_transfer_saves_both_legs_as_manual(): void
    {
        $this->queueSale([
            ['method' => 'cash', 'amount' => 10.00, 'tendered' => 10.00],
            ['method' => 'bank_transfer', 'amount' => 20.00, 'tendered' => 20.00],
        ]);

        $this->assertSame('manual', (string) $this->paymentBy('cash')->payment_provider);
        $this->assertSame('manual', (string) $this->paymentBy('bank_transfer')->payment_provider);
    }

    #[Test]
    public function a_queued_card_leg_is_not_refunded_as_if_it_were_cash(): void
    {
        // The refund window tells the cashier the money goes back to the card.
        // Nothing here can send it there, so the refund is still refused.
        $this->queueSale([
            ['method' => 'cash', 'amount' => 10.00, 'tendered' => 10.00],
            ['method' => 'card', 'amount' => 20.00, 'tendered' => 20.00],
        ]);

        $payment = $this->paymentBy('card');

        $this->refund($payment, 20.00)->assertStatus(422);
        $this->assertSame('0.00', number_format((float) $payment->fresh()->refund_amount, 2));
    }

    #[Test]
    public function the_repair_moves_saved_bank_and_other_payments_off_stripe_and_leaves_card_payments(): void
    {
        $this->queueSale([['method' => 'cash', 'amount' => 30.00, 'tendered' => 30.00]]);
        $saleId = (int) $this->paymentBy('cash')->transaction_id;

        $bank = $this->savedPayment(['transaction_id' => $saleId, 'payment_method' => 'bank_transfer']);
        $other = $this->savedPayment(['transaction_id' => $saleId, 'payment_method' => 'other']);
        $card = $this->savedPayment(['transaction_id' => $saleId, 'payment_method' => 'card']);
        $withReference = $this->savedPayment([
            'transaction_id' => $saleId,
            'payment_method' => 'other',
            'provider_payment_id' => 'pi_'.Str::random(16),
        ]);
        $offTheTill = $this->savedPayment(['transaction_id' => null, 'payment_method' => 'bank_transfer']);

        foreach ([
            'migrations/2026_10_03_200000_record_till_bank_and_other_payments_as_manual.php',
            'migrations/tenant/2026_10_03_200000_record_till_bank_and_other_payments_as_manual.php',
        ] as $file) {
            (require database_path($file))->up();
        }

        $this->assertSame('manual', $this->providerOf($bank));
        $this->assertSame('manual', $this->providerOf($other));
        $this->assertSame('stripe', $this->providerOf($card));
        $this->assertSame('stripe', $this->providerOf($withReference));
        $this->assertSame('stripe', $this->providerOf($offTheTill));

        $this->refund(Payment::query()->withoutGlobalScopes()->findOrFail($bank), 5.00)->assertOk();
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    /** @param  array<int, array<string, mixed>>  $payments */
    private function queueSale(array $payments): void
    {
        $response = $this->actingAs($this->owner)->postJson(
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
                            'product_id' => $this->product->id,
                            'product_name' => $this->product->name,
                            'quantity' => 1,
                            'unit_price' => 30.00,
                            'tax_rate_percent' => 20,
                            'price_includes_tax' => true,
                        ]],
                        'total' => 30.00,
                        'payments' => $payments,
                    ],
                ]],
            ]
        );

        $response->assertOk();
        $this->assertSame('applied', $response->json('acks.0.status'), (string) $response->json('acks.0.error'));
    }

    private function paymentBy(string $method): Payment
    {
        return Payment::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $this->gym->id)
            ->where('payment_method', $method)
            ->latest('id')
            ->firstOrFail();
    }

    /**
     * A payment row as the till used to save it.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function savedPayment(array $overrides): int
    {
        return (int) DB::table('payments')->insertGetId($overrides + [
            'uuid' => (string) Str::uuid(),
            'payment_reference' => 'PAY-'.Str::upper(Str::random(12)),
            'gym_id' => $this->gym->id,
            'payment_provider' => 'stripe',
            'payment_type' => 'one_time',
            'amount' => 5.00,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'processed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function providerOf(int $paymentId): string
    {
        return (string) DB::table('payments')->where('id', $paymentId)->value('payment_provider');
    }

    private function refund(Payment $payment, float $amount): TestResponse
    {
        return $this->actingAs($this->owner)->postJson(
            '/pos/register/'.$this->till->id.'/payments/'.$payment->id.'/refund',
            ['amount' => $amount, 'reason' => 'changed their mind']
        );
    }
}
