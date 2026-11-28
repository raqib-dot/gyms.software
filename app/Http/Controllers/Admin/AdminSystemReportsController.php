<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\ServerNode;
use App\Models\ServerNodeOutage;
use App\Models\User;
use App\Services\SystemHealthService;
use App\Support\CsvCell;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * System Reports dashboard (/admin/reports).
 *
 * Serves the React page shell with an embedded payload, a JSON endpoint the
 * page re-fetches on filter changes / auto-refresh, and a CSV export.
 */
class AdminSystemReportsController extends Controller
{
    use ReadsScalarQueryInput;

    private const COMPLETED_STATUSES = ['succeeded', 'completed'];

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        return view('admin.reports.index', [
            'systemReportsPayload' => $this->buildPayload($this->filtersFromRequest($request)),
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
        $filename = sprintf('system-reports-%s-to-%s.csv', $filters['from'], $filters['to']);

        return Response::streamDownload(function () use ($payload): void {
            $handle = fopen('php://output', 'w');
            if (! $handle) {
                return;
            }

            fputcsv($handle, ['Section', 'Metric', 'Value', 'Change vs previous period']);
            foreach ($payload['kpis'] as $kpi) {
                $label = empty($kpi['isCurrency']) ? $kpi['label'] : "{$kpi['label']} ({$payload['currency']})";
                fputcsv($handle, ['KPI', $label, $kpi['value'], $kpi['trendPct'] . '%']);
            }

            fputcsv($handle, []);
            fputcsv($handle, ['Top Gyms', 'Name', 'Active members', 'New members change']);
            foreach ($payload['topGyms'] as $gym) {
                fputcsv($handle, ['Top Gyms', CsvCell::safe($gym['name']), $gym['activeMembers'], $gym['trendPct'] . '%']);
            }

            fputcsv($handle, []);
            fputcsv($handle, ['Revenue', 'Category', "Amount ({$payload['currency']})", 'Share']);
            foreach ($payload['revenueOverview']['categories'] as $category) {
                fputcsv($handle, ['Revenue', $category['label'], $category['amount'], $category['pct'] . '%']);
            }
            if ($payload['otherCurrencies'] !== []) {
                fputcsv($handle, ['Revenue', 'Currencies not included', CsvCell::safe(implode(', ', $payload['otherCurrencies']))]);
            }

            fputcsv($handle, []);
            fputcsv($handle, ['Platform Overview', 'Bucket', 'Gyms', 'Users', 'Memberships', "Revenue ({$payload['currency']})"]);
            foreach ($payload['overview']['labels'] as $i => $label) {
                fputcsv($handle, [
                    'Platform Overview',
                    $label,
                    $payload['overview']['series']['gyms'][$i] ?? 0,
                    $payload['overview']['series']['users'][$i] ?? 0,
                    $payload['overview']['series']['memberships'][$i] ?? 0,
                    $payload['overview']['series']['revenue'][$i] ?? 0,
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
     * @return array{from: string, to: string, granularity: string, revenue_month: string}
     */
    private function filtersFromRequest(Request $request): array
    {
        $to = $this->parseDate($request->query('to')) ?? now();
        $from = $this->parseDate($request->query('from')) ?? $to->copy()->subDays(29);

        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        $granularity = $this->scalarInput($request, 'granularity', 'daily');
        if (! in_array($granularity, ['daily', 'weekly', 'monthly'], true)) {
            $granularity = 'daily';
        }

        $revenueMonth = $this->scalarInput($request, 'revenue_month', 'this_month');
        if (! in_array($revenueMonth, ['this_month', 'last_month'], true)) {
            $revenueMonth = 'this_month';
        }

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'granularity' => $granularity,
            'revenue_month' => $revenueMonth,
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
        $previousFrom = $from->copy()->subDays($days)->startOfDay();
        $previousTo = $from->copy()->subSecond();

        $revenueMonthStart = $this->revenueMonthStart($filters['revenue_month']);
        [$currency, $otherCurrencies] = $this->reportCurrencies($from, $to, $revenueMonthStart, $revenueMonthStart->copy()->endOfMonth());

        $daily = $this->dailySeries($from, $to, $currency);

        return [
            'filters' => $filters,
            'comparison' => [
                'from' => $previousFrom->toDateString(),
                'to' => $previousTo->toDateString(),
            ],
            'currency' => $currency,
            'otherCurrencies' => $otherCurrencies,
            'timezone' => (string) config('app.timezone', 'UTC'),
            'generatedAt' => now()->toIso8601String(),
            'kpis' => $this->kpis($from, $to, $previousFrom, $previousTo, $daily, $currency),
            'quickAccess' => $this->quickAccess(),
            'overview' => $this->overview($from, $to, $filters['granularity'], $daily),
            'topGyms' => $this->topGyms($from, $to, $previousFrom, $previousTo),
            'reportsSummary' => $this->reportsSummary($from, $to),
            'alerts' => $this->alerts(),
            'revenueOverview' => $this->revenueOverview($filters['revenue_month'], $currency),
            'systemHealth' => $this->systemHealth(),
            'urls' => [
                'data' => route('admin.reports.data'),
                'export' => route('admin.reports.export'),
            ],
        ];
    }

    private function revenueMonthStart(string $revenueMonth): Carbon
    {
        return $revenueMonth === 'last_month'
            ? now()->subMonthNoOverflow()->startOfMonth()
            : now()->startOfMonth();
    }

    /**
     * Money in different currencies is never added together. Every revenue
     * figure on the page covers the currency that took the most in the
     * selected range and the revenue month; the other currencies paid in that
     * time are returned so the page can name them.
     *
     * @return array{0: string, 1: array<int, string>}
     */
    private function reportCurrencies(Carbon $from, Carbon $to, Carbon $monthStart, Carbon $monthEnd): array
    {
        $paidAt = DB::raw('COALESCE(processed_at, payments.created_at)');
        $columns = 'currency, SUM(amount - COALESCE(refund_amount, 0)) as total';

        $inView = $this->currencyTotals(
            $this->completedPayments()
                ->where(fn ($query) => $query
                    ->whereBetween($paidAt, [$from, $to])
                    ->orWhereBetween($paidAt, [$monthStart, $monthEnd]))
                ->selectRaw($columns)
                ->groupBy('currency')
                ->pluck('total', 'currency')
        );

        if ($inView !== []) {
            $others = array_slice(array_keys($inView), 1);
            sort($others);

            return [array_key_first($inView), $others];
        }

        // Nothing paid in view: keep the platform's main currency so the
        // previous-period comparisons still read the right payments.
        $allTime = $this->currencyTotals(
            $this->completedPayments()->selectRaw($columns)->groupBy('currency')->pluck('total', 'currency')
        );

        return [array_key_first($allTime) ?? 'GBP', []];
    }

    /**
     * @param  iterable<string, mixed>  $rows
     * @return array<string, float> largest first
     */
    private function currencyTotals(iterable $rows): array
    {
        $totals = [];
        foreach ($rows as $code => $total) {
            $code = strtoupper(trim((string) $code));
            if ($code !== '') {
                $totals[$code] = ($totals[$code] ?? 0.0) + (float) $total;
            }
        }

        ksort($totals);
        arsort($totals);

        return $totals;
    }

    /**
     * One pass of per-day aggregates used by KPI sparklines and the overview chart.
     *
     * @return array{dates: array<int, string>, gymsCumulative: array<int, int>, usersCumulative: array<int, int>, membershipsCumulative: array<int, int>, revenue: array<int, float>}
     */
    private function dailySeries(Carbon $from, Carbon $to, string $currency): array
    {
        $dates = [];
        $cursor = $from->copy();
        while ($cursor->lte($to)) {
            $dates[] = $cursor->toDateString();
            $cursor->addDay();
        }

        $gymsBefore = Gym::query()->where('created_at', '<', $from)->count();
        $gymsPerDay = Gym::query()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as d, COUNT(*) as c')
            ->groupBy('d')
            ->pluck('c', 'd');

        $usersBefore = User::query()->where('created_at', '<', $from)->count();
        $usersPerDay = User::query()
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as d, COUNT(*) as c')
            ->groupBy('d')
            ->pluck('c', 'd');

        $membershipsBefore = Membership::withoutGymScope()
            ->where('status', Membership::STATUS_ACTIVE)
            ->where('created_at', '<', $from)
            ->count();
        $membershipsPerDay = Membership::withoutGymScope()
            ->where('status', Membership::STATUS_ACTIVE)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as d, COUNT(*) as c')
            ->groupBy('d')
            ->pluck('c', 'd');

        $revenuePerDay = $this->completedPayments($currency)
            ->whereBetween(DB::raw('COALESCE(processed_at, payments.created_at)'), [$from, $to])
            ->selectRaw('DATE(COALESCE(processed_at, payments.created_at)) as d, SUM(amount - COALESCE(refund_amount, 0)) as total')
            ->groupBy('d')
            ->pluck('total', 'd');

        $gymsCumulative = [];
        $usersCumulative = [];
        $membershipsCumulative = [];
        $revenue = [];
        $gymRunning = $gymsBefore;
        $userRunning = $usersBefore;
        $membershipRunning = $membershipsBefore;

        foreach ($dates as $date) {
            $gymRunning += (int) ($gymsPerDay[$date] ?? 0);
            $userRunning += (int) ($usersPerDay[$date] ?? 0);
            $membershipRunning += (int) ($membershipsPerDay[$date] ?? 0);
            $gymsCumulative[] = $gymRunning;
            $usersCumulative[] = $userRunning;
            $membershipsCumulative[] = $membershipRunning;
            $revenue[] = round((float) ($revenuePerDay[$date] ?? 0), 2);
        }

        return [
            'dates' => $dates,
            'gymsCumulative' => $gymsCumulative,
            'usersCumulative' => $usersCumulative,
            'membershipsCumulative' => $membershipsCumulative,
            'revenue' => $revenue,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function kpis(Carbon $from, Carbon $to, Carbon $previousFrom, Carbon $previousTo, array $daily, string $currency): array
    {
        $newGyms = Gym::query()->whereBetween('created_at', [$from, $to])->count();
        $newGymsPrev = Gym::query()->whereBetween('created_at', [$previousFrom, $previousTo])->count();

        $newUsers = User::query()->whereBetween('created_at', [$from, $to])->count();
        $newUsersPrev = User::query()->whereBetween('created_at', [$previousFrom, $previousTo])->count();

        $newMemberships = Membership::withoutGymScope()
            ->where('status', Membership::STATUS_ACTIVE)
            ->whereBetween('created_at', [$from, $to])
            ->count();
        $newMembershipsPrev = Membership::withoutGymScope()
            ->where('status', Membership::STATUS_ACTIVE)
            ->whereBetween('created_at', [$previousFrom, $previousTo])
            ->count();

        $revenue = array_sum($daily['revenue']);
        $revenuePrev = (float) $this->completedPayments($currency)
            ->whereBetween(DB::raw('COALESCE(processed_at, payments.created_at)'), [$previousFrom, $previousTo])
            ->sum(DB::raw('amount - COALESCE(refund_amount, 0)'));

        return [
            [
                'key' => 'totalGyms',
                'label' => 'Total Gyms',
                'value' => Gym::count(),
                'delta' => $newGyms,
                'trendPct' => $this->trendPercent($newGyms, $newGymsPrev),
                'direction' => $this->direction($newGyms, $newGymsPrev),
                'spark' => $daily['gymsCumulative'],
            ],
            [
                'key' => 'totalUsers',
                'label' => 'Total Users',
                'value' => User::count(),
                'delta' => $newUsers,
                'trendPct' => $this->trendPercent($newUsers, $newUsersPrev),
                'direction' => $this->direction($newUsers, $newUsersPrev),
                'spark' => $daily['usersCumulative'],
            ],
            [
                'key' => 'activeMemberships',
                'label' => 'Active Memberships',
                'value' => Membership::withoutGymScope()->where('status', Membership::STATUS_ACTIVE)->count(),
                'delta' => $newMemberships,
                'trendPct' => $this->trendPercent($newMemberships, $newMembershipsPrev),
                'direction' => $this->direction($newMemberships, $newMembershipsPrev),
                'spark' => $daily['membershipsCumulative'],
            ],
            [
                'key' => 'totalRevenue',
                'label' => 'Total Revenue',
                'value' => round($revenue, 2),
                'isCurrency' => true,
                'delta' => null,
                'trendPct' => $this->trendPercent($revenue, $revenuePrev),
                'direction' => $this->direction($revenue, $revenuePrev),
                'spark' => $daily['revenue'],
            ],
        ];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function quickAccess(): array
    {
        return [
            ['key' => 'gyms', 'label' => 'Gym Reports', 'description' => 'View gym statistics', 'href' => route('admin.reports.gyms')],
            ['key' => 'revenue', 'label' => 'Revenue Reports', 'description' => 'Financial analytics', 'href' => route('admin.reports.revenue')],
            ['key' => 'users', 'label' => 'User Reports', 'description' => 'User growth & activity', 'href' => route('admin.reports.users')],
            ['key' => 'servers', 'label' => 'Server Reports', 'description' => 'Infrastructure health', 'href' => route('admin.servers.index')],
            ['key' => 'errors', 'label' => 'Error Reports', 'description' => 'System errors & logs', 'href' => route('admin.reports.errors')],
            ['key' => 'activity', 'label' => 'Activity Logs', 'description' => 'Recent platform activity', 'href' => url('/admin/activity')],
        ];
    }

    /**
     * @return array{labels: array<int, string>, series: array<string, array<int, float|int>>}
     */
    private function overview(Carbon $from, Carbon $to, string $granularity, array $daily): array
    {
        $bucketOf = function (string $date) use ($granularity): string {
            $day = Carbon::parse($date);

            return match ($granularity) {
                'weekly' => $day->copy()->startOfWeek()->toDateString(),
                'monthly' => $day->copy()->startOfMonth()->toDateString(),
                default => $date,
            };
        };

        $labels = [];
        $gyms = [];
        $users = [];
        $memberships = [];
        $revenue = [];
        $currentBucket = null;

        foreach ($daily['dates'] as $i => $date) {
            $bucket = $bucketOf($date);
            if ($bucket !== $currentBucket) {
                $currentBucket = $bucket;
                $labels[] = $granularity === 'monthly'
                    ? Carbon::parse($bucket)->format('M Y')
                    : Carbon::parse($bucket)->format('M j');
                $gyms[] = 0;
                $users[] = 0;
                $memberships[] = 0;
                $revenue[] = 0.0;
            }

            $last = count($labels) - 1;
            // Counts are cumulative totals, so the bucket keeps the latest day's value.
            $gyms[$last] = $daily['gymsCumulative'][$i];
            $users[$last] = $daily['usersCumulative'][$i];
            $memberships[$last] = $daily['membershipsCumulative'][$i];
            $revenue[$last] = round($revenue[$last] + $daily['revenue'][$i], 2);
        }

        return [
            'labels' => $labels,
            'series' => [
                'gyms' => $gyms,
                'users' => $users,
                'memberships' => $memberships,
                'revenue' => $revenue,
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function topGyms(Carbon $from, Carbon $to, Carbon $previousFrom, Carbon $previousTo): array
    {
        $gyms = Gym::query()
            ->withCount(['memberships as active_members' => fn ($query) => $query->where('status', Membership::STATUS_ACTIVE)])
            ->orderByDesc('active_members')
            ->limit(5)
            ->get();

        $gymIds = $gyms->pluck('id')->all();
        if ($gymIds === []) {
            return [];
        }

        $newMembers = User::query()
            ->where('role', User::ROLE_MEMBER)
            ->whereIn('gym_id', $gymIds)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('gym_id, COUNT(*) as c')
            ->groupBy('gym_id')
            ->pluck('c', 'gym_id');
        $newMembersPrev = User::query()
            ->where('role', User::ROLE_MEMBER)
            ->whereIn('gym_id', $gymIds)
            ->whereBetween('created_at', [$previousFrom, $previousTo])
            ->selectRaw('gym_id, COUNT(*) as c')
            ->groupBy('gym_id')
            ->pluck('c', 'gym_id');

        return $gyms->map(function (Gym $gym) use ($newMembers, $newMembersPrev): array {
            $current = (int) ($newMembers[$gym->id] ?? 0);
            $previous = (int) ($newMembersPrev[$gym->id] ?? 0);

            return [
                'id' => (int) $gym->id,
                'name' => (string) $gym->name,
                'location' => trim(implode(', ', array_filter([$gym->city, $gym->country]))) ?: 'No location set',
                'initials' => $this->initials((string) $gym->name),
                'activeMembers' => (int) $gym->active_members,
                'trendPct' => $this->trendPercent($current, $previous),
                'direction' => $this->direction($current, $previous),
                'href' => route('admin.gyms.show', $gym),
            ];
        })->values()->all();
    }

    /**
     * Audit-log events in the period, grouped into the six report areas.
     *
     * @return array{total: int, items: array<int, array<string, mixed>>}
     */
    private function reportsSummary(Carbon $from, Carbon $to): array
    {
        $counts = [
            'gyms' => 0,
            'revenue' => 0,
            'users' => 0,
            'servers' => 0,
            'errors' => 0,
            'activity' => 0,
        ];

        try {
            if (Schema::hasTable('audit_logs')) {
                $rows = AuditLog::withoutGymScope()
                    ->whereBetween('created_at', [$from, $to])
                    ->selectRaw('auditable_type, event, COUNT(*) as c')
                    ->groupBy('auditable_type', 'event')
                    ->get();

                foreach ($rows as $row) {
                    $type = class_basename((string) $row->auditable_type);
                    $event = (string) $row->event;
                    $count = (int) $row->c;

                    if (str_contains($event, 'fail') || str_contains($event, 'error') || str_contains($event, 'lockdown')) {
                        $counts['errors'] += $count;
                    } elseif (in_array($type, ['Gym', 'Membership', 'MembershipPlan', 'GymClass', 'GymPackage'], true)) {
                        $counts['gyms'] += $count;
                    } elseif (in_array($type, ['Payment', 'Transaction', 'ShopOrder'], true) || $event === AuditLog::EVENT_PAYMENT) {
                        $counts['revenue'] += $count;
                    } elseif ($type === 'User' || in_array($event, [AuditLog::EVENT_LOGIN, AuditLog::EVENT_LOGOUT], true)) {
                        $counts['users'] += $count;
                    } elseif (str_starts_with($event, 'system.') || str_starts_with($type, 'ServerNode')) {
                        $counts['servers'] += $count;
                    } else {
                        $counts['activity'] += $count;
                    }
                }
            }
        } catch (\Throwable) {
            // Leave counts at zero — the card renders an empty state.
        }

        $labels = [
            'gyms' => 'Gym Reports',
            'revenue' => 'Revenue Reports',
            'users' => 'User Reports',
            'servers' => 'Server Reports',
            'errors' => 'Error Reports',
            'activity' => 'Activity Logs',
        ];
        $total = array_sum($counts);

        $items = [];
        foreach ($counts as $key => $count) {
            $items[] = [
                'key' => $key,
                'label' => $labels[$key],
                'count' => $count,
                'pct' => $total > 0 ? round(($count / $total) * 100) : 0,
            ];
        }

        return ['total' => $total, 'items' => $items];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function alerts(): array
    {
        $alerts = collect();

        try {
            if (Schema::hasTable('server_node_outages')) {
                ServerNodeOutage::query()
                    ->with('serverNode:id,name')
                    ->latest('started_at')
                    ->limit(3)
                    ->get()
                    ->each(function (ServerNodeOutage $outage) use ($alerts): void {
                        $node = $outage->serverNode?->name ?? 'Unknown node';
                        $alerts->push($outage->active ? [
                            'id' => "outage-{$outage->id}",
                            'severity' => 'error',
                            'title' => "Node unreachable: {$node}",
                            'time' => $outage->started_at?->toIso8601String(),
                            'href' => route('admin.servers.index'),
                        ] : [
                            'id' => "outage-{$outage->id}",
                            'severity' => 'success',
                            'title' => "Node back online: {$node}",
                            'time' => ($outage->resolved_at ?? $outage->started_at)?->toIso8601String(),
                            'href' => route('admin.servers.index'),
                        ]);
                    });
            }

            ServerNode::query()
                ->whereIn('health_status', ['degraded', 'draining', 'unreachable', 'down'])
                ->limit(3)
                ->get(['id', 'name', 'health_status', 'updated_at'])
                ->each(function (ServerNode $node) use ($alerts): void {
                    $alerts->push([
                        'id' => "node-{$node->id}",
                        'severity' => 'warning',
                        'title' => "Node {$node->health_status}: {$node->name}",
                        'time' => $node->updated_at?->toIso8601String(),
                        'href' => route('admin.servers.index'),
                    ]);
                });

            Payment::withoutGymScope()
                ->where('status', 'failed')
                ->where('created_at', '>=', now()->subDays(7))
                ->with('gym:id,name')
                ->latest()
                ->limit(2)
                ->get()
                ->each(function (Payment $payment) use ($alerts): void {
                    $gym = $payment->gym?->name ?? 'a gym';
                    $amount = number_format((float) $payment->amount, 2);
                    $alerts->push([
                        'id' => "payment-{$payment->id}",
                        'severity' => 'error',
                        'title' => "Payment failed: {$payment->currency} {$amount} from {$gym}",
                        'time' => $payment->created_at?->toIso8601String(),
                        'href' => route('admin.billing.payments'),
                    ]);
                });

            if (Schema::hasTable('failed_jobs')) {
                $failedJobs = DB::table('failed_jobs')->where('failed_at', '>=', now()->subDays(7));
                $failedCount = (clone $failedJobs)->count();
                if ($failedCount > 0) {
                    $latest = (clone $failedJobs)->latest('failed_at')->value('failed_at');
                    $alerts->push([
                        'id' => 'failed-jobs',
                        'severity' => 'warning',
                        'title' => $failedCount === 1 ? '1 queued job failed this week' : "{$failedCount} queued jobs failed this week",
                        'time' => $latest ? Carbon::parse($latest)->toIso8601String() : null,
                        'href' => route('admin.settings.index'),
                    ]);
                }
            }

            Gym::query()
                ->where('created_at', '>=', now()->subDays(7))
                ->latest()
                ->limit(2)
                ->get(['id', 'name', 'created_at'])
                ->each(function (Gym $gym) use ($alerts): void {
                    $alerts->push([
                        'id' => "gym-{$gym->id}",
                        'severity' => 'info',
                        'title' => "New gym registered: {$gym->name}",
                        'time' => $gym->created_at?->toIso8601String(),
                        'href' => route('admin.gyms.show', $gym),
                    ]);
                });

            if (Schema::hasTable('audit_logs')) {
                AuditLog::withoutGymScope()
                    ->where('event', 'like', 'system.%')
                    ->latest('created_at')
                    ->limit(2)
                    ->get()
                    ->each(function (AuditLog $log) use ($alerts): void {
                        $meta = AdminSystemSettingsController::SYSTEM_EVENTS[$log->event] ?? null;
                        $alerts->push([
                            'id' => "event-{$log->id}",
                            'severity' => match ($meta['tone'] ?? 'blue') {
                                'green' => 'success',
                                'amber' => 'warning',
                                'red' => 'error',
                                default => 'info',
                            },
                            'title' => $meta['title'] ?? ucfirst(str_replace(['system.', '_'], ['', ' '], (string) $log->event)),
                            'time' => $log->created_at?->toIso8601String(),
                            'href' => route('admin.settings.index'),
                        ]);
                    });
            }
        } catch (\Throwable) {
            // Alerts are best-effort; an empty list renders an empty state.
        }

        return $alerts
            ->filter(fn (array $alert): bool => $alert['time'] !== null)
            ->sortByDesc('time')
            ->take(5)
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function revenueOverview(string $revenueMonth, string $currency): array
    {
        $start = $this->revenueMonthStart($revenueMonth);
        $end = $start->copy()->endOfMonth();
        $previousStart = $start->copy()->subMonthNoOverflow()->startOfMonth();
        $previousEnd = $previousStart->copy()->endOfMonth();

        $net = 'amount - COALESCE(refund_amount, 0)';
        $row = $this->completedPayments($currency)
            ->whereBetween(DB::raw('COALESCE(processed_at, payments.created_at)'), [$start, $end])
            ->selectRaw("
                SUM({$net}) as total,
                SUM(CASE WHEN is_recurring = 1 THEN {$net} ELSE 0 END) as subscriptions,
                SUM(CASE WHEN is_recurring = 0 AND membership_id IS NOT NULL THEN {$net} ELSE 0 END) as one_time,
                SUM(CASE WHEN membership_id IS NULL AND transaction_id IS NOT NULL THEN {$net} ELSE 0 END) as addons
            ")
            ->first();

        $total = round((float) ($row->total ?? 0), 2);
        $subscriptions = round((float) ($row->subscriptions ?? 0), 2);
        $oneTime = round((float) ($row->one_time ?? 0), 2);
        $addons = round((float) ($row->addons ?? 0), 2);
        $other = round(max(0, $total - $subscriptions - $oneTime - $addons), 2);

        $previousTotal = (float) $this->completedPayments($currency)
            ->whereBetween(DB::raw('COALESCE(processed_at, payments.created_at)'), [$previousStart, $previousEnd])
            ->sum(DB::raw($net));

        $dailyRows = $this->completedPayments($currency)
            ->whereBetween(DB::raw('COALESCE(processed_at, payments.created_at)'), [$start, $end])
            ->selectRaw("DATE(COALESCE(processed_at, payments.created_at)) as d, SUM({$net}) as total")
            ->groupBy('d')
            ->pluck('total', 'd');

        $daily = [];
        $cursor = $start->copy();
        while ($cursor->lte($end) && $cursor->lte(now())) {
            $daily[] = [
                'date' => $cursor->toDateString(),
                'label' => $cursor->format('M j'),
                'amount' => round((float) ($dailyRows[$cursor->toDateString()] ?? 0), 2),
            ];
            $cursor->addDay();
        }

        $pct = fn (float $amount): float => $total > 0 ? round(($amount / $total) * 100) : 0;

        return [
            'month' => $revenueMonth,
            'label' => $revenueMonth === 'last_month' ? 'Last Month' : 'This Month',
            'total' => $total,
            'trendPct' => $this->trendPercent($total, $previousTotal),
            'direction' => $this->direction($total, $previousTotal),
            'categories' => [
                ['key' => 'subscriptions', 'label' => 'Subscriptions', 'amount' => $subscriptions, 'pct' => $pct($subscriptions)],
                ['key' => 'one_time', 'label' => 'One-time Payments', 'amount' => $oneTime, 'pct' => $pct($oneTime)],
                ['key' => 'addons', 'label' => 'Shop & Add-ons', 'amount' => $addons, 'pct' => $pct($addons)],
                ['key' => 'other', 'label' => 'Other', 'amount' => $other, 'pct' => $pct($other)],
            ],
            'daily' => $daily,
            'href' => route('admin.reports.revenue'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function systemHealth(): array
    {
        $health = app(SystemHealthService::class);
        $items = [];

        $nodeTotal = ServerNode::count();
        $nodeIssues = ServerNode::query()
            ->whereIn('health_status', ['degraded', 'draining', 'unreachable', 'down'])
            ->count();
        $items[] = [
            'label' => 'Server Nodes',
            'status' => $nodeIssues > 0 ? 'issue' : 'operational',
            'message' => $nodeIssues > 0
                ? "{$nodeIssues} of {$nodeTotal} nodes need attention"
                : ($nodeTotal > 0 ? "All {$nodeTotal} nodes healthy" : 'No nodes registered'),
        ];

        foreach ([
            'Database' => 'checkDatabase',
            'Cache' => 'checkCache',
            'Queue' => 'checkQueue',
            'File Storage' => 'checkStorage',
        ] as $label => $method) {
            try {
                $check = $health->{$method}();
            } catch (\Throwable $e) {
                $check = ['status' => 'failed', 'message' => $e->getMessage()];
            }

            $items[] = [
                'label' => $label,
                'status' => ($check['status'] ?? 'failed') === 'healthy' ? 'operational' : 'issue',
                'message' => (string) ($check['message'] ?? ''),
            ];
        }

        $issues = count(array_filter($items, fn (array $item): bool => $item['status'] !== 'operational'));

        return [
            'overall' => $issues === 0 ? 'operational' : 'issues',
            'issueCount' => $issues,
            'items' => $items,
            'href' => route('admin.settings.index'),
        ];
    }

    private function completedPayments(?string $currency = null)
    {
        return Payment::withoutGymScope()
            ->whereIn('status', self::COMPLETED_STATUSES)
            ->when($currency !== null, fn ($query) => $query->where('payments.currency', $currency));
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

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = $parts[0] ?? 'G';
        $second = $parts[1] ?? '';

        return strtoupper(substr($first, 0, 1) . substr($second, 0, 1));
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
