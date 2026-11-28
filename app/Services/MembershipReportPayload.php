<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymReportExport;
use App\Models\GymReportSchedule;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Services\Reports\RefundsGivenBack;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Everything the React membership report page (/reports/memberships) needs,
 * in one JSON blob. Rebuilt by /reports/memberships/data whenever the date
 * range or filters change, so every widget stays computed from live rows.
 *
 * "Active as of a date" is reconstructed from lifecycle timestamps
 * (created_at, cancelled_at, expired_at, end_date) so the previous-period
 * deltas compare real states, not today's counts twice. MRR is the sum of
 * plan prices on currently active memberships normalized to a month; plans
 * without a recurring billing period contribute nothing.
 */
class MembershipReportPayload
{
    /** Fixed display order for the status breakdown. */
    private const STATUSES = [
        Membership::STATUS_ACTIVE,
        Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
        Membership::STATUS_PENDING,
        Membership::STATUS_PAUSED,
        Membership::STATUS_CANCELLED,
        Membership::STATUS_EXPIRED,
    ];

    /** SQL expression converting a plan's price to a monthly amount. */
    private const MONTHLY_FACTOR_SQL = "(CASE membership_plans.billing_period
            WHEN 'weekly' THEN 52 / 12
            WHEN 'monthly' THEN 1
            WHEN 'quarterly' THEN 1 / 3
            WHEN 'bi_annual' THEN 1 / 6
            WHEN 'yearly' THEN 1 / 12
            ELSE 0
        END / GREATEST(COALESCE(membership_plans.billing_interval, 1), 1))";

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

        $planStats = $this->planStats($gymId, $filters);
        $statusCounts = $this->statusCounts($gymId, $filters);
        $kpis = $this->kpis($gymId, $filters, $planStats);
        $renewals = $this->upcomingRenewals($gymId, $filters);
        $stats = $this->stats($gymId, $filters);

        return [
            'meta' => [
                'title' => 'Membership Report',
                'subtitle' => 'Track active memberships, churn, renewals and plan performance across your gym.',
                'gym_name' => (string) $gym->name,
                'currency' => $this->currency,
                'currency_symbol' => $this->symbol(),
                'generated_at' => now()->toIso8601String(),
                'generated_label' => 'Data as of '.now()->format('M j, Y, g:i A'),
            ],
            'csrf' => csrf_token(),
            'routes' => [
                'data' => route('reports.memberships.data'),
                'export_csv' => route('reports.export', ['type' => 'memberships', 'format' => 'csv']),
                'export_pdf' => route('reports.export', ['type' => 'memberships', 'format' => 'pdf']),
                'schedules_store' => route('reports.schedules.store'),
                'members_index' => route('members.index'),
                'memberships_index' => route('memberships.index'),
                'reports_index' => route('reports.index'),
            ],
            'filters' => $this->filtersPayload($gymId, $filters),
            'kpis' => $kpis,
            'growth' => $this->growth($gymId, $filters),
            'status_breakdown' => $statusCounts,
            'plans' => $planStats,
            'insights' => $this->insights($kpis, $planStats, $renewals['total']),
            'stats' => $stats,
            'upcoming_renewals' => $renewals,
            'expiring_soon' => $this->expiringSoon($gymId, $filters),
            'mix' => $this->billingMix($gymId, $filters),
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

        $planId = is_numeric($query['plan'] ?? null) ? (int) $query['plan'] : null;
        if ($planId !== null) {
            $exists = MembershipPlan::forGym($gymId)->whereKey($planId)->exists();
            $planId = $exists ? $planId : null;
        }

        $status = in_array($query['status'] ?? null, self::STATUSES, true)
            ? $query['status']
            : null;

        return [
            'preset' => $preset,
            'fromDate' => $from,
            'toDate' => $to,
            'prevFromDate' => $prevFrom,
            'prevToDate' => $prevTo,
            'planId' => $planId,
            'status' => $status,
        ];
    }

    /**
     * All memberships this report considers: the gym's rows narrowed by the
     * plan and status filters. Public so the CSV export (GymReportCsv) lists
     * the same memberships the page counts.
     *
     * @param  array<string, mixed>  $filters
     */
    public function base(int $gymId, array $filters): Builder
    {
        $query = Membership::forGym($gymId);

        if ($filters['planId'] !== null) {
            $query->where('membership_plan_id', $filters['planId']);
        }
        if ($filters['status'] !== null) {
            $query->where('memberships.status', $filters['status']);
        }

        return $query;
    }

    /**
     * Memberships that were active on a given date, reconstructed from
     * lifecycle timestamps. The status filter is intentionally ignored here:
     * a membership's current status says nothing about a past date.
     *
     * $lastDayFrom is the earliest last day that still counts, when that is
     * not $date's own day: a count taken the instant before a window opens
     * passes the window's first day, since a membership whose last day was
     * the day before had run out by then.
     *
     * @param  array<string, mixed>  $filters
     */
    private function activeAt(int $gymId, array $filters, Carbon $date, ?Carbon $lastDayFrom = null): Builder
    {
        // Columns are qualified because callers join membership_plans, which
        // shares several column names. Rows still waiting on their first
        // payment or approval have never been active, so they are excluded
        // outright.
        $query = Membership::query()
            ->where('memberships.gym_id', $gymId)
            ->whereNotIn('memberships.status', [Membership::STATUS_PENDING, Membership::STATUS_AWAITING_RECEPTION_PAYMENT])
            ->where('memberships.created_at', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('memberships.cancelled_at')->orWhere('memberships.cancelled_at', '>', $date);
            })
            ->where(function ($q) use ($date) {
                $q->whereNull('memberships.expired_at')->orWhere('memberships.expired_at', '>', $date);
            })
            ->where(function ($q) use ($date, $lastDayFrom) {
                $q->whereNull('memberships.end_date')->orWhere('memberships.end_date', '>=', ($lastDayFrom ?? $date)->toDateString());
            });

        if ($filters['planId'] !== null) {
            $query->where('membership_plan_id', $filters['planId']);
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function filtersPayload(int $gymId, array $filters): array
    {
        $plans = MembershipPlan::forGym($gymId)
            ->orderBy('display_order')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (MembershipPlan $plan) => ['id' => $plan->id, 'name' => (string) $plan->name])
            ->values()
            ->all();

        return [
            'preset' => $filters['preset'],
            'from' => $filters['fromDate']->toDateString(),
            'to' => $filters['toDate']->toDateString(),
            'plan' => $filters['planId'],
            'status' => $filters['status'],
            'range_label' => $this->rangeLabel($filters['fromDate'], $filters['toDate']),
            'compare_label' => 'vs '.$this->rangeLabel($filters['prevFromDate'], $filters['prevToDate']),
            'options' => [
                'plans' => $plans,
                'statuses' => array_map(
                    fn (string $status) => ['value' => $status, 'label' => $this->statusLabel($status)],
                    self::STATUSES
                ),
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

    // ------------------------------------------------------------------
    //  KPI row
    // ------------------------------------------------------------------

    /**
     * The six headline tiles with movement against the preceding window.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $planStats
     * @return array<int, array<string, mixed>>
     */
    private function kpis(int $gymId, array $filters, array $planStats): array
    {
        $from = $filters['fromDate'];
        $to = $filters['toDate'];
        $prevFrom = $filters['prevFromDate'];
        $prevTo = $filters['prevToDate'];
        $asOf = $to->copy()->min(now());

        $active = $this->activeAt($gymId, $filters, $asOf)->count();
        $prevActive = $this->activeAt($gymId, $filters, $prevTo)->count();

        $new = $this->base($gymId, $filters)->whereBetween('created_at', [$from, $to])->count();
        $prevNew = $this->base($gymId, $filters)->whereBetween('created_at', [$prevFrom, $prevTo])->count();

        // Cancellations count every membership cancelled in the window, no
        // matter what its status filter would say today.
        $cancelled = $this->cancelledIn($gymId, $filters, $from, $to);
        $prevCancelled = $this->cancelledIn($gymId, $filters, $prevFrom, $prevTo);

        $churn = $prevActive > 0 ? round($cancelled / $prevActive * 100, 1) : ($cancelled > 0 ? 100.0 : 0.0);
        // Taken at the end of the day before the previous window, as
        // $prevActive is for this one. The start of that day left out
        // anyone who joined during it.
        $prevBase = $this->activeAt($gymId, $filters, $prevFrom->copy()->subDay()->endOfDay())->count();
        $prevChurn = $prevBase > 0 ? round($prevCancelled / $prevBase * 100, 1) : ($prevCancelled > 0 ? 100.0 : 0.0);

        $mrr = (float) ($planStats['mrr_total'] ?? 0);
        // The movement prices both dates the same way. The tile's value counts
        // rows that are active today; comparing that with a rebuilt past
        // figure would show a change where nothing moved.
        $mrrNow = $this->mrrAt($gymId, $filters, $asOf);
        $prevMrr = $this->mrrAt($gymId, $filters, $prevTo);

        $renewalsDue = $this->renewalsDueBase($gymId, $filters)->count();

        return [
            [
                'key' => 'active',
                'label' => 'Active Memberships',
                'format' => 'number',
                'value' => $active,
                'delta' => $this->deltaPct($active, $prevActive),
            ],
            [
                'key' => 'new',
                'label' => 'New This Period',
                'format' => 'signed',
                'value' => $new,
                'delta' => $this->deltaPct($new, $prevNew),
            ],
            [
                'key' => 'cancelled',
                'label' => 'Cancelled This Period',
                'format' => 'number',
                'value' => $cancelled,
                'delta' => $this->deltaPct($cancelled, $prevCancelled),
                'tone' => 'inverse',
            ],
            [
                'key' => 'churn',
                'label' => 'Churn Rate',
                'format' => 'percent',
                'value' => $churn,
                'delta' => $this->deltaPoints($churn, $prevChurn),
                'tone' => 'inverse',
            ],
            [
                'key' => 'mrr',
                'label' => 'Monthly Recurring Revenue',
                'format' => 'money',
                'value' => round($mrr, 2),
                'delta' => $this->deltaPct($mrrNow, $prevMrr),
            ],
            [
                'key' => 'renewals_due',
                'label' => 'Renewals Due',
                'format' => 'number',
                'value' => $renewalsDue,
                'sub' => 'Next 30 days',
                'link' => route('memberships.index'),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function cancelledIn(int $gymId, array $filters, Carbon $from, Carbon $to): int
    {
        $query = Membership::forGym($gymId)->whereBetween('cancelled_at', [$from, $to]);

        if ($filters['planId'] !== null) {
            $query->where('membership_plan_id', $filters['planId']);
        }

        return $query->count();
    }

    /**
     * Estimated MRR on a past date: plan prices of memberships active then,
     * normalized to a month. A membership that is paused now and was already
     * paused on that date is left out, since it was not billing then. Pauses
     * that have since ended leave no trace, so those rows still count.
     *
     * @param  array<string, mixed>  $filters
     */
    private function mrrAt(int $gymId, array $filters, Carbon $date): float
    {
        return (float) $this->activeAt($gymId, $filters, $date)
            ->where(function ($q) use ($date) {
                $q->where('memberships.status', '!=', Membership::STATUS_PAUSED)
                    ->orWhere('memberships.paused_at', '>', $date);
            })
            ->join('membership_plans', 'memberships.membership_plan_id', '=', 'membership_plans.id')
            ->selectRaw('COALESCE(SUM(COALESCE(NULLIF(memberships.price_paid, 0), membership_plans.price) * '.self::MONTHLY_FACTOR_SQL.'), 0) as agg_mrr')
            ->value('agg_mrr');
    }

    /**
     * Active memberships whose next billing (or end date, when there is no
     * billing date) falls in the next 30 days.
     *
     * @param  array<string, mixed>  $filters
     */
    private function renewalsDueBase(int $gymId, array $filters): Builder
    {
        $query = Membership::query()
            ->where('memberships.gym_id', $gymId)
            ->where('memberships.status', Membership::STATUS_ACTIVE)
            ->whereRaw('COALESCE(memberships.next_billing_date, memberships.end_date) BETWEEN ? AND ?', [
                today()->toDateString(),
                today()->addDays(30)->toDateString(),
            ]);

        if ($filters['planId'] !== null) {
            $query->where('membership_plan_id', $filters['planId']);
        }

        return $query;
    }

    // ------------------------------------------------------------------
    //  Charts
    // ------------------------------------------------------------------

    /**
     * Daily new memberships vs cancellations across the window.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function growth(int $gymId, array $filters): array
    {
        $from = $filters['fromDate'];
        $to = $filters['toDate'];

        $newByDay = $this->base($gymId, $filters)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as agg_day, COUNT(*) as agg_total')
            ->groupBy('agg_day')
            ->pluck('agg_total', 'agg_day')
            ->mapWithKeys(fn ($total, $day) => [substr((string) $day, 0, 10) => (int) $total]);

        $cancelledQuery = Membership::forGym($gymId)->whereBetween('cancelled_at', [$from, $to]);
        if ($filters['planId'] !== null) {
            $cancelledQuery->where('membership_plan_id', $filters['planId']);
        }
        $cancelledByDay = $cancelledQuery
            ->selectRaw('DATE(cancelled_at) as agg_day, COUNT(*) as agg_total')
            ->groupBy('agg_day')
            ->pluck('agg_total', 'agg_day')
            ->mapWithKeys(fn ($total, $day) => [substr((string) $day, 0, 10) => (int) $total]);

        $points = [];
        foreach ($this->eachDay($from, $to) as $day) {
            $key = $day->toDateString();
            $points[] = [
                'date' => $key,
                'label' => $day->format('M j'),
                'new' => $newByDay[$key] ?? 0,
                'cancelled' => $cancelledByDay[$key] ?? 0,
            ];
        }

        return ['points' => $points];
    }

    /**
     * Current membership counts by status.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function statusCounts(int $gymId, array $filters): array
    {
        $counts = $this->base($gymId, $filters)
            ->selectRaw('memberships.status as agg_status, COUNT(*) as agg_total')
            ->groupBy('agg_status')
            ->pluck('agg_total', 'agg_status');

        $total = (int) $counts->sum();

        // Memberships that ran out without renewing keep the active status
        // for good. They get their own line so Active matches the plan
        // table and the members list.
        $lapsed = $this->base($gymId, $filters)
            ->where('memberships.status', Membership::STATUS_ACTIVE)
            ->lapsed()
            ->count();

        $items = [];
        foreach (self::STATUSES as $status) {
            $count = (int) ($counts[$status] ?? 0);
            if ($status === Membership::STATUS_ACTIVE) {
                $count -= $lapsed;
            }
            if ($count === 0 && $filters['status'] !== null && $filters['status'] !== $status) {
                continue;
            }
            $items[] = [
                'key' => $status,
                'label' => $this->statusLabel($status),
                'count' => $count,
                'pct' => $total > 0 ? round($count / $total * 100, 1) : 0,
            ];
        }

        if ($lapsed > 0) {
            $items[] = [
                'key' => 'lapsed',
                'label' => 'Ended, Not Renewed',
                'count' => $lapsed,
                'pct' => round($lapsed / $total * 100, 1),
            ];
        }

        return ['total' => $total, 'items' => $items];
    }

    /**
     * Per-plan stats powering the donut, the revenue bars and the plan
     * performance table: active members, new/cancelled in the window,
     * monthly-normalized revenue, average membership length and a weekly
     * new-membership sparkline.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function planStats(int $gymId, array $filters): array
    {
        $from = $filters['fromDate'];
        $to = $filters['toDate'];

        $plansQuery = MembershipPlan::forGym($gymId);
        if ($filters['planId'] !== null) {
            $plansQuery->whereKey($filters['planId']);
        }
        $plans = $plansQuery->orderBy('display_order')->orderBy('name')->get();

        $active = Membership::query()
            ->where('memberships.gym_id', $gymId)
            ->where('memberships.status', Membership::STATUS_ACTIVE)
            ->notLapsed()
            ->join('membership_plans', 'memberships.membership_plan_id', '=', 'membership_plans.id')
            ->selectRaw('memberships.membership_plan_id as agg_plan, COUNT(*) as agg_total, COALESCE(SUM(COALESCE(NULLIF(memberships.price_paid, 0), membership_plans.price) * '.self::MONTHLY_FACTOR_SQL.'), 0) as agg_mrr')
            ->groupBy('agg_plan')
            ->get()
            ->keyBy('agg_plan');

        $newRows = Membership::forGym($gymId)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('membership_plan_id as agg_plan, COUNT(*) as agg_total')
            ->groupBy('agg_plan')
            ->pluck('agg_total', 'agg_plan');

        $cancelledRows = Membership::forGym($gymId)
            ->whereBetween('cancelled_at', [$from, $to])
            ->selectRaw('membership_plan_id as agg_plan, COUNT(*) as agg_total')
            ->groupBy('agg_plan')
            ->pluck('agg_total', 'agg_plan');

        // Average membership length in days, over every membership the plan
        // ever had: lifetime rows use today as their open end.
        $lengthRows = Membership::forGym($gymId)
            ->selectRaw('membership_plan_id as agg_plan, AVG(GREATEST(0, DATEDIFF(LEAST(COALESCE(cancelled_at, expired_at, CURDATE()), CURDATE()), COALESCE(start_date, created_at)))) as agg_days')
            ->groupBy('agg_plan')
            ->pluck('agg_days', 'agg_plan');

        // Weekly new memberships per plan for the trend sparklines.
        $sparkRows = Membership::forGym($gymId)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('membership_plan_id as agg_plan, YEARWEEK(created_at, 3) as agg_week, COUNT(*) as agg_total')
            ->groupBy('agg_plan', 'agg_week')
            ->get()
            ->groupBy('agg_plan');

        $weeks = $this->weekKeys($from, $to);

        $items = [];
        $mrrTotal = 0.0;
        $activeTotal = 0;
        foreach ($plans as $plan) {
            $planActive = (int) ($active[$plan->id]->agg_total ?? 0);
            $planMrr = (float) ($active[$plan->id]->agg_mrr ?? 0);
            $planNew = (int) ($newRows[$plan->id] ?? 0);
            $planCancelled = (int) ($cancelledRows[$plan->id] ?? 0);

            // Plans nobody ever joined would only add noise to the table.
            if ($planActive === 0 && $planNew === 0 && $planCancelled === 0 && !isset($lengthRows[$plan->id])) {
                continue;
            }

            $byWeek = ($sparkRows[$plan->id] ?? collect())->pluck('agg_total', 'agg_week');
            $spark = array_map(fn (string $week) => (int) ($byWeek[$week] ?? 0), $weeks);

            $items[] = [
                'id' => $plan->id,
                'name' => (string) $plan->name,
                'active' => $planActive,
                'new' => $planNew,
                'cancelled' => $planCancelled,
                'mrr' => round($planMrr, 2),
                'avg_length_months' => isset($lengthRows[$plan->id])
                    ? round((float) $lengthRows[$plan->id] / 30.44, 1)
                    : null,
                'spark' => $spark,
            ];

            $mrrTotal += $planMrr;
            $activeTotal += $planActive;
        }

        usort($items, fn (array $a, array $b) => $b['active'] <=> $a['active']);

        foreach ($items as $index => $item) {
            $items[$index]['members_pct'] = $activeTotal > 0 ? round($item['active'] / $activeTotal * 100, 1) : 0;
            $items[$index]['mrr_pct'] = $mrrTotal > 0 ? round($item['mrr'] / $mrrTotal * 100, 1) : 0;
        }

        return [
            'items' => $items,
            'active_total' => $activeTotal,
            'mrr_total' => round($mrrTotal, 2),
        ];
    }

    /**
     * Active memberships grouped by their plan's billing period.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function billingMix(int $gymId, array $filters): array
    {
        $query = Membership::query()
            ->where('memberships.gym_id', $gymId)
            ->where('memberships.status', Membership::STATUS_ACTIVE)
            ->notLapsed()
            ->join('membership_plans', 'memberships.membership_plan_id', '=', 'membership_plans.id');

        if ($filters['planId'] !== null) {
            $query->where('memberships.membership_plan_id', $filters['planId']);
        }

        $rows = $query
            ->selectRaw("COALESCE(NULLIF(membership_plans.billing_period, ''), 'other') as agg_period, COUNT(*) as agg_total")
            ->groupBy('agg_period')
            ->orderByDesc('agg_total')
            ->get();

        $total = (int) $rows->sum('agg_total');

        return [
            'total' => $total,
            'items' => $rows->map(fn ($row) => [
                'key' => (string) $row->agg_period,
                'label' => $this->billingPeriodLabel((string) $row->agg_period),
                'count' => (int) $row->agg_total,
                'pct' => $total > 0 ? round((int) $row->agg_total / $total * 100, 1) : 0,
            ])->values()->all(),
        ];
    }

    // ------------------------------------------------------------------
    //  Stat tiles
    // ------------------------------------------------------------------

    /**
     * The six small tiles under the charts. Every figure comes from a real
     * column; there is no trial or freeze-request data in this schema, so
     * those mockup tiles are replaced by renewals processed, memberships on
     * pause and the auto-renew share.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function stats(int $gymId, array $filters): array
    {
        $from = $filters['fromDate'];
        $to = $filters['toDate'];
        $prevFrom = $filters['prevFromDate'];
        $prevTo = $filters['prevToDate'];

        $retention = $this->retention($gymId, $filters, $from, $to);
        $prevRetention = $this->retention($gymId, $filters, $prevFrom, $prevTo);

        $avgLength = $this->avgLengthMonths($gymId, $filters, now());
        $prevAvgLength = $this->avgLengthMonths($gymId, $filters, now()->subDays(30));

        $revenue = $this->membershipRevenue($gymId, $filters, $from, $to);
        $prevRevenue = $this->membershipRevenue($gymId, $filters, $prevFrom, $prevTo);

        $avgRevenue = $revenue['members'] > 0 ? $revenue['total'] / $revenue['members'] : 0.0;
        $prevAvgRevenue = $prevRevenue['members'] > 0 ? $prevRevenue['total'] / $prevRevenue['members'] : 0.0;

        $renewed = $this->base($gymId, $filters)->whereBetween('renewed_at', [$from, $to])->count();
        $prevRenewed = $this->base($gymId, $filters)->whereBetween('renewed_at', [$prevFrom, $prevTo])->count();

        $pausedQuery = Membership::forGym($gymId)->where('memberships.status', Membership::STATUS_PAUSED);
        if ($filters['planId'] !== null) {
            $pausedQuery->where('membership_plan_id', $filters['planId']);
        }
        $paused = $pausedQuery->count();

        $activeQuery = fn () => tap(
            Membership::forGym($gymId)->where('memberships.status', Membership::STATUS_ACTIVE)->notLapsed(),
            function ($q) use ($filters) {
                if ($filters['planId'] !== null) {
                    $q->where('membership_plan_id', $filters['planId']);
                }
            }
        );
        $activeCount = $activeQuery()->count();
        $autoRenew = $activeQuery()->where('auto_renew', true)->count();

        return [
            'retention' => [
                'value' => $retention,
                'delta' => $this->deltaPoints($retention, $prevRetention),
            ],
            'avg_length_months' => [
                'value' => $avgLength,
                'delta' => $avgLength !== null && $prevAvgLength !== null
                    ? ['pct' => abs(round($avgLength - $prevAvgLength, 1)), 'direction' => $avgLength >= $prevAvgLength ? ($avgLength > $prevAvgLength ? 'up' : 'flat') : 'down', 'unit' => ' mo']
                    : null,
            ],
            'avg_revenue_per_member' => [
                'value' => round($avgRevenue, 2),
                'delta' => $this->deltaPct($avgRevenue, $prevAvgRevenue),
            ],
            'renewals_processed' => [
                'value' => $renewed,
                'delta' => $this->deltaPct($renewed, $prevRenewed),
            ],
            'paused' => [
                'value' => $paused,
            ],
            'auto_renew_share' => [
                'value' => $activeCount > 0 ? round($autoRenew / $activeCount * 100, 1) : null,
            ],
        ];
    }

    /**
     * Of the memberships active when the window opened, the share still
     * active at its close.
     *
     * @param  array<string, mixed>  $filters
     */
    private function retention(int $gymId, array $filters, Carbon $from, Carbon $to): ?float
    {
        $asOfEnd = $to->copy()->min(now());

        // Counted the instant before the window opens, as the Reports
        // overview does. A whole day back left out anyone who joined on
        // the day before, and kept memberships whose last day was that
        // day, so this window was blamed for them ending.
        $base = $this->activeAt($gymId, $filters, $from->copy()->subSecond(), $from)->count();
        if ($base === 0) {
            return null;
        }

        $retained = $this->activeAt($gymId, $filters, $asOfEnd)
            ->where('created_at', '<', $from)
            ->count();

        return round(min(100, $retained / $base * 100), 1);
    }

    /**
     * Average membership length in months for rows that existed by the given
     * date, so the "vs last month" movement compares like with like.
     *
     * @param  array<string, mixed>  $filters
     */
    private function avgLengthMonths(int $gymId, array $filters, Carbon $asOf): ?float
    {
        $query = Membership::forGym($gymId)->where('created_at', '<=', $asOf);
        if ($filters['planId'] !== null) {
            $query->where('membership_plan_id', $filters['planId']);
        }

        $days = $query
            ->selectRaw('AVG(GREATEST(0, DATEDIFF(LEAST(COALESCE(cancelled_at, expired_at, ?), ?), COALESCE(start_date, created_at)))) as agg_days', [
                $asOf->toDateString(),
                $asOf->toDateString(),
            ])
            ->value('agg_days');

        return $days === null ? null : round((float) $days / 30.44, 1);
    }

    /**
     * Membership money collected in the window from the members who paid in
     * it: payments tied to a membership or taken as recurring charges, less
     * what was given back on those same payments inside the window.
     *
     * This only feeds the average per paying member, so the refunds have to
     * belong to the same people as the count. Taking off a refund of an older
     * payment (someone not counted here) drove the average down, even below
     * zero, in a window with late refunds and few payers. A refund after the
     * window closes still does not change it, as in every other report.
     *
     * @param  array<string, mixed>  $filters
     * @return array{total: float, members: int}
     */
    private function membershipRevenue(int $gymId, array $filters, Carbon $from, Carbon $to): array
    {
        // Membership payments taken in the window. The takings and the
        // refunds on them both start from here.
        $paidInWindow = function () use ($gymId, $filters, $from, $to) {
            $query = Payment::forGym($gymId)
                ->where(function ($q) {
                    $q->whereNotNull('payments.membership_id')->orWhere('payments.payment_type', 'recurring');
                })
                ->whereIn('payments.status', ['succeeded', 'completed', 'refunded'])
                // Skip the negative ledger row a staff refund writes: that is
                // the refund, which comes off below.
                ->where('payments.amount', '>=', 0)
                ->whereRaw('COALESCE(payments.processed_at, payments.created_at) BETWEEN ? AND ?', [$from, $to]);

            if ($filters['planId'] !== null) {
                $planId = $filters['planId'];
                $query->whereHas('membership', fn ($q) => $q->where('membership_plan_id', $planId));
            }

            return $query;
        };

        $row = $paidInWindow()
            ->selectRaw('COALESCE(SUM(amount), 0) as agg_total, COUNT(DISTINCT user_id) as agg_members')
            ->first();

        $refunds = RefundsGivenBack::total($gymId, $paidInWindow(), $from, $to);

        return [
            'total' => (float) ($row->agg_total ?? 0) - $refunds,
            'members' => (int) ($row->agg_members ?? 0),
        ];
    }

    // ------------------------------------------------------------------
    //  Lists
    // ------------------------------------------------------------------

    /**
     * The next renewals inside 30 days, soonest first.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function upcomingRenewals(int $gymId, array $filters): array
    {
        $query = $this->renewalsDueBase($gymId, $filters);
        $total = (clone $query)->count();

        $rows = $query
            ->join('users', 'memberships.user_id', '=', 'users.id')
            ->join('membership_plans', 'memberships.membership_plan_id', '=', 'membership_plans.id')
            ->selectRaw('memberships.id as agg_id, memberships.user_id as agg_user_id,
                CONCAT(users.first_name, " ", users.last_name) as agg_name,
                membership_plans.name as agg_plan,
                membership_plans.billing_period as agg_period,
                COALESCE(NULLIF(memberships.price_paid, 0), membership_plans.price) as agg_amount,
                COALESCE(memberships.next_billing_date, memberships.end_date) as agg_date')
            ->orderByRaw('COALESCE(memberships.next_billing_date, memberships.end_date)')
            ->limit(6)
            ->get();

        return [
            'total' => $total,
            'items' => $rows->map(fn ($row) => [
                'id' => (int) $row->agg_id,
                'name' => trim((string) $row->agg_name),
                'plan' => (string) $row->agg_plan,
                'cadence' => $this->billingPeriodLabel((string) $row->agg_period),
                'amount' => round((float) $row->agg_amount, 2),
                'date' => substr((string) $row->agg_date, 0, 10),
                'date_label' => 'Renews '.Carbon::parse((string) $row->agg_date)->format('M j, Y'),
                'url' => route('members.show', $row->agg_user_id),
            ])->all(),
        ];
    }

    /**
     * Memberships whose end date lands inside the next 7 days.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function expiringSoon(int $gymId, array $filters): array
    {
        $query = Membership::query()
            ->where('memberships.gym_id', $gymId)
            ->whereIn('memberships.status', [Membership::STATUS_ACTIVE, Membership::STATUS_PAUSED])
            ->whereBetween('memberships.end_date', [today()->toDateString(), today()->addDays(7)->toDateString()]);

        if ($filters['planId'] !== null) {
            $query->where('membership_plan_id', $filters['planId']);
        }

        $total = (clone $query)->count();

        $rows = $query
            ->join('users', 'memberships.user_id', '=', 'users.id')
            ->join('membership_plans', 'memberships.membership_plan_id', '=', 'membership_plans.id')
            ->selectRaw('memberships.id as agg_id, memberships.user_id as agg_user_id,
                CONCAT(users.first_name, " ", users.last_name) as agg_name,
                membership_plans.name as agg_plan,
                memberships.end_date as agg_date')
            ->orderBy('memberships.end_date')
            ->limit(6)
            ->get();

        return [
            'total' => $total,
            'items' => $rows->map(fn ($row) => [
                'id' => (int) $row->agg_id,
                'name' => trim((string) $row->agg_name),
                'plan' => (string) $row->agg_plan,
                'date' => substr((string) $row->agg_date, 0, 10),
                'date_label' => 'Expires '.Carbon::parse((string) $row->agg_date)->format('M j, Y'),
                'url' => route('members.show', $row->agg_user_id),
            ])->all(),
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
     * @param  array<string, mixed>  $planStats
     * @return array<int, array<string, string>>
     */
    private function insights(array $kpis, array $planStats, int $renewalsDue): array
    {
        $byKey = collect($kpis)->keyBy('key');
        $insights = [];

        $mrr = $byKey['mrr'] ?? null;
        if ($mrr && $mrr['delta'] && $mrr['delta']['direction'] !== 'flat') {
            $up = $mrr['delta']['direction'] === 'up';
            $insights[] = [
                'icon' => $up ? 'trend-up' : 'trend-down',
                'tone' => $up ? 'green' : 'red',
                'title' => sprintf('Recurring revenue %s %s%%', $up ? 'up' : 'down', $mrr['delta']['pct']),
                'sub' => sprintf('Estimated MRR moved %s %s%% against the previous period.', $up ? 'up' : 'down', $mrr['delta']['pct']),
            ];
        }

        $new = (int) ($byKey['new']['value'] ?? 0);
        $cancelled = (int) ($byKey['cancelled']['value'] ?? 0);
        if ($new > 0 || $cancelled > 0) {
            $net = $new - $cancelled;
            $insights[] = [
                'icon' => $net >= 0 ? 'members' : 'trend-down',
                'tone' => $net >= 0 ? 'blue' : 'amber',
                'title' => sprintf('%s%d net memberships', $net >= 0 ? '+' : '', $net),
                'sub' => sprintf('%d joined and %d cancelled in this period.', $new, $cancelled),
            ];
        }

        $churn = $byKey['churn'] ?? null;
        if ($churn !== null) {
            $rate = (float) $churn['value'];
            $insights[] = [
                'icon' => 'retention',
                'tone' => $rate <= 2 ? 'green' : ($rate <= 5 ? 'amber' : 'red'),
                'title' => sprintf('Churn rate is %s%%', $rate),
                'sub' => sprintf('%d of the members you started the period with cancelled.', (int) ($byKey['cancelled']['value'] ?? 0)),
            ];
        }

        $topPlan = $planStats['items'][0] ?? null;
        if ($topPlan && $planStats['mrr_total'] > 0 && $topPlan['mrr_pct'] > 0) {
            $best = $planStats['items'];
            usort($best, fn ($a, $b) => $b['mrr'] <=> $a['mrr']);
            $insights[] = [
                'icon' => 'plan',
                'tone' => 'purple',
                'title' => 'Top plan by revenue',
                'sub' => sprintf('%s drives %s%% of MRR.', $best[0]['name'], $best[0]['mrr_pct']),
            ];
        }

        if ($renewalsDue > 0) {
            $insights[] = [
                'icon' => 'renewals',
                'tone' => 'teal',
                'title' => 'Renewals coming up',
                'sub' => $renewalsDue === 1
                    ? '1 membership renews in the next 30 days.'
                    : sprintf('%d memberships renew in the next 30 days.', $renewalsDue),
            ];
        }

        return array_slice($insights, 0, 4);
    }

    /**
     * Recent membership exports and this gym's scheduled membership reports.
     *
     * @return array<string, mixed>
     */
    private function activity(int $gymId): array
    {
        $exports = GymReportExport::forGym($gymId)
            ->where('report_type', 'memberships')
            ->latest()
            ->limit(4)
            ->get()
            ->map(fn (GymReportExport $export) => [
                'id' => $export->id,
                'title' => sprintf(
                    'Membership Report – %s',
                    $export->period_start && $export->period_end
                        ? $this->rangeLabel($export->period_start, $export->period_end)
                        : $export->created_at->format('M Y')
                ),
                'sub' => strtoupper((string) $export->format).' · '.$export->created_at->format('M j, Y g:i A'),
                'format' => (string) $export->format,
            ])
            ->all();

        $schedules = GymReportSchedule::forGym($gymId)
            ->where('report_type', 'memberships')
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
     * Options for the "Schedule Report" modal, memberships preselected.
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
            'default_type' => 'memberships',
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

    private function statusLabel(string $status): string
    {
        return match ($status) {
            Membership::STATUS_ACTIVE => 'Active',
            Membership::STATUS_AWAITING_RECEPTION_PAYMENT => 'Awaiting Reception Payment',
            Membership::STATUS_PENDING => 'Pending',
            Membership::STATUS_PAUSED => 'Paused',
            Membership::STATUS_CANCELLED => 'Cancelled',
            Membership::STATUS_EXPIRED => 'Expired',
            default => ucfirst(str_replace('_', ' ', $status)),
        };
    }

    private function billingPeriodLabel(string $period): string
    {
        return match ($period) {
            'weekly' => 'Weekly',
            'monthly' => 'Monthly',
            'quarterly' => 'Quarterly',
            'bi_annual' => 'Every 6 Months',
            'yearly' => 'Yearly',
            'per_session' => 'Per Session',
            'other' => 'Other',
            default => ucfirst(str_replace('_', ' ', $period)),
        };
    }

    /**
     * ISO week keys (YEARWEEK mode 3) covering the window, in order.
     *
     * @return array<int, string>
     */
    private function weekKeys(Carbon $from, Carbon $to): array
    {
        $weeks = [];
        $cursor = $from->copy()->startOfWeek();
        $end = $to->copy()->startOfWeek();

        while ($cursor->lte($end)) {
            $weeks[] = $cursor->format('o').sprintf('%02d', $cursor->isoWeek());
            $cursor->addWeek();
        }

        return $weeks;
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
