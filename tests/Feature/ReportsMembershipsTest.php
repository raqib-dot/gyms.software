<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReportsMembershipsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function memberships_page_renders_the_react_payload(): void
    {
        $this->withoutVite();

        $owner = $this->makeOwner();
        $plan = $this->makePlan($owner->gym_id, 'Standard', 50);

        $this->makeMembership($owner->gym_id, $plan->id, [
            'status' => 'active',
            'start_date' => now()->subMonths(2)->toDateString(),
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);

        $response = $this->actingAs($owner)->get('/reports/memberships');

        $response->assertStatus(200)
            ->assertViewHas('membershipPayload')
            ->assertSee('membership-report-root', false);

        $payload = $response->viewData('membershipPayload');

        $this->assertSame('Membership Report', $payload['meta']['title']);
        $this->assertCount(6, $payload['kpis']);
        $this->assertSame(1, collect($payload['kpis'])->firstWhere('key', 'active')['value']);
        $this->assertSame(1, collect($payload['kpis'])->firstWhere('key', 'renewals_due')['value']);
        $this->assertSame(50.0, (float) collect($payload['kpis'])->firstWhere('key', 'mrr')['value']);
        $this->assertSame(1, $payload['status_breakdown']['total']);
        $this->assertSame('Standard', $payload['plans']['items'][0]['name']);
        $this->assertCount(1, $payload['upcoming_renewals']['items']);
    }

    #[Test]
    public function data_endpoint_honours_filters_and_counts_the_window(): void
    {
        $owner = $this->makeOwner();
        $standard = $this->makePlan($owner->gym_id, 'Standard', 50);
        $premium = $this->makePlan($owner->gym_id, 'Premium', 90);

        // Two joins this window (one per plan), one cancellation on Standard.
        $this->makeMembership($owner->gym_id, $standard->id, [
            'status' => 'active',
            'created_at' => now()->subDays(2),
        ]);
        $this->makeMembership($owner->gym_id, $premium->id, [
            'status' => 'active',
            'created_at' => now()->subDays(3),
        ]);
        $this->makeMembership($owner->gym_id, $standard->id, [
            'status' => 'cancelled',
            'created_at' => now()->subDays(40),
            'cancelled_at' => now()->subDay(),
        ]);

        $all = $this->actingAs($owner)->getJson('/reports/memberships/data?preset=7d');

        $all->assertStatus(200)->assertJsonPath('filters.preset', '7d');
        $this->assertCount(7, $all->json('growth.points'));
        $this->assertSame(2, collect($all->json('kpis'))->firstWhere('key', 'new')['value']);
        $this->assertSame(1, collect($all->json('kpis'))->firstWhere('key', 'cancelled')['value']);

        $filtered = $this->actingAs($owner)
            ->getJson('/reports/memberships/data?preset=7d&plan='.$premium->id);

        $this->assertSame(1, collect($filtered->json('kpis'))->firstWhere('key', 'new')['value']);
        $this->assertSame(0, collect($filtered->json('kpis'))->firstWhere('key', 'cancelled')['value']);
        $this->assertSame(90.0, (float) collect($filtered->json('kpis'))->firstWhere('key', 'mrr')['value']);
        $this->assertCount(1, $filtered->json('plans.items'));
        $this->assertSame('Premium', $filtered->json('plans.items.0.name'));
    }

    #[Test]
    public function a_long_paused_membership_does_not_show_as_an_mrr_drop(): void
    {
        $owner = $this->makeOwner();
        $plan = $this->makePlan($owner->gym_id, 'Standard', 30);

        foreach ([1, 2] as $ignored) {
            $this->makeMembership($owner->gym_id, $plan->id, [
                'status' => 'active',
                'created_at' => now()->subDays(90),
            ]);
        }
        // Paused long before either window: it earns nothing now and earned
        // nothing at the end of the previous period.
        $this->makeMembership($owner->gym_id, $plan->id, [
            'status' => 'paused',
            'paused_at' => now()->subDays(60),
            'created_at' => now()->subDays(90),
        ]);

        $response = $this->actingAs($owner)->getJson('/reports/memberships/data?preset=7d');

        $response->assertStatus(200);
        $mrr = collect($response->json('kpis'))->firstWhere('key', 'mrr');
        $this->assertSame(60.0, (float) $mrr['value']);
        $this->assertSame('flat', $mrr['delta']['direction']);
        $this->assertStringNotContainsString(
            'Recurring revenue',
            collect($response->json('insights'))->pluck('title')->implode(' | ')
        );
    }

    #[Test]
    public function a_membership_paused_this_period_shows_as_an_mrr_drop(): void
    {
        $owner = $this->makeOwner();
        $plan = $this->makePlan($owner->gym_id, 'Standard', 30);

        foreach ([1, 2] as $ignored) {
            $this->makeMembership($owner->gym_id, $plan->id, [
                'status' => 'active',
                'created_at' => now()->subDays(90),
            ]);
        }
        $this->makeMembership($owner->gym_id, $plan->id, [
            'status' => 'paused',
            'paused_at' => now()->subDays(2),
            'created_at' => now()->subDays(90),
        ]);

        $response = $this->actingAs($owner)->getJson('/reports/memberships/data?preset=7d');

        $response->assertStatus(200);
        $mrr = collect($response->json('kpis'))->firstWhere('key', 'mrr');
        $this->assertSame(60.0, (float) $mrr['value']);
        $this->assertSame('down', $mrr['delta']['direction']);
        $this->assertEquals(33.3, $mrr['delta']['pct']);
    }

    #[Test]
    public function a_staff_refund_comes_off_membership_revenue_once(): void
    {
        $owner = $this->makeOwner();
        $plan = $this->makePlan($owner->gym_id, 'Standard', 50);
        $membership = $this->makeMembership($owner->gym_id, $plan->id);

        $payment = Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $membership->user_id,
            'membership_id' => $membership->id,
            'amount' => 50,
            'status' => 'succeeded',
            'payment_method' => 'cash',
            'payment_provider' => 'cash',
            'payment_type' => 'one_time',
            'processed_at' => now()->subDays(2),
            'refund_amount' => 0,
            'refunded_at' => null,
        ]);

        // Real staff refund path: sets refund_amount on the original row and
        // writes a negative ledger row for the same 20.
        app(PaymentService::class)->refundPaymentRecord($payment, 20, 'Partial refund', $owner);

        $response = $this->actingAs($owner)->getJson('/reports/memberships/data?preset=7d');

        $response->assertStatus(200);
        // 50 taken, 20 given back: 30 from the one member, not 10.
        $this->assertEquals(30, $response->json('stats.avg_revenue_per_member.value'));
    }

    #[Test]
    public function status_filter_narrows_the_breakdown(): void
    {
        $owner = $this->makeOwner();
        $plan = $this->makePlan($owner->gym_id, 'Standard', 50);

        $this->makeMembership($owner->gym_id, $plan->id, ['status' => 'active']);
        $this->makeMembership($owner->gym_id, $plan->id, ['status' => 'paused']);

        $response = $this->actingAs($owner)->getJson('/reports/memberships/data?status=paused');

        $response->assertStatus(200)->assertJsonPath('filters.status', 'paused');
        $this->assertSame(1, $response->json('status_breakdown.total'));
        $this->assertSame('paused', $response->json('status_breakdown.items.0.key'));
    }

    #[Test]
    public function a_membership_that_ran_out_without_renewing_is_not_counted_as_active(): void
    {
        $owner = $this->makeOwner();
        $plan = $this->makePlan($owner->gym_id, 'Standard', 30);

        // Three current members: two paid cash for a term still running, one rebills.
        foreach ([1, 2] as $ignored) {
            $this->makeMembership($owner->gym_id, $plan->id, [
                'auto_renew' => false,
                'end_date' => now()->addDays(10)->toDateString(),
                'created_at' => now()->subDays(20),
            ]);
        }
        $this->makeMembership($owner->gym_id, $plan->id, ['created_at' => now()->subDays(20)]);

        // Two paid for one month and never came back. Nothing expires them,
        // so their status still says active.
        foreach ([1, 2] as $ignored) {
            $this->makeMembership($owner->gym_id, $plan->id, [
                'auto_renew' => false,
                'start_date' => now()->subDays(70)->toDateString(),
                'end_date' => now()->subDays(40)->toDateString(),
                'created_at' => now()->subDays(70),
            ]);
        }

        $response = $this->actingAs($owner)->getJson('/reports/memberships/data?preset=7d');

        $response->assertStatus(200);
        $kpis = collect($response->json('kpis'));
        $statuses = collect($response->json('status_breakdown.items'))->pluck('count', 'key');

        $this->assertSame(3, $kpis->firstWhere('key', 'active')['value']);
        $this->assertSame(3, $response->json('plans.active_total'));
        $this->assertSame(3, $response->json('plans.items.0.active'));
        $this->assertSame(90.0, (float) $response->json('plans.mrr_total'));
        $this->assertSame(90.0, (float) $kpis->firstWhere('key', 'mrr')['value']);
        $this->assertSame(3, $statuses['active']);
        $this->assertSame(2, $statuses['lapsed']);
        $this->assertSame(5, $response->json('status_breakdown.total'));
        $this->assertSame(3, $response->json('mix.total'));
        $this->assertEquals(33.3, $response->json('stats.auto_renew_share.value'));
    }

    #[Test]
    public function a_rebilling_membership_past_its_end_date_still_counts_on_its_plan(): void
    {
        $owner = $this->makeOwner();
        $plan = $this->makePlan($owner->gym_id, 'Standard', 30);

        // A contract that rolled on after its minimum term: still charged.
        $this->makeMembership($owner->gym_id, $plan->id, [
            'auto_renew' => true,
            'start_date' => now()->subDays(400)->toDateString(),
            'end_date' => now()->subDays(35)->toDateString(),
            'created_at' => now()->subDays(400),
        ]);

        $response = $this->actingAs($owner)->getJson('/reports/memberships/data?preset=7d');

        $response->assertStatus(200);
        $statuses = collect($response->json('status_breakdown.items'))->pluck('count', 'key');

        $this->assertSame(1, $response->json('plans.active_total'));
        $this->assertSame(30.0, (float) $response->json('plans.mrr_total'));
        $this->assertSame(1, $statuses['active']);
        $this->assertArrayNotHasKey('lapsed', $statuses->all());
    }

    #[Test]
    public function retention_does_not_blame_the_window_for_a_membership_that_ended_the_day_before(): void
    {
        $owner = $this->makeOwner();
        $plan = $this->makePlan($owner->gym_id, 'Standard', 30);

        foreach ([1, 2, 3] as $ignored) {
            $this->makeMembership($owner->gym_id, $plan->id, ['created_at' => now()->subDays(40)]);
        }
        // Last day was the day before the 7-day window opened.
        $this->makeMembership($owner->gym_id, $plan->id, [
            'auto_renew' => false,
            'end_date' => today()->subDays(7)->toDateString(),
            'created_at' => now()->subDays(40),
        ]);

        $response = $this->actingAs($owner)->getJson('/reports/memberships/data?preset=7d');

        $response->assertStatus(200);
        $this->assertEquals(100.0, $response->json('stats.retention.value'));
    }

    #[Test]
    public function retention_counts_a_member_who_joined_the_day_before_the_window(): void
    {
        $owner = $this->makeOwner();
        $plan = $this->makePlan($owner->gym_id, 'Standard', 30);

        foreach ([1, 2, 3] as $ignored) {
            $this->makeMembership($owner->gym_id, $plan->id, ['created_at' => now()->subDays(40)]);
        }
        $this->makeMembership($owner->gym_id, $plan->id, [
            'status' => 'cancelled',
            'created_at' => now()->subDays(40),
            'cancelled_at' => now()->subDays(2),
        ]);
        // Joined during the day before the window opened: there when it
        // opened and still there, so part of both counts.
        $this->makeMembership($owner->gym_id, $plan->id, [
            'created_at' => today()->subDays(7)->setTime(10, 0),
        ]);

        $response = $this->actingAs($owner)->getJson('/reports/memberships/data?preset=7d');

        $response->assertStatus(200);
        // Five were running when the window opened and four still are.
        $this->assertEquals(80.0, $response->json('stats.retention.value'));
    }

    #[Test]
    public function previous_period_churn_counts_a_member_who_joined_the_day_before_it(): void
    {
        $owner = $this->makeOwner();
        $plan = $this->makePlan($owner->gym_id, 'Standard', 30);

        $this->makeMembership($owner->gym_id, $plan->id, ['created_at' => now()->subDays(40)]);
        // Joined the day before the previous 7 days began and cancelled in
        // them: one of two members left, not one of one.
        $this->makeMembership($owner->gym_id, $plan->id, [
            'status' => 'cancelled',
            'created_at' => today()->subDays(14)->setTime(10, 0),
            'cancelled_at' => today()->subDays(10)->setTime(12, 0),
        ]);

        $response = $this->actingAs($owner)->getJson('/reports/memberships/data?preset=7d');

        $response->assertStatus(200);
        $churn = collect($response->json('kpis'))->firstWhere('key', 'churn');

        $this->assertEquals(0.0, $churn['value']);
        $this->assertEquals(50.0, $churn['delta']['pct']);
        $this->assertSame('down', $churn['delta']['direction']);
    }

    #[Test]
    public function exporting_the_memberships_csv_logs_the_export(): void
    {
        $owner = $this->makeOwner();

        $response = $this->actingAs($owner)->get('/reports/export/memberships?format=csv&preset=7d');

        $response->assertStatus(200);
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));

        $this->assertDatabaseHas('gym_report_exports', [
            'gym_id' => $owner->gym_id,
            'user_id' => $owner->id,
            'report_type' => 'memberships',
            'format' => 'csv',
        ]);
    }

    #[Test]
    public function the_memberships_csv_shows_what_each_member_pays(): void
    {
        $owner = $this->makeOwner();
        $plan = $this->makePlan($owner->gym_id, 'Standard', 50);

        // One member on a discount, one on the plan's price.
        $discounted = $this->makeMembership($owner->gym_id, $plan->id, ['price_paid' => 35]);
        $this->makeMembership($owner->gym_id, $plan->id, ['price_paid' => 0]);

        $response = $this->actingAs($owner)->get('/reports/export/memberships?format=csv&preset=7d');
        $response->assertStatus(200);

        $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", (string) $response->streamedContent()))));
        $header = array_shift($rows);
        $emailAt = array_search('Email', $header, true);
        $priceAt = array_search('Price', $header, true);

        $prices = collect($rows)->mapWithKeys(fn ($row) => [$row[$emailAt] => $row[$priceAt]]);

        // The discount shows, not the plan's 50.00.
        $this->assertSame('35.00', $prices[$discounted->user->email]);
        $this->assertEqualsCanonicalizing(['35.00', '50.00'], $prices->values()->all());
    }

    private function makeOwner(): User
    {
        $package = GymPackage::query()->create([
            'code' => 'reports-memberships-'.uniqid(),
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

    private function makePlan(int $gymId, string $name, float $price): MembershipPlan
    {
        return MembershipPlan::create([
            'gym_id' => $gymId,
            'name' => $name,
            'price' => $price,
            'billing_period' => 'monthly',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeMembership(int $gymId, int $planId, array $attributes = []): Membership
    {
        $member = User::factory()->member()->create(['gym_id' => $gymId]);

        $membership = new Membership(array_merge([
            'gym_id' => $gymId,
            'user_id' => $member->id,
            'membership_plan_id' => $planId,
            'status' => 'active',
            'start_date' => now()->toDateString(),
        ], $attributes));
        $membership->save();

        // created_at is guarded against mass assignment; set it directly.
        if (isset($attributes['created_at'])) {
            $membership->created_at = $attributes['created_at'];
            $membership->save();
        }

        return $membership;
    }
}
