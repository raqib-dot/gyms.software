<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class ClusterSyncUserDirectory extends Command
{
    protected $signature = 'cluster:sync-user-directory
        {--node= : Optional target node UUID}
        {--gym-id= : Optional gym ID}
        {--per-page=200 : Batch size per remote request}
        {--dry-run : Only count rows, do not write}
        {--json : Output JSON summary}';

    protected $description = 'Deprecated: user directory shadow sync has been disabled for control-plane hardening.';

    public function handle(): int
    {
        $this->error('cluster:sync-user-directory is disabled. Tenant user shadow sync to admin is no longer supported.');

        if ((bool) $this->option('json')) {
            $this->line(json_encode([
                'success' => false,
                'disabled' => true,
                'message' => 'Tenant user shadow sync to admin is disabled.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        return self::FAILURE;
    }
}
