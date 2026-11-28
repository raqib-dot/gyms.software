<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Models\Payment;
use App\Support\CsvCell;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Revenue Reports (/admin/reports/revenue).
 *
 * Serves the React page shell with an embedded payload, a JSON endpoint the
 * page re-fetches on filter changes, and a CSV export. All figures come from
 * completed payments (net of refunds) across every gym.
 */
class AdminRevenueReportsController extends Controller
{
    use ReadsScalarQueryInput;

    private const COMPLETED_STATUSES = ['succeeded', 'completed'];

    /** Net revenue expression: refunds are subtracted from the captured amount. */
    private const NET = 'payments.amount - COALESCE(payments.refund_amount, 0)';

    /** Effective payment date: when it was processed, falling back to creation. */
    private const PAID_AT = 'COALESCE(payments.processed_at, payments.created_at)';

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        return view('admin.reports.revenue', [
            'revenueReportsPayload' => $this->buildPayload($this->filtersFromRequest($request)),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json($this->buildPayload($this->filtersFromRequest($request)));
    }

    public function export(Request $request): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $filters = $this->filtersFromRequest($request);
        $payload = $this->buildPayload($filters);
        $filename = sprintf('revenue-reports-%s-to-%s.csv', $filters['from'], $filters['to']);

        return Response::streamDownload(function () use ($payload): void {
            $handle = fopen('php://output', 'w');
            if (! $handle) {
                return;
            }

            fputcsv($handle, ['Section', 'Metric', 'Value', 'Change vs comparison']);
            foreach ($payload['kpis'] as $kpi) {
                fputcsv($handle, ['KPI', $kpi['label'], $kpi['value'], ($kpi['trendPct'] ?? '') !== null ? ($kpi['trendPct'] . '%') : '']);
            }

            fputcsv($handle, []);
            fputcsv($handle, ['Trend', 'Bucket', 'Revenue']);
            foreach ($payload['trend']['points'] as $point) {
                fputcsv($handle, ['Trend', $point['date'], $point['amount']]);
            }

            fputcsv($handle, []);
            fputcsv($handle, ['Breakdown', 'Source', 'Amount', 'Share']);
            foreach ($payload['breakdown']['categories'] as $category) {
                fputcsv($handle, ['Breakdown', $category['label'], $category['amount'], $category['pct'] . '%']);
            }

            fputcsv($handle, []);
            fputcsv($handle, ['Revenue by Gym', 'Gym', 'Total revenue', 'Transactions', 'Avg per day', 'Growth']);
            foreach ($payload['gyms'] as $gym) {
                fputcsv($handle, [
                    'Revenue by Gym',
                    CsvCell::safe($gym['name']),
                    $gym['revenue'],
                    $gym['transactions'],
                    $gym['avgPerDay'],
                    $gym['trendPct'] !== null ? $gym['trendPct'] . '%' : '',
                ]);
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    protected function authorizeAdmin(Request $request): void
    {
        if (! $request->user()->isSoftwareAdmin()) {
            abort(403, 'Unauthorized access.');
        }
    }

    /**
     * @return array{from: string, to: string, compare: string, group: string, currency: string}
     */
    private function filtersFromRequest(Request $request): array
    {
        $to = $this->parseDate($request->query('to')) ?? now();
        $from = $this->parseDate($request->query('from')) ?? $to->copy()->startOfMonth();

        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        $compare = $this->scalarInput($request, 'compare', 'previous_period');
        if (! in_array($compare, ['previous_period', 'previous_year', 'none'], true)) {
            $compare = 'previous_period';
        }

        $group = $this->scalarInput($request, 'group', 'day');
        if (! in_array($group, ['day', 'week', 'month'], true)) {
            $group = 'day';
        }

        $currency = strtoupper($this->scalarInput($request, 'currency', 'GBP'));
        if (! in_array($currency, $this->availableCurrencies(), true)) {
            $currency = $this->availableCurrencies()[0];
        }

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'compare' => $compare,
            'group' => $group,
            'currency' => $currency,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(array $filters): array
    {
        $from = Carbon::parse($filters['from'])->startOfDay();
        $to = Carbon::parse($filters['to'])->endOfDay();
        $days = max(1, (int) $from->diffInDays($to) + 1);

        [$previousFrom, $previousTo] = $this->comparisonWindow($from, $to, $days, $filters['compare']);
        $hasComparison = $previousFrom !== null;

        $currency = $filters['currency'];

        $totals = $this->totals($from, $to, $currency);
        $previousTotals = $hasComparison ? $this->totals($previousFrom, $previousTo, $currency) : null;

        $peak = $this->peakDay($from, $to, $currency);
        $previousPeak = $hasComparison ? $this->peakDay($previousFrom, $previousTo, $currency) : null;

        $gyms = $this->gyms($from, $to, $previousFrom, $previousTo, $currency, $days);

        return [
            'filters' => $filters,
            'comparison' => $hasComparison
                ? ['from' => $previousFrom->toDateString(), 'to' => $previousTo->toDateString()]
                : null,
            'currency' => $currency,
            'currencies' => $this->availableCurrencies(),
            'timezone' => (string) config('app.timezone', 'UTC'),
            'generatedAt' => now()->toIso8601String(),
            'days' => $days,
            'kpis' => $this->kpis($totals, $previousTotals, $peak, $previousPeak, $days),
            'trend' => $this->trend($from, $to, $filters['group'], $currency),
            'gyms' => $gyms,
            'breakdown' => $this->breakdown($from, $to, $currency),
            'recentActivity' => $this->recentActivity($currency),
            'urls' => [
                'data' => route('admin.reports.revenue.data'),
                'export' => route('admin.reports.revenue.export'),
                'reports' => route('admin.reports.index'),
                'gymBase' => url('/admin/gyms'),
            ],
        ];
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function comparisonWindow(Carbon $from, Carbon $to, int $days, string $compare): array
    {
        return match ($compare) {
            'previous_year' => [$from->copy()->subYear(), $to->copy()->subYear()],
            'none' => [null, null],
            default => [$from->copy()->subDays($days), $from->copy()->subSecond()],
        };
    }

    private function completedPayments(string $currency)
    {
        return Payment::withoutGymScope()
            ->whereIn('payments.status', self::COMPLETED_STATUSES)
            ->where('payments.currency', $currency);
    }

    private function inRange($query, Carbon $from, Carbon $to)
    {
        return $query->whereBetween(DB::raw(self::PAID_AT), [$from, $to]);
    }

    /**
     * @return array{revenue: float, transactions: int, gyms: int}
     */
    private function totals(Carbon $from, Carbon $to, string $currency): array
    {
        $row = $this->inRange($this->completedPayments($currency), $from, $to)
            ->selectRaw('SUM(' . self::NET . ') as revenue, COUNT(*) as transactions, COUNT(DISTINCT gym_id) as gyms')
            ->first();

        return [
            'revenue' => round((float) ($row->revenue ?? 0), 2),
            'transactions' => (int) ($row->transactions ?? 0),
            'gyms' => (int) ($row->gyms ?? 0),
        ];
    }

    /**
     * @return array{amount: float, date: ?string}
     */
    private function peakDay(Carbon $from, Carbon $to, string $currency): array
    {
        $row = $this->inRange($this->completedPayments($currency), $from, $to)
            ->selectRaw('DATE(' . self::PAID_AT . ') as d, SUM(' . self::NET . ') as total')
            ->groupBy('d')
            ->orderByDesc('total')
            ->first();

        return [
            'amount' => round((float) ($row->total ?? 0), 2),
            'date' => $row->d ?? null,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function kpis(array $totals, ?array $previousTotals, array $peak, ?array $previousPeak, int $days): array
    {
        $avgPerDay = round($totals['revenue'] / $days, 2);
        $previousAvg = $previousTotals ? $previousTotals['revenue'] / max(1, $days) : null;

        $trend = function (float|int $current, float|int|null $previous): array {
            if ($previous === null) {
                return ['trendPct' => null, 'direction' => 'flat'];
            }

            return [
                'trendPct' => $this->trendPercent($current, $previous),
                'direction' => $this->direction($current, $previous),
            ];
        };

        return [
            array_merge([
                'key' => 'totalRevenue',
                'label' => 'Total Revenue',
                'value' => $totals['revenue'],
                'isCurrency' => true,
            ], $trend($totals['revenue'], $previousTotals['revenue'] ?? null)),
            array_merge([
                'key' => 'gymsWithRevenue',
                'label' => 'Gyms With Revenue',
                'value' => $totals['gyms'],
                'isCurrency' => false,
            ], $trend($totals['gyms'], $previousTotals['gyms'] ?? null)),
            array_merge([
                'key' => 'avgPerDay',
                'label' => 'Avg Revenue Per Day',
                'value' => $avgPerDay,
                'isCurrency' => true,
            ], $trend($avgPerDay, $previousAvg)),
            array_merge([
                'key' => 'peakDay',
                'label' => 'Peak Day',
                'value' => $peak['amount'],
                'isCurrency' => true,
                'note' => $peak['date'],
            ], $trend($peak['amount'], $previousPeak['amount'] ?? null)),
            array_merge([
                'key' => 'transactions',
                'label' => 'Transactions',
                'value' => $totals['transactions'],
                'isCurrency' => false,
            ], $trend($totals['transactions'], $previousTotals['transactions'] ?? null)),
        ];
    }

    /**
     * Revenue series over the range, grouped by day, ISO week or month.
     * Empty buckets are filled with zero so the chart shows the whole range.
     *
     * @return array{group: string, points: array<int, array{date: string, label: string, amount: float}>}
     */
    private function trend(Carbon $from, Carbon $to, string $group, string $currency): array
    {
        $bucket = match ($group) {
            'week' => 'DATE_SUB(DATE(' . self::PAID_AT . '), INTERVAL WEEKDAY(' . self::PAID_AT . ') DAY)',
            'month' => 'DATE_FORMAT(' . self::PAID_AT . ", '%Y-%m-01')",
            default => 'DATE(' . self::PAID_AT . ')',
        };

        $rows = $this->inRange($this->completedPayments($currency), $from, $to)
            ->selectRaw($bucket . ' as bucket, SUM(' . self::NET . ') as total')
            ->groupBy('bucket')
            ->pluck('total', 'bucket');

        $points = [];
        $cursor = match ($group) {
            'week' => $from->copy()->startOfWeek(),
            'month' => $from->copy()->startOfMonth(),
            default => $from->copy(),
        };

        while ($cursor->lte($to)) {
            $key = $cursor->toDateString();
            $points[] = [
                'date' => $key,
                'label' => match ($group) {
                    'week' => 'W/C ' . $cursor->format('j M'),
                    'month' => $cursor->format('M Y'),
                    default => $cursor->format('d M'),
                },
                'amount' => round((float) ($rows[$key] ?? 0), 2),
            ];
            $cursor = match ($group) {
                'week' => $cursor->addWeek(),
                'month' => $cursor->addMonthNoOverflow(),
                default => $cursor->addDay(),
            };
        }

        return ['group' => $group, 'points' => $points];
    }

    /**
     * Every gym with revenue in the period, sorted by revenue.
     *
     * @return array<int, array<string, mixed>>
     */
    private function gyms(Carbon $from, Carbon $to, ?Carbon $previousFrom, ?Carbon $previousTo, string $currency, int $days): array
    {
        $rows = $this->inRange($this->completedPayments($currency), $from, $to)
            ->join('gyms', 'gyms.id', '=', 'payments.gym_id')
            ->selectRaw('payments.gym_id, gyms.name, SUM(' . self::NET . ') as revenue, COUNT(*) as transactions')
            ->groupBy('payments.gym_id', 'gyms.name')
            ->orderByDesc('revenue')
            ->get();

        $previous = collect();
        if ($previousFrom !== null && $previousTo !== null) {
            $previous = $this->inRange($this->completedPayments($currency), $previousFrom, $previousTo)
                ->selectRaw('gym_id, SUM(' . self::NET . ') as revenue')
                ->groupBy('gym_id')
                ->pluck('revenue', 'gym_id');
        }

        return $rows->map(function ($row) use ($previous, $previousFrom, $days): array {
            $revenue = round((float) $row->revenue, 2);
            $previousRevenue = $previousFrom !== null ? (float) ($previous[$row->gym_id] ?? 0) : null;

            return [
                'id' => (int) $row->gym_id,
                'name' => (string) $row->name,
                'revenue' => $revenue,
                'transactions' => (int) $row->transactions,
                'avgPerDay' => round($revenue / $days, 2),
                'trendPct' => $previousRevenue !== null ? $this->trendPercent($revenue, $previousRevenue) : null,
                'direction' => $previousRevenue !== null ? $this->direction($revenue, $previousRevenue) : 'flat',
            ];
        })->values()->all();
    }

    /**
     * Revenue by source. Membership-linked payments count as memberships; POS
     * payments are classified by the transaction's largest item type.
     *
     * @return array{total: float, categories: array<int, array<string, mixed>>}
     */
    private function breakdown(Carbon $from, Carbon $to, string $currency): array
    {
        $dominantItemType = '(SELECT ti.item_type FROM transaction_items ti'
            . ' WHERE ti.transaction_id = payments.transaction_id'
            . ' GROUP BY ti.item_type ORDER BY SUM(ti.line_total) DESC, ti.item_type ASC LIMIT 1)';

        $category = 'CASE'
            . ' WHEN payments.membership_id IS NOT NULL THEN \'membership\''
            . ' WHEN payments.transaction_id IS NOT NULL THEN COALESCE(' . $dominantItemType . ', \'custom\')'
            . ' ELSE \'other\' END';

        $rows = $this->inRange($this->completedPayments($currency), $from, $to)
            ->selectRaw($category . ' as category, SUM(' . self::NET . ') as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $sums = [
            'membership' => (float) ($rows['membership'] ?? 0) + (float) ($rows['memberships'] ?? 0),
            'product' => (float) ($rows['product'] ?? 0),
            'class' => (float) ($rows['class'] ?? 0),
            'custom' => (float) ($rows['custom'] ?? 0),
        ];
        $known = array_sum($sums);
        $total = round((float) $rows->sum(), 2);
        $other = round(max(0, $total - $known), 2);

        $pct = fn (float $amount): float => $total > 0 ? round(($amount / $total) * 100, 1) : 0.0;

        $categories = [
            ['key' => 'memberships', 'label' => 'Memberships', 'amount' => round($sums['membership'], 2)],
            ['key' => 'products', 'label' => 'Products', 'amount' => round($sums['product'], 2)],
            ['key' => 'classes', 'label' => 'Classes', 'amount' => round($sums['class'], 2)],
            ['key' => 'custom', 'label' => 'Custom Sales', 'amount' => round($sums['custom'], 2)],
            ['key' => 'other', 'label' => 'Other', 'amount' => $other],
        ];

        foreach ($categories as $i => $categoryRow) {
            $categories[$i]['pct'] = $pct($categoryRow['amount']);
        }

        return ['total' => $total, 'categories' => $categories];
    }

    /**
     * Latest completed payments across all gyms.
     *
     * @return array<int, array<string, mixed>>
     */
    private function recentActivity(string $currency): array
    {
        $payments = $this->completedPayments($currency)
            ->with([
                'gym:id,name',
                'membership:id,membership_plan_id',
                'membership.membershipPlan:id,name',
                'transaction:id,type',
                'transaction.items:id,transaction_id,name,item_type,line_total',
            ])
            ->orderByDesc(DB::raw(self::PAID_AT))
            ->limit(25)
            ->get();

        return $payments->map(function (Payment $payment): array {
            [$description, $type] = $this->describePayment($payment);

            return [
                'id' => (int) $payment->id,
                'gym' => (string) ($payment->gym->name ?? 'Unknown gym'),
                'description' => $description,
                'type' => $type,
                'amount' => round((float) $payment->amount - (float) ($payment->refund_amount ?? 0), 2),
                'time' => optional($payment->processed_at ?? $payment->created_at)->toIso8601String(),
            ];
        })->values()->all();
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function describePayment(Payment $payment): array
    {
        if ($payment->membership_id !== null) {
            $plan = $payment->membership?->membershipPlan?->name;
            $label = 'Membership Payment' . ($plan ? ' – ' . $plan : '');

            return [$label, 'membership'];
        }

        if ($payment->transaction_id !== null) {
            $items = $payment->transaction?->items ?? collect();
            $top = $items->sortByDesc('line_total')->first();
            $prefix = match ($top->item_type ?? null) {
                'membership' => 'Membership Payment',
                'class' => 'Class Booking',
                default => 'Shop Sale',
            };
            $label = $prefix . ($top?->name ? ' – ' . $top->name : '');
            if ($items->count() > 1) {
                $label .= ' +' . ($items->count() - 1) . ' more';
            }

            return [$label, 'shop'];
        }

        return [$payment->payment_method_display . ' Payment', 'other'];
    }

    /**
     * @return array<int, string>
     */
    private function availableCurrencies(): array
    {
        static $currencies = null;

        if ($currencies === null) {
            $currencies = Payment::withoutGymScope()
                ->whereNotNull('currency')
                ->distinct()
                ->orderBy('currency')
                ->pluck('currency')
                ->map(fn ($code) => strtoupper((string) $code))
                ->unique()
                ->values()
                ->all();

            if (! in_array('GBP', $currencies, true)) {
                array_unshift($currencies, 'GBP');
            }
        }

        return $currencies;
    }

    private function trendPercent(float|int $current, float|int $previous): float
    {
        if ((float) $previous === 0.0) {
            return (float) $current > 0 ? 100.0 : 0.0;
        }

        return round((((float) $current - (float) $previous) / abs((float) $previous)) * 100, 1);
    }

    private function direction(float|int $current, float|int $previous): string
    {
        if ((float) $current === (float) $previous) {
            return 'flat';
        }

        return (float) $current > (float) $previous ? 'up' : 'down';
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
