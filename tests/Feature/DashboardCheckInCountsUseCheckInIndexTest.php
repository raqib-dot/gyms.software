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
 * The dashboard tiles and the check-in chart counted each day with
 * whereDate(). date(checked_in_at) cannot use the (gym_id, checked_in_at)
 * index, so every count read the gym's whole check-in history: 2 + 14 of
 * them on a dashboard load and 60 on the 30-day chart.
 */
class DashboardCheckInCountsUseCheckInIndexTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function the_tiles_and_the_chart_filter_on_the_stored_column(): void
    {
        $gym = Gym::factory()->create();
        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => User::factory()->member()->create(['gym_id' => $gym->id])->id,
            'checked_in_at' => now()->subSeconds(30),
        ]);

        $wrapped = [];
        $trendQueries = 0;
        $countTrendQueries = false;
        DB::listen(function ($query) use (&$wrapped, &$trendQueries, &$countTrendQueries) {
            if (preg_match('/date\(\s*`?checked_in_at`?\s*\)\s*(=|<|>|between|in\b)/i', $query->sql)) {
                $wrapped[] = $query->sql;
            }
            if ($countTrendQueries && preg_match('/from\s+`?check_ins`?/i', $query->sql)) {
                $trendQueries++;
            }
        });

        $reporting = app(ReportingService::class);
        $reporting->getDashboardStats($gym->id);

        $countTrendQueries = true;
        $reporting->getCheckInTrends($gym->id, 30);
        $countTrendQueries = false;

        $this->assertSame([], $wrapped);
        $this->assertSame(1, $trendQueries);
    }

    #[Test]
    public function each_day_still_starts_at_midnight_and_ends_before_the_next_one(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-22 12:00:00'));

        $gym = Gym::factory()->create();
        $checkIn = fn (string $at, array $extra = []) => CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => User::factory()->member()->create(['gym_id' => $gym->id])->id,
            'checked_in_at' => Carbon::parse($at),
        ] + $extra);
        $failed = fn (?string $reason) => [
            'status' => 'failed',
            'failure_reason' => $reason,
            'is_valid' => false,
        ];

        // The day before the 7-day chart starts.
        $checkIn('2026-09-15 23:59:59');
        // First and last second of the chart's first day.
        $checkIn('2026-09-16 00:00:00');
        $checkIn('2026-09-16 23:59:59');
        // Yesterday: three in, one refused, one refused with no reason kept,
        // and one duplicate scan that is not a refusal.
        $checkIn('2026-09-21 00:00:00');
        $checkIn('2026-09-21 14:30:00');
        $checkIn('2026-09-21 23:59:59');
        $checkIn('2026-09-21 09:00:00', $failed('invalid_pin'));
        $checkIn('2026-09-21 09:05:00', $failed(null));
        $checkIn('2026-09-21 09:10:00', $failed('already_checked_in'));
        // Today.
        $checkIn('2026-09-22 00:00:00');
        $checkIn('2026-09-22 11:00:00', $failed('invalid_pin'));

        // Another gym's visits stay out of this gym's numbers.
        $other = Gym::factory()->create();
        CheckIn::factory()->create([
            'gym_id' => $other->id,
            'user_id' => User::factory()->member()->create(['gym_id' => $other->id])->id,
            'checked_in_at' => Carbon::parse('2026-09-22 10:00:00'),
        ]);

        $reporting = app(ReportingService::class);

        $stats = $reporting->getDashboardStats($gym->id);
        $this->assertSame(1, $stats['check_ins_today']);
        $this->assertSame(3, $stats['check_ins_yesterday']);
        $this->assertSame(-66.7, $stats['check_ins_change']);

        $this->assertSame([
            ['date' => 'Sep 16', 'count' => 2, 'failed_count' => 0],
            ['date' => 'Sep 17', 'count' => 0, 'failed_count' => 0],
            ['date' => 'Sep 18', 'count' => 0, 'failed_count' => 0],
            ['date' => 'Sep 19', 'count' => 0, 'failed_count' => 0],
            ['date' => 'Sep 20', 'count' => 0, 'failed_count' => 0],
            ['date' => 'Sep 21', 'count' => 3, 'failed_count' => 2],
            ['date' => 'Sep 22', 'count' => 1, 'failed_count' => 1],
        ], $reporting->getCheckInTrends($gym->id, 7));
    }
}
