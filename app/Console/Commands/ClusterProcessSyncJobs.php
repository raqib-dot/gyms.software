<?php

namespace App\Console\Commands;

use App\Services\ClusterSyncJobService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ClusterProcessSyncJobs extends Command
{
    protected $signature = 'cluster:process-sync-jobs {--limit=100 : Max jobs to process} {--json : Output JSON summary}';

    protected $description = 'Retry queued cluster sync jobs (user sync/outbox).';

    public function handle(ClusterSyncJobService $service): int
    {
        try {
            $limit = max(1, (int) $this->option('limit'));
            $stats = $service->processDueJobs($limit);

            if ((bool) $this->option('json')) {
                $this->line(json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            } else {
                $this->info(sprintf(
                    'Processed=%d Delivered=%d Retried=%d Failed=%d Skipped=%d',
                    (int) $stats['processed'],
                    (int) $stats['delivered'],
                    (int) $stats['retried'],
                    (int) $stats['failed'],
                    (int) ($stats['skipped'] ?? 0),
                ));
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('cluster:process-sync-jobs crashed.', [
                'message' => mb_substr($e->getMessage(), 0, 500),
            ]);

            $this->error('cluster:process-sync-jobs failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
