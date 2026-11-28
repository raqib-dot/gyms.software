<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Payment;
use App\Models\PosRegister;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The Order Hub's "today" takings come off refunds the same way the today
 * chip's do. A sale refunded in full used to go on counting at full value in
 * the hub, so the two figures on the same till disagreed.
 */
class PosOrderHubTakingsTest extends TestCase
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

        $this->till = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);
    }

    #[Test]
    public function the_hub_takes_refunds_off_today_and_agrees_with_the_chip(): void
    {
        $this->paidCashSale(19.99);
        $refunded = $this->paidCashSale(39.00);
        $partlyRefunded = $this->paidCashSale(10.00);

        $this->refund($refunded, 39.00);
        $this->refund($partlyRefunded, 5.00);

        // Neither of these was sold, though both are marked paid. The chip
        // leaves them out, so the hub has to as well.
        $this->paidCashSale(50.00, ['status' => 'voided']);
        $this->paidCashSale(12.00, ['is_held' => true]);

        $hub = $this->actingAs($this->owner)
            ->getJson('/pos/register/'.$this->till->id.'/orders/hub/counts')
            ->assertOk();

        $this->assertSame(3, (int) $hub->json('today.count'));
        $this->assertEqualsWithDelta(24.99, (float) $hub->json('today.revenue'), 0.001, 'A refunded sale still counted in the hub.');
        $this->assertEqualsWithDelta(68.99, (float) $hub->json('today.sales_total'), 0.001);
        $this->assertEqualsWithDelta(44.00, (float) $hub->json('today.refunds_total'), 0.001);

        $chip = $this->actingAs($this->owner)
            ->getJson('/pos/register/'.$this->till->id.'/today-summary')
            ->assertOk();

        $this->assertEqualsWithDelta(
            (float) $chip->json('today.gross_revenue'),
            (float) $hub->json('today.revenue'),
            0.001,
            'The Order Hub and the today chip show different takings for the same day.'
        );
        $this->assertSame((int) $chip->json('today.sales_count'), (int) $hub->json('today.count'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function paidCashSale(float $amount, array $overrides = []): Payment
    {
        $sale = Transaction::factory()->create($overrides + [
            'gym_id' => $this->gym->id,
            'type' => 'sale',
            'source' => 'pos',
            'status' => 'completed',
            'payment_status' => 'paid',
            'is_held' => false,
            'total_amount' => $amount,
            'amount_paid' => $amount,
            'pos_register_id' => $this->till->id,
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

    private function refund(Payment $payment, float $amount): void
    {
        $this->actingAs($this->owner)->postJson(
            '/pos/register/'.$this->till->id.'/payments/'.$payment->id.'/refund',
            ['amount' => $amount, 'reason' => 'changed their mind']
        )->assertOk()->assertJson(['ok' => true]);
    }
}
