<?php

namespace Tests\Feature;

use App\Mail\GymScheduledReportMail;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymReportSchedule;
use App\Models\User;
use App\Services\Reports\GymReportScheduleAccess;
use App\Services\Reports\GymScheduledReportSender;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Scheduled reports carry member emails and the gym's takings. They must
 * stop reaching staff the owner has removed or moved off reports.
 */
class GymReportScheduleStaffAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TenantContext::applyGymTimezone('UTC');

        parent::tearDown();
    }

    #[Test]
    public function removing_a_manager_pauses_their_schedule_and_takes_them_off_the_owners(): void
    {
        [$gym, $owner] = $this->gymWithOwner();
        $manager = $this->manager($gym);

        $theirs = $this->schedule($gym, $manager, [$manager->email, 'personal@example.test']);
        $owners = $this->schedule($gym, $owner, [$owner->email, $manager->email]);

        $this->actingAs($owner)
            ->from('/settings/staff')
            ->delete('/settings/staff/'.$manager->id)
            ->assertSessionHas('success');

        $theirs->refresh();
        $owners->refresh();

        $this->assertFalse($theirs->is_active);
        $this->assertSame(GymReportScheduleAccess::CREATOR_LOST_ACCESS, $theirs->last_error);
        $this->assertTrue($owners->is_active);
        $this->assertSame([$owner->email], $owners->recipients);
    }

    #[Test]
    public function a_schedule_whose_creator_was_removed_before_this_fix_is_not_sent(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-09-26 08:00:00', 'UTC'));

        [$gym] = $this->gymWithOwner();
        $manager = $this->manager($gym);
        $schedule = $this->schedule($gym, $manager, ['personal@example.test']);

        // Removed the old way: nothing touched the schedule.
        $manager->delete();

        $this->assertFalse(app(GymScheduledReportSender::class)->send($schedule));

        Mail::assertNothingSent();
        $this->assertFalse($schedule->fresh()->is_active);
    }

    #[Test]
    public function a_removed_managers_address_is_dropped_but_the_owner_still_gets_the_report(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-09-26 08:00:00', 'UTC'));

        [$gym, $owner] = $this->gymWithOwner();
        $manager = $this->manager($gym);
        $schedule = $this->schedule($gym, $owner, [$owner->email, $manager->email, 'accountant@example.test']);

        $manager->delete();

        $this->assertTrue(app(GymScheduledReportSender::class)->send($schedule));

        Mail::assertSent(GymScheduledReportMail::class, function (GymScheduledReportMail $mail) use ($owner, $manager): bool {
            return $mail->hasTo($owner->email)
                && $mail->hasTo('accountant@example.test')
                && ! $mail->hasTo($manager->email);
        });
        $this->assertSame([$owner->email, 'accountant@example.test'], $schedule->fresh()->recipients);
    }

    #[Test]
    public function a_demoted_managers_schedule_stops_and_cannot_be_restarted(): void
    {
        [$gym, $owner] = $this->gymWithOwner();
        $manager = $this->manager($gym);
        $schedule = $this->schedule($gym, $manager, ['personal@example.test']);

        $this->actingAs($owner)
            ->from('/settings/staff')
            ->put('/settings/staff/'.$manager->id, ['role' => User::ROLE_GYM_FRONT_DESK])
            ->assertSessionHas('success');

        $this->assertFalse($schedule->fresh()->is_active);

        $this->actingAs($owner)
            ->putJson('/reports/schedules/'.$schedule->id.'/toggle')
            ->assertStatus(422);

        $this->assertFalse($schedule->fresh()->is_active);
    }

    #[Test]
    public function the_repair_pauses_schedules_of_staff_who_already_lost_reports(): void
    {
        [$gym, $owner] = $this->gymWithOwner();
        $demoted = $this->manager($gym);
        $removed = $this->manager($gym);

        $demotedSchedule = $this->schedule($gym, $demoted, ['a@example.test']);
        $removedSchedule = $this->schedule($gym, $owner, [$owner->email, $removed->email]);
        $ownerSchedule = $this->schedule($gym, $owner, [$owner->email]);

        $demoted->forceFill(['role' => User::ROLE_GYM_COACH])->save();
        $removed->delete();

        $access = app(GymReportScheduleAccess::class);
        $this->assertSame(2, $access->repairAll());
        $this->assertSame(0, $access->repairAll());

        $this->assertFalse($demotedSchedule->fresh()->is_active);
        $this->assertTrue($removedSchedule->fresh()->is_active);
        $this->assertSame([$owner->email], $removedSchedule->fresh()->recipients);
        $this->assertTrue($ownerSchedule->fresh()->is_active);
    }

    #[Test]
    public function a_gym_whose_plan_has_lapsed_gets_no_report_until_it_pays_again(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-09-26 08:00:00', 'UTC'));

        [$gym, $owner] = $this->gymWithOwner();
        $schedule = $this->schedule($gym, $owner, [$owner->email]);

        // The gym stopped paying, so its Reports pages are closed.
        $gym->forceFill(['subscription_status' => 'cancelled'])->save();

        $this->assertFalse(app(GymScheduledReportSender::class)->send($schedule));

        Mail::assertNothingSent();
        $schedule->refresh();
        $this->assertSame(GymScheduledReportSender::NO_REPORTS_ON_PLAN, $schedule->last_error);
        // Not paused, and not tried again until its next send time.
        $this->assertTrue($schedule->is_active);
        $this->assertTrue($schedule->next_run_at->isFuture());

        // Once the gym pays again the report goes out as before.
        $gym->forceFill(['subscription_status' => 'active'])->save();

        $this->assertTrue(app(GymScheduledReportSender::class)->send($schedule->fresh()));
        Mail::assertSent(GymScheduledReportMail::class);
    }

    #[Test]
    public function a_gym_on_a_plan_without_reports_gets_no_report(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-09-26 08:00:00', 'UTC'));

        [$gym, $owner] = $this->gymWithOwner();
        $schedule = $this->schedule($gym, $owner, [$owner->email]);

        // Moved to a package that leaves reports out.
        GymPackage::query()->whereKey($gym->gym_package_id)->update([
            'features' => json_encode(['reports_enabled' => false]),
        ]);

        $this->assertFalse(app(GymScheduledReportSender::class)->send($schedule));

        Mail::assertNothingSent();
        $this->assertSame(GymScheduledReportSender::NO_REPORTS_ON_PLAN, $schedule->fresh()->last_error);
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function gymWithOwner(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'report-access-'.uniqid(),
            'name' => 'Reports Package',
            'description' => 'Reports-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['reports_enabled' => true],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'timezone' => 'UTC',
            'gym_package_id' => $package->id,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner.'.uniqid().'@example.test',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        return [$gym, $owner];
    }

    private function manager(Gym $gym): User
    {
        return User::factory()->create([
            'gym_id' => $gym->id,
            'email' => 'manager.'.uniqid().'@example.test',
            'role' => User::ROLE_GYM_MANAGER,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    /**
     * @param  list<string>  $recipients
     */
    private function schedule(Gym $gym, User $creator, array $recipients): GymReportSchedule
    {
        return GymReportSchedule::withoutGymScope()->forceCreate([
            'gym_id' => $gym->id,
            'created_by' => $creator->id,
            'name' => 'Daily memberships',
            'report_type' => 'memberships',
            'frequency' => GymReportSchedule::FREQUENCY_DAILY,
            'send_at' => '07:00:00',
            'timezone' => 'UTC',
            'recipients' => $recipients,
            'is_active' => true,
            'next_run_at' => now()->subMinute(),
        ]);
    }
}
