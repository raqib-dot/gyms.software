<?php

namespace Tests\Feature;

use App\Events\ClassAttendanceRecorded;
use App\Listeners\SendTrainerClassAttendanceNotification;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\User;
use App\Notifications\ClassReminderNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The schedule form offers "Unassigned", so a session can have no trainer.
 * Every place that asks for the session's trainer must cope with that.
 */
class ClassScheduleUnassignedTrainerTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function session_page_opens_for_a_session_with_no_trainer(): void
    {
        [$gym, $staff, $gymClass] = $this->createGymStaffAndClass();
        $schedule = $this->unassignedSession($gym, $gymClass);

        $this->actingAs($staff);

        $response = $this->get(route('classes.show-schedule', $schedule))->assertStatus(200);

        $payload = $this->scheduleShowPayload($response);
        $this->assertNull($payload['trainer']);
        $this->assertNull($payload['editOptions']['trainerId']);
    }

    #[Test]
    public function saving_a_session_without_a_trainer_returns_the_updated_page(): void
    {
        [$gym, $staff, $gymClass] = $this->createGymStaffAndClass();
        $schedule = $this->unassignedSession($gym, $gymClass);
        $schedule->update(['trainer_id' => $staff->id]);

        $this->actingAs($staff);

        // Choosing "Unassigned" in the edit modal sends no trainer_id.
        $this->putJson(route('classes.schedules.update', $schedule), [
            'date' => $schedule->starts_at->format('Y-m-d'),
            'start_time' => '07:15',
            'duration_minutes' => 60,
            'max_capacity' => 3,
        ])
            ->assertStatus(200)
            ->assertJsonPath('message', 'Session updated.')
            ->assertJsonPath('payload.trainer', null);

        $this->assertNull($schedule->fresh()->trainer_id);
    }

    #[Test]
    public function class_reminder_names_the_trainer_as_tba_when_nobody_is_assigned(): void
    {
        [$gym, , $gymClass] = $this->createGymStaffAndClass();
        $schedule = $this->unassignedSession($gym, $gymClass);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $booking = ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'status' => 'confirmed',
        ]);

        $notification = new ClassReminderNotification($booking->fresh());

        $this->assertSame('TBA', $notification->toArray($member)['trainer_name']);
        $this->assertStringContainsString(
            'Instructor: TBA',
            implode("\n", $notification->toMail($member)->introLines)
        );
    }

    #[Test]
    public function attendance_listener_skips_a_session_with_no_trainer(): void
    {
        Notification::fake();

        [$gym, , $gymClass] = $this->createGymStaffAndClass();
        $schedule = $this->unassignedSession($gym, $gymClass);
        $booking = ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'status' => 'attended',
        ]);

        (new SendTrainerClassAttendanceNotification())
            ->handle(new ClassAttendanceRecorded($booking, 'attended'));

        Notification::assertNothingSent();
    }

    private function unassignedSession(Gym $gym, GymClass $gymClass): ClassSchedule
    {
        $startsAt = now()->addDays(3)->setTime(10, 0);

        return ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'trainer_id' => null,
            'substitute_trainer_id' => null,
            'is_substitute' => false,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHour(),
            'max_capacity' => 10,
            'status' => 'scheduled',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function scheduleShowPayload(\Illuminate\Testing\TestResponse $response): array
    {
        $matched = preg_match(
            '/<script[^>]*id="schedule-show-props"[^>]*>(.*?)<\/script>/s',
            $response->getContent(),
            $matches
        );

        $this->assertSame(1, $matched, 'The session detail page did not render a payload.');

        $decoded = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);
        $this->assertIsArray($decoded, 'The session detail payload was not valid JSON.');

        return $decoded;
    }

    /**
     * @return array{Gym, User, GymClass}
     */
    private function createGymStaffAndClass(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'class-unassigned-'.uniqid(),
            'name' => 'Class Scheduling',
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

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        $staff = User::factory()->trainer()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
        ]);

        return [$gym, $staff, $gymClass];
    }
}
