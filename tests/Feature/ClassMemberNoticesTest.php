<?php

namespace Tests\Feature;

use App\Jobs\ProcessWaitlistPromotions;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\User;
use App\Notifications\ClassSessionCancelledNotification;
use App\Notifications\WaitlistPromotedNotification;
use App\Services\ClassBookingService;
use App\Support\EmailConsent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Members are told when a class place is handed to them from the waitlist,
 * and when staff delete a session they were booked on. Both used to change
 * the booking with nobody told: a promoted member lost a class credit for a
 * class they did not know about, and members of a deleted session turned up
 * for a class that no longer existed.
 */
class ClassMemberNoticesTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $trainer;

    protected function setUp(): void
    {
        parent::setUp();

        $package = GymPackage::query()->create([
            'code' => 'class-notices-'.uniqid(),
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
            'subdomain' => 'noticesgym',
            'gym_package_id' => $package->id,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        $this->trainer = User::factory()->trainer()->create([
            'gym_id' => $this->gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Waitlist promotion by the scheduled job
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function the_waitlist_job_tells_each_promoted_member_and_respects_their_email_choice(): void
    {
        $class = $this->gymClass(['max_capacity' => 1, 'waitlist_max' => 5]);
        $schedule = $this->schedule($class, now()->addDay(), ['max_capacity' => 1]);

        $holder = $this->member();
        $emailed = $this->member();
        $portalOnly = $this->member([EmailConsent::MEMBER_EMAIL_OPT_OUT => true]);
        $stillWaiting = $this->member();

        $service = app(ClassBookingService::class);
        $service->book($schedule->id, $holder->id);
        $service->book($schedule->id, $emailed->id);
        $service->book($schedule->id, $portalOnly->id);
        $service->book($schedule->id, $stillWaiting->id);

        // Staff raise the capacity; nobody is promoted there and then.
        $schedule->refresh()->update(['max_capacity' => 3]);

        Notification::fake();

        (new ProcessWaitlistPromotions)->handle();

        Notification::assertSentTo(
            $emailed,
            WaitlistPromotedNotification::class,
            fn ($notification, array $channels) => $channels === ['mail', 'database']
        );
        Notification::assertSentTo(
            $portalOnly,
            WaitlistPromotedNotification::class,
            fn ($notification, array $channels) => $channels === ['database']
        );
        Notification::assertNotSentTo($holder, WaitlistPromotedNotification::class);
        Notification::assertNotSentTo($stillWaiting, WaitlistPromotedNotification::class);
        Notification::assertSentTimes(WaitlistPromotedNotification::class, 2);
    }

    #[Test]
    public function a_promotion_notice_is_not_sent_once_the_place_has_been_cancelled(): void
    {
        $class = $this->gymClass();
        $schedule = $this->schedule($class, now()->addDay());
        $member = $this->member();

        $booking = ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'status' => 'confirmed',
        ]);

        // Queued, and the member cancels before it goes out.
        $notice = new WaitlistPromotedNotification($booking);
        $booking->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        Notification::fake();
        $member->notify($notice);

        Notification::assertNotSentTo($member, WaitlistPromotedNotification::class);
    }

    #[Test]
    public function the_promotion_email_names_the_class_links_to_the_gym_and_asks_an_unpaid_drop_in_to_pay(): void
    {
        config(['cluster.cloudflare.base_domain' => 'gyms.software']);

        $class = $this->gymClass(['name' => 'Morning Spin']);
        $schedule = $this->schedule($class, now()->addDay()->setTime(7, 30));
        $member = $this->member();

        $booking = ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'status' => 'confirmed',
            'is_paid' => false,
            'notes' => ClassBookingService::DROP_IN_UNPAID_NOTE,
        ]);

        $mail = (new WaitlistPromotedNotification($booking))->toMail($member);
        $lines = implode("\n", $mail->introLines).implode("\n", $mail->outroLines);

        $this->assertSame('You have a place in Morning Spin', $mail->subject);
        $this->assertSame('https://noticesgym.gyms.software/member/bookings', $mail->actionUrl);
        $this->assertStringContainsString('7:30 AM', $lines);
        $this->assertStringContainsString('Please pay at the desk when you arrive.', $lines);

        // A member on their plan is not asked for money.
        $booking->update(['notes' => null]);
        $paidMail = (new WaitlistPromotedNotification($booking->fresh()))->toMail($member);
        $this->assertStringNotContainsString('pay at the desk', implode("\n", $paidMail->introLines));
    }

    // ─────────────────────────────────────────────────────────────────────
    // Deleting a session
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function deleting_a_session_tells_everyone_booked_or_waiting(): void
    {
        $class = $this->gymClass();
        $schedule = $this->schedule($class, now()->addDays(2));

        $booked = $this->member();
        $waiting = $this->member([EmailConsent::MEMBER_EMAIL_OPT_OUT => true]);
        $alreadyCancelled = $this->member();

        $this->booking($schedule, $booked, 'confirmed');
        $this->booking($schedule, $waiting, 'waitlisted', ['waitlist_position' => 1]);
        $this->booking($schedule, $alreadyCancelled, 'cancelled');

        Notification::fake();

        $this->actingAs($this->trainer)
            ->deleteJson(route('classes.schedules.destroy', $schedule))
            ->assertOk()
            ->assertJsonPath('message', 'Scheduled session deleted.');

        $this->assertSoftDeleted('class_schedules', ['id' => $schedule->id]);

        Notification::assertSentTo(
            $booked,
            ClassSessionCancelledNotification::class,
            fn ($notification, array $channels) => $channels === ['mail', 'database']
        );
        Notification::assertSentTo(
            $waiting,
            ClassSessionCancelledNotification::class,
            fn ($notification, array $channels) => $channels === ['database']
        );
        Notification::assertNotSentTo($alreadyCancelled, ClassSessionCancelledNotification::class);
    }

    #[Test]
    public function deleting_this_and_future_sessions_tells_the_members_of_every_session(): void
    {
        $class = $this->gymClass();
        $start = now()->addWeek()->startOfDay()->setTime(10, 0);

        $root = $this->schedule($class, $start, [
            'is_recurring' => true,
            'recurrence_rule' => 'FREQ=WEEKLY;INTERVAL=1',
        ]);
        $next = $this->schedule($class, $start->copy()->addWeek(), [
            'is_recurring' => true,
            'recurrence_rule' => 'FREQ=WEEKLY;INTERVAL=1',
            'parent_schedule_id' => $root->id,
        ]);
        $later = $this->schedule($class, $start->copy()->addWeeks(2), [
            'is_recurring' => true,
            'recurrence_rule' => 'FREQ=WEEKLY;INTERVAL=1',
            'parent_schedule_id' => $root->id,
        ]);

        $kept = $this->member();
        $nextMember = $this->member();
        $laterMember = $this->member();

        $this->booking($root, $kept, 'confirmed');
        $this->booking($next, $nextMember, 'confirmed');
        $this->booking($later, $laterMember, 'waitlisted', ['waitlist_position' => 1]);

        Notification::fake();

        $this->actingAs($this->trainer)
            ->deleteJson(route('classes.schedules.destroy', $next), ['scope' => 'future'])
            ->assertOk();

        Notification::assertSentTo($nextMember, ClassSessionCancelledNotification::class);
        Notification::assertSentTo($laterMember, ClassSessionCancelledNotification::class);
        // The first session in the series stays on the timetable.
        Notification::assertNotSentTo($kept, ClassSessionCancelledNotification::class);
    }

    #[Test]
    public function deleting_a_session_that_already_took_place_tells_nobody(): void
    {
        $class = $this->gymClass();
        $schedule = $this->schedule($class, now()->subDays(2));
        $member = $this->member();
        $this->booking($schedule, $member, 'confirmed');

        Notification::fake();

        $this->actingAs($this->trainer)
            ->deleteJson(route('classes.schedules.destroy', $schedule))
            ->assertOk();

        $this->assertSoftDeleted('class_schedules', ['id' => $schedule->id]);
        Notification::assertNothingSent();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>|null  $preferences
     */
    private function member(?array $preferences = null): User
    {
        return User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            'approved_at' => now(),
            'notification_preferences' => $preferences,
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
            'trainer_id' => $this->trainer->id,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHour(),
            'max_capacity' => $class->max_capacity,
            'booked_count' => 0,
            'waitlist_count' => 0,
            'status' => 'scheduled',
        ], $attributes));
    }

    private function booking(ClassSchedule $schedule, User $member, string $status, array $attributes = []): ClassBooking
    {
        return ClassBooking::factory()->create(array_merge([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'status' => $status,
        ], $attributes));
    }
}
