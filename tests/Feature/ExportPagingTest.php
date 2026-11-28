<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\ActivityHistoryService;
use App\Services\AttendanceReportPayload;
use App\Services\MembershipReportPayload;
use App\Services\Reports\GymReportCsv;
use App\Services\RevenueReportPayload;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Exports that read rows in pages must neither repeat nor drop a row, and the
 * check-in history export must not run queries for every row it writes.
 */
class ExportPagingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_check_in_history_export_loads_members_and_plans_per_batch_not_per_row(): void
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Peak Monthly']);
        $staff = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'first_name' => 'Desk',
            'last_name' => 'Lead',
        ]);

        for ($i = 1; $i <= 12; $i++) {
            $member = User::factory()->member()->create([
                'gym_id' => $gym->id,
                'member_number' => sprintf('EXPBATCH%02d', $i),
            ]);
            $membership = Membership::factory()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'membership_plan_id' => $plan->id,
            ]);
            CheckIn::factory()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'membership_id' => $membership->id,
                'status' => 'success',
                'checked_in_at' => now()->subMinutes($i),
                'checked_out_at' => null,
                'is_manual_override' => true,
                'override_by' => $staff->id,
            ]);
        }

        $service = app(ActivityHistoryService::class);
        $timezone = (string) config('app.timezone');
        $filters = $service->normaliseFilters([
            'from' => now()->subDay()->toDateString(),
            'to' => now()->addDay()->toDateString(),
        ], $timezone);

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $rows = iterator_to_array($service->exportRows($gym->id, $filters, $timezone), false);

        // The header plus one line per check-in.
        $this->assertCount(13, $rows);
        foreach (array_slice($rows, 1) as $row) {
            $this->assertStringStartsWith('EXPBATCH', $row[3]);
            $this->assertSame('Peak Monthly', $row[4]);
            $this->assertSame('Desk Lead', $row[12]);
        }

        // One read of the check-ins, then one each for members, memberships,
        // plans and staff. Loading them row by row took about 49 here.
        $this->assertLessThanOrEqual(5, $queries);
    }

    #[Test]
    public function the_check_in_history_export_keeps_every_row_in_order_across_batches(): void
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Peak Monthly']);
        $staff = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'first_name' => 'Desk',
            'last_name' => 'Lead',
        ]);

        // Check-ins come in pairs that share a second, so the id has to break
        // the tie. With batches of 5, the 5th and 6th rows are one such pair
        // and sit either side of the first batch boundary.
        $base = now()->startOfSecond();
        $expected = [];
        for ($i = 1; $i <= 12; $i++) {
            $member = User::factory()->member()->create([
                'gym_id' => $gym->id,
                'member_number' => sprintf('EXPORDER%02d', $i),
            ]);
            $membership = Membership::factory()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'membership_plan_id' => $plan->id,
            ]);
            $at = $base->copy()->subMinutes(intdiv($i + 1, 2));
            $checkIn = CheckIn::factory()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'membership_id' => $membership->id,
                'status' => 'success',
                'checked_in_at' => $at,
                'checked_out_at' => null,
                'is_manual_override' => true,
                'override_by' => $staff->id,
            ]);
            $expected[] = ['at' => $at->timestamp, 'id' => $checkIn->id, 'number' => $member->member_number];
        }
        usort($expected, fn (array $a, array $b) => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);

        $service = new class extends ActivityHistoryService
        {
            protected const EXPORT_BATCH_SIZE = 5;
        };
        $timezone = (string) config('app.timezone');
        $filters = $service->normaliseFilters([
            'from' => now()->subDay()->toDateString(),
            'to' => now()->addDay()->toDateString(),
        ], $timezone);

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $rows = array_slice(iterator_to_array($service->exportRows($gym->id, $filters, $timezone), false), 1);

        // Three batches (5, 5, 2): every row once, newest first, ties by id.
        $this->assertSame(array_column($expected, 'number'), array_column($rows, 3));
        foreach ($rows as $row) {
            $this->assertSame('Peak Monthly', $row[4]);
            $this->assertSame('Desk Lead', $row[12]);
        }

        // One read of the check-ins, then members, memberships, plans and
        // staff once for each of the three batches.
        $this->assertLessThanOrEqual(1 + 3 * 4, $queries);
    }

    #[Test]
    public function check_in_history_shows_the_name_of_staff_and_members_saved_with_only_a_name(): void
    {
        $gym = Gym::factory()->create();
        // Owners an admin sets up, and trainers, are saved with only a name.
        $staff = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Jane Smith',
            'first_name' => null,
            'last_name' => null,
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'name' => 'Sam Carter',
            'first_name' => null,
            'last_name' => null,
        ]);
        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => 'success',
            'checked_in_at' => now()->subMinutes(5),
            'checked_out_at' => null,
            'is_manual_override' => true,
            'override_by' => $staff->id,
        ]);

        $service = app(ActivityHistoryService::class);
        $timezone = (string) config('app.timezone');
        $filters = $service->normaliseFilters([
            'from' => now()->subDay()->toDateString(),
            'to' => now()->addDay()->toDateString(),
        ], $timezone);

        $rows = iterator_to_array($service->exportRows($gym->id, $filters, $timezone), false);
        $this->assertCount(2, $rows);
        $this->assertSame('Sam Carter', $rows[1][2]);
        $this->assertSame('Jane Smith', $rows[1][12]);

        $page = $service->build($gym->id, $staff, $filters, $timezone);
        $this->assertSame('Sam Carter', $page['records'][0]['member']['name']);
        $this->assertSame('Jane Smith', $page['records'][0]['details']['override_by']);
        $this->assertSame(['Sam Carter'], array_column($page['filter_options']['members'], 'label'));
        $this->assertSame(['Sam Carter'], array_column($page['widgets']['repeat_visitors'], 'name'));
    }

    #[Test]
    public function the_membership_report_lists_each_membership_once_when_many_share_a_second(): void
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $sameSecond = now()->subHour()->startOfSecond();

        // More than one page of 100, all made in the same second like an import.
        for ($i = 1; $i <= 105; $i++) {
            $member = User::factory()->member()->create([
                'gym_id' => $gym->id,
                'email' => sprintf('tied-%03d@example.test', $i),
            ]);
            Membership::factory()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'membership_plan_id' => $plan->id,
                'created_at' => $sameSecond,
                'updated_at' => $sameSecond,
            ]);
        }

        $csv = '';
        $selects = $this->selectsDuring(function () use (&$csv, $gym) {
            $csv = app(GymReportCsv::class)->memberships($gym->id, now()->subDay(), now());
        }, 'memberships');

        // The file should hold each membership once. The database often returns
        // tied rows in the same order on every page anyway, so this can pass
        // without the fix; the ORDER BY check below is what catches a regression.
        $emails = array_column(array_slice($this->rows($csv), 1), 1);
        $this->assertCount(105, $emails);
        $this->assertCount(105, array_unique($emails));

        $this->assertNotEmpty($selects);
        foreach ($selects as $sql) {
            $this->assertMatchesRegularExpression('/order by [`"]?created_at[`"]? asc, [`"]?id[`"]? asc/i', $sql);
        }
    }

    #[Test]
    public function the_attendance_and_classes_reports_page_with_the_id_as_a_tiebreaker(): void
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'checked_in_at' => now()->subHour(),
        ]);
        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'starts_at' => now()->subHours(2),
            'ends_at' => now()->subHour(),
        ]);
        ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
        ]);

        $csv = app(GymReportCsv::class);

        $attendance = $this->selectsDuring(fn () => $csv->attendance($gym->id, now()->subDay(), now()), 'check_ins');
        $this->assertNotEmpty($attendance);
        foreach ($attendance as $sql) {
            $this->assertMatchesRegularExpression('/order by [`"]?checked_in_at[`"]? asc, [`"]?id[`"]? asc/i', $sql);
        }

        $classes = $this->selectsDuring(fn () => $csv->classes($gym->id, now()->subDay(), now()), 'class_bookings');
        $this->assertNotEmpty($classes);
        foreach ($classes as $sql) {
            $this->assertMatchesRegularExpression('/order by [`"]?created_at[`"]? asc, [`"]?id[`"]? asc/i', $sql);
        }
    }

    #[Test]
    public function the_attendance_report_reads_a_long_window_one_day_at_a_time(): void
    {
        TenantContext::applyGymTimezone('UTC');
        $gym = Gym::factory()->create(['timezone' => 'UTC']);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        // Three days of 40 check-ins each.
        for ($day = 1; $day <= 3; $day++) {
            for ($i = 0; $i < 40; $i++) {
                CheckIn::factory()->create([
                    'gym_id' => $gym->id,
                    'user_id' => $member->id,
                    'checked_in_at' => Carbon::parse("2026-09-0{$day} 08:00:00")->addMinutes($i),
                ]);
            }
        }

        $offsets = [];
        DB::listen(function ($query) use (&$offsets) {
            if (preg_match('/^select \* from [`"]?check_ins[`"]? .*\boffset (\d+)/i', $query->sql, $match)) {
                $offsets[] = (int) $match[1];
            }
        });

        $csv = app(GymReportCsv::class)->attendance(
            $gym->id,
            Carbon::parse('2026-09-01 00:00:00'),
            Carbon::parse('2026-09-03 23:59:59'),
        );

        $this->assertCount(121, $this->rows($csv));

        // Paged over the whole window, each page skipped every row before
        // it, so a year at a busy gym re-read the table thousands of times
        // and never finished. Read by the day, no page skips an earlier day.
        $this->assertNotEmpty($offsets);
        $this->assertSame([0], array_values(array_unique($offsets)));
    }

    #[Test]
    public function the_attendance_report_keeps_every_check_in_once_and_in_order_across_days_and_pages(): void
    {
        TenantContext::applyGymTimezone('UTC');
        $gym = Gym::factory()->create(['timezone' => 'UTC']);

        // Made out of time order, so the file has to sort them. Four share a
        // second and, in pages of 3, sit either side of a page boundary. The
        // rest are on the edges of the window and of the days inside it.
        $times = [
            'Day two start' => '2026-09-02 00:00:00',
            'Tied A' => '2026-09-01 09:00:00',
            'After window' => '2026-09-03 00:00:00',
            'Tied B' => '2026-09-01 09:00:00',
            'Window end' => '2026-09-02 23:59:59',
            'Tied C' => '2026-09-01 09:00:00',
            'Window start' => '2026-09-01 00:00:00',
            'Tied D' => '2026-09-01 09:00:00',
            'Before window' => '2026-08-31 23:59:59',
            'Day one end' => '2026-09-01 23:59:59',
        ];
        foreach ($times as $name => $at) {
            [$first, $last] = explode(' ', $name, 2);
            $member = User::factory()->member()->create([
                'gym_id' => $gym->id,
                'first_name' => $first,
                'last_name' => $last,
            ]);
            CheckIn::factory()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'checked_in_at' => Carbon::parse($at),
            ]);
        }

        $csv = new class(app(RevenueReportPayload::class), app(MembershipReportPayload::class), app(AttendanceReportPayload::class)) extends GymReportCsv
        {
            protected const ATTENDANCE_BATCH_SIZE = 3;
        };

        $rows = array_slice($this->rows($csv->attendance(
            $gym->id,
            Carbon::parse('2026-09-01 00:00:00'),
            Carbon::parse('2026-09-02 23:59:59'),
        )), 1);

        $this->assertSame([
            'Window start',
            'Tied A',
            'Tied B',
            'Tied C',
            'Tied D',
            'Day one end',
            'Day two start',
            'Window end',
        ], array_column($rows, 2));
    }

    /**
     * The paged reads of the given table made while $callback runs.
     *
     * @return array<int, string>
     */
    private function selectsDuring(callable $callback, string $table): array
    {
        $selects = [];
        DB::listen(function ($query) use (&$selects, $table) {
            if (preg_match('/^select \* from [`"]?'.preg_quote($table, '/').'[`"]? /i', $query->sql)
                && stripos($query->sql, 'offset') !== false) {
                $selects[] = $query->sql;
            }
        });

        $callback();

        return $selects;
    }

    /**
     * @return array<int, array<int, string|null>>
     */
    private function rows(string $csv): array
    {
        return array_map('str_getcsv', preg_split('/\r\n|\r|\n/', trim($csv)));
    }
}
