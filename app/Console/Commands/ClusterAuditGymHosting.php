<?php

namespace App\Console\Commands;

use App\Http\Controllers\Internal\ClusterController;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\TenantMigration;
use App\Services\ClusterGymHostingReport;
use App\Services\ServerConnector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Read-only check of where the admin thinks each gym lives against where the
 * gym's data really is.
 *
 * The admin no longer lets a directory sync re-point a gym to the calling
 * node. That stops a failed move or a stale copy from taking a gym over, but
 * a row that was already wrong (from an earlier failed move, or a node that
 * was registered again under a new id) now stays wrong, and every sync from
 * the gym's real host is ignored. Client nodes also only bill the gyms the
 * admin records on them, so that real host stops billing the gym too. This
 * lists those gyms, including the ones a node's heartbeat reports it holds
 * and does not bill (ClusterGymHostingReport), so each row can be fixed by
 * hand. It changes nothing.
 */
class ClusterAuditGymHosting extends Command
{
    protected $signature = 'cluster:audit-gym-hosting
        {--json : Output the report as JSON}';

    protected $description = 'Read-only: list gyms whose recorded host node does not match the node that holds their data.';

    private const IN_PROGRESS_EXCLUDED_STATUSES = ['completed', 'failed', 'cleanup_failed'];

    public function handle(ServerConnector $connector): int
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            $this->warn('Skipping: run this command on the admin node.');

            return self::SUCCESS;
        }

        $adminNodeIds = ServerNode::query()->where('is_admin_node', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $clientNodes = ServerNode::query()->where('is_admin_node', false)->get()->keyBy(fn (ServerNode $node) => (int) $node->id);

        // gym uuid => [node id => that node's stats for the gym]
        $holdings = [];
        $unreachable = [];

        foreach ($clientNodes as $nodeId => $node) {
            try {
                $response = $connector->toNode($node)->timeout(30)->post('/api/internal/gym-stats', []);
                $stats = $response->json('gym_stats');

                if (!$response->successful() || !$response->json('success') || !is_array($stats)) {
                    $unreachable[$nodeId] = 'HTTP ' . $response->status();
                    continue;
                }

                foreach ($stats as $uuid => $gymStats) {
                    $holdings[(string) $uuid][$nodeId] = is_array($gymStats) ? $gymStats : [];
                }
            } catch (\Throwable $e) {
                $unreachable[$nodeId] = mb_substr($e->getMessage(), 0, 200);
            }
        }

        // What each node's heartbeat says: gyms it holds and does not bill,
        // where no move explains it. gym uuid => [what the node reported]
        $reportedNotBilled = [];
        $gymHostingReport = app(ClusterGymHostingReport::class);
        foreach ($clientNodes as $nodeId => $node) {
            foreach ($gymHostingReport->gymsToWarnAbout($node) as $row) {
                $reportedNotBilled[(string) $row['uuid']][] = [
                    'name' => (string) ($row['name'] ?? ''),
                    'message' => sprintf(
                        'node #%d (%s) holds this gym and does not bill it: %s (reported since %s)',
                        $nodeId,
                        $node->name,
                        (string) ($row['problem'] ?? 'not billed there'),
                        (string) ($row['since'] ?? '?')
                    ),
                ];
            }
        }

        $findings = [];

        foreach (Gym::query()->orderBy('id')->get(['id', 'uuid', 'name', 'server_node_id', 'pending_server_node_id']) as $gym) {
            $recordedNodeId = $gym->server_node_id === null || in_array((int) $gym->server_node_id, $adminNodeIds, true)
                ? null
                : (int) $gym->server_node_id;
            $holders = $holdings[(string) $gym->uuid] ?? [];

            $mismatches = [];
            $notes = [];

            if ($recordedNodeId !== null) {
                if (!$clientNodes->has($recordedNodeId)) {
                    $mismatches[] = "recorded host node #{$recordedNodeId} is not registered any more";
                } elseif (isset($unreachable[$recordedNodeId])) {
                    $notes[] = "recorded host node #{$recordedNodeId} could not be checked ({$unreachable[$recordedNodeId]})";
                } elseif (!isset($holders[$recordedNodeId])) {
                    $mismatches[] = "recorded host node #{$recordedNodeId} does not have this gym";
                }
            }

            $recordedRecentCheckIns = $recordedNodeId !== null
                ? (int) ($holders[$recordedNodeId]['recent_check_in_count'] ?? 0)
                : null;

            foreach ($holders as $nodeId => $gymStats) {
                if ($nodeId === $recordedNodeId) {
                    continue;
                }

                $recent = (int) ($gymStats['recent_check_in_count'] ?? 0);
                $label = "node #{$nodeId} ({$clientNodes[$nodeId]->name}) also has this gym, with {$recent} check-ins in the last 30 days";

                // Check-ins elsewhere while the recorded host has none (or the
                // admin is the recorded host) means members use that other node.
                if ($recent > 0 && ($recordedNodeId === null || $recordedRecentCheckIns === 0)) {
                    $mismatches[] = $label;
                } else {
                    $notes[] = $label . ' (probably a copy left after a move)';
                }
            }

            if ($gym->pending_server_node_id !== null) {
                $moveRunning = TenantMigration::query()
                    ->where('gym_id', $gym->id)
                    ->whereNotIn('status', self::IN_PROGRESS_EXCLUDED_STATUSES)
                    ->exists();

                if (!$moveRunning) {
                    $mismatches[] = "a move to node #{$gym->pending_server_node_id} is marked pending, but no move is running";
                }
            }

            // A node keeps syncing a gym the admin says it does not host. Either
            // the record is wrong (then the checks above usually show it too) or
            // that node holds a copy left behind by a move. Once the record
            // names that node as the host, the old count no longer matters.
            $ignored = Cache::get(ClusterController::IGNORED_GYM_DIRECTORY_SYNC_CACHE_PREFIX . $gym->uuid);
            if (
                is_array($ignored)
                && (int) ($ignored['count'] ?? 0) > 0
                && (int) ($ignored['caller_node_id'] ?? 0) !== (int) $recordedNodeId
            ) {
                $notes[] = sprintf(
                    '%d directory syncs from node #%d (%s) were ignored, the last at %s',
                    (int) $ignored['count'],
                    (int) ($ignored['caller_node_id'] ?? 0),
                    (string) ($ignored['caller_node_name'] ?? '?'),
                    (string) ($ignored['last_at'] ?? '?')
                );
            }

            foreach ($reportedNotBilled[(string) $gym->uuid] ?? [] as $report) {
                $mismatches[] = $report['message'];
            }
            unset($reportedNotBilled[(string) $gym->uuid]);

            if ($mismatches === [] && $notes === []) {
                continue;
            }

            $findings[] = [
                'gym_id' => (int) $gym->id,
                'gym_uuid' => (string) $gym->uuid,
                'gym_name' => (string) $gym->name,
                'recorded_host' => $recordedNodeId === null ? 'admin' : $recordedNodeId,
                'nodes_holding_gym' => array_keys($holders),
                'mismatches' => $mismatches,
                'notes' => $notes,
            ];
        }

        // Gyms a node reports that have no live record here at all.
        foreach ($reportedNotBilled as $uuid => $reports) {
            $findings[] = [
                'gym_id' => null,
                'gym_uuid' => (string) $uuid,
                'gym_name' => (string) ($reports[0]['name'] ?? ''),
                'recorded_host' => null,
                'nodes_holding_gym' => [],
                'mismatches' => array_column($reports, 'message'),
                'notes' => [],
            ];
        }

        $mismatchCount = count(array_filter($findings, fn (array $row): bool => $row['mismatches'] !== []));

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'unreachable_nodes' => $unreachable,
                'gyms_with_mismatches' => $mismatchCount,
                'findings' => $findings,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $mismatchCount > 0 ? self::FAILURE : self::SUCCESS;
        }

        foreach ($unreachable as $nodeId => $reason) {
            $this->warn("Node #{$nodeId} ({$clientNodes[$nodeId]->name}) could not be checked: {$reason}");
        }

        if ($findings === []) {
            $this->info('Every gym is recorded on the node that holds its data.');

            return self::SUCCESS;
        }

        foreach ($findings as $row) {
            $this->line('');
            $this->line($row['gym_id'] === null
                ? sprintf('Gym %s (%s), no live record on the admin', $row['gym_name'], $row['gym_uuid'])
                : sprintf(
                    'Gym #%d %s (%s), recorded host: %s',
                    $row['gym_id'],
                    $row['gym_name'],
                    $row['gym_uuid'],
                    $row['recorded_host'] === 'admin' ? 'admin' : 'node #' . $row['recorded_host']
                ));
            foreach ($row['mismatches'] as $message) {
                $this->error('  Mismatch: ' . $message);
            }
            foreach ($row['notes'] as $message) {
                $this->line('  Note: ' . $message);
            }
        }

        $this->line('');
        $this->line("{$mismatchCount} gym(s) with a mismatch. This command changed nothing; fix each gym's server_node_id by hand after checking which node its members use.");

        return $mismatchCount > 0 ? self::FAILURE : self::SUCCESS;
    }
}
