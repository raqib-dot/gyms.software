<?php

namespace Tests\Feature;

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
use App\Services\MembershipService;
use App\Services\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Follow-ups to the class booking fixes: promoted drop-ins who have since
 * bought a membership, the unpaid marker keeping other notes, staff
 * recording a drop-in payment (and who may), the capacity floor, the
 * attendance message, desk renewals on time and after a lapse, member
 * bookings at a gym ahead of UTC and the waitlist job across time zones.
 */
class ClassBookingDeskFollowUpTest extends TestCase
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
            'code' => 'pkg-classes-desk',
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

    #[Test]
    public function a_queued_drop_in_who_has_bought_a_membership_since_uses_a_credit_when_promoted(): void
    {
        $owner = $this->owner();
        $class = $this->dropInClass();
        $schedule = $this->schedule($class, now()->addDays(2), ['max_capacity' => 1]);
        $holder = $this->service()->book($schedule->id, $this->memberWithMembership()->id);

        $member = $this->member();
        $queued = $this->service()->book($schedule->id, $member->id, ['staff_id' => $owner->id]);
        $this->assertSame('waitlisted', $queued->status);
        $this->assertNull($queued->membership_id);

        $membership = $this->membership($member, limit: 2);

        $this->service()->cancel($holder->id);

        $promoted = $queued->fresh();
        $this->assertSame('confirmed', $promoted->status);
        $this->assertSame($membership->id, (int) $promoted->membership_id, 'The class was free: no membership, no credit, no money.');
        $this->assertFalse(ClassBookingService::isUnpaidDropIn($promoted));
        $this->assertSame(1, $membership->fresh()->classesBookedThisPeriod());
    }

    #[Test]
    public function promotion_keeps_the_notes_a_booking_already_had(): void
    {
        $owner = $this->owner();
        $class = $this->dropInClass();
        $schedule = $this->schedule($class, now()->addDays(2), ['max_capacity' => 1]);
        $holder = $this->service()->book($schedule->id, $this->memberWithMembership()->id);

        $queued = ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $this->member()->id,
            'membership_id' => null,
            'status' => 'waitlisted',
            'waitlist_position' => 1,
            'confirmed_at' => null,
            'notes' => 'Booked via kiosk (qr).',
        ]);
        $schedule->refresh()->update(['waitlist_count' => 1]);

        $this->service()->cancel($holder->id);

        $promoted = $queued->fresh();
        $this->assertSame('confirmed', $promoted->status);
        $this->assertStringContainsString('Booked via kiosk (qr).', (string) $promoted->notes);
        $this->assertTrue(ClassBookingService::isUnpaidDropIn($promoted));

        $row = collect(app(ClassScheduleShowPayload::class)->build($owner, $schedule->fresh())['bookings'])
            ->firstWhere('id', $promoted->id);
        $this->assertTrue($row['dropInUnpaid']);
        $this->assertTrue($row['canRecordDropInPayment']);
    }

    #[Test]
    public function staff_record_a_drop_in_payment_once_and_only_for_a_booking_holding_a_place(): void
    {
        $owner = $this->owner();
        $class = $this->dropInClass(['max_capacity' => 1]);
        $schedule = $this->schedule($class, now()->addDays(2), ['max_capacity' => 1]);

        $unpaid = $this->service()->book($schedule->id, $this->member()->id, ['staff_id' => $owner->id]);
        $this->assertSame('confirmed', $unpaid->status);
        $this->assertTrue(ClassBookingService::isUnpaidDropIn($unpaid));

        $waiting = $this->service()->book($schedule->id, $this->member()->id, ['staff_id' => $owner->id]);
        $this->assertSame('waitlisted', $waiting->status);

        $row = $this->row($owner, $schedule, $unpaid);
        $this->assertTrue($row['canRecordDropInPayment']);
        $this->assertSame('£14.00', $row['dropInPriceLabel']);

        $this->actingAs($owner)
            ->postJson(route('classes.bookings.drop-in-paid', $unpaid), ['payment_method' => 'card'])
            ->assertOk()
            ->assertJsonPath('message', 'Drop-in payment recorded.');

        $paid = $unpaid->fresh();
        $this->assertTrue((bool) $paid->is_paid);
        $this->assertSame('card', $paid->payment_method);
        $this->assertNotNull($paid->transaction_id);
        $this->assertFalse(ClassBookingService::isUnpaidDropIn($paid));
        $this->assertSame(1, Transaction::query()->count());
        $this->assertSame(1, Payment::query()->where('payment_method', 'card')->count());

        // A second press writes nothing more.
        $this->actingAs($owner)
            ->postJson(route('classes.bookings.drop-in-paid', $unpaid), ['payment_method' => 'cash'])
            ->assertStatus(422);

        // Nobody pays for a place they do not have yet.
        $this->actingAs($owner)
            ->postJson(route('classes.bookings.drop-in-paid', $waiting), ['payment_method' => 'cash'])
            ->assertStatus(422);

        $this->assertSame(1, Transaction::query()->count());
        $this->assertSame(1, Payment::query()->count());
    }

    #[Test]
    public function capacity_cannot_be_set_below_places_held_by_no_shows(): void
    {
        $owner = $this->owner();
        $class = $this->gymClass(['max_capacity' => 3]);
        $startsAt = now()->addDays(2)->setTime(18, 0);
        $schedule = $this->schedule($class, $startsAt, ['max_capacity' => 3, 'booked_count' => 3]);

        foreach (['confirmed', 'confirmed', 'no_show'] as $status) {
            ClassBooking::factory()->create([
                'gym_id' => $this->gym->id,
                'class_schedule_id' => $schedule->id,
                'user_id' => $this->member()->id,
                'status' => $status,
            ]);
        }

        $this->actingAs($owner)
            ->putJson(route('classes.schedules.update', $schedule), [
                'date' => $startsAt->format('Y-m-d'),
                'start_time' => $startsAt->format('H:i'),
                'duration_minutes' => 60,
                'max_capacity' => 2,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('max_capacity');

        $this->assertSame(3, (int) $schedule->fresh()->max_capacity);
    }

    #[Test]
    public function the_too_early_attendance_message_uses_the_sessions_own_check_in_window(): void
    {
        $owner = $this->owner();
        $schedule = $this->schedule($this->gymClass(), now()->addDays(3), ['checkin_opens_minutes' => 60]);
        $booking = $this->service()->book($schedule->id, $this->memberWithMembership()->id);

        $this->actingAs($owner)
            ->postJson(route('classes.bookings.check-in', $booking))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Attendance can be marked from 60 minutes before the class starts.');
    }

    #[Test]
    public function back_to_back_desk_renewals_do_not_hand_out_a_fresh_allowance(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-01-01 10:00:00', 'UTC'));

        $class = $this->gymClass();
        $member = $this->member();
        // Paid monthly in cash at the desk: a fixed-term membership no
        // billing run touches. A renewal moves renewed_at and the end date,
        // never last_billing_date.
        $membership = $this->membership($member, limit: 2, attributes: [
            'auto_renew' => false,
            'start_date' => '2026-01-01',
            'last_billing_date' => null,
            'next_billing_date' => null,
            'end_date' => '2026-01-31',
        ]);

        // Each renewal comes a day or two before the paid time runs out.
        foreach (['2026-01-30', '2026-03-01', '2026-03-30'] as $day) {
            $this->travelTo(CarbonImmutable::parse($day.' 09:00:00', 'UTC'));
            app(MembershipService::class)->renewMembership($membership->fresh());
        }
        $this->assertSame('2026-05-01', $membership->fresh()->end_date?->toDateString());

        foreach (['2026-03-10 18:00:00', '2026-03-28 18:00:00'] as $startsAt) {
            $this->usedCredit($member, $membership, $class, $startsAt);
        }

        // March's classes were used in the period that started on the 1st.
        // Renewing on the 30th, while paid time was still running, does not
        // wipe them.
        $this->assertSame('2026-03-01', $membership->fresh()->classPeriodStart()?->toDateString());
        $this->assertSame(2, $membership->fresh()->classesBookedThisPeriod());
        $this->assertFalse($membership->fresh()->canBookClass());
    }

    #[Test]
    public function a_member_who_used_their_classes_and_then_lapsed_gets_a_new_period_when_they_renew(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-20 09:00:00', 'UTC'));

        $class = $this->gymClass(['requires_membership' => true]);
        $member = $this->member();
        // Paid up to the 15th, with both classes used before then.
        $membership = $this->membership($member, limit: 2, attributes: [
            'auto_renew' => false,
            'status' => Membership::STATUS_EXPIRED,
            'start_date' => '2026-01-01',
            'last_billing_date' => null,
            'next_billing_date' => null,
            'end_date' => '2026-03-15',
        ]);
        foreach (['2026-03-10 18:00:00', '2026-03-14 18:00:00'] as $startsAt) {
            $this->usedCredit($member, $membership, $class, $startsAt);
        }

        // Back five days after it ran out, paying for a new month. Those
        // two classes belong to the time before the lapse.
        app(MembershipService::class)->renewMembership($membership->fresh());

        $this->assertSame('2026-03-20', $membership->fresh()->classPeriodStart()?->toDateString());
        $this->assertSame(0, $membership->fresh()->classesBookedThisPeriod());

        $booking = $this->service()->book($this->schedule($class, now()->addDay())->id, $member->id);
        $this->assertSame('confirmed', $booking->status);
    }
    #[Test]
    public function a_member_cannot_book_a_class_that_has_started_at_a_gym_ahead_of_utc(): void
    {
        $this->gym->update(['timezone' => 'Pacific/Auckland']);

        // Half an hour ago on the gym's clock, which is still hours away in UTC.
        $startsAt = CarbonImmutable::now('Pacific/Auckland')->subMinutes(30);
        $schedule = $this->schedule($this->gymClass(), null, [
            'starts_at' => $startsAt->format('Y-m-d H:i:s'),
            'ends_at' => $startsAt->addHour()->format('Y-m-d H:i:s'),
        ]);
        $member = $this->memberWithMembership();

        // TenantScope already moves the clock to the gym's zone for this
        // request; the controller does it again in case a path skips it.
        $this->actingAs($member)
            ->postJson("https://flexfitness.gyms.software/member/classes/{$schedule->id}/book")
            ->assertStatus(422)
            ->assertJsonPath('message', 'This class is not available for booking');

        $this->assertSame(0, ClassBooking::query()->where('class_schedule_id', $schedule->id)->count());
    }

    #[Test]
    public function a_coach_cannot_record_drop_in_money(): void
    {
        $owner = $this->owner();
        $coach = User::factory()->create(['gym_id' => $this->gym->id, 'role' => User::ROLE_GYM_COACH]);
        $class = $this->dropInClass(['max_capacity' => 5]);
        $schedule = $this->schedule($class, now()->addDays(2), ['max_capacity' => 5]);
        $unpaid = $this->service()->book($schedule->id, $this->member()->id, ['staff_id' => $owner->id]);

        // The coach sees the money is owed, but is not offered the action.
        $row = $this->row($coach, $schedule, $unpaid);
        $this->assertTrue($row['dropInUnpaid']);
        $this->assertFalse($row['canRecordDropInPayment']);
        $this->assertNull($row['dropInPriceLabel']);

        // A coach can reach the class actions; this one is too early to mark.
        $this->actingAs($coach)
            ->postJson(route('classes.bookings.check-in', $unpaid))
            ->assertStatus(422);

        $this->actingAs($coach)
            ->postJson(route('classes.bookings.drop-in-paid', $unpaid), ['payment_method' => 'cash'])
            ->assertForbidden();

        // Nor by saying it is paid when booking someone in.
        $this->actingAs($coach)
            ->postJson(route('classes.bookings.store'), [
                'schedule_id' => $schedule->id,
                'user_id' => $this->member()->id,
                'drop_in_paid' => true,
                'drop_in_payment_method' => 'cash',
            ])
            ->assertForbidden();

        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(0, Payment::query()->count());
        $this->assertTrue(ClassBookingService::isUnpaidDropIn($unpaid->fresh()));
        $this->assertSame(1, ClassBooking::query()->where('class_schedule_id', $schedule->id)->count());
    }

    #[Test]
    public function no_drop_in_payment_is_offered_once_the_class_has_no_drop_in_price(): void
    {
        $owner = $this->owner();
        $class = $this->dropInClass(['max_capacity' => 5]);
        $schedule = $this->schedule($class, now()->addDays(2), ['max_capacity' => 5]);
        $unpaid = $this->service()->book($schedule->id, $this->member()->id, ['staff_id' => $owner->id]);

        $class->update(['drop_in_price' => 0]);

        $this->assertFalse($this->row($owner, $schedule, $unpaid)['canRecordDropInPayment']);

        $this->actingAs($owner)
            ->postJson(route('classes.bookings.drop-in-paid', $unpaid), ['payment_method' => 'cash'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This class has no drop-in price, so there is no payment to record.');

        $this->assertSame(0, Transaction::query()->count());
    }

    #[Test]
    public function a_drop_in_booked_again_after_a_paid_one_was_cancelled_is_unpaid(): void
    {
        $owner = $this->owner();
        $class = $this->dropInClass(['max_capacity' => 5]);
        $schedule = $this->schedule($class, now()->addDays(2), ['max_capacity' => 5]);
        $member = $this->member();

        $paid = $this->service()->book($schedule->id, $member->id, [
            'staff_id' => $owner->id,
            'drop_in_paid' => true,
            'drop_in_payment_method' => 'cash',
        ]);
        $this->assertTrue((bool) $paid->is_paid);
        $this->service()->cancel($paid->id);

        // The same row comes back for the new booking, without the old payment.
        $again = $this->service()->book($schedule->id, $member->id, ['staff_id' => $owner->id]);

        $this->assertSame($paid->id, $again->id);
        $this->assertFalse((bool) $again->is_paid);
        $this->assertNull($again->transaction_id);
        $this->assertNull($again->amount_paid);
        $this->assertTrue(ClassBookingService::isUnpaidDropIn($again));
        $this->assertTrue($this->row($owner, $schedule, $again)['canRecordDropInPayment']);
    }

    #[Test]
    public function a_queued_drop_in_whose_membership_is_at_another_gym_still_owes_the_drop_in(): void
    {
        $class = $this->dropInClass();
        $schedule = $this->schedule($class, now()->addDays(2), ['max_capacity' => 1]);
        $holder = $this->service()->book($schedule->id, $this->memberWithMembership()->id);

        $member = $this->member();
        $queued = ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'membership_id' => null,
            'status' => 'waitlisted',
            'waitlist_position' => 1,
            'confirmed_at' => null,
            'notes' => ClassBookingService::DROP_IN_UNPAID_NOTE,
        ]);
        $schedule->refresh()->update(['waitlist_count' => 1]);

        // Their only membership is at another gym, with no access here.
        $otherGym = Gym::factory()->create([
            'subdomain' => 'othergym',
            'gym_package_id' => $this->gym->gym_package_id,
            'timezone' => 'UTC',
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $otherGym->id,
            'has_class_access' => true,
            'class_bookings_per_period' => null,
            'allows_linked_gym_access' => false,
        ]);
        Membership::factory()->create([
            'gym_id' => $otherGym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subDays(10)->toDateString(),
            'next_billing_date' => now()->addDays(20)->toDateString(),
        ]);

        $this->service()->cancel($holder->id);

        $promoted = $queued->fresh();
        $this->assertSame('confirmed', $promoted->status);
        $this->assertNull($promoted->membership_id);
        $this->assertTrue(ClassBookingService::isUnpaidDropIn($promoted), 'No credit used here and no money taken.');
    }

    #[Test]
    public function the_waitlist_job_judges_each_session_in_its_own_gyms_zone_and_skips_sessions_nobody_waits_for(): void
    {
        $this->gym->update(['timezone' => 'Pacific/Auckland']);
        $westGym = Gym::factory()->create([
            'subdomain' => 'westgym',
            'gym_package_id' => $this->gym->gym_package_id,
            'timezone' => 'America/Los_Angeles',
        ]);

        // Started half an hour ago on the gym's clock: still hours away in UTC.
        $started = $this->sessionWithOneWaiting($this->gym, CarbonImmutable::now('Pacific/Auckland')->subMinutes(30));
        // Two hours away on the gym's clock: already hours ago in UTC.
        $upcoming = $this->sessionWithOneWaiting($westGym, CarbonImmutable::now('America/Los_Angeles')->addHours(2));
        // A free place and nobody waiting.
        $empty = $this->schedule($this->gymClass(['max_capacity' => 1]), null, [
            'starts_at' => CarbonImmutable::now('Pacific/Auckland')->addDay()->format('Y-m-d H:i:s'),
            'ends_at' => CarbonImmutable::now('Pacific/Auckland')->addDay()->addHour()->format('Y-m-d H:i:s'),
            'max_capacity' => 1,
        ]);

        $job = new class extends ProcessWaitlistPromotions {
            /** @var array<int, string> */
            public array $seen = [];

            protected function processScheduleWaitlist(ClassSchedule $schedule): int
            {
                $this->seen[(int) $schedule->id] = date_default_timezone_get();

                return parent::processScheduleWaitlist($schedule);
            }
        };
        $job->handle();

        $this->assertSame('Pacific/Auckland', $job->seen[$started['schedule']->id] ?? null);
        $this->assertSame('America/Los_Angeles', $job->seen[$upcoming['schedule']->id] ?? null);
        $this->assertArrayNotHasKey($empty->id, $job->seen);

        $this->assertSame('waitlisted', $started['booking']->fresh()->status, 'That class is already under way.');
        $this->assertSame('confirmed', $upcoming['booking']->fresh()->status);
        $this->assertSame('UTC', date_default_timezone_get());
    }

    // Helpers

    /**
     * @return array<string, mixed>
     */
    private function row(User $viewer, ClassSchedule $schedule, ClassBooking $booking): array
    {
        return collect(app(ClassScheduleShowPayload::class)->build($viewer, $schedule->fresh())['bookings'])
            ->firstWhere('id', $booking->id);
    }

    private function usedCredit(User $member, Membership $membership, GymClass $class, string $startsAt): void
    {
        ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $this->schedule($class, CarbonImmutable::parse($startsAt))->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'status' => 'attended',
        ]);
    }

    /**
     * A one-place session at $gym, starting at $startsAt on the gym's own
     * clock, with the place free and one member waiting who can take it.
     *
     * @return array{schedule: ClassSchedule, booking: ClassBooking}
     */
    private function sessionWithOneWaiting(Gym $gym, CarbonImmutable $startsAt): array
    {
        $class = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'max_capacity' => 1,
            'requires_membership' => false,
        ]);
        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $class->id,
            'starts_at' => $startsAt->format('Y-m-d H:i:s'),
            'ends_at' => $startsAt->addHour()->format('Y-m-d H:i:s'),
            'max_capacity' => 1,
            'booked_count' => 0,
            'waitlist_count' => 1,
            'status' => 'scheduled',
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);
        $booking = ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'membership_id' => null,
            'status' => 'waitlisted',
            'waitlist_position' => 1,
            'confirmed_at' => null,
        ]);

        return ['schedule' => $schedule, 'booking' => $booking];
    }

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
            'billing_period' => 'monthly',
            'billing_interval' => 1,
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

    private function dropInClass(array $attributes = []): GymClass
    {
        return $this->gymClass(array_merge([
            'requires_membership' => true,
            'allow_drop_in' => true,
            'drop_in_price' => 14.00,
            'max_capacity' => 1,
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
