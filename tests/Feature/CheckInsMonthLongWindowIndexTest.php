<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\User;
use App\Services\ActivityHistoryService;
use App\Services\ReportingService;
use App\Services\ReportsOverviewPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Reports counts a gym's successful check-ins over the chosen range, and the
 * check-in history page lists the locations used in the last 90 days. Over a
 * month or more MySQL would not range on (gym_id, checked_in_at), because each
 * match cost a trip to the row, and read the gym's whole check-in history
 * through the gym_id index instead: about two seconds a query at 900,000 rows.
 *
 * The plan MySQL picks depends on how big the table is, so these tests check
 * what does not: that each query can be answered from its index alone.
 */
class CheckInsMonthLongWindowIndexTest extends TestCase
{
    use RefreshDatabase;

    private const STATUS_INDEX = 'check_ins_gym_status_checked_in_index';

    private const LOCATION_INDEX = 'check_ins_gym_location_checked_in_index';

    private const MIGRATIONS = [
        'migrations/2026_10_04_136000_index_check_ins_for_month_long_windows.php',
        'migrations/tenant/2026_10_04_136100_index_check_ins_for_month_long_windows.php',
    ];

    #[Test]
    public function check_ins_has_both_indexes(): void
    {
        $indexes = collect(Schema::getIndexes('check_ins'))->keyBy('name');

        $this->assertSame(
            ['gym_id', 'status', 'checked_in_at'],
            $indexes[self::STATUS_INDEX]['columns'] ?? null,
            'check_ins has no index on gym, status and check-in time.'
        );
        $this->assertSame(
            ['gym_id', 'location', 'checked_in_at'],
            $indexes[self::LOCATION_INDEX]['columns'] ?? null,
            'check_ins has no index on gym, location and check-in time.'
        );
    }

    #[Test]
    public function both_migrations_add_the_indexes_and_take_them_away_again(): void
    {
        foreach (self::MIGRATIONS as $relative) {
            $path = database_path($relative);
            $this->assertFileExists($path);
            $migration = require $path;

            $migration->down();
            $this->assertFalse(Schema::hasIndex('check_ins', self::STATUS_INDEX), $path);
            $this->assertFalse(Schema::hasIndex('check_ins', self::LOCATION_INDEX), $path);

            $migration->up();
            $this->assertTrue(Schema::hasIndex('check_ins', self::STATUS_INDEX), $path);
            $this->assertTrue(Schema::hasIndex('check_ins', self::LOCATION_INDEX), $path);

            // A second run on a database that already has them changes nothing.
            $migration->up();
            $this->assertCount(
                2,
                collect(Schema::getIndexes('check_ins'))
                    ->whereIn('name', [self::STATUS_INDEX, self::LOCATION_INDEX]),
                $path
            );
        }
    }

    #[Test]
    public function the_reports_check_in_counts_are_answered_from_the_index_alone(): void
    {
        $gym = Gym::factory()->create();
        $this->checkIn($gym, ['checked_in_at' => now()->subDays(3)]);
        $this->checkIn($gym, ['checked_in_at' => now()->subDays(40)]);

        $queries = $this->checkInQueriesDuring(function () use ($gym): void {
            app(ReportsOverviewPayload::class)->build($gym, ['preset' => '30d']);
            app(ReportingService::class)->getHourlyDistribution($gym->id, 30);
        });

        // The window counts: this period, the one before it, by day, by
        // two-hour slot, and the dashboard's by-hour chart.
        $windowCounts = array_values(array_filter(
            $queries,
            fn (array $query) => str_contains($query['sql'], '`status` = ?')
                && str_contains($query['sql'], '`checked_in_at` between ? and ?')
                && stripos($query['sql'], 'count(*)') !== false
                && ! str_contains($query['sql'], ' join ')
        ));

        $this->assertGreaterThanOrEqual(5, count($windowCounts), 'The Reports check-in counts were not captured.');

        foreach ($windowCounts as $query) {
            $this->assertCoveredBy(self::STATUS_INDEX, $query);
        }
    }

    #[Test]
    public function the_history_page_finds_recent_locations_from_the_index_alone(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $this->checkIn($gym, ['location' => 'Front desk', 'checked_in_at' => now()->subDays(2)]);

        $service = app(ActivityHistoryService::class);
        $timezone = (string) config('app.timezone');

        $queries = $this->checkInQueriesDuring(function () use ($service, $gym, $owner, $timezone): void {
            $service->build($gym->id, $owner, $service->normaliseFilters([], $timezone), $timezone);
        });

        $locationLookups = array_values(array_filter(
            $queries,
            fn (array $query) => (bool) preg_match('/^select (distinct )?`location` from/', $query['sql'])
        ));

        $this->assertCount(1, $locationLookups, 'The location lookup was not captured.');
        $this->assertCoveredBy(self::LOCATION_INDEX, $locationLookups[0]);

        // Reading the latest check-in per location needs the grouping to
        // follow the index from its first column.
        $this->assertStringContainsString('group by `gym_id`, `location`', $locationLookups[0]['sql']);
        $this->assertStringContainsString('max(checked_in_at) >= ?', $locationLookups[0]['sql']);
    }

    #[Test]
    public function the_history_page_still_offers_only_locations_used_in_the_last_90_days(): void
    {
        $gym = Gym::factory()->create();
        $otherGym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        // Used long ago and again this week.
        $this->checkIn($gym, ['location' => 'Front desk', 'checked_in_at' => now()->subDays(200)]);
        $this->checkIn($gym, ['location' => 'Front desk', 'checked_in_at' => now()->subDays(2)]);
        // Just inside the 90 days.
        $this->checkIn($gym, ['location' => 'Side door', 'checked_in_at' => now()->subDays(89)]);
        // Not used for more than 90 days.
        $this->checkIn($gym, ['location' => 'Old annexe', 'checked_in_at' => now()->subDays(91)]);
        // No location to offer.
        $this->checkIn($gym, ['location' => '', 'checked_in_at' => now()->subDay()]);
        $this->checkIn($gym, ['location' => null, 'checked_in_at' => now()->subDay()]);
        // Somebody else's gym.
        $this->checkIn($otherGym, ['location' => 'Their door', 'checked_in_at' => now()->subDay()]);

        $service = app(ActivityHistoryService::class);
        $timezone = (string) config('app.timezone');
        $payload = $service->build($gym->id, $owner, $service->normaliseFilters([], $timezone), $timezone);

        $this->assertSame(
            ['Front desk', 'Side door'],
            array_column($payload['filter_options']['terminals'], 'value')
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function checkIn(Gym $gym, array $attributes): CheckIn
    {
        return CheckIn::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'user_id' => User::factory()->member()->create(['gym_id' => $gym->id])->id,
            'status' => 'success',
        ], $attributes));
    }

    /**
     * Every select on check_ins the callback runs.
     *
     * @return array<int, array{sql: string, bindings: array<int, mixed>}>
     */
    private function checkInQueriesDuring(callable $callback): array
    {
        $queries = [];
        $listening = true;

        DB::listen(function ($query) use (&$queries, &$listening): void {
            if ($listening && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from `check_ins`')) {
                $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
            }
        });

        $callback();
        $listening = false;

        return $queries;
    }

    /**
     * The query, made to use the index, never has to open a row: MySQL says
     * "Using index". That is what makes the index cheap enough to be chosen
     * over reading everything the gym has.
     *
     * @param  array{sql: string, bindings: array<int, mixed>}  $query
     */
    private function assertCoveredBy(string $index, array $query): void
    {
        $forced = str_replace('from `check_ins`', "from `check_ins` force index (`{$index}`)", $query['sql']);
        $plan = DB::select('explain ' . $forced, $query['bindings']);

        $this->assertCount(1, $plan, $query['sql']);
        $this->assertSame($index, (string) ($plan[0]->key ?? ''), $query['sql']);
        $this->assertStringContainsString('Using index', (string) ($plan[0]->Extra ?? ''), $query['sql']);
    }
}
