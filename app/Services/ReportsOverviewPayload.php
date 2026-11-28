<?php

namespace App\Services;

use App\Models\CheckIn;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymReportExport;
use App\Models\GymReportSchedule;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\User;
use Carbon\Carbon;

/**
 * Everything the React reports overview page (/reports) needs, in one JSON
 * blob. Also rebuilt by the /reports/data endpoint whenever the date range or
 * filters change, so every widget stays computed from live rows.
 */
class ReportsOverviewPayload
{
    /** Bookings that count towards a session being full. */
    public const BOOKED_STATUSES = ['confirmed', 'attended'];

    /** Statuses that mean money is still owed. */
    private const OWED_STATUSES = ['pending', 'failed'];

    /** Memberships still waiting on a first payment or approval have never been active. */
    private const NEVER_ACTIVE_STATUSES = [
        Membership::STATUS_PENDING,
        Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
    ];

    /** Two-hour heatmap buckets, 6am to 10pm. */
    private const HEAT_BUCKETS = [6, 8, 10, 12, 14, 16, 18, 20];

    private string $currency = 'GBP';

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function build(Gym $gym, array $query = []): array
    {
        $this->currency = strtoupper(trim((string) ($gym->currency ?: 'GBP')));

        $gymId = (int) $gym->id;
        $filters = $this->normalizeFilters($gymId, $query);

        $from = $filters['fromDate'];
        $to = $filters['toDate'];
        $prevFrom = $filters['prevFromDate'];
        $prevTo = $filters['prevToDate'];

        return [
            'meta' => [
                'title' => 'Reports & Analytics',
                'subtitle' => "Track your gym's performance, attendance, memberships, and classes in one place.",
                'gym_name' => (string) $gym->name,
                'currency' => $this->currency,
                'currency_symbol' => $this->symbol(),
                'generated_at' => now()->toIso8601String(),
            ],
            'csrf' => csrf_token(),
            'routes' => [
                'data' => route('reports.data'),
                'export_csv' => route('reports.export', ['type' => 'overview', 'format' => 'csv']),
                'export_pdf' => route('reports.export', ['type' => 'overview', 'format' => 'pdf']),
                'schedules_store' => route('reports.schedules.store'),
                'classes_report' => route('reports.classes'),
                'memberships_report' => route('reports.memberships'),
            ],
            'filters' => $this->filtersPayload($gymId, $filters),
            'kpis' => $this->kpis($gymId, $filters),
            'revenue_trend' => $this->revenueTrend($gymId, $from, $to),
            'checkins_by_day' => $this->checkinsByDay($gymId, $from, $to),
            'highlights' => $this->highlights($gymId, $filters),
            'quick_reports' => $this->quickReports(),
            'top_classes' => $this->topClasses($gymId, $filters),
            'peak_hours' => $this->peakHours($gymId, $from, $to),
            'membership_breakdown' => $this->membershipBreakdown($gymId),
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
            : '30d';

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
            [$from, $to] = match ($preset === 'custom' ? '30d' : $preset) {
                'today' => [today()->startOfDay(), today()->endOfDay()],
                '7d' => [today()->subDays(6)->startOfDay(), today()->endOfDay()],
                'month' => [now()->startOfMonth(), today()->endOfDay()],
                default => [today()->subDays(29)->startOfDay(), today()->endOfDay()],
            };
            if ($preset === 'custom') {
                $preset = '30d';
            }
        }

        // Guard against ranges long enough to produce absurd point counts.
        if ($from->diffInDays($to) > 366) {
            $from = $to->copy()->subDays(366)->startOfDay();
        }

        $days = (int) $from->diffInDays($to) + 1;
        $prevTo = $from->copy()->subDay()->endOfDay();
        $prevFrom = $prevTo->copy()->subDays($days - 1)->startOfDay();

        $trainerId = is_numeric($query['trainer'] ?? null) ? (int) $query['trainer'] : null;
        if ($trainerId !== null) {
            $exists = User::where('gym_id', $gymId)
                ->where('role', 'gym_trainer')
                ->whereKey($trainerId)
                ->exists();
            $trainerId = $exists ? $trainerId : null;
        }

        $location = trim((string) ($query['location'] ?? ''));
        $location = $location === '' ? null : mb_substr($location, 0, 120);

        return [
            'preset' => $preset,
            'fromDate' => $from,
            'toDate' => $to,
            'prevFromDate' => $prevFrom,
            'prevToDate' => $prevTo,
            'trainerId' => $trainerId,
            'location' => $location,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function filtersPayload(int $gymId, array $filters): array
    {
        $trainers = User::where('gym_id', $gymId)
            ->where('role', 'gym_trainer')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name'])
            ->map(fn (User $trainer) => [
                'id' => $trainer->id,
                'name' => trim($trainer->first_name.' '.$trainer->last_name),
            ])
            ->values()
            ->all();

        $locations = ClassSchedule::forGym($gymId)
            ->whereNotNull('location')
            ->where('location', '!=', '')
            ->distinct()
            ->pluck('location')
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        return [
            'preset' => $filters['preset'],
            'from' => $filters['fromDate']->toDateString(),
            'to' => $filters['toDate']->toDateString(),
            'trainer' => $filters['trainerId'],
            'location' => $filters['location'],
            'range_label' => $this->rangeLabel($filters['fromDate'], $filters['toDate']),
            'compare_label' => 'vs '.$this->rangeLabel($filters['prevFromDate'], $filters['prevToDate']),
            'options' => [
                'trainers' => $trainers,
                'locations' => $locations,
            ],
        ];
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

    /**
     * The six headline tiles, each with movement against the preceding window.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    private function kpis(int $gymId, array $filters): array
    {
        $from = $filters['fromDate'];
        $to = $filters['toDate'];
        $prevFrom = $filters['prevFromDate'];
        $prevTo = $filters['prevToDate'];

        $revenue = $this->revenueTotal($gymId, $from, $to);
        $prevRevenue = $this->revenueTotal($gymId, $prevFrom, $prevTo);

        $checkIns = $this->checkInCount($gymId, $from, $to);
        $prevCheckIns = $this->checkInCount($gymId, $prevFrom, $prevTo);

        $activeNow = $this->activeMembershipsAt($gymId, $to);
        $activePrev = $this->activeMembershipsAt($gymId, $prevTo);

        $bookings = $this->bookingCount($gymId, $filters, $from, $to);
        $prevBookings = $this->bookingCount($gymId, $filters, $prevFrom, $prevTo);

        $attendance = $this->attendanceRate($gymId, $filters, $from, $to);
        $prevAttendance = $this->attendanceRate($gymId, $filters, $prevFrom, $prevTo);

        $renewals = $this->renewalsDue($gymId, $from, $to);
        $prevRenewals = $this->renewalsDue($gymId, $prevFrom, $prevTo);

        return [
            [
                'key' => 'revenue',
                'label' => 'Revenue',
                'icon' => 'revenue',
                'format' => 'money',
                'value' => round($revenue, 2),
                'delta' => $this->deltaPct($revenue, $prevRevenue),
            ],
            [
                'key' => 'check_ins',
                'label' => 'Check-ins',
                'icon' => 'check_ins',
                'format' => 'number',
                'value' => $checkIns,
                'delta' => $this->deltaPct($checkIns, $prevCheckIns),
            ],
            [
                'key' => 'active_memberships',
                'label' => 'Active Memberships',
                'icon' => 'members',
                'format' => 'number',
                'value' => $activeNow,
                'delta' => $this->deltaPct($activeNow, $activePrev),
            ],
            [
                'key' => 'class_bookings',
                'label' => 'Class Bookings',
                'icon' => 'bookings',
                'format' => 'number',
                'value' => $bookings,
                'delta' => $this->deltaPct($bookings, $prevBookings),
                'filtered' => true,
            ],
            [
                'key' => 'attendance_rate',
                'label' => 'Average Attendance Rate',
                'icon' => 'attendance',
                'format' => 'percent',
                'value' => $attendance,
                'delta' => $this->deltaPoints($attendance, $prevAttendance),
                'filtered' => true,
            ],
            [
                'key' => 'renewals_due',
                'label' => 'Membership Renewals Due',
                'icon' => 'renewals',
                'format' => 'number',
                'value' => $renewals,
                'delta' => $this->deltaPct($renewals, $prevRenewals),
            ],
        ];
    }

    /**
     * Money taken in the window less refunds given back in it, by the same
     * rule as the dashboard tiles and the revenue report. A refund comes off
     * the day it was given, so a closed period does not change when a late
     * refund is made.
     */
    private function revenueTotal(int $gymId, Carbon $from, Carbon $to): float
    {
        return ReportingService::netRevenueBetween($gymId, $from, $to, $this->currency);
    }

    private function checkInCount(int $gymId, Carbon $from, Carbon $to): int
    {
        return CheckIn::forGym($gymId)
            ->successful()
            ->whereBetween('checked_in_at', [$from, $to])
            ->count();
    }

    /**
     * Memberships that counted as active at the given moment: already created,
     * and not cancelled, expired or past their end date by then.
     */
    private function activeMembershipsAt(int $gymId, Carbon $at): int
    {
        $at = $at->min(now());

        return Membership::forGym($gymId)
            ->where('created_at', '<=', $at)
            ->where(function ($query) use ($at) {
                $query->whereNull('cancelled_at')->orWhere('cancelled_at', '>', $at);
            })
            ->where(function ($query) use ($at) {
                $query->whereNull('expired_at')->orWhere('expired_at', '>', $at);
            })
            ->where(function ($query) use ($at) {
                $query->whereNull('end_date')->orWhere('end_date', '>=', $at->toDateString());
            })
            ->whereNotIn('status', self::NEVER_ACTIVE_STATUSES)
            ->count();
    }

    /**
     * Confirmed or attended bookings on sessions starting in the window.
     *
     * @param  array<string, mixed>  $filters
     */
    private function bookingCount(int $gymId, array $filters, Carbon $from, Carbon $to): int
    {
        return ClassBooking::forGym($gymId)
            ->whereIn('status', self::BOOKED_STATUSES)
            ->whereHas('classSchedule', fn ($q) => $this->scheduleScope($q, $gymId, $filters, $from, $to))
            ->count();
    }

    /**
     * Attended share of bookings on sessions that have already started.
     * Returns null when the window has no judged bookings.
     *
     * @param  array<string, mixed>  $filters
     */
    private function attendanceRate(int $gymId, array $filters, Carbon $from, Carbon $to): ?float
    {
        $byStatus = ClassBooking::forGym($gymId)
            ->whereIn('status', ['attended', 'no_show'])
            ->whereHas('classSchedule', function ($q) use ($gymId, $filters, $from, $to) {
                $this->scheduleScope($q, $gymId, $filters, $from, $to);
                $q->where('starts_at', '<=', now());
            })
            ->selectRaw('status, COUNT(*) as agg_total')
            ->groupBy('status')
            ->pluck('agg_total', 'status');

        $attended = (int) ($byStatus['attended'] ?? 0);
        $noShow = (int) ($byStatus['no_show'] ?? 0);

        if ($attended + $noShow === 0) {
            return null;
        }

        return round($attended / ($attended + $noShow) * 100, 1);
    }

    /**
     * Active memberships whose next billing (or end date, when there is no
     * billing date) falls inside the window.
     */
    private function renewalsDue(int $gymId, Carbon $from, Carbon $to): int
    {
        return Membership::forGym($gymId)
            ->where('status', 'active')
            ->whereRaw('COALESCE(next_billing_date, end_date) BETWEEN ? AND ?', [
                $from->toDateString(),
                $to->toDateString(),
            ])
            ->count();
    }

    /**
     * Shared constraints for class sessions in the window, honouring the
     * trainer and location filters.
     *
     * @param  array<string, mixed>  $filters
     */
    private function scheduleScope($query, int $gymId, array $filters, Carbon $from, Carbon $to)
    {
        // Columns are qualified because this scope is also applied to queries
        // that join gym_classes, which shares several column names.
        $query->where('class_schedules.gym_id', $gymId)
            ->whereBetween('class_schedules.starts_at', [$from, $to])
            ->where('class_schedules.status', '!=', 'cancelled');

        if ($filters['trainerId'] !== null) {
            $query->where(function ($q) use ($filters) {
                $q->where('class_schedules.trainer_id', $filters['trainerId'])
                    ->orWhere('class_schedules.substitute_trainer_id', $filters['trainerId']);
            });
        }

        if ($filters['location'] !== null) {
            $query->where('class_schedules.location', $filters['location']);
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function revenueTrend(int $gymId, Carbon $from, Carbon $to): array
    {
        $byDay = ReportingService::netRevenueByDay($gymId, $from, $to, $this->currency);

        $points = [];
        $total = 0.0;
        foreach ($this->eachDay($from, $to) as $day) {
            $amount = round($byDay[$day->toDateString()] ?? 0, 2);
            $total += $amount;
            $points[] = [
                'date' => $day->toDateString(),
                'label' => $day->format('M j'),
                'amount' => $amount,
            ];
        }

        return [
            'points' => $points,
            'total' => round($total, 2),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkinsByDay(int $gymId, Carbon $from, Carbon $to): array
    {
        $byDay = CheckIn::forGym($gymId)
            ->successful()
            ->whereBetween('checked_in_at', [$from, $to])
            ->selectRaw('DATE(checked_in_at) as agg_day, COUNT(*) as agg_total')
            ->groupBy('agg_day')
            ->pluck('agg_total', 'agg_day')
            ->mapWithKeys(fn ($total, $day) => [substr((string) $day, 0, 10) => (int) $total]);

        $points = [];
        foreach ($this->eachDay($from, $to) as $day) {
            $points[] = [
                'date' => $day->toDateString(),
                'label' => $day->format('M j'),
                'count' => $byDay[$day->toDateString()] ?? 0,
            ];
        }

        return ['points' => $points];
    }

    /**
     * The four secondary cards: growth, capacity, retention, outstanding.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function highlights(int $gymId, array $filters): array
    {
        $from = $filters['fromDate'];
        $to = $filters['toDate'];
        $prevFrom = $filters['prevFromDate'];
        $prevTo = $filters['prevToDate'];

        // --- Membership growth -------------------------------------------
        $newByDay = Membership::forGym($gymId)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as agg_day, COUNT(*) as agg_total')
            ->groupBy('agg_day')
            ->pluck('agg_total', 'agg_day')
            ->mapWithKeys(fn ($total, $day) => [substr((string) $day, 0, 10) => (int) $total]);

        $growthPoints = [];
        $newCount = 0;
        foreach ($this->eachDay($from, $to) as $day) {
            $value = $newByDay[$day->toDateString()] ?? 0;
            $newCount += $value;
            $growthPoints[] = $value;
        }

        $prevNewCount = Membership::forGym($gymId)
            ->whereBetween('created_at', [$prevFrom, $prevTo])
            ->count();

        // --- Class capacity utilization ----------------------------------
        $capacity = $this->capacityUtilization($gymId, $filters, $from, $to);
        $prevCapacity = $this->capacityUtilization($gymId, $filters, $prevFrom, $prevTo);

        // --- Retention ----------------------------------------------------
        $retention = $this->retention($gymId, $from, $to);
        $prevRetention = $this->retention($gymId, $prevFrom, $prevTo);

        // --- Outstanding balances ----------------------------------------
        // amount > 0: a GoCardless refund that failed or bounced leaves its
        // negative ledger row marked "failed". It is not money anyone owes,
        // and it took the refund's value off the balance. In the gym's own
        // currency only, as the revenue report's outstanding figure is.
        $owed = Payment::forGym($gymId)
            ->whereIn('status', self::OWED_STATUSES)
            ->where('amount', '>', 0)
            ->whereRaw('UPPER(TRIM(payments.currency)) = ?', [$this->currency])
            ->selectRaw('COALESCE(SUM(amount), 0) as agg_total, COUNT(DISTINCT user_id) as agg_members')
            ->first();

        $owedByDay = Payment::forGym($gymId)
            ->whereIn('status', self::OWED_STATUSES)
            ->where('amount', '>', 0)
            ->whereRaw('UPPER(TRIM(payments.currency)) = ?', [$this->currency])
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as agg_day, SUM(amount) as agg_total')
            ->groupBy('agg_day')
            ->pluck('agg_total', 'agg_day')
            ->mapWithKeys(fn ($total, $day) => [substr((string) $day, 0, 10) => (float) $total]);

        $owedPoints = [];
        $owedInWindow = 0.0;
        foreach ($this->eachDay($from, $to) as $day) {
            $value = round($owedByDay[$day->toDateString()] ?? 0, 2);
            $owedInWindow += $value;
            $owedPoints[] = $value;
        }

        $prevOwedInWindow = (float) Payment::forGym($gymId)
            ->whereIn('status', self::OWED_STATUSES)
            ->where('amount', '>', 0)
            ->whereRaw('UPPER(TRIM(payments.currency)) = ?', [$this->currency])
            ->whereBetween('created_at', [$prevFrom, $prevTo])
            ->sum('amount');

        return [
            'membership_growth' => [
                'value' => $newCount,
                'sub' => 'New memberships',
                'delta' => $this->deltaPct($newCount, $prevNewCount),
                'points' => $growthPoints,
            ],
            'capacity' => [
                'value' => $capacity,
                'sub' => 'Average utilization',
                'delta' => $this->deltaPoints($capacity, $prevCapacity),
                'filtered' => true,
            ],
            'retention' => [
                'value' => $retention['rate'],
                'sub' => 'Members retained',
                'delta' => $this->deltaPoints($retention['rate'], $prevRetention['rate']),
            ],
            'outstanding' => [
                'value' => round((float) ($owed->agg_total ?? 0), 2),
                'members' => (int) ($owed->agg_members ?? 0),
                'delta' => $this->deltaPct($owedInWindow, $prevOwedInWindow),
                'points' => $owedPoints,
            ],
        ];
    }

    /**
     * Booked seats as a share of offered seats across sessions in the window.
     * Returns null when no sessions ran.
     *
     * @param  array<string, mixed>  $filters
     */
    private function capacityUtilization(int $gymId, array $filters, Carbon $from, Carbon $to): ?float
    {
        $seats = ClassSchedule::query()
            ->tap(fn ($q) => $this->scheduleScope($q, $gymId, $filters, $from, $to))
            ->leftJoin('gym_classes', 'class_schedules.gym_class_id', '=', 'gym_classes.id')
            ->selectRaw('COALESCE(SUM(COALESCE(class_schedules.max_capacity, gym_classes.max_capacity, 0)), 0) as total')
            ->value('total');

        if ((float) $seats <= 0) {
            return null;
        }

        $booked = $this->bookingCount($gymId, $filters, $from, $to);

        return round(min(100, $booked / (float) $seats * 100), 1);
    }

    /**
     * Of the memberships active when the window opened, the share still active
     * at its close.
     *
     * @return array{rate: float|null, base: int, retained: int}
     */
    private function retention(int $gymId, Carbon $from, Carbon $to): array
    {
        $asOfEnd = $to->min(now());

        $base = Membership::forGym($gymId)
            ->where('created_at', '<', $from)
            ->where(function ($query) use ($from) {
                $query->whereNull('cancelled_at')->orWhere('cancelled_at', '>=', $from);
            })
            ->where(function ($query) use ($from) {
                $query->whereNull('expired_at')->orWhere('expired_at', '>=', $from);
            })
            ->where(function ($query) use ($from) {
                $query->whereNull('end_date')->orWhere('end_date', '>=', $from->toDateString());
            })
            ->whereNotIn('status', self::NEVER_ACTIVE_STATUSES)
            ->count();

        if ($base === 0) {
            return ['rate' => null, 'base' => 0, 'retained' => 0];
        }

        $retained = Membership::forGym($gymId)
            ->where('created_at', '<', $from)
            ->where(function ($query) use ($asOfEnd) {
                $query->whereNull('cancelled_at')->orWhere('cancelled_at', '>', $asOfEnd);
            })
            ->where(function ($query) use ($asOfEnd) {
                $query->whereNull('expired_at')->orWhere('expired_at', '>', $asOfEnd);
            })
            ->where(function ($query) use ($asOfEnd) {
                $query->whereNull('end_date')->orWhere('end_date', '>=', $asOfEnd->toDateString());
            })
            ->whereNotIn('status', self::NEVER_ACTIVE_STATUSES)
            ->count();

        return [
            'rate' => round($retained / $base * 100, 1),
            'base' => $base,
            'retained' => $retained,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function quickReports(): array
    {
        return [
            [
                'key' => 'revenue',
                'title' => 'Revenue Report',
                'sub' => 'Detailed revenue & payments',
                'href' => route('reports.revenue'),
                'tone' => 'green',
            ],
            [
                'key' => 'membership',
                'title' => 'Membership Report',
                'sub' => 'Memberships, plans & churn',
                'href' => route('reports.memberships'),
                'tone' => 'blue',
            ],
            [
                'key' => 'attendance',
                'title' => 'Attendance Report',
                'sub' => 'Check-ins & attendance',
                'href' => route('reports.attendance'),
                'tone' => 'cyan',
            ],
            [
                'key' => 'classes',
                'title' => 'Classes Report',
                'sub' => 'Bookings & class performance',
                'href' => route('reports.classes'),
                'tone' => 'purple',
            ],
            [
                'key' => 'trainers',
                'title' => 'Trainer Performance',
                'sub' => 'Trainer sessions & bookings',
                'href' => route('reports.classes'),
                'tone' => 'pink',
            ],
            [
                'key' => 'payments',
                'title' => 'Payment Summary',
                'sub' => 'Payments & refunds overview',
                'href' => route('payments.index'),
                'tone' => 'amber',
            ],
        ];
    }

    /**
     * Top five class types by booked seats on sessions in the window.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    private function topClasses(int $gymId, array $filters): array
    {
        $schedules = ClassSchedule::query()
            ->tap(fn ($q) => $this->scheduleScope($q, $gymId, $filters, $filters['fromDate'], $filters['toDate']))
            ->with([
                'gymClass:id,name,color,max_capacity',
                'trainer:id,first_name,last_name',
            ])
            ->withCount([
                'bookings as booked_count' => fn ($q) => $q->whereIn('status', self::BOOKED_STATUSES),
            ])
            ->get(['id', 'gym_class_id', 'trainer_id', 'max_capacity', 'starts_at']);

        $byClass = [];
        foreach ($schedules as $schedule) {
            $class = $schedule->gymClass;
            if (!$class) {
                continue;
            }

            $entry = $byClass[$class->id] ??= [
                'id' => $class->id,
                'name' => (string) $class->name,
                'color' => (string) ($class->color ?? ''),
                'bookings' => 0,
                'seats' => 0,
                'trainers' => [],
            ];

            $entry['bookings'] += (int) $schedule->booked_count;
            $entry['seats'] += (int) ($schedule->max_capacity ?? $class->max_capacity ?? 0);

            if ($schedule->trainer) {
                $name = trim($schedule->trainer->first_name.' '.$schedule->trainer->last_name);
                $entry['trainers'][$name] = ($entry['trainers'][$name] ?? 0) + 1;
            }

            $byClass[$class->id] = $entry;
        }

        return collect($byClass)
            ->sortByDesc('bookings')
            ->take(5)
            ->values()
            ->map(function (array $entry) {
                arsort($entry['trainers']);

                return [
                    'id' => $entry['id'],
                    'name' => $entry['name'],
                    'color' => $entry['color'],
                    'bookings' => $entry['bookings'],
                    'occupancy' => $entry['seats'] > 0
                        ? (int) round(min(100, $entry['bookings'] / $entry['seats'] * 100))
                        : null,
                    'instructor' => array_key_first($entry['trainers']),
                ];
            })
            ->all();
    }

    /**
     * Average successful check-ins per two-hour slot, by weekday.
     *
     * @return array<string, mixed>
     */
    private function peakHours(int $gymId, Carbon $from, Carbon $to): array
    {
        // WEEKDAY() is 0 = Monday ... 6 = Sunday, matching the column order.
        $raw = CheckIn::forGym($gymId)
            ->successful()
            ->whereBetween('checked_in_at', [$from, $to])
            ->selectRaw('WEEKDAY(checked_in_at) as agg_dow, FLOOR(HOUR(checked_in_at) / 2) * 2 as agg_slot, COUNT(*) as agg_total')
            ->groupBy('agg_dow', 'agg_slot')
            ->get();

        // How many times each weekday occurs in the window, to turn totals
        // into a per-day average.
        $dayCounts = array_fill(0, 7, 0);
        foreach ($this->eachDay($from, $to->min(now())) as $day) {
            $dayCounts[($day->dayOfWeekIso + 6) % 7]++;
        }

        $matrix = [];
        $max = 0.0;
        foreach (self::HEAT_BUCKETS as $bucket) {
            $row = [];
            for ($dow = 0; $dow < 7; $dow++) {
                $total = (int) ($raw->first(fn ($r) => (int) $r->agg_dow === $dow && (int) $r->agg_slot === $bucket)->agg_total ?? 0);
                $avg = $dayCounts[$dow] > 0 ? round($total / $dayCounts[$dow], 1) : 0.0;
                $row[] = $avg;
                $max = max($max, $avg);
            }
            $matrix[] = $row;
        }

        return [
            'days' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'],
            'buckets' => array_map(fn (int $hour) => $this->hourLabel($hour), self::HEAT_BUCKETS),
            'matrix' => $matrix,
            'max' => $max,
            'peak' => $this->peakLabel($matrix),
        ];
    }

    /**
     * @param  array<int, array<int, float>>  $matrix
     */
    private function peakLabel(array $matrix): ?string
    {
        $bestBucket = null;
        $bestValue = 0.0;
        $bestIsWeekday = true;

        foreach ($matrix as $bucketIndex => $row) {
            $weekday = array_sum(array_slice($row, 0, 5)) / 5;
            $weekend = array_sum(array_slice($row, 5)) / 2;

            if ($weekday >= $weekend && $weekday > $bestValue) {
                $bestValue = $weekday;
                $bestBucket = $bucketIndex;
                $bestIsWeekday = true;
            } elseif ($weekend > $weekday && $weekend > $bestValue) {
                $bestValue = $weekend;
                $bestBucket = $bucketIndex;
                $bestIsWeekday = false;
            }
        }

        if ($bestBucket === null || $bestValue <= 0) {
            return null;
        }

        $startHour = self::HEAT_BUCKETS[$bestBucket];

        return sprintf(
            'Peak time: %s – %s on %s',
            $this->hourLabel($startHour),
            $this->hourLabel($startHour + 2),
            $bestIsWeekday ? 'Weekdays' : 'Weekends'
        );
    }

    private function hourLabel(int $hour): string
    {
        $hour = $hour % 24;

        if ($hour === 0) {
            return '12AM';
        }
        if ($hour === 12) {
            return '12PM';
        }

        return $hour < 12 ? $hour.'AM' : ($hour - 12).'PM';
    }

    /**
     * @return array<string, mixed>
     */
    private function membershipBreakdown(int $gymId): array
    {
        $rows = Membership::query()
            ->withoutGlobalScope('gym')
            ->where('memberships.gym_id', $gymId)
            ->where('memberships.status', 'active')
            ->notLapsed()
            ->join('membership_plans', 'memberships.membership_plan_id', '=', 'membership_plans.id')
            ->selectRaw('membership_plans.name as plan_name, COUNT(*) as agg_total')
            ->groupBy('membership_plans.name')
            ->orderByDesc('agg_total')
            ->get();

        $total = (int) $rows->sum('agg_total');

        return [
            'total' => $total,
            'items' => $rows->map(fn ($row) => [
                'name' => (string) $row->plan_name,
                'count' => (int) $row->agg_total,
                'pct' => $total > 0 ? round($row->agg_total / $total * 100, 1) : 0,
            ])->values()->all(),
        ];
    }

    /**
     * Recent exports and the gym's emailed report schedules.
     *
     * @return array<string, mixed>
     */
    private function activity(int $gymId): array
    {
        $exports = GymReportExport::forGym($gymId)
            ->latest()
            ->limit(4)
            ->get()
            ->map(fn (GymReportExport $export) => [
                'id' => $export->id,
                'title' => $this->reportTitle($export->report_type).' – '.($export->period_end?->format('M Y') ?? $export->created_at->format('M Y')),
                'sub' => $export->created_at->format('M j, Y g:i A').' · '.strtoupper((string) $export->format),
                'format' => (string) $export->format,
            ])
            ->all();

        $schedules = GymReportSchedule::forGym($gymId)
            ->orderByDesc('is_active')
            ->orderBy('next_run_at')
            ->limit(6)
            ->get()
            ->map(fn (GymReportSchedule $schedule) => [
                'id' => $schedule->id,
                'name' => (string) $schedule->name,
                'report_type' => (string) $schedule->report_type,
                'cadence' => 'Scheduled – '.ucfirst((string) $schedule->frequency),
                'next_run' => $schedule->next_run_at
                    ? 'Next: '.$schedule->next_run_at->timezone($schedule->timezone ?: 'UTC')->format('M j, Y')
                    : null,
                'is_active' => (bool) $schedule->is_active,
                'last_status' => $schedule->last_status,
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

    public function reportTitle(string $type): string
    {
        return match ($type) {
            'revenue' => 'Revenue Report',
            'memberships' => 'Membership Report',
            'attendance' => 'Attendance Report',
            'classes' => 'Classes Report',
            default => 'Overview Report',
        };
    }

    /**
     * Options for the "Schedule Report" modal.
     *
     * @return array<string, mixed>
     */
    private function scheduleForm(Gym $gym): array
    {
        return [
            'report_types' => array_map(
                fn (string $type) => ['value' => $type, 'label' => $this->reportTitle($type)],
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

    /**
     * For values that are already percentages, movement is expressed in
     * points rather than a percentage of a percentage.
     */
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

    private function symbol(): string
    {
        return match ($this->currency) {
            'GBP' => '£',
            'EUR' => '€',
            'USD' => '$',
            default => $this->currency.' ',
        };
    }
}
