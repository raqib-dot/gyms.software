<?php

namespace App\Console\Commands;

use App\Services\ClusterContext;
use Illuminate\Console\Command;

class ClusterShowRuntimeContext extends Command
{
    protected $signature = 'cluster:show-runtime-context {--json : Output JSON only}';

    protected $description = 'Show resolved cluster runtime role/config context.';

    public function handle(ClusterContext $clusterContext): int
    {
        $snapshot = $clusterContext->snapshot();

        if ($this->option('json')) {
            $this->line(json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        }

        $this->info('Cluster Runtime Context');
        $this->newLine();
        $this->line('Role: ' . ($snapshot['role'] ?? 'unknown'));
        $this->line('Node ID: ' . ($snapshot['node_id'] ?? ''));
        $this->line('Admin Node UUID: ' . (($snapshot['admin_node_uuid'] ?? null) ?: '(none)'));
        $this->line('Admin URL: ' . (($snapshot['admin_url'] ?? null) ?: '(none)'));
        $this->line('Auth Strategy: ' . ($snapshot['auth_strategy'] ?? 'local'));
        $this->line('Admin Hosts Tenants: ' . ((bool) ($snapshot['admin_hosts_tenants'] ?? false) ? 'true' : 'false'));
        $this->line('Runtime Source: ' . ($snapshot['runtime_source'] ?? 'unknown'));

        return self::SUCCESS;
    }
}
