<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymReportSchedule;
use App\Models\User;
use App\Services\Reports\GymScheduledReportSender;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * next_run_at is a TIMESTAMP. It is saved while the gym's timezone (and the
 * matching MySQL session offset) is applied, and read back later by the
 * cron in UTC. The stored instant must survive that round trip.
 */
class GymScheduledReportNextRunTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TenantContext::applyGymTimezone('UTC');

        parent::tearDown();
    }

    #[Test]
    public function a_send_books_the_next_run_at_the_gyms_local_send_time(): void
    {
        Mail::fake();

        // 07:05 BST on Saturday 26 Sep 2026: today's 07:00 send is going out.
        Carbon::setTestNow(Carbon::parse('2026-09-26 06:05:00', 'UTC'));

        // A gym whose plan includes reports: nothing is sent to one without.
        $gym = $this->makeOwner('Europe/London')->gym;

        $schedule = GymReportSchedule::withoutGymScope()->forceCreate([
            'gym_id' => $gym->id,
            'name' => 'Daily attendance',
            'report_type' => 'attendance',
            'frequency' => GymReportSchedule::FREQUENCY_DAILY,
            'send_at' => '07:00:00',
            'timezone' => 'Europe/London',
            'recipients' => ['owner@example.test'],
            'is_active' => true,
            'next_run_at' => Carbon::parse('2026-09-26 06:00:00', 'UTC'),
        ]);

        $this->assertTrue(app(GymScheduledReportSender::class)->send($schedule));

        // The cron reads the row back in a UTC process.
        TenantContext::applyGymTimezone('UTC');
        $stored = GymReportSchedule::withoutGymScope()->findOrFail($schedule->id);

        // Tomorrow 07:00 BST is 06:00 UTC, not 05:00 UTC.
        $this->assertSame('2026-09-27T06:00:00+00:00', $stored->next_run_at->utc()->toIso8601String());
        $this->assertSame(0, GymReportSchedule::withoutGymScope()->due()->count());
    }

    #[Test]
    public function saving_a_schedule_books_the_first_run_at_the_gyms_local_send_time(): void
    {
        // Saturday 26 Sep 2026, 12:00 BST.
        Carbon::setTestNow(Carbon::parse('2026-09-26 11:00:00', 'UTC'));

        $owner = $this->makeOwner('Europe/London');

        $this->actingAs($owner)->postJson('/reports/schedules', [
            'name' => 'Weekly summary',
            'report_type' => 'overview',
            'frequency' => 'weekly',
            'day_of_week' => 1,
            'send_at' => '07:00',
            'recipients' => ['owner@example.test'],
        ])->assertStatus(200);

        TenantContext::applyGymTimezone('UTC');
        $stored = GymReportSchedule::withoutGymScope()->firstOrFail();

        // Monday 28 Sep 07:00 BST is 06:00 UTC.
        $this->assertSame('2026-09-28T06:00:00+00:00', $stored->next_run_at->utc()->toIso8601String());
    }

    #[Test]
    public function the_next_run_is_stored_right_when_the_db_session_offset_no_longer_matches_php(): void
    {
        // 12:00 BST on Saturday 26 Sep 2026.
        Carbon::setTestNow(Carbon::parse('2026-09-26 11:00:00', 'UTC'));

        $gym = Gym::factory()->create(['timezone' => 'Europe/London']);

        TenantContext::applyGymTimezone('Europe/London');
        // What a reconnect after a lost connection does: the session goes back
        // to the config offset while PHP stays on the gym's clock.
        DB::statement("SET time_zone = '+00:00'");

        $schedule = $this->dailySchedule($gym, '07:00:00', 'Europe/London');
        $schedule->next_run_at = $schedule->computeNextRunAt(now());
        $schedule->save();

        TenantContext::applyGymTimezone('UTC');
        $stored = GymReportSchedule::withoutGymScope()->findOrFail($schedule->id);

        // Sunday 07:00 BST is 06:00 UTC.
        $this->assertSame('2026-09-27T06:00:00+00:00', $stored->next_run_at->utc()->toIso8601String());
    }

    #[Test]
    public function the_repair_command_moves_shifted_send_times_back_to_the_gyms_local_time(): void
    {
        // 12:00 UTC on Saturday 26 Sep 2026: 13:00 BST, 08:00 EDT.
        Carbon::setTestNow(Carbon::parse('2026-09-26 12:00:00', 'UTC'));

        $london = Gym::factory()->create(['timezone' => 'Europe/London']);
        $newYork = Gym::factory()->create(['timezone' => 'America/New_York']);

        // Saved by the old code while the gym's offset was applied: Sunday
        // 07:00 BST (06:00Z) was stored as 05:00Z, an hour early.
        $early = $this->dailySchedule($london, '07:00:00', 'Europe/London');
        $early->forceFill([
            'next_run_at' => Carbon::parse('2026-09-27 05:00:00', 'UTC'),
            'updated_at' => Carbon::parse('2026-09-26 05:00:00', 'UTC'),
        ])->save();

        // Saturday 07:00 EDT (11:00Z) was stored as 15:00Z, four hours late.
        // The right time has already passed, so it must stay due rather than
        // be moved to tomorrow, or Saturday's report would never go out.
        $late = $this->dailySchedule($newYork, '07:00:00', 'America/New_York');
        $late->forceFill([
            'next_run_at' => Carbon::parse('2026-09-26 15:00:00', 'UTC'),
            'updated_at' => Carbon::parse('2026-09-25 15:00:00', 'UTC'),
        ])->save();

        // Already right: left alone.
        $right = $this->dailySchedule($london, '09:30:00', 'Europe/London');
        $right->forceFill(['next_run_at' => Carbon::parse('2026-09-27 08:30:00', 'UTC')])->save();

        // Paused: left alone, resuming books a fresh time anyway.
        $paused = $this->dailySchedule($london, '07:00:00', 'Europe/London');
        $paused->forceFill([
            'is_active' => false,
            'next_run_at' => Carbon::parse('2026-09-20 05:00:00', 'UTC'),
        ])->save();

        $this->artisan('reports:repair-schedule-times')->assertSuccessful();

        $read = fn (GymReportSchedule $s) => GymReportSchedule::withoutGymScope()->findOrFail($s->id)->next_run_at->utc()->toIso8601String();

        $this->assertSame('2026-09-27T06:00:00+00:00', $read($early));
        $this->assertSame('2026-09-26T11:00:00+00:00', $read($late));
        $this->assertSame('2026-09-27T08:30:00+00:00', $read($right));
        $this->assertTrue(GymReportSchedule::withoutGymScope()->due()->whereKey($late->id)->exists());
        $this->assertSame('2026-09-20T05:00:00+00:00', $read($paused));

        // Safe to run again: nothing moves a second time.
        $this->artisan('reports:repair-schedule-times')->assertSuccessful();
        $this->assertSame('2026-09-27T06:00:00+00:00', $read($early));
        $this->assertSame('2026-09-26T11:00:00+00:00', $read($late));

        // Nothing goes out early: at 05:00Z on Sunday the London report is not due yet.
        Carbon::setTestNow(Carbon::parse('2026-09-27 05:00:00', 'UTC'));
        $this->assertFalse(GymReportSchedule::withoutGymScope()->due()->whereKey($early->id)->exists());
    }

    #[Test]
    public function the_repair_command_books_a_fresh_time_when_the_old_one_cannot_be_read(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-26 03:00:00', 'UTC'));

        $gym = Gym::factory()->create(['timezone' => 'Europe/London']);
        $odd = $this->dailySchedule($gym, '07:00:00', 'Europe/London');
        $odd->forceFill(['next_run_at' => Carbon::parse('2026-09-26 01:17:00', 'UTC')])->save();

        $this->artisan('reports:repair-schedule-times')->assertSuccessful();

        $this->assertSame(
            '2026-09-26T06:00:00+00:00',
            GymReportSchedule::withoutGymScope()->findOrFail($odd->id)->next_run_at->utc()->toIso8601String()
        );
    }

    #[Test]
    public function the_repair_command_keeps_an_overdue_report_due_when_the_old_time_cannot_be_read(): void
    {
        // 03:00 UTC on Saturday 26 Sep 2026.
        Carbon::setTestNow(Carbon::parse('2026-09-26 03:00:00', 'UTC'));

        // A daily 07:00 London report whose stored time is two days old and
        // off its send time (a long cron outage, or an edit by hand). The
        // report it was waiting for has not gone out.
        $gym = Gym::factory()->create(['timezone' => 'Europe/London']);
        $overdue = $this->dailySchedule($gym, '07:00:00', 'Europe/London');
        $overdue->forceFill(['next_run_at' => Carbon::parse('2026-09-24 01:17:00', 'UTC')])->save();

        $this->artisan('reports:repair-schedule-times')->assertSuccessful();

        $read = fn () => GymReportSchedule::withoutGymScope()->findOrFail($overdue->id)->next_run_at->utc()->toIso8601String();

        // The first send time after the stored one: still due, so the report
        // goes out on the next run. Moving it to 06:00Z today skipped it.
        $this->assertSame('2026-09-24T06:00:00+00:00', $read());
        $this->assertTrue(GymReportSchedule::withoutGymScope()->due()->whereKey($overdue->id)->exists());

        // Safe to run again.
        $this->artisan('reports:repair-schedule-times')->assertSuccessful();
        $this->assertSame('2026-09-24T06:00:00+00:00', $read());
    }

    private function dailySchedule(Gym $gym, string $sendAt, string $timezone): GymReportSchedule
    {
        return GymReportSchedule::withoutGymScope()->forceCreate([
            'gym_id' => $gym->id,
            'name' => 'Daily attendance',
            'report_type' => 'attendance',
            'frequency' => GymReportSchedule::FREQUENCY_DAILY,
            'send_at' => $sendAt,
            'timezone' => $timezone,
            'recipients' => ['owner@example.test'],
            'is_active' => true,
        ]);
    }

    private function makeOwner(string $timezone): User
    {
        $package = GymPackage::query()->create([
            'code' => 'report-next-run-'.uniqid(),
            'name' => 'Reports Package',
            'description' => 'Reports-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'reports_enabled' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'timezone' => $timezone,
            'gym_package_id' => $package->id,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }
}
