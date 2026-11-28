<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * System Reports must never add dollars to pounds: it reports the currency
 * that took the most and names the ones it left out.
 */
class AdminSystemReportsCurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        $this->travelTo(Carbon::parse('2026-09-20 12:00:00'));
    }

    public function test_revenue_is_reported_in_one_currency_and_the_others_are_named(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $this->pay('USD', 10000, now()->subDay());
        $this->pay('GBP', 5000, now()->subDay());
        // Previous period: only the dollar payment may feed the trend.
        $this->pay('USD', 5000, now()->subDays(40));
        $this->pay('GBP', 9000, now()->subDays(40));

        $payload = $this->actingAs($admin)->getJson('/admin/reports/data')->assertOk()->json();

        $this->assertSame('USD', $payload['currency']);
        $this->assertSame(['GBP'], $payload['otherCurrencies']);

        $revenueKpi = collect($payload['kpis'])->firstWhere('key', 'totalRevenue');
        $this->assertEquals(10000.0, $revenueKpi['value']);
        $this->assertEquals(100.0, $revenueKpi['trendPct']);
        $this->assertEquals(10000.0, array_sum($revenueKpi['spark']));
        $this->assertEquals(10000.0, array_sum($payload['overview']['series']['revenue']));

        $this->assertEquals(10000.0, $payload['revenueOverview']['total']);
        $this->assertEquals(10000.0, array_sum(array_column($payload['revenueOverview']['daily'], 'amount')));
        $this->assertEquals(10000.0, array_sum(array_column($payload['revenueOverview']['categories'], 'amount')));
    }

    public function test_a_platform_with_no_pound_payments_is_not_labelled_as_pounds(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $this->pay('USD', 250, now()->subDay());

        $payload = $this->actingAs($admin)->getJson('/admin/reports/data')->assertOk()->json();

        $this->assertSame('USD', $payload['currency']);
        $this->assertSame([], $payload['otherCurrencies']);
        $this->assertEquals(250.0, collect($payload['kpis'])->firstWhere('key', 'totalRevenue')['value']);
    }

    public function test_export_names_the_currency_and_the_ones_left_out(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $this->pay('USD', 10000, now()->subDay());
        $this->pay('GBP', 5000, now()->subDay());

        $csv = $this->actingAs($admin)->get('/admin/reports/export')->assertOk()->streamedContent();

        $this->assertStringContainsString('"Total Revenue (USD)",10000', $csv);
        $this->assertStringContainsString('"Currencies not included",GBP', $csv);
        $this->assertStringNotContainsString('15000', $csv);
    }

    private function pay(string $currency, float $amount, Carbon $paidAt): void
    {
        Payment::factory()->succeeded()->create([
            'gym_id' => Gym::factory()->create(['subscription_status' => 'active'])->id,
            'currency' => $currency,
            'amount' => $amount,
            'refund_amount' => 0,
            'processed_at' => $paidAt,
        ]);
    }
}
