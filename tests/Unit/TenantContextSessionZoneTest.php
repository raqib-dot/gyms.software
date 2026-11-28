<?php

namespace Tests\Unit;

use App\Models\GymReportSchedule;
use App\Services\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The database session's zone. A fixed offset is today's, so every TIMESTAMP
 * from the other side of a clock change read back an hour out: July visits
 * showed at 17:00 in a winter report. The zone's name keeps them right, where
 * the server has MySQL's zone tables.
 */
class TenantContextSessionZoneTest extends TestCase
{
    /** @var array<int, string> */
    private array $statements = [];

    private string $timezoneBefore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->timezoneBefore = date_default_timezone_get();
        $this->resetZoneSupportMemo();
        config(['database.default' => 'mysql']);
    }

    protected function tearDown(): void
    {
        $this->resetZoneSupportMemo();
        date_default_timezone_set($this->timezoneBefore);
        config(['app.timezone' => $this->timezoneBefore]);

        parent::tearDown();
    }

    #[Test]
    public function the_session_gets_the_zone_name_when_the_server_knows_it(): void
    {
        $this->travelTo(Carbon::parse('2026-07-01 12:00:00', 'UTC'));
        $this->fakeServer(knowsZoneNames: true);

        TenantContext::applyGymTimezone('Europe/London');

        $this->assertSame(["SET time_zone = 'Europe/London'"], $this->statements);
    }

    #[Test]
    public function a_server_without_zone_tables_gets_todays_offset_and_is_asked_once(): void
    {
        $this->travelTo(Carbon::parse('2026-07-01 12:00:00', 'UTC'));
        $this->fakeServer(knowsZoneNames: false);

        TenantContext::applyGymTimezone('Europe/London');
        TenantContext::applyGymTimezone('Europe/London');

        $this->assertSame([
            "SET time_zone = 'Europe/London'",
            "SET time_zone = '+01:00'",
            "SET time_zone = '+01:00'",
        ], $this->statements);
    }

    #[Test]
    public function the_hours_around_the_clocks_going_back_use_the_offset(): void
    {
        // London goes back at 01:00 UTC on 25 Oct 2026, so 01:00 to 02:00
        // comes twice. A name would leave MySQL guessing which one a visit
        // in that hour was.
        $this->fakeServer(knowsZoneNames: true);

        $this->travelTo(Carbon::parse('2026-10-25 01:30:00', 'UTC'));
        TenantContext::applyGymTimezone('Europe/London');

        $this->travelTo(Carbon::parse('2026-10-24 23:30:00', 'UTC'));
        TenantContext::applyGymTimezone('Europe/London');

        // The spring change skips an hour instead: nothing is ambiguous.
        $this->travelTo(Carbon::parse('2026-03-29 01:30:00', 'UTC'));
        TenantContext::applyGymTimezone('Europe/London');

        $this->travelTo(Carbon::parse('2026-10-25 06:00:00', 'UTC'));
        TenantContext::applyGymTimezone('Europe/London');

        $this->assertSame([
            "SET time_zone = '+00:00'",
            "SET time_zone = '+01:00'",
            "SET time_zone = 'Europe/London'",
            "SET time_zone = 'Europe/London'",
        ], $this->statements);
    }

    #[Test]
    public function one_zone_the_server_does_not_know_leaves_the_others_on_their_names(): void
    {
        // Older zone tables have Europe/Kiev but not Europe/Kyiv. The next
        // gym in the same run still gets its zone's name.
        $this->travelTo(Carbon::parse('2026-07-01 12:00:00', 'UTC'));
        $this->fakeServer(knowsZoneNames: true, unknownZones: ['Europe/Kyiv']);

        TenantContext::applyGymTimezone('Europe/Kyiv');
        TenantContext::applyGymTimezone('Europe/London');
        TenantContext::applyGymTimezone('Europe/Kyiv');

        $this->assertSame([
            "SET time_zone = 'Europe/Kyiv'",
            "SET time_zone = '+03:00'",
            "SET time_zone = 'Europe/London'",
            "SET time_zone = '+03:00'",
        ], $this->statements);
    }

    #[Test]
    public function utc_and_zones_that_never_change_their_clocks_keep_the_offset(): void
    {
        $this->fakeServer(knowsZoneNames: true);

        TenantContext::applyGymTimezone('UTC');
        TenantContext::applyGymTimezone('Asia/Kolkata');

        $this->assertSame([
            "SET time_zone = '+00:00'",
            "SET time_zone = '+05:30'",
        ], $this->statements);
    }

    #[Test]
    public function a_report_run_is_written_in_the_sessions_zone_so_a_clock_change_cannot_move_it(): void
    {
        $original = Model::getConnectionResolver();

        try {
            // A named session reads each time with its own date's offset:
            // the run is written in that zone, not in today's offset.
            $this->useSessionZone('Europe/London', '01:00:00');
            $run = (new GymReportSchedule())->inSessionOffset(Carbon::parse('2026-11-02 08:00:00', 'UTC'));
            $this->assertSame('Europe/London', $run->timezoneName);
            $this->assertSame('2026-11-02 08:00:00', $run->format('Y-m-d H:i:s'));

            // An offset session, as before.
            $this->useSessionZone('+01:00', '01:00:00');
            $run = (new GymReportSchedule())->inSessionOffset(Carbon::parse('2026-11-02 08:00:00', 'UTC'));
            $this->assertSame('+01:00', $run->timezoneName);
            $this->assertSame('2026-11-02 09:00:00', $run->format('Y-m-d H:i:s'));
        } finally {
            Model::setConnectionResolver($original);
        }
    }

    private function useSessionZone(string $zone, string $offsetDiff): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->andReturn('mysql');
        $connection->shouldReceive('selectOne')->andReturnUsing(static fn (string $sql): object => str_contains($sql, '@@session.time_zone')
            ? (object) ['session_zone' => $zone]
            : (object) ['offset_diff' => $offsetDiff]);

        $resolver = Mockery::mock(ConnectionResolverInterface::class);
        $resolver->shouldReceive('connection')->andReturn($connection);
        $resolver->shouldReceive('getDefaultConnection')->andReturn('mysql');

        Model::setConnectionResolver($resolver);
    }

    /**
     * @param  array<int, string>  $unknownZones  names refused even by a server with zone tables
     */
    private function fakeServer(bool $knowsZoneNames, array $unknownZones = []): void
    {
        $pdo = Mockery::mock(\PDO::class);
        $pdo->shouldReceive('quote')->andReturnUsing(static fn (string $value): string => "'".$value."'");

        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->andReturn('mysql');
        $connection->shouldReceive('getPdo')->andReturn($pdo);
        $connection->shouldReceive('statement')->andReturnUsing(function (string $sql) use ($knowsZoneNames, $unknownZones): bool {
            $this->statements[] = $sql;

            if (!$knowsZoneNames && preg_match("/'[A-Za-z]/", $sql) === 1) {
                throw new \RuntimeException("Unknown or incorrect time zone");
            }

            foreach ($unknownZones as $zone) {
                if (str_contains($sql, "'".$zone."'")) {
                    throw new \RuntimeException("Unknown or incorrect time zone: '".$zone."'");
                }
            }

            return true;
        });

        DB::shouldReceive('connection')->andReturn($connection);
    }

    private function resetZoneSupportMemo(): void
    {
        $memo = new \ReflectionProperty(TenantContext::class, 'namedZoneSupport');
        $memo->setAccessible(true);
        $memo->setValue(null, []);
    }
}
