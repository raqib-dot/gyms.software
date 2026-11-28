<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\ReportingService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A refund comes off revenue on the day the money was given back, in every
 * report, and each refund on a payment keeps its own day.
 *
 * Before, the dashboard, the reports overview and the membership report took
 * a late refund off the day the payment was taken, so a closed past period
 * changed, while the revenue report took it off the refund day. The revenue
 * report and its CSV also read the payment's running refund total, so a
 * second refund moved the first one onto the second one's day.
 */
class ReportRefundsDatedByRefundDayTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-08-01 09:00:00'));
        $this->owner = $this->makeOwner();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function two_refunds_on_one_payment_each_stay_on_their_own_day(): void
    {
        $payment = $this->cashPayment(100, '2026-09-10 10:00:00');

        $this->travelTo(Carbon::parse('2026-09-24 12:00:00'));
        app(PaymentService::class)->refundPaymentRecord($payment, 5, 'First part', $this->owner);

        $this->travelTo(Carbon::parse('2026-09-26 12:00:00'));
        app(PaymentService::class)->refundPaymentRecord($payment->fresh(), 10, 'Second part', $this->owner);

        $dayOne = $this->revenueKpis('2026-09-24');
        $this->assertEquals(5, $dayOne['refunds']);
        $this->assertEquals(-5, $dayOne['total_revenue']);

        $dayTwo = $this->revenueKpis('2026-09-26');
        $this->assertEquals(10, $dayTwo['refunds']);
        $this->assertEquals(-10, $dayTwo['total_revenue']);

        // The CSV lists each refund on its own day, for its own amount.
        $this->assertSame(['-5.00'], $this->csvAmounts('2026-09-24'));
        $this->assertSame(['-10.00'], $this->csvAmounts('2026-09-26'));

        // Both refunds together, across the whole range: 100 taken, 15 back.
        $this->assertSame(['-10.00', '-5.00', '100.00'], $this->csvAmounts('2026-09-01', '2026-09-30'));
        $this->assertEquals(85, $this->revenueKpis('2026-09-01', '2026-09-30')['total_revenue']);
    }

    #[Test]
    public function a_late_refund_comes_off_the_refund_day_in_every_report(): void
    {
        $plan = MembershipPlan::create([
            'gym_id' => $this->owner->gym_id,
            'name' => 'Standard',
            'price' => 49,
            'billing_period' => 'monthly',
        ]);
        $member = User::factory()->member()->create(['gym_id' => $this->owner->gym_id]);
        $membership = new Membership([
            'gym_id' => $this->owner->gym_id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => '2026-08-03',
        ]);
        $membership->save();

        $payment = $this->cashPayment(49, '2026-08-03 17:30:00', [
            'user_id' => $member->id,
            'membership_id' => $membership->id,
        ]);

        $this->travelTo(Carbon::parse('2026-09-26 18:35:00'));
        app(PaymentService::class)->refundPaymentRecord($payment, 4, 'Partial refund', $this->owner);

        // The day the payment was taken is closed: it keeps the full 49.
        $this->assertEquals(49, $this->revenueKpis('2026-08-03')['total_revenue']);
        $this->assertEquals(49, $this->overviewRevenue('2026-08-03'));
        $this->assertEquals(49, $this->membershipRevenuePerMember('2026-08-03'));

        // The 4 comes off the day it was given back, in every report.
        $this->assertEquals(-4, $this->revenueKpis('2026-09-26')['total_revenue']);
        $this->assertEquals(-4, $this->overviewRevenue('2026-09-26'));

        Cache::flush();
        $stats = app(ReportingService::class)->getDashboardStats($this->owner->gym_id);
        $this->assertEquals(-4, round((float) $stats['revenue_today'], 2));

        $momentum = app(ReportingService::class)->getRevenueMomentum($this->owner->gym_id, 90);
        $points = collect($momentum['points'])->keyBy('date');
        $this->assertEquals(49, $points['2026-08-03']['current']);
        $this->assertEquals(-4, $points['2026-09-26']['current']);
    }

    #[Test]
    public function a_refund_the_bank_sent_back_is_not_taken_off(): void
    {
        $payment = $this->cashPayment(30, '2026-09-20 10:00:00');

        $this->travelTo(Carbon::parse('2026-09-24 12:00:00'));
        app(PaymentService::class)->refundPaymentRecord($payment, 30, 'Refund', $this->owner);

        // What GoCardlessWebhookService::handleRefundEvent does when a refund
        // fails: the ledger row is kept but marked failed and reversed, and
        // the original row no longer counts it.
        $ledger = Payment::query()->where('metadata->refund_entry', true)->sole();
        $ledger->forceFill([
            'status' => 'failed',
            'metadata' => array_merge($ledger->metadata, ['refund_reversed' => 'failed']),
        ])->save();
        $payment->fresh()->forceFill(['status' => 'succeeded', 'refund_amount' => 0, 'refunded_at' => null])->save();

        $this->assertEquals(0, $this->revenueKpis('2026-09-24')['refunds']);
        $this->assertSame([], $this->csvAmounts('2026-09-24'));
        $this->assertEquals(30, $this->overviewRevenue('2026-09-01', '2026-09-30'));
    }

    #[Test]
    public function a_refund_without_a_ledger_row_on_a_ledger_refunded_payment_still_counts(): void
    {
        $payment = $this->cashPayment(100, '2026-09-10 10:00:00');

        $this->travelTo(Carbon::parse('2026-09-24 12:00:00'));
        app(PaymentService::class)->refundPaymentRecord($payment, 5, 'First part', $this->owner);

        // The till's refund-a-sale path and a chargeback only move the running
        // total. Every report skipped a payment with refund history, so this
        // 10 was in none of them.
        $this->travelTo(Carbon::parse('2026-09-26 12:00:00'));
        $this->assertTrue($payment->fresh()->processRefund(10, 'Sale refunded at the till'));

        $this->assertEquals(5, $this->revenueKpis('2026-09-24')['refunds']);
        $this->assertEquals(10, $this->revenueKpis('2026-09-26')['refunds']);
        $this->assertSame(['-10.00'], $this->csvAmounts('2026-09-26'));
        $this->assertEquals(-10, $this->overviewRevenue('2026-09-26'));
        $this->assertEquals(85, $this->overviewRevenue('2026-09-01', '2026-09-30'));
    }

    #[Test]
    public function a_ledger_refund_after_one_without_a_ledger_row_keeps_both(): void
    {
        $payment = $this->cashPayment(100, '2026-09-10 10:00:00');

        $this->travelTo(Carbon::parse('2026-09-24 12:00:00'));
        $this->assertTrue($payment->fresh()->processRefund(10, 'Sale refunded at the till'));

        $this->travelTo(Carbon::parse('2026-09-26 12:00:00'));
        app(PaymentService::class)->refundPaymentRecord($payment->fresh(), 5, 'Second part', $this->owner);

        // The first refund only left a running total, so it now sits on the
        // latest refund day, but it is no longer lost.
        $this->assertEquals(85, $this->revenueKpis('2026-09-01', '2026-09-30')['total_revenue']);
        $this->assertEquals(85, $this->overviewRevenue('2026-09-01', '2026-09-30'));
        $this->assertSame(['-10.00', '-5.00', '100.00'], $this->csvAmounts('2026-09-01', '2026-09-30'));
    }

    #[Test]
    public function the_average_per_member_only_takes_off_refunds_on_payments_in_the_window(): void
    {
        $old = $this->membershipPayment(49, '2026-08-03 17:30:00');
        $this->travelTo(Carbon::parse('2026-09-26 18:00:00'));
        $new = $this->membershipPayment(30, '2026-09-26 09:00:00');

        // A late refund of August's payment. That member did not pay today,
        // so it took today's one payer to -10 per member.
        app(PaymentService::class)->refundPaymentRecord($old, 40, 'Late refund', $this->owner);
        $this->assertEquals(30, $this->membershipRevenuePerMember('2026-09-26'));

        // A refund on today's own payment still comes off.
        app(PaymentService::class)->refundPaymentRecord($new, 5, 'Partial refund', $this->owner);
        $this->assertEquals(25, $this->membershipRevenuePerMember('2026-09-26'));

        // August stays closed.
        $this->assertEquals(49, $this->membershipRevenuePerMember('2026-08-03'));
    }

    private function membershipPayment(float $amount, string $takenAt): Payment
    {
        $plan = MembershipPlan::firstOrCreate(
            ['gym_id' => $this->owner->gym_id, 'name' => 'Standard'],
            ['price' => 49, 'billing_period' => 'monthly'],
        );
        $member = User::factory()->member()->create(['gym_id' => $this->owner->gym_id]);
        $membership = new Membership([
            'gym_id' => $this->owner->gym_id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => substr($takenAt, 0, 10),
        ]);
        $membership->save();

        return $this->cashPayment($amount, $takenAt, [
            'user_id' => $member->id,
            'membership_id' => $membership->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function cashPayment(float $amount, string $takenAt, array $attributes = []): Payment
    {
        return Payment::factory()->create(array_merge([
            'gym_id' => $this->owner->gym_id,
            'user_id' => User::factory()->member()->create(['gym_id' => $this->owner->gym_id])->id,
            'amount' => $amount,
            'status' => 'succeeded',
            'payment_method' => 'cash',
            'payment_provider' => 'cash',
            'payment_type' => 'one_time',
            'processed_at' => Carbon::parse($takenAt),
            'refund_amount' => 0,
            'refunded_at' => null,
        ], $attributes));
    }

    /**
     * @return array<string, float>
     */
    private function revenueKpis(string $from, ?string $to = null): array
    {
        $kpis = $this->actingAs($this->owner)
            ->getJson('/reports/revenue/data?preset=custom&from='.$from.'&to='.($to ?? $from))
            ->assertOk()
            ->json('kpis');

        return collect($kpis)->mapWithKeys(fn (array $kpi) => [$kpi['key'] => round((float) $kpi['value'], 2)])->all();
    }

    private function overviewRevenue(string $from, ?string $to = null): float
    {
        $kpis = $this->actingAs($this->owner)
            ->getJson('/reports/data?preset=custom&from='.$from.'&to='.($to ?? $from))
            ->assertOk()
            ->json('kpis');

        return round((float) collect($kpis)->firstWhere('key', 'revenue')['value'], 2);
    }

    private function membershipRevenuePerMember(string $day): float
    {
        return round((float) $this->actingAs($this->owner)
            ->getJson('/reports/memberships/data?preset=custom&from='.$day.'&to='.$day)
            ->assertOk()
            ->json('stats.avg_revenue_per_member.value'), 2);
    }

    /**
     * @return list<string>
     */
    private function csvAmounts(string $from, ?string $to = null): array
    {
        $response = $this->actingAs($this->owner)
            ->get('/reports/export/revenue?format=csv&preset=custom&from='.$from.'&to='.($to ?? $from))
            ->assertOk();

        $rows = array_map('str_getcsv', array_filter(explode("\n", (string) $response->streamedContent())));
        $header = array_shift($rows);
        $amountAt = array_search('Amount', $header, true);

        $amounts = array_column($rows, $amountAt);
        sort($amounts);

        return $amounts;
    }

    private function makeOwner(): User
    {
        $package = GymPackage::query()->create([
            'code' => 'refund-days-'.uniqid(),
            'name' => 'Reports Package',
            'description' => 'Reports-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'reports_enabled' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'timezone' => 'UTC',
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        // TIMESTAMP fixtures must be written under the gym's timezone or
        // they read back shifted inside the request.
        TenantContext::applyGymTimezoneByGymId($gym->id);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }
}
