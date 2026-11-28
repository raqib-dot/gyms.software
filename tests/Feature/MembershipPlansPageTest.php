<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsPlansPayload;
use Tests\TestCase;

class MembershipPlansPageTest extends TestCase
{
    use RefreshDatabase, ReadsPlansPayload;

    private const NOW = '2026-08-05 10:00:00';

    private Gym $gym;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureGymHasCurrentPlan::class]);
        $this->travelTo(Carbon::parse(self::NOW));

        $this->gym = Gym::factory()->create(['currency' => 'GBP']);
        $this->owner = User::factory()->gymOwner()->create(['gym_id' => $this->gym->id]);
    }

    #[Test]
    public function the_page_ships_every_plan_with_its_head_count_and_terms(): void
    {
        $plan = $this->plan([
            'name' => 'Iron Foundation',
            'description' => 'Core floor access.',
            'price' => 39.00,
            'joining_fee' => 29.00,
            'has_24_7_access' => false,
            'has_class_access' => true,
            'class_bookings_per_period' => 8,
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
        ]);

        $this->membership($plan, 'active');
        $this->membership($plan, 'active');
        $this->membership($plan, 'paused');
        $this->membership($plan, 'cancelled', ['cancelled_at' => Carbon::parse(self::NOW)->subDay()]);
        $this->membership($plan, 'pending');

        $response = $this->actingAs($this->owner)->get(route('memberships.index'))->assertOk();
        $payload = $this->plansPayload($response);
        $board = $payload['board'];

        $this->assertSame('Membership plans', $payload['meta']['title']);
        $this->assertTrue($payload['permissions']['manage']);

        $row = $this->planRow($board, 'Iron Foundation');
        $this->assertNotNull($row);
        $this->assertSame('£39.00', $row['price']['formatted']);
        $this->assertSame('month', $row['price']['cadence']);
        $this->assertSame('active', $row['status']['key']);
        $this->assertSame(3, $row['members']['live']);
        $this->assertSame(2, $row['members']['active']);
        $this->assertSame(1, $row['members']['paused']);
        $this->assertSame(1, $row['members']['pending']);
        $this->assertSame(1, $row['members']['cancelled']);

        $terms = $this->planTerms($row);
        $this->assertSame('Opening hours', $terms['Access']);
        $this->assertSame('12-month minimum, then monthly', $terms['Term']);
        $this->assertSame('£29.00', $terms['Joining fee']);
        $this->assertSame('Monthly', $terms['Billing']);
        $this->assertSame('Renews automatically', $terms['Renewal']);
        $this->assertSame('Unlimited', $terms['Visits']);

        $this->assertSame(['Members', 'Classes', 'Access'], array_column($row['stats'], 'label'));
        $this->assertSame(['3', '8', 'Std'], array_column($row['stats'], 'value'));
        $this->assertContains('Class access (8 per period)', $row['perks']);
    }

    #[Test]
    public function monthly_income_normalises_each_billing_period(): void
    {
        $monthly = $this->plan(['name' => 'Monthly', 'price' => 40.00, 'billing_period' => 'monthly']);
        $yearly = $this->plan(['name' => 'Yearly', 'price' => 240.00, 'billing_period' => 'yearly']);
        $dayPass = $this->plan(['name' => 'Day pass', 'price' => 10.00, 'billing_period' => 'per_session']);

        $this->membership($monthly, 'active');
        $this->membership($yearly, 'active');
        $this->membership($dayPass, 'active');

        $board = $this->board();

        // 40 a month, plus 240 a year spread over twelve months.
        $this->assertSame(40.0, (float) $this->planRow($board, 'Monthly')['income']['monthly']);
        $this->assertSame(20.0, (float) $this->planRow($board, 'Yearly')['income']['monthly']);
        // A one-off sale is not a recurring charge, so it is left out.
        $this->assertSame(0.0, (float) $this->planRow($board, 'Day pass')['income']['monthly']);

        $this->assertSame('£60.00', $this->planMetric($board, 'income')['value']);
        $this->assertSame('3', $this->planMetric($board, 'members')['value']);
        $this->assertSame('£20.00', $this->planMetric($board, 'average')['value']);
        $this->assertSame('3', $this->planMetric($board, 'plans')['value']);
    }

    #[Test]
    public function a_membership_is_counted_at_the_price_it_was_sold_at(): void
    {
        $plan = $this->plan(['name' => 'Standard', 'price' => 40.00]);

        $this->membership($plan, 'active', ['price_paid' => 25.00]);
        $this->membership($plan, 'active', ['price_paid' => 0]);

        $this->assertSame(65.0, (float) $this->planRow($this->board(), 'Standard')['income']['monthly']);
    }

    #[Test]
    public function retention_reads_the_joiners_who_are_at_least_ninety_days_in(): void
    {
        $plan = $this->plan(['name' => 'Standard']);
        $old = Carbon::parse(self::NOW)->subDays(200);

        $this->membership($plan, 'active', ['start_date' => $old]);
        $this->membership($plan, 'active', ['start_date' => $old]);
        $this->membership($plan, 'active', ['start_date' => $old]);
        $this->membership($plan, 'cancelled', [
            'start_date' => $old,
            'cancelled_at' => Carbon::parse(self::NOW)->subDays(10),
        ]);
        // Joined last week, so still too new to say anything about.
        $this->membership($plan, 'active', ['start_date' => Carbon::parse(self::NOW)->subDays(7)]);

        $row = $this->planRow($this->board(), 'Standard');

        $this->assertSame(75, $row['performance']['retention']['value']);
        $this->assertSame(4, $row['performance']['retention']['sample']);
    }

    #[Test]
    public function retention_stays_empty_until_someone_is_ninety_days_in(): void
    {
        $plan = $this->plan(['name' => 'Standard']);
        $this->membership($plan, 'active', ['start_date' => Carbon::parse(self::NOW)->subDays(5)]);

        $this->assertNull($this->planRow($this->board(), 'Standard')['performance']['retention']);
    }

    #[Test]
    public function the_member_trend_counts_who_was_on_the_plan_at_each_month_end(): void
    {
        $plan = $this->plan(['name' => 'Standard']);

        $this->membership($plan, 'active', ['start_date' => Carbon::parse('2026-01-10')]);
        $this->membership($plan, 'active', ['start_date' => Carbon::parse('2026-07-10')]);

        $row = $this->planRow($this->board(), 'Standard');
        $points = $row['performance']['trend']['points'];

        $this->assertCount(6, $points);
        $this->assertSame(['Mar 2026', 'Apr 2026', 'May 2026', 'Jun 2026', 'Jul 2026', 'Aug 2026'], array_column($points, 'label'));
        $this->assertSame([1, 1, 1, 1, 2, 2], array_column($points, 'value'));
        $this->assertSame(1, $row['performance']['trend']['change']);
    }

    #[Test]
    public function the_member_trend_shows_every_month_once_on_the_31st(): void
    {
        // Counting back from 31 Mar gave "3 Mar" for February and "1 Dec"
        // for November: Feb and Nov went missing, Mar and Dec came twice.
        $this->travelTo(Carbon::parse('2026-03-31 10:00:00'));

        $plan = $this->plan(['name' => 'Standard']);
        $this->membership($plan, 'active', ['start_date' => Carbon::parse('2026-02-15')]);

        $points = $this->planRow($this->board(), 'Standard')['performance']['trend']['points'];

        $this->assertSame(['Oct 2025', 'Nov 2025', 'Dec 2025', 'Jan 2026', 'Feb 2026', 'Mar 2026'], array_column($points, 'label'));
        $this->assertSame([0, 0, 0, 0, 1, 1], array_column($points, 'value'));
    }

    #[Test]
    public function the_income_share_and_the_biggest_plan_read_the_same_figures(): void
    {
        $big = $this->plan(['name' => 'Big', 'price' => 30.00]);
        $small = $this->plan(['name' => 'Small', 'price' => 10.00]);

        $this->membership($big, 'active');
        $this->membership($big, 'active');
        $this->membership($big, 'active');
        $this->membership($small, 'active');

        $board = $this->board();

        // 90 of 100 a month.
        $this->assertSame(90, $this->planRow($board, 'Big')['performance']['share']['value']);
        $this->assertSame(10, $this->planRow($board, 'Small')['performance']['share']['value']);

        $this->assertSame('Big', $board['top']['name']);
        $this->assertSame('3 members', $board['top']['members_label']);
        $this->assertSame('£90.00', $board['top']['income']);

        $bars = collect($board['breakdown']['bars'])->keyBy('name');
        $this->assertSame(75, $bars['Big']['members']['percent']);
        $this->assertSame('£90.00', $bars['Big']['income']['label']);
    }

    #[Test]
    public function search_and_the_filters_narrow_the_list(): void
    {
        $this->plan(['name' => 'Off Peak', 'billing_period' => 'weekly', 'is_active' => true]);
        $this->plan(['name' => 'Retired Tier', 'billing_period' => 'monthly', 'is_active' => false]);

        $board = $this->board(['search' => 'off']);
        $this->assertSame(['Off Peak'], array_column($board['plans'], 'name'));
        $this->assertSame(2, $board['total']);
        $this->assertSame(1, $board['showing']);

        $this->assertSame(
            ['Retired Tier'],
            array_column($this->board(['status' => 'inactive'])['plans'], 'name')
        );
        $this->assertSame(
            ['Off Peak'],
            array_column($this->board(['billing' => 'weekly'])['plans'], 'name')
        );
    }

    #[Test]
    public function the_data_endpoint_answers_the_same_board_as_json(): void
    {
        $this->plan(['name' => 'Standard']);

        $this->actingAs($this->owner)
            ->getJson(route('memberships.plans.data'))
            ->assertOk()
            ->assertJsonPath('plans.0.name', 'Standard')
            ->assertJsonPath('filters.sort', 'order');
    }

    #[Test]
    public function editing_a_plan_answers_json_and_records_what_changed(): void
    {
        $plan = $this->plan(['name' => 'Standard', 'price' => 30.00]);

        $this->actingAs($this->owner)
            ->putJson(route('memberships.plans.update', $plan), [
                'name' => 'Standard',
                'price' => 35.00,
                'billing_period' => 'monthly',
            ])
            ->assertOk()
            ->assertJsonPath('tone', 'success');

        $this->assertSame('35.00', $plan->fresh()->price);

        $change = $this->board()['changes'][0];
        $this->assertSame('Standard', $change['plan_name']);
        $this->assertSame('Price £30.00 → £35.00', $change['headline']);
        $this->assertSame($this->owner->first_name.' '.$this->owner->last_name, $change['actor']);
    }

    #[Test]
    public function the_page_can_edit_a_plan_by_spoofing_put_in_a_json_body(): void
    {
        $plan = $this->plan(['name' => 'Standard', 'price' => 30.00, 'is_active' => true]);

        $this->actingAs($this->owner)
            ->postJson(route('memberships.plans.update', $plan), [
                '_method' => 'PUT',
                'name' => 'Standard',
                'price' => 30.00,
                'billing_period' => 'monthly',
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('tone', 'success');

        $this->assertFalse((bool) $plan->fresh()->is_active);
    }

    #[Test]
    public function copying_a_plan_keeps_the_settings_but_leaves_it_switched_off(): void
    {
        $plan = $this->plan([
            'name' => 'Standard',
            'price' => 30.00,
            'has_24_7_access' => true,
            'is_active' => true,
            'is_visible' => true,
            'is_featured' => true,
        ]);

        $this->actingAs($this->owner)
            ->postJson(route('memberships.plans.duplicate', $plan))
            ->assertOk();

        $copy = MembershipPlan::where('gym_id', $this->gym->id)->where('name', 'Standard (copy)')->first();

        $this->assertNotNull($copy);
        $this->assertSame('30.00', $copy->price);
        $this->assertTrue((bool) $copy->has_24_7_access);
        $this->assertFalse((bool) $copy->is_active);
        $this->assertFalse((bool) $copy->is_visible);
        $this->assertFalse((bool) $copy->is_featured);
        $this->assertNotSame($plan->uuid, $copy->uuid);

        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => MembershipPlan::class,
            'auditable_id' => $copy->id,
            'event' => AuditLog::EVENT_CREATED,
        ]);
    }

    #[Test]
    public function a_plan_from_another_gym_cannot_be_copied(): void
    {
        $otherGym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create(['gym_id' => $otherGym->id]);

        $this->actingAs($this->owner)
            ->postJson(route('memberships.plans.duplicate', $plan))
            ->assertNotFound();
    }

    #[Test]
    public function reordering_answers_json_and_moves_the_plan(): void
    {
        $first = $this->plan(['name' => 'First', 'display_order' => 0]);
        $second = $this->plan(['name' => 'Second', 'display_order' => 1]);

        $this->actingAs($this->owner)
            ->postJson(route('memberships.plans.reorder', $second), ['direction' => 'up'])
            ->assertOk();

        $this->assertSame(0, (int) $second->fresh()->display_order);
        $this->assertSame(1, (int) $first->fresh()->display_order);

        $board = $this->board();
        $this->assertSame(['Second', 'First'], array_column($board['plans'], 'name'));
        $this->assertFalse($board['plans'][0]['can_move_up']);
        $this->assertTrue($board['plans'][0]['can_move_down']);
    }

    #[Test]
    public function staff_without_finance_rights_cannot_open_the_plans_page(): void
    {
        // The page shows the gym's monthly income per plan, so it needs the
        // finance ability.
        $receptionist = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'receptionist',
        ]);

        $this->actingAs($receptionist)->get(route('memberships.index'))->assertForbidden();
    }

    // -----------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function plan(array $attributes = []): MembershipPlan
    {
        return MembershipPlan::factory()->create(array_merge([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            'is_visible' => true,
            'is_featured' => false,
            'has_class_access' => false,
            'features' => null,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function membership(MembershipPlan $plan, string $status, array $attributes = []): Membership
    {
        return Membership::factory()->create(array_merge([
            'gym_id' => $this->gym->id,
            'membership_plan_id' => $plan->id,
            'status' => $status,
            'start_date' => Carbon::parse(self::NOW)->subDays(30),
            'price_paid' => 0,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function board(array $query = []): array
    {
        return $this->actingAs($this->owner)
            ->getJson(route('memberships.plans.data', $query))
            ->assertOk()
            ->json();
    }
}
