<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Pos\PosSaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Cancelling an order a member sent over from a kiosk.
 *
 * A member at the sign-in terminal who chooses to pay at the counter leaves a
 * sale waiting on the till. Nobody parked it, so requiring is_held meant the
 * till could never get rid of it — every attempt answered "that sale is not
 * parked, so there is nothing to clear".
 */
class PosClearPayAtCounterOrderTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_kiosk_pay_at_counter_order_can_be_cancelled_at_the_till(): void
    {
        [$gym, $staff] = $this->gymAndStaff();

        $sale = Transaction::factory()->create([
            'gym_id' => $gym->id,
            'source' => PosSaleService::RECALL_SOURCE,
            'status' => PosSaleService::RECALL_TRANSACTION_STATUS,
            'payment_status' => 'pending',
            'is_held' => false,
        ]);

        app(PosSaleService::class)->clearHold($gym, $sale, $staff);

        $fresh = $sale->fresh();
        $this->assertSame('voided', (string) $fresh->status);
        $this->assertSame('Pay-at-counter order cancelled at the till', (string) $fresh->void_reason);
    }

    #[Test]
    public function a_parked_bill_is_still_cleared_the_way_it_was(): void
    {
        [$gym, $staff] = $this->gymAndStaff();

        $sale = Transaction::factory()->create([
            'gym_id' => $gym->id,
            'source' => 'pos',
            'status' => 'pending',
            'payment_status' => 'pending',
            'is_held' => true,
        ]);

        app(PosSaleService::class)->clearHold($gym, $sale, $staff);

        $fresh = $sale->fresh();
        $this->assertSame('voided', (string) $fresh->status);
        $this->assertSame('Parked sale cleared at the till', (string) $fresh->void_reason);
    }

    #[Test]
    public function a_till_sale_that_was_never_parked_still_cannot_be_cleared(): void
    {
        [$gym, $staff] = $this->gymAndStaff();

        $sale = Transaction::factory()->create([
            'gym_id' => $gym->id,
            'source' => 'pos',
            'status' => 'pending',
            'payment_status' => 'pending',
            'is_held' => false,
        ]);

        $this->expectExceptionMessage('That sale is not parked');

        app(PosSaleService::class)->clearHold($gym, $sale, $staff);
    }

    #[Test]
    public function a_kiosk_order_that_has_been_paid_is_a_refund_not_a_cancellation(): void
    {
        [$gym, $staff] = $this->gymAndStaff();

        $sale = Transaction::factory()->create([
            'gym_id' => $gym->id,
            'source' => PosSaleService::RECALL_SOURCE,
            'status' => 'completed',
            'payment_status' => 'paid',
            'is_held' => false,
        ]);

        $this->expectExceptionMessage('already been paid for');

        app(PosSaleService::class)->clearHold($gym, $sale, $staff);
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function gymAndStaff(): array
    {
        $gym = Gym::factory()->create();

        return [$gym, User::factory()->gymOwner()->create(['gym_id' => $gym->id])];
    }
}
