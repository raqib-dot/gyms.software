<?php

namespace App\Console\Commands;

use App\Models\ServerNode;
use App\Models\Setting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ClusterSyncRuntimeRegistry extends Command
{
    protected $signature = 'cluster:sync-runtime-registry
        {--node-id= : Client node UUID (defaults to cluster.node_id)}
        {--node-url= : Client node URL (defaults to app.url)}
        {--node-token= : Client node API token (defaults to cluster.api_token)}
        {--admin-node-uuid= : Admin node UUID (defaults to cluster.admin_node_uuid)}
        {--admin-url= : Admin node URL (defaults to cluster.admin_url)}
        {--admin-token= : Optional admin token placeholder for local registry row}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Strictly sync local client runtime registry metadata (server_nodes + cluster runtime settings).';

    public function handle(): int
    {
        if (!Schema::hasTable('server_nodes') || !Schema::hasTable('settings')) {
            return $this->failCommand('Required tables are missing (expected: server_nodes, settings).');
        }

        $role = trim((string) config('cluster.node_role', ''));
        if ($role !== 'client') {
            return $this->failCommand('cluster:sync-runtime-registry can only run on client nodes (NODE_ROLE=client).');
        }

        $nodeId = trim((string) ($this->option('node-id') ?: config('cluster.node_id', '')));
        $nodeUrl = $this->normalizeUrl((string) ($this->option('node-url') ?: config('app.url', '')));
        $nodeToken = trim((string) ($this->option('node-token') ?: config('cluster.api_token', '')));
        $adminNodeUuid = trim((string) ($this->option('admin-node-uuid') ?: config('cluster.admin_node_uuid', '')));
        $adminUrl = $this->normalizeUrl((string) ($this->option('admin-url') ?: config('cluster.admin_url', '')));

        if (!Str::isUuid($nodeId)) {
            return $this->failCommand('Invalid or missing node UUID. Provide --node-id or set NODE_ID.');
        }
        if ($nodeUrl === '') {
            return $this->failCommand('Invalid or missing node URL. Provide --node-url or set APP_URL.');
        }
        if ($nodeToken === '') {
            return $this->failCommand('Missing node token. Provide --node-token or set CLUSTER_API_TOKEN.');
        }
        if (!Str::isUuid($adminNodeUuid)) {
            return $this->failCommand('Invalid or missing admin node UUID. Provide --admin-node-uuid or set CLUSTER_ADMIN_NODE_UUID/runtime cluster.admin_node_uuid.');
        }
        if ($adminUrl === '') {
            return $this->failCommand('Invalid or missing admin URL. Provide --admin-url or set CLUSTER_ADMIN_URL/runtime cluster.admin_base_url.');
        }

        $adminToken = trim((string) ($this->option('admin-token') ?? ''));
        if ($adminToken === '') {
            $adminToken = 'bootstrap-admin-token:' . $adminNodeUuid;
        }

        DB::transaction(function () use ($nodeId, $nodeUrl, $nodeToken, $adminNodeUuid, $adminUrl, $adminToken): void {
            $localNode = ServerNode::query()->updateOrCreate(
                ['uuid' => $nodeId],
                [
                    'name' => $this->nodeDisplayName($nodeUrl, 'client-node'),
                    'url' => $nodeUrl,
                    'region' => null,
                    'api_token_hash' => Hash::make($nodeToken),
                    'api_token_encrypted' => encrypt($nodeToken),
                    'is_admin_node' => false,
                    'is_default_assignment' => false,
                    'status' => 'active',
                    'health_status' => 'healthy',
                ]
            );

            $adminNode = ServerNode::query()->updateOrCreate(
                ['uuid' => $adminNodeUuid],
                [
                    'name' => $this->nodeDisplayName($adminUrl, 'admin'),
                    'url' => $adminUrl,
                    'region' => null,
                    'api_token_hash' => Hash::make($adminToken),
                    'api_token_encrypted' => encrypt($adminToken),
                    'is_admin_node' => true,
                    'status' => 'active',
                    'health_status' => 'healthy',
                ]
            );

            ServerNode::query()
                ->where('id', '!=', $adminNode->id)
                ->where('is_admin_node', true)
                ->update(['is_admin_node' => false]);

            // Ensure local node cannot remain flagged as admin after sync.
            if ((int) $localNode->id === (int) $adminNode->id) {
                throw new \RuntimeException('Local client node UUID matches admin node UUID. Refusing to sync ambiguous registry state.');
            }

            Setting::set('cluster.runtime_role', 'client');
            Setting::set('cluster.auth_strategy', 'local');
            Setting::set('cluster.node_uuid', $nodeId);
            Setting::set('cluster.admin_node_uuid', $adminNodeUuid);
            Setting::set('cluster.admin_base_url', $adminUrl);
        });

        $payload = [
            'success' => true,
            'node_id' => $nodeId,
            'node_url' => $nodeUrl,
            'admin_node_uuid' => $adminNodeUuid,
            'admin_url' => $adminUrl,
            'message' => 'Runtime registry sync completed.',
        ];

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($payload, JSON_UNESCAPED_SLASHES));
        } else {
            $this->info('Runtime registry sync completed.');
            $this->line('NODE_ID=' . $nodeId);
            $this->line('NODE_URL=' . $nodeUrl);
            $this->line('ADMIN_NODE_UUID=' . $adminNodeUuid);
            $this->line('ADMIN_URL=' . $adminUrl);
        }

        return self::SUCCESS;
    }

    private function failCommand(string $message): int
    {
        if ((bool) $this->option('json')) {
            $this->line((string) json_encode([
                'success' => false,
                'message' => $message,
            ], JSON_UNESCAPED_SLASHES));
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }

    private function normalizeUrl(string $url): string
    {
        $candidate = rtrim(trim($url), '/');
        if ($candidate === '') {
            return '';
        }

        $scheme = strtolower((string) parse_url($candidate, PHP_URL_SCHEME));
        $host = trim((string) parse_url($candidate, PHP_URL_HOST));
        if ($host === '' || !in_array($scheme, ['http', 'https'], true)) {
            return '';
        }

        return $candidate;
    }

    private function nodeDisplayName(string $url, string $fallback): string
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST));
        if ($host !== '') {
            return $host;
        }

        return $fallback;
    }
}
