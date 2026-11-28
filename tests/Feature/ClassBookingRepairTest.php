<?php

namespace Tests\Feature;

use App\Exceptions\BookingException;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\ClassBookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The one-off repair for class booking rows written wrong before the class
 * fixes: cancellations all marked late, and session counters the old
 * waitlist job and cancelled no-shows left behind.
 */
class ClassBookingRepairTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    protected function setUp(): void
    {
        parent::setUp();

        $package = GymPackage::query()->create([
            'code' => 'pkg-classes-repair',
            'name' => 'Classes package',
            'description' => 'Test package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => ['classes_enabled' => true],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'is_active' => true,
            'timezone' => 'UTC',
        ]);
    }

    #[Test]
    public function a_cancellation_made_in_good_time_gives_the_credit_back_after_the_repair(): void
    {
        $member = $this->member();
        $membership = $this->membership($member, limit: 1);
        $class = $this->gymClass(['requires_membership' => true, 'cancellation_hours' => 12]);

        // Cancelled three days ahead, but flagged late by the Carbon 3 bug.
        $early = $this->cancelledBooking($member, $membership, $class, startsIn: 72, cancelledHoursBefore: 72, late: true);
        // Cancelled two hours before a 12-hour window closed: really late.
        $reallyLate = $this->cancelledBooking($this->member(), null, $class, startsIn: 5, cancelledHoursBefore: 2, late: true);

        try {
            app(ClassBookingService::class)->book($this->schedule($class, now()->addDays(4))->id, $member->id);
            $this->fail('The wrongly flagged cancellation should still be holding the credit before the repair.');
        } catch (BookingException) {
        }

        // RefreshDatabase ran the migration on an empty schema; run it again
        // on the seeded rows, the way it runs on a node that has data.
        (require base_path('database/migrations/2026_09_26_130000_repair_class_booking_rows.php'))->up();

        $this->assertFalse((bool) $early->fresh()->late_cancellation);
        $this->assertTrue((bool) $reallyLate->fresh()->late_cancellation);
        $this->assertSame(0, $membership->fresh()->classesBookedThisPeriod());

        $booking = app(ClassBookingService::class)->book($this->schedule($class, now()->addDays(4))->id, $member->id);
        $this->assertSame('confirmed', $booking->status);
    }

    #[Test]
    public function upcoming_sessions_get_their_places_recounted_from_the_bookings(): void
    {
        $class = $this->gymClass(['max_capacity' => 3, 'waitlist_max' => 5]);
        $upcoming = $this->schedule($class, now()->addDays(2), ['max_capacity' => 3]);
        $past = $this->schedule($class, now()->subDays(2), ['max_capacity' => 3]);

        // What the old waitlist job left: two promoted without moving the
        // counters, so the session looks one place short of full with three
        // people still waiting.
        foreach (['confirmed', 'confirmed', 'no_show'] as $status) {
            $this->rawBooking($upcoming, $status);
        }
        $waiting = $this->rawBooking($upcoming, 'waitlisted', position: 3);
        $this->rawBooking($upcoming, 'cancelled');
        DB::table('class_schedules')->where('id', $upcoming->id)->update(['booked_count' => 1, 'waitlist_count' => 3]);

        $this->rawBooking($past, 'attended');
        DB::table('class_schedules')->where('id', $past->id)->update(['booked_count' => 0, 'waitlist_count' => 2]);

        $this->artisan('classes:repair-bookings')->assertSuccessful();

        $upcoming->refresh();
        $this->assertSame(3, (int) $upcoming->booked_count);
        $this->assertSame(1, (int) $upcoming->waitlist_count);
        $this->assertSame(1, (int) $waiting->fresh()->waitlist_position);

        // Past sessions feed reports and take no bookings; left as they are.
        $past->refresh();
        $this->assertSame(0, (int) $past->booked_count);
        $this->assertSame(2, (int) $past->waitlist_count);

        // The session is full, so the next person waits behind the queue.
        $next = app(ClassBookingService::class)->book($upcoming->id, $this->memberWithMembership()->id);
        $this->assertSame('waitlisted', $next->status);
        $this->assertSame(2, (int) $next->waitlist_position);
    }

    #[Test]
    public function the_repair_changes_nothing_when_run_again_or_as_a_dry_run(): void
    {
        $member = $this->member();
        $class = $this->gymClass(['cancellation_hours' => 12]);
        $early = $this->cancelledBooking($member, null, $class, startsIn: 72, cancelledHoursBefore: 72, late: true);
        $session = $this->schedule($class, now()->addDays(2));
        $this->rawBooking($session, 'confirmed');
        DB::table('class_schedules')->where('id', $session->id)->update(['booked_count' => 0]);

        $this->artisan('classes:repair-bookings', ['--dry-run' => true])
            ->expectsOutputToContain('[dry run] 1 cancellation(s)')
            ->assertSuccessful();
        $this->assertTrue((bool) $early->fresh()->late_cancellation);
        $this->assertSame(0, (int) $session->fresh()->booked_count);

        $this->artisan('classes:repair-bookings')->assertSuccessful();
        $this->artisan('classes:repair-bookings')
            ->expectsOutputToContain('0 cancellation(s)')
            ->expectsOutputToContain('0 upcoming session(s)')
            ->assertSuccessful();

        $this->assertFalse((bool) $early->fresh()->late_cancellation);
        $this->assertSame(1, (int) $session->fresh()->booked_count);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────

    private function cancelledBooking(User $member, ?Membership $membership, GymClass $class, int $startsIn, int $cancelledHoursBefore, bool $late): ClassBooking
    {
        $schedule = $this->schedule($class, now()->addHours($startsIn));

        return ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'membership_id' => $membership?->id,
            'status' => 'cancelled',
            'booked_at' => now()->subDay(),
            'confirmed_at' => now()->subDay(),
            'cancelled_at' => $schedule->starts_at->copy()->subHours($cancelledHoursBefore),
            'late_cancellation' => $late,
        ]);
    }

    private function rawBooking(ClassSchedule $schedule, string $status, ?int $position = null): ClassBooking
    {
        $booking = ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $this->member()->id,
            'status' => $status,
        ]);

        // The factory moves the counters itself; the point here is rows the
        // counters disagree with, so set the position without it.
        DB::table('class_bookings')->where('id', $booking->id)->update(['waitlist_position' => $position]);

        return $booking;
    }

    private function member(): User
    {
        return User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);
    }

    private function memberWithMembership(): User
    {
        $member = $this->member();
        $this->membership($member);

        return $member;
    }

    private function membership(User $member, ?int $limit = null): Membership
    {
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'has_class_access' => true,
            'class_bookings_per_period' => $limit,
        ]);

        return Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subDays(10)->toDateString(),
            'last_billing_date' => now()->subDays(10)->toDateString(),
            'next_billing_date' => now()->addDays(20)->toDateString(),
        ]);
    }

    private function gymClass(array $attributes = []): GymClass
    {
        return GymClass::factory()->create(array_merge([
            'gym_id' => $this->gym->id,
            'booking_opens_hours' => 24 * 30,
            'booking_closes_hours' => 0,
        ], $attributes));
    }

    private function schedule(GymClass $class, $startsAt, array $attributes = []): ClassSchedule
    {
        return ClassSchedule::factory()->create(array_merge([
            'gym_id' => $this->gym->id,
            'gym_class_id' => $class->id,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHour(),
            'max_capacity' => $class->max_capacity,
            'booked_count' => 0,
            'waitlist_count' => 0,
            'status' => 'scheduled',
        ], $attributes));
    }
}
