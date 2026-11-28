<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\User;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MembershipManagementTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function user_can_pause_membership()
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
        ]);

        $this->actingAs($owner);

        $response = $this->post(route('memberships.pause', $membership), [
            'resume_date' => now()->addDays(7)->format('Y-m-d'),
            'reason' => 'Vacation',
        ]);

        $response->assertRedirect()
                 ->assertSessionHas('success');

        $membership->refresh();
        $this->assertEquals('paused', $membership->status);
    }

    #[Test]
    public function user_can_resume_paused_membership()
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'status' => 'paused',
        ]);

        $this->actingAs($owner);

        $response = $this->post(route('memberships.resume', $membership));

        $response->assertRedirect()
                 ->assertSessionHas('success');

        $membership->refresh();
        $this->assertEquals('active', $membership->status);
    }

    #[Test]
    public function user_can_cancel_membership()
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
        ]);

        $this->actingAs($owner);

        $response = $this->post(route('memberships.cancel', $membership), [
            'reason' => 'Moving away',
            'immediate' => true,
        ]);

        $response->assertRedirect()
                 ->assertSessionHas('success');

        $membership->refresh();
        $this->assertEquals('cancelled', $membership->status);
    }

    #[Test]
    public function contract_membership_cannot_be_cancelled_before_minimum_term(): void
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => now()->subMonths(3)->startOfDay(),
        ]);

        $this->actingAs($owner);

        $response = $this->from(route('memberships.show', $membership))
            ->post(route('memberships.cancel', $membership), [
                'reason' => 'Need to stop',
                'immediate' => true,
            ]);

        $response->assertRedirect(route('memberships.show', $membership))
            ->assertSessionHas('error', 'Minimum term has not been met');

        $membership->refresh();
        $this->assertEquals('active', $membership->status);
    }

    #[Test]
    public function user_can_update_membership_plan()
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
        ]);
        $newPlan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($owner);

        $response = $this->post(route('memberships.change-plan', $membership), [
            'new_plan_id' => $newPlan->id,
            'immediate' => true,
        ]);

        $response->assertRedirect()
                 ->assertSessionHas('success');

        $membership->refresh();
        $this->assertEquals($newPlan->id, $membership->membership_plan_id);
    }

    #[Test]
    public function membership_pause_requires_future_resume_date()
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
        ]);

        $this->actingAs($owner);

        $response = $this->post(route('memberships.pause', $membership), [
            'resume_date' => now()->subDay()->format('Y-m-d'), // Past date
            'reason' => 'Test',
        ]);

        $response->assertRedirect()
                 ->assertSessionHas('error');

        $membership->refresh();
        $this->assertEquals('active', $membership->status);
    }

    #[Test]
    public function membership_cancel_requires_reason()
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
        ]);

        $this->actingAs($owner);

        $response = $this->post(route('memberships.cancel', $membership), [
            'reason' => '',
            'immediate' => true,
        ]);

        $response->assertRedirect()
                 ->assertSessionHas('error');

        $membership->refresh();
        $this->assertEquals('active', $membership->status);
    }

    #[Test]
    public function user_can_view_membership_details()
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($owner);

        $response = $this->get(route('memberships.show', $membership));

        // The page is React: the controller hands the blade a JSON payload
        // (membershipShowPayload) rather than the model.
        $response->assertStatus(200)
                 ->assertViewHas('membershipShowPayload', fn (array $payload): bool => data_get($payload, 'membership.number') === (string) $membership->membership_number);
    }

    #[Test]
    public function deleting_a_membership_also_deletes_the_member_profile_when_it_is_their_only_membership()
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
        ]);

        $this->actingAs($owner);

        $response = $this->delete(route('memberships.destroy', $membership));

        $response->assertRedirect()
                 ->assertSessionHas('success');

        $this->assertSoftDeleted('memberships', ['id' => $membership->id]);
        $this->assertSoftDeleted('users', ['id' => $member->id]);
    }

    #[Test]
    public function deleting_one_of_multiple_memberships_does_not_delete_the_member_profile()
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $planA = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $planB = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        $membershipA = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $planA->id,
        ]);

        $membershipB = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $planB->id,
        ]);

        $this->actingAs($owner);

        $response = $this->delete(route('memberships.destroy', $membershipA));

        $response->assertRedirect()
                 ->assertSessionHas('success');

        $this->assertSoftDeleted('memberships', ['id' => $membershipA->id]);

        // Member should still exist (not soft deleted) because they have another membership.
        $this->assertDatabaseHas('users', [
            'id' => $member->id,
            'deleted_at' => null,
        ]);

        $this->assertDatabaseHas('memberships', [
            'id' => $membershipB->id,
            'deleted_at' => null,
        ]);
    }

    private function createGymWithPlan(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'membership-management-' . uniqid(),
            'name' => 'Membership Management',
            'description' => 'Membership management package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        return Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);
    }
}
