<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsPlansPayload;
use Tests\TestCase;

/**
 * Activate/Deactivate on the Plans page is a one-field action. It used to send
 * the plan's whole form from the page as it was when it loaded, so a price
 * changed in another tab since then was put back by the click. The button now
 * posts to its own route, which writes is_active and nothing else.
 */
class PlanActiveToggleKeepsOtherEditsTest extends TestCase
{
    use RefreshDatabase, ReadsPlansPayload;

    private Gym $gym;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureGymHasCurrentPlan::class]);
        $this->travelTo(Carbon::parse('2026-10-03 10:00:00'));

        $this->gym = Gym::factory()->create(['currency' => 'GBP']);
        $this->owner = User::factory()->gymOwner()->create(['gym_id' => $this->gym->id]);
    }

    #[Test]
    public function deactivating_from_a_page_loaded_before_a_price_change_keeps_the_new_price(): void
    {
        $plan = $this->plan(['price' => 30.00, 'joining_fee' => 10.00, 'has_epos_discount' => true, 'epos_discount_percentage' => 15]);

        // Tab A: the page as it loaded, price 30.00.
        $staleRow = $this->pageRow($plan);
        $this->assertSame('30.00', number_format((float) $staleRow['form']['price'], 2));

        // Tab B: someone else puts the price up and marks the plan women only.
        $plan->update(['price' => 35.00, 'joining_fee' => 0, 'audience' => 'women']);

        // Tab A: the Deactivate click, as resources/js/plans/index.jsx sends it.
        $this->actingAs($this->owner)
            ->postJson($staleRow['urls']['active'], ['is_active' => ! $staleRow['form']['is_active']])
            ->assertOk()
            ->assertJsonPath('tone', 'success')
            ->assertJsonPath('message', 'Standard is now inactive.');

        $fresh = $plan->fresh();
        $this->assertFalse((bool) $fresh->is_active);
        $this->assertSame('35.00', $fresh->price);
        $this->assertSame('0.00', number_format((float) $fresh->joining_fee, 2));
        $this->assertSame('women', $fresh->audience);
        $this->assertTrue((bool) $fresh->has_epos_discount);
        $this->assertSame('15.00', number_format((float) $fresh->epos_discount_percentage, 2));

        $audit = AuditLog::query()
            ->where('auditable_type', MembershipPlan::class)
            ->where('auditable_id', $plan->id)
            ->where('event', AuditLog::EVENT_UPDATED)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(['is_active'], array_keys((array) $audit->new_values));
    }

    #[Test]
    public function activating_switches_the_plan_back_on(): void
    {
        $plan = $this->plan(['is_active' => false]);

        $this->actingAs($this->owner)
            ->postJson(route('memberships.plans.active', $plan), ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('message', 'Standard is now active.');

        $this->assertTrue((bool) $plan->fresh()->is_active);
    }

    #[Test]
    public function the_toggle_needs_to_be_told_which_way_to_switch(): void
    {
        $plan = $this->plan();

        $this->actingAs($this->owner)
            ->postJson(route('memberships.plans.active', $plan), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('is_active');

        $this->assertTrue((bool) $plan->fresh()->is_active);
    }

    #[Test]
    public function another_gyms_plan_cannot_be_switched(): void
    {
        $other = MembershipPlan::factory()->create([
            'gym_id' => Gym::factory()->create()->id,
            'is_active' => true,
        ]);

        $this->actingAs($this->owner)
            ->postJson(route('memberships.plans.active', $other), ['is_active' => false])
            ->assertNotFound();

        $this->assertTrue((bool) $other->fresh()->is_active);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function plan(array $attributes = []): MembershipPlan
    {
        return MembershipPlan::factory()->create(array_merge([
            'gym_id' => $this->gym->id,
            'name' => 'Standard',
            'price' => 30.00,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'commitment_type' => 'rolling',
            'renewal_collection' => 'member_choice',
            'audience' => 'anyone',
            'is_active' => true,
            'is_visible' => true,
        ], $attributes));
    }

    /**
     * @return array<string, mixed>
     */
    private function pageRow(MembershipPlan $plan): array
    {
        $payload = $this->plansPayload($this->actingAs($this->owner)->get(route('memberships.index'))->assertOk());
        $row = $this->planRow($payload['board'], $plan->name);
        $this->assertNotNull($row);

        return $row;
    }
}
