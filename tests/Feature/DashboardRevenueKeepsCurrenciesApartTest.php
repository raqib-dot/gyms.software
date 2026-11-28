<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ReportingService;
use App\Services\ReportsOverviewPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A gym that changed currency keeps collecting on plans left in the old one.
 * The revenue report shows one currency at a time; the dashboard and the
 * reports overview added every currency together and printed the sum under
 * the gym's own symbol, so 40 pounds counted as 40 euros.
 */
class DashboardRevenueKeepsCurrenciesApartTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_dashboard_and_the_overview_count_only_money_in_the_gyms_own_currency(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-22 12:00:00'));
        Cache::flush();

        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        // Taken today on a plan priced in euros.
        Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'transaction_id' => null,
            'amount' => 40,
            'currency' => 'EUR',
            'status' => 'succeeded',
            'refund_amount' => 0,
            'processed_at' => now(),
        ]);
        // Taken today on a plan still priced in pounds, and a till sale in pounds.
        Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'transaction_id' => null,
            'amount' => 40,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'refund_amount' => 0,
            'processed_at' => now(),
        ]);
        Transaction::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => 'completed',
            'payment_status' => 'paid',
            'total_amount' => 15,
            'currency' => 'GBP',
            'completed_at' => now(),
        ]);
        // Ten pounds given back today from an older pound payment.
        Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'transaction_id' => null,
            'amount' => 30,
            'currency' => 'GBP',
            'status' => 'partially_refunded',
            'refund_amount' => 10,
            'refunded_at' => now(),
            'processed_at' => now()->subDays(20),
            'created_at' => now()->subDays(20),
        ]);
        // Still owed: 25 pounds and 12 euros.
        Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'transaction_id' => null,
            'amount' => 25,
            'currency' => 'GBP',
            'status' => 'pending',
            'refund_amount' => 0,
            'processed_at' => null,
        ]);
        Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'transaction_id' => null,
            'amount' => 12,
            'currency' => 'eur',
            'status' => 'pending',
            'refund_amount' => 0,
            'processed_at' => null,
        ]);

        $reporting = app(ReportingService::class);

        $stats = $reporting->getDashboardStats($gym->id);
        $this->assertEquals(40.00, (float) $stats['revenue_today']);
        $this->assertEquals(40.00, (float) $stats['revenue_this_month']);

        $momentum = $reporting->getRevenueMomentum($gym->id, 7);
        $this->assertEquals(40.00, collect($momentum['points'])->firstWhere('date', '2026-09-22')['current']);
        $this->assertEquals(40.00, $momentum['total']);

        $pulse = $reporting->getOwnerPulse($gym->id);
        $this->assertSame(2, $pulse['pending_payments_count']);
        $this->assertEquals(12.00, $pulse['pending_payments_amount']);

        // The other currency is still there when it is asked for by name.
        $this->assertEquals(45.00, ReportingService::netRevenueBetween($gym->id, today()->startOfDay(), today()->endOfDay(), 'GBP'));

        $overview = app(ReportsOverviewPayload::class)->build($gym->fresh(), ['preset' => '7d']);
        $this->assertSame('EUR', $overview['meta']['currency']);
        $this->assertEquals(40.00, collect($overview['kpis'])->firstWhere('key', 'revenue')['value']);
        $this->assertEquals(40.00, $overview['revenue_trend']['total']);
        $this->assertEquals(12.00, $overview['highlights']['outstanding']['value']);
        $this->assertEquals(12.00, array_sum($overview['highlights']['outstanding']['points']));

        Carbon::setTestNow();
    }
}
