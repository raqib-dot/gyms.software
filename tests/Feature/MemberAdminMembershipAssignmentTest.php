<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MemberAdminMembershipAssignmentTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function edit_form_preselects_the_members_current_active_plan(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'date_of_birth' => now()->subYears(29)->toDateString(),
        ]);

        $activePlan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'price' => 39.99,
        ]);
        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $activePlan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'cash',
            'price_paid' => $activePlan->price,
            'start_date' => now()->subDays(7)->toDateString(),
            'end_date' => now()->addDays(21)->toDateString(),
        ]);

        $response = $this->actingAs($owner)
            ->get(route('members.edit', $member));

        $response->assertOk();
        $payload = $response->viewData('memberEditPayload');
        $this->assertSame((string) $activePlan->id, $payload['form']['membership_plan_id']);
        $this->assertTrue($payload['membership']['hasActive']);
    }

    #[Test]
    public function creating_a_member_with_a_plan_assigns_an_active_membership_and_records_zero_admin_payment(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'price' => 49.99,
        ]);

        $this->actingAs($owner);

        $email = 'member.create.plan@example.com';

        $response = $this->post(route('members.store'), [
            'first_name' => 'New',
            'last_name' => 'Member',
            'email' => $email,
            'date_of_birth' => now()->subYears(24)->toDateString(),
            'membership_plan_id' => $plan->id,
            'transactional_consent' => '1',
        ]);

        $member = User::query()
            ->where('gym_id', $gym->id)
            ->where('role', 'member')
            ->where('email', $email)
            ->first();

        $this->assertNotNull($member);

        $membership = $member->activeMembership()->first();
        $this->assertNotNull($membership);
        $this->assertSame((int) $plan->id, (int) $membership->membership_plan_id);
        $this->assertSame(Membership::STATUS_ACTIVE, (string) $membership->status);

        $response->assertRedirect(route('members.show', $member));

        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'membership_id' => $membership->id,
            'user_id' => $member->id,
            'payment_method' => 'cash',
            'status' => 'succeeded',
            'amount' => '0.00',
        ]);
    }

    #[Test]
    public function editing_a_member_without_active_membership_assigns_selected_plan_as_active_and_logs_zero_payment(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'date_of_birth' => now()->subYears(27)->toDateString(),
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'price' => 39.99,
        ]);

        $this->actingAs($owner);

        $response = $this->put(route('members.update', $member), [
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'date_of_birth' => $member->date_of_birth?->format('Y-m-d'),
            'membership_plan_id' => $plan->id,
        ]);

        $response->assertRedirect(route('members.show', $member));

        $membership = $member->fresh()->activeMembership;
        $this->assertNotNull($membership);
        $this->assertSame((int) $plan->id, (int) $membership->membership_plan_id);
        $this->assertSame(Membership::STATUS_ACTIVE, (string) $membership->status);

        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'membership_id' => $membership->id,
            'user_id' => $member->id,
            'payment_method' => 'cash',
            'status' => 'succeeded',
            'amount' => '0.00',
        ]);
    }

    #[Test]
    public function changing_an_existing_active_membership_plan_logs_a_zero_admin_payment(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'date_of_birth' => now()->subYears(31)->toDateString(),
        ]);
        $oldPlan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'price' => 29.99,
        ]);
        $newPlan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'price' => 59.99,
        ]);

        $existingMembership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $oldPlan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'cash',
            'price_paid' => $oldPlan->price,
            'start_date' => now()->subDays(10)->toDateString(),
            'end_date' => now()->addDays(20)->toDateString(),
        ]);

        $this->actingAs($owner);

        $response = $this->put(route('members.update', $member), [
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'date_of_birth' => $member->date_of_birth?->format('Y-m-d'),
            'membership_plan_id' => $newPlan->id,
        ]);

        $response->assertRedirect(route('members.show', $member));

        $existingMembership->refresh();
        $this->assertSame((int) $newPlan->id, (int) $existingMembership->membership_plan_id);
        $this->assertSame(Membership::STATUS_ACTIVE, (string) $existingMembership->status);

        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'membership_id' => $existingMembership->id,
            'user_id' => $member->id,
            'payment_method' => 'cash',
            'status' => 'succeeded',
            'amount' => '0.00',
        ]);
    }
}
