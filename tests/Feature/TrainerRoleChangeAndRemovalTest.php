<?php

namespace Tests\Feature;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\User;
use App\Notifications\ClassAttendanceNotification;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What happens to a coach's classes when the owner changes their role or
 * removes them, and whether the coach hears who came to their class.
 */
class TrainerRoleChangeAndRemovalTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $owner;

    private User $coach;

    private GymClass $gymClass;

    protected function setUp(): void
    {
        parent::setUp();

        $package = GymPackage::query()->create([
            'code' => 'trainer-role-'.uniqid(),
            'name' => 'Classes package',
            'description' => 'Classes-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['classes_enabled' => true],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        // Session times are the gym's clock time; build them in that zone.
        TenantContext::applyGymTimezoneByGymId((int) $this->gym->id);

        $this->owner = User::factory()->gymOwner()->create([
            'gym_id' => $this->gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->coach = User::factory()->trainer()->create([
            'gym_id' => $this->gym->id,
            'first_name' => 'Amber',
            'last_name' => 'Hale',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->gymClass = GymClass::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Morning Spin',
            'is_active' => true,
            'default_trainer_id' => $this->coach->id,
        ]);
    }

    #[Test]
    public function a_coach_made_manager_can_stay_on_a_session_while_staff_edit_it(): void
    {
        $session = $this->classSession(now()->addDays(3)->setTime(10, 0), ['trainer_id' => $this->coach->id]);
        $this->coach->update(['role' => User::ROLE_GYM_MANAGER]);

        $response = $this->actingAs($this->owner)
            ->putJson(route('classes.schedules.update', $session), [
                'date' => $session->starts_at->format('Y-m-d'),
                'start_time' => '10:00',
                'duration_minutes' => 60,
                'trainer_id' => $this->coach->id,
                'max_capacity' => 12,
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Session updated.');

        $this->assertSame($this->coach->id, (int) $session->fresh()->trainer_id);
        $this->assertSame(12, (int) $session->fresh()->max_capacity);

        // The form lists them, so it no longer shows "Unassigned" for them.
        $this->assertContains(
            $this->coach->id,
            array_column($response->json('payload.editOptions.trainers'), 'id')
        );

        // Someone new who is not a coach still cannot be put on it.
        $frontDesk = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_GYM_FRONT_DESK,
        ]);

        $this->actingAs($this->owner)
            ->putJson(route('classes.schedules.update', $session), [
                'date' => $session->starts_at->format('Y-m-d'),
                'start_time' => '10:00',
                'duration_minutes' => 60,
                'trainer_id' => $frontDesk->id,
                'max_capacity' => 12,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('trainer_id');
    }

    #[Test]
    public function a_class_type_keeps_its_default_instructor_after_a_role_change(): void
    {
        $this->coach->update(['role' => User::ROLE_GYM_FRONT_DESK]);

        $this->actingAs($this->owner)
            ->putJson(route('classes.update', $this->gymClass), [
                'name' => 'Morning Spin',
                'default_trainer_id' => $this->coach->id,
                'duration_minutes' => 45,
                'max_capacity' => 20,
                'color' => '#3B82F6',
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Class type updated successfully.');

        $this->assertSame($this->coach->id, (int) $this->gymClass->fresh()->default_trainer_id);
        $this->assertSame(20, (int) $this->gymClass->fresh()->max_capacity);
    }

    #[Test]
    public function removing_a_coach_takes_them_off_upcoming_classes_but_not_past_ones(): void
    {
        $otherCoach = User::factory()->trainer()->create([
            'gym_id' => $this->gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $upcoming = $this->classSession(now()->addDays(2)->setTime(9, 0), ['trainer_id' => $this->coach->id]);
        $covering = $this->classSession(now()->addDays(4)->setTime(9, 0), [
            'trainer_id' => $otherCoach->id,
            'substitute_trainer_id' => $this->coach->id,
            'is_substitute' => true,
        ]);
        $past = $this->classSession(now()->subDays(2)->setTime(9, 0), ['trainer_id' => $this->coach->id]);

        $this->actingAs($this->owner)
            ->deleteJson(route('settings.staff.remove', $this->coach))
            ->assertOk()
            ->assertJson([
                'tone' => 'success',
                'message' => 'Staff member removed. 1 upcoming class now has no coach.',
            ]);

        $this->assertSoftDeleted('users', ['id' => $this->coach->id]);
        $this->assertNull($upcoming->fresh()->trainer_id);

        // Their cover ends, and the regular coach takes the class again.
        $this->assertSame($otherCoach->id, (int) $covering->fresh()->trainer_id);
        $this->assertNull($covering->fresh()->substitute_trainer_id);
        $this->assertFalse((bool) $covering->fresh()->is_substitute);

        // A class that already happened keeps the record of who taught it.
        $this->assertSame($this->coach->id, (int) $past->fresh()->trainer_id);

        // New sessions of the class type no longer start with them as coach.
        $this->assertNull($this->gymClass->fresh()->default_trainer_id);
    }

    #[Test]
    public function the_coach_hears_when_staff_mark_attendance_but_not_about_their_own_marks(): void
    {
        Notification::fake();

        $session = $this->classSession(now()->subMinutes(10), ['trainer_id' => $this->coach->id]);
        $attended = $this->booking($session);
        $missed = $this->booking($session);
        $markedByCoach = $this->booking($session);

        $this->actingAs($this->owner)
            ->postJson(route('classes.bookings.check-in', $attended))
            ->assertOk();

        $this->actingAs($this->owner)
            ->postJson(route('classes.bookings.no-show', $missed))
            ->assertOk();

        Notification::assertSentTo(
            $this->coach,
            ClassAttendanceNotification::class,
            fn (ClassAttendanceNotification $notification) => $notification->booking->is($attended)
                && $notification->status === 'attended'
        );
        Notification::assertSentTo(
            $this->coach,
            ClassAttendanceNotification::class,
            fn (ClassAttendanceNotification $notification) => $notification->booking->is($missed)
                && $notification->status === 'no_show'
        );

        $this->actingAs($this->coach)
            ->postJson(route('classes.bookings.check-in', $markedByCoach))
            ->assertOk();

        Notification::assertSentToTimes($this->coach, ClassAttendanceNotification::class, 2);
        $this->assertSame('attended', $markedByCoach->fresh()->status);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function classSession(Carbon $startsAt, array $attributes = []): ClassSchedule
    {
        return ClassSchedule::factory()->create(array_merge([
            'gym_id' => $this->gym->id,
            'gym_class_id' => $this->gymClass->id,
            'trainer_id' => null,
            'substitute_trainer_id' => null,
            'is_substitute' => false,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHour(),
            'duration_minutes' => 60,
            'max_capacity' => 10,
            'status' => 'scheduled',
        ], $attributes));
    }

    private function booking(ClassSchedule $session): ClassBooking
    {
        return ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $session->id,
            'user_id' => User::factory()->member()->create(['gym_id' => $this->gym->id])->id,
            'status' => 'confirmed',
        ]);
    }
}
