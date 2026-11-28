<?php

namespace Tests\Feature;

use App\Events\MembershipExpiring;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Notifications\MembershipExpiringSoon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The expiry reminder asks the member to pay so the membership carries on.
 * It must only reach members who can still do that.
 */
class MembershipExpiryReminderAudienceTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function a_member_who_has_cancelled_at_the_end_of_the_period_is_not_reminded_to_pay(): void
    {
        Notification::fake();
        Event::fake([MembershipExpiring::class]);
        Carbon::setTestNow('2026-10-03 08:30:00');

        $gym = Gym::factory()->create();

        $staying = $this->expiringMembership($gym);
        // What cancelMembership writes for "cancel at the end of the period".
        $leaving = $this->expiringMembership($gym, [
            'auto_renew' => false,
            'cancellation_requested_at' => '2026-10-02 14:00:00',
            'cancelled_at' => '2026-10-10 00:00:00',
        ]);
        // A rolling plan with no dates when it was cancelled has no
        // cancellation date, only the day the cancellation was asked for.
        $leavingUndated = $this->expiringMembership($gym, [
            'auto_renew' => false,
            'cancellation_requested_at' => '2026-10-02 14:00:00',
            'cancelled_at' => null,
        ]);
        // A GDPR erasure stamps the cancellation date and nothing else.
        $erased = $this->expiringMembership($gym, [
            'cancellation_requested_at' => null,
            'cancelled_at' => '2026-10-01 10:00:00',
        ]);

        $this->artisan('memberships:send-expiry-reminders', ['--days' => 7])->assertSuccessful();

        Notification::assertSentToTimes($staying->user, MembershipExpiringSoon::class, 1);
        Notification::assertNotSentTo($leaving->user, MembershipExpiringSoon::class);
        Notification::assertNotSentTo($leavingUndated->user, MembershipExpiringSoon::class);
        Notification::assertNotSentTo($erased->user, MembershipExpiringSoon::class);

        Event::assertDispatchedTimes(MembershipExpiring::class, 1);
        Event::assertDispatched(
            MembershipExpiring::class,
            fn (MembershipExpiring $event) => $event->membership->id === $staying->id
        );
    }

    #[Test]
    public function a_member_who_gave_notice_and_then_paid_again_is_still_reminded(): void
    {
        Notification::fake();
        Event::fake([MembershipExpiring::class]);
        Carbon::setTestNow('2026-10-03 08:30:00');

        $gym = Gym::factory()->create();

        // Gave notice in August, then paid at the desk in September. The
        // renewal moves the end date on and leaves the cancellation columns
        // as they were.
        $paidAgain = $this->expiringMembership($gym, [
            'auto_renew' => false,
            'cancellation_requested_at' => '2026-08-20 14:00:00',
            'cancelled_at' => '2026-09-10 00:00:00',
            'renewed_at' => '2026-09-08 17:30:00',
        ]);
        // Renewed first and gave notice afterwards: still leaving.
        $noticeAfterPaying = $this->expiringMembership($gym, [
            'auto_renew' => false,
            'renewed_at' => '2026-09-08 17:30:00',
            'cancellation_requested_at' => '2026-09-20 14:00:00',
            'cancelled_at' => '2026-10-10 00:00:00',
        ]);
        // A renewal does not bring back an erased member.
        $erased = $this->expiringMembership($gym, [
            'cancellation_requested_at' => null,
            'cancelled_at' => '2026-09-01 10:00:00',
            'renewed_at' => '2026-09-08 17:30:00',
        ]);

        $this->artisan('memberships:send-expiry-reminders', ['--days' => 7])->assertSuccessful();

        Notification::assertSentToTimes($paidAgain->user, MembershipExpiringSoon::class, 1);
        Notification::assertNotSentTo($noticeAfterPaying->user, MembershipExpiringSoon::class);
        Notification::assertNotSentTo($erased->user, MembershipExpiringSoon::class);

        Event::assertDispatchedTimes(MembershipExpiring::class, 1);
        Event::assertDispatched(
            MembershipExpiring::class,
            fn (MembershipExpiring $event) => $event->membership->id === $paidAgain->id
        );
    }

    #[Test]
    public function members_of_a_gym_that_has_been_switched_off_are_not_reminded(): void
    {
        Notification::fake();
        Event::fake([MembershipExpiring::class]);
        Carbon::setTestNow('2026-10-03 08:30:00');

        $open = Gym::factory()->create(['is_active' => true]);
        $switchedOff = Gym::factory()->create(['is_active' => false]);

        $openMembership = $this->expiringMembership($open);
        $switchedOffMembership = $this->expiringMembership($switchedOff);

        $this->artisan('memberships:send-expiry-reminders', ['--days' => 7])->assertSuccessful();

        Notification::assertSentToTimes($openMembership->user, MembershipExpiringSoon::class, 1);
        Notification::assertNotSentTo($switchedOffMembership->user, MembershipExpiringSoon::class);
        Event::assertDispatchedTimes(MembershipExpiring::class, 1);
        // Not stamped, so the reminder still goes out if the gym comes back
        // while the end date is ahead.
        $this->assertNull($switchedOffMembership->fresh()->expiry_reminder_sent_at);
    }

    private function expiringMembership(Gym $gym, array $attributes = []): Membership
    {
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        return Membership::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'end_date' => '2026-10-10',
            'expiry_reminder_sent_at' => null,
        ], $attributes));
    }
}
