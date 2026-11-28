<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Services\ReportingService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The live boards ask for today's sign-outs every 15 seconds. Without an index
 * on the sign-out time each poll read every check-in the gym has ever had.
 */
class CheckInSignOutIndexTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX = 'check_ins_gym_checked_out_index';

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function check_ins_are_indexed_by_gym_and_sign_out_time(): void
    {
        $index = collect(Schema::getIndexes('check_ins'))->firstWhere('name', self::INDEX);

        $this->assertNotNull($index, 'check_ins has no index on the sign-out time.');
        $this->assertSame(['gym_id', 'checked_out_at'], $index['columns']);
    }

    #[Test]
    public function both_migrations_add_the_index_and_take_it_away_again(): void
    {
        $migrations = [
            database_path('migrations/2026_10_03_223100_index_check_ins_by_sign_out_time.php'),
            database_path('migrations/tenant/2026_10_03_223200_index_check_ins_by_sign_out_time.php'),
        ];

        foreach ($migrations as $path) {
            $this->assertFileExists($path);
            $migration = require $path;

            $migration->down();
            $this->assertFalse(Schema::hasIndex('check_ins', self::INDEX), $path);

            $migration->up();
            $this->assertTrue(Schema::hasIndex('check_ins', self::INDEX), $path);

            // A second run on a database that already has it changes nothing.
            $migration->up();
            $this->assertTrue(Schema::hasIndex('check_ins', self::INDEX), $path);
        }
    }

    #[Test]
    public function the_activity_feed_finds_todays_sign_outs_by_a_range_the_index_can_seek(): void
    {
        $gym = Gym::factory()->create(['timezone' => 'UTC']);
        TenantContext::applyGymTimezone('UTC');
        Carbon::setTestNow(Carbon::parse('2026-07-15 12:00:00'));

        $today = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'checked_in_at' => now()->subHour(),
            'checked_out_at' => now()->subMinutes(5),
            'status' => 'success',
        ]);
        $firstSecond = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'checked_in_at' => now()->subDay(),
            'checked_out_at' => now()->startOfDay(),
            'status' => 'success',
        ]);
        $yesterday = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'checked_in_at' => now()->subDay()->subHour(),
            'checked_out_at' => now()->startOfDay()->subSecond(),
            'status' => 'success',
        ]);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $signedOut = app(ReportingService::class)->getRecentActivity($gym->id, 20)
            ->where('event_type', 'check_out')
            ->map(fn (array $event) => $event['check_in']->id)
            ->values()
            ->all();

        $this->assertEqualsCanonicalizing([$today->id, $firstSecond->id], $signedOut);
        $this->assertNotContains($yesterday->id, $signedOut);

        // DATE(checked_out_at) = ? cannot use the index to jump to today.
        $wrapped = array_filter($queries, fn (string $sql) => str_contains($sql, 'date(`checked_out_at`)'));
        $this->assertSame([], array_values($wrapped));
    }
}
