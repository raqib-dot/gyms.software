<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Notifications\MembershipExpiringSoon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The expiry reminder only went to memberships that had never had one, so a
 * member whose fixed term was renewed was never reminded again.
 */
class MembershipExpiryReminderRepeatTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_renewed_member_is_reminded_before_the_new_end_date_but_only_once(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-10-01 09:00:00');

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'end_date' => '2026-10-05',
            'expiry_reminder_sent_at' => null,
        ]);

        $this->artisan('memberships:send-expiry-reminders', ['--days' => 7])->assertSuccessful();
        Notification::assertSentToTimes($member, MembershipExpiringSoon::class, 1);

        // Same term, next day: no second reminder.
        Carbon::setTestNow('2026-10-02 09:00:00');
        $this->artisan('memberships:send-expiry-reminders', ['--days' => 7])->assertSuccessful();
        Notification::assertSentToTimes($member, MembershipExpiringSoon::class, 1);

        // Renewed for another month; a week before the new end date they are
        // reminded again.
        $membership->update(['end_date' => '2026-11-05']);
        Carbon::setTestNow('2026-10-30 09:00:00');
        $this->artisan('memberships:send-expiry-reminders', ['--days' => 7])->assertSuccessful();
        Notification::assertSentToTimes($member, MembershipExpiringSoon::class, 2);
    }
}
