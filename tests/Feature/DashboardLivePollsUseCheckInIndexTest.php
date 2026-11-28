<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\User;
use App\Services\ReportingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The dashboard polls these every 15 seconds. whereDate() wraps the column
 * in date(), which cannot use the (gym_id, checked_in_at) index, so every
 * poll read the gym's whole check-in history to find today's rows.
 */
class DashboardLivePollsUseCheckInIndexTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_live_polls_ask_for_today_as_a_range_on_the_stored_column(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => User::factory()->member()->create(['gym_id' => $gym->id])->id,
            'checked_in_at' => now()->subSeconds(30),
        ]);

        $wrapped = [];
        DB::listen(function ($query) use (&$wrapped) {
            if (preg_match('/date\(\s*`?checked_(in|out)_at`?\s*\)/i', $query->sql)) {
                $wrapped[] = $query->sql;
            }
        });

        $reporting = app(ReportingService::class);
        $reporting->getLiveSnapshot($gym->id);
        $reporting->getRecentActivity($gym->id, 20);
        $this->actingAs($owner)->getJson('/dashboard/activity/live')->assertOk();

        $this->assertSame([], $wrapped);
    }

    #[Test]
    public function today_still_starts_at_midnight_and_ends_before_the_next_one(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-22 12:00:00'));

        $gym = Gym::factory()->create();
        $member = fn () => User::factory()->member()->create(['gym_id' => $gym->id])->id;

        // Last thing yesterday: not today's, though they left this morning.
        $overnight = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member(),
            'checked_in_at' => Carbon::parse('2026-09-21 23:59:59'),
            'checked_out_at' => Carbon::parse('2026-09-22 00:00:00'),
        ]);
        // First thing today.
        $first = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member(),
            'checked_in_at' => Carbon::parse('2026-09-22 00:00:00'),
        ]);
        $failedYesterday = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member(),
            'status' => 'failed',
            'failure_reason' => 'invalid_pin',
            'is_valid' => false,
            'checked_in_at' => Carbon::parse('2026-09-21 23:59:59'),
        ]);
        $failedToday = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member(),
            'status' => 'failed',
            'failure_reason' => 'invalid_pin',
            'is_valid' => false,
            'checked_in_at' => Carbon::parse('2026-09-22 00:00:01'),
        ]);

        $reporting = app(ReportingService::class);

        $live = $reporting->getLiveSnapshot($gym->id);
        $this->assertSame(1, $live['successful_today']);
        $this->assertSame(1, $live['failed_today']);

        $this->assertSame([$first->id], $reporting->getRecentCheckIns($gym->id, 10)->pluck('id')->all());

        $events = $reporting->getRecentActivity($gym->id, 10)
            ->map(fn (array $event) => $event['event_type'].':'.$event['check_in']->id)
            ->sort()
            ->values()
            ->all();
        $expected = [
            'check_in:'.$first->id,
            'check_out:'.$overnight->id,
            'failed_check_in:'.$failedToday->id,
        ];
        sort($expected);
        $this->assertSame($expected, $events);
        $this->assertNotContains('failed_check_in:'.$failedYesterday->id, $events);

        Carbon::setTestNow();
    }
}
