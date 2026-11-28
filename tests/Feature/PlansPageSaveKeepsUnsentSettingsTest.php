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
 * The Plans page sends a plan's whole form back on every save and on every
 * Activate/Deactivate click. A save must change only what the owner changed:
 * trainer access is not on the form, and linked access that is off must stay
 * stored as null rather than turning into an empty list.
 *
 * The bodies below are what resources/js/plans/services/planForm.js
 * toRequestBody() builds from the page's own form values. The client half is
 * tests/js/plans-request-body.test.mjs.
 */
class PlansPageSaveKeepsUnsentSettingsTest extends TestCase
{
    use RefreshDatabase, ReadsPlansPayload;

    private Gym $gym;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureGymHasCurrentPlan::class]);
        $this->travelTo(Carbon::parse('2026-09-26 15:30:00'));

        $this->gym = Gym::factory()->create(['currency' => 'GBP']);
        $this->owner = User::factory()->gymOwner()->create(['gym_id' => $this->gym->id]);
    }

    #[Test]
    public function deactivating_a_plan_changes_only_whether_it_is_active(): void
    {
        $plan = $this->trainerPlan();

        $this->actingAs($this->owner)
            ->putJson(route('memberships.plans.update', $plan), $this->pageBody($plan, ['is_active' => false]))
            ->assertOk()
            ->assertJsonPath('tone', 'success');

        $fresh = $plan->fresh();
        $this->assertFalse((bool) $fresh->is_active);
        $this->assertTrue((bool) $fresh->has_trainer_access);
        $this->assertSame(4, (int) $fresh->trainer_sessions_per_period);
        $this->assertNull($fresh->getRawOriginal('linked_gym_access_gym_ids'));

        $audit = AuditLog::query()
            ->where('auditable_type', MembershipPlan::class)
            ->where('auditable_id', $plan->id)
            ->where('event', AuditLog::EVENT_UPDATED)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(['is_active'], array_keys((array) $audit->new_values));
    }

    #[Test]
    public function saving_an_unchanged_plan_keeps_trainer_access_and_a_null_linked_list(): void
    {
        $plan = $this->trainerPlan();

        $this->actingAs($this->owner)
            ->putJson(route('memberships.plans.update', $plan), $this->pageBody($plan))
            ->assertOk();

        $fresh = $plan->fresh();
        $this->assertTrue((bool) $fresh->has_trainer_access);
        $this->assertSame(4, (int) $fresh->trainer_sessions_per_period);
        $this->assertNull($fresh->getRawOriginal('linked_gym_access_gym_ids'));
    }

    #[Test]
    public function switching_linked_access_off_clears_a_stored_gym_list(): void
    {
        $plan = $this->trainerPlan([
            'allows_linked_gym_access' => true,
            'linked_gym_access_gym_ids' => [$this->gym->id],
        ]);

        $this->actingAs($this->owner)
            ->putJson(route('memberships.plans.update', $plan), $this->pageBody($plan, [
                'allows_linked_gym_access' => false,
            ]))
            ->assertOk();

        $fresh = $plan->fresh();
        $this->assertFalse((bool) $fresh->allows_linked_gym_access);
        $this->assertNull($fresh->getRawOriginal('linked_gym_access_gym_ids'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function trainerPlan(array $attributes = []): MembershipPlan
    {
        return MembershipPlan::factory()->create(array_merge([
            'gym_id' => $this->gym->id,
            'name' => 'Iron Performance',
            'price' => 59.00,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'commitment_type' => 'rolling',
            'renewal_collection' => 'member_choice',
            'is_active' => true,
            'is_visible' => true,
            'is_featured' => false,
            'has_class_access' => false,
            'has_trainer_access' => true,
            'trainer_sessions_per_period' => 4,
            'allows_linked_gym_access' => false,
            'linked_gym_access_gym_ids' => null,
            'features' => null,
        ], $attributes));
    }

    /**
     * The request body the page sends for this plan: its form values from the
     * page payload, with the same clean-up toRequestBody() applies.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function pageBody(MembershipPlan $plan, array $changes = []): array
    {
        $payload = $this->plansPayload($this->actingAs($this->owner)->get(route('memberships.index'))->assertOk());
        $row = $this->planRow($payload['board'], $plan->name);
        $this->assertNotNull($row);

        $body = array_merge($row['form'], $changes);

        // The form never carries trainer access, so the page never sends it.
        $this->assertArrayNotHasKey('has_trainer_access', $body);
        $this->assertArrayNotHasKey('trainer_sessions_per_period', $body);

        if (!$body['allows_linked_gym_access']) {
            $body['linked_gym_access_gym_ids'] = [];
        }

        foreach ([
            'joining_fee', 'billing_interval', 'duration_days', 'minimum_contract_months',
            'class_bookings_per_period', 'visit_limit_per_period', 'max_access_per_day',
            'epos_discount_percentage',
        ] as $field) {
            if (($body[$field] ?? '') === '') {
                $body[$field] = null;
            }
        }

        $body['description'] = trim((string) $body['description']) !== '' ? trim((string) $body['description']) : null;
        $body['price'] = (float) $body['price'];

        return $body;
    }
}
