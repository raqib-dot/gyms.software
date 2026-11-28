<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Internal\ClusterController as InternalClusterController;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\ServerNodeOutage;
use App\Services\StripeBillingConfigService;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Server Reports (/admin/reports/servers).
 *
 * Serves the React page shell with an embedded payload and a JSON endpoint the
 * page polls. All figures come from the server_nodes registry: heartbeat stats,
 * the rolling metric-sample history, recorded outages, and a live reachability
 * ping per node.
 */
class AdminServerReportsController extends Controller
{
    private const PING_TIMEOUT_SECONDS = 2;
    private const PING_CACHE_SECONDS = 30;

    /** Alert thresholds. */
    private const CPU_WARN = 75.0;
    private const CPU_CRITICAL = 90.0;
    private const RAM_WARN = 80.0;
    private const RAM_CRITICAL = 92.0;
    private const DISK_FREE_WARN_GB = 5.0;
    private const DISK_FREE_CRITICAL_GB = 2.0;

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        return view('admin.reports.servers', [
            'serverReportsPayload' => $this->buildPayload(),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json($this->buildPayload());
    }

    public function export(Request $request): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $payload = $this->buildPayload();
        $filename = sprintf('server-reports-%s.csv', now()->format('Y-m-d-Hi'));

        return Response::streamDownload(function () use ($payload): void {
            $handle = fopen('php://output', 'w');
            if (! $handle) {
                return;
            }

            fputcsv($handle, ['Node', 'State', 'Region', 'CPU %', 'RAM %', 'Disk free (GB)', 'Tenants', 'DB connections', 'Uptime 24h %', 'Response (ms)', 'Last heartbeat', 'PHP', 'MySQL', 'Laravel']);
            foreach ($payload['nodes'] as $node) {
                fputcsv($handle, [
                    $node['name'],
                    $node['state'],
                    $node['region'] ?? '',
                    $node['cpuPct'] ?? '',
                    $node['ramPct'] ?? '',
                    $node['diskFreeGb'] ?? '',
                    $node['tenants'],
                    $node['connections'] ?? '',
                    $node['uptimePct24h'] ?? '',
                    $node['responseMs'] ?? '',
                    $node['lastHeartbeatAt'] ?? '',
                    $node['phpVersion'] ?? '',
                    $node['mysqlVersion'] ?? '',
                    $node['laravelVersion'] ?? '',
                ]);
            }

            fputcsv($handle, []);
            fputcsv($handle, ['Alert node', 'Severity', 'Alert', 'Detail']);
            foreach ($payload['alerts'] as $alert) {
                fputcsv($handle, [$alert['node'], $alert['severity'], $alert['title'], $alert['detail']]);
            }

            fputcsv($handle, []);
            fputcsv($handle, ['Incident node', 'Started', 'Resolved', 'Status']);
            foreach ($payload['incidents'] as $incident) {
                fputcsv($handle, [
                    $incident['node'],
                    $incident['startedAt'],
                    $incident['resolvedAt'] ?? '',
                    $incident['active'] ? 'open' : 'resolved',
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
     * @return array<string, mixed>
     */
    private function buildPayload(): array
    {
        $heartbeatInterval = max(30, (int) config('cluster.heartbeat_interval', 60));
        $staleAfter = max($heartbeatInterval, (int) config('cluster.heartbeat_stale_after', 135));

        $this->refreshAdminNodeStats();

        $query = ServerNode::query()
            ->withCount('gyms')
            ->orderByDesc('is_admin_node')
            ->orderBy('name');

        $hasOutagesTable = Schema::hasTable('server_node_outages');
        if ($hasOutagesTable) {
            $query->with([
                'outages' => fn ($outages) => $outages
                    ->where(fn ($q) => $q->where('active', true)->orWhere('started_at', '>=', now()->subDays(7)))
                    ->orderByDesc('started_at'),
            ]);
        }

        $nodes = $query->get();
        $adminLocalGymCount = Gym::query()->whereNull('server_node_id')->whereNull('deleted_at')->count();
        $pings = $this->pingNodes($nodes);

        $nodeRows = $nodes->map(
            fn (ServerNode $node): array => $this->nodeRow($node, $heartbeatInterval, $staleAfter, $adminLocalGymCount, $pings[$node->id] ?? null)
        );

        $alerts = $this->alerts($nodeRows);
        $alertCounts = $alerts->countBy('nodeId');
        $nodeRows = $nodeRows->map(function (array $row) use ($alertCounts): array {
            $row['issues'] = (int) ($alertCounts[$row['id']] ?? 0);

            return $row;
        })->values();

        return [
            'generatedAt' => now()->toIso8601String(),
            'timezone' => (string) config('app.timezone', 'UTC'),
            'heartbeat' => ['interval' => $heartbeatInterval, 'staleAfter' => $staleAfter],
            'kpis' => $this->kpis($nodeRows),
            'nodes' => $nodeRows->all(),
            'alerts' => $alerts->values()->all(),
            'incidents' => $hasOutagesTable ? $this->incidents() : [],
            'clusterTrend' => $this->clusterTrend($nodeRows),
            'urls' => [
                'data' => route('admin.reports.servers.data'),
                'export' => route('admin.reports.servers.export'),
                'reports' => route('admin.reports.index'),
                'servers' => route('admin.servers.index'),
                'serverBase' => url('/admin/servers'),
            ],
        ];
    }

    /**
     * Regenerate the admin node's own stats blob at most once a minute, so the
     * page shows live local figures without waiting for a manual refresh.
     */
    private function refreshAdminNodeStats(): void
    {
        if (config('cluster.node_role') !== 'admin') {
            return;
        }

        $adminNode = ServerNode::query()->where('is_admin_node', true)->first();
        if (! $adminNode) {
            return;
        }

        if (! Cache::add('server-reports:admin-stats-refresh-lock', 1, 55)) {
            return;
        }

        try {
            $payload = app(InternalClusterController::class)
                ->stats(app(StripeBillingConfigService::class))
                ->getData(true);

            $stats = $payload['stats'] ?? null;
            if (! ($payload['success'] ?? false) || ! is_array($stats)) {
                return;
            }

            $existing = is_array($adminNode->stats) ? $adminNode->stats : [];
            $merged = array_merge($existing, $stats);
            $merged['metric_samples'] = ServerNode::appendMetricSample(
                $existing['metric_samples'] ?? [],
                $merged,
                now()->timestamp
            );

            $adminNode->update(['stats' => $merged]);
        } catch (\Throwable) {
            // The report renders fine with the last stored stats.
        }
    }

    /**
     * Measure reachability round-trip per node with one concurrent pool.
     * Results are cached briefly so the auto-refreshing page does not
     * hammer the cluster.
     *
     * @param \Illuminate\Support\Collection<int, ServerNode> $nodes
     * @return array<int, float|null> milliseconds keyed by node id
     */
    private function pingNodes($nodes): array
    {
        $results = [];
        $toPing = [];

        foreach ($nodes as $node) {
            // The admin node serves this page itself; a self-ping measures nothing.
            if ($node->is_admin_node) {
                $results[$node->id] = null;
                continue;
            }

            $cacheKey = 'server-reports:ping:' . $node->id;
            $cached = Cache::get($cacheKey);
            if ($cached !== null) {
                $results[$node->id] = $cached === 'failed' ? null : (float) $cached;
                continue;
            }

            $url = rtrim((string) $node->url, '/');
            if ($url === '') {
                $results[$node->id] = null;
                continue;
            }

            $toPing[$node->id] = $url . '/up';
        }

        if ($toPing === []) {
            return $results;
        }

        try {
            $responses = Http::pool(fn (Pool $pool) => collect($toPing)
                ->map(fn (string $url, int $nodeId) => $pool->as((string) $nodeId)
                    ->timeout(self::PING_TIMEOUT_SECONDS)
                    ->connectTimeout(self::PING_TIMEOUT_SECONDS)
                    ->get($url))
                ->all());
        } catch (\Throwable) {
            $responses = [];
        }

        foreach (array_keys($toPing) as $nodeId) {
            $response = $responses[(string) $nodeId] ?? null;
            $ms = null;

            if ($response instanceof \Illuminate\Http\Client\Response && $response->successful()) {
                $seconds = $response->transferStats?->getTransferTime();
                $ms = $seconds !== null ? round($seconds * 1000, 1) : null;
            }

            Cache::put('server-reports:ping:' . $nodeId, $ms ?? 'failed', self::PING_CACHE_SECONDS);
            $results[$nodeId] = $ms;
        }

        return $results;
    }

    /**
     * @return array<string, mixed>
     */
    private function nodeRow(ServerNode $node, int $heartbeatInterval, int $staleAfter, int $adminLocalGymCount, ?float $responseMs): array
    {
        $stats = is_array($node->stats) ? $node->stats : [];
        $number = fn (string $key): float|int|null => is_numeric($stats[$key] ?? null) ? $stats[$key] + 0 : null;

        $memUsedMb = $number('mem_used_mb');
        $memTotalMb = $number('mem_total_mb');
        $ramPct = ($memUsedMb !== null && $memTotalMb > 0) ? round(($memUsedMb / $memTotalMb) * 100, 1) : null;

        $diskFreeGb = $number('disk_free_gb');
        $diskTotalGb = $number('disk_total_gb');
        $diskUsedPct = ($diskFreeGb !== null && $diskTotalGb > 0)
            ? round((1 - $diskFreeGb / $diskTotalGb) * 100, 1)
            : null;

        $secondsSince = $node->last_heartbeat_at?->diffInSeconds(now());
        $heartbeatCurrent = $node->is_admin_node || ($secondsSince !== null && $secondsSince <= $staleAfter);

        $outages = collect($node->outages ?? []);
        $activeOutage = $outages->firstWhere('active', true);

        $state = 'online';
        if ($node->status === 'offline' || $node->health_status === 'unreachable' || (! $heartbeatCurrent && ! $node->is_admin_node) || $activeOutage) {
            $state = 'offline';
        } elseif (
            $node->status === 'maintenance'
            || in_array($node->health_status, ['degraded', 'draining'], true)
            || ($secondsSince !== null && $secondsSince > $heartbeatInterval && ! $node->is_admin_node)
        ) {
            $state = 'warning';
        }

        $host = parse_url((string) $node->url, PHP_URL_HOST);

        return [
            'id' => (int) $node->id,
            'name' => (string) $node->name,
            'isAdmin' => (bool) $node->is_admin_node,
            'region' => $node->region !== null && trim((string) $node->region) !== '' ? (string) $node->region : null,
            'host' => is_string($host) && $host !== '' ? $host : null,
            'state' => $state,
            'status' => (string) $node->status,
            'healthStatus' => (string) ($node->health_status ?? 'unknown'),
            'lastHeartbeatAt' => $node->last_heartbeat_at?->toIso8601String(),
            'secondsSinceHeartbeat' => $secondsSince !== null ? (int) $secondsSince : null,
            'tenants' => $node->is_admin_node ? $adminLocalGymCount : (int) $node->gyms_count,
            'maxTenants' => $node->max_tenants !== null ? (int) $node->max_tenants : null,
            'cpuPct' => $number('cpu_percent'),
            'load1m' => $number('load_1m'),
            'memUsedMb' => $memUsedMb,
            'memTotalMb' => $memTotalMb,
            'ramPct' => $ramPct,
            'diskFreeGb' => $diskFreeGb,
            'diskTotalGb' => $diskTotalGb,
            'diskUsedPct' => $diskUsedPct,
            'connections' => $number('active_connections'),
            'phpVersion' => is_string($stats['php_version'] ?? null) ? $stats['php_version'] : null,
            'mysqlVersion' => is_string($stats['mysql_version'] ?? null) ? $stats['mysql_version'] : null,
            'laravelVersion' => is_string($stats['laravel_version'] ?? null) ? $stats['laravel_version'] : null,
            'statsUpdatedAt' => is_string($stats['timestamp'] ?? null) ? $stats['timestamp'] : null,
            'responseMs' => $responseMs,
            'uptimePct24h' => $this->uptimePct24h($node, $outages),
            'availability' => $this->availabilitySegments($node, $outages, $heartbeatInterval),
            'samples' => $this->samples($stats),
            'activeOutageSince' => $activeOutage?->started_at?->toIso8601String(),
            'issues' => 0,
        ];
    }

    /**
     * Uptime over the last 24 hours from recorded outages. Nodes that have
     * never sent a heartbeat (and are not the admin node) report null.
     *
     * @param \Illuminate\Support\Collection<int, ServerNodeOutage> $outages
     */
    private function uptimePct24h(ServerNode $node, $outages): ?float
    {
        if (! $node->is_admin_node && $node->last_heartbeat_at === null && $outages->isEmpty()) {
            return null;
        }

        $windowStart = now()->subDay();
        $windowSeconds = 86400;
        $downSeconds = 0;

        foreach ($outages as $outage) {
            $start = $outage->started_at;
            if (! $start instanceof CarbonInterface) {
                continue;
            }

            $end = $outage->resolved_at instanceof CarbonInterface ? $outage->resolved_at : now();
            $overlapStart = $start->greaterThan($windowStart) ? $start : $windowStart;
            if ($end->lessThanOrEqualTo($overlapStart)) {
                continue;
            }

            $downSeconds += $overlapStart->diffInSeconds($end);
        }

        $downSeconds = min($windowSeconds, $downSeconds);

        return round((($windowSeconds - $downSeconds) / $windowSeconds) * 100, 2);
    }

    /**
     * 12 x 5-minute availability segments for the last hour (1 = responding).
     *
     * @param \Illuminate\Support\Collection<int, ServerNodeOutage> $outages
     * @return array<int, int>
     */
    private function availabilitySegments(ServerNode $node, $outages, int $heartbeatInterval): array
    {
        $samples = collect(data_get($node->stats, 'heartbeat_samples', []))
            ->filter(fn ($value): bool => is_numeric($value) && (int) $value > 0)
            ->map(fn ($value): int => (int) $value)
            ->sort()
            ->values();

        $segments = [];
        $now = now();

        for ($i = 0; $i < 12; $i++) {
            $segmentEnd = $now->copy()->subMinutes((11 - $i) * 5);
            $segmentStart = $segmentEnd->copy()->subMinutes(5);

            $inOutage = $outages->contains(function (ServerNodeOutage $outage) use ($segmentEnd): bool {
                if (! $outage->started_at instanceof CarbonInterface) {
                    return false;
                }

                return $outage->started_at->lte($segmentEnd)
                    && ($outage->resolved_at === null || $outage->resolved_at->gt($segmentEnd));
            });

            if ($inOutage) {
                $segments[] = 0;
                continue;
            }

            if ($node->is_admin_node) {
                $segments[] = 1;
                continue;
            }

            if ($samples->isNotEmpty()) {
                $segments[] = $samples->contains(
                    fn (int $epoch): bool => $epoch > $segmentStart->timestamp && $epoch <= $segmentEnd->timestamp
                ) ? 1 : 0;
                continue;
            }

            $last = $node->last_heartbeat_at;
            $segments[] = ($last instanceof CarbonInterface
                && abs($segmentEnd->timestamp - $last->timestamp) <= $heartbeatInterval) ? 1 : 0;
        }

        return $segments;
    }

    /**
     * Rolling metric history for trend columns and charts.
     *
     * @param array<string, mixed> $stats
     * @return array<int, array<string, mixed>>
     */
    private function samples(array $stats): array
    {
        return collect($stats['metric_samples'] ?? [])
            ->filter(fn ($sample): bool => is_array($sample) && is_numeric($sample['t'] ?? null))
            ->map(function (array $sample): array {
                $number = fn (string $key): float|int|null => is_numeric($sample[$key] ?? null) ? $sample[$key] + 0 : null;
                $memUsed = $number('mem_used_mb');
                $memTotal = $number('mem_total_mb');

                return [
                    't' => (int) $sample['t'],
                    'cpu' => $number('cpu'),
                    'ramPct' => ($memUsed !== null && $memTotal > 0) ? round(($memUsed / $memTotal) * 100, 1) : null,
                    'diskFreeGb' => $number('disk_free_gb'),
                    'connections' => $number('connections'),
                ];
            })
            ->sortBy('t')
            ->values()
            ->all();
    }

    /**
     * @param \Illuminate\Support\Collection<int, array<string, mixed>> $nodeRows
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function alerts($nodeRows)
    {
        $alerts = collect();

        foreach ($nodeRows as $row) {
            $push = function (string $severity, string $title, string $detail) use (&$alerts, $row): void {
                $alerts->push([
                    'id' => $row['id'] . ':' . mb_strtolower(str_replace(' ', '-', $title)),
                    'nodeId' => $row['id'],
                    'node' => $row['name'],
                    'severity' => $severity,
                    'title' => $title,
                    'detail' => $detail,
                ]);
            };

            if ($row['state'] === 'offline') {
                $detail = $row['activeOutageSince'] !== null
                    ? 'Outage open since ' . Carbon::parse($row['activeOutageSince'])->diffForHumans()
                    : ($row['lastHeartbeatAt'] !== null
                        ? 'Last heartbeat ' . Carbon::parse($row['lastHeartbeatAt'])->diffForHumans()
                        : 'No heartbeat has ever been received');
                $push('critical', 'Node offline', $detail);
            } elseif ($row['state'] === 'warning' && in_array($row['healthStatus'], ['degraded', 'draining'], true)) {
                $push('warning', 'Node ' . $row['healthStatus'], 'Health status is ' . $row['healthStatus'] . '.');
            } elseif ($row['status'] === 'maintenance') {
                $push('warning', 'In maintenance', 'Node status is set to maintenance.');
            } elseif ($row['state'] === 'warning') {
                $push(
                    'warning',
                    'Heartbeat lagging',
                    $row['lastHeartbeatAt'] !== null
                        ? 'Last heartbeat ' . Carbon::parse($row['lastHeartbeatAt'])->diffForHumans()
                        : 'No heartbeat received yet'
                );
            }

            if ($row['cpuPct'] !== null && $row['cpuPct'] >= self::CPU_WARN) {
                $push(
                    $row['cpuPct'] >= self::CPU_CRITICAL ? 'critical' : 'warning',
                    'High CPU usage',
                    'CPU at ' . $row['cpuPct'] . '% (load ' . ($row['load1m'] ?? '?') . ')'
                );
            }

            if ($row['ramPct'] !== null && $row['ramPct'] >= self::RAM_WARN) {
                $push(
                    $row['ramPct'] >= self::RAM_CRITICAL ? 'critical' : 'warning',
                    'High RAM usage',
                    'RAM at ' . $row['ramPct'] . '% of ' . round(($row['memTotalMb'] ?? 0) / 1024, 1) . ' GB'
                );
            }

            if ($row['diskFreeGb'] !== null && $row['diskFreeGb'] < self::DISK_FREE_WARN_GB) {
                $push(
                    $row['diskFreeGb'] < self::DISK_FREE_CRITICAL_GB ? 'critical' : 'warning',
                    'Low disk space',
                    'Only ' . $row['diskFreeGb'] . ' GB free'
                );
            }

            if ($row['maxTenants'] !== null && $row['maxTenants'] > 0 && $row['tenants'] >= $row['maxTenants']) {
                $push('warning', 'At tenant capacity', $row['tenants'] . ' of ' . $row['maxTenants'] . ' tenants');
            }
        }

        $rank = ['critical' => 0, 'warning' => 1];

        return $alerts->sortBy(fn (array $alert): int => $rank[$alert['severity']] ?? 2)->values();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function incidents(): array
    {
        return ServerNodeOutage::query()
            ->with('serverNode:id,name')
            ->where(fn ($q) => $q->where('active', true)->orWhere('started_at', '>=', now()->subDays(7)))
            ->orderByDesc('started_at')
            ->limit(20)
            ->get()
            ->map(fn (ServerNodeOutage $outage): array => [
                'id' => (int) $outage->id,
                'node' => (string) ($outage->serverNode->name ?? 'Unknown node'),
                'startedAt' => $outage->started_at?->toIso8601String(),
                'resolvedAt' => $outage->resolved_at?->toIso8601String(),
                'active' => (bool) $outage->active,
                'durationSeconds' => $outage->started_at !== null
                    ? (int) $outage->started_at->diffInSeconds($outage->resolved_at ?? now())
                    : null,
            ])
            ->values()
            ->all();
    }

    /**
     * @param \Illuminate\Support\Collection<int, array<string, mixed>> $nodeRows
     * @return array<int, array<string, mixed>>
     */
    private function kpis($nodeRows): array
    {
        $total = $nodeRows->count();
        $online = $nodeRows->where('state', 'online')->count();
        $warning = $nodeRows->where('state', 'warning')->count();
        $offline = $nodeRows->where('state', 'offline')->count();

        $uptimes = $nodeRows->pluck('uptimePct24h')->filter(fn ($v) => $v !== null);
        $responses = $nodeRows->pluck('responseMs')->filter(fn ($v) => $v !== null);

        return [
            ['key' => 'totalServers', 'label' => 'Total Servers', 'value' => $total, 'note' => $nodeRows->sum('tenants') . ' tenants hosted'],
            ['key' => 'onlineNodes', 'label' => 'Online Nodes', 'value' => $online, 'note' => $total > 0 ? round(($online / $total) * 100) . '% of total' : null],
            ['key' => 'warningNodes', 'label' => 'Warning Nodes', 'value' => $warning, 'note' => $total > 0 ? round(($warning / $total) * 100) . '% of total' : null],
            ['key' => 'offlineNodes', 'label' => 'Offline Nodes', 'value' => $offline, 'note' => $total > 0 ? round(($offline / $total) * 100) . '% of total' : null],
            ['key' => 'avgUptime', 'label' => 'Average Uptime (24h)', 'value' => $uptimes->isNotEmpty() ? round($uptimes->avg(), 2) : null, 'suffix' => '%'],
            ['key' => 'avgResponse', 'label' => 'Avg Response Time', 'value' => $responses->isNotEmpty() ? round($responses->avg(), 1) : null, 'suffix' => 'ms'],
        ];
    }

    /**
     * Cluster-wide average CPU/RAM over time, from each node's metric samples
     * bucketed to 5-minute slots.
     *
     * @param \Illuminate\Support\Collection<int, array<string, mixed>> $nodeRows
     * @return array<int, array<string, mixed>>
     */
    private function clusterTrend($nodeRows): array
    {
        $buckets = [];

        foreach ($nodeRows as $row) {
            foreach ($row['samples'] as $sample) {
                $slot = (int) (floor($sample['t'] / 300) * 300);
                $buckets[$slot] ??= ['cpu' => [], 'ram' => []];
                if ($sample['cpu'] !== null) {
                    $buckets[$slot]['cpu'][] = $sample['cpu'];
                }
                if ($sample['ramPct'] !== null) {
                    $buckets[$slot]['ram'][] = $sample['ramPct'];
                }
            }
        }

        ksort($buckets);

        $points = [];
        foreach ($buckets as $slot => $values) {
            $points[] = [
                't' => $slot,
                'cpu' => $values['cpu'] !== [] ? round(array_sum($values['cpu']) / count($values['cpu']), 1) : null,
                'ram' => $values['ram'] !== [] ? round(array_sum($values['ram']) / count($values['ram']), 1) : null,
            ];
        }

        return array_slice($points, -288);
    }
}
