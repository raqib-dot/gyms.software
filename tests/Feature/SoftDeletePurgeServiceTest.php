<?php

namespace Tests\Feature;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\SoftDeletePurgeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SoftDeletePurgeServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_deleted_plan_with_live_members_is_kept_and_so_are_the_members(): void
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $paused = Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'status' => 'paused',
        ]);
        $plan->delete();

        $counts = app(SoftDeletePurgeService::class)->purgeAllSoftDeletedRows();

        $this->assertArrayNotHasKey('membership_plans', $counts);
        $this->assertSoftDeleted('membership_plans', ['id' => $plan->id]);
        $this->assertDatabaseHas('memberships', ['id' => $paused->id, 'deleted_at' => null]);
    }

    public function test_a_deleted_plan_a_member_is_booked_to_change_to_is_kept(): void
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

        app(SoftDeletePurgeService::class)->purgeAllSoftDeletedRows();

        $this->assertSoftDeleted('membership_plans', ['id' => $nextPlan->id]);
        $this->assertDatabaseHas('memberships', ['id' => $membership->id, 'pending_plan_id' => $nextPlan->id]);
    }

    public function test_a_deleted_plan_whose_memberships_are_also_deleted_goes_in_one_run(): void
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $unused = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $deletedMembership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'status' => 'cancelled',
        ]);
        $deletedMembership->delete();
        $plan->delete();
        $unused->delete();

        $counts = app(SoftDeletePurgeService::class)->purgeAllSoftDeletedRows();

        $this->assertSame(2, $counts['membership_plans'] ?? null);
        $this->assertSame(1, $counts['memberships'] ?? null);
        $this->assertDatabaseMissing('membership_plans', ['id' => $plan->id]);
        $this->assertDatabaseMissing('membership_plans', ['id' => $unused->id]);
        $this->assertDatabaseMissing('memberships', ['id' => $deletedMembership->id]);
    }

    public function test_the_count_matches_what_the_purge_will_delete(): void
    {
        $gym = Gym::factory()->create();

        // Kept: a live membership still points at it.
        $kept = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $kept->id,
            'status' => 'active',
        ]);
        $kept->delete();

        // Goes: its only membership is deleted too, and that goes first.
        $withDeletedMember = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $withDeletedMember->id,
            'status' => 'cancelled',
        ])->delete();
        $withDeletedMember->delete();

        // Goes: nothing points at it.
        MembershipPlan::factory()->create(['gym_id' => $gym->id])->delete();

        $service = app(SoftDeletePurgeService::class);
        $preview = $service->countAllSoftDeletedRows();

        $this->assertSame(2, $preview['membership_plans'] ?? null);
        // Same numbers per table (the purge runs memberships first, so the order differs).
        $this->assertEquals($preview, $service->purgeAllSoftDeletedRows());

        // After the purge the preview is empty, so the admin does not think it failed.
        $this->assertSame([], $service->countAllSoftDeletedRows());
        $this->assertSoftDeleted('membership_plans', ['id' => $kept->id]);
    }

    public function test_the_admin_purge_button_keeps_live_members_on_a_deleted_plan(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $active = Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
        ]);
        $plan->delete();

        $this->actingAs($admin)
            ->post(route('admin.settings.purge-soft-deletes'), ['confirm_text' => 'PURGE'])
            ->assertRedirect(route('admin.settings.index'));

        $this->assertDatabaseHas('memberships', ['id' => $active->id, 'deleted_at' => null]);
        $this->assertSoftDeleted('membership_plans', ['id' => $plan->id]);
    }

    public function test_a_deleted_class_type_with_sessions_keeps_them_and_their_attendance(): void
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);

        // Deleting a class type only removes its upcoming sessions, so past
        // ones stay under the deleted type.
        $withHistory = GymClass::factory()->create(['gym_id' => $gym->id]);
        $past = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $withHistory->id,
            'starts_at' => now()->subDays(40),
            'ends_at' => now()->subDays(40)->addHour(),
        ]);
        $attended = ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $past->id,
            'user_id' => $member->id,
            'status' => 'attended',
        ]);
        $withHistory->delete();

        // Goes: its only session is deleted too, and that goes first.
        $onlyDeletedSessions = GymClass::factory()->create(['gym_id' => $gym->id]);
        ClassSchedule::factory()->create(['gym_id' => $gym->id, 'gym_class_id' => $onlyDeletedSessions->id])->delete();
        $onlyDeletedSessions->delete();

        // Goes: nothing points at it.
        $unused = GymClass::factory()->create(['gym_id' => $gym->id]);
        $unused->delete();

        $service = app(SoftDeletePurgeService::class);
        $preview = $service->countAllSoftDeletedRows();
        $this->assertSame(2, $preview['gym_classes'] ?? null);

        $counts = $service->purgeAllSoftDeletedRows();

        $this->assertSame(2, $counts['gym_classes'] ?? null);
        $this->assertSoftDeleted('gym_classes', ['id' => $withHistory->id]);
        $this->assertDatabaseHas('class_schedules', ['id' => $past->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('class_bookings', ['id' => $attended->id, 'status' => 'attended']);
        $this->assertDatabaseMissing('gym_classes', ['id' => $unused->id]);
        $this->assertDatabaseMissing('gym_classes', ['id' => $onlyDeletedSessions->id]);
    }

    public function test_deleted_users_go_with_their_files(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $photo = "member-photos/{$gym->id}/photo_1.jpg";
        $otherGymLogo = 'gyms/'.Gym::factory()->create()->id.'/logo-dark.png';
        Storage::disk('local')->put($photo, 'x');
        Storage::disk('local')->put($otherGymLogo, 'x');
        DB::table('users')->where('id', $member->id)->update(['photo_path' => $photo]);
        $member->delete();

        // A CSV import can point a photo path at another gym's file.
        $imported = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        DB::table('users')->where('id', $imported->id)->update(['photo_path' => $otherGymLogo]);
        $imported->delete();

        $service = app(SoftDeletePurgeService::class);
        $this->assertSame(2, $service->countAllSoftDeletedRows()['users'] ?? null);

        $counts = $service->purgeAllSoftDeletedRows();

        $this->assertSame(2, $counts['users'] ?? null);
        $this->assertNull(User::withTrashed()->withoutGlobalScopes()->find($member->id));
        Storage::disk('local')->assertMissing($photo);
        Storage::disk('local')->assertExists($otherGymLogo);
    }
}
