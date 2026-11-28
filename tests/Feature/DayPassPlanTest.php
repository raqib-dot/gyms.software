<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsPlansPayload;
use Tests\TestCase;

class DayPassPlanTest extends TestCase
{
    use RefreshDatabase, ReadsPlansPayload;

    private Gym $gym;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureGymHasCurrentPlan::class]);
        $this->travelTo(Carbon::parse('2026-09-08 10:00:00'));

        $this->gym = Gym::factory()->create(['currency' => 'GBP']);
        $this->owner = User::factory()->gymOwner()->create(['gym_id' => $this->gym->id]);
    }

    #[Test]
    public function the_plan_page_calls_a_per_session_plan_a_day_pass(): void
    {
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Day Pass',
            'price' => 8.00,
            'billing_period' => 'per_session',
            'commitment_type' => MembershipPlan::COMMITMENT_ONE_OFF,
            'is_active' => true,
            'is_visible' => true,
        ]);

        $payload = $this->plansPayload(
            $this->actingAs($this->owner)->get(route('memberships.index'))->assertOk()
        );

        $billingPeriods = [];
        foreach ($payload['formOptions']['billing_periods'] ?? [] as $option) {
            $billingPeriods[$option['value']] = $option['label'];
        }

        $commitmentTypes = [];
        foreach ($payload['formOptions']['commitment_types'] ?? [] as $option) {
            $commitmentTypes[$option['value']] = $option['label'];
        }

        // The two dropdowns the owner picks from.
        $this->assertSame('Day Pass & Single Session', $billingPeriods['per_session'] ?? null);
        $this->assertSame('Day Pass & Single Session — no renewal', $commitmentTypes['one_off'] ?? null);

        // The tag on the plan card, and the "Term" line under it.
        $row = $this->planRow($payload['board'], 'Day Pass');
        $this->assertNotNull($row);
        $this->assertSame('Day Pass & Single Session', $row['commitment']['label']);
        $this->assertSame('Day Pass & Single Session', $this->planTerms($row)['Term'] ?? null);

        $this->assertSame((int) $plan->id, (int) $row['id']);
    }

    #[Test]
    public function the_ampersand_survives_the_trip_to_the_browser(): void
    {
        MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Day Pass',
            'billing_period' => 'per_session',
            'commitment_type' => MembershipPlan::COMMITMENT_ONE_OFF,
        ]);

        $html = $this->actingAs($this->owner)
            ->get(route('memberships.index'))
            ->assertOk()
            ->getContent();

        // @json() hex-escapes the ampersand and JSON.parse puts it back. What
        // must never appear is a literal "&amp;", which would render as
        // "Day Pass &amp; Single Session" on the card.
        $this->assertStringNotContainsString('Day Pass &amp; Single Session', $html);
        $this->assertStringContainsString('Day Pass \u0026 Single Session', $html);
    }

    #[Test]
    public function a_day_pass_lasts_until_the_end_of_the_day_it_was_bought_not_24_hours(): void
    {
        // Bought at ten to closing time.
        $this->travelTo(Carbon::parse('2026-09-08 22:00:00'));

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Day Pass',
            'price' => 8.00,
            'billing_period' => 'per_session',
            'commitment_type' => MembershipPlan::COMMITMENT_ONE_OFF,
            'is_active' => true,
            'is_visible' => true,
        ]);

        $member = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'member',
        ]);

        $membership = app(MembershipService::class)->createMembership($member, $plan, [
            'payment_method' => 'cash',
        ]);

        // The pass covers the day it was bought and no part of the next one.
        $this->assertSame('2026-09-08', $membership->start_date->toDateString());
        $this->assertSame('2026-09-08', $membership->end_date->toDateString());

        // Still ninety minutes of gym left the same evening.
        $this->travelTo(Carbon::parse('2026-09-08 23:30:00'));
        $this->assertFalse($membership->fresh()->isExpired());

        // A 24-hour pass would still let them in here. This one must not.
        $this->travelTo(Carbon::parse('2026-09-09 00:30:00'));
        $this->assertTrue($membership->fresh()->isExpired());

        // And it is long dead the following evening, 24 hours on.
        $this->travelTo(Carbon::parse('2026-09-09 21:00:00'));
        $this->assertTrue($membership->fresh()->isExpired());
    }
}
