<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\User;
use App\Notifications\ClassSessionCancelledNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\ReadsSchedulePayload;
use Tests\TestCase;

class ClassScheduleManagementTest extends TestCase
{
    use RefreshDatabase, ReadsSchedulePayload;

    #[Test]
    public function trainer_can_schedule_biweekly_recurring_classes(): void
    {
        [$gym, $trainer, $gymClass] = $this->createGymTrainerAndClass();
        $startTime = now()->addDays(3)->setTime(10, 0);

        $this->actingAs($trainer);

        $response = $this->post(route('classes.store-schedule'), [
            'gym_class_id' => $gymClass->id,
            'start_time' => $startTime->toDateTimeString(),
            'duration_minutes' => 60,
            'capacity' => 20,
            'location' => 'Studio A',
            'notes' => 'Biweekly class',
            'recurring' => 1,
            'recurrence_cadence' => 'biweekly',
            'recurring_until' => $startTime->copy()->addWeeks(6)->toDateString(),
        ]);

        $response->assertRedirect()->assertSessionHas('success');

        $schedules = ClassSchedule::query()
            ->where('gym_id', $gym->id)
            ->where('gym_class_id', $gymClass->id)
            ->orderBy('starts_at')
            ->get();

        $this->assertCount(4, $schedules);
        $this->assertTrue((bool) $schedules[0]->is_recurring);
        $this->assertSame('FREQ=WEEKLY;INTERVAL=2', $schedules[0]->recurrence_rule);
        $this->assertNull($schedules[0]->parent_schedule_id);
        $this->assertSame($schedules[0]->id, $schedules[1]->parent_schedule_id);
        $this->assertSame($schedules[0]->id, $schedules[2]->parent_schedule_id);
        $this->assertSame($schedules[0]->id, $schedules[3]->parent_schedule_id);
        $this->assertSame($startTime->copy()->addWeeks(2)->toDateString(), $schedules[1]->starts_at->toDateString());
        $this->assertSame($startTime->copy()->addWeeks(4)->toDateString(), $schedules[2]->starts_at->toDateString());
        $this->assertSame($startTime->copy()->addWeeks(6)->toDateString(), $schedules[3]->starts_at->toDateString());
        $this->assertSame($startTime->format('H:i'), $schedules[1]->starts_at->format('H:i'));
        $this->assertSame($startTime->format('H:i'), $schedules[2]->starts_at->format('H:i'));
        $this->assertSame($startTime->format('H:i'), $schedules[3]->starts_at->format('H:i'));
    }

    #[Test]
    public function trainer_can_schedule_monthly_recurring_classes(): void
    {
        [$gym, $trainer, $gymClass] = $this->createGymTrainerAndClass();
        $startTime = now()->addDays(5)->setTime(9, 30);

        $this->actingAs($trainer);

        $response = $this->post(route('classes.store-schedule'), [
            'gym_class_id' => $gymClass->id,
            'start_time' => $startTime->toDateTimeString(),
            'duration_minutes' => 45,
            'capacity' => 18,
            'recurring' => 1,
            'recurrence_cadence' => 'monthly',
            'recurring_until' => $startTime->copy()->addMonthsNoOverflow(3)->toDateString(),
        ]);

        $response->assertRedirect()->assertSessionHas('success');

        $schedules = ClassSchedule::query()
            ->where('gym_id', $gym->id)
            ->where('gym_class_id', $gymClass->id)
            ->orderBy('starts_at')
            ->get();

        $this->assertCount(4, $schedules);
        $this->assertSame('FREQ=MONTHLY;INTERVAL=1', $schedules[0]->recurrence_rule);
        $this->assertSame($startTime->copy()->addMonthNoOverflow()->toDateString(), $schedules[1]->starts_at->toDateString());
        $this->assertSame($startTime->copy()->addMonthsNoOverflow(2)->toDateString(), $schedules[2]->starts_at->toDateString());
        $this->assertSame($startTime->copy()->addMonthsNoOverflow(3)->toDateString(), $schedules[3]->starts_at->toDateString());
        $this->assertSame($startTime->format('H:i'), $schedules[1]->starts_at->format('H:i'));
        $this->assertSame($startTime->format('H:i'), $schedules[2]->starts_at->format('H:i'));
        $this->assertSame($startTime->format('H:i'), $schedules[3]->starts_at->format('H:i'));
    }

    #[Test]
    public function staff_can_delete_selected_and_future_sessions_for_a_series(): void
    {
        [$gym, $trainer, $gymClass] = $this->createGymTrainerAndClass();
        $rootStart = now()->addWeek()->startOfDay()->setTime(10, 0);

        $root = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'trainer_id' => $trainer->id,
            'starts_at' => $rootStart,
            'ends_at' => $rootStart->copy()->addHour(),
            'is_recurring' => true,
            'recurrence_rule' => 'FREQ=WEEKLY;INTERVAL=1',
            'parent_schedule_id' => null,
            'status' => 'scheduled',
        ]);

        $selected = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'trainer_id' => $trainer->id,
            'starts_at' => $rootStart->copy()->addWeek(),
            'ends_at' => $rootStart->copy()->addWeek()->addHour(),
            'is_recurring' => true,
            'recurrence_rule' => 'FREQ=WEEKLY;INTERVAL=1',
            'parent_schedule_id' => $root->id,
            'status' => 'scheduled',
        ]);

        $future = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'trainer_id' => $trainer->id,
            'starts_at' => $rootStart->copy()->addWeeks(2),
            'ends_at' => $rootStart->copy()->addWeeks(2)->addHour(),
            'is_recurring' => true,
            'recurrence_rule' => 'FREQ=WEEKLY;INTERVAL=1',
            'parent_schedule_id' => $root->id,
            'status' => 'scheduled',
        ]);

        $selectedBooking = ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $selected->id,
            'status' => 'confirmed',
        ]);

        $futureBooking = ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $future->id,
            'status' => 'confirmed',
        ]);

        $this->actingAs($trainer);

        $response = $this->delete(route('classes.schedules.destroy', $selected), [
            'scope' => 'future',
        ]);

        $response->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('class_schedules', [
            'id' => $root->id,
            'deleted_at' => null,
        ]);
        $this->assertSoftDeleted('class_schedules', ['id' => $selected->id]);
        $this->assertSoftDeleted('class_schedules', ['id' => $future->id]);
        $this->assertDatabaseHas('class_bookings', [
            'id' => $selectedBooking->id,
            'status' => 'cancelled',
        ]);
        $this->assertDatabaseHas('class_bookings', [
            'id' => $futureBooking->id,
            'status' => 'cancelled',
        ]);
    }

    #[Test]
    public function cancelling_with_notify_members_sends_notifications_to_subscribed_members(): void
    {
        [$gym, $trainer, $gymClass] = $this->createGymTrainerAndClass();
        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'trainer_id' => $trainer->id,
            'starts_at' => now()->addDays(2)->setTime(11, 0),
            'ends_at' => now()->addDays(2)->setTime(12, 0),
            'status' => 'scheduled',
        ]);

        $memberOne = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $memberTwo = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $memberOne->id,
            'status' => 'confirmed',
        ]);

        ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $memberTwo->id,
            'status' => 'waitlisted',
            'waitlist_position' => 1,
        ]);

        Notification::fake();

        $this->actingAs($trainer);

        $response = $this->post(route('classes.schedules.cancel', $schedule), [
            'reason' => 'Studio maintenance',
            'notify_members' => 1,
        ]);

        $response->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('class_schedules', [
            'id' => $schedule->id,
            'status' => 'cancelled',
        ]);

        $this->assertDatabaseHas('class_bookings', [
            'class_schedule_id' => $schedule->id,
            'user_id' => $memberOne->id,
            'status' => 'cancelled',
        ]);

        $this->assertDatabaseHas('class_bookings', [
            'class_schedule_id' => $schedule->id,
            'user_id' => $memberTwo->id,
            'status' => 'cancelled',
        ]);

        Notification::assertSentTo($memberOne, ClassSessionCancelledNotification::class);
        Notification::assertSentTo($memberTwo, ClassSessionCancelledNotification::class);
    }

    #[Test]
    public function schedule_details_page_shows_subscribed_members_list(): void
    {
        [$gym, $trainer, $gymClass] = $this->createGymTrainerAndClass();
        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'trainer_id' => $trainer->id,
            'starts_at' => now()->addDays(2)->setTime(7, 0),
            'ends_at' => now()->addDays(2)->setTime(8, 0),
            'status' => 'scheduled',
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'first_name' => 'Jamie',
            'last_name' => 'Stone',
            'email' => 'jamie@example.com',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'status' => 'confirmed',
        ]);

        $this->actingAs($trainer);

        $response = $this->get(route('classes.show-schedule', $schedule))->assertStatus(200);

        $payload = $this->scheduleShowPayload($response);

        $this->assertSame(1, $payload['stats']['booked']);
        $this->assertCount(1, $payload['bookings']);
        $this->assertSame('Jamie Stone', $payload['bookings'][0]['member']['name']);
        $this->assertSame('jamie@example.com', $payload['bookings'][0]['email']);
        $this->assertSame('Confirmed', $payload['bookings'][0]['statusLabel']);
    }

    #[Test]
    public function staff_can_check_in_a_booking_from_the_session_page(): void
    {
        [$gym, $trainer, $gymClass] = $this->createGymTrainerAndClass();
        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'trainer_id' => $trainer->id,
            'starts_at' => now()->addMinutes(10),
            'ends_at' => now()->addMinutes(70),
            'status' => 'scheduled',
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $booking = ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'status' => 'confirmed',
        ]);

        $this->actingAs($trainer);

        $response = $this->postJson(route('classes.bookings.check-in', $booking))
            ->assertStatus(200)
            ->assertJsonPath('message', 'Attendance recorded.')
            ->assertJsonPath('payload.stats.checkedIn', 1);

        $this->assertTrue($response->json('payload.bookings.0.checkedIn'));
        $this->assertDatabaseHas('class_bookings', [
            'id' => $booking->id,
            'status' => 'attended',
        ]);
    }

    #[Test]
    public function staff_can_update_a_session_from_the_session_page(): void
    {
        [$gym, $trainer, $gymClass] = $this->createGymTrainerAndClass();
        $startsAt = now()->addDays(3)->setTime(10, 0);
        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'trainer_id' => $trainer->id,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHour(),
            'max_capacity' => 20,
            'status' => 'scheduled',
        ]);

        $this->actingAs($trainer);

        $newDate = now()->addDays(4)->format('Y-m-d');

        $this->putJson(route('classes.schedules.update', $schedule), [
            'date' => $newDate,
            'start_time' => '11:30',
            'duration_minutes' => 45,
            'trainer_id' => $trainer->id,
            'location' => 'Studio B',
            'max_capacity' => 12,
            'notes' => 'Bring a towel.',
        ])
            ->assertStatus(200)
            ->assertJsonPath('message', 'Session updated.')
            ->assertJsonPath('payload.stats.capacity', 12)
            ->assertJsonPath('payload.location', 'Studio B');

        $schedule->refresh();
        $this->assertSame($newDate.' 11:30:00', $schedule->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame($newDate.' 12:15:00', $schedule->ends_at->format('Y-m-d H:i:s'));
        $this->assertSame(12, (int) $schedule->max_capacity);
        $this->assertSame('Bring a towel.', $schedule->notes);
    }

    #[Test]
    public function session_capacity_cannot_drop_below_booked_spots(): void
    {
        [$gym, $trainer, $gymClass] = $this->createGymTrainerAndClass();
        $startsAt = now()->addDays(3)->setTime(10, 0);
        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'trainer_id' => $trainer->id,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHour(),
            'max_capacity' => 20,
            'status' => 'scheduled',
        ]);

        ClassBooking::factory()->count(3)->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'status' => 'confirmed',
        ]);

        $this->actingAs($trainer);

        $this->putJson(route('classes.schedules.update', $schedule), [
            'date' => $startsAt->format('Y-m-d'),
            'start_time' => '10:00',
            'duration_minutes' => 60,
            'max_capacity' => 2,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['max_capacity']);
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

    #[Test]
    public function trainer_can_switch_to_monthly_schedule_view(): void
    {
        [$gym, $trainer, $gymClass] = $this->createGymTrainerAndClass();
        $startTime = now()->addDays(4)->setTime(18, 0);

        ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'trainer_id' => $trainer->id,
            'starts_at' => $startTime,
            'ends_at' => $startTime->copy()->addHour(),
            'status' => 'scheduled',
        ]);

        $this->actingAs($trainer);

        $response = $this->get(route('classes.schedule', [
            'view' => 'month',
            'month' => $startTime->copy()->startOfMonth()->format('Y-m-d'),
        ]))->assertStatus(200);

        // The page is React, so the month it landed on is read from the payload
        // it ships rather than from the markup.
        $board = $this->schedulePayload($response)['board'];

        $this->assertSame('month', $board['range']['view']);
        $this->assertSame($startTime->format('F Y'), $board['range']['label']);
        $this->assertContains($gymClass->name, array_column($board['sessions'], 'name'));
    }

    /**
     * @return array{Gym, User, GymClass}
     */
    private function createGymTrainerAndClass(): array
    {
        $gym = $this->createGymWithClassesPackage();

        $trainer = User::factory()->trainer()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
        ]);

        return [$gym, $trainer, $gymClass];
    }

    private function createGymWithClassesPackage(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'class-schedule-' . uniqid(),
            'name' => 'Class Scheduling',
            'description' => 'Classes-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => true,
            ],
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
