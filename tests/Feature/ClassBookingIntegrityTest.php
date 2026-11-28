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
use App\Models\OfflineHubEvent;
use App\Models\OfflineOutboxEntry;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ClassBookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Class credits, waitlists, drop-ins and late cancellations.
 *
 * Each test here pins a bug that let a member book more (or fewer) classes
 * than they paid for, let a class fill past its capacity, or wrote money into
 * the books that nobody took.
 */
class ClassBookingIntegrityTest extends TestCase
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
            'code' => 'pkg-classes-integrity',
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
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Class credits
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function the_class_limit_starts_again_when_the_membership_renews(): void
    {
        $member = $this->member();
        $membership = $this->membership($member, limit: 2, attributes: [
            'start_date' => now()->subDays(40)->toDateString(),
            'last_billing_date' => now()->subDays(5)->toDateString(),
            'next_billing_date' => now()->addDays(25)->toDateString(),
            // What the old counter had reached by the end of last month.
            'classes_booked_this_period' => 2,
        ]);

        // Last month's two classes, both used.
        $class = $this->gymClass(['requires_membership' => true]);
        foreach ([36, 35] as $daysAgo) {
            $past = $this->schedule($class, now()->subDays($daysAgo));
            ClassBooking::factory()->create([
                'gym_id' => $this->gym->id,
                'class_schedule_id' => $past->id,
                'user_id' => $member->id,
                'membership_id' => $membership->id,
                'status' => 'attended',
                'booked_at' => now()->subDays($daysAgo + 1),
                'confirmed_at' => now()->subDays($daysAgo + 1),
            ]);
        }

        $booking = $this->service()->book($this->schedule($class)->id, $member->id);

        $this->assertSame('confirmed', $booking->status);
    }

    #[Test]
    public function cancelling_in_good_time_gives_the_class_credit_back(): void
    {
        $member = $this->member();
        $this->membership($member, limit: 1);
        $class = $this->gymClass(['requires_membership' => true, 'cancellation_hours' => 12]);

        $first = $this->service()->book($this->schedule($class, now()->addDays(3))->id, $member->id);
        $this->service()->cancel($first->id);

        $second = $this->service()->book($this->schedule($class, now()->addDays(4))->id, $member->id);

        $this->assertSame('confirmed', $second->status);
    }

    #[Test]
    public function a_late_cancellation_still_uses_the_credit(): void
    {
        $member = $this->member();
        $this->membership($member, limit: 1);
        $class = $this->gymClass(['requires_membership' => true, 'cancellation_hours' => 12]);

        $first = $this->service()->book($this->schedule($class, now()->addHours(2))->id, $member->id);
        $this->service()->cancel($first->id);

        $this->expectException(BookingException::class);
        $this->service()->book($this->schedule($class, now()->addDays(4))->id, $member->id);
    }

    #[Test]
    public function the_member_portal_credit_count_follows_real_bookings(): void
    {
        $member = $this->member();
        $membership = $this->membership($member, limit: 4, attributes: [
            'classes_booked_this_period' => 4,
        ]);

        $this->assertSame(0, $membership->classesBookedThisPeriod());

        $class = $this->gymClass(['requires_membership' => true]);
        $this->service()->book($this->schedule($class)->id, $member->id);

        $this->assertSame(1, $membership->fresh()->classesBookedThisPeriod());
    }

    #[Test]
    public function the_class_limit_starts_again_after_a_renewal_at_the_desk(): void
    {
        $member = $this->member();
        // A fixed-term membership, last paid 40 days ago, that ran out three
        // days ago. The desk renewal never touches last_billing_date.
        $membership = $this->membership($member, limit: 2, attributes: [
            'auto_renew' => false,
            'status' => Membership::STATUS_EXPIRED,
            'start_date' => now()->subDays(40)->toDateString(),
            'last_billing_date' => now()->subDays(40)->toDateString(),
            'next_billing_date' => null,
            'end_date' => now()->subDays(3)->toDateString(),
        ]);
        $membership->membershipPlan->update(['duration_days' => 30]);

        // Both credits went on classes inside the period the monthly
        // rollover gives today, so only the renewal can free them.
        $class = $this->gymClass(['requires_membership' => true]);
        $this->usedCredits($member, $membership, $class, [5, 4]);
        $this->assertSame(2, $membership->fresh()->classesBookedThisPeriod());

        app(\App\Services\MembershipService::class)->renewMembership($membership->fresh());

        $this->assertSame(0, $membership->fresh()->classesBookedThisPeriod());
        $booking = $this->service()->book($this->schedule($class)->id, $member->id);

        $this->assertSame('confirmed', $booking->status);
    }

    #[Test]
    public function an_early_renewal_at_the_desk_does_not_hand_out_a_second_allowance(): void
    {
        $member = $this->member();
        // Paid 20 days ago, next payment in 10 days, both credits used.
        $membership = $this->membership($member, limit: 2, attributes: [
            'auto_renew' => true,
            'start_date' => now()->subDays(50)->toDateString(),
            'last_billing_date' => now()->subDays(20)->toDateString(),
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);
        $class = $this->gymClass(['requires_membership' => true]);
        $this->usedCredits($member, $membership, $class, [5, 4]);

        // Renewing early buys the period after this one; it does not start
        // this one again.
        app(\App\Services\MembershipService::class)->renewMembership($membership->fresh());

        $this->assertSame(2, $membership->fresh()->classesBookedThisPeriod());
        $this->expectException(BookingException::class);
        $this->service()->book($this->schedule($class)->id, $member->id);
    }

    #[Test]
    public function the_class_period_keeps_the_billing_day_through_short_months(): void
    {
        $this->travelTo(Carbon::parse('2026-05-10 12:00:00'));

        $member = $this->member();
        $membership = $this->membership($member, limit: 2, attributes: [
            'start_date' => '2026-01-31',
            'last_billing_date' => null,
            'next_billing_date' => null,
        ]);

        // 31 Jan, 28 Feb, 31 Mar, 30 Apr: each measured from 31 Jan. Chained
        // month on month it drifted to the 28th and stayed there.
        $this->assertSame('2026-04-30', $membership->fresh()->classPeriodStart()->toDateString());
    }

    #[Test]
    public function the_class_limit_rolls_over_each_month_without_a_billing_date(): void
    {
        $member = $this->member();
        $membership = $this->membership($member, limit: 2, attributes: [
            'start_date' => now()->subDays(40)->toDateString(),
            'last_billing_date' => null,
            'next_billing_date' => null,
        ]);

        $class = $this->gymClass(['requires_membership' => true]);
        $this->usedCredits($member, $membership, $class, [36, 35]);

        $this->assertSame(0, $membership->fresh()->classesBookedThisPeriod());
        $this->assertSame('confirmed', $this->service()->book($this->schedule($class)->id, $member->id)->status);
    }

    #[Test]
    public function classes_booked_ahead_for_next_period_use_next_periods_credits(): void
    {
        $member = $this->member();
        $membership = $this->membership($member, limit: 2, attributes: [
            'start_date' => now()->subDays(60)->toDateString(),
            'last_billing_date' => now()->subDays(25)->toDateString(),
            'next_billing_date' => now()->addDays(5)->toDateString(),
        ]);
        $class = $this->gymClass(['requires_membership' => true]);

        // At the end of this period, book both of next period's classes.
        $this->service()->book($this->schedule($class, now()->addDays(10))->id, $member->id);
        $this->service()->book($this->schedule($class, now()->addDays(11))->id, $member->id);

        // The renewal payment lands and a new period starts.
        $this->travel(6)->days();
        $membership->update([
            'last_billing_date' => now()->toDateString(),
            'next_billing_date' => now()->addMonthNoOverflow()->toDateString(),
        ]);

        $this->assertSame(2, $membership->fresh()->classesBookedThisPeriod());

        $this->expectException(BookingException::class);
        $this->service()->book($this->schedule($class, now()->addDays(12))->id, $member->id);
    }
    // ─────────────────────────────────────────────────────────────────────
    // Late cancellations
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function cancelling_days_ahead_is_not_a_late_cancellation(): void
    {
        $member = $this->member();
        $this->membership($member);
        $class = $this->gymClass(['cancellation_hours' => 12]);

        $booking = $this->service()->book($this->schedule($class, now()->addDays(3))->id, $member->id);
        $cancelled = $this->service()->cancel($booking->id);

        $this->assertFalse((bool) $cancelled->late_cancellation);
    }

    #[Test]
    public function cancelling_inside_the_window_is_a_late_cancellation(): void
    {
        $member = $this->member();
        $this->membership($member);
        $class = $this->gymClass(['cancellation_hours' => 12]);

        $booking = $this->service()->book($this->schedule($class, now()->addHours(2))->id, $member->id);
        $cancelled = $this->service()->cancel($booking->id);

        $this->assertTrue((bool) $cancelled->late_cancellation);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Waitlist
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function the_waitlist_job_moves_the_class_counters_so_the_class_cannot_be_overbooked(): void
    {
        $class = $this->gymClass(['max_capacity' => 10, 'waitlist_max' => 5]);
        $schedule = $this->schedule($class, now()->addDay(), ['max_capacity' => 10]);

        for ($i = 0; $i < 10; $i++) {
            $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        }
        $waiting = [];
        for ($i = 0; $i < 3; $i++) {
            $waiting[] = $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        }

        // Staff raise the capacity; nobody is promoted there and then.
        $schedule->refresh()->update(['max_capacity' => 12]);

        (new ProcessWaitlistPromotions)->handle();

        $schedule->refresh();
        $this->assertSame(12, (int) $schedule->booked_count);
        $this->assertSame(1, (int) $schedule->waitlist_count);
        $this->assertSame('confirmed', $waiting[0]->fresh()->status);
        $this->assertSame('confirmed', $waiting[1]->fresh()->status);
        $this->assertSame(1, (int) $waiting[2]->fresh()->waitlist_position);

        // The class is full again, so the next person waits.
        $late = $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $this->assertSame('waitlisted', $late->status);
        $this->assertSame(12, ClassBooking::query()
            ->where('class_schedule_id', $schedule->id)
            ->where('status', 'confirmed')
            ->count());
    }

    #[Test]
    public function a_new_waitlister_joins_behind_everyone_already_waiting(): void
    {
        $class = $this->gymClass(['max_capacity' => 2, 'waitlist_max' => 10]);
        $schedule = $this->schedule($class, now()->addDays(3), ['max_capacity' => 2]);

        $m1 = $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $m2 = $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $a = $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $b = $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $c = $this->service()->book($schedule->id, $this->memberWithMembership()->id);

        $this->service()->cancel($m1->id);
        $this->service()->cancel($m2->id);

        $this->assertSame('confirmed', $a->fresh()->status);
        $this->assertSame('confirmed', $b->fresh()->status);
        $this->assertSame(1, (int) $c->fresh()->waitlist_position);

        $e = $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $this->assertGreaterThan((int) $c->fresh()->waitlist_position, (int) $e->waitlist_position);

        // The next free place goes to C, who has waited longest.
        $this->service()->cancel($a->id);
        $this->assertSame('confirmed', $c->fresh()->status);
        $this->assertSame('waitlisted', $e->fresh()->status);
    }

    #[Test]
    public function promotion_uses_a_class_credit_and_skips_a_member_who_has_none_left(): void
    {
        $class = $this->gymClass(['requires_membership' => true, 'max_capacity' => 1, 'waitlist_max' => 5]);
        $first = $this->schedule($class, now()->addDays(2), ['max_capacity' => 1]);
        $second = $this->schedule($class, now()->addDays(3), ['max_capacity' => 1]);

        $holderA = $this->service()->book($first->id, $this->memberWithMembership()->id);
        $holderB = $this->service()->book($second->id, $this->memberWithMembership()->id);

        // One credit left, waiting on two full classes.
        $member = $this->member();
        $this->membership($member, limit: 1);
        $waitA = $this->service()->book($first->id, $member->id);
        $waitB = $this->service()->book($second->id, $member->id);
        $other = $this->service()->book($second->id, $this->memberWithMembership()->id);

        $this->service()->cancel($holderA->id);
        $this->service()->cancel($holderB->id);

        $this->assertSame('confirmed', $waitA->fresh()->status);
        $this->assertSame('waitlisted', $waitB->fresh()->status, 'Promoted past the plan limit.');
        $this->assertSame('confirmed', $other->fresh()->status);
        $this->assertSame(1, (int) $second->fresh()->booked_count);
    }

    #[Test]
    public function promotion_skips_a_member_whose_membership_ended_while_waiting(): void
    {
        $class = $this->gymClass(['requires_membership' => true, 'max_capacity' => 1, 'waitlist_max' => 5]);
        $schedule = $this->schedule($class, now()->addDays(2), ['max_capacity' => 1]);

        $holder = $this->service()->book($schedule->id, $this->memberWithMembership()->id);

        $member = $this->member();
        $membership = $this->membership($member);
        $waiting = $this->service()->book($schedule->id, $member->id);

        $membership->update(['status' => Membership::STATUS_EXPIRED, 'expired_at' => now()]);

        $this->service()->cancel($holder->id);

        $this->assertSame('waitlisted', $waiting->fresh()->status);
        $this->assertSame(0, (int) $schedule->fresh()->booked_count);
    }

    #[Test]
    public function promotion_uses_a_credit_on_the_membership_the_member_holds_now(): void
    {
        $class = $this->gymClass(['requires_membership' => true, 'max_capacity' => 1, 'waitlist_max' => 5]);
        $schedule = $this->schedule($class, now()->addDays(2), ['max_capacity' => 1]);
        $holder = $this->service()->book($schedule->id, $this->memberWithMembership()->id);

        // Joined the queue on last month's membership.
        $member = $this->member();
        $old = $this->membership($member, limit: 1, attributes: [
            'start_date' => now()->subDays(40)->toDateString(),
        ]);
        $waiting = $this->service()->book($schedule->id, $member->id);
        $this->assertSame($old->id, (int) $waiting->membership_id);

        // Renewed onto a new membership row (one class a period) while waiting.
        $old->update(['status' => Membership::STATUS_EXPIRED, 'expired_at' => now()]);
        $new = $this->membership($member, limit: 1, attributes: [
            'start_date' => now()->toDateString(),
            'last_billing_date' => now()->toDateString(),
        ]);

        $this->service()->cancel($holder->id);

        $promoted = $waiting->fresh();
        $this->assertSame('confirmed', $promoted->status);
        $this->assertSame($new->id, (int) $promoted->membership_id);
        $this->assertSame(1, $new->fresh()->classesBookedThisPeriod());
        $this->assertSame(1, (int) $new->fresh()->classes_booked_this_period);

        // The one credit is spent, so the plan limit holds.
        $this->expectException(BookingException::class);
        $this->service()->book($this->schedule($class, now()->addDays(3))->id, $member->id);
    }

    #[Test]
    public function cancelling_a_no_show_frees_the_place_for_the_waitlist(): void
    {
        $class = $this->gymClass(['max_capacity' => 2, 'waitlist_max' => 5]);
        $schedule = $this->schedule($class, now()->addDays(2), ['max_capacity' => 2]);

        $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $noShow = $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $waiting = $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $this->assertSame('waitlisted', $waiting->status);

        // A no-show marked before the class, as older code allowed (the
        // service now refuses one until the class starts). Rows like this
        // are still in the database.
        $noShow->fresh()->markNoShow();
        $this->assertSame(2, (int) $schedule->fresh()->booked_count);

        $this->service()->cancel($noShow->id);

        $this->assertSame('confirmed', $waiting->fresh()->status);
        $schedule->refresh();
        $this->assertSame(2, (int) $schedule->booked_count);
        $this->assertSame(0, (int) $schedule->waitlist_count);
        $this->assertSame(2, ClassBooking::query()
            ->where('class_schedule_id', $schedule->id)
            ->whereIn('status', ['confirmed', 'attended'])
            ->count());
    }

    #[Test]
    public function cancelling_a_no_show_with_nobody_waiting_lets_the_next_member_book(): void
    {
        $class = $this->gymClass(['max_capacity' => 1, 'waitlist_max' => 5]);
        $schedule = $this->schedule($class, now()->addDays(2), ['max_capacity' => 1]);

        $noShow = $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        // A no-show marked before the class, as older code allowed (the
        // service now refuses one until the class starts). Rows like this
        // are still in the database.
        $noShow->fresh()->markNoShow();
        $this->service()->cancel($noShow->id);

        $this->assertSame(0, (int) $schedule->fresh()->booked_count);
        $next = $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $this->assertSame('confirmed', $next->status);
    }

    #[Test]
    public function cancel_locks_the_session_before_handing_the_place_on(): void
    {
        $class = $this->gymClass(['max_capacity' => 1, 'waitlist_max' => 5]);
        $schedule = $this->schedule($class, now()->addDays(2), ['max_capacity' => 1]);
        $holder = $this->service()->book($schedule->id, $this->memberWithMembership()->id);
        $this->service()->book($schedule->id, $this->memberWithMembership()->id);

        $queries = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });

        $this->service()->cancel($holder->id);

        $scheduleLock = collect($queries)->search(fn (string $sql) => str_contains($sql, 'from `class_schedules`')
            && str_contains($sql, 'for update'));
        $bookingWrite = collect($queries)->search(fn (string $sql) => str_starts_with($sql, 'update `class_bookings`'));

        $this->assertNotFalse($scheduleLock, 'The session row was never locked.');
        $this->assertNotFalse($bookingWrite);
        $this->assertLessThan($bookingWrite, $scheduleLock, 'The session was locked only after the booking changed.');
    }

    #[Test]
    public function marking_attended_locks_the_session_before_the_booking_as_cancel_does(): void
    {
        // Locked the other way round, a member cancelling while staff ticked
        // them attended could deadlock, and one of the two failed.
        $class = $this->gymClass(['max_capacity' => 5]);
        $schedule = $this->schedule($class, now()->addMinutes(10), ['max_capacity' => 5]);
        $booking = $this->service()->book($schedule->id, $this->memberWithMembership()->id);

        $queries = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });

        $this->service()->markAttended($booking->id);

        $scheduleLock = collect($queries)->search(fn (string $sql) => str_contains($sql, 'from `class_schedules`')
            && str_contains($sql, 'for update'));
        $bookingLock = collect($queries)->search(fn (string $sql) => str_contains($sql, 'from `class_bookings`')
            && str_contains($sql, 'for update'));

        $this->assertNotFalse($scheduleLock, 'The session row was never locked.');
        $this->assertNotFalse($bookingLock, 'The booking row was never locked.');
        $this->assertLessThan($bookingLock, $scheduleLock, 'The booking was locked before the session.');

        $this->assertSame('attended', $booking->fresh()->status);
        $this->assertSame(1, (int) $schedule->fresh()->attended_count);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Drop-ins
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_member_booking_online_cannot_take_a_paid_drop_in_without_paying(): void
    {
        $member = $this->member();
        $class = $this->gymClass([
            'requires_membership' => true,
            'allow_drop_in' => true,
            'drop_in_price' => 10.00,
        ]);
        $schedule = $this->schedule($class);

        $this->actingAs($member)
            ->postJson("https://flexfitness.gyms.software/member/classes/{$schedule->id}/book")
            ->assertStatus(422)
            ->assertExactJson(["message" => BookingException::noActiveMembership()->getMessage()]);

        // The browser API calls the service the same way: no options.
        try {
            $this->service()->book($schedule->id, $member->id);
            $this->fail('A drop-in was sold with no payment step.');
        } catch (BookingException) {
        }

        $this->assertSame(0, ClassBooking::query()->where('class_schedule_id', $schedule->id)->count());
        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(0, Payment::query()->count());
    }

    #[Test]
    public function staff_can_still_sell_a_drop_in_at_the_desk_in_the_gyms_currency(): void
    {
        $this->gym->update(['currency' => 'EUR']);
        $staff = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'gym_owner']);
        $member = $this->member();
        $class = $this->gymClass([
            'requires_membership' => true,
            'allow_drop_in' => true,
            'drop_in_price' => 10.00,
        ]);

        $booking = $this->service()->book($this->schedule($class)->id, $member->id, [
            'staff_id' => $staff->id,
            'drop_in_paid' => true,
        ]);

        $this->assertSame('confirmed', $booking->status);
        $this->assertTrue((bool) $booking->is_paid);
        $this->assertSame('EUR', Transaction::query()->firstOrFail()->currency);
        $this->assertSame('EUR', Payment::query()->firstOrFail()->currency);
    }

    #[Test]
    public function a_drop_in_sold_on_the_hub_sends_the_sale_to_the_cloud(): void
    {
        $member = $this->member();
        $class = $this->gymClass([
            'requires_membership' => true,
            'allow_drop_in' => true,
            'drop_in_price' => 10.00,
        ]);
        $schedule = $this->schedule($class);

        config([
            'offline.role' => 'hub',
            'offline.hub.gym_id' => (int) $this->gym->id,
            'offline.hub.uuid' => 'hub-uuid',
            'offline.hub.token' => 'hub-token',
            'offline.hub.cloud_url' => 'https://example.test',
        ]);

        $staff = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'gym_owner']);
        $booking = $this->service()->book($schedule->id, $member->id, [
            'staff_id' => $staff->id,
            'drop_in_paid' => true,
        ]);

        $entry = OfflineOutboxEntry::query()
            ->where('event_type', OfflineHubEvent::TYPE_CLASS_BOOKED)
            ->latest('id')
            ->firstOrFail();

        $tables = collect($entry->payload)->pluck('table')->all();
        $transaction = Transaction::query()->firstOrFail();

        $this->assertContains('transactions', $tables);
        $this->assertContains('transaction_items', $tables);
        $this->assertContains('payments', $tables);
        $this->assertSame(
            $transaction->uuid,
            collect($entry->payload)->firstWhere('table', 'transactions')['row']['uuid']
        );

        // The sale lands first, so the booking's transaction link resolves.
        $this->assertLessThan(
            array_search('class_bookings', $tables, true),
            array_search('transactions', $tables, true)
        );
        $this->assertTrue((bool) $booking->is_paid);
    }

    #[Test]
    public function the_kiosk_sends_a_drop_in_to_reception_instead_of_writing_a_cash_sale(): void
    {
        $member = $this->member();

        foreach ([true, false] as $requiresMembership) {
            $class = $this->gymClass([
                'requires_membership' => $requiresMembership,
                'allow_drop_in' => true,
                'drop_in_price' => 10.00,
            ]);
            $schedule = $this->schedule($class);

            try {
                $this->service()->book($schedule->id, $member->id, ['kiosk_method' => 'pin', 'terminal_id' => 'T1']);
                $this->fail('The kiosk sold a drop-in it has no way to take money for.');
            } catch (BookingException $e) {
                $this->assertSame(BookingException::dropInAtReception()->getMessage(), $e->getMessage());
            }

            $this->assertSame(0, ClassBooking::query()->where('class_schedule_id', $schedule->id)->count());
            $this->assertSame(0, (int) $schedule->fresh()->booked_count);
        }

        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(0, Payment::query()->count());
    }

    #[Test]
    public function a_desk_drop_in_nobody_marked_as_paid_is_booked_unpaid_with_no_sale(): void
    {
        $staff = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'gym_owner']);
        $member = $this->member();
        $class = $this->gymClass([
            'requires_membership' => true,
            'allow_drop_in' => true,
            'drop_in_price' => 10.00,
        ]);

        $booking = $this->service()->book($this->schedule($class)->id, $member->id, ['staff_id' => $staff->id]);

        $this->assertSame('confirmed', $booking->status);
        $this->assertFalse((bool) $booking->is_paid);
        $this->assertNull($booking->transaction_id);
        $this->assertSame(ClassBookingService::DROP_IN_UNPAID_NOTE, $booking->notes);
        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(0, Payment::query()->count());
    }

    #[Test]
    public function staff_booking_a_paid_drop_in_through_the_desk_page_records_who_sold_it(): void
    {
        $owner = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'gym_owner']);
        $member = $this->member();
        $class = $this->gymClass([
            'requires_membership' => true,
            'allow_drop_in' => true,
            'drop_in_price' => 10.00,
        ]);
        $schedule = $this->schedule($class);

        $this->actingAs($owner)
            ->post(route('classes.bookings.store'), [
                'schedule_id' => $schedule->id,
                'user_id' => $member->id,
                'drop_in_paid' => '1',
                'drop_in_payment_method' => 'card',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $booking = ClassBooking::query()->where('class_schedule_id', $schedule->id)->firstOrFail();
        $transaction = Transaction::query()->firstOrFail();
        $payment = Payment::query()->firstOrFail();

        $this->assertSame('confirmed', $booking->status);
        $this->assertTrue((bool) $booking->is_paid);
        $this->assertSame('card', $booking->payment_method);
        $this->assertSame($transaction->id, (int) $booking->transaction_id);
        $this->assertSame($owner->id, (int) $transaction->staff_id);
        $this->assertSame('paid', $transaction->payment_status);
        $this->assertStringNotContainsString('kiosk', strtolower((string) $transaction->notes));
        $this->assertSame('card', $payment->payment_method);
        $this->assertSame('desk', $payment->metadata['source'] ?? null);
    }

    #[Test]
    public function staff_booking_a_drop_in_through_the_desk_page_without_payment_is_told_it_is_unpaid(): void
    {
        $owner = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'gym_owner']);
        $member = $this->member();
        $class = $this->gymClass([
            'requires_membership' => true,
            'allow_drop_in' => true,
            'drop_in_price' => 10.00,
        ]);
        $schedule = $this->schedule($class);

        $this->actingAs($owner)
            ->post(route('classes.bookings.store'), [
                'schedule_id' => $schedule->id,
                'user_id' => $member->id,
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Member booked. The drop-in has not been paid yet.');

        $booking = ClassBooking::query()->where('class_schedule_id', $schedule->id)->firstOrFail();
        $this->assertSame('confirmed', $booking->status);
        $this->assertFalse((bool) $booking->is_paid);
        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(0, Payment::query()->count());
    }

    #[Test]
    public function a_paid_desk_drop_in_is_not_put_on_the_waitlist(): void
    {
        $staff = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'gym_owner']);
        $class = $this->gymClass([
            'requires_membership' => true,
            'allow_drop_in' => true,
            'drop_in_price' => 10.00,
            'max_capacity' => 1,
        ]);
        $schedule = $this->schedule($class, null, ['max_capacity' => 1]);
        $this->service()->book($schedule->id, $this->memberWithMembership()->id);

        // The money has been taken for a place that is not there; staff must
        // hear that now, not find a queued booking and no sale later.
        try {
            $this->service()->book($schedule->id, $this->member()->id, [
                'staff_id' => $staff->id,
                'drop_in_paid' => true,
            ]);
            $this->fail('A paid drop-in was put on the waitlist.');
        } catch (BookingException $e) {
            $this->assertSame(BookingException::classFull()->getMessage(), $e->getMessage());
        }

        $this->assertSame(0, (int) $schedule->fresh()->waitlist_count);
        $this->assertSame(0, Transaction::query()->count());
    }

    // ─────────────────────────────────────────────────────────────────────
    // Cache
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function booking_a_class_does_not_empty_the_whole_cache(): void
    {
        $path = storage_path('framework/cache/test-class-booking-'.getmypid());
        config([
            'cache.default' => 'file',
            'cache.stores.file.path' => $path,
            'cache.stores.file.lock_path' => $path,
        ]);
        Cache::forgetDriver('file');
        Cache::setDefaultDriver('file');

        try {
            Cache::put('rate-limit-sentinel', 'kept', 600);
            Cache::put('tags:reporting:class_stats_'.$this->gym->id, ['stale'], 600);

            $member = $this->memberWithMembership();
            $schedule = $this->schedule($this->gymClass());
            $booking = $this->service()->book($schedule->id, $member->id);
            $this->service()->cancel($booking->id);

            $this->assertSame('kept', Cache::get('rate-limit-sentinel'));
            $this->assertNull(Cache::get('tags:reporting:class_stats_'.$this->gym->id));
        } finally {
            Cache::flush();
            File::deleteDirectory($path);
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────

    private function service(): ClassBookingService
    {
        return app(ClassBookingService::class);
    }

    private function member(): User
    {
        return User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);
    }

    /**
     * Attended bookings for classes held the given number of days ago.
     *
     * @param  array<int, int>  $daysAgo
     */
    private function usedCredits(User $member, Membership $membership, GymClass $class, array $daysAgo): void
    {
        foreach ($daysAgo as $days) {
            ClassBooking::factory()->create([
                'gym_id' => $this->gym->id,
                'class_schedule_id' => $this->schedule($class, now()->subDays($days))->id,
                'user_id' => $member->id,
                'membership_id' => $membership->id,
                'status' => 'attended',
                'booked_at' => now()->subDays($days + 1),
                'confirmed_at' => now()->subDays($days + 1),
            ]);
        }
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
