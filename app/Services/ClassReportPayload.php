<?php

namespace App\Services;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymReportExport;
use App\Models\GymReportSchedule;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Everything the React classes report page (/reports/classes) needs, in one
 * JSON blob. Rebuilt by /reports/classes/data whenever the date range or
 * filters change, so every widget stays computed from live rows.
 *
 * Bookings are counted against the session they belong to: a booking lands
 * in the window when its class session starts inside it, regardless of when
 * the member booked. Capacity figures skip cancelled sessions.
 */
class ClassReportPayload
{
    private const STATUS_LABELS = [
        'confirmed' => 'Confirmed',
        'attended' => 'Attended',
        'waitlisted' => 'Waitlisted',
        'cancelled' => 'Cancelled',
        'no_show' => 'No Show',
    ];

    /** SQL for a session's bookable spots. Schedule capacity wins over the class default. */
    private const CAPACITY_SQL = 'GREATEST(1, COALESCE(class_schedules.max_capacity, gym_classes.max_capacity, 1))';

    /** SQL for a session's taken spots, never above capacity. */
    private const BOOKED_SQL = 'LEAST(class_schedules.booked_count, ' . self::CAPACITY_SQL . ')';

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function build(Gym $gym, array $query = []): array
    {
        $gymId = (int) $gym->id;
        $filters = $this->normalizeFilters($gymId, $query);

        $statusByDay = $this->statusByDay($gymId, $filters, $filters['fromDate'], $filters['toDate']);
        $prevStatusByDay = $this->statusByDay($gymId, $filters, $filters['prevFromDate'], $filters['prevToDate']);
        $fill = $this->fillByDay($gymId, $filters, $filters['fromDate'], $filters['toDate']);
        $prevFill = $this->fillByDay($gymId, $filters, $filters['prevFromDate'], $filters['prevToDate']);

        $kpis = $this->kpis($filters, $statusByDay, $prevStatusByDay, $fill, $prevFill);
        $heatmap = $this->heatmap($gymId, $filters);
        $classes = $this->classes($gymId, $filters);
        $instructors = $this->instructors($gymId, $filters);

        return [
            'meta' => [
                'title' => 'Classes Report',
                'subtitle' => 'Track class bookings, attendance, capacity, and instructor performance.',
                'gym_name' => (string) $gym->name,
                'generated_at' => now()->toIso8601String(),
                'generated_label' => 'Data as of '.now()->format('M j, Y, g:i A'),
                'timezone_note' => sprintf('All times are in %s (UTC %s)', now()->timezoneName, now()->format('P')),
            ],
            'csrf' => csrf_token(),
            'routes' => [
                'data' => route('reports.classes.data'),
                'export_csv' => route('reports.export', ['type' => 'classes', 'format' => 'csv']),
                'export_pdf' => route('reports.export', ['type' => 'classes', 'format' => 'pdf']),
                'schedules_store' => route('reports.schedules.store'),
                'classes_index' => route('classes.index'),
                'classes_schedule' => route('classes.schedule'),
                'trainers_index' => route('classes.trainers'),
                'reports_index' => route('reports.index'),
            ],
            'filters' => $this->filtersPayload($gymId, $filters),
            'kpis' => $kpis,
            'over_time' => $this->overTime($filters, $statusByDay),
            'heatmap' => $heatmap,
            'status_donut' => $this->statusDonut($statusByDay),
            'popular_classes' => array_slice($classes, 0, 5),
            'class_table' => $classes,
            'instructors' => $instructors,
            'upcoming' => $this->upcoming($gymId, $filters),
            'insights' => $this->insights($kpis, $classes, $heatmap),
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

        $category = trim((string) ($query['category'] ?? ''));
        if ($category !== '' && !in_array($category, $this->categoryOptions($gymId), true)) {
            $category = '';
        }

        $trainerId = (int) ($query['instructor'] ?? 0);
        if ($trainerId > 0) {
            $exists = ClassSchedule::forGym($gymId)->where('trainer_id', $trainerId)->exists();
            $trainerId = $exists ? $trainerId : 0;
        }

        $location = trim((string) ($query['location'] ?? ''));
        if ($location !== '' && !in_array($location, $this->locationOptions($gymId), true)) {
            $location = '';
        }

        return [
            'preset' => $preset,
            'fromDate' => $from,
            'toDate' => $to,
            'prevFromDate' => $prevFrom,
            'prevToDate' => $prevTo,
            'category' => $category !== '' ? $category : null,
            'instructor' => $trainerId > 0 ? $trainerId : null,
            'location' => $location !== '' ? $location : null,
        ];
    }

    /**
     * Bookings joined to their session and class, narrowed by the filters.
     * The window is applied on the session start, not the booking date.
     *
     * @param  array<string, mixed>  $filters
     */
    private function bookings(int $gymId, array $filters, Carbon $from, Carbon $to): Builder
    {
        $query = ClassBooking::withoutGlobalScope('gym')
            ->join('class_schedules', 'class_bookings.class_schedule_id', '=', 'class_schedules.id')
            ->join('gym_classes', 'class_schedules.gym_class_id', '=', 'gym_classes.id')
            ->where('class_bookings.gym_id', $gymId)
            ->whereNull('class_bookings.deleted_at')
            ->whereNull('class_schedules.deleted_at')
            ->whereNull('gym_classes.deleted_at')
            ->whereBetween('class_schedules.starts_at', [$from, $to]);

        return $this->applyFilters($query, $filters);
    }

    /**
     * Sessions joined to their class, narrowed by the filters. Cancelled
     * sessions are excluded — their spots were never really on offer.
     *
     * @param  array<string, mixed>  $filters
     */
    private function sessions(int $gymId, array $filters, Carbon $from, Carbon $to): Builder
    {
        $query = ClassSchedule::withoutGlobalScope('gym')
            ->join('gym_classes', 'class_schedules.gym_class_id', '=', 'gym_classes.id')
            ->where('class_schedules.gym_id', $gymId)
            ->whereNull('class_schedules.deleted_at')
            ->whereNull('gym_classes.deleted_at')
            ->where('class_schedules.status', '!=', 'cancelled')
            ->whereBetween('class_schedules.starts_at', [$from, $to]);

        return $this->applyFilters($query, $filters);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): Builder
    {
        if ($filters['category'] !== null) {
            $query->where('gym_classes.category', $filters['category']);
        }
        if ($filters['instructor'] !== null) {
            $query->where('class_schedules.trainer_id', $filters['instructor']);
        }
        if ($filters['location'] !== null) {
            $query->whereRaw(
                "COALESCE(NULLIF(class_schedules.location, ''), gym_classes.location) = ?",
                [$filters['location']]
            );
        }

        return $query;
    }

    /**
     * @return array<int, string>
     */
    private function categoryOptions(int $gymId): array
    {
        return ClassSchedule::withoutGlobalScope('gym')
            ->join('gym_classes', 'class_schedules.gym_class_id', '=', 'gym_classes.id')
            ->where('class_schedules.gym_id', $gymId)
            ->whereNull('gym_classes.deleted_at')
            ->whereNotNull('gym_classes.category')
            ->where('gym_classes.category', '!=', '')
            ->distinct()
            ->orderBy('gym_classes.category')
            ->pluck('gym_classes.category')
            ->map(fn ($category) => (string) $category)
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function locationOptions(int $gymId): array
    {
        return ClassSchedule::withoutGlobalScope('gym')
            ->join('gym_classes', 'class_schedules.gym_class_id', '=', 'gym_classes.id')
            ->where('class_schedules.gym_id', $gymId)
            ->whereNull('gym_classes.deleted_at')
            ->selectRaw("DISTINCT COALESCE(NULLIF(class_schedules.location, ''), gym_classes.location) as agg_location")
            ->orderBy('agg_location')
            ->pluck('agg_location')
            ->filter()
            ->map(fn ($location) => (string) $location)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function filtersPayload(int $gymId, array $filters): array
    {
        $instructors = ClassSchedule::withoutGlobalScope('gym')
            ->join('users', 'class_schedules.trainer_id', '=', 'users.id')
            ->where('class_schedules.gym_id', $gymId)
            ->selectRaw("DISTINCT users.id, CONCAT(users.first_name, ' ', users.last_name) as agg_name")
            ->orderBy('agg_name')
            ->get()
            ->map(fn ($row) => ['value' => (int) $row->id, 'label' => (string) $row->agg_name])
            ->all();

        return [
            'preset' => $filters['preset'],
            'from' => $filters['fromDate']->toDateString(),
            'to' => $filters['toDate']->toDateString(),
            'category' => $filters['category'],
            'instructor' => $filters['instructor'],
            'location' => $filters['location'],
            'range_label' => $this->rangeLabel($filters['fromDate'], $filters['toDate']),
            'compare_label' => 'vs '.$this->rangeLabel($filters['prevFromDate'], $filters['prevToDate']),
            'options' => [
                'categories' => array_map(
                    fn (string $category) => ['value' => $category, 'label' => $this->categoryLabel($category)],
                    $this->categoryOptions($gymId)
                ),
                'instructors' => $instructors,
                'locations' => $this->locationOptions($gymId),
            ],
        ];
    }

    // ------------------------------------------------------------------
    //  Shared aggregates
    // ------------------------------------------------------------------

    /**
     * Booking counts per day per status across a window, plus totals.
     *
     * @param  array<string, mixed>  $filters
     * @return array{days: array<string, array<string, int>>, totals: array<string, int>, total: int}
     */
    private function statusByDay(int $gymId, array $filters, Carbon $from, Carbon $to): array
    {
        $rows = $this->bookings($gymId, $filters, $from, $to)
            ->selectRaw('DATE(class_schedules.starts_at) as agg_day, class_bookings.status as agg_status, COUNT(*) as agg_total')
            ->groupBy('agg_day', 'agg_status')
            ->get();

        $days = [];
        $totals = [];
        foreach ($rows as $row) {
            $day = substr((string) $row->agg_day, 0, 10);
            $status = (string) $row->agg_status;
            $count = (int) $row->agg_total;
            $days[$day][$status] = ($days[$day][$status] ?? 0) + $count;
            $totals[$status] = ($totals[$status] ?? 0) + $count;
        }

        return [
            'days' => $days,
            'totals' => $totals,
            'total' => array_sum($totals),
        ];
    }

    /**
     * Taken and offered spots per day across a window, from non-cancelled
     * sessions, plus window sums.
     *
     * @param  array<string, mixed>  $filters
     * @return array{days: array<string, array{booked: int, capacity: int}>, booked: int, capacity: int}
     */
    private function fillByDay(int $gymId, array $filters, Carbon $from, Carbon $to): array
    {
        $rows = $this->sessions($gymId, $filters, $from, $to)
            ->selectRaw('DATE(class_schedules.starts_at) as agg_day, SUM('.self::BOOKED_SQL.') as agg_booked, SUM('.self::CAPACITY_SQL.') as agg_capacity')
            ->groupBy('agg_day')
            ->get();

        $days = [];
        $booked = 0;
        $capacity = 0;
        foreach ($rows as $row) {
            $day = substr((string) $row->agg_day, 0, 10);
            $days[$day] = ['booked' => (int) $row->agg_booked, 'capacity' => (int) $row->agg_capacity];
            $booked += (int) $row->agg_booked;
            $capacity += (int) $row->agg_capacity;
        }

        return ['days' => $days, 'booked' => $booked, 'capacity' => $capacity];
    }

    // ------------------------------------------------------------------
    //  KPI row
    // ------------------------------------------------------------------

    /**
     * The six headline tiles with movement against the preceding window and
     * a per-day sparkline each.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $statusByDay
     * @param  array<string, mixed>  $prevStatusByDay
     * @param  array<string, mixed>  $fill
     * @param  array<string, mixed>  $prevFill
     * @return array<int, array<string, mixed>>
     */
    private function kpis(array $filters, array $statusByDay, array $prevStatusByDay, array $fill, array $prevFill): array
    {
        $daily = fn (?string $status) => array_map(
            fn (Carbon $day) => $status === null
                ? array_sum($statusByDay['days'][$day->toDateString()] ?? [])
                : ($statusByDay['days'][$day->toDateString()][$status] ?? 0),
            $this->eachDay($filters['fromDate'], $filters['toDate'])
        );

        $total = $statusByDay['total'];
        $prevTotal = $prevStatusByDay['total'];
        $attended = $statusByDay['totals']['attended'] ?? 0;
        $prevAttended = $prevStatusByDay['totals']['attended'] ?? 0;
        $noShows = $statusByDay['totals']['no_show'] ?? 0;
        $prevNoShows = $prevStatusByDay['totals']['no_show'] ?? 0;
        $cancelled = $statusByDay['totals']['cancelled'] ?? 0;
        $prevCancelled = $prevStatusByDay['totals']['cancelled'] ?? 0;

        $rate = $total > 0 ? round($attended / $total * 100, 1) : null;
        $prevRate = $prevTotal > 0 ? round($prevAttended / $prevTotal * 100, 1) : null;

        $fillRate = $fill['capacity'] > 0 ? round($fill['booked'] / $fill['capacity'] * 100, 1) : null;
        $prevFillRate = $prevFill['capacity'] > 0 ? round($prevFill['booked'] / $prevFill['capacity'] * 100, 1) : null;

        $fillSpark = array_map(function (Carbon $day) use ($fill) {
            $entry = $fill['days'][$day->toDateString()] ?? null;

            return $entry && $entry['capacity'] > 0 ? round($entry['booked'] / $entry['capacity'] * 100, 1) : 0;
        }, $this->eachDay($filters['fromDate'], $filters['toDate']));

        $rateSpark = array_map(function (Carbon $day) use ($statusByDay) {
            $counts = $statusByDay['days'][$day->toDateString()] ?? [];
            $dayTotal = array_sum($counts);

            return $dayTotal > 0 ? round(($counts['attended'] ?? 0) / $dayTotal * 100, 1) : 0;
        }, $this->eachDay($filters['fromDate'], $filters['toDate']));

        return [
            [
                'key' => 'total',
                'label' => 'Total Bookings',
                'format' => 'number',
                'value' => $total,
                'delta' => $this->deltaPct($total, $prevTotal),
                'spark' => $daily(null),
            ],
            [
                'key' => 'attended',
                'label' => 'Attended',
                'format' => 'number',
                'value' => $attended,
                'delta' => $this->deltaPct($attended, $prevAttended),
                'spark' => $daily('attended'),
            ],
            [
                'key' => 'attendance_rate',
                'label' => 'Attendance Rate',
                'format' => 'percent',
                'value' => $rate,
                'sub' => 'of bookings ended attended',
                'delta' => $rate !== null && $prevRate !== null ? $this->deltaPoints($rate, $prevRate) : null,
                'spark' => $rateSpark,
            ],
            [
                'key' => 'no_shows',
                'label' => 'No Shows',
                'format' => 'number',
                'value' => $noShows,
                'delta' => $this->deltaPct($noShows, $prevNoShows),
                'down_is_good' => true,
                'spark' => $daily('no_show'),
            ],
            [
                'key' => 'cancellations',
                'label' => 'Cancellations',
                'format' => 'number',
                'value' => $cancelled,
                'delta' => $this->deltaPct($cancelled, $prevCancelled),
                'down_is_good' => true,
                'spark' => $daily('cancelled'),
            ],
            [
                'key' => 'fill_rate',
                'label' => 'Avg. Fill Rate',
                'format' => 'percent',
                'value' => $fillRate,
                'sub' => 'of class spots were taken',
                'delta' => $fillRate !== null && $prevFillRate !== null ? $this->deltaPoints($fillRate, $prevFillRate) : null,
                'spark' => $fillSpark,
            ],
        ];
    }

    // ------------------------------------------------------------------
    //  Charts
    // ------------------------------------------------------------------

    /**
     * Daily bookings and attended counts across the window.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $statusByDay
     * @return array<string, mixed>
     */
    private function overTime(array $filters, array $statusByDay): array
    {
        $points = [];
        foreach ($this->eachDay($filters['fromDate'], $filters['toDate']) as $day) {
            $counts = $statusByDay['days'][$day->toDateString()] ?? [];
            $points[] = [
                'date' => $day->toDateString(),
                'label' => $day->format('M j'),
                'bookings' => array_sum($counts),
                'attended' => $counts['attended'] ?? 0,
            ];
        }

        return ['points' => $points];
    }

    /**
     * Average session fill per day-of-week × hour for the heatmap. Rows are
     * the hours classes actually run in; columns Monday through Sunday.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function heatmap(int $gymId, array $filters): array
    {
        $rows = $this->sessions($gymId, $filters, $filters['fromDate'], $filters['toDate'])
            ->selectRaw('WEEKDAY(class_schedules.starts_at) as agg_day, HOUR(class_schedules.starts_at) as agg_hour, AVG('.self::BOOKED_SQL.' / '.self::CAPACITY_SQL.') as agg_fill, COUNT(*) as agg_sessions')
            ->groupBy('agg_day', 'agg_hour')
            ->get();

        if ($rows->isEmpty()) {
            return ['days' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], 'hours' => [], 'cells' => [], 'max' => 0];
        }

        $minHour = min(6, (int) $rows->min('agg_hour'));
        $maxHour = max(20, (int) $rows->max('agg_hour'));

        $hours = range($minHour, $maxHour);
        $cells = array_fill(0, count($hours), array_fill(0, 7, null));
        $max = 0.0;

        foreach ($rows as $row) {
            $pct = round((float) $row->agg_fill * 100, 1);
            $cells[(int) $row->agg_hour - $minHour][(int) $row->agg_day] = [
                'fill' => $pct,
                'sessions' => (int) $row->agg_sessions,
            ];
            $max = max($max, $pct);
        }

        return [
            'days' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'],
            'hours' => array_map(fn (int $hour) => $this->hourLabel($hour), $hours),
            'cells' => $cells,
            'max' => $max,
        ];
    }

    /**
     * Booking counts by final status.
     *
     * @param  array<string, mixed>  $statusByDay
     * @return array<string, mixed>
     */
    private function statusDonut(array $statusByDay): array
    {
        $total = $statusByDay['total'];

        $items = [];
        foreach (self::STATUS_LABELS as $status => $label) {
            $count = $statusByDay['totals'][$status] ?? 0;
            if ($count === 0) {
                continue;
            }
            $items[] = [
                'key' => $status,
                'label' => $label,
                'count' => $count,
                'pct' => $total > 0 ? round($count / $total * 100, 1) : 0,
            ];
        }

        // Anything with a status outside the known set still counts.
        $known = array_sum(array_column($items, 'count'));
        if ($total > $known) {
            $items[] = [
                'key' => 'other',
                'label' => 'Other',
                'count' => $total - $known,
                'pct' => $total > 0 ? round(($total - $known) / $total * 100, 1) : 0,
            ];
        }

        usort($items, fn ($a, $b) => $b['count'] <=> $a['count']);

        return ['total' => $total, 'items' => $items];
    }

    // ------------------------------------------------------------------
    //  Class + instructor tables
    // ------------------------------------------------------------------

    /**
     * Per-class figures for the window, busiest first: bookings, average
     * fill, attendance rate, current waitlist, no-shows, and a performance
     * band blended from fill and attendance.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    private function classes(int $gymId, array $filters): array
    {
        $bookingRows = $this->bookings($gymId, $filters, $filters['fromDate'], $filters['toDate'])
            ->selectRaw("
                gym_classes.id as agg_id,
                gym_classes.name as agg_name,
                COUNT(*) as agg_total,
                SUM(CASE WHEN class_bookings.status = 'attended' THEN 1 ELSE 0 END) as agg_attended,
                SUM(CASE WHEN class_bookings.status = 'no_show' THEN 1 ELSE 0 END) as agg_no_shows,
                SUM(CASE WHEN class_bookings.status = 'waitlisted' THEN 1 ELSE 0 END) as agg_waitlisted
            ")
            ->groupBy('agg_id', 'agg_name')
            ->orderByDesc('agg_total')
            ->limit(15)
            ->get();

        if ($bookingRows->isEmpty()) {
            return [];
        }

        $fillByClass = $this->sessions($gymId, $filters, $filters['fromDate'], $filters['toDate'])
            ->whereIn('gym_classes.id', $bookingRows->pluck('agg_id'))
            ->selectRaw('gym_classes.id as agg_id, SUM('.self::BOOKED_SQL.') as agg_booked, SUM('.self::CAPACITY_SQL.') as agg_capacity')
            ->groupBy('agg_id')
            ->get()
            ->keyBy('agg_id');

        return $bookingRows->map(function ($row) use ($fillByClass) {
            $total = (int) $row->agg_total;
            $attended = (int) $row->agg_attended;
            $decided = $attended + (int) $row->agg_no_shows;

            $fillRow = $fillByClass[$row->agg_id] ?? null;
            $fill = $fillRow && (int) $fillRow->agg_capacity > 0
                ? round((int) $fillRow->agg_booked / (int) $fillRow->agg_capacity * 100, 1)
                : null;

            // Of the bookings whose outcome is known, the share that showed up.
            $rate = $decided > 0 ? round($attended / $decided * 100, 1) : null;

            return [
                'id' => (int) $row->agg_id,
                'name' => (string) $row->agg_name,
                'bookings' => $total,
                'fill' => $fill,
                'attendance_rate' => $rate,
                'waitlist' => (int) $row->agg_waitlisted,
                'no_shows' => (int) $row->agg_no_shows,
                'performance' => $this->performanceBand($fill, $rate),
            ];
        })->values()->all();
    }

    /**
     * Fill and attendance blended into the table's four bands.
     *
     * @return array{key: string, label: string}
     */
    private function performanceBand(?float $fill, ?float $rate): array
    {
        $parts = array_filter([$fill, $rate], fn ($value) => $value !== null);
        if ($parts === []) {
            return ['key' => 'average', 'label' => 'Average'];
        }

        $score = array_sum($parts) / count($parts);

        return match (true) {
            $score >= 70 => ['key' => 'excellent', 'label' => 'Excellent'],
            $score >= 55 => ['key' => 'good', 'label' => 'Good'],
            $score >= 40 => ['key' => 'average', 'label' => 'Average'],
            default => ['key' => 'attention', 'label' => 'Needs Attention'],
        };
    }

    /**
     * Per-instructor figures for the window, busiest first, with a daily
     * bookings sparkline each.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    private function instructors(int $gymId, array $filters): array
    {
        $rows = $this->bookings($gymId, $filters, $filters['fromDate'], $filters['toDate'])
            ->join('users', 'class_schedules.trainer_id', '=', 'users.id')
            ->selectRaw("
                users.id as agg_id,
                CONCAT(users.first_name, ' ', users.last_name) as agg_name,
                COUNT(*) as agg_total,
                SUM(CASE WHEN class_bookings.status = 'attended' THEN 1 ELSE 0 END) as agg_attended,
                SUM(CASE WHEN class_bookings.status = 'no_show' THEN 1 ELSE 0 END) as agg_no_shows
            ")
            ->groupBy('agg_id', 'agg_name')
            ->orderByDesc('agg_total')
            ->limit(5)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $sparkRows = $this->bookings($gymId, $filters, $filters['fromDate'], $filters['toDate'])
            ->whereIn('class_schedules.trainer_id', $rows->pluck('agg_id'))
            ->selectRaw('class_schedules.trainer_id as agg_trainer, DATE(class_schedules.starts_at) as agg_day, COUNT(*) as agg_total')
            ->groupBy('agg_trainer', 'agg_day')
            ->get()
            ->groupBy('agg_trainer');

        $days = $this->eachDay($filters['fromDate'], $filters['toDate']);

        return $rows->map(function ($row) use ($sparkRows, $days) {
            $byDay = [];
            foreach ($sparkRows[$row->agg_id] ?? [] as $sparkRow) {
                $byDay[substr((string) $sparkRow->agg_day, 0, 10)] = (int) $sparkRow->agg_total;
            }

            $attended = (int) $row->agg_attended;
            $decided = $attended + (int) $row->agg_no_shows;

            return [
                'id' => (int) $row->agg_id,
                'name' => (string) $row->agg_name,
                'bookings' => (int) $row->agg_total,
                'attendance_rate' => $decided > 0 ? round($attended / $decided * 100, 1) : null,
                'spark' => array_map(fn (Carbon $day) => $byDay[$day->toDateString()] ?? 0, $days),
            ];
        })->values()->all();
    }

    /**
     * The fullest upcoming sessions over the next 7 days.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    private function upcoming(int $gymId, array $filters): array
    {
        return $this->sessions($gymId, $filters, now(), now()->addDays(7)->endOfDay())
            ->where('class_schedules.status', 'scheduled')
            ->selectRaw('
                class_schedules.id as agg_id,
                gym_classes.name as agg_name,
                class_schedules.starts_at as agg_starts_at,
                '.self::BOOKED_SQL.' as agg_booked,
                '.self::CAPACITY_SQL.' as agg_capacity
            ')
            ->orderByRaw('('.self::BOOKED_SQL.' / '.self::CAPACITY_SQL.') DESC')
            ->orderBy('class_schedules.starts_at')
            ->limit(3)
            ->get()
            ->map(function ($row) {
                $startsAt = Carbon::parse((string) $row->agg_starts_at);
                $booked = (int) $row->agg_booked;
                $capacity = (int) $row->agg_capacity;

                return [
                    'id' => (int) $row->agg_id,
                    'name' => (string) $row->agg_name,
                    'when' => $this->whenLabel($startsAt),
                    'booked' => $booked,
                    'capacity' => $capacity,
                    'pct' => $capacity > 0 ? (int) round($booked / $capacity * 100) : 0,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * "Today • 7:00 AM", "Tomorrow • 6:00 PM", then "Wed, Aug 12 • 9:00 AM".
     */
    private function whenLabel(Carbon $startsAt): string
    {
        $day = match (true) {
            $startsAt->isToday() => 'Today',
            $startsAt->isTomorrow() => 'Tomorrow',
            default => $startsAt->format('D, M j'),
        };

        return $day.' • '.$startsAt->format('g:i A');
    }

    // ------------------------------------------------------------------
    //  Insights, activity, schedule form
    // ------------------------------------------------------------------

    /**
     * Computed observations for the Key Insights panel: each one restates a
     * number that is already on the page.
     *
     * @param  array<int, array<string, mixed>>  $kpis
     * @param  array<int, array<string, mixed>>  $classes
     * @param  array<string, mixed>  $heatmap
     * @return array<int, array<string, string>>
     */
    private function insights(array $kpis, array $classes, array $heatmap): array
    {
        $byKey = array_column($kpis, null, 'key');
        $insights = [];

        $total = $byKey['total'];
        if ($total['delta'] && $total['delta']['direction'] !== 'flat') {
            $up = $total['delta']['direction'] === 'up';
            $insights[] = [
                'icon' => $up ? 'trend-up' : 'trend-down',
                'tone' => $up ? 'green' : 'amber',
                'title' => sprintf('Bookings %s %s%%', $up ? 'up' : 'down', $total['delta']['pct']),
                'sub' => sprintf('%s bookings this period, against the previous one.', number_format($total['value'])),
            ];
        }

        $rate = $byKey['attendance_rate'];
        if ($rate['value'] !== null && $rate['delta'] && $rate['delta']['direction'] !== 'flat') {
            $up = $rate['delta']['direction'] === 'up';
            $insights[] = [
                'icon' => 'clock',
                'tone' => $up ? 'blue' : 'amber',
                'title' => sprintf('Attendance rate %s %s pts', $up ? 'up' : 'down', $rate['delta']['pct']),
                'sub' => sprintf('%s%% of decided bookings ended in the room.', $rate['value']),
            ];
        }

        if ($classes !== []) {
            $top = $classes[0];
            $insights[] = [
                'icon' => 'zap',
                'tone' => 'purple',
                'title' => $top['name'].' leads bookings',
                'sub' => sprintf(
                    '%s bookings%s in this period.',
                    number_format($top['bookings']),
                    $top['fill'] !== null ? sprintf(' at %s%% average fill', $top['fill']) : ''
                ),
            ];
        }

        if ($heatmap['max'] > 0) {
            $best = null;
            foreach ($heatmap['cells'] as $hourIndex => $row) {
                foreach ($row as $dayIndex => $cell) {
                    if ($cell !== null && ($best === null || $cell['fill'] > $best['fill'])) {
                        $best = ['fill' => $cell['fill'], 'day' => $heatmap['days'][$dayIndex], 'hour' => $heatmap['hours'][$hourIndex]];
                    }
                }
            }
            if ($best !== null) {
                $insights[] = [
                    'icon' => 'calendar',
                    'tone' => 'teal',
                    'title' => sprintf('Fullest slot: %s %s', $best['day'], $best['hour']),
                    'sub' => sprintf('Sessions there run at %s%% of capacity.', $best['fill']),
                ];
            }
        }

        $noShows = $byKey['no_shows'];
        if ($noShows['value'] > 0 && $noShows['delta'] && $noShows['delta']['direction'] === 'up') {
            $insights[] = [
                'icon' => 'members',
                'tone' => 'red',
                'title' => sprintf('No-shows up %s%%', $noShows['delta']['pct']),
                'sub' => sprintf('%s booked spots went unused. Reminder messages can claw some back.', number_format($noShows['value'])),
            ];
        }

        return array_slice($insights, 0, 5);
    }

    /**
     * Recent classes exports and this gym's scheduled classes reports.
     *
     * @return array<string, mixed>
     */
    private function activity(int $gymId): array
    {
        $exports = GymReportExport::forGym($gymId)
            ->where('report_type', 'classes')
            ->latest()
            ->limit(4)
            ->get()
            ->map(fn (GymReportExport $export) => [
                'id' => $export->id,
                'title' => sprintf(
                    'Classes Report – %s',
                    $export->period_start && $export->period_end
                        ? $this->rangeLabel($export->period_start, $export->period_end)
                        : $export->created_at->format('M Y')
                ),
                'sub' => strtoupper((string) $export->format).' · '.$export->created_at->format('M j, Y g:i A'),
                'format' => (string) $export->format,
            ])
            ->all();

        $schedules = GymReportSchedule::forGym($gymId)
            ->where('report_type', 'classes')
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
     * Options for the "Schedule Report" modal, classes preselected.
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
            'default_type' => 'classes',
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

    private function hourLabel(int $hour): string
    {
        return now()->setTime($hour, 0)->format('g A');
    }

    private function categoryLabel(string $category): string
    {
        $words = explode(' ', ucwords(str_replace(['_', '-'], ' ', $category)));

        return implode(' ', array_map(
            fn (string $word) => in_array(strtolower($word), ['hiit', 'emom', 'amrap', 'wod', 'trx'], true)
                ? strtoupper($word)
                : $word,
            $words
        ));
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
