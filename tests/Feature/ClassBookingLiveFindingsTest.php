<?php

namespace Tests\Feature;

use App\Exceptions\BookingException;
use App\Jobs\ProcessWaitlistPromotions;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ClassBookingService;
use App\Services\ClassScheduleShowPayload;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Class booking bugs a live test run found after the class credit fixes:
 * credits lost by leaving a waitlist, promotions into classes already under
 * way, new places going to newcomers ahead of the waitlist, unpaid drop-ins
 * promoted without a sign, attendance marked days early, and Book buttons
 * the booking then refused.
 */
class ClassBookingLiveFindingsTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);

        $package = GymPackage::query()->create([
            'code' => 'pkg-classes-live',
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
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => true,
            'timezone' => 'UTC',
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::applyGymTimezone('UTC');

        parent::tearDown();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Leaving a waitlist
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function leaving_the_waitlist_inside_the_cancellation_window_uses_no_class_credit(): void
    {
        $class = $this->gymClass(['requires_membership' => true, 'cancellation_hours' => 12, 'max_capacity' => 1]);
        $soon = $this->schedule($class, now()->addHours(2), ['max_capacity' => 1]);
        $this->service()->book($soon->id, $this->memberWithMembership()->id);

        $member = $this->member();
        $membership = $this->membership($member, limit: 1);
        $waiting = $this->service()->book($soon->id, $member->id);
        $this->assertSame('waitlisted', $waiting->status);

        $cancelled = $this->service()->cancel($waiting->id);

        $this->assertFalse((bool) $cancelled->late_cancellation, 'Leaving the waitlist was marked a late cancellation.');
        $this->assertSame(0, $membership->fresh()->classesBookedThisPeriod());

        // The one credit is still there to use.
        $other = $this->service()->book($this->schedule($class, now()->addDays(3))->id, $member->id);
        $this->assertSame('confirmed', $other->status);
    }

    #[Test]
    public function waitlist_cancellations_older_code_marked_late_use_no_credit_and_the_repair_clears_them(): void
    {
        $class = $this->gymClass(['requires_membership' => true, 'cancellation_hours' => 12]);
        $member = $this->member();
        $membership = $this->membership($member, limit: 1);

        // Left the waitlist two hours before the class, under the old code.
        $leftQueue = ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $this->schedule($class, now()->addHours(2))->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'status' => 'cancelled',
            'waitlist_position' => 1,
            'confirmed_at' => null,
            'cancelled_at' => now(),
            'late_cancellation' => true,
        ]);

        $this->assertSame(0, $membership->fresh()->classesBookedThisPeriod());

        // A member who held a place and cancelled late keeps losing it.
        $other = $this->member();
        $otherMembership = $this->membership($other, limit: 1);
        $reallyLate = ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $this->schedule($class, now()->addHours(3))->id,
            'user_id' => $other->id,
            'membership_id' => $otherMembership->id,
            'status' => 'cancelled',
            'waitlist_position' => null,
            'confirmed_at' => now()->subDay(),
            'cancelled_at' => now(),
            'late_cancellation' => true,
        ]);
        $this->assertSame(1, $otherMembership->fresh()->classesBookedThisPeriod());

        (require base_path('database/migrations/2026_09_26_150000_clear_late_flag_on_waitlist_cancellations.php'))->up();

        $this->assertFalse((bool) $leftQueue->fresh()->late_cancellation);
        $this->assertTrue((bool) $reallyLate->fresh()->late_cancellation);

        // Running it again changes nothing.
        $this->assertSame([], app(\App\Services\ClassBookingRepairService::class)->repairWaitlistLateCancellations());
    }

    // ─────────────────────────────────────────────────────────────────────
    // Waitlist promotion job and gym timezones
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function the_waitlist_job_does_not_promote_into_a_class_that_has_started_in_the_gyms_time(): void
    {
        $this->gym->update(['timezone' => 'Pacific/Auckland']);
        $class = $this->gymClass(['max_capacity' => 1]);

        // Started half an hour ago in Auckland. The server runs in UTC, where
        // that wall-clock time is still hours away.
        $startedLocal = Carbon::now('Pacific/Auckland')->subMinutes(30)->format('Y-m-d H:i:s');
        $schedule = $this->schedule($class, Carbon::parse($startedLocal), ['max_capacity' => 1]);

        $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $waiting = $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $this->assertSame('waitlisted', $waiting->status);

        $schedule->refresh()->update(['max_capacity' => 2]);

        (new ProcessWaitlistPromotions)->handle();

        $this->assertSame('waitlisted', $waiting->fresh()->status, 'Promoted into a class already under way.');
        $this->assertSame(1, (int) $schedule->fresh()->booked_count);
        $this->assertSame('UTC', date_default_timezone_get(), 'The job left the process in a gym timezone.');
    }

    #[Test]
    public function the_waitlist_job_promotes_for_a_class_still_to_come_at_a_gym_behind_utc(): void
    {
        $this->gym->update(['timezone' => 'America/Los_Angeles']);
        $class = $this->gymClass(['max_capacity' => 1]);

        // Two hours from now in Los Angeles: already "past" as a UTC time.
        TenantContext::applyGymTimezone('America/Los_Angeles');
        $schedule = $this->schedule($class, now()->addHours(2), ['max_capacity' => 1]);
        $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $waiting = $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $schedule->refresh()->update(['max_capacity' => 2]);
        TenantContext::applyGymTimezone('UTC');

        (new ProcessWaitlistPromotions)->handle();

        $this->assertSame('confirmed', $waiting->fresh()->status);
        $this->assertSame(2, (int) $schedule->fresh()->booked_count);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Raising capacity
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function raising_a_sessions_capacity_gives_the_new_place_to_the_waitlist(): void
    {
        $owner = $this->owner();
        $class = $this->gymClass(['max_capacity' => 1]);
        $startsAt = now()->addDays(3)->setTime(12, 30);
        $schedule = $this->schedule($class, $startsAt, ['max_capacity' => 1]);

        $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $waiting = $this->service()->book($schedule->id, $this->memberWithMembership()->id);

        $this->actingAs($owner)
            ->putJson(route('classes.schedules.update', $schedule), [
                'date' => $startsAt->format('Y-m-d'),
                'start_time' => '12:30',
                'duration_minutes' => 60,
                'max_capacity' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Session updated. 1 person from the waitlist now has a place.');

        $this->assertSame('confirmed', $waiting->fresh()->status);
        $schedule->refresh();
        $this->assertSame(2, (int) $schedule->booked_count);
        $this->assertSame(0, (int) $schedule->waitlist_count);

        // The class is full again, so the next member waits.
        $late = $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $this->assertSame('waitlisted', $late->status);
    }

    #[Test]
    public function a_member_booking_after_a_place_opens_goes_behind_the_people_waiting(): void
    {
        $class = $this->gymClass(['max_capacity' => 1]);
        $schedule = $this->schedule($class, now()->addDays(2), ['max_capacity' => 1]);

        $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $waiting = $this->service()->book($schedule->id, $this->memberWithMembership()->id);

        // A place opens with nobody promoted there and then (for example the
        // class type's own capacity went up).
        $schedule->refresh()->update(['max_capacity' => 2]);

        $newcomer = $this->service()->book($schedule->id, $this->memberWithMembership()->id);

        $this->assertSame('confirmed', $waiting->fresh()->status, 'The newcomer took the place ahead of the queue.');
        $this->assertSame('waitlisted', $newcomer->status);
        $this->assertSame(1, (int) $newcomer->waitlist_position);
        $schedule->refresh();
        $this->assertSame(2, (int) $schedule->booked_count);
        $this->assertSame(1, (int) $schedule->waitlist_count);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Drop-ins promoted from the waitlist
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_drop_in_promoted_from_the_waitlist_is_shown_to_staff_as_not_paid(): void
    {
        $owner = $this->owner();
        $class = $this->gymClass([
            'requires_membership' => true,
            'allow_drop_in' => true,
            'drop_in_price' => 14.00,
            'max_capacity' => 1,
        ]);
        $schedule = $this->schedule($class, now()->addDays(2), ['max_capacity' => 1]);
        $holder = $this->service()->book($schedule->id, $this->memberWithMembership()->id);

        $dropIn = $this->service()->book($schedule->id, $this->member()->id, ['staff_id' => $owner->id]);
        $this->assertSame('waitlisted', $dropIn->status);

        $this->service()->cancel($holder->id);

        $promoted = $dropIn->fresh();
        $this->assertSame('confirmed', $promoted->status);
        $this->assertFalse((bool) $promoted->is_paid);
        $this->assertSame(ClassBookingService::DROP_IN_UNPAID_NOTE, $promoted->notes);
        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(0, Payment::query()->count());

        $row = collect(app(ClassScheduleShowPayload::class)->build($owner, $schedule->fresh())['bookings'])
            ->firstWhere('id', $promoted->id);
        $this->assertTrue($row['dropInUnpaid']);
        $this->assertSame('Drop-in, not paid yet', $row['plan']);
    }

    #[Test]
    public function a_drop_in_queued_before_the_unpaid_note_existed_is_marked_unpaid_when_promoted(): void
    {
        $class = $this->gymClass([
            'requires_membership' => true,
            'allow_drop_in' => true,
            'drop_in_price' => 14.00,
            'max_capacity' => 1,
        ]);
        $schedule = $this->schedule($class, now()->addDays(2), ['max_capacity' => 1]);
        $holder = $this->service()->book($schedule->id, $this->memberWithMembership()->id);

        // Queued by older code: no membership, no note, nothing paid.
        $legacy = ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $this->member()->id,
            'membership_id' => null,
            'status' => 'waitlisted',
            'waitlist_position' => 1,
            'confirmed_at' => null,
            'is_paid' => false,
            'notes' => null,
        ]);
        $schedule->refresh()->update(['waitlist_count' => 1]);

        $this->service()->cancel($holder->id);

        $promoted = $legacy->fresh();
        $this->assertSame('confirmed', $promoted->status);
        $this->assertSame(ClassBookingService::DROP_IN_UNPAID_NOTE, $promoted->notes);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Attendance and no-shows
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function staff_cannot_mark_attendance_or_a_no_show_days_before_the_class(): void
    {
        $owner = $this->owner();
        $class = $this->gymClass();
        $schedule = $this->schedule($class, now()->addDays(3));
        $attend = $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $noShow = $this->service()->book($schedule->id, $this->memberWithMembership()->id);

        $this->actingAs($owner)
            ->postJson(route('classes.bookings.check-in', $attend))
            ->assertStatus(422)
            ->assertJsonPath('message', BookingException::tooEarlyToMarkAttendance()->getMessage());

        $this->actingAs($owner)
            ->postJson(route('classes.bookings.no-show', $noShow))
            ->assertStatus(422)
            ->assertJsonPath('message', BookingException::tooEarlyToMarkNoShow()->getMessage());

        $this->assertSame('confirmed', $attend->fresh()->status);
        $this->assertSame('confirmed', $noShow->fresh()->status);
        $this->assertSame(0, (int) $schedule->fresh()->attended_count);

        // The session page does not offer the buttons yet either.
        $rows = collect(app(ClassScheduleShowPayload::class)->build($owner, $schedule->fresh())['bookings']);
        $this->assertFalse($rows->firstWhere('id', $attend->id)['canCheckIn']);
        $this->assertFalse($rows->firstWhere('id', $noShow->id)['canNoShow']);
    }

    #[Test]
    public function staff_can_mark_attendance_and_no_shows_once_the_class_starts_in_the_gyms_time(): void
    {
        $owner = $this->owner();
        $this->gym->update(['timezone' => 'Asia/Dubai']);
        $class = $this->gymClass();

        // Started ten minutes ago in Dubai (UTC+4); in UTC that wall-clock
        // time is still hours ahead.
        $startedLocal = Carbon::now('Asia/Dubai')->subMinutes(10)->format('Y-m-d H:i:s');
        $schedule = $this->schedule($class, Carbon::parse($startedLocal));
        $attend = $this->booked($schedule, $this->memberWithMembership());
        $noShow = $this->booked($schedule, $this->memberWithMembership());

        $this->actingAs($owner)
            ->postJson(route('classes.bookings.check-in', $attend))
            ->assertOk();

        $this->actingAs($owner)
            ->postJson(route('classes.bookings.no-show', $noShow))
            ->assertOk();

        $this->assertSame('attended', $attend->fresh()->status);
        $this->assertSame('no_show', $noShow->fresh()->status);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Member portal button state
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function the_member_portal_does_not_offer_a_class_the_member_has_no_credits_for(): void
    {
        $class = $this->gymClass([
            'requires_membership' => true,
            'allow_drop_in' => true,
            'drop_in_price' => 14.00,
            'max_capacity' => 1,
        ]);
        $member = $this->member();
        $this->membership($member, limit: 1);
        $this->service()->book($this->schedule($class, now()->addDays(1))->id, $member->id);

        // A full session, which used to offer Join waitlist.
        $full = $this->schedule($class, now()->addDays(2), ['max_capacity' => 1]);
        $this->service()->book($full->id, $this->memberWithMembership()->id);

        $session = collect($this->actingAs($member)
            ->getJson('https://flexfitness.gyms.software/member/classes/data')
            ->assertOk()
            ->json('browse.sessions'))
            ->firstWhere('id', $full->id);

        $this->assertSame('unavailable', $session['state']);
        $this->assertSame('No class credits left', $session['state_note']);

        $this->actingAs($member)
            ->postJson("https://flexfitness.gyms.software/member/classes/{$full->id}/book")
            ->assertStatus(422)
            ->assertExactJson(['message' => BookingException::noClassCreditsLeft()->getMessage()]);
    }

    #[Test]
    public function the_member_portal_tells_a_member_without_a_membership_why_they_cannot_book(): void
    {
        $class = $this->gymClass([
            'requires_membership' => true,
            'allow_drop_in' => true,
            'drop_in_price' => 14.00,
        ]);
        $schedule = $this->schedule($class, now()->addDays(2));
        $member = $this->member();

        $session = collect($this->actingAs($member)
            ->getJson('https://flexfitness.gyms.software/member/classes/data')
            ->assertOk()
            ->json('browse.sessions'))
            ->firstWhere('id', $schedule->id);

        $this->assertSame('unavailable', $session['state']);
        $this->assertSame('Needs an active membership', $session['state_note']);

        $this->actingAs($member)
            ->postJson("https://flexfitness.gyms.software/member/classes/{$schedule->id}/book")
            ->assertStatus(422)
            ->assertExactJson(['message' => BookingException::noActiveMembership()->getMessage()]);
    }

    #[Test]
    public function the_credits_panel_says_when_classes_booked_ahead_are_counted(): void
    {
        $member = $this->member();
        $this->membership($member, limit: 4, attributes: [
            'start_date' => now()->subDays(60)->toDateString(),
            'last_billing_date' => now()->subDays(25)->toDateString(),
            'next_billing_date' => now()->addDays(5)->toDateString(),
        ]);
        $class = $this->gymClass(['requires_membership' => true]);
        $this->service()->book($this->schedule($class, now()->addDays(1))->id, $member->id);
        $this->service()->book($this->schedule($class, now()->addDays(10))->id, $member->id);

        $this->actingAs($member)
            ->getJson('https://flexfitness.gyms.software/member/classes/data')
            ->assertOk()
            ->assertJsonPath('rail.credits.used_label', '2 of 4 used this period, including 1 class booked for a later date');
    }

    // ─────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────

    private function service(): ClassBookingService
    {
        return app(ClassBookingService::class);
    }

    private function owner(): User
    {
        return User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'gym_owner']);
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

    private function membership(User $member, ?int $limit = null, array $attributes = []): Membership
    {
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'has_class_access' => true,
            'class_bookings_per_period' => $limit,
        ]);

        return Membership::factory()->create(array_merge([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subDays(10)->toDateString(),
            'last_billing_date' => now()->subDays(10)->toDateString(),
            'next_billing_date' => now()->addDays(20)->toDateString(),
        ], $attributes));
    }

    /**
     * A confirmed booking written straight in, for sessions the booking
     * service would refuse (already started).
     */
    private function booked(ClassSchedule $schedule, User $member): ClassBooking
    {
        $booking = ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'status' => 'confirmed',
            'confirmed_at' => now(),
        ]);
        $schedule->increment('booked_count');

        return $booking;
    }

    private function gymClass(array $attributes = []): GymClass
    {
        return GymClass::factory()->create(array_merge([
            'gym_id' => $this->gym->id,
            'booking_opens_hours' => 24 * 30,
            'booking_closes_hours' => 0,
        ], $attributes));
    }

    private function schedule(GymClass $class, $startsAt = null, array $attributes = []): ClassSchedule
    {
        $startsAt ??= now()->addDay();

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
