<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\MembershipPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The public plan list needs no login. It returned whole plan rows, so
 * anyone could read how many members sat on each plan next to its price.
 */
class PublicMembershipPlansApiTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_public_plan_list_does_not_show_member_counts_or_internal_fields(): void
    {
        $gym = Gym::factory()->create();
        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Gold',
            'price' => 45,
            'is_active' => true,
            'is_visible' => true,
            'max_members' => 200,
            'current_member_count' => 137,
            'allows_linked_gym_access' => true,
            'linked_gym_access_gym_ids' => [$gym->id],
        ]);

        $response = $this->getJson('/api/public/membership-plans?gym_id='.$gym->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Gold')
            ->assertJsonPath('data.0.price', '45.00')
            ->assertJsonPath('data.0.currency', 'GBP');

        $plan = $response->json('data.0');

        foreach ([
            'current_member_count',
            'max_members',
            'linked_gym_access_gym_ids',
            'gym_id',
            'uuid',
            'renewal_collection',
            'created_at',
            'updated_at',
            'deleted_at',
        ] as $field) {
            $this->assertArrayNotHasKey($field, $plan, $field.' is not for the public');
        }
    }

    #[Test]
    public function the_public_plan_list_is_rate_limited(): void
    {
        $gym = Gym::factory()->create();

        $this->getJson('/api/public/membership-plans?gym_id='.$gym->id)
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit');
    }
}
