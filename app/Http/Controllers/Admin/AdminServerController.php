<?php

namespace App\Http\Controllers\Admin;

use App\Jobs\CleanupServerNodeLaunchJob;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Internal\ClusterController as InternalClusterController;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Services\CloudflareSaasService;
use App\Services\ClusterGymHostingReport;
use App\Services\NodeBootstrapSshService;
use App\Services\NodePanelIngressService;
use App\Services\NodeTlsCoverageService;
use App\Services\ServerConnector;
use App\Services\ServerNodeEditPayload;
use App\Services\ServerNodeLaunchConfigService;
use App\Services\StripeBillingConfigService;
use App\Services\TenantProvisioningService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Admin controller for managing server nodes in the cluster.
 */
class AdminServerController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return ['can:access-admin-panel'];
    }

    /** Resource alert thresholds (aligned with AdminServerReportsController). */
    private const CPU_WARN = 75.0;
    private const CPU_CRITICAL = 90.0;
    private const RAM_WARN = 80.0;
    private const RAM_CRITICAL = 92.0;
    private const DISK_FREE_WARN_GB = 5.0;
    private const DISK_FREE_CRITICAL_GB = 2.0;

    /**
     * List all server nodes.
     */
    public function index(): View
    {
        return view('admin.servers.index', [
            'serverNodesPayload' => $this->buildNodesPayload(),
        ]);
    }

    /**
     * JSON payload the React page polls for live refreshes.
     */
    public function data(): \Illuminate\Http\JsonResponse
    {
        return response()->json($this->buildNodesPayload());
    }

    /**
     * @return array<string, mixed>
     */
    private function buildNodesPayload(): array
    {
        $heartbeatInterval = max(30, (int) config('cluster.heartbeat_interval', 60));
        $staleAfter = max($heartbeatInterval, (int) config('cluster.heartbeat_stale_after', 135));

        $this->refreshAdminNodeStats();

        $nodesQuery = ServerNode::query()
            ->withCount('gyms')
            ->orderByDesc('is_admin_node')
            ->orderBy('name');

        if (Schema::hasTable('server_node_outages')) {
            $nodesQuery->with([
                'outages' => function ($query) {
                    $query->where(function ($outageQuery) {
                        $outageQuery->where('active', true)
                            ->orWhere('started_at', '>=', now()->subDay());
                    })
                        ->orderByDesc('started_at');
                },
            ]);
        }

        $nodes = $nodesQuery->get();
        $adminLocalGymCount = Gym::query()->whereNull('server_node_id')->whereNull('deleted_at')->count();
        $adminHostsTenants = (bool) config('cluster.admin_hosts_tenants');
        $configuredNodeId = (string) (config('cluster.node_id') ?? '');

        $adminNode = $nodes->firstWhere('is_admin_node', true);
        $adminLaravelVersion = is_string(data_get($adminNode?->stats, 'laravel_version')) ? data_get($adminNode->stats, 'laravel_version') : null;

        $rows = $nodes->map(fn (ServerNode $node): array => $this->nodePayloadRow(
            $node,
            $heartbeatInterval,
            $staleAfter,
            $adminLocalGymCount,
            $adminHostsTenants,
            $adminLaravelVersion,
            $configuredNodeId
        ))->values();

        $alerts = $this->nodeAlerts($rows);
        $alertCounts = $alerts->countBy('nodeId');
        $rows = $rows->map(function (array $row) use ($alertCounts): array {
            $row['alertCount'] = (int) ($alertCounts[$row['id']] ?? 0);
            if ($row['state'] === 'healthy' && $row['alertCount'] > 0) {
                $row['state'] = 'attention';
            }

            return $row;
        })->values();

        return [
            'generatedAt' => now()->toIso8601String(),
            'timezone' => (string) config('app.timezone', 'UTC'),
            'heartbeat' => ['interval' => $heartbeatInterval, 'staleAfter' => $staleAfter],
            'cluster' => $this->clusterSummary($rows, $adminNode, $heartbeatInterval),
            'summary' => $this->fleetSummary($rows),
            'nodes' => $rows->all(),
            'alerts' => $alerts->values()->all(),
            'regions' => $this->regionCapacity($rows),
            'incidents' => $this->recentIncidents($nodes),
            'launches' => $this->recentLaunchRows(),
            'currentServer' => $this->currentServerInfo($nodes, $configuredNodeId),
            'urls' => [
                'data' => route('admin.servers.data'),
                'create' => route('admin.servers.create'),
                'launchCreate' => route('admin.servers.launch.create'),
                'registerCurrent' => route('admin.servers.register-current'),
            ],
            'csrf' => csrf_token(),
        ];
    }

    /**
     * Regenerate the admin node's own stats blob at most once a minute so the
     * page shows live local figures. Shares the throttle lock with Server Reports.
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
            // The page renders fine with the last stored stats.
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function nodePayloadRow(
        ServerNode $node,
        int $heartbeatInterval,
        int $staleAfter,
        int $adminLocalGymCount,
        bool $adminHostsTenants,
        ?string $adminLaravelVersion,
        string $configuredNodeId
    ): array {
        $stats = is_array($node->stats) ? $node->stats : [];
        $number = fn (string $key): float|int|null => is_numeric($stats[$key] ?? null) ? $stats[$key] + 0 : null;

        $meta = $this->buildHeartbeatMeta($node, $heartbeatInterval, $staleAfter);

        $memUsedMb = $number('mem_used_mb');
        $memTotalMb = $number('mem_total_mb');
        $ramPct = ($memUsedMb !== null && $memTotalMb > 0) ? round(($memUsedMb / $memTotalMb) * 100, 1) : null;

        $diskFreeGb = $number('disk_free_gb');
        $diskTotalGb = $number('disk_total_gb');
        $diskUsedPct = ($diskFreeGb !== null && $diskTotalGb > 0)
            ? round((1 - $diskFreeGb / $diskTotalGb) * 100, 1)
            : null;

        $outages = collect($node->outages ?? []);
        $activeOutage = $outages->firstWhere('active', true);

        if ($node->status === 'maintenance' || $node->health_status === 'draining') {
            $state = 'maintenance';
        } elseif (! $node->is_admin_node && ($node->status === 'offline' || $node->health_status === 'unreachable' || $meta['is_stale'] || $activeOutage)) {
            $state = 'offline';
        } elseif ($node->health_status === 'degraded' || (! $node->is_admin_node && ! $meta['is_current'])) {
            $state = 'attention';
        } else {
            $state = 'healthy';
        }

        $laravelVersion = is_string($stats['laravel_version'] ?? null) ? $stats['laravel_version'] : null;
        $host = parse_url((string) $node->url, PHP_URL_HOST);

        return [
            'id' => (int) $node->id,
            'uuid' => (string) $node->uuid,
            'name' => (string) $node->name,
            'url' => (string) $node->url,
            'host' => is_string($host) && $host !== '' ? $host : null,
            'region' => $node->region !== null && trim((string) $node->region) !== '' ? (string) $node->region : null,
            'isAdmin' => (bool) $node->is_admin_node,
            'isCurrentServer' => $configuredNodeId !== '' && $node->uuid === $configuredNodeId,
            'isDefaultAssignment' => (bool) $node->is_default_assignment,
            'hostsTenants' => ! $node->is_admin_node || $adminHostsTenants,
            'status' => (string) $node->status,
            'healthStatus' => (string) ($node->health_status ?? 'unknown'),
            'state' => $state,
            'lastHeartbeatAt' => $node->last_heartbeat_at?->toIso8601String(),
            'secondsSinceHeartbeat' => $meta['seconds_since'] !== null ? (int) $meta['seconds_since'] : null,
            'lagSeconds' => $meta['lag_seconds'] !== null ? (int) $meta['lag_seconds'] : null,
            'isStale' => (bool) $meta['is_stale'],
            'tenants' => $node->is_admin_node ? $adminLocalGymCount : (int) $node->gyms_count,
            'maxTenants' => $node->max_tenants !== null ? (int) $node->max_tenants : null,
            'cpuPct' => $number('cpu_percent'),
            'load1m' => $number('load_1m'),
            'ramPct' => $ramPct,
            'memTotalMb' => $memTotalMb,
            'diskUsedPct' => $diskUsedPct,
            'diskFreeGb' => $diskFreeGb,
            'diskTotalGb' => $diskTotalGb,
            'laravelVersion' => $laravelVersion,
            'phpVersion' => is_string($stats['php_version'] ?? null) ? $stats['php_version'] : null,
            'versionOutOfSync' => ! $node->is_admin_node
                && $laravelVersion !== null
                && $adminLaravelVersion !== null
                && $laravelVersion !== $adminLaravelVersion,
            'graph' => $node->is_admin_node ? array_fill(0, 12, 1) : $meta['graph'],
            'uptimePct24h' => $this->uptimePct24h($node, $outages),
            'activeOutageSince' => $activeOutage?->started_at?->toIso8601String(),
            'gymsNotBilled' => $node->is_admin_node ? [] : $this->gymsNotBilledOn($node),
            'gymsNotBilledRecordedElsewhere' => $node->is_admin_node ? [] : $this->gymsNotBilledOn($node, includeUnknownToAdmin: false),
            'alertCount' => 0,
            'urls' => [
                'show' => route('admin.servers.show', $node),
                'edit' => $node->is_admin_node ? null : route('admin.servers.edit', $node),
            ],
        ];
    }

    /**
     * Gyms the node holds and does not bill, where no move explains it, one
     * line each (ClusterGymHostingReport, from the node's heartbeat).
     *
     * @return list<string>
     */
    private function gymsNotBilledOn(ServerNode $node, bool $includeUnknownToAdmin = true): array
    {
        try {
            $report = app(ClusterGymHostingReport::class);

            return array_map(fn (array $gym): string => $report->describe($gym), $report->gymsToWarnAbout($node, $includeUnknownToAdmin));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Uptime over the last 24 hours from recorded outages. Nodes that have
     * never sent a heartbeat (and are not the admin node) report null.
     *
     * @param \Illuminate\Support\Collection<int, \App\Models\ServerNodeOutage> $outages
     */
    private function uptimePct24h(ServerNode $node, Collection $outages): ?float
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
     * @param \Illuminate\Support\Collection<int, array<string, mixed>> $rows
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function nodeAlerts(Collection $rows): Collection
    {
        $alerts = collect();

        foreach ($rows as $row) {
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
            } elseif ($row['state'] === 'maintenance') {
                $push('info', 'In maintenance', $row['healthStatus'] === 'draining'
                    ? 'Node is draining tenants.'
                    : 'Node status is set to maintenance.');
            } elseif ($row['healthStatus'] === 'degraded') {
                $push('warning', 'Node degraded', 'Health status is degraded.');
            } elseif ($row['state'] === 'attention' && ! $row['isAdmin'] && ($row['lagSeconds'] ?? 0) > 0) {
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

            if ($row['hostsTenants'] && $row['maxTenants'] !== null && $row['maxTenants'] > 0 && $row['tenants'] >= $row['maxTenants']) {
                $push('warning', 'At tenant capacity', $row['tenants'] . ' of ' . $row['maxTenants'] . ' tenants');
            }

            // The node holds these gyms but does not bill them, and no move
            // explains it: their members are not being charged renewals.
            // Critical while the admin records one of them on another node. A
            // copy the admin has no record of (usually a deleted gym) is only
            // a warning: nobody is owed a renewal there.
            $gymsNotBilled = $row['gymsNotBilled'] ?? [];
            if ($gymsNotBilled !== []) {
                $shown = array_slice($gymsNotBilled, 0, 3);
                $more = count($gymsNotBilled) - count($shown);
                $recordedElsewhere = ($row['gymsNotBilledRecordedElsewhere'] ?? []) !== [];
                $push(
                    $recordedElsewhere ? 'critical' : 'warning',
                    'Gyms not billed',
                    'This node does not bill ' . (count($gymsNotBilled) === 1 ? 'this gym' : 'these gyms') . '. '
                        . implode('. ', $shown) . '.'
                        . ($more > 0 ? ' And ' . $more . ' more.' : '')
                        . ($recordedElsewhere
                            ? ' Run cluster:audit-gym-hosting and fix the host record.'
                            : ' If the gym was deleted, remove its copy from this node.')
                );
            }
        }

        $rank = ['critical' => 0, 'warning' => 1, 'info' => 2];

        return $alerts->sortBy(fn (array $alert): int => $rank[$alert['severity']] ?? 3)->values();
    }

    /**
     * Cluster-level status for the banner: monitor scheduler, pending tenant
     * moves, and whether anything currently needs review.
     *
     * @param \Illuminate\Support\Collection<int, array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function clusterSummary(Collection $rows, ?ServerNode $adminNode, int $heartbeatInterval): array
    {
        $monitorLastRunAt = null;
        $monitorLastRunAtRaw = Cache::get('cluster:monitor-heartbeats:last_run_at');
        if (is_string($monitorLastRunAtRaw) && $monitorLastRunAtRaw !== '') {
            try {
                $monitorLastRunAt = Carbon::parse($monitorLastRunAtRaw);
            } catch (\Throwable) {
                $monitorLastRunAt = null;
            }
        }

        $monitorLastResult = Cache::get('cluster:monitor-heartbeats:last_result');
        $monitorRunning = $monitorLastRunAt !== null
            && $monitorLastRunAt->diffInSeconds(now()) <= $heartbeatInterval * 3;

        $pendingMoves = 0;
        if (Schema::hasColumn('gyms', 'pending_server_node_id')) {
            $pendingMoves = Gym::query()->whereNotNull('pending_server_node_id')->whereNull('deleted_at')->count();
        }

        $adminHost = parse_url((string) config('cluster.admin_url'), PHP_URL_HOST);

        return [
            'name' => (string) config('app.name', 'Gyms Software'),
            'adminHost' => is_string($adminHost) && $adminHost !== '' ? $adminHost : null,
            'adminNodeName' => $adminNode?->name,
            'offlineCount' => $rows->where('state', 'offline')->count(),
            'monitor' => [
                'running' => $monitorRunning,
                'lastRunAt' => $monitorLastRunAt?->toIso8601String(),
                'lastResult' => is_array($monitorLastResult) ? [
                    'nodes' => $monitorLastResult['nodes'] ?? null,
                    'alertsSent' => $monitorLastResult['alerts_sent'] ?? null,
                    'recoveriesSent' => $monitorLastResult['recoveries_sent'] ?? null,
                    'orphanedClosed' => $monitorLastResult['orphaned_closed'] ?? null,
                ] : null,
            ],
            'pendingMoves' => $pendingMoves,
        ];
    }

    /**
     * @param \Illuminate\Support\Collection<int, array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function fleetSummary(Collection $rows): array
    {
        $hostingRows = $rows->filter(fn (array $row): bool => $row['hostsTenants']);
        $tenantsTotal = (int) $rows->sum('tenants');

        // A fleet-wide capacity number only makes sense when every tenant-hosting
        // node has a limit configured; one unlimited node makes the total open-ended.
        $capacity = null;
        if ($hostingRows->isNotEmpty() && $hostingRows->every(fn (array $row): bool => $row['maxTenants'] !== null)) {
            $capacity = (int) $hostingRows->sum('maxTenants');
        }

        $utilisations = $rows->map(function (array $row): ?float {
            $parts = array_filter(
                [$row['cpuPct'], $row['ramPct'], $row['diskUsedPct']],
                fn ($value): bool => $value !== null
            );

            return $parts === [] ? null : array_sum($parts) / count($parts);
        })->filter(fn (?float $value): bool => $value !== null);

        return [
            'nodesTotal' => $rows->count(),
            'nodesHealthy' => $rows->where('state', 'healthy')->count(),
            'nodesAttention' => $rows->where('state', 'attention')->count(),
            'nodesMaintenance' => $rows->where('state', 'maintenance')->count(),
            'nodesOffline' => $rows->where('state', 'offline')->count(),
            'tenantsTotal' => $tenantsTotal,
            'tenantCapacity' => $capacity,
            'placementsAvailable' => $capacity !== null ? max(0, $capacity - (int) $hostingRows->sum('tenants')) : null,
            'avgUtilisationPct' => $utilisations->isNotEmpty() ? round($utilisations->avg(), 1) : null,
        ];
    }

    /**
     * Tenant capacity grouped by region across tenant-hosting nodes.
     *
     * @param \Illuminate\Support\Collection<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function regionCapacity(Collection $rows): array
    {
        return $rows
            ->filter(fn (array $row): bool => $row['hostsTenants'])
            ->groupBy(fn (array $row): string => $row['region'] ?? '')
            ->map(function (Collection $group, string $region): array {
                $capacity = $group->every(fn (array $row): bool => $row['maxTenants'] !== null)
                    ? (int) $group->sum('maxTenants')
                    : null;

                return [
                    'region' => $region !== '' ? $region : null,
                    'nodeCount' => $group->count(),
                    'tenants' => (int) $group->sum('tenants'),
                    'capacity' => $capacity,
                ];
            })
            ->sortByDesc('tenants')
            ->values()
            ->all();
    }

    /**
     * Outage windows (active, or started in the last 24h) for the Activity tab.
     *
     * @param \Illuminate\Support\Collection<int, ServerNode> $nodes
     * @return array<int, array<string, mixed>>
     */
    private function recentIncidents(Collection $nodes): array
    {
        return $nodes
            ->flatMap(fn (ServerNode $node): Collection => collect($node->outages ?? [])
                ->map(fn ($outage): array => [
                    'id' => (int) $outage->id,
                    'node' => (string) $node->name,
                    'startedAt' => $outage->started_at?->toIso8601String(),
                    'resolvedAt' => $outage->resolved_at?->toIso8601String(),
                    'active' => (bool) $outage->active,
                ]))
            ->sortByDesc('startedAt')
            ->values()
            ->take(20)
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recentLaunchRows(): array
    {
        if (! Schema::hasTable('server_node_launches')) {
            return [];
        }

        return ServerNodeLaunch::query()
            ->with(['serverNode:id,name'])
            ->orderByDesc('id')
            ->limit(8)
            ->get()
            ->map(fn (ServerNodeLaunch $launch): array => [
                'id' => (int) $launch->id,
                'status' => (string) $launch->status,
                'step' => $launch->current_step !== null && $launch->current_step !== '' ? (string) $launch->current_step : null,
                'progressPercent' => (int) $launch->progress_percent,
                'node' => $launch->serverNode?->name,
                'updatedAt' => $launch->updated_at?->toIso8601String(),
                'url' => route('admin.servers.launches.show', $launch),
            ])
            ->all();
    }

    /**
     * Runtime cluster config of the server rendering this page, for the
     * Cluster settings tab.
     *
     * @param \Illuminate\Support\Collection<int, ServerNode> $nodes
     * @return array<string, mixed>
     */
    private function currentServerInfo(Collection $nodes, string $configuredNodeId): array
    {
        $role = (string) config('cluster.node_role', 'admin');
        $adminUrl = (string) config('cluster.admin_url');
        $appUrl = (string) config('app.url');

        // The "current server" is the node whose UUID matches runtime NODE_ID.
        // No implicit admin-node fallback: missing/mismatched NODE_ID should stay visible.
        $currentNode = $configuredNodeId !== ''
            ? $nodes->firstWhere('uuid', $configuredNodeId)
            : null;

        return [
            'role' => $role,
            'nodeId' => $configuredNodeId,
            'clusterAdminUrl' => $adminUrl,
            'appUrl' => $appUrl,
            'adminUrlMismatch' => $role === 'admin' && rtrim($adminUrl, '/') !== rtrim($appUrl, '/'),
            'adminHostsTenants' => (bool) config('cluster.admin_hosts_tenants'),
            'registered' => $currentNode !== null,
            'nodeName' => $currentNode?->name,
            'showUrl' => $currentNode !== null ? route('admin.servers.show', $currentNode) : null,
            'canRegisterCurrent' => $role === 'admin' && $currentNode === null,
        ];
    }

    /**
     * Register/sync the current server (the one running this admin panel) into server_nodes.
     *
     * This is primarily for the admin node, which may not have been added via the UI.
     */
    public function registerCurrent(): RedirectResponse
    {
        if (config('cluster.node_role') !== 'admin') {
            return back()->with('error', 'This action can only be run on the admin node.');
        }

        $nodeId = (string) (config('cluster.node_id') ?? '');
        if ($nodeId === '') {
            return back()->with('error', 'NODE_ID is not set on this server. Set NODE_ID in .env and retry.');
        }

        $url = rtrim((string) config('app.url'), '/');
        if ($url === '') {
            return back()->with('error', 'APP_URL is not set; cannot register current server URL.');
        }

        // Ensure there is exactly one admin node record.
        ServerNode::query()->where('is_admin_node', true)->update(['is_admin_node' => false]);

        $node = ServerNode::query()->where('uuid', $nodeId)->first();
        $isNew = $node === null;

        // Generate a token if we are creating a new row.
        // The admin node does not generally need a CLUSTER_API_TOKEN for itself,
        // but the DB schema requires api_token_hash and our tooling expects it.
        $plainToken = $isNew ? Str::random(64) : null;

        $data = [
            'uuid' => $nodeId,
            'name' => $isNew ? 'admin' : ($node->name ?: 'admin'),
            'url' => $url,
            'region' => $node?->region,
            'is_admin_node' => true,
            'status' => $node?->status ?? 'active',
            'health_status' => $node?->health_status ?? 'healthy',
        ];

        if ($plainToken) {
            $data['api_token_hash'] = Hash::make($plainToken);
            $data['api_token_encrypted'] = encrypt($plainToken);
        }

        if ($node) {
            $node->update($data);
        } else {
            $node = ServerNode::create($data);
        }

        return redirect()
            ->route('admin.servers.show', $node)
            ->with('success', 'Current server registered as admin node.');
    }

    /**
     * Show a single server node with details.
     */
    public function show(ServerNode $server): View
    {
        return view('admin.servers.show', [
            'server' => $server,
            'serverNodePayload' => $this->buildNodeShowPayload($server),
        ]);
    }

    /**
     * JSON payload the React node page polls for live refreshes.
     */
    public function showData(ServerNode $server): \Illuminate\Http\JsonResponse
    {
        return response()->json($this->buildNodeShowPayload($server));
    }

    /**
     * Everything the React node management page needs, in one payload.
     *
     * @return array<string, mixed>
     */
    private function buildNodeShowPayload(ServerNode $server): array
    {
        $heartbeatInterval = max(30, (int) config('cluster.heartbeat_interval', 60));
        $staleAfter = max($heartbeatInterval, (int) config('cluster.heartbeat_stale_after', 135));

        if ($server->is_admin_node && config('cluster.node_role') === 'admin') {
            $this->refreshAdminNodeStats();
            $server->refresh();
        }

        $server->loadCount('gyms');
        $stats = is_array($server->stats) ? $server->stats : [];
        $number = fn (string $key): float|int|null => is_numeric($stats[$key] ?? null) ? $stats[$key] + 0 : null;

        $activeOutage = null;
        $recentOutages = collect();
        if (Schema::hasTable('server_node_outages')) {
            $server->load([
                'outages' => function ($query) {
                    $query->orderByDesc('started_at')->limit(10);
                },
            ]);

            $recentOutages = $server->outages;
            $activeOutage = $recentOutages->first(fn ($outage) => (bool) $outage->active);
        }

        $heartbeatMeta = $this->buildHeartbeatMeta($server, $heartbeatInterval, $staleAfter);
        $isCurrent = (bool) $heartbeatMeta['is_current'];
        $isStale = (bool) $heartbeatMeta['is_stale'];

        if ($server->status === 'maintenance' || $server->health_status === 'draining') {
            $state = 'maintenance';
        } elseif (! $server->is_admin_node && ($server->status === 'offline' || $server->health_status === 'unreachable' || $isStale || $activeOutage)) {
            $state = 'offline';
        } elseif ($server->health_status === 'degraded' || (! $server->is_admin_node && ! $isCurrent)) {
            $state = 'attention';
        } else {
            $state = 'healthy';
        }

        $monitorLastRunAt = null;
        $monitorLastRunAtRaw = Cache::get('cluster:monitor-heartbeats:last_run_at');
        if (is_string($monitorLastRunAtRaw) && $monitorLastRunAtRaw !== '') {
            try {
                $monitorLastRunAt = Carbon::parse($monitorLastRunAtRaw);
            } catch (\Throwable) {
                $monitorLastRunAt = null;
            }
        }
        $monitorLastResult = Cache::get('cluster:monitor-heartbeats:last_result');
        $monitorRunning = $monitorLastRunAt !== null
            && $monitorLastRunAt->diffInSeconds(now()) <= $heartbeatInterval * 3;

        $uiDiagnosticPayload = $this->buildUiDiagnosticPayload(
            server: $server,
            heartbeatMeta: $heartbeatMeta,
            heartbeatInterval: $heartbeatInterval,
            staleAfter: $staleAfter,
            monitorLastRunAt: $monitorLastRunAt,
            monitorLastResult: $monitorLastResult,
            activeOutage: $activeOutage,
            recentOutages: $recentOutages,
        );

        $clusterApiToken = null;
        $sessionToken = session('new_api_token');
        if (is_string($sessionToken) && $sessionToken !== '') {
            $clusterApiToken = $sessionToken;
        } elseif (is_string($server->api_token_encrypted) && $server->api_token_encrypted !== '') {
            try {
                $clusterApiToken = (string) decrypt($server->api_token_encrypted);
            } catch (\Throwable) {
                $clusterApiToken = null;
            }
        }

        $latestLaunch = null;
        if (Schema::hasTable('server_node_launches')) {
            $latestLaunch = ServerNodeLaunch::query()
                ->where('server_node_id', $server->id)
                ->latest('id')
                ->first([
                    'id',
                    'status',
                    'vultr_instance_id',
                    'vultr_instance_ip',
                    'nodepanel_server_id',
                    'nodepanel_site_id',
                    'cloudflare_hostname_id',
                    'github_deploy_key_id',
                ]);
        }
        $deleteWillCleanupProviders = $latestLaunch !== null
            && (
                trim((string) ($latestLaunch->vultr_instance_id ?? '')) !== ''
                || trim((string) ($latestLaunch->nodepanel_server_id ?? '')) !== ''
                || trim((string) ($latestLaunch->nodepanel_site_id ?? '')) !== ''
                || trim((string) ($latestLaunch->cloudflare_hostname_id ?? '')) !== ''
                || $latestLaunch->github_deploy_key_id !== null
            );
        $deleteWarningMessage = $deleteWillCleanupProviders
            ? "Delete this server node and its linked infrastructure?\n\nThis will attempt cleanup in:\n- NodePanel (site/server)\n- Vultr (instance)\n- Cloudflare (custom hostname)\n- GitHub (deploy key/webhook, if created)\n- Local cluster database records\n\nThis action cannot be undone."
            : "Delete this server node from the local cluster database?\n\nNo launch-linked external resources were detected for this node.\n\nThis action cannot be undone.";

        $memUsedMb = $number('mem_used_mb');
        $memTotalMb = $number('mem_total_mb');
        $ramPct = ($memUsedMb !== null && $memTotalMb > 0) ? round(($memUsedMb / $memTotalMb) * 100, 1) : null;
        $diskFreeGb = $number('disk_free_gb');
        $diskTotalGb = $number('disk_total_gb');
        $diskUsedPct = ($diskFreeGb !== null && $diskTotalGb > 0)
            ? round((1 - $diskFreeGb / $diskTotalGb) * 100, 1)
            : null;

        $hostedTenantCount = $server->is_admin_node
            ? Gym::query()->whereNull('server_node_id')->whereNull('deleted_at')->count()
            : (int) $server->gyms_count;

        $host = parse_url((string) $server->url, PHP_URL_HOST);
        $runtimeRole = (string) config('cluster.node_role', 'admin');
        $adminUrl = (string) config('cluster.admin_url');
        $appUrl = (string) config('app.url');

        $hasStripeIndicator = array_key_exists('stripe_keys_pushed', $stats)
            || array_key_exists('stripe_keys_present', $stats)
            || array_key_exists('stripe_billing_enabled', $stats);

        return [
            'generatedAt' => now()->toIso8601String(),
            'timezone' => (string) config('app.timezone', 'UTC'),
            'node' => [
                'id' => (int) $server->id,
                'uuid' => (string) $server->uuid,
                'name' => (string) $server->name,
                'url' => (string) $server->url,
                'host' => is_string($host) && $host !== '' ? $host : null,
                'region' => $server->region !== null && trim((string) $server->region) !== '' ? (string) $server->region : null,
                'isAdmin' => (bool) $server->is_admin_node,
                'isDefaultAssignment' => (bool) $server->is_default_assignment,
                'isCurrentServer' => (string) (config('cluster.node_id') ?? '') !== '' && $server->uuid === (string) config('cluster.node_id'),
                'hostsTenants' => ! $server->is_admin_node || (bool) config('cluster.admin_hosts_tenants'),
                'status' => (string) $server->status,
                'healthStatus' => (string) ($server->health_status ?? 'unknown'),
                'state' => $state,
                'maxTenants' => $server->max_tenants !== null ? (int) $server->max_tenants : null,
                'tenants' => $hostedTenantCount,
                'notes' => $server->notes !== null && trim((string) $server->notes) !== '' ? (string) $server->notes : null,
                'uptimePct24h' => $this->uptimePct24h($server, collect($recentOutages)),
            ],
            'heartbeat' => [
                'interval' => $heartbeatInterval,
                'staleAfter' => $staleAfter,
                'lastAt' => $server->last_heartbeat_at?->toIso8601String(),
                'secondsSince' => $heartbeatMeta['seconds_since'] !== null ? (int) $heartbeatMeta['seconds_since'] : null,
                'lagSeconds' => $heartbeatMeta['lag_seconds'] !== null ? (int) $heartbeatMeta['lag_seconds'] : null,
                'nextDueIn' => $heartbeatMeta['next_due_in'] !== null ? (int) $heartbeatMeta['next_due_in'] : null,
                'isCurrent' => $isCurrent,
                'isStale' => $isStale,
                'graph' => $heartbeatMeta['graph'],
                'samples' => $this->recentHeartbeatSampleEpochs($server),
                'monitor' => [
                    'running' => $monitorRunning,
                    'runtimeIsAdmin' => $runtimeRole === 'admin',
                    'lastRunAt' => $monitorLastRunAt?->toIso8601String(),
                ],
            ],
            'stats' => [
                'present' => $stats !== [],
                'cpuPct' => $number('cpu_percent'),
                'load1m' => $number('load_1m'),
                'memUsedMb' => $memUsedMb,
                'memTotalMb' => $memTotalMb,
                'ramPct' => $ramPct,
                'diskFreeGb' => $diskFreeGb,
                'diskTotalGb' => $diskTotalGb,
                'diskUsedPct' => $diskUsedPct,
                'activeConnections' => $number('active_connections'),
                'phpVersion' => is_string($stats['php_version'] ?? null) ? $stats['php_version'] : null,
                'phpSapi' => is_string($stats['php_sapi'] ?? null) ? $stats['php_sapi'] : null,
                'laravelVersion' => is_string($stats['laravel_version'] ?? null) ? $stats['laravel_version'] : null,
                'mysqlVersion' => is_string($stats['mysql_version'] ?? null) ? $stats['mysql_version'] : null,
                'shellExec' => array_key_exists('shell_exec_available', $stats) ? (bool) $stats['shell_exec_available'] : null,
                'procOpen' => array_key_exists('proc_open_available', $stats) ? (bool) $stats['proc_open_available'] : null,
                'disableFunctions' => is_string($stats['disable_functions'] ?? null) ? Str::limit($stats['disable_functions'], 300) : null,
                'statsVersion' => $stats['version'] ?? null,
                'statsTimestamp' => is_string($stats['timestamp'] ?? null) ? $stats['timestamp'] : null,
                'stripe' => $hasStripeIndicator ? [
                    'keysPresent' => (bool) ($stats['stripe_keys_present'] ?? false),
                    'billingEnabled' => (bool) ($stats['stripe_billing_enabled'] ?? false),
                    'webhookPresent' => (bool) ($stats['stripe_webhook_present'] ?? false),
                ] : null,
            ],
            'metricSamples' => $this->recentMetricSamples($server),
            'outages' => [
                'active' => $activeOutage ? [
                    'startedAt' => optional($activeOutage->started_at)->toIso8601String(),
                    'lastAlertSentAt' => optional($activeOutage->last_alert_sent_at)->toIso8601String(),
                ] : null,
                'recent' => collect($recentOutages)->map(fn ($outage): array => [
                    'id' => (int) $outage->id,
                    'active' => (bool) $outage->active,
                    'startedAt' => optional($outage->started_at)->toIso8601String(),
                    'resolvedAt' => optional($outage->resolved_at)->toIso8601String(),
                    'lastAlertSentAt' => optional($outage->last_alert_sent_at)->toIso8601String(),
                ])->values()->all(),
            ],
            'tenants' => $this->hostedTenantRows($server),
            'syncQueue' => $this->syncQueueSnapshot($server),
            'network' => $this->networkStatus($server, $isCurrent, $isStale, $latestLaunch),
            'logins' => $this->recentLoginRows($server),
            'events' => $this->recentNodeEvents($server, $recentOutages, $monitorLastRunAt, $monitorLastResult),
            'config' => [
                'nodeRole' => $server->is_admin_node ? 'admin' : 'client',
                'nodeId' => (string) $server->uuid,
                'clusterAdminUrl' => $adminUrl,
                'heartbeatInterval' => $heartbeatInterval,
                'authCacheTtl' => (int) config('cluster.auth_cache_ttl', 300),
                'adminHostsTenants' => (bool) config('cluster.admin_hosts_tenants'),
                'runtimeRole' => $runtimeRole,
                'runtimeNodeId' => (string) (config('cluster.node_id') ?? ''),
                'appUrl' => $appUrl,
                'adminUrlMismatch' => $server->is_admin_node && rtrim($adminUrl, '/') !== rtrim($appUrl, '/'),
                'roleMismatch' => $server->is_admin_node && $runtimeRole !== 'admin',
                'clientEnv' => $server->is_admin_node ? null : [
                    'nodeId' => (string) $server->uuid,
                    'clusterApiToken' => $clusterApiToken,
                    'tokenJustRotated' => is_string($sessionToken) && $sessionToken !== '',
                ],
            ],
            'diagnostics' => [
                'summary' => [
                    'node_id' => (string) $server->uuid,
                    'status' => (string) $server->status,
                    'health' => (string) ($server->health_status ?? 'unknown'),
                    'state' => $state,
                    'last_heartbeat' => $server->last_heartbeat_at?->toIso8601String(),
                    'timestamp' => now()->toIso8601String(),
                    'version' => $stats['version'] ?? null,
                ],
                'payload' => $uiDiagnosticPayload,
                'cliCommand' => sprintf('php artisan cluster:diagnose-node %s --json', $server->uuid),
            ],
            'danger' => [
                'canRotateToken' => ! $server->is_admin_node,
                'canDelete' => ! $server->is_admin_node && ! $server->gyms()->exists(),
                'deleteWillCleanupProviders' => $deleteWillCleanupProviders,
                'deleteWarningMessage' => $deleteWarningMessage,
            ],
            'clusterVerify' => session('cluster_verify'),
            'urls' => [
                'index' => route('admin.servers.index'),
                'data' => route('admin.servers.show-data', $server),
                'edit' => $server->is_admin_node ? null : route('admin.servers.edit', $server),
                'pollStats' => route('admin.servers.fetch-stats', $server),
                'fetchGymStats' => $server->is_admin_node ? null : route('admin.servers.fetch-gym-stats', $server),
                'verifyConfig' => $server->is_admin_node ? null : route('admin.servers.verify-config', $server),
                'rotateToken' => $server->is_admin_node ? null : route('admin.servers.rotate-token', $server),
                'destroy' => $server->is_admin_node ? null : route('admin.servers.destroy', $server),
                'syncQueue' => route('admin.cluster-sync-jobs.index'),
                'loginAttempts' => route('admin.login-attempts.index'),
            ],
            'csrf' => csrf_token(),
        ];
    }

    /**
     * Heartbeat sample epochs (unix seconds) from the last hour, oldest first.
     *
     * @return array<int, int>
     */
    private function recentHeartbeatSampleEpochs(ServerNode $server): array
    {
        return $this->extractHeartbeatSamples($server)
            ->map(fn (CarbonInterface $sampleAt): int => $sampleAt->timestamp)
            ->filter(fn (int $epoch): bool => $epoch >= now()->subHour()->timestamp)
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Rolling resource history for the monitoring chart (about 24h at 5-minute resolution).
     *
     * @return array<int, array<string, mixed>>
     */
    private function recentMetricSamples(ServerNode $server): array
    {
        $stats = is_array($server->stats) ? $server->stats : [];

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
                    'connections' => $number('connections'),
                ];
            })
            ->sortBy('t')
            ->values()
            ->all();
    }

    /**
     * Hosted tenant table rows (admin node lists admin-local gyms).
     *
     * @return array<int, array<string, mixed>>
     */
    private function hostedTenantRows(ServerNode $server): array
    {
        $gymsQuery = $server->is_admin_node
            ? Gym::query()->whereNull('server_node_id')
            : $server->gyms();
        $gymStats = $server->getGymStats();

        return $gymsQuery
            ->withCount('users')
            ->orderBy('name')
            ->get()
            ->map(function (Gym $gym) use ($gymStats): array {
                $remote = is_array($gymStats[$gym->uuid] ?? null) ? $gymStats[$gym->uuid] : null;

                return [
                    'id' => (int) $gym->id,
                    'name' => (string) $gym->name,
                    'users' => (int) $gym->users_count,
                    'members' => is_numeric($remote['member_count'] ?? null) ? (int) $remote['member_count'] : null,
                    'activeMemberships' => is_numeric($remote['active_membership_count'] ?? null) ? (int) $remote['active_membership_count'] : null,
                    'isActive' => (bool) $gym->is_active,
                    'viewUrl' => route('admin.gyms.show', $gym),
                    'moveUrl' => route('admin.gyms.show', $gym) . '#server',
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Sync queue counters scoped to jobs flowing to or from this node.
     *
     * @return array<string, mixed>|null
     */
    private function syncQueueSnapshot(ServerNode $server): ?array
    {
        if (! Schema::hasTable('cluster_sync_jobs')) {
            return null;
        }

        $scoped = fn () => \App\Models\ClusterSyncJob::query()->where(function ($query) use ($server): void {
            $query->where('target_node_uuid', $server->uuid)
                ->orWhere('source_node_uuid', $server->uuid);
            if ($server->is_admin_node) {
                $query->orWhere('target_kind', \App\Models\ClusterSyncJob::TARGET_ADMIN);
            }
        });

        $pending = $scoped()->where('status', \App\Models\ClusterSyncJob::STATUS_PENDING)->count();
        $retrying = $scoped()->where('status', \App\Models\ClusterSyncJob::STATUS_RETRYING)->count();
        // A job the queue chose not to send (replaced by a newer change, or
        // saved without its secrets) is not a delivery that failed, so it
        // does not mark the queue unhealthy.
        $failed = $scoped()
            ->where('status', \App\Models\ClusterSyncJob::STATUS_FAILED)
            ->where(function ($query): void {
                $query->whereNull('last_error')
                    ->orWhere('last_error', 'not like', \App\Services\ClusterSyncJobService::NOT_SENT_PREFIX.'%');
            })
            ->count();
        $lastProcessedAt = $scoped()->whereNotNull('delivered_at')->max('delivered_at');

        return [
            'pending' => $pending,
            'retrying' => $retrying,
            'failed' => $failed,
            'lastProcessedAt' => $lastProcessedAt !== null ? Carbon::parse($lastProcessedAt)->toIso8601String() : null,
            'healthy' => $failed === 0,
        ];
    }

    /**
     * Network/cluster reachability summary derived from heartbeat flow and launch records.
     *
     * @return array<string, mixed>
     */
    private function networkStatus(ServerNode $server, bool $isCurrent, bool $isStale, ?ServerNodeLaunch $latestLaunch): array
    {
        if ($server->is_admin_node) {
            $connectivity = 'local';
        } elseif ($isStale) {
            $connectivity = 'offline';
        } elseif ($isCurrent) {
            $connectivity = 'connected';
        } else {
            $connectivity = 'lagging';
        }

        $adminHost = parse_url((string) config('cluster.admin_url'), PHP_URL_HOST);

        $nodeIp = null;
        if ($server->is_admin_node) {
            $serverAddr = request()->server('SERVER_ADDR');
            $nodeIp = is_string($serverAddr) && $serverAddr !== '' ? $serverAddr : null;
        } elseif ($latestLaunch !== null && trim((string) ($latestLaunch->vultr_instance_ip ?? '')) !== '') {
            $nodeIp = trim((string) $latestLaunch->vultr_instance_ip);
        }

        return [
            'connectivity' => $connectivity,
            'adminHost' => is_string($adminHost) && $adminHost !== '' ? $adminHost : null,
            // Heartbeats are sent node â†’ admin, so a fresh heartbeat proves the node can reach the admin.
            'adminReachable' => $server->is_admin_node ? true : ($server->last_heartbeat_at !== null && ! $isStale),
            'lastCheckedAt' => $server->is_admin_node
                ? now()->toIso8601String()
                : $server->last_heartbeat_at?->toIso8601String(),
            'nodeIp' => $nodeIp,
        ];
    }

    /**
     * Latest login attempts on tenants hosted by this node (plus platform
     * logins for the admin node).
     *
     * @return array<string, mixed>|null
     */
    private function recentLoginRows(ServerNode $server): ?array
    {
        if (! Schema::hasTable('login_attempts')) {
            return null;
        }

        $query = \App\Models\LoginAttempt::query()->with('user:id,name,email');

        if ($server->is_admin_node) {
            $query->where(function ($inner): void {
                $inner->whereNull('gym_id')
                    ->orWhereIn('gym_id', Gym::query()->whereNull('server_node_id')->select('id'));
            });
        } else {
            $query->whereIn('gym_id', $server->gyms()->select('id'));
        }

        $items = $query
            ->latest('id')
            ->limit(6)
            ->get()
            ->map(fn (\App\Models\LoginAttempt $attempt): array => [
                'id' => (int) $attempt->id,
                'user' => $attempt->user?->name ?? ($attempt->email !== null && $attempt->email !== '' ? (string) $attempt->email : 'Unknown'),
                'status' => (string) $attempt->status,
                'ip' => $attempt->ip_address !== null && $attempt->ip_address !== '' ? (string) $attempt->ip_address : null,
                'method' => $attempt->method !== null && $attempt->method !== '' ? (string) $attempt->method : (string) $attempt->type,
                'at' => $attempt->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return ['items' => $items];
    }

    /**
     * Recent node events assembled from real signals: heartbeats, outages,
     * monitor sweeps and stats refreshes.
     *
     * @param \Illuminate\Support\Collection<int, \App\Models\ServerNodeOutage>|\Illuminate\Support\Collection<int, mixed> $recentOutages
     * @return array<int, array<string, mixed>>
     */
    private function recentNodeEvents(ServerNode $server, $recentOutages, ?CarbonInterface $monitorLastRunAt, mixed $monitorLastResult): array
    {
        $events = collect();

        foreach ($this->extractHeartbeatSamples($server)->sortDesc()->take(4) as $sampleAt) {
            $events->push([
                'label' => 'Heartbeat received',
                'detail' => null,
                'tone' => 'ok',
                'at' => $sampleAt->toIso8601String(),
            ]);
        }

        $stats = is_array($server->stats) ? $server->stats : [];
        if (is_string($stats['timestamp'] ?? null)) {
            try {
                $events->push([
                    'label' => $server->is_admin_node ? 'Local stats refreshed' : 'Stats payload updated',
                    'detail' => null,
                    'tone' => 'ok',
                    'at' => Carbon::parse($stats['timestamp'])->toIso8601String(),
                ]);
            } catch (\Throwable) {
                // Unparseable stats timestamp â€” skip the event.
            }
        }

        if ($monitorLastRunAt !== null) {
            $nodesChecked = is_array($monitorLastResult) && is_numeric($monitorLastResult['nodes'] ?? null)
                ? (int) $monitorLastResult['nodes']
                : null;
            $events->push([
                'label' => 'Heartbeat monitor swept the cluster',
                'detail' => $nodesChecked !== null ? $nodesChecked . ' nodes checked' : null,
                'tone' => 'ok',
                'at' => $monitorLastRunAt->toIso8601String(),
            ]);
        }

        foreach (collect($recentOutages)->take(4) as $outage) {
            if ($outage->started_at !== null) {
                $events->push([
                    'label' => 'Outage opened',
                    'detail' => null,
                    'tone' => 'risk',
                    'at' => $outage->started_at->toIso8601String(),
                ]);
            }
            if ($outage->resolved_at !== null) {
                $events->push([
                    'label' => 'Outage resolved',
                    'detail' => null,
                    'tone' => 'ok',
                    'at' => $outage->resolved_at->toIso8601String(),
                ]);
            }
        }

        return $events
            ->filter(fn (array $event): bool => $event['at'] !== null)
            ->sortByDesc('at')
            ->take(8)
            ->values()
            ->all();
    }

    /**
     * Show the form to add a new server node.
     */
    public function create(ServerNodeEditPayload $payload): View
    {
        return view('admin.servers.create', [
            'serverNodeCreatePayload' => $payload->buildForCreate((string) Str::uuid()),
        ]);
    }

    /**
     * Store a new server node.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'uuid' => 'nullable|uuid|unique:server_nodes,uuid',
            'name' => 'required|string|max:255',
            'url' => 'required|url|max:500',
            'region' => 'nullable|string|max:50',
            'is_default_assignment' => 'nullable|boolean',
            'max_tenants' => 'nullable|integer|min:1|max:100000',
            'request_timeout_seconds' => 'nullable|integer|min:1|max:600',
            'retry_attempts' => 'nullable|integer|min:0|max:10',
            'rate_limit_per_minute' => 'nullable|integer|min:1|max:1000000',
            'data_center' => 'nullable|string|max:100',
            'availability_zone' => 'nullable|string|max:100',
            'internal_ip' => 'nullable|string|max:45|ip',
            'tags' => 'nullable|array|max:12',
            'tags.*' => 'string|max:30',
            'notes' => 'nullable|string|max:2000',
        ]);

        $normalizedName = mb_strtolower(trim((string) $validated['name']));
        $normalizedUrl = rtrim(mb_strtolower(trim((string) $validated['url'])), '/');

        $nameTaken = ServerNode::query()
            ->whereRaw('LOWER(TRIM(name)) = ?', [$normalizedName])
            ->exists();
        if ($nameTaken) {
            throw ValidationException::withMessages([
                'name' => 'A server node with this name already exists.',
            ]);
        }

        $urlTaken = ServerNode::query()
            ->where(function ($query) use ($normalizedUrl): void {
                $query
                    ->whereRaw('LOWER(TRIM(url)) = ?', [$normalizedUrl])
                    ->orWhereRaw('LOWER(TRIM(url)) = ?', [$normalizedUrl . '/']);
            })
            ->exists();
        if ($urlTaken) {
            throw ValidationException::withMessages([
                'url' => 'A server node with this URL already exists.',
            ]);
        }

        $tags = collect($validated['tags'] ?? [])
            ->map(fn ($tag): string => trim((string) $tag))
            ->filter(fn (string $tag): bool => $tag !== '')
            ->unique(fn (string $tag): string => mb_strtolower($tag))
            ->values()
            ->all();

        $trimOrNull = static function (mixed $value): ?string {
            $value = trim((string) ($value ?? ''));

            return $value === '' ? null : $value;
        };

        // Generate an API token for the new node.
        $plainToken = Str::random(64);

        $node = ServerNode::create([
            'uuid' => $validated['uuid'] ?? (string) Str::uuid(),
            'name' => trim((string) $validated['name']),
            'url' => rtrim(trim((string) $validated['url']), '/'),
            'region' => $trimOrNull($validated['region'] ?? null) !== null ? strtolower($trimOrNull($validated['region'])) : null,
            'api_token_hash' => Hash::make($plainToken),
            'api_token_encrypted' => encrypt($plainToken),
            'is_admin_node' => false,
            'is_default_assignment' => $request->boolean('is_default_assignment'),
            'status' => 'active',
            'max_tenants' => $validated['max_tenants'] ?? null,
            'request_timeout_seconds' => $validated['request_timeout_seconds'] ?? null,
            'retry_attempts' => $validated['retry_attempts'] ?? null,
            'rate_limit_per_minute' => $validated['rate_limit_per_minute'] ?? null,
            'data_center' => $trimOrNull($validated['data_center'] ?? null),
            'availability_zone' => $trimOrNull($validated['availability_zone'] ?? null),
            'internal_ip' => $trimOrNull($validated['internal_ip'] ?? null),
            'tags' => $tags === [] ? null : $tags,
            'notes' => $trimOrNull($validated['notes'] ?? null),
            'created_by' => $request->user()?->id,
        ]);

        if (Schema::hasTable('audit_logs')) {
            try {
                AuditLog::logCreated($node, 'Server node registered from the admin panel.');
            } catch (\Throwable) {
                // Auditing must never block the save.
            }
        }

        // Try to ping the new node to verify connectivity.
        $connector = app(ServerConnector::class);
        try {
            $response = $connector->toNode($node)->get('/api/internal/ping');
            $pingOk = $response->successful();
        } catch (\Throwable $e) {
            $pingOk = false;
        }

        $status = $pingOk ? 'success' : 'warning';
        $message = $pingOk
            ? "Server '{$node->name}' registered and connectivity verified."
            : "Server '{$node->name}' registered but connectivity check failed. Ensure the node has completed automated deploy and is reachable.";

        if ($request->expectsJson()) {
            // The React page navigates to the node page next; flash so it shows the outcome there.
            session()->flash($status, $message);

            return response()->json([
                'message' => $message,
                'status' => $status,
                'pingOk' => $pingOk,
                'redirect' => route('admin.servers.show', $node),
                'node' => [
                    'id' => (int) $node->id,
                    'uuid' => (string) $node->uuid,
                    'name' => (string) $node->name,
                ],
            ], 201);
        }

        return redirect()
            ->route('admin.servers.show', $node)
            ->with($status, $message);
    }

    /**
     * Edit a server node.
     */
    public function edit(ServerNode $server, ServerNodeEditPayload $payload): View
    {
        return view('admin.servers.edit', [
            'server' => $server,
            'serverNodeEditPayload' => $payload->build($server),
        ]);
    }

    /**
     * Update a server node.
     */
    public function update(Request $request, ServerNode $server, ServerNodeEditPayload $payload): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'url' => 'required|url|max:500',
            'region' => 'nullable|string|max:50',
            'is_default_assignment' => 'nullable|boolean',
            'status' => 'required|in:active,maintenance,offline',
            'max_tenants' => 'nullable|integer|min:1|max:100000',
            'request_timeout_seconds' => 'nullable|integer|min:1|max:600',
            'retry_attempts' => 'nullable|integer|min:0|max:10',
            'rate_limit_per_minute' => 'nullable|integer|min:1|max:1000000',
            'data_center' => 'nullable|string|max:100',
            'availability_zone' => 'nullable|string|max:100',
            'internal_ip' => 'nullable|string|max:45|ip',
            'tags' => 'nullable|array|max:12',
            'tags.*' => 'string|max:30',
            'notes' => 'nullable|string|max:2000',
        ]);

        $normalizedName = mb_strtolower(trim((string) $validated['name']));
        $normalizedUrl = rtrim(mb_strtolower(trim((string) $validated['url'])), '/');

        $nameTaken = ServerNode::query()
            ->whereKeyNot($server->id)
            ->whereRaw('LOWER(TRIM(name)) = ?', [$normalizedName])
            ->exists();
        if ($nameTaken) {
            throw ValidationException::withMessages([
                'name' => 'A server node with this name already exists.',
            ]);
        }

        $urlTaken = ServerNode::query()
            ->whereKeyNot($server->id)
            ->where(function ($query) use ($normalizedUrl): void {
                $query
                    ->whereRaw('LOWER(TRIM(url)) = ?', [$normalizedUrl])
                    ->orWhereRaw('LOWER(TRIM(url)) = ?', [$normalizedUrl . '/']);
            })
            ->exists();
        if ($urlTaken) {
            throw ValidationException::withMessages([
                'url' => 'A server node with this URL already exists.',
            ]);
        }

        $tags = collect($validated['tags'] ?? [])
            ->map(fn ($tag): string => trim((string) $tag))
            ->filter(fn (string $tag): bool => $tag !== '')
            ->unique(fn (string $tag): string => mb_strtolower($tag))
            ->values()
            ->all();

        $trimOrNull = static function (mixed $value): ?string {
            $value = trim((string) ($value ?? ''));

            return $value === '' ? null : $value;
        };

        $original = $server->getOriginal();

        $server->update([
            'name' => trim((string) $validated['name']),
            'url' => rtrim(trim((string) $validated['url']), '/'),
            'region' => $trimOrNull($validated['region'] ?? null) !== null ? strtolower($trimOrNull($validated['region'])) : null,
            'is_default_assignment' => $request->boolean('is_default_assignment'),
            'status' => $validated['status'],
            'max_tenants' => $validated['max_tenants'] ?? null,
            'request_timeout_seconds' => $validated['request_timeout_seconds'] ?? null,
            'retry_attempts' => $validated['retry_attempts'] ?? null,
            'rate_limit_per_minute' => $validated['rate_limit_per_minute'] ?? null,
            'data_center' => $trimOrNull($validated['data_center'] ?? null),
            'availability_zone' => $trimOrNull($validated['availability_zone'] ?? null),
            'internal_ip' => $trimOrNull($validated['internal_ip'] ?? null),
            'tags' => $tags === [] ? null : $tags,
            'notes' => $trimOrNull($validated['notes'] ?? null),
            'updated_by' => $request->user()?->id,
        ]);

        if (Schema::hasTable('audit_logs')) {
            try {
                AuditLog::logUpdated($server, $original, 'Server node updated from the admin panel.');
            } catch (\Throwable) {
                // Auditing must never block the save.
            }
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Server node saved.',
                'payload' => $payload->build($server->fresh()),
            ]);
        }

        return redirect()
            ->route('admin.servers.show', $server)
            ->with('success', 'Server updated.');
    }

    /**
     * Rotate a node's API token.
     */
    public function rotateToken(ServerNode $server): RedirectResponse
    {
        $plainToken = $server->rotateApiToken();

        return redirect()
            ->route('admin.servers.show', $server)
            ->with('success', 'API token rotated.')
            ->with('new_api_token', $plainToken);
    }

    /**
     * Delete a server node (only if it has no tenants).
     */
    public function destroy(ServerNode $server): RedirectResponse
    {
        if ($server->is_admin_node) {
            return back()->with('error', 'Cannot delete the admin node.');
        }

        if ($server->gyms()->exists()) {
            return back()->with('error', 'Cannot delete a server with active tenants. Transfer tenants first.');
        }

        $cleanupErrors = [];
        $latestLaunch = ServerNodeLaunch::query()
            ->where('server_node_id', $server->id)
            ->where(function ($query): void {
                $query
                    ->whereNotNull('nodepanel_server_id')
                    ->orWhereNotNull('nodepanel_site_id')
                    ->orWhereNotNull('github_deploy_key_id')
                    ->orWhereNotNull('vultr_instance_id')
                    ->orWhereNotNull('cloudflare_hostname_id')
                    // A create request with no recorded answer may still have made a server.
                    ->orWhereNotNull('state_payload->runtime->vultr_create_requested');
            })
            ->latest('id')
            ->first();

        if ($latestLaunch) {
            $refusal = CleanupServerNodeLaunchJob::refusalReason($latestLaunch);
            if ($refusal !== null) {
                return back()->with('error', $refusal);
            }

            CleanupServerNodeLaunchJob::dispatchSync((int) $latestLaunch->id);
            $latestLaunch = $latestLaunch->refresh();
            $rawErrors = data_get($latestLaunch->state_payload, 'cleanup.errors', []);
            if (is_array($rawErrors)) {
                $cleanupErrors = array_values(array_filter(array_map(
                    static fn ($value): string => trim((string) $value),
                    $rawErrors
                )));
            }
        }

        $freshServer = ServerNode::query()->find($server->id);
        if ($freshServer && !$freshServer->is_admin_node && !$freshServer->gyms()->exists()) {
            $freshServer->delete();
        }

        if ($cleanupErrors !== []) {
            $summary = implode(' | ', array_slice($cleanupErrors, 0, 3));

            return redirect()
                ->route('admin.servers.index')
                ->with('warning', 'Server removed, but external cleanup reported issues: ' . $summary);
        }

        return redirect()
            ->route('admin.servers.index')
            ->with('success', 'Server removed with infrastructure cleanup.');
    }

    /**
     * Assign a gym to a specific server node and provision the tenant database.
     */
    public function assignTenant(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'gym_id' => 'bail|required|integer|exists:gyms,id',
            'server_node_id' => 'bail|nullable|integer|exists:server_nodes,id',
        ]);

        $gym = Gym::findOrFail($validated['gym_id']);
        $gym->loadMissing('serverNode');
        if ($gym->serverNode && !$gym->serverNode->is_admin_node) {
            return back()->with('error', 'This gym already has an assigned server. Use "Migrate Tenant Data" from the gym page to move it.');
        }

        $targetNodeId = $validated['server_node_id'] ?? null;
        $targetNode = $targetNodeId ? ServerNode::find($targetNodeId) : null;

        $result = app(TenantProvisioningService::class)->provision($gym, $targetNode);
        if (!$result['success']) {
            return back()->with('error', (string) ($result['message'] ?? 'Server assignment failed.'));
        }

        $gym->refresh();
        $targetName = $gym->serverNode?->name ?? 'Admin Server (local)';

        $redirect = back()->with('success', "Gym '{$gym->name}' assigned to {$targetName}.");

        return isset($result['warning']) ? $redirect->with('warning', $result['warning']) : $redirect;
    }

    /**
     * Verify that a client node's NODE_ID and CLUSTER_API_TOKEN are configured correctly.
     *
     * Makes a signed /api/internal/ping to the client; if the HMAC handshake
     * succeeds AND the returned node_id matches, both settings are valid.
     */
    public function verifyClusterConfig(ServerNode $server): RedirectResponse
    {
        if ($server->is_admin_node) {
            return back()->with('info', 'The admin node does not need cluster config verification.');
        }

        $connector = app(ServerConnector::class);
        $nodeBaseUrl = rtrim((string) $server->url, '/');
        $cloudflareRepair = $this->attemptCloudflareNodeOriginRepair($server);
        $nodePanelIngressRepair = $this->attemptNodePanelIngressRepair($server);
        $registryRuntimeRepair = ['attempted' => false];
        $serverToken = $this->decryptedServerToken($server);

        try {
            $response = $connector->getFromNode($server, '/api/internal/ping');

            if (!$response->successful()) {
                $initialMessage = (string) ($response->json('message') ?? '');
                if ($this->isClusterRegistryBootstrapFailureMessage($initialMessage)) {
                    $registryRuntimeRepair = $this->attemptClusterRuntimeRegistryRepair($server);
                    if (($registryRuntimeRepair['success'] ?? false) === true) {
                        $response = $connector->getFromNode($server, '/api/internal/ping');
                    }
                }
            }

            if (!$response->successful()) {
                $msg = $response->json('message') ?? 'Unknown error';
                $debug = $response->json('debug');
                $diagnostics = [];
                if (is_array($debug)) {
                    $diagnostics['node_debug'] = $debug;
                }
                if (($cloudflareRepair['attempted'] ?? false) === true) {
                    $diagnostics['cloudflare_origin_repair'] = $cloudflareRepair;
                }
                if (($nodePanelIngressRepair['attempted'] ?? false) === true) {
                    $diagnostics['nodepanel_ingress_repair'] = $nodePanelIngressRepair;
                }
                if (($registryRuntimeRepair['attempted'] ?? false) === true) {
                    $diagnostics['registry_runtime_repair'] = $registryRuntimeRepair;
                }

                $invalidSignature = is_string($msg) && str_contains(mb_strtolower($msg), 'invalid cluster signature');
                if ($invalidSignature) {
                    $diagnostics['token_hash_expected'] = $this->serverTokenHashHint($server);
                    $diagnostics['admin_node_id'] = (string) config('cluster.node_id', '');
                    $diagnostics['target_url'] = $nodeBaseUrl;

                    if ($serverToken !== null) {
                        $diagnostics['server_token_probe'] = $this->signedPingWithToken(
                            $nodeBaseUrl,
                            (string) config('cluster.node_id', ''),
                            $serverToken
                        );
                    } else {
                        $diagnostics['server_token_probe'] = [
                            'status' => null,
                            'success' => false,
                            'message' => 'server_token_unavailable',
                        ];
                    }

                    $latestLaunch = ServerNodeLaunch::query()
                        ->where('server_node_id', $server->id)
                        ->latest('id')
                        ->first(['id', 'status', 'vultr_instance_ip', 'cloudflare_hostname_id', 'updated_at']);
                    if ($latestLaunch) {
                        $diagnostics['latest_launch'] = [
                            'id' => $latestLaunch->id,
                            'status' => $latestLaunch->status,
                            'vultr_instance_ip' => $latestLaunch->vultr_instance_ip,
                            'cloudflare_hostname_id' => $latestLaunch->cloudflare_hostname_id,
                            'updated_at' => optional($latestLaunch->updated_at)->toIso8601String(),
                        ];

                        $directIp = trim((string) $latestLaunch->vultr_instance_ip);
                        if ($serverToken !== null && filter_var($directIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                            $targetHost = (string) (parse_url($nodeBaseUrl, PHP_URL_HOST) ?? '');
                            $diagnostics['direct_ip_probe'] = $this->signedPingWithToken(
                                'http://' . $directIp,
                                (string) config('cluster.node_id', ''),
                                $serverToken,
                                $targetHost !== '' ? $targetHost : null
                            );
                        }
                    }

                    $healthProbe = $this->unsignedHealthProbe($nodeBaseUrl . '/up');
                    if ($healthProbe !== []) {
                        $diagnostics['up_probe'] = $healthProbe;
                    }
                }

                $detail = $diagnostics !== []
                    ? ' Diagnostics: ' . json_encode($diagnostics, JSON_UNESCAPED_SLASHES)
                    : ($debug ? ' Debug: ' . json_encode($debug, JSON_UNESCAPED_SLASHES) : '');

                return back()->with('cluster_verify', [
                    'token_ok' => false,
                    'node_id_ok' => false,
                    'role_ok' => false,
                    'error' => "Ping failed (HTTP {$response->status()}): {$msg}{$detail}",
                    'manual_registry_repair' => is_array($registryRuntimeRepair['manual_repair'] ?? null)
                        ? $registryRuntimeRepair['manual_repair']
                        : null,
                    'notice' => $this->combineVerifyNotices(
                        $this->cloudflareRepairNotice($cloudflareRepair),
                        $this->nodePanelIngressRepairNotice($nodePanelIngressRepair),
                        $this->clusterRuntimeRegistryRepairNotice($registryRuntimeRepair)
                    ),
                ]);
            }

            // HMAC signature was accepted â†’ token is valid.
            $tokenOk = true;

            // Verify the remote node_id matches our record.
            $remoteNodeId = $response->json('node_id');
            $nodeIdOk = $remoteNodeId === $server->uuid;
            $remoteNodeRole = (string) $response->json('node_role', '');
            $roleOk = $remoteNodeRole === 'client';

            $errors = [];
            if (!$nodeIdOk) {
                $errors[] = "NODE_ID mismatch: server reports '{$remoteNodeId}' but we expect '{$server->uuid}'.";
            }
            if (!$roleOk) {
                $reported = $remoteNodeRole !== '' ? $remoteNodeRole : 'unknown';
                $errors[] = "NODE_ROLE mismatch: server reports '{$reported}' but we expect 'client'. Check settings.cluster.runtime_role / NODE_ROLE on that node.";
            }

            $publicRouteOk = null;
            $publicRouteRepairNotice = null;
            if ($serverToken !== null) {
                $publicProbe = $this->signedPingWithToken(
                    $nodeBaseUrl,
                    (string) config('cluster.node_id', ''),
                    $serverToken
                );
                $publicProbeSuccess = (bool) ($publicProbe['success'] ?? false);
                $publicProbeNodeId = is_string($publicProbe['node_id'] ?? null)
                    ? (string) $publicProbe['node_id']
                    : null;
                $publicRouteOk = $publicProbeSuccess && $publicProbeNodeId === (string) $server->uuid;
                if (!$publicRouteOk) {
                    // Final repair step: enforce explicit node DNS routing (DNS-only A)
                    // so wildcard/DNS shadowing cannot route this hostname to the wrong backend.
                    $directDns = $this->attemptEnsureNodeDirectDnsRouting($server);
                    if (($directDns['attempted'] ?? false) === true && ($directDns['success'] ?? false) === true) {
                        $publicRouteRepairNotice = $this->combineVerifyNotices(
                            $publicRouteRepairNotice,
                            'Cloudflare direct node DNS routing (DNS-only) was enforced during verification.'
                        );

                        $publicProbe = $this->signedPingWithToken(
                            $nodeBaseUrl,
                            (string) config('cluster.node_id', ''),
                            $serverToken
                        );
                        $publicProbeSuccess = (bool) ($publicProbe['success'] ?? false);
                        $publicProbeNodeId = is_string($publicProbe['node_id'] ?? null)
                            ? (string) $publicProbe['node_id']
                            : null;
                        $publicRouteOk = $publicProbeSuccess && $publicProbeNodeId === (string) $server->uuid;
                    } elseif (($directDns['attempted'] ?? false) === true) {
                        $message = trim((string) ($directDns['message'] ?? 'Unknown direct DNS failure.'));
                        $publicRouteRepairNotice = $this->combineVerifyNotices(
                            $publicRouteRepairNotice,
                            'Cloudflare direct node DNS routing failed: ' . $message
                        );
                    }
                }

                if (!$publicRouteOk) {
                    $publicMessage = is_string($publicProbe['message'] ?? null) && trim((string) $publicProbe['message']) !== ''
                        ? trim((string) $publicProbe['message'])
                        : ('unexpected response (status ' . (string) ($publicProbe['status'] ?? 'n/a') . ')');
                    $bodyExcerpt = is_string($publicProbe['body_excerpt'] ?? null)
                        ? trim((string) $publicProbe['body_excerpt'])
                        : '';
                    if ($bodyExcerpt !== '') {
                        $publicMessage .= ' body=' . $bodyExcerpt;
                    }
                    $errors[] = 'Public node URL routing check failed (likely Cloudflare origin misrouting): '
                        . ($publicMessage !== '' ? $publicMessage : 'unexpected response') . '.';
                }
            }
            $error = $errors !== [] ? implode(' ', $errors) : null;

            return back()->with('cluster_verify', [
                'token_ok' => $tokenOk,
                'node_id_ok' => $nodeIdOk,
                'role_ok' => $roleOk,
                'public_route_ok' => $publicRouteOk,
                'remote_node_id' => $remoteNodeId,
                'remote_node_role' => $remoteNodeRole,
                'error' => $error,
                'notice' => $this->combineVerifyNotices(
                    $this->cloudflareRepairNotice($cloudflareRepair),
                    $this->nodePanelIngressRepairNotice($nodePanelIngressRepair),
                    $this->clusterRuntimeRegistryRepairNotice($registryRuntimeRepair),
                    $publicRouteRepairNotice
                ),
            ]);
        } catch (\Throwable $e) {
            return back()->with('cluster_verify', [
                'token_ok' => false,
                'node_id_ok' => false,
                'role_ok' => false,
                'error' => 'Could not connect: ' . $e->getMessage(),
                'notice' => $this->combineVerifyNotices(
                    $this->cloudflareRepairNotice($cloudflareRepair),
                    $this->nodePanelIngressRepairNotice($nodePanelIngressRepair),
                    $this->clusterRuntimeRegistryRepairNotice($registryRuntimeRepair)
                ),
            ]);
        }
    }

    /**
     * Fetch live stats from a server node.
     */
    public function fetchStats(ServerNode $server): RedirectResponse
    {
        $connector = app(ServerConnector::class);

        // For the admin node, generate stats locally (no signed HTTP required).
        // This allows the admin node to have a real "health/config" view even when
        // CLUSTER_API_TOKEN is not set locally.
        if ($server->is_admin_node && config('cluster.node_role') === 'admin') {
            try {
                $payload = app(InternalClusterController::class)
                    ->stats(app(StripeBillingConfigService::class))
                    ->getData(true);

                $ok = (bool) ($payload['success'] ?? false);
                $stats = $payload['stats'] ?? null;

                if (!$ok || !is_array($stats)) {
                    return back()->with('error', 'Failed to generate local stats payload.');
                }

                $this->storeNodeStats($server, $stats);
                if ($server->health_status === 'unreachable') {
                    $server->update(['health_status' => 'healthy']);
                }

                return back()->with('success', 'Local stats refreshed.');
            } catch (\Throwable $e) {
                return back()->with('error', 'Failed to refresh local stats: ' . $e->getMessage());
            }
        }

        try {
            $response = $connector->getFromNode($server, '/api/internal/stats');

            if ($response->successful() && $response->json('success')) {
                $this->storeNodeStats($server, $response->json('stats', []));

                // If the node was previously marked unreachable and it's responding again,
                // clear it back to healthy. (Don't override other admin-managed states.)
                if ($server->health_status === 'unreachable') {
                    $server->update(['health_status' => 'healthy']);
                }
                return back()->with('success', 'Stats refreshed.');
            }

            $errorMsg = 'Failed to fetch stats: ' . ($response->json('message') ?? 'unknown');
            if ($response->json('debug')) {
                $errorMsg .= ' | Debug: ' . json_encode($response->json('debug'));
            }
            return back()->with('error', $errorMsg);
        } catch (\Throwable $e) {
            // Connection-level failures (timeouts, DNS, refused) imply the node is unreachable.
            $server->update(['health_status' => 'unreachable']);
            return back()->with('error', 'Could not connect to server: ' . $e->getMessage());
        }
    }

    /**
     * Fetch per-gym stats from a server node (on-demand).
     */
    public function fetchGymStats(ServerNode $server): RedirectResponse
    {
        $connector = app(ServerConnector::class);

        // Get UUIDs of gyms assigned to this node.
        $gymUuids = $server->gyms()->pluck('uuid')->toArray();

        if (empty($gymUuids)) {
            return back()->with('info', 'No gyms hosted on this server.');
        }

        try {
            $response = $connector->postToNode($server, '/api/internal/gym-stats', [
                'gym_uuids' => $gymUuids,
            ]);

            if ($response->successful() && $response->json('success')) {
                // Merge the gym stats into the existing stats blob.
                $currentStats = $server->stats ?? [];
                $currentStats['gym_stats'] = $response->json('gym_stats', []);
                $server->update(['stats' => $currentStats]);

                return back()->with('success', 'Per-gym stats refreshed.');
            }

            return back()->with('error', 'Failed to fetch gym stats: ' . ($response->json('message') ?? 'unknown'));
        } catch (\Throwable $e) {
            return back()->with('error', 'Could not connect to server: ' . $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildHeartbeatMeta(ServerNode $node, int $heartbeatInterval, int $staleAfter): array
    {
        $lastResponseAt = $node->last_heartbeat_at;
        $secondsSince = null;
        $lagSeconds = null;
        $nextDueIn = null;
        $isCurrent = false;
        $isStale = false;

        if ($lastResponseAt instanceof CarbonInterface) {
            $secondsSince = $lastResponseAt->diffInSeconds(now());
            $lagSeconds = max(0, $secondsSince - $heartbeatInterval);
            $nextDueIn = max(0, $heartbeatInterval - $secondsSince);
            $isCurrent = $secondsSince <= $heartbeatInterval;
            $isStale = $secondsSince > $staleAfter;
        } else {
            $isStale = true;
        }

        return [
            'last_response_at' => $lastResponseAt,
            'seconds_since' => $secondsSince,
            'lag_seconds' => $lagSeconds,
            'next_due_in' => $nextDueIn,
            'is_current' => $isCurrent,
            'is_stale' => $isStale,
            'graph' => $this->buildStatusGraph($node, $heartbeatInterval),
        ];
    }

    /**
     * Build a 60-minute availability graph (12 x 5-minute segments).
     *
     * Returns 1 for "responding", 0 for "down/stale".
     * Uses heartbeat_samples when available; otherwise falls back to a conservative
     * approximation around last_heartbeat_at so a single fresh heartbeat does not
     * paint the entire graph green.
     *
     * @return array<int, int>
     */
    private function buildStatusGraph(ServerNode $node, int $heartbeatInterval): array
    {
        $points = [];
        $segmentCount = 12;
        $minutesPerSegment = 5;
        $now = now();
        $outages = collect($node->outages ?? []);
        $samples = $this->extractHeartbeatSamples($node);
        $lastResponseAt = $node->last_heartbeat_at;

        for ($i = 0; $i < $segmentCount; $i++) {
            $segmentEnd = $now->copy()->subMinutes(($segmentCount - 1 - $i) * $minutesPerSegment);
            $segmentStart = $segmentEnd->copy()->subMinutes($minutesPerSegment);

            $isInOutage = $outages->contains(function ($outage) use ($segmentEnd): bool {
                $startedAt = $outage->started_at ?? null;
                $resolvedAt = $outage->resolved_at ?? null;
                if (!$startedAt) {
                    return false;
                }

                return $startedAt->lte($segmentEnd) && ($resolvedAt === null || $resolvedAt->gt($segmentEnd));
            });

            if ($isInOutage) {
                $points[] = 0;
                continue;
            }

            if ($samples->isNotEmpty()) {
                $hasSampleInSegment = $samples->contains(function (CarbonInterface $sampleAt) use ($segmentStart, $segmentEnd): bool {
                    return $sampleAt->gt($segmentStart) && $sampleAt->lte($segmentEnd);
                });

                $points[] = $hasSampleInSegment ? 1 : 0;
                continue;
            }

            if (!$lastResponseAt instanceof CarbonInterface) {
                $points[] = 0;
                continue;
            }

            $responseWindowStart = $lastResponseAt->copy()->subSeconds($heartbeatInterval);
            $responseWindowEnd = $lastResponseAt->copy()->addSeconds($heartbeatInterval);
            $isNearLastResponse = $segmentEnd->gte($responseWindowStart) && $segmentEnd->lte($responseWindowEnd);

            $points[] = $isNearLastResponse ? 1 : 0;
        }

        return $points;
    }

    /**
     * @return \Illuminate\Support\Collection<int, CarbonInterface>
     */
    private function extractHeartbeatSamples(ServerNode $node): Collection
    {
        $rawSamples = data_get($node->stats, 'heartbeat_samples', []);
        if (!is_array($rawSamples)) {
            return collect();
        }

        return collect($rawSamples)
            ->map(function (mixed $value): ?CarbonInterface {
                try {
                    if (is_numeric($value)) {
                        $timestamp = (int) $value;
                        if ($timestamp <= 0) {
                            return null;
                        }

                        return Carbon::createFromTimestamp($timestamp, date_default_timezone_get());
                    }

                    if (is_string($value) && trim($value) !== '') {
                        return Carbon::parse($value);
                    }
                } catch (\Throwable) {
                    return null;
                }

                return null;
            })
            ->filter(fn (?CarbonInterface $value): bool => $value instanceof CarbonInterface)
            ->sortBy(fn (CarbonInterface $value): int => $value->getTimestamp())
            ->values();
    }

    /**
     * Persist non-heartbeat stats from manual/admin-side polling without changing last_heartbeat_at.
     *
     * @param array<string, mixed> $stats
     */
    private function storeNodeStats(ServerNode $node, array $stats): void
    {
        $node->update([
            'stats' => array_merge($node->stats ?? [], $stats),
        ]);
    }

    /**
     * Attempt to auto-repair Cloudflare node routing for a client node.
     *
     * Strategy:
     * 1) enforce direct DNS-only A for the node hostname
     * 2) remove stale node-level custom hostname records (they can stay pending and shadow traffic)
     *
     * @return array{attempted: bool, success?: bool, action?: string, message?: string}
     */
    private function attemptCloudflareNodeOriginRepair(ServerNode $server): array
    {
        $cloudflare = app(CloudflareSaasService::class);
        if (!$cloudflare->isEnabled()) {
            return ['attempted' => false];
        }

        $host = parse_url((string) $server->url, PHP_URL_HOST);
        if (!is_string($host) || trim($host) === '') {
            return ['attempted' => false];
        }

        $baseDomain = strtolower(trim($cloudflare->baseDomain(), '.'));
        $normalizedHost = strtolower(trim($host, '.'));
        if ($baseDomain === '') {
            return ['attempted' => false];
        }

        $suffix = '.' . $baseDomain;
        if (!str_ends_with($normalizedHost, $suffix)) {
            return ['attempted' => false];
        }

        $subdomain = trim(substr($normalizedHost, 0, -strlen($suffix)), '.');
        if ($subdomain === '' || str_starts_with($subdomain, 'origin-')) {
            return ['attempted' => false];
        }

        $launch = ServerNodeLaunch::query()
            ->where('server_node_id', $server->id)
            ->latest('id')
            ->first(['id', 'cloudflare_hostname_id', 'vultr_instance_ip']);

        if (!$launch) {
            return [
                'attempted' => true,
                'success' => false,
                'message' => 'No launch record was found for this node, so Cloudflare node routing repair could not run.',
            ];
        }

        $originIp = trim((string) $launch->vultr_instance_ip);
        if (!filter_var($originIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return [
                'attempted' => true,
                'success' => false,
                'message' => 'Launch record has no valid public IPv4 address for Cloudflare node routing repair.',
            ];
        }

        $directDns = $cloudflare->upsertPublicDnsARecord($normalizedHost, $originIp, false);
        if (!(bool) ($directDns['success'] ?? false)) {
            return [
                'attempted' => true,
                'success' => false,
                'action' => 'upsert_direct_dns',
                'message' => (string) ($directDns['message'] ?? 'Cloudflare direct node DNS routing failed.'),
            ];
        }

        $action = 'dns_enforced';
        $hostnameId = trim((string) $launch->cloudflare_hostname_id);
        if ($hostnameId !== '') {
            $delete = $cloudflare->deleteCustomHostname($hostnameId);
            if (!(bool) ($delete['success'] ?? false)) {
                $message = (string) ($delete['message'] ?? 'Cloudflare custom hostname delete failed.');
                $lower = mb_strtolower($message);
                $notFound = str_contains($lower, 'not found') || str_contains($lower, 'invalid hostname id');
                if (!$notFound) {
                    return [
                        'attempted' => true,
                        'success' => false,
                        'action' => 'delete',
                        'message' => $message,
                    ];
                }
            }

            $launch->cloudflare_hostname_id = null;
            $launch->save();
            $action = 'dns_enforced_and_hostname_removed';
        } else {
            // Best-effort cleanup for stale node custom-hostname records not linked in launch metadata.
            $deleteBySubdomain = $cloudflare->deleteCustomHostnameBySubdomain($subdomain);
            if (!(bool) ($deleteBySubdomain['success'] ?? false)) {
                return [
                    'attempted' => true,
                    'success' => false,
                    'action' => 'delete_by_subdomain',
                    'message' => (string) ($deleteBySubdomain['message'] ?? 'Cloudflare custom hostname cleanup by subdomain failed.'),
                ];
            }
        }

        return [
            'attempted' => true,
            'success' => true,
            'action' => $action,
        ];
    }

    /**
     * @param array{attempted: bool, success?: bool, action?: string, message?: string, hostname_id?: string|null} $cloudflareRepair
     */
    private function cloudflareRepairNotice(array $cloudflareRepair): ?string
    {
        if (($cloudflareRepair['attempted'] ?? false) !== true) {
            return null;
        }

        if (($cloudflareRepair['success'] ?? false) === true) {
            $action = (string) ($cloudflareRepair['action'] ?? '');
            if (in_array($action, ['updated', 'created', 'recreated', 'dns_enforced', 'dns_enforced_and_hostname_removed'], true)) {
                return 'Cloudflare node-origin routing was auto-repaired during verification.';
            }

            return null;
        }

        $message = trim((string) ($cloudflareRepair['message'] ?? 'Cloudflare node-origin auto-repair failed.'));
        return $message !== '' ? $message : 'Cloudflare node-origin auto-repair failed.';
    }

    /**
     * Attempt to auto-repair NodePanel ingress routing and SSL for a client node.
     *
     * @return array{attempted: bool, success?: bool, action?: string, message?: string}
     */
    private function attemptNodePanelIngressRepair(ServerNode $server): array
    {
        if ($server->is_admin_node) {
            return ['attempted' => false];
        }

        $cloudflare = app(CloudflareSaasService::class);
        if (!$cloudflare->isEnabled()) {
            return ['attempted' => false];
        }

        $configService = app(ServerNodeLaunchConfigService::class);
        $nodePanelBaseUrl = $configService->nodePanelBaseUrl();
        $nodePanelToken = $configService->nodePanelApiToken();
        if ($nodePanelBaseUrl === '' || $nodePanelToken === '') {
            return ['attempted' => false];
        }

        $host = parse_url((string) $server->url, PHP_URL_HOST);
        if (!is_string($host) || trim($host) === '') {
            return ['attempted' => false];
        }

        $baseDomain = strtolower(trim($cloudflare->baseDomain(), '.'));
        $normalizedHost = strtolower(trim($host, '.'));
        if ($baseDomain === '') {
            return ['attempted' => false];
        }

        $suffix = '.' . $baseDomain;
        if (!str_ends_with($normalizedHost, $suffix)) {
            return ['attempted' => false];
        }

        $subdomain = trim(substr($normalizedHost, 0, -strlen($suffix)), '.');
        if ($subdomain === '' || str_starts_with($subdomain, 'origin-')) {
            return ['attempted' => false];
        }

        $launch = ServerNodeLaunch::query()
            ->where('server_node_id', $server->id)
            ->latest('id')
            ->first([
                'id',
                'uuid',
                'nodepanel_site_id',
                'vultr_instance_ip',
            ]);

        if (!$launch) {
            return [
                'attempted' => true,
                'success' => false,
                'message' => 'No launch record was found for this node, so NodePanel ingress repair could not run.',
            ];
        }

        $siteId = trim((string) ($launch->nodepanel_site_id ?? ''));
        if ($siteId === '') {
            return [
                'attempted' => true,
                'success' => false,
                'message' => 'Launch record is missing the NodePanel site ID required for ingress repair.',
            ];
        }

        $originIp = trim((string) ($launch->vultr_instance_ip ?? ''));
        if (!filter_var($originIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return [
                'attempted' => true,
                'success' => false,
                'message' => 'Launch record has no valid public IPv4 address for ingress repair.',
            ];
        }

        $nodeHostname = $normalizedHost;
        $originHostname = strtolower(trim($cloudflare->hostnameForSubdomain('origin-' . $subdomain), '.'));
        $wildcardHostname = '*.' . $baseDomain;

        $nodeDns = $cloudflare->upsertPublicDnsARecord($nodeHostname, $originIp, false);
        if (!(bool) ($nodeDns['success'] ?? false)) {
            return [
                'attempted' => true,
                'success' => false,
                'action' => 'dns_node',
                'message' => (string) ($nodeDns['message'] ?? 'Cloudflare node DNS routing update failed.'),
            ];
        }

        $originDns = $cloudflare->upsertPublicDnsARecord($originHostname, $originIp, true);
        if (!(bool) ($originDns['success'] ?? false)) {
            return [
                'attempted' => true,
                'success' => false,
                'action' => 'dns_origin',
                'message' => (string) ($originDns['message'] ?? 'Cloudflare managed origin DNS routing update failed.'),
            ];
        }

        try {
            app(NodePanelIngressService::class)->ensureIngress(
                baseUrl: $nodePanelBaseUrl,
                apiToken: $nodePanelToken,
                siteId: $siteId,
                nodeHostname: $nodeHostname,
                originHostname: $originHostname,
                wildcardHostname: $wildcardHostname,
                idempotencyKeyPrefix: 'gsl-' . $launch->uuid . '-verify-repair-' . now()->format('YmdHis'),
                tlsCoverageProbe: fn (array $hosts): array => app(NodeTlsCoverageService::class)->uncoveredHosts(
                    hosts: $hosts,
                    sshHost: $originIp,
                    sshUsername: $configService->bootstrapSshUsername(),
                    sshPrivateKey: $configService->bootstrapSshPrivateKey(),
                ),
            );
        } catch (\Throwable $e) {
            return [
                'attempted' => true,
                'success' => false,
                'action' => 'nodepanel_api',
                'message' => mb_substr($e->getMessage(), 0, 260),
            ];
        }

        return [
            'attempted' => true,
            'success' => true,
            'action' => 'repaired',
        ];
    }

    /**
     * @param array{attempted: bool, success?: bool, action?: string, message?: string} $ingressRepair
     */
    private function nodePanelIngressRepairNotice(array $ingressRepair): ?string
    {
        if (($ingressRepair['attempted'] ?? false) !== true) {
            return null;
        }

        if (($ingressRepair['success'] ?? false) === true) {
            return 'NodePanel ingress hostnames and SSL were auto-repaired during verification.';
        }

        $message = trim((string) ($ingressRepair['message'] ?? 'NodePanel ingress auto-repair failed.'));
        return $message !== '' ? 'NodePanel ingress auto-repair failed: ' . $message : 'NodePanel ingress auto-repair failed.';
    }

    private function isClusterRegistryBootstrapFailureMessage(?string $message): bool
    {
        if (!is_string($message) || trim($message) === '') {
            return false;
        }

        $normalized = mb_strtolower($message);

        return str_contains($normalized, 'current node is not registered in server_nodes')
            || str_contains($normalized, 'admin node is not configured in server_nodes');
    }

    /**
     * @return array{
     *   attempted: bool,
     *   success?: bool,
     *   action?: string,
     *   message?: string,
     *   manual_repair?: array<string, mixed>
     * }
     */
    private function attemptClusterRuntimeRegistryRepair(ServerNode $server): array
    {
        if ($server->is_admin_node) {
            return ['attempted' => false];
        }

        $serverToken = $this->decryptedServerToken($server);
        if (!is_string($serverToken) || trim($serverToken) === '') {
            return [
                'attempted' => true,
                'success' => false,
                'message' => 'Node API token could not be decrypted, so runtime registry repair could not run.',
            ];
        }

        $adminNode = $this->resolveAdminNodeForRuntimeRepair();
        if (!$adminNode instanceof ServerNode) {
            return [
                'attempted' => true,
                'success' => false,
                'message' => 'cluster.admin_node_uuid is missing or does not resolve to an admin node in server_nodes; runtime registry repair could not run.',
            ];
        }

        $adminUrl = rtrim(trim((string) $adminNode->url), '/');
        if ($adminUrl === '') {
            return [
                'attempted' => true,
                'success' => false,
                'message' => 'Admin node URL is missing in server_nodes; runtime registry repair could not run.',
            ];
        }

        $nodeUrl = rtrim(trim((string) $server->url), '/');
        if ($nodeUrl === '') {
            return [
                'attempted' => true,
                'success' => false,
                'message' => 'Node URL is missing in server_nodes; runtime registry repair could not run.',
            ];
        }

        $launch = ServerNodeLaunch::query()
            ->where('server_node_id', $server->id)
            ->latest('id')
            ->first(['id', 'request_payload', 'state_payload', 'vultr_instance_ip']);

        if (!$launch) {
            return [
                'attempted' => true,
                'success' => false,
                'message' => 'No launch record was found for this node, so runtime registry repair could not run.',
            ];
        }

        $sshHost = trim((string) ($launch->vultr_instance_ip ?? ''));
        if (!filter_var($sshHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return [
                'attempted' => true,
                'success' => false,
                'message' => 'Launch record has no valid public IPv4 address for runtime registry repair.',
            ];
        }

        $configService = app(ServerNodeLaunchConfigService::class);
        $sshUsername = trim((string) $configService->bootstrapSshUsername());
        $sshPrivateKey = trim((string) $configService->bootstrapSshPrivateKey());
        if ($sshUsername === '' || $sshPrivateKey === '') {
            return [
                'attempted' => true,
                'success' => false,
                'message' => 'Bootstrap SSH credentials are not configured; runtime registry repair could not run.',
            ];
        }

        $webappPathCandidates = $this->resolveRuntimeRepairWebappPathCandidates($launch, $server);
        if ($webappPathCandidates === []) {
            return [
                'attempted' => true,
                'success' => false,
                'message' => 'No candidate web app paths were available for runtime registry repair.',
            ];
        }

        if (!function_exists('proc_open')) {
            return [
                'attempted' => true,
                'success' => false,
                'action' => 'manual_required',
                'message' => 'Automatic runtime registry repair is unavailable on this admin runtime because proc_open is disabled. Run the manual repair command bundle on the client node shell.',
                'manual_repair' => $this->buildClusterRuntimeRegistryManualRepairGuide(
                    launch: $launch,
                    server: $server,
                    nodeUrl: $nodeUrl,
                    adminNodeUuid: (string) $adminNode->uuid,
                    adminUrl: $adminUrl,
                    sshHost: $sshHost,
                    sshUsername: $sshUsername,
                ),
            ];
        }

        try {
            $command = $this->buildRemoteClusterRuntimeRegistryRepairCommand(
                webappPathCandidates: $webappPathCandidates,
                nodeId: (string) $server->uuid,
                nodeUrl: $nodeUrl,
                nodeToken: $serverToken,
                adminNodeUuid: (string) $adminNode->uuid,
                adminUrl: $adminUrl,
            );

            app(NodeBootstrapSshService::class)->runScript(
                host: $sshHost,
                username: $sshUsername,
                privateKey: $sshPrivateKey,
                script: $command,
                timeoutSeconds: 900,
            );

            return [
                'attempted' => true,
                'success' => true,
                'action' => 'repaired',
            ];
        } catch (\Throwable $e) {
            return [
                'attempted' => true,
                'success' => false,
                'action' => 'repair_failed',
                'message' => mb_substr($e->getMessage(), 0, 260),
            ];
        }
    }

    /**
     * @param array{
     *   attempted: bool,
     *   success?: bool,
     *   action?: string,
     *   message?: string,
     *   manual_repair?: array<string, mixed>
     * } $registryRepair
     */
    private function clusterRuntimeRegistryRepairNotice(array $registryRepair): ?string
    {
        if (($registryRepair['attempted'] ?? false) !== true) {
            return null;
        }

        if (($registryRepair['success'] ?? false) === true) {
            return 'Cluster runtime registry metadata was auto-repaired during verification.';
        }

        if (($registryRepair['action'] ?? null) === 'manual_required') {
            return 'Cluster runtime registry auto-repair requires manual execution on the client node shell (proc_open is disabled on this admin runtime).';
        }

        $message = trim((string) ($registryRepair['message'] ?? 'Cluster runtime registry auto-repair failed.'));
        return $message !== '' ? 'Cluster runtime registry auto-repair failed: ' . $message : 'Cluster runtime registry auto-repair failed.';
    }

    private function resolveAdminNodeForRuntimeRepair(): ?ServerNode
    {
        $adminUuid = trim((string) config('cluster.admin_node_uuid', ''));
        if ($adminUuid === '') {
            return null;
        }

        return ServerNode::query()
            ->where('uuid', $adminUuid)
            ->where('is_admin_node', true)
            ->first(['id', 'uuid', 'url', 'is_admin_node']);
    }

    /**
     * @return array<int, string>
     */
    private function resolveRuntimeRepairWebappPathCandidates(ServerNodeLaunch $launch, ServerNode $server): array
    {
        $candidates = [];

        $statePath = trim((string) data_get($launch->state_payload, 'runtime.webapp.path', ''));
        if ($statePath !== '') {
            $candidates[] = $statePath;
        }

        $requestedSubdomain = trim((string) data_get($launch->request_payload, 'node_subdomain', ''));
        if ($requestedSubdomain === '') {
            $host = trim((string) parse_url((string) $server->url, PHP_URL_HOST));
            if ($host !== '') {
                $requestedSubdomain = explode('.', $host)[0] ?? '';
            }
        }

        if ($requestedSubdomain !== '') {
            $normalized = preg_replace('/[^a-zA-Z0-9\\-_]/', '', $requestedSubdomain) ?? '';
            $normalized = trim((string) $normalized);
            if ($normalized !== '') {
                $candidates[] = '/home/' . $normalized . '/webapps/' . $normalized;
                $candidates[] = '/home/gym' . strtolower($normalized) . '/webapps/gym-node-' . strtolower($normalized);
            }
        }

        return array_values(array_unique(array_filter($candidates, static fn ($path): bool => trim((string) $path) !== '')));
    }

    /**
     * @return array<string, mixed>
     */
    private function buildClusterRuntimeRegistryManualRepairGuide(
        ServerNodeLaunch $launch,
        ServerNode $server,
        string $nodeUrl,
        string $adminNodeUuid,
        string $adminUrl,
        string $sshHost,
        string $sshUsername,
    ): array {
        $webappPathCandidates = $this->resolveRuntimeRepairWebappPathCandidates($launch, $server);

        $adminScriptCommand = 'bash ./cluster-fix-node-configs.sh --manual --node-uuid=' . escapeshellarg((string) $server->uuid);

        return [
            'reason' => 'proc_open_disabled_on_admin_runtime',
            'node_uuid' => (string) $server->uuid,
            'node_url' => $nodeUrl,
            'admin_node_uuid' => $adminNodeUuid,
            'admin_url' => $adminUrl,
            'ssh' => [
                'host' => $sshHost,
                'username' => $sshUsername,
            ],
            'webapp_path_candidates' => $webappPathCandidates,
            'commands' => [
                'run_on_node_shell' => '',
                'run_on_admin_shell' => $adminScriptCommand,
            ],
        ];
    }

    /**
     * @param array<int, string> $webappPathCandidates
     */
    private function buildRemoteClusterRuntimeRegistryRepairCommand(
        array $webappPathCandidates,
        string $nodeId,
        string $nodeUrl,
        string $nodeToken,
        string $adminNodeUuid,
        string $adminUrl,
    ): string {
        if ($webappPathCandidates === []) {
            throw new \RuntimeException('No web app path candidates were provided for runtime registry repair.');
        }

        $candidateList = implode(' ', array_map(
            static fn (string $path): string => escapeshellarg($path),
            $webappPathCandidates
        ));

        return implode("\n", [
            'set -euo pipefail',
            'MIN_REQUIRED_PHP="8.2"',
            'PHP_BIN=""',
            'for BIN in php85 php8.5 php84 php8.4 php83 php8.3 php82 php8.2 php; do',
            '  command -v "$BIN" >/dev/null 2>&1 || continue',
            '  VER="$($BIN -r \'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;\' 2>/dev/null || true)"',
            '  [ -n "$VER" ] || continue',
            '  if [ "$(printf \'%s\n%s\n\' "$MIN_REQUIRED_PHP" "$VER" | sort -V | head -n1)" = "$MIN_REQUIRED_PHP" ]; then',
            '    PHP_BIN="$BIN"',
            '    break',
            '  fi',
            'done',
            'if [ -z "$PHP_BIN" ]; then PHP_BIN="php"; fi',
            'APP_PATH=""',
            'EXPECTED_APP_URL=' . escapeshellarg($nodeUrl),
            'for CANDIDATE in ' . $candidateList . '; do',
            '  if [ -d "$CANDIDATE" ] && [ -f "$CANDIDATE/artisan" ]; then APP_PATH="$CANDIDATE"; break; fi',
            'done',
            'if [ -z "$APP_PATH" ] && [ -n "$EXPECTED_APP_URL" ]; then',
            '  for CANDIDATE in /home/*/webapps/*; do',
            '    [ -d "$CANDIDATE" ] || continue',
            '    [ -f "$CANDIDATE/artisan" ] || continue',
            '    [ -f "$CANDIDATE/.env" ] || continue',
            "    CURRENT_APP_URL=\$(sed -n 's/^APP_URL=//p' \"\$CANDIDATE/.env\" | head -n1)",
            '    CURRENT_APP_URL="${CURRENT_APP_URL%\"}"',
            '    CURRENT_APP_URL="${CURRENT_APP_URL#\"}"',
            "    CURRENT_APP_URL=\${CURRENT_APP_URL%\'}",
            "    CURRENT_APP_URL=\${CURRENT_APP_URL#\'}",
            '    if [ "$CURRENT_APP_URL" = "$EXPECTED_APP_URL" ]; then APP_PATH="$CANDIDATE"; break; fi',
            '  done',
            'fi',
            'if [ -z "$APP_PATH" ]; then',
            '  for CANDIDATE in /home/*/webapps/*; do',
            '    if [ -d "$CANDIDATE" ] && [ -f "$CANDIDATE/artisan" ]; then APP_PATH="$CANDIDATE"; break; fi',
            '  done',
            'fi',
            'if [ -z "$APP_PATH" ]; then echo "Unable to locate NodePanel site path with artisan for runtime registry repair." >&2; exit 1; fi',
            'for ATTEMPT in $(seq 1 120); do',
            '  if [ -f "$APP_PATH/vendor/autoload.php" ]; then break; fi',
            '  sleep 5',
            'done',
            'if [ ! -f "$APP_PATH/vendor/autoload.php" ]; then echo "Unable to locate NodePanel site path with artisan+vendor for runtime registry repair." >&2; exit 1; fi',
            'cd "$APP_PATH"',
            '"$PHP_BIN" artisan cluster:sync-runtime-registry'
                . ' --node-id=' . escapeshellarg($nodeId)
                . ' --node-url=' . escapeshellarg($nodeUrl)
                . ' --node-token=' . escapeshellarg($nodeToken)
                . ' --admin-node-uuid=' . escapeshellarg($adminNodeUuid)
                . ' --admin-url=' . escapeshellarg($adminUrl)
                . ' --json',
            '"$PHP_BIN" artisan optimize:clear >/dev/null 2>&1 || true',
            'rm -f bootstrap/cache/config.php bootstrap/cache/routes-v7.php bootstrap/cache/packages.php bootstrap/cache/services.php 2>/dev/null || true',
        ]);
    }

    private function combineVerifyNotices(?string ...$notices): ?string
    {
        $parts = [];
        foreach ($notices as $notice) {
            if (!is_string($notice) || trim($notice) === '') {
                continue;
            }

            $parts[] = trim($notice);
        }

        if ($parts === []) {
            return null;
        }

        return implode(' ', array_values(array_unique($parts)));
    }

    /**
     * Ensure node public hostname has an explicit DNS-only A record to latest launch IP.
     *
     * @return array{attempted: bool, success?: bool, action?: string, message?: string}
     */
    private function attemptEnsureNodeDirectDnsRouting(ServerNode $server): array
    {
        $cloudflare = app(CloudflareSaasService::class);
        if (!$cloudflare->isEnabled()) {
            return ['attempted' => false];
        }

        $host = parse_url((string) $server->url, PHP_URL_HOST);
        if (!is_string($host) || trim($host) === '') {
            return ['attempted' => false];
        }

        $normalizedHost = strtolower(trim($host, '.'));
        $baseDomain = strtolower(trim($cloudflare->baseDomain(), '.'));
        if ($normalizedHost === '' || $baseDomain === '') {
            return ['attempted' => false];
        }

        $suffix = '.' . $baseDomain;
        if (!str_ends_with($normalizedHost, $suffix)) {
            return ['attempted' => false];
        }

        $launch = ServerNodeLaunch::query()
            ->where('server_node_id', $server->id)
            ->latest('id')
            ->first(['id', 'vultr_instance_ip']);

        if (!$launch) {
            return [
                'attempted' => true,
                'success' => false,
                'message' => 'No launch record was found for this node.',
            ];
        }

        $originIp = trim((string) $launch->vultr_instance_ip);
        if (!filter_var($originIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return [
                'attempted' => true,
                'success' => false,
                'message' => 'Launch record has no valid public IPv4 address.',
            ];
        }

        $result = $cloudflare->upsertPublicDnsARecord($normalizedHost, $originIp, false);
        if (!($result['success'] ?? false)) {
            return [
                'attempted' => true,
                'success' => false,
                'action' => 'upsert',
                'message' => (string) ($result['message'] ?? 'Failed to enforce node DNS routing.'),
            ];
        }

        return [
            'attempted' => true,
            'success' => true,
            'action' => 'upserted',
        ];
    }

    private function serverTokenHashHint(ServerNode $server): ?string
    {
        $plain = $this->decryptedServerToken($server);
        if ($plain === null || $plain === '') {
            return null;
        }

        return hash('sha256', $plain);
    }

    private function decryptedServerToken(ServerNode $server): ?string
    {
        if (!is_string($server->api_token_encrypted) || trim($server->api_token_encrypted) === '') {
            return null;
        }

        try {
            $plain = (string) decrypt($server->api_token_encrypted);
            return $plain !== '' ? $plain : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function signedPingWithToken(string $baseUrl, string $nodeId, string $token, ?string $hostHeader = null): array
    {
        $path = '/api/internal/ping';
        $timestamp = (string) time();
        $nonce = Str::random(32);
        $payload = implode('.', ['GET', $path, hash('sha256', ''), $timestamp, $nonce]);
        $signature = hash_hmac('sha256', $payload, $token);
        $headers = [
            ServerConnector::NODE_ID_HEADER => $nodeId,
            ServerConnector::TIMESTAMP_HEADER => $timestamp,
            ServerConnector::NONCE_HEADER => $nonce,
            ServerConnector::SIGNATURE_HEADER => $signature,
            'X-Nonce' => $nonce,
        ];
        if (is_string($hostHeader) && trim($hostHeader) !== '') {
            $headers['Host'] = trim($hostHeader);
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->timeout(15)
                ->connectTimeout(8)
                ->withHeaders($headers)
                ->get(rtrim($baseUrl, '/') . $path, ['__cn' => $nonce, 'cn' => $nonce]);

            return [
                'status' => $response->status(),
                'success' => $response->successful(),
                'message' => $response->json('message'),
                'node_id' => $response->json('node_id'),
                'body_excerpt' => $this->makeBodyExcerpt($response->body()),
            ];
        } catch (\Throwable $e) {
            return [
                'status' => null,
                'success' => false,
                'message' => 'probe_failed',
                'error' => mb_substr($e->getMessage(), 0, 220),
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function unsignedHealthProbe(string $url): array
    {
        try {
            $response = Http::timeout(10)->connectTimeout(5)->get($url);

            return [
                'status' => $response->status(),
                'body_excerpt' => $this->makeBodyExcerpt($response->body()),
            ];
        } catch (\Throwable $e) {
            return [
                'status' => null,
                'error' => mb_substr($e->getMessage(), 0, 220),
            ];
        }
    }

    private function makeBodyExcerpt(?string $body, int $limit = 180): string
    {
        $normalized = preg_replace('/\s+/', ' ', trim((string) $body)) ?? '';
        return mb_substr($normalized, 0, $limit);
    }

    /**
     * Build a UI-facing diagnostic snapshot that can be copied from the server detail page.
     *
     * @param array<string, mixed> $heartbeatMeta
     * @param mixed $monitorLastResult
     * @return array<string, mixed>
     */
    private function buildUiDiagnosticPayload(
        ServerNode $server,
        array $heartbeatMeta,
        int $heartbeatInterval,
        int $staleAfter,
        ?CarbonInterface $monitorLastRunAt,
        mixed $monitorLastResult,
        mixed $activeOutage,
        mixed $recentOutages,
    ): array {
        $now = now();
        $stats = is_array($server->stats) ? $server->stats : [];
        $statsKeys = array_keys($stats);
        sort($statsKeys);

        $recentOutageItems = collect($recentOutages)
            ->take(5)
            ->map(function ($outage): array {
                return [
                    'id' => $outage->id ?? null,
                    'active' => (bool) ($outage->active ?? false),
                    'started_at' => optional($outage->started_at)->toIso8601String(),
                    'last_alert_sent_at' => optional($outage->last_alert_sent_at)->toIso8601String(),
                    'resolved_at' => optional($outage->resolved_at)->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        $isMonitorEligible = !$server->is_admin_node
            && $server->status === 'active'
            && $server->health_status !== 'draining';

        $isStale = (bool) ($heartbeatMeta['is_stale'] ?? false);

        return [
            'generated_at' => $now->toIso8601String(),
            'how_to_run_cli_diagnostic' => [
                'run_on' => 'main/admin node shell',
                'preferred' => sprintf('php artisan cluster:diagnose-node %s --json', $server->uuid),
                'alternate' => sprintf('php artisan cluster:diagnose-node %d --json', $server->id),
            ],
            'runtime' => [
                'app_env' => (string) config('app.env'),
                'app_url' => (string) config('app.url'),
                'cluster_node_role' => (string) config('cluster.node_role'),
                'cluster_node_id' => (string) (config('cluster.node_id') ?? ''),
                'cluster_admin_url' => (string) config('cluster.admin_url'),
                'cache_store' => (string) config('cache.default'),
                'cache_prefix' => (string) config('cache.prefix'),
                'heartbeat_interval_seconds' => $heartbeatInterval,
                'heartbeat_stale_after_seconds' => $staleAfter,
            ],
            'node_record' => [
                'id' => $server->id,
                'uuid' => $server->uuid,
                'name' => $server->name,
                'url' => $server->url,
                'region' => $server->region,
                'is_admin_node' => (bool) $server->is_admin_node,
                'status' => $server->status,
                'health_status' => $server->health_status,
                'last_heartbeat_at' => $server->last_heartbeat_at?->toIso8601String(),
            ],
            'heartbeat_view_model' => [
                'seconds_since' => $heartbeatMeta['seconds_since'] ?? null,
                'lag_seconds' => $heartbeatMeta['lag_seconds'] ?? null,
                'next_due_in' => $heartbeatMeta['next_due_in'] ?? null,
                'is_current' => (bool) ($heartbeatMeta['is_current'] ?? false),
                'is_stale' => $isStale,
                'expected_active_outage_when_stale' => $isMonitorEligible && $isStale,
            ],
            'monitor' => [
                'last_run_at' => $monitorLastRunAt?->toIso8601String(),
                'last_run_age_seconds' => $monitorLastRunAt?->diffInSeconds($now),
                'last_result' => is_array($monitorLastResult) ? $monitorLastResult : null,
                'eligible_for_monitor_scope' => $isMonitorEligible,
            ],
            'outages' => [
                'table_present' => Schema::hasTable('server_node_outages'),
                'active_outage_on_view' => $activeOutage ? [
                    'id' => $activeOutage->id,
                    'started_at' => optional($activeOutage->started_at)->toIso8601String(),
                    'last_alert_sent_at' => optional($activeOutage->last_alert_sent_at)->toIso8601String(),
                ] : null,
                'recent' => $recentOutageItems,
            ],
            'stats_summary' => [
                'present' => $stats !== [],
                'key_count' => count($statsKeys),
                'keys' => $statsKeys,
                'stats_version' => $stats['version'] ?? null,
                'stats_timestamp' => $stats['timestamp'] ?? null,
                'tenant_count' => $stats['tenant_count'] ?? null,
            ],
        ];
    }
}
