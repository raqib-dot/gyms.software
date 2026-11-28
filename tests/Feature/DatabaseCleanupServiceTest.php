<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\DatabaseCleanupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseCleanupServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_keeps_a_deleted_plan_that_still_has_memberships(): void
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        $paused = Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'status' => 'paused',
        ]);

        $plan->delete();
        DB::table('membership_plans')->where('id', $plan->id)->update(['deleted_at' => now()->subDays(60)]);

        $counts = app(DatabaseCleanupService::class)->cleanupGym((int) $gym->id, 30);

        $this->assertArrayNotHasKey('membership_plans', $counts);
        $this->assertDatabaseHas('memberships', ['id' => $paused->id, 'deleted_at' => null]);
        $this->assertNotNull(MembershipPlan::withTrashed()->find($plan->id));
    }

    public function test_it_keeps_a_deleted_plan_whose_only_membership_is_still_inside_retention(): void
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        $recentlyDeleted = Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'status' => 'cancelled',
        ]);
        $recentlyDeleted->delete();

        $plan->delete();
        DB::table('membership_plans')->where('id', $plan->id)->update(['deleted_at' => now()->subDays(60)]);

        $counts = app(DatabaseCleanupService::class)->cleanupGym((int) $gym->id, 30);

        $this->assertArrayNotHasKey('membership_plans', $counts);
        $this->assertNotNull(Membership::withTrashed()->find($recentlyDeleted->id));
    }

    public function test_it_still_purges_a_deleted_plan_with_no_memberships(): void
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        $plan->delete();
        DB::table('membership_plans')->where('id', $plan->id)->update(['deleted_at' => now()->subDays(60)]);

        $counts = app(DatabaseCleanupService::class)->cleanupGym((int) $gym->id, 30);

        $this->assertSame(1, $counts['membership_plans'] ?? null);
        $this->assertNull(MembershipPlan::withTrashed()->find($plan->id));
    }

    public function test_it_keeps_audit_entries_a_purged_user_carried_out(): void
    {
        $gym = Gym::factory()->create();
        $staff = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_front_desk']);
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);

        $log = AuditLog::create([
            'gym_id' => $gym->id,
            'user_id' => $staff->id,
            'auditable_type' => User::class,
            'auditable_id' => $member->id,
            'event' => AuditLog::EVENT_UPDATED,
            'notes' => 'Refund issued',
        ]);

        $staff->delete();
        DB::table('users')->where('id', $staff->id)->update(['deleted_at' => now()->subDays(60)]);

        $counts = app(DatabaseCleanupService::class)->cleanupGym((int) $gym->id, 30);

        $this->assertSame(1, $counts['users'] ?? null);
        $this->assertNull(User::withTrashed()->find($staff->id));
        $this->assertDatabaseHas('audit_logs', ['id' => $log->id, 'user_id' => null, 'notes' => 'Refund issued']);
    }

    public function test_it_keeps_a_deleted_plan_a_membership_is_booked_to_change_to(): void
    {
        $gym = Gym::factory()->create();
        $currentPlan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $nextPlan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $currentPlan->id,
            'status' => 'active',
        ]);
        DB::table('memberships')->where('id', $membership->id)->update(['pending_plan_id' => $nextPlan->id]);

        $nextPlan->delete();
        DB::table('membership_plans')->where('id', $nextPlan->id)->update(['deleted_at' => now()->subDays(60)]);

        $counts = app(DatabaseCleanupService::class)->cleanupGym((int) $gym->id, 30);

        $this->assertArrayNotHasKey('membership_plans', $counts);
        $this->assertNotNull(MembershipPlan::withTrashed()->find($nextPlan->id));
        $this->assertDatabaseHas('memberships', ['id' => $membership->id, 'pending_plan_id' => $nextPlan->id]);
    }

    public function test_it_keeps_a_deleted_plan_a_membership_moved_away_from(): void
    {
        $gym = Gym::factory()->create();
        $oldPlan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $currentPlan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $currentPlan->id,
            'status' => 'active',
        ]);
        DB::table('memberships')->where('id', $membership->id)->update(['previous_plan_id' => $oldPlan->id]);

        $oldPlan->delete();
        DB::table('membership_plans')->where('id', $oldPlan->id)->update(['deleted_at' => now()->subDays(60)]);

        app(DatabaseCleanupService::class)->cleanupGym((int) $gym->id, 30);

        $this->assertNotNull(MembershipPlan::withTrashed()->find($oldPlan->id));
        $this->assertDatabaseHas('memberships', ['id' => $membership->id, 'previous_plan_id' => $oldPlan->id]);
    }

    /**
     * In production the cleanup runs inside a gym owner's request, where the tenant scope
     * narrows AuditLog, MembershipPlan and Membership queries to the current gym.
     */
    public function test_it_behaves_the_same_inside_the_gyms_tenant_scope(): void
    {
        $gym = Gym::factory()->create();
        $linkedGym = Gym::factory()->create();
        [$plan, $paused, $staff, $log, $logInLinkedGym] = $this->seedPlanMembershipAndStaffAudit($gym, $linkedGym);

        app()->instance('current_gym', $gym);

        $counts = app(DatabaseCleanupService::class)->cleanupGym((int) $gym->id, 30);

        $this->assertArrayNotHasKey('membership_plans', $counts);
        $this->assertSame(1, $counts['users'] ?? null);

        app()->forgetInstance('current_gym');

        $this->assertNotNull(MembershipPlan::withTrashed()->find($plan->id));
        $this->assertDatabaseHas('memberships', ['id' => $paused->id, 'deleted_at' => null]);
        $this->assertNull(User::withTrashed()->find($staff->id));
        $this->assertDatabaseHas('audit_logs', ['id' => $log->id, 'user_id' => null]);
        // A row the purged account wrote at another gym must not keep pointing at it either.
        $this->assertDatabaseHas('audit_logs', ['id' => $logInLinkedGym->id, 'user_id' => null]);
    }

    public function test_the_owner_cleanup_page_keeps_plans_members_and_history(): void
    {
        $gym = Gym::factory()->create();
        $linkedGym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id, 'approved_at' => now()]);
        [$plan, $paused, $staff, $log] = $this->seedPlanMembershipAndStaffAudit($gym, $linkedGym);

        // Only the billing gate is skipped; the tenant scope middleware still runs.
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class)
            ->actingAs($owner)
            ->post(route('settings.database-cleanup.run'), ['retention_days' => 30])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertNotNull(MembershipPlan::withTrashed()->find($plan->id));
        $this->assertDatabaseHas('memberships', ['id' => $paused->id, 'deleted_at' => null]);
        $this->assertNull(User::withTrashed()->find($staff->id));
        $this->assertDatabaseHas('audit_logs', ['id' => $log->id, 'user_id' => null]);
    }

    /**
     * @return array{0: MembershipPlan, 1: Membership, 2: User, 3: AuditLog, 4: AuditLog}
     */
    private function seedPlanMembershipAndStaffAudit(Gym $gym, Gym $linkedGym): array
    {
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $paused = Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'status' => 'paused',
        ]);
        $plan->delete();
        DB::table('membership_plans')->where('id', $plan->id)->update(['deleted_at' => now()->subDays(60)]);

        $staff = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_front_desk']);
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $log = AuditLog::create([
            'gym_id' => $gym->id,
            'user_id' => $staff->id,
            'auditable_type' => User::class,
            'auditable_id' => $member->id,
            'event' => AuditLog::EVENT_UPDATED,
            'notes' => 'Refund issued',
        ]);
        $logInLinkedGym = AuditLog::create([
            'gym_id' => $linkedGym->id,
            'user_id' => $staff->id,
            'auditable_type' => User::class,
            'auditable_id' => $member->id,
            'event' => AuditLog::EVENT_UPDATED,
            'notes' => 'Covered a shift',
        ]);

        $staff->delete();
        DB::table('users')->where('id', $staff->id)->update(['deleted_at' => now()->subDays(60)]);

        return [$plan, $paused, $staff, $log, $logInLinkedGym];
    }
}
