<?php

namespace App\Services;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymReportExport;
use App\Models\GymReportSchedule;
use App\Models\Membership;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Everything the React attendance report page (/reports/attendance) needs,
 * in one JSON blob. Rebuilt by /reports/attendance/data whenever the date
 * range or filters change, so every widget stays computed from live rows.
 *
 * A "check-in" here is a successful entry: failed attempts (wrong PIN,
 * expired membership at the door) are excluded everywhere. "Unique members"
 * counts distinct user ids, so guest visits add to the check-in totals but
 * not to the member counts.
 */
class AttendanceReportPayload
{
    /** Rows entered by hand keep the model's method keys; these are the display names. */
    private const METHOD_LABELS = [
        'qr_code' => 'QR Code',
        'pin' => 'PIN',
        'biometric' => 'Biometric',
        'manual' => 'Reception',
        'card' => 'Card',
        'guest' => 'Guest',
    ];

    /** SQL for a row's visit length in minutes, never negative. The
     *  timestamps win over duration_minutes: some stored durations carry a
     *  flipped sign, while the in/out pair is consistent. */
    private const DURATION_SQL = 'GREATEST(0, COALESCE(TIMESTAMPDIFF(MINUTE, check_ins.checked_in_at, check_ins.checked_out_at), check_ins.duration_minutes))';

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function build(Gym $gym, array $query = []): array
    {
        $gymId = (int) $gym->id;
        $filters = $this->normalizeFilters($gymId, $query);

        $byHour = $this->byHour($gymId, $filters);
        $byWeekday = $this->byWeekday($gymId, $filters);
        $methods = $this->methods($gymId, $filters);
        $stats = $this->stats($gymId, $filters, $byWeekday, $methods);
        $kpis = $this->kpis($gymId, $filters, $byHour);

        return [
            'meta' => [
                'title' => 'Attendance Report',
                'subtitle' => 'Track member visits, check-ins, traffic patterns, and visit behavior across your gym.',
                'gym_name' => (string) $gym->name,
                'generated_at' => now()->toIso8601String(),
                'generated_label' => 'Data as of '.now()->format('M j, Y, g:i A'),
                'timezone_note' => sprintf('All times are in %s (UTC %s)', now()->timezoneName, now()->format('P')),
            ],
            'csrf' => csrf_token(),
            'routes' => [
                'data' => route('reports.attendance.data'),
                'export_csv' => route('reports.export', ['type' => 'attendance', 'format' => 'csv']),
                'export_pdf' => route('reports.export', ['type' => 'attendance', 'format' => 'pdf']),
                'schedules_store' => route('reports.schedules.store'),
                'members_index' => route('members.index'),
                'reports_index' => route('reports.index'),
            ],
            'filters' => $this->filtersPayload($gymId, $filters),
            'kpis' => $kpis,
            'over_time' => $this->overTime($gymId, $filters),
            'by_hour' => $byHour,
            'by_weekday' => $byWeekday,
            'heatmap' => $this->heatmap($gymId, $filters),
            'methods' => $methods,
            'sources' => $this->sources($gymId, $filters),
            'insights' => $this->insights($kpis, $byHour, $stats),
            'stats' => $stats,
            'breakdown' => $this->breakdown($gymId, $filters, $methods),
            'activity' => $this->activity($gymId),
            'schedule_form' => $this->scheduleForm($gym),
        ];
    }

    /**
     * Resolve raw query params into a validated set of dates and filters.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function normalizeFilters(int $gymId, array $query): array
    {
        // A filter sent as an array (?method[]=x) is treated as not sent.
        // Casting one to a string answered with a 500.
        $query = array_filter($query, 'is_scalar');

        $preset = in_array($query['preset'] ?? null, ['today', '7d', '30d', 'month', 'custom'], true)
            ? $query['preset']
            : 'month';

        $from = null;
        $to = null;

        if ($preset === 'custom') {
            try {
                $from = isset($query['from']) ? Carbon::parse((string) $query['from'])->startOfDay() : null;
                $to = isset($query['to']) ? Carbon::parse((string) $query['to'])->endOfDay() : null;
            } catch (\Throwable) {
                $from = null;
                $to = null;
            }
        }

        if (!$from || !$to || $from->gt($to)) {
            [$from, $to] = match ($preset === 'custom' ? 'month' : $preset) {
                'today' => [today()->startOfDay(), today()->endOfDay()],
                '7d' => [today()->subDays(6)->startOfDay(), today()->endOfDay()],
                '30d' => [today()->subDays(29)->startOfDay(), today()->endOfDay()],
                default => [now()->startOfMonth(), today()->endOfDay()],
            };
            if ($preset === 'custom') {
                $preset = 'month';
            }
        }

        // Guard against ranges long enough to produce absurd point counts.
        if ($from->diffInDays($to) > 366) {
            $from = $to->copy()->subDays(366)->startOfDay();
        }

        $days = (int) $from->diffInDays($to) + 1;
        $prevTo = $from->copy()->subDay()->endOfDay();
        $prevFrom = $prevTo->copy()->subDays($days - 1)->startOfDay();

        $location = trim((string) ($query['location'] ?? ''));
        if ($location !== '') {
            $exists = CheckIn::forGym($gymId)->where('location', $location)->exists();
            $location = $exists ? $location : '';
        }

        $method = trim((string) ($query['method'] ?? ''));
        if ($method !== '') {
            $exists = CheckIn::forGym($gymId)->where('check_in_method', $method)->exists();
            $method = $exists ? $method : '';
        }

        return [
            'preset' => $preset,
            'fromDate' => $from,
            'toDate' => $to,
            'prevFromDate' => $prevFrom,
            'prevToDate' => $prevTo,
            'location' => $location !== '' ? $location : null,
            'method' => $method !== '' ? $method : null,
        ];
    }

    /**
     * Successful check-ins for this gym, narrowed by the location and
     * method filters. Failed attempts never count as attendance. Public so
     * the CSV export (GymReportCsv) lists the same check-ins the page counts.
     *
     * @param  array<string, mixed>  $filters
     */
    public function base(int $gymId, array $filters): Builder
    {
        $query = CheckIn::forGym($gymId)
            ->where(function ($q) {
                $q->whereNull('check_ins.status')->orWhere('check_ins.status', '!=', 'failed');
            });

        if ($filters['location'] !== null) {
            $query->where('check_ins.location', $filters['location']);
        }
        if ($filters['method'] !== null) {
            $query->where('check_ins.check_in_method', $filters['method']);
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function between(int $gymId, array $filters, Carbon $from, Carbon $to): Builder
    {
        return $this->base($gymId, $filters)->whereBetween('check_ins.checked_in_at', [$from, $to]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function inWindow(int $gymId, array $filters): Builder
    {
        return $this->between($gymId, $filters, $filters['fromDate'], $filters['toDate']);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function filtersPayload(int $gymId, array $filters): array
    {
        $locations = CheckIn::forGym($gymId)
            ->whereNotNull('location')
            ->where('location', '!=', '')
            ->distinct()
            ->orderBy('location')
            ->pluck('location')
            ->map(fn ($location) => (string) $location)
            ->values()
            ->all();

        $methods = CheckIn::forGym($gymId)
            ->distinct()
            ->orderBy('check_in_method')
            ->pluck('check_in_method')
            ->filter()
            ->map(fn ($method) => ['value' => (string) $method, 'label' => $this->methodLabel((string) $method)])
            ->values()
            ->all();

        return [
            'preset' => $filters['preset'],
            'from' => $filters['fromDate']->toDateString(),
            'to' => $filters['toDate']->toDateString(),
            'location' => $filters['location'],
            'method' => $filters['method'],
            'range_label' => $this->rangeLabel($filters['fromDate'], $filters['toDate']),
            'compare_label' => 'vs '.$this->rangeLabel($filters['prevFromDate'], $filters['prevToDate']),
            'options' => [
                'locations' => $locations,
                'methods' => $methods,
            ],
        ];
    }

    // ------------------------------------------------------------------
    //  KPI row
    // ------------------------------------------------------------------

    /**
     * The six headline tiles with movement against the preceding window.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $byHour
     * @return array<int, array<string, mixed>>
     */
    private function kpis(int $gymId, array $filters, array $byHour): array
    {
        $from = $filters['fromDate'];
        $to = $filters['toDate'];
        $prevFrom = $filters['prevFromDate'];
        $prevTo = $filters['prevToDate'];

        $total = $this->inWindow($gymId, $filters)->count();
        $prevTotal = $this->between($gymId, $filters, $prevFrom, $prevTo)->count();

        $unique = (int) $this->inWindow($gymId, $filters)->distinct('user_id')->count('user_id');
        $prevUnique = (int) $this->between($gymId, $filters, $prevFrom, $prevTo)->distinct('user_id')->count('user_id');

        // Average over days that have already happened, so a month viewed on
        // the 4th divides by 4, not 31.
        $elapsedDays = max(1, (int) $from->diffInDays($to->copy()->min(now())) + 1);
        $prevDays = max(1, (int) $prevFrom->diffInDays($prevTo) + 1);
        $avgPerDay = round($total / $elapsedDays, 1);
        $prevAvgPerDay = round($prevTotal / $prevDays, 1);

        $peak = collect($byHour['items'])->sortByDesc('count')->first();

        $avgDuration = $this->avgDuration($gymId, $filters, $from, $to);
        $prevAvgDuration = $this->avgDuration($gymId, $filters, $prevFrom, $prevTo);

        $activeMembers = $this->activeMemberCount($gymId, $to->copy()->min(now()));
        $prevActiveMembers = $this->activeMemberCount($gymId, $prevTo);
        $rate = $activeMembers > 0 ? round(min(100, $unique / $activeMembers * 100), 1) : null;
        $prevRate = $prevActiveMembers > 0 ? round(min(100, $prevUnique / $prevActiveMembers * 100), 1) : null;

        return [
            [
                'key' => 'total',
                'label' => 'Total Check-ins',
                'format' => 'number',
                'value' => $total,
                'delta' => $this->deltaPct($total, $prevTotal),
            ],
            [
                'key' => 'unique',
                'label' => 'Unique Members',
                'format' => 'number',
                'value' => $unique,
                'delta' => $this->deltaPct($unique, $prevUnique),
            ],
            [
                'key' => 'avg_per_day',
                'label' => 'Avg. Per Day',
                'format' => 'decimal',
                'value' => $avgPerDay,
                'delta' => $this->deltaPct($avgPerDay, $prevAvgPerDay),
            ],
            [
                'key' => 'peak_hour',
                'label' => 'Peak Hour',
                'format' => 'text',
                'value' => $peak && $peak['count'] > 0 ? $peak['label'] : null,
                'sub' => $peak && $peak['count'] > 0
                    ? number_format($peak['count']).' check-ins'
                    : 'No check-ins in this period',
            ],
            [
                'key' => 'avg_duration',
                'label' => 'Avg. Visit Duration',
                'format' => 'minutes',
                'value' => $avgDuration,
                'delta' => $avgDuration !== null && $prevAvgDuration !== null
                    ? $this->deltaPct($avgDuration, $prevAvgDuration)
                    : null,
            ],
            [
                'key' => 'attendance_rate',
                'label' => 'Attendance Rate',
                'format' => 'percent',
                'value' => $rate,
                'sub' => 'of active members visited',
                'delta' => $rate !== null && $prevRate !== null ? $this->deltaPoints($rate, $prevRate) : null,
            ],
        ];
    }

    /**
     * Average visit length in whole minutes, from rows that have a checkout.
     *
     * @param  array<string, mixed>  $filters
     */
    private function avgDuration(int $gymId, array $filters, Carbon $from, Carbon $to): ?int
    {
        $avg = $this->between($gymId, $filters, $from, $to)
            ->whereNotNull('checked_out_at')
            ->selectRaw('AVG('.self::DURATION_SQL.') as agg_minutes')
            ->value('agg_minutes');

        return $avg === null ? null : (int) round((float) $avg);
    }

    /**
     * Distinct members holding a membership that was active on the given
     * date, reconstructed from lifecycle timestamps.
     */
    private function activeMemberCount(int $gymId, Carbon $date): int
    {
        return (int) Membership::query()
            ->where('memberships.gym_id', $gymId)
            ->whereNotIn('memberships.status', [Membership::STATUS_PENDING, Membership::STATUS_AWAITING_RECEPTION_PAYMENT])
            ->where('memberships.created_at', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('memberships.cancelled_at')->orWhere('memberships.cancelled_at', '>', $date);
            })
            ->where(function ($q) use ($date) {
                $q->whereNull('memberships.expired_at')->orWhere('memberships.expired_at', '>', $date);
            })
            ->where(function ($q) use ($date) {
                $q->whereNull('memberships.end_date')->orWhere('memberships.end_date', '>=', $date->toDateString());
            })
            ->distinct('user_id')
            ->count('user_id');
    }

    // ------------------------------------------------------------------
    //  Charts
    // ------------------------------------------------------------------

    /**
     * Daily check-ins and unique members across the window, plus the unique
     * members of each Monday-start week. The weekly figure is counted here
     * because adding up the daily ones counts a member once per day visited.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function overTime(int $gymId, array $filters): array
    {
        $rows = $this->inWindow($gymId, $filters)
            ->selectRaw('DATE(checked_in_at) as agg_day, COUNT(*) as agg_total, COUNT(DISTINCT user_id) as agg_unique')
            ->groupBy('agg_day')
            ->get()
            ->keyBy(fn ($row) => substr((string) $row->agg_day, 0, 10));

        // WEEKDAY() is 0 = Monday, so this is the date of the row's Monday.
        $weekRows = $this->inWindow($gymId, $filters)
            ->selectRaw('DATE(checked_in_at) - INTERVAL WEEKDAY(checked_in_at) DAY as agg_week, COUNT(DISTINCT user_id) as agg_unique')
            ->groupBy('agg_week')
            ->get()
            ->mapWithKeys(fn ($row) => [substr((string) $row->agg_week, 0, 10) => (int) $row->agg_unique]);

        $points = [];
        $weeks = [];
        foreach ($this->eachDay($filters['fromDate'], $filters['toDate']) as $day) {
            $key = $day->toDateString();
            $points[] = [
                'date' => $key,
                'label' => $day->format('M j'),
                'checkins' => (int) ($rows[$key]->agg_total ?? 0),
                'unique' => (int) ($rows[$key]->agg_unique ?? 0),
            ];

            $weekKey = $day->copy()->subDays($day->dayOfWeekIso - 1)->toDateString();
            $weeks[$weekKey] = ['week' => $weekKey, 'unique' => $weekRows[$weekKey] ?? 0];
        }

        return ['points' => $points, 'weeks' => array_values($weeks)];
    }

    /**
     * Check-ins per hour of day, all 24 buckets.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function byHour(int $gymId, array $filters): array
    {
        $rows = $this->inWindow($gymId, $filters)
            ->selectRaw('HOUR(checked_in_at) as agg_hour, COUNT(*) as agg_total')
            ->groupBy('agg_hour')
            ->pluck('agg_total', 'agg_hour');

        $items = [];
        foreach (range(0, 23) as $hour) {
            $items[] = [
                'hour' => $hour,
                'label' => $this->hourLabel($hour),
                'count' => (int) ($rows[$hour] ?? 0),
            ];
        }

        return ['items' => $items];
    }

    /**
     * Check-ins per day of week, Monday first.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function byWeekday(int $gymId, array $filters): array
    {
        // WEEKDAY() is 0 = Monday … 6 = Sunday.
        $rows = $this->inWindow($gymId, $filters)
            ->selectRaw('WEEKDAY(checked_in_at) as agg_day, COUNT(*) as agg_total')
            ->groupBy('agg_day')
            ->pluck('agg_total', 'agg_day');

        $labels = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
        $full = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

        $items = [];
        foreach ($labels as $index => $label) {
            $items[] = [
                'label' => $label,
                'full_label' => $full[$index],
                'count' => (int) ($rows[$index] ?? 0),
            ];
        }

        return ['items' => $items];
    }

    /**
     * Day-of-week × two-hour-slot counts for the heatmap.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function heatmap(int $gymId, array $filters): array
    {
        $rows = $this->inWindow($gymId, $filters)
            ->selectRaw('WEEKDAY(checked_in_at) as agg_day, FLOOR(HOUR(checked_in_at) / 2) as agg_slot, COUNT(*) as agg_total')
            ->groupBy('agg_day', 'agg_slot')
            ->get();

        $cells = array_fill(0, 7, array_fill(0, 12, 0));
        $max = 0;
        foreach ($rows as $row) {
            $count = (int) $row->agg_total;
            $cells[(int) $row->agg_day][(int) $row->agg_slot] = $count;
            $max = max($max, $count);
        }

        return [
            'rows' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'],
            'cols' => array_map(fn (int $slot) => $this->hourLabel($slot * 2), range(0, 11)),
            'cells' => $cells,
            'max' => $max,
        ];
    }

    /**
     * Check-ins grouped by method, biggest first.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function methods(int $gymId, array $filters): array
    {
        $rows = $this->inWindow($gymId, $filters)
            ->selectRaw('check_in_method as agg_method, COUNT(*) as agg_total')
            ->groupBy('agg_method')
            ->orderByDesc('agg_total')
            ->get();

        $total = (int) $rows->sum('agg_total');

        return [
            'total' => $total,
            'items' => $rows->map(fn ($row) => [
                'key' => (string) $row->agg_method,
                'label' => $this->methodLabel((string) $row->agg_method),
                'count' => (int) $row->agg_total,
                'pct' => $total > 0 ? round((int) $row->agg_total / $total * 100, 1) : 0,
            ])->values()->all(),
        ];
    }

    /**
     * Who the visits came from: members on a membership, members without
     * one, and guests. The schema has no trial or day-pass link on
     * check-ins, so these three are what the rows can actually say.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function sources(int $gymId, array $filters): array
    {
        $row = $this->inWindow($gymId, $filters)
            ->selectRaw('
                SUM(CASE WHEN is_guest = 1 THEN 1 ELSE 0 END) as agg_guests,
                SUM(CASE WHEN is_guest = 0 AND membership_id IS NOT NULL THEN 1 ELSE 0 END) as agg_members,
                SUM(CASE WHEN is_guest = 0 AND membership_id IS NULL THEN 1 ELSE 0 END) as agg_no_membership
            ')
            ->first();

        $candidates = [
            ['key' => 'members', 'label' => 'Members', 'count' => (int) ($row->agg_members ?? 0)],
            ['key' => 'no_membership', 'label' => 'No Membership Linked', 'count' => (int) ($row->agg_no_membership ?? 0)],
            ['key' => 'guests', 'label' => 'Guests', 'count' => (int) ($row->agg_guests ?? 0)],
        ];

        $total = array_sum(array_column($candidates, 'count'));

        $items = [];
        foreach ($candidates as $item) {
            if ($item['count'] === 0) {
                continue;
            }
            $item['pct'] = $total > 0 ? round($item['count'] / $total * 100, 1) : 0;
            $items[] = $item;
        }

        return ['total' => $total, 'items' => $items];
    }

    // ------------------------------------------------------------------
    //  Stat tiles
    // ------------------------------------------------------------------

    /**
     * The five small tiles under the charts. "Missed expected visits" are
     * members who visited in the previous window but not in this one.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $byWeekday
     * @param  array<string, mixed>  $methods
     * @return array<string, mixed>
     */
    private function stats(int $gymId, array $filters, array $byWeekday, array $methods): array
    {
        $busiest = collect($byWeekday['items'])->sortByDesc('count')->first();
        $topMethod = $methods['items'][0] ?? null;

        $firstCheckIn = $this->avgFirstCheckInTime($gymId, $filters);

        $returning = $this->returningRate($gymId, $filters, $filters['fromDate'], $filters['toDate']);
        $prevReturning = $this->returningRate($gymId, $filters, $filters['prevFromDate'], $filters['prevToDate']);

        $missed = $this->missedVisits($gymId, $filters, $filters['fromDate'], $filters['toDate'], $filters['prevFromDate'], $filters['prevToDate']);

        // The previous window's "missed" figure needs the window before it.
        $days = (int) $filters['prevFromDate']->diffInDays($filters['prevToDate']) + 1;
        $prevPrevTo = $filters['prevFromDate']->copy()->subDay()->endOfDay();
        $prevPrevFrom = $prevPrevTo->copy()->subDays($days - 1)->startOfDay();
        $prevMissed = $this->missedVisits($gymId, $filters, $filters['prevFromDate'], $filters['prevToDate'], $prevPrevFrom, $prevPrevTo);

        return [
            'busiest_day' => [
                'value' => $busiest && $busiest['count'] > 0 ? $busiest['full_label'] : null,
                'sub' => $busiest && $busiest['count'] > 0 ? number_format($busiest['count']).' check-ins' : null,
            ],
            'top_method' => [
                'value' => $topMethod['label'] ?? null,
                'sub' => $topMethod ? $topMethod['pct'].'% of check-ins' : null,
            ],
            'first_checkin' => [
                'value' => $firstCheckIn,
                'sub' => 'average across days',
            ],
            'returning_rate' => [
                'value' => $returning,
                'delta' => $returning !== null && $prevReturning !== null
                    ? $this->deltaPoints($returning, $prevReturning)
                    : null,
            ],
            'missed_visits' => [
                'value' => $missed,
                'delta' => $this->deltaPct($missed, $prevMissed),
            ],
        ];
    }

    /**
     * Average of each day's earliest check-in time, as "7:12 AM".
     *
     * @param  array<string, mixed>  $filters
     */
    private function avgFirstCheckInTime(int $gymId, array $filters): ?string
    {
        $times = $this->inWindow($gymId, $filters)
            ->selectRaw('DATE(checked_in_at) as agg_day, MIN(TIME(checked_in_at)) as agg_first')
            ->groupBy('agg_day')
            ->pluck('agg_first');

        if ($times->isEmpty()) {
            return null;
        }

        $seconds = $times->map(function ($time) {
            [$h, $m, $s] = array_pad(explode(':', (string) $time), 3, 0);

            return ((int) $h) * 3600 + ((int) $m) * 60 + (int) $s;
        })->avg();

        return now()->startOfDay()->addSeconds((int) round($seconds))->format('g:i A');
    }

    /**
     * Of this window's visiting members, the share who had also visited
     * before the window opened.
     *
     * @param  array<string, mixed>  $filters
     */
    private function returningRate(int $gymId, array $filters, Carbon $from, Carbon $to): ?float
    {
        $visitors = (int) $this->between($gymId, $filters, $from, $to)->distinct('user_id')->count('user_id');
        if ($visitors === 0) {
            return null;
        }

        $returning = (int) $this->between($gymId, $filters, $from, $to)
            ->whereNotNull('check_ins.user_id')
            ->whereExists(function ($q) use ($gymId, $from) {
                $q->selectRaw('1')
                    ->from('check_ins as earlier')
                    ->whereColumn('earlier.user_id', 'check_ins.user_id')
                    ->where('earlier.gym_id', $gymId)
                    ->where('earlier.checked_in_at', '<', $from)
                    ->where(function ($qq) {
                        $qq->whereNull('earlier.status')->orWhere('earlier.status', '!=', 'failed');
                    });
            })
            ->distinct('user_id')
            ->count('user_id');

        return round($returning / $visitors * 100, 1);
    }

    /**
     * Members who visited in the previous window but not in this one.
     *
     * @param  array<string, mixed>  $filters
     */
    private function missedVisits(int $gymId, array $filters, Carbon $from, Carbon $to, Carbon $prevFrom, Carbon $prevTo): int
    {
        $current = $this->between($gymId, $filters, $from, $to)
            ->whereNotNull('user_id')
            ->select('user_id');

        return (int) $this->between($gymId, $filters, $prevFrom, $prevTo)
            ->whereNotNull('user_id')
            ->whereNotIn('user_id', $current)
            ->distinct('user_id')
            ->count('user_id');
    }

    // ------------------------------------------------------------------
    //  Breakdown table
    // ------------------------------------------------------------------

    /**
     * One row per day, newest first, with per-method splits and an hourly
     * sparkline. Long ranges keep the most recent 31 days; the CSV export
     * always carries the full range.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $methods
     * @return array<string, mixed>
     */
    private function breakdown(int $gymId, array $filters, array $methods): array
    {
        $columns = array_slice($methods['items'], 0, 4);
        $columnKeys = array_column($columns, 'key');

        $days = array_reverse($this->eachDay($filters['fromDate'], $filters['toDate']));
        $truncated = count($days) > 31;
        $days = array_slice($days, 0, 31);
        $first = end($days);
        $last = $days[0] ?? null;

        if ($last === null) {
            return ['method_columns' => $columns, 'rows' => [], 'truncated' => false];
        }

        $rangeFrom = $first->copy()->startOfDay();
        $rangeTo = $last->copy()->endOfDay();

        $daily = $this->between($gymId, $filters, $rangeFrom, $rangeTo)
            ->selectRaw('DATE(checked_in_at) as agg_day, COUNT(*) as agg_total, COUNT(DISTINCT user_id) as agg_unique')
            ->groupBy('agg_day')
            ->get()
            ->keyBy(fn ($row) => substr((string) $row->agg_day, 0, 10));

        $durations = $this->between($gymId, $filters, $rangeFrom, $rangeTo)
            ->whereNotNull('checked_out_at')
            ->selectRaw('DATE(checked_in_at) as agg_day, AVG('.self::DURATION_SQL.') as agg_minutes')
            ->groupBy('agg_day')
            ->pluck('agg_minutes', 'agg_day')
            ->mapWithKeys(fn ($minutes, $day) => [substr((string) $day, 0, 10) => (int) round((float) $minutes)]);

        $hourly = $this->between($gymId, $filters, $rangeFrom, $rangeTo)
            ->selectRaw('DATE(checked_in_at) as agg_day, HOUR(checked_in_at) as agg_hour, COUNT(*) as agg_total')
            ->groupBy('agg_day', 'agg_hour')
            ->get()
            ->groupBy(fn ($row) => substr((string) $row->agg_day, 0, 10));

        $methodRows = $this->between($gymId, $filters, $rangeFrom, $rangeTo)
            ->selectRaw('DATE(checked_in_at) as agg_day, check_in_method as agg_method, COUNT(*) as agg_total')
            ->groupBy('agg_day', 'agg_method')
            ->get()
            ->groupBy(fn ($row) => substr((string) $row->agg_day, 0, 10));

        $rows = [];
        foreach ($days as $day) {
            $key = $day->toDateString();
            $total = (int) ($daily[$key]->agg_total ?? 0);

            $hours = array_fill(0, 24, 0);
            $peakHour = null;
            $peakCount = 0;
            foreach ($hourly[$key] ?? [] as $row) {
                $count = (int) $row->agg_total;
                $hours[(int) $row->agg_hour] = $count;
                if ($count > $peakCount) {
                    $peakCount = $count;
                    $peakHour = (int) $row->agg_hour;
                }
            }

            $byMethod = [];
            foreach ($methodRows[$key] ?? [] as $row) {
                $byMethod[(string) $row->agg_method] = (int) $row->agg_total;
            }

            $methodCells = [];
            foreach ($columnKeys as $columnKey) {
                $count = $byMethod[$columnKey] ?? 0;
                $methodCells[$columnKey] = [
                    'count' => $count,
                    'pct' => $total > 0 ? round($count / $total * 100, 1) : 0,
                ];
            }

            $rows[] = [
                'date' => $key,
                'label' => $day->format('D, M j, Y'),
                'checkins' => $total,
                'unique' => (int) ($daily[$key]->agg_unique ?? 0),
                'avg_duration' => $durations[$key] ?? null,
                'peak_label' => $peakHour === null ? null : $this->hourLabel($peakHour),
                'methods' => $methodCells,
                'spark' => $hours,
            ];
        }

        return [
            'method_columns' => $columns,
            'rows' => $rows,
            'truncated' => $truncated,
        ];
    }

    // ------------------------------------------------------------------
    //  Insights, activity, schedule form
    // ------------------------------------------------------------------

    /**
     * Computed observations for the Key Insights panel: each one restates a
     * number that is already on the page.
     *
     * @param  array<int, array<string, mixed>>  $kpis
     * @param  array<string, mixed>  $byHour
     * @param  array<string, mixed>  $stats
     * @return array<int, array<string, string>>
     */
    private function insights(array $kpis, array $byHour, array $stats): array
    {
        $insights = [];

        if ($stats['busiest_day']['value'] !== null) {
            $insights[] = [
                'icon' => 'calendar',
                'tone' => 'blue',
                'title' => 'Busiest day: '.$stats['busiest_day']['value'],
                'sub' => $stats['busiest_day']['sub'].' in this period.',
            ];
        }

        $peak = collect($byHour['items'])->sortByDesc('count')->first();
        if ($peak && $peak['count'] > 0) {
            $insights[] = [
                'icon' => 'clock',
                'tone' => 'purple',
                'title' => 'Peak hour: '.$peak['label'],
                'sub' => number_format($peak['count']).' check-ins landed in that hour.',
            ];
        }

        if ($stats['top_method']['value'] !== null) {
            $insights[] = [
                'icon' => 'method',
                'tone' => 'teal',
                'title' => $stats['top_method']['value'].' leads check-ins',
                'sub' => 'Used for '.$stats['top_method']['sub'].'.',
            ];
        }

        $returning = $stats['returning_rate'];
        if ($returning['value'] !== null && $returning['delta'] && $returning['delta']['direction'] !== 'flat') {
            $up = $returning['delta']['direction'] === 'up';
            $insights[] = [
                'icon' => $up ? 'trend-up' : 'trend-down',
                'tone' => $up ? 'green' : 'amber',
                'title' => sprintf('Returning visitors %s %s pts', $up ? 'up' : 'down', $returning['delta']['pct']),
                'sub' => sprintf('%s%% of this period\'s visitors had been in before.', $returning['value']),
            ];
        }

        $missed = $stats['missed_visits'];
        if ($missed['value'] > 0) {
            $direction = $missed['delta']['direction'] ?? null;
            $insights[] = [
                'icon' => $direction === 'down' ? 'trend-down' : 'members',
                'tone' => $direction === 'down' ? 'green' : 'red',
                'title' => number_format($missed['value']).' members did not come back',
                'sub' => 'They visited last period but not in this one.',
            ];
        }

        return array_slice($insights, 0, 5);
    }

    /**
     * Recent attendance exports and this gym's scheduled attendance reports.
     *
     * @return array<string, mixed>
     */
    private function activity(int $gymId): array
    {
        $exports = GymReportExport::forGym($gymId)
            ->where('report_type', 'attendance')
            ->latest()
            ->limit(4)
            ->get()
            ->map(fn (GymReportExport $export) => [
                'id' => $export->id,
                'title' => sprintf(
                    'Attendance Report – %s',
                    $export->period_start && $export->period_end
                        ? $this->rangeLabel($export->period_start, $export->period_end)
                        : $export->created_at->format('M Y')
                ),
                'sub' => strtoupper((string) $export->format).' · '.$export->created_at->format('M j, Y g:i A'),
                'format' => (string) $export->format,
            ])
            ->all();

        $schedules = GymReportSchedule::forGym($gymId)
            ->where('report_type', 'attendance')
            ->orderByDesc('is_active')
            ->orderBy('next_run_at')
            ->limit(6)
            ->get()
            ->map(fn (GymReportSchedule $schedule) => [
                'id' => $schedule->id,
                'name' => (string) $schedule->name,
                'cadence' => ucfirst((string) $schedule->frequency),
                'next_run' => $schedule->next_run_at
                    ? 'Next: '.$schedule->next_run_at->timezone($schedule->timezone ?: 'UTC')->format('M j, g:i A')
                    : null,
                'is_active' => (bool) $schedule->is_active,
                'urls' => [
                    'toggle' => route('reports.schedules.toggle', $schedule),
                    'destroy' => route('reports.schedules.destroy', $schedule),
                ],
            ])
            ->all();

        return [
            'exports' => $exports,
            'schedules' => $schedules,
        ];
    }

    /**
     * Options for the "Schedule Report" modal, attendance preselected.
     *
     * @return array<string, mixed>
     */
    private function scheduleForm(Gym $gym): array
    {
        $titles = [
            'overview' => 'Overview Report',
            'revenue' => 'Revenue Report',
            'memberships' => 'Membership Report',
            'attendance' => 'Attendance Report',
            'classes' => 'Classes Report',
        ];

        return [
            'default_type' => 'attendance',
            'report_types' => array_map(
                fn (string $type) => ['value' => $type, 'label' => $titles[$type] ?? ucfirst($type)],
                GymReportSchedule::REPORT_TYPES
            ),
            'frequencies' => [
                ['value' => 'daily', 'label' => 'Daily'],
                ['value' => 'weekly', 'label' => 'Weekly'],
                ['value' => 'monthly', 'label' => 'Monthly'],
            ],
            'days_of_week' => [
                ['value' => 1, 'label' => 'Monday'],
                ['value' => 2, 'label' => 'Tuesday'],
                ['value' => 3, 'label' => 'Wednesday'],
                ['value' => 4, 'label' => 'Thursday'],
                ['value' => 5, 'label' => 'Friday'],
                ['value' => 6, 'label' => 'Saturday'],
                ['value' => 0, 'label' => 'Sunday'],
            ],
            'timezone' => (string) ($gym->timezone ?: 'UTC'),
        ];
    }

    // ------------------------------------------------------------------
    //  Labels + small helpers
    // ------------------------------------------------------------------

    private function methodLabel(string $method): string
    {
        return self::METHOD_LABELS[$method] ?? ucfirst(str_replace('_', ' ', $method));
    }

    private function hourLabel(int $hour): string
    {
        return now()->setTime($hour, 0)->format('g A');
    }

    private function rangeLabel(Carbon $from, Carbon $to): string
    {
        if ($from->isSameDay($to)) {
            return $from->format('M j, Y');
        }

        if ($from->year === $to->year) {
            $left = $from->format('M j');
            $right = $from->month === $to->month ? $to->format('j, Y') : $to->format('M j, Y');

            return $left.' – '.$right;
        }

        return $from->format('M j, Y').' – '.$to->format('M j, Y');
    }

    private function deltaPct(float|int $current, float|int $previous): ?array
    {
        if ((float) $previous == 0.0) {
            return null;
        }

        $pct = round(((float) $current - (float) $previous) / abs((float) $previous) * 100, 1);

        return [
            'pct' => abs($pct),
            'direction' => $pct > 0 ? 'up' : ($pct < 0 ? 'down' : 'flat'),
            'unit' => '%',
        ];
    }

    private function deltaPoints(?float $current, ?float $previous): ?array
    {
        if ($current === null || $previous === null) {
            return null;
        }

        $points = round($current - $previous, 1);

        return [
            'pct' => abs($points),
            'direction' => $points > 0 ? 'up' : ($points < 0 ? 'down' : 'flat'),
            'unit' => 'pts',
        ];
    }

    /**
     * @return array<int, Carbon>
     */
    private function eachDay(Carbon $from, Carbon $to): array
    {
        $days = [];
        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();

        while ($cursor->lte($end)) {
            $days[] = $cursor->copy();
            $cursor->addDay();
        }

        return $days;
    }
}
