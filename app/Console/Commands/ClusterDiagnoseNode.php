<?php

namespace App\Console\Commands;

use App\Models\ServerNode;
use App\Models\ServerNodeOutage;
use App\Services\ServerConnector;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ClusterDiagnoseNode extends Command
{
    protected $signature = 'cluster:diagnose-node
        {node : Server node ID or UUID}
        {--skip-remote : Skip signed /api/internal/ping and /api/internal/stats checks}
        {--json : Output JSON only}';

    protected $description = 'Print a copy/paste cluster diagnostic report for a specific server node';

    public function handle(ServerConnector $connector): int
    {
        $nodeIdentifier = trim((string) $this->argument('node'));
        $node = $this->resolveNode($nodeIdentifier);

        if (!$node) {
            $this->error("Server node not found for identifier: {$nodeIdentifier}");
            $this->line('This command must run against the main/admin node database.');
            $this->line('Use the node UUID from /admin/servers/{id} and run it on the admin server shell.');
            $this->line(sprintf(
                'Runtime context: NODE_ROLE=%s, NODE_ID=%s, APP_URL=%s',
                (string) config('cluster.node_role', 'unknown'),
                (string) (config('cluster.node_id') ?? ''),
                (string) config('app.url', '')
            ));
            return self::FAILURE;
        }

        $now = now();
        $heartbeatInterval = max(30, (int) config('cluster.heartbeat_interval', 60));
        $staleAfter = max($heartbeatInterval, (int) config('cluster.heartbeat_stale_after', 135));
        $staleCutoff = $now->copy()->subSeconds($staleAfter);
        $monitorLastRunAt = $this->parseCacheDate((string) Cache::get('cluster:monitor-heartbeats:last_run_at', ''));
        $monitorLastResult = Cache::get('cluster:monitor-heartbeats:last_result');

        $lastHeartbeatAgeSeconds = null;
        if ($node->last_heartbeat_at instanceof Carbon) {
            $lastHeartbeatAgeSeconds = $node->last_heartbeat_at->diffInSeconds($now);
        }

        $isStale = $node->last_heartbeat_at === null || $node->last_heartbeat_at->lt($staleCutoff);
        [$monitorEligible, $monitorEligibilityReasons] = $this->evaluateMonitorEligibility($node);

        $outages = $this->collectOutageData($node);

        $remoteChecks = [
            'ping' => ['skipped' => true],
            'stats' => ['skipped' => true],
        ];

        if (!$this->option('skip-remote') && !$node->is_admin_node) {
            $remoteChecks['ping'] = $this->performRemoteCheck(
                fn (): Response => $connector->getFromNode($node, '/api/internal/ping'),
                function (Response $response) use ($node): array {
                    $body = $response->json();
                    $reportedNodeId = is_array($body) ? ($body['node_id'] ?? null) : null;

                    return [
                        'http_status' => $response->status(),
                        'successful_http' => $response->successful(),
                        'success_flag' => is_array($body) ? (bool) ($body['success'] ?? false) : false,
                        'reported_node_id' => $reportedNodeId,
                        'node_id_matches_record' => is_string($reportedNodeId) ? $reportedNodeId === $node->uuid : false,
                        'node_role' => is_array($body) ? ($body['node_role'] ?? null) : null,
                        'timestamp' => is_array($body) ? ($body['timestamp'] ?? null) : null,
                        'body_excerpt' => $this->makeBodyExcerpt($body),
                    ];
                }
            );

            $remoteChecks['stats'] = $this->performRemoteCheck(
                fn (): Response => $connector->getFromNode($node, '/api/internal/stats'),
                function (Response $response): array {
                    $body = $response->json();
                    $stats = is_array($body) && is_array($body['stats'] ?? null) ? $body['stats'] : [];

                    return [
                        'http_status' => $response->status(),
                        'successful_http' => $response->successful(),
                        'success_flag' => is_array($body) ? (bool) ($body['success'] ?? false) : false,
                        'stats_version' => $stats['version'] ?? null,
                        'stats_timestamp' => $stats['timestamp'] ?? null,
                        'tenant_count' => $stats['tenant_count'] ?? null,
                        'stripe_sync_ok' => $stats['stripe_sync_ok'] ?? null,
                        'body_excerpt' => $this->makeBodyExcerpt($body),
                    ];
                }
            );
        }

        $report = [
            'generated_at' => $now->toIso8601String(),
            'runtime' => [
                'app_env' => config('app.env'),
                'app_url' => config('app.url'),
                'cluster_node_role' => config('cluster.node_role'),
                'cluster_node_id' => config('cluster.node_id'),
                'cluster_admin_url' => config('cluster.admin_url'),
                'cluster_admin_hosts_tenants' => (bool) config('cluster.admin_hosts_tenants', true),
                'heartbeat_interval_seconds' => $heartbeatInterval,
                'heartbeat_stale_after_seconds' => $staleAfter,
                'heartbeat_alert_enabled' => (bool) config('cluster.heartbeat_alert_enabled', true),
                'heartbeat_alert_interval_seconds' => (int) config('cluster.heartbeat_alert_interval', 300),
                'heartbeat_alert_recipients' => (string) config('cluster.heartbeat_alert_recipients', ''),
            ],
            'monitor' => [
                'last_run_at' => $monitorLastRunAt?->toIso8601String(),
                'last_run_age_seconds' => $monitorLastRunAt?->diffInSeconds($now),
                'last_result' => is_array($monitorLastResult) ? $monitorLastResult : null,
            ],
            'node_record' => [
                'id' => $node->id,
                'uuid' => $node->uuid,
                'name' => $node->name,
                'url' => $node->url,
                'region' => $node->region,
                'is_admin_node' => (bool) $node->is_admin_node,
                'is_default_assignment' => (bool) $node->is_default_assignment,
                'status' => $node->status,
                'health_status' => $node->health_status,
                'last_heartbeat_at' => $node->last_heartbeat_at?->toIso8601String(),
                'last_heartbeat_age_seconds' => $lastHeartbeatAgeSeconds,
                'is_stale_by_threshold' => $isStale,
                'stale_cutoff' => $staleCutoff->toIso8601String(),
                'api_token_hash_present' => is_string($node->api_token_hash) && trim($node->api_token_hash) !== '',
                'api_token_encrypted_present' => is_string($node->api_token_encrypted) && trim($node->api_token_encrypted) !== '',
                'stats_summary' => $this->summarizeStatsBlob($node->stats),
            ],
            'monitor_scope' => [
                'eligible' => $monitorEligible,
                'reasons_if_not_eligible' => $monitorEligibilityReasons,
                'expected_active_outage_when_stale' => $monitorEligible && $isStale,
            ],
            'outages' => $outages,
            'remote_checks' => $remoteChecks,
            'hints' => $this->buildHints(
                node: $node,
                isStale: $isStale,
                monitorEligible: $monitorEligible,
                outages: $outages,
                remoteChecks: $remoteChecks,
                monitorLastRunAt: $monitorLastRunAt,
            ),
        ];

        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            $this->error('Failed to encode diagnostic report.');
            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line($json);
            return self::SUCCESS;
        }

        $this->line('Copy everything between the markers:');
        $this->line('---BEGIN CLUSTER NODE DIAGNOSTIC---');
        $this->line($json);
        $this->line('---END CLUSTER NODE DIAGNOSTIC---');

        return self::SUCCESS;
    }

    private function resolveNode(string $nodeIdentifier): ?ServerNode
    {
        if (ctype_digit($nodeIdentifier)) {
            return ServerNode::query()->find((int) $nodeIdentifier);
        }

        return ServerNode::query()->where('uuid', $nodeIdentifier)->first();
    }

    /**
     * @return array{0: bool, 1: array<int, string>}
     */
    private function evaluateMonitorEligibility(ServerNode $node): array
    {
        $reasons = [];

        if ($node->is_admin_node) {
            $reasons[] = 'Node is admin node (monitor targets client nodes only).';
        }
        if ($node->status !== 'active') {
            $reasons[] = "Node status is '{$node->status}' (must be 'active').";
        }
        if ($node->health_status === 'draining') {
            $reasons[] = "Node health_status is 'draining' (monitor excludes draining nodes).";
        }

        return [count($reasons) === 0, $reasons];
    }

    /**
     * @return array<string, mixed>
     */
    private function collectOutageData(ServerNode $node): array
    {
        if (!Schema::hasTable('server_node_outages')) {
            return [
                'table_present' => false,
                'active_count' => null,
                'latest' => null,
                'global_last_updated_at' => null,
            ];
        }

        $activeCount = ServerNodeOutage::query()
            ->where('server_node_id', $node->id)
            ->where('active', true)
            ->count();

        $latest = ServerNodeOutage::query()
            ->where('server_node_id', $node->id)
            ->latest('id')
            ->first();

        return [
            'table_present' => true,
            'active_count' => $activeCount,
            'latest' => $latest ? [
                'id' => $latest->id,
                'active' => (bool) $latest->active,
                'started_at' => $latest->started_at?->toIso8601String(),
                'last_alert_sent_at' => $latest->last_alert_sent_at?->toIso8601String(),
                'resolved_at' => $latest->resolved_at?->toIso8601String(),
                'updated_at' => $latest->updated_at?->toIso8601String(),
            ] : null,
            'global_last_updated_at' => ServerNodeOutage::query()->max('updated_at'),
        ];
    }

    /**
     * @param  callable(): Response  $callback
     * @param  callable(Response): array<string, mixed>  $responseMapper
     * @return array<string, mixed>
     */
    private function performRemoteCheck(callable $callback, callable $responseMapper): array
    {
        $startedAt = microtime(true);

        try {
            $response = $callback();
            $mapped = $responseMapper($response);
            $mapped['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
            $mapped['skipped'] = false;

            return $mapped;
        } catch (\Throwable $e) {
            return [
                'skipped' => false,
                'ok' => false,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ];
        }
    }

    /**
     * @param  mixed  $body
     */
    private function makeBodyExcerpt(mixed $body): ?string
    {
        if (!is_array($body)) {
            return null;
        }

        $encoded = json_encode($body, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            return null;
        }

        return Str::limit($encoded, 1200);
    }

    /**
     * @param  mixed  $stats
     * @return array<string, mixed>
     */
    private function summarizeStatsBlob(mixed $stats): array
    {
        if (!is_array($stats)) {
            return [
                'present' => false,
                'version' => null,
                'timestamp' => null,
                'tenant_count' => null,
                'keys' => [],
            ];
        }

        $keys = array_keys($stats);
        sort($keys);

        return [
            'present' => true,
            'version' => $stats['version'] ?? null,
            'timestamp' => $stats['timestamp'] ?? null,
            'tenant_count' => $stats['tenant_count'] ?? null,
            'keys' => $keys,
        ];
    }

    /**
     * @param  array<string, mixed>  $outages
     * @param  array<string, mixed>  $remoteChecks
     * @return array<int, string>
     */
    private function buildHints(
        ServerNode $node,
        bool $isStale,
        bool $monitorEligible,
        array $outages,
        array $remoteChecks,
        ?Carbon $monitorLastRunAt,
    ): array {
        $hints = [];
        $activeOutageCount = isset($outages['active_count']) ? (int) $outages['active_count'] : 0;
        $pingOk = $this->extractRemoteSuccess($remoteChecks['ping'] ?? null);
        $statsOk = $this->extractRemoteSuccess($remoteChecks['stats'] ?? null);

        if ($node->last_heartbeat_at === null) {
            $hints[] = 'No heartbeat has ever been recorded for this node.';
        }

        if ($monitorEligible && $isStale && $activeOutageCount === 0) {
            $hints[] = 'Node is stale and monitor-eligible but has no active outage: verify admin scheduler is running every minute (php artisan schedule:run) and cluster:monitor-heartbeats is scheduled.';
        }

        if ($monitorLastRunAt === null) {
            $hints[] = 'No local marker found for cluster:monitor-heartbeats runs on this admin node.';
        }

        if ($pingOk && !$statsOk) {
            $hints[] = 'Signed ping succeeds but signed stats call fails; check client internal /api/internal/stats execution path and server resources.';
        }

        if ($pingOk && $isStale) {
            $hints[] = 'Admin can reach the node with signed ping, but heartbeat is stale: likely client scheduler is not running cluster:heartbeat every minute, or client CLUSTER_ADMIN_URL targets the wrong admin host.';
        }

        if (!$pingOk && !$node->is_admin_node) {
            $hints[] = 'Signed ping from admin to node failed: check node URL, SSL/certificate chain, firewall, NODE_ID, and CLUSTER_API_TOKEN on the client.';
        }

        if ($node->status !== 'active') {
            $hints[] = "Node status is '{$node->status}', so monitor/outage handling may intentionally skip this node.";
        }

        if ($node->health_status === 'draining') {
            $hints[] = "Node health_status is 'draining', and monitor intentionally excludes draining nodes.";
        }

        return $hints;
    }

    private function extractRemoteSuccess(mixed $remoteCheck): bool
    {
        if (!is_array($remoteCheck)) {
            return false;
        }

        $successfulHttp = (bool) ($remoteCheck['successful_http'] ?? false);
        $successFlag = (bool) ($remoteCheck['success_flag'] ?? false);

        return $successfulHttp && $successFlag;
    }

    private function parseCacheDate(string $value): ?Carbon
    {
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
