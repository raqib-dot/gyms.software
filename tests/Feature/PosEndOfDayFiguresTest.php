<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Payment;
use App\Models\PosRegister;
use App\Models\PosRegisterSession;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The figures a till reads at the end of the day: the Z-report and the shift
 * close. A refund must come off once, on the day and shift it was handed back,
 * and the sale it came from must still count as sold.
 */
class PosEndOfDayFiguresTest extends TestCase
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
            'timezone' => 'Europe/London',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        TenantContext::applyGymTimezone('Europe/London');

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

    #[Test]
    public function a_part_refunded_sale_stays_in_the_z_report_gross_and_the_refund_comes_off_once(): void
    {
        $this->travelTo(Carbon::parse('2026-09-24 10:00:00', 'Europe/London'));
        $shift = $this->openShift(0);
        [, $partPaid] = $this->cashSale($shift, 30.00);
        [, $wholePaid] = $this->cashSale($shift, 12.00);

        $this->travelTo(Carbon::parse('2026-09-24 11:00:00', 'Europe/London'));
        $this->refund($partPaid, 5.00);
        $this->refund($wholePaid, 12.00);

        $totals = $this->zReport('2026-09-24')['totals'];

        $this->assertSame(2, $totals['count']);
        $this->assertEqualsWithDelta(42.00, $totals['gross'], 0.001);
        $this->assertEqualsWithDelta(17.00, $totals['refunds'], 0.001);
        $this->assertEqualsWithDelta(25.00, $totals['net'], 0.001, 'A £42 day with £17 handed back nets £25.');

        // The tender mix is money taken: both sales at full value, and the
        // negative refund ledger rows are not a second cash leg.
        $mix = $this->zReport('2026-09-24')['payment_mix'];
        $this->assertCount(1, $mix);
        $this->assertSame('cash', $mix[0]['method']);
        $this->assertSame(2, $mix[0]['count']);
        $this->assertEqualsWithDelta(42.00, $mix[0]['amount'], 0.001);
    }

    #[Test]
    public function a_refund_handed_back_just_after_midnight_lands_on_that_day(): void
    {
        // The app stores the gym's local wall-clock time (TenantContext sets
        // PHP, Laravel and the MySQL session to the gym's timezone), so this
        // guards the day boundary itself: a refund at 00:30 belongs to the
        // new day's Z-report, not the one before.
        $this->travelTo(Carbon::parse('2026-09-24 00:10:00', 'Europe/London'));
        $shift = $this->openShift(0);
        [, $paid] = $this->cashSale($shift, 20.00);

        $this->travelTo(Carbon::parse('2026-09-24 00:30:00', 'Europe/London'));
        $this->refund($paid, 6.00);

        $this->assertEqualsWithDelta(6.00, $this->zReport('2026-09-24')['totals']['refunds'], 0.001);
        $this->assertEqualsWithDelta(0.00, $this->zReport('2026-09-23')['totals']['refunds'], 0.001);
    }

    #[Test]
    public function a_refund_the_bank_sent_back_does_not_come_off_the_till(): void
    {
        $this->travelTo(Carbon::parse('2026-09-24 10:00:00', 'Europe/London'));
        $shift = $this->openShift(0);
        [$sale, $paid] = $this->cashSale($shift, 12.00);
        $paid->forceFill([
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'provider_payment_id' => 'PM_TILL_1',
        ])->save();

        // What PaymentService writes for a GoCardless refund of the whole sale:
        // the payment's running total and history, and a negative ledger row.
        $this->travelTo(Carbon::parse('2026-09-24 11:00:00', 'Europe/London'));
        $paid->forceFill([
            'status' => 'refunded',
            'refund_amount' => 12.00,
            'refunded_at' => now(),
            'metadata' => [
                'provider_refund_ids' => ['RF_TILL_1'],
                'refund_events' => [['provider_refund_id' => 'RF_TILL_1', 'amount' => 12.00, 'provider_status' => 'created']],
            ],
        ])->save();
        $sale->forceFill(['status' => 'refunded'])->save();
        Payment::query()->create([
            'gym_id' => $this->gym->id,
            'transaction_id' => $sale->id,
            'user_id' => $this->staff->id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'provider_payment_id' => 'RF_TILL_1',
            'amount' => -12.00,
            'currency' => 'GBP',
            'status' => 'refunded',
            'processed_at' => now(),
            'refunded_at' => now(),
            'refund_amount' => 0,
            'refund_reason' => 'changed their mind',
            'metadata' => ['refund_entry' => true, 'refund_for_payment_id' => (int) $paid->id, 'provider_refund_id' => 'RF_TILL_1'],
            'is_recurring' => false,
        ]);

        $this->assertEqualsWithDelta(12.00, $this->zReport('2026-09-24')['totals']['refunds'], 0.001);

        // The bank returns the refund: the gym has the money again.
        $this->travelTo(Carbon::parse('2026-09-24 15:00:00', 'Europe/London'));
        app(\App\Services\GoCardlessWebhookService::class)->handleEvents([[
            'id' => 'EV_TILL_1',
            'resource_type' => 'refunds',
            'action' => 'funds_returned',
            'links' => ['refund' => 'RF_TILL_1', 'payment' => 'PM_TILL_1'],
        ]]);
        $this->assertSame('failed', Payment::query()->where('provider_payment_id', 'RF_TILL_1')->value('status'));

        $totals = $this->zReport('2026-09-24')['totals'];
        $this->assertEqualsWithDelta(0.00, $totals['refunds'], 0.001, 'The reversed refund never left the till.');
        $this->assertEqualsWithDelta(12.00, $totals['net'], 0.001);
    }

    #[Test]
    public function the_today_chip_takes_refunds_off_the_takings(): void
    {
        $this->travelTo(Carbon::parse('2026-09-24 10:00:00', 'Europe/London'));
        $shift = $this->openShift(0);
        [, $refundedInFull] = $this->cashSale($shift, 100.00);
        $this->cashSale($shift, 30.00);

        $this->travelTo(Carbon::parse('2026-09-24 11:00:00', 'Europe/London'));
        $this->refund($refundedInFull, 100.00);

        $today = $this->actingAs($this->staff)
            ->getJson('/pos/register/'.$this->till->id.'/today-summary')
            ->assertOk()
            ->json('today');

        // Two sales were rung up, and £100 of the £130 went back again.
        $this->assertSame(2, $today['sales_count']);
        $this->assertEqualsWithDelta(130.00, $today['sales_total'], 0.001);
        $this->assertEqualsWithDelta(30.00, $today['gross_revenue'], 0.001);
        $this->assertEqualsWithDelta(100.00, $today['refunds_total'], 0.001);
        $this->assertSame(2, $today['register_sales_count']);
        $this->assertEqualsWithDelta(30.00, $today['register_revenue'], 0.001);
        $this->assertEqualsWithDelta(100.00, $today['register_refunds_total'], 0.001);
    }

    #[Test]
    public function the_today_chip_counts_a_refund_of_yesterdays_sale_with_nothing_sold_yet(): void
    {
        $this->travelTo(Carbon::parse('2026-09-23 10:00:00', 'Europe/London'));
        $shift = $this->openShift(0);
        [, $paid] = $this->cashSale($shift, 20.00);

        $this->travelTo(Carbon::parse('2026-09-24 09:30:00', 'Europe/London'));
        $this->refund($paid, 20.00);

        $today = $this->actingAs($this->staff)
            ->getJson('/pos/register/'.$this->till->id.'/today-summary')
            ->assertOk()
            ->json('today');

        // Nothing sold today, £20 handed back: takings after refunds are
        // -£20, the same as the Z-report's net. The chip also gets the sold
        // figure so it can say "£0.00 sold, £20.00 refunds" rather than
        // "0 sales · -£20.00" with no reason (tests/js/pos-today-summary-chip).
        $this->assertSame(0, $today['sales_count']);
        $this->assertEqualsWithDelta(0.00, $today['sales_total'], 0.001);
        $this->assertEqualsWithDelta(20.00, $today['refunds_total'], 0.001);
        $this->assertEqualsWithDelta(-20.00, $today['gross_revenue'], 0.001);
        $this->assertSame(0, $today['register_sales_count']);
        $this->assertEqualsWithDelta(0.00, $today['register_sales_total'], 0.001);
        $this->assertEqualsWithDelta(-20.00, $today['register_revenue'], 0.001);
        $this->assertEqualsWithDelta(20.00, $today['register_refunds_total'], 0.001);
        $this->assertEqualsWithDelta(0.00, $today['average_basket'], 0.001);

        $this->assertEqualsWithDelta(-20.00, $this->zReport('2026-09-24')['totals']['net'], 0.001);
    }

    #[Test]
    public function a_part_refunded_sale_stays_in_the_shift_close_takings(): void
    {
        $this->travelTo(Carbon::parse('2026-09-24 10:00:00', 'Europe/London'));
        $shift = $this->openShift(50.00);
        [, $paid] = $this->cashSale($shift, 30.00);

        $this->travelTo(Carbon::parse('2026-09-24 11:00:00', 'Europe/London'));
        $this->refund($paid, 5.00);

        $this->travelTo(Carbon::parse('2026-09-24 17:00:00', 'Europe/London'));
        $close = $this->closeShift(75.00);

        $this->assertSame(1, $close['sales_count']);
        $this->assertEqualsWithDelta(30.00, $close['total_revenue'], 0.001);
        $this->assertEqualsWithDelta(5.00, $close['refund_total'], 0.001);
        $this->assertSame(1, $close['refund_count']);
        $this->assertEqualsWithDelta(75.00, $close['expected_in_drawer'], 0.001);
        $this->assertEqualsWithDelta(0.00, $close['variance'], 0.001);
    }

    #[Test]
    public function cash_handed_back_today_for_yesterdays_sale_comes_out_of_todays_drawer(): void
    {
        // Yesterday: two cash sales, then the shift is closed.
        $this->travelTo(Carbon::parse('2026-09-23 10:00:00', 'Europe/London'));
        $yesterday = $this->openShift(0);
        [, $wholeBack] = $this->cashSale($yesterday, 20.00);
        [, $partBack] = $this->cashSale($yesterday, 15.00);
        $this->travelTo(Carbon::parse('2026-09-23 17:00:00', 'Europe/London'));
        $this->closeShift(35.00);

        // Today: one sale refunded in full within the shift, and cash handed
        // back for both of yesterday's sales.
        $this->travelTo(Carbon::parse('2026-09-24 09:00:00', 'Europe/London'));
        $today = $this->openShift(100.00);
        [, $todays] = $this->cashSale($today, 10.00);

        $this->travelTo(Carbon::parse('2026-09-24 12:00:00', 'Europe/London'));
        $this->refund($wholeBack, 20.00);
        $this->refund($partBack, 4.00);
        $this->refund($todays, 10.00);

        $this->travelTo(Carbon::parse('2026-09-24 17:00:00', 'Europe/London'));
        $close = $this->closeShift(76.00);

        // 100 float + 10 taken - 20 - 4 - 10 handed back.
        $this->assertEqualsWithDelta(76.00, $close['expected_in_drawer'], 0.001);
        $this->assertEqualsWithDelta(-24.00, $close['cash_taken'], 0.001);
        $this->assertEqualsWithDelta(34.00, $close['refund_total'], 0.001);
        $this->assertEqualsWithDelta(0.00, $close['variance'], 0.001);
    }

    #[Test]
    public function a_payment_refunded_in_two_goes_is_counted_once_per_refund(): void
    {
        $this->travelTo(Carbon::parse('2026-09-23 10:00:00', 'Europe/London'));
        $first = $this->openShift(0);
        [, $paid] = $this->cashSale($first, 30.00);

        $this->travelTo(Carbon::parse('2026-09-23 12:00:00', 'Europe/London'));
        $this->refund($paid, 5.00);

        $this->travelTo(Carbon::parse('2026-09-23 17:00:00', 'Europe/London'));
        $firstClose = $this->closeShift(25.00);
        $this->assertEqualsWithDelta(5.00, $firstClose['refund_total'], 0.001);
        $this->assertEqualsWithDelta(25.00, $firstClose['expected_in_drawer'], 0.001);

        $this->travelTo(Carbon::parse('2026-09-24 09:00:00', 'Europe/London'));
        $this->openShift(100.00);

        $this->travelTo(Carbon::parse('2026-09-24 12:00:00', 'Europe/London'));
        $this->refund($paid, 10.00);

        $this->travelTo(Carbon::parse('2026-09-24 17:00:00', 'Europe/London'));
        $secondClose = $this->closeShift(90.00);

        $this->assertSame(1, $secondClose['refund_count']);
        $this->assertEqualsWithDelta(10.00, $secondClose['refund_total'], 0.001, 'Yesterday\'s £5 was already on yesterday\'s close.');
        $this->assertEqualsWithDelta(90.00, $secondClose['expected_in_drawer'], 0.001);

        $this->assertEqualsWithDelta(5.00, $this->zReport('2026-09-23')['totals']['refunds'], 0.001);
        $this->assertEqualsWithDelta(10.00, $this->zReport('2026-09-24')['totals']['refunds'], 0.001);
    }

    #[Test]
    public function a_refund_written_before_refunds_were_logged_one_by_one_still_counts(): void
    {
        $this->travelTo(Carbon::parse('2026-09-24 10:00:00', 'Europe/London'));
        $shift = $this->openShift(0);
        [, $paid] = $this->cashSale($shift, 30.00);

        // An older refund: only the running total and the moment on the payment.
        $paid->forceFill([
            'refund_amount' => 8.00,
            'refunded_at' => Carbon::parse('2026-09-24 11:00:00', 'Europe/London'),
        ])->save();

        $totals = $this->zReport('2026-09-24')['totals'];

        $this->assertEqualsWithDelta(8.00, $totals['refunds'], 0.001);
        $this->assertEqualsWithDelta(0.00, $this->zReport('2026-09-25')['totals']['refunds'], 0.001);
    }

    private function openShift(float $float): PosRegisterSession
    {
        return PosRegisterSession::query()->create([
            'gym_id' => $this->gym->id,
            'pos_register_id' => $this->till->id,
            'opened_by_user_id' => $this->staff->id,
            'opened_at' => now(),
            'opening_float' => $float,
        ]);
    }

    /**
     * @return array{0: Transaction, 1: Payment}
     */
    private function cashSale(PosRegisterSession $shift, float $amount): array
    {
        $sale = Transaction::factory()->create([
            'gym_id' => $this->gym->id,
            'staff_id' => $this->staff->id,
            'pos_register_id' => $this->till->id,
            'pos_register_session_id' => $shift->id,
            'is_held' => false,
            'type' => 'sale',
            'status' => 'completed',
            'subtotal' => $amount,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'total_amount' => $amount,
            'amount_paid' => $amount,
            'amount_due' => 0,
            'payment_status' => 'paid',
            'completed_at' => now(),
        ]);

        $payment = Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->staff->id,
            'transaction_id' => $sale->id,
            'payment_method' => 'cash',
            'payment_provider' => 'cash',
            'amount' => $amount,
            'status' => 'succeeded',
            'processed_at' => now(),
            'refund_amount' => 0,
            'metadata' => [],
        ]);

        return [$sale, $payment];
    }

    private function refund(Payment $payment, float $amount): void
    {
        $this->actingAs($this->staff)
            ->postJson('/pos/register/'.$this->till->id.'/payments/'.$payment->id.'/refund', [
                'amount' => $amount,
                'reason' => 'changed their mind',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);
    }

    /**
     * @return array<string, mixed>
     */
    private function zReport(string $date): array
    {
        return $this->actingAs($this->staff)
            ->getJson('/pos/register/'.$this->till->id.'/reports/z-report?date='.$date)
            ->assertOk()
            ->json();
    }

    /**
     * @return array<string, mixed>
     */
    private function closeShift(float $counted): array
    {
        return $this->actingAs($this->staff)
            ->postJson('/pos/register/'.$this->till->id.'/shift/end-day', ['closing_float' => $counted])
            ->assertOk()
            ->json();
    }
}
