<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymReportExport;
use App\Models\GymReportSchedule;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReportsOverviewTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function overview_page_renders_the_react_payload(): void
    {
        $owner = $this->makeOwner();

        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);
        CheckIn::create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'check_in_method' => 'pin',
            'checked_in_at' => now()->subHour(),
            'status' => 'success',
            'is_valid' => true,
            'validation_status' => 'valid',
        ]);

        $response = $this->actingAs($owner)->get('/reports');

        $response->assertStatus(200)
            ->assertViewHas('reportsPayload')
            ->assertSee('reports-overview-root', false);

        $payload = $response->viewData('reportsPayload');

        $this->assertSame('Reports & Analytics', $payload['meta']['title']);
        $this->assertCount(6, $payload['kpis']);
        $this->assertSame(1, collect($payload['kpis'])->firstWhere('key', 'check_ins')['value']);
        $this->assertCount(30, $payload['revenue_trend']['points']);
        $this->assertCount(30, $payload['checkins_by_day']['points']);
        $this->assertArrayHasKey('membership_growth', $payload['highlights']);
        $this->assertCount(8, $payload['peak_hours']['buckets']);
    }

    #[Test]
    public function data_endpoint_honours_the_date_preset(): void
    {
        $owner = $this->makeOwner();

        $response = $this->actingAs($owner)->getJson('/reports/data?preset=7d');

        $response->assertStatus(200)
            ->assertJsonPath('filters.preset', '7d');

        $this->assertCount(7, $response->json('revenue_trend.points'));
    }

    #[Test]
    public function a_partly_refunded_till_sale_counts_what_was_kept(): void
    {
        $owner = $this->makeOwner();
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        // A 100 till sale with 10 given back: the sale's status moves to
        // partially_refunded and the refund sits on its payment row.
        $sale = Transaction::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'subtotal' => 100,
            'total_amount' => 100,
            'amount_due' => 0,
            'payment_status' => 'paid',
            'status' => 'partially_refunded',
            'completed_at' => now()->subDays(2),
        ]);
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'transaction_id' => $sale->id,
            'amount' => 100,
            'status' => 'succeeded',
            'payment_method' => 'card',
            'processed_at' => now()->subDays(2),
            'refund_amount' => 10,
            'refunded_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($owner)->getJson('/reports/data?preset=7d');

        $response->assertStatus(200);
        $this->assertEquals(90, collect($response->json('kpis'))->firstWhere('key', 'revenue')['value']);
        $this->assertEquals(90, $response->json('revenue_trend.total'));
    }

    #[Test]
    public function memberships_waiting_on_a_first_payment_are_not_counted_as_active_or_retained(): void
    {
        $owner = $this->makeOwner();
        $gymId = $owner->gym_id;
        $plan = MembershipPlan::create([
            'gym_id' => $gymId,
            'name' => 'Monthly',
            'price' => 30,
            'billing_period' => 'monthly',
        ]);

        // Two paid memberships from before the window, one cancelled inside it,
        // and two sign-ups that never paid: one due at the desk, one pending.
        $this->makeMembership($gymId, $plan->id, ['status' => Membership::STATUS_ACTIVE]);
        $this->makeMembership($gymId, $plan->id, [
            'status' => Membership::STATUS_CANCELLED,
            'cancelled_at' => now()->subDays(5),
        ]);
        $this->makeMembership($gymId, $plan->id, ['status' => Membership::STATUS_AWAITING_RECEPTION_PAYMENT]);
        $this->makeMembership($gymId, $plan->id, ['status' => Membership::STATUS_PENDING]);

        $response = $this->actingAs($owner)->getJson('/reports/data?preset=30d');

        $response->assertStatus(200);
        $this->assertSame(1, collect($response->json('kpis'))->firstWhere('key', 'active_memberships')['value']);
        $this->assertEquals(50.0, $response->json('highlights.retention.value'));
    }

    #[Test]
    public function the_plan_breakdown_leaves_out_memberships_that_ran_out_without_renewing(): void
    {
        $owner = $this->makeOwner();
        $gymId = $owner->gym_id;
        $plan = MembershipPlan::create([
            'gym_id' => $gymId,
            'name' => 'Monthly',
            'price' => 30,
            'billing_period' => 'monthly',
        ]);

        $this->makeMembership($gymId, $plan->id, ['status' => Membership::STATUS_ACTIVE]);
        // Paid cash for one month and never came back: still "active" in the
        // status column, since nothing expires it.
        $this->makeMembership($gymId, $plan->id, [
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => false,
            'end_date' => now()->subDays(10)->toDateString(),
        ]);

        $response = $this->actingAs($owner)->getJson('/reports/data?preset=30d');

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('membership_breakdown.total'));
        $this->assertSame(1, $response->json('membership_breakdown.items.0.count'));
    }

    #[Test]
    public function exporting_the_overview_csv_logs_the_export(): void
    {
        $owner = $this->makeOwner();

        $response = $this->actingAs($owner)->get('/reports/export/overview?format=csv&preset=7d');

        $response->assertStatus(200);
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));

        $this->assertDatabaseHas('gym_report_exports', [
            'gym_id' => $owner->gym_id,
            'user_id' => $owner->id,
            'report_type' => 'overview',
            'format' => 'csv',
        ]);
    }

    #[Test]
    public function a_report_schedule_can_be_created_toggled_and_deleted(): void
    {
        $owner = $this->makeOwner();

        $store = $this->actingAs($owner)->postJson('/reports/schedules', [
            'name' => 'Weekly Performance Summary',
            'report_type' => 'overview',
            'frequency' => 'weekly',
            'day_of_week' => 1,
            'send_at' => '07:00',
            'recipients' => ['owner@example.test'],
        ]);

        $store->assertStatus(200);

        $schedule = GymReportSchedule::withoutGymScope()->firstOrFail();
        $this->assertSame($owner->gym_id, $schedule->gym_id);
        $this->assertTrue($schedule->is_active);
        $this->assertNotNull($schedule->next_run_at);
        $this->assertSame(1, $schedule->next_run_at->copy()->setTimezone($schedule->timezone)->dayOfWeek);

        $this->actingAs($owner)->putJson("/reports/schedules/{$schedule->id}/toggle")->assertStatus(200);
        $this->assertFalse($schedule->fresh()->is_active);

        $this->actingAs($owner)->deleteJson("/reports/schedules/{$schedule->id}")->assertStatus(200);
        $this->assertDatabaseMissing('gym_report_schedules', ['id' => $schedule->id]);
    }

    #[Test]
    public function schedules_belonging_to_another_gym_are_not_reachable(): void
    {
        $owner = $this->makeOwner();
        $otherOwner = $this->makeOwner();

        $foreign = new GymReportSchedule([
            'name' => 'Other gym schedule',
            'report_type' => 'overview',
            'frequency' => 'daily',
            'send_at' => '07:00:00',
            'timezone' => 'UTC',
            'recipients' => ['other@example.test'],
            'is_active' => true,
        ]);
        $foreign->gym_id = $otherOwner->gym_id;
        $foreign->save();

        $this->actingAs($owner)->deleteJson("/reports/schedules/{$foreign->id}")->assertStatus(404);
        $this->assertDatabaseHas('gym_report_schedules', ['id' => $foreign->id]);
    }

    /**
     * A membership created 40 days ago, before the 30-day window opens.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function makeMembership(int $gymId, int $planId, array $attributes): Membership
    {
        $member = User::factory()->member()->create(['gym_id' => $gymId]);

        $membership = new Membership;
        $membership->forceFill(array_merge([
            'gym_id' => $gymId,
            'user_id' => $member->id,
            'membership_plan_id' => $planId,
            'start_date' => now()->subDays(40)->toDateString(),
            'created_at' => now()->subDays(40),
        ], $attributes))->save();

        return $membership;
    }

    private function makeOwner(): User
    {
        $package = GymPackage::query()->create([
            'code' => 'reports-overview-'.uniqid(),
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
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }
}
