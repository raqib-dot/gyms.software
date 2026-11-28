<?php

namespace Tests\Feature;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\User;
use App\Notifications\ClassSessionCancelledNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Cancelling or deleting a session used to mark every booking on it
 * cancelled, whatever its status. On a session that had already run, the
 * members marked attended or no-show lost that record, and a member's own
 * earlier cancellation lost its time and reason.
 */
class ClassSessionCancelKeepsAttendanceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function cancelling_a_session_that_already_ran_keeps_the_attendance_recorded_on_it(): void
    {
        Notification::fake();

        [$gym, $trainer, $gymClass] = $this->createGymTrainerAndClass();
        $session = $this->classSession($gym, $trainer, $gymClass, now()->subDay()->setTime(10, 0));

        $attended = $this->booking($session, ['status' => 'attended', 'checked_in_at' => $session->starts_at]);
        $noShow = $this->booking($session, ['status' => 'no_show']);
        $memberCancelled = $this->booking($session, [
            'status' => 'cancelled',
            'cancelled_at' => now()->subDays(3)->startOfMinute(),
            'cancellation_reason' => 'Cancelled by member',
        ]);
        // The request moves the database session into the gym's timezone, so
        // the stored moment is compared as a Unix time, which does not shift.
        $storedCancelledAt = fn () => (int) DB::table('class_bookings')
            ->where('id', $memberCancelled->id)
            ->selectRaw('UNIX_TIMESTAMP(cancelled_at) as cancelled_unix')
            ->value('cancelled_unix');
        $memberCancelledAt = $storedCancelledAt();
        $confirmed = $this->booking($session, ['status' => 'confirmed']);
        $waitlisted = $this->booking($session, ['status' => 'waitlisted']);

        $this->actingAs($trainer)
            ->post(route('classes.schedules.cancel', $session), ['reason' => 'Entered by mistake'])
            ->assertRedirect();

        $this->assertSame('cancelled', $session->fresh()->status);

        $this->assertSame('attended', $attended->fresh()->status);
        $this->assertNull($attended->fresh()->cancelled_at);
        $this->assertSame('no_show', $noShow->fresh()->status);
        $this->assertNull($noShow->fresh()->cancelled_at);

        $this->assertSame('Cancelled by member', $memberCancelled->fresh()->cancellation_reason);
        $this->assertSame($memberCancelledAt, $storedCancelledAt());

        // Bookings that were still live are cancelled with the session, as before.
        $this->assertSame('cancelled', $confirmed->fresh()->status);
        $this->assertSame('Class cancelled', $confirmed->fresh()->cancellation_reason);
        $this->assertSame('cancelled', $waitlisted->fresh()->status);
    }

    #[Test]
    public function deleting_a_past_session_and_the_future_ones_leaves_the_sessions_that_already_ran(): void
    {
        Notification::fake();

        [$gym, $trainer, $gymClass] = $this->createGymTrainerAndClass();
        $series = ['is_recurring' => true, 'recurrence_rule' => 'FREQ=WEEKLY;INTERVAL=1'];

        $root = $this->classSession($gym, $trainer, $gymClass, now()->subWeeks(3)->setTime(10, 0), $series);
        $child = $series + ['parent_schedule_id' => $root->id];
        $opened = $this->classSession($gym, $trainer, $gymClass, now()->subWeeks(2)->setTime(10, 0), $child);
        $ranLastWeek = $this->classSession($gym, $trainer, $gymClass, now()->subWeek()->setTime(10, 0), $child);
        $nextWeek = $this->classSession($gym, $trainer, $gymClass, now()->addWeek()->setTime(10, 0), $child);

        $openedAttended = $this->booking($opened, ['status' => 'attended']);
        $lastWeekAttended = $this->booking($ranLastWeek, ['status' => 'attended']);
        $lastWeekNoShow = $this->booking($ranLastWeek, ['status' => 'no_show']);
        $nextWeekBooking = $this->booking($nextWeek, ['status' => 'confirmed']);

        // The session page counts the same two sessions the delete removes,
        // and knows one later session already ran and stays.
        $series = $this->actingAs($trainer)
            ->get(route('classes.show-schedule', $opened))
            ->assertOk()
            ->viewData('scheduleShowPayload')['series'];
        $this->assertSame(2, $series['futureCount']);
        $this->assertTrue($series['canDeleteFuture']);
        $this->assertSame(1, $series['keptPastCount']);

        $this->actingAs($trainer)
            ->delete(route('classes.schedules.destroy', $opened), ['scope' => 'future'])
            ->assertRedirect()
            ->assertSessionHas('success', '2 scheduled sessions deleted from this point onward.');

        // The session staff opened goes, and so does everything still to come.
        $this->assertSoftDeleted('class_schedules', ['id' => $opened->id]);
        $this->assertSoftDeleted('class_schedules', ['id' => $nextWeek->id]);
        $this->assertSame('cancelled', $nextWeekBooking->fresh()->status);

        // The session in between already ran: it stays, with its attendance.
        $this->assertDatabaseHas('class_schedules', [
            'id' => $ranLastWeek->id,
            'deleted_at' => null,
            'status' => 'scheduled',
        ]);
        $this->assertSame('attended', $lastWeekAttended->fresh()->status);
        $this->assertSame('no_show', $lastWeekNoShow->fresh()->status);

        // Nothing before the opened session is touched.
        $this->assertDatabaseHas('class_schedules', ['id' => $root->id, 'deleted_at' => null]);

        // Deleting the opened session does not rewrite who attended it.
        $this->assertSame('attended', $openedAttended->fresh()->status);
    }

    #[Test]
    public function this_and_future_is_not_offered_when_every_later_session_has_already_run(): void
    {
        [$gym, $trainer, $gymClass] = $this->createGymTrainerAndClass();
        $series = ['is_recurring' => true, 'recurrence_rule' => 'FREQ=WEEKLY;INTERVAL=1'];

        $opened = $this->classSession($gym, $trainer, $gymClass, now()->subWeeks(2)->setTime(10, 0), $series);
        $this->classSession($gym, $trainer, $gymClass, now()->subWeek()->setTime(10, 0), $series + [
            'parent_schedule_id' => $opened->id,
        ]);

        $series = $this->actingAs($trainer)
            ->get(route('classes.show-schedule', $opened))
            ->assertOk()
            ->viewData('scheduleShowPayload')['series'];

        // Only the opened session would go, so the plain delete covers it.
        $this->assertSame(1, $series['futureCount']);
        $this->assertFalse($series['canDeleteFuture']);
    }

    /**
     * Check-in opens before the start, so a session can hold an 'attended'
     * booking and still be cancelled before it runs. That member did not
     * attend anything: the booking is cancelled with the others (it would
     * otherwise keep using a class credit) and the member is told.
     */
    #[Test]
    public function cancelling_a_session_before_it_starts_cancels_a_member_who_was_checked_in_early(): void
    {
        Notification::fake();

        [$gym, $trainer, $gymClass] = $this->createGymTrainerAndClass();
        $session = $this->classSession($gym, $trainer, $gymClass, now()->addDay()->setTime(10, 0));

        $checkedInEarly = $this->booking($session, ['status' => 'attended', 'checked_in_at' => now()]);
        $confirmed = $this->booking($session, ['status' => 'confirmed']);

        $this->actingAs($trainer)
            ->post(route('classes.schedules.cancel', $session), [
                'reason' => 'Trainer is ill',
                'notify_members' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Class cancelled successfully. 2 member(s) notified.');

        $this->assertSame('cancelled', $checkedInEarly->fresh()->status);
        $this->assertSame('Class cancelled', $checkedInEarly->fresh()->cancellation_reason);
        $this->assertSame('cancelled', $confirmed->fresh()->status);

        Notification::assertSentTo($checkedInEarly->user, ClassSessionCancelledNotification::class);
        Notification::assertSentTo($confirmed->user, ClassSessionCancelledNotification::class);
    }

    #[Test]
    public function deleting_a_session_before_it_starts_tells_a_member_who_was_checked_in_early(): void
    {
        Notification::fake();

        [$gym, $trainer, $gymClass] = $this->createGymTrainerAndClass();
        $session = $this->classSession($gym, $trainer, $gymClass, now()->addDay()->setTime(10, 0));

        $checkedInEarly = $this->booking($session, ['status' => 'attended', 'checked_in_at' => now()]);

        $this->actingAs($trainer)
            ->delete(route('classes.schedules.destroy', $session))
            ->assertRedirect();

        $this->assertSoftDeleted('class_schedules', ['id' => $session->id]);
        $this->assertSame('cancelled', $checkedInEarly->fresh()->status);

        Notification::assertSentTo($checkedInEarly->user, ClassSessionCancelledNotification::class);
    }

    private function classSession(Gym $gym, User $trainer, GymClass $gymClass, Carbon $startsAt, array $extra = []): ClassSchedule
    {
        return ClassSchedule::factory()->create($extra + [
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'trainer_id' => $trainer->id,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHour(),
            'parent_schedule_id' => null,
            'status' => 'scheduled',
        ]);
    }

    private function booking(ClassSchedule $session, array $attributes): ClassBooking
    {
        return ClassBooking::factory()->create($attributes + [
            'gym_id' => $session->gym_id,
            'class_schedule_id' => $session->id,
            'user_id' => User::factory()->member()->create([
                'gym_id' => $session->gym_id,
                'is_active' => true,
                'approved_at' => now(),
            ])->id,
        ]);
    }

    /**
     * @return array{Gym, User, GymClass}
     */
    private function createGymTrainerAndClass(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'class-cancel-' . uniqid(),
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

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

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
}
