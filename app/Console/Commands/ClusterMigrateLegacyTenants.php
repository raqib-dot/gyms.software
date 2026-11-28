<?php

namespace App\Console\Commands;

use App\Mail\LegacyTenantMigrationSummaryMail;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Services\ClusterAlertRecipientResolver;
use App\Services\TenantMigrationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class ClusterMigrateLegacyTenants extends Command
{
    protected $signature = 'cluster:migrate-legacy-tenants {--one-shot : Execute full migration pass} {--dry-run : Show mapping without migrating}';
    protected $description = 'One-shot migration for admin-hosted legacy tenants to default assignment nodes';

    public function handle(
        TenantMigrationService $migrationService,
        ClusterAlertRecipientResolver $recipientResolver
    ): int {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            $this->error('This command can only run on admin nodes.');
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $oneShot = (bool) $this->option('one-shot');

        if (!$dryRun && !$oneShot) {
            $this->warn('Refusing to run without --one-shot (or use --dry-run).');
            return self::FAILURE;
        }

        $defaultPoolCount = ServerNode::query()
            ->where('is_admin_node', false)
            ->where('status', 'active')
            ->where('health_status', '!=', 'draining')
            ->where('is_default_assignment', true)
            ->count();

        if ($defaultPoolCount === 0) {
            $this->error('No default assignment nodes configured (is_default_assignment=true).');
            return self::FAILURE;
        }

        $candidates = Gym::query()
            ->whereNull('server_node_id')
            ->whereNull('pending_server_node_id')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get();

        if ($candidates->isEmpty()) {
            $this->info('No legacy admin-hosted gyms found.');
            return self::SUCCESS;
        }

        $rows = [];
        $migrated = 0;
        $failed = 0;

        foreach ($candidates as $gym) {
            $targetNode = ServerNode::findBestDefaultForTenant($gym->country);

            if (!$targetNode) {
                $rows[] = [
                    'gym_id' => $gym->id,
                    'gym_name' => $gym->name,
                    'target_node' => '-',
                    'status' => 'failed',
                    'message' => 'No eligible default node.',
                ];
                $failed++;
                continue;
            }

            if ($dryRun) {
                $rows[] = [
                    'gym_id' => $gym->id,
                    'gym_name' => $gym->name,
                    'target_node' => $targetNode->name,
                    'status' => 'dry-run',
                    'message' => 'Would migrate.',
                ];
                continue;
            }

            try {
                $result = $migrationService->migrate($gym, $targetNode);
                $ok = (bool) ($result['success'] ?? false);

                if ($ok) {
                    $rows[] = [
                        'gym_id' => $gym->id,
                        'gym_name' => $gym->name,
                        'target_node' => $targetNode->name,
                        'status' => 'migrated',
                        'message' => (string) ($result['message'] ?? 'ok'),
                    ];
                    $migrated++;
                } else {
                    $rows[] = [
                        'gym_id' => $gym->id,
                        'gym_name' => $gym->name,
                        'target_node' => $targetNode->name,
                        'status' => 'failed',
                        'message' => (string) ($result['message'] ?? 'unknown'),
                    ];
                    $failed++;
                }
            } catch (\Throwable $e) {
                $rows[] = [
                    'gym_id' => $gym->id,
                    'gym_name' => $gym->name,
                    'target_node' => $targetNode->name,
                    'status' => 'failed',
                    'message' => mb_substr($e->getMessage(), 0, 300),
                ];
                $failed++;
            }
        }

        foreach ($rows as $row) {
            $this->line(sprintf(
                '[%s] gym_id=%s gym="%s" target="%s" message="%s"',
                $row['status'],
                $row['gym_id'],
                $row['gym_name'],
                $row['target_node'],
                $row['message']
            ));
        }

        $this->info(sprintf(
            'Legacy migration summary: candidates=%d migrated=%d failed=%d dry_run=%s',
            $candidates->count(),
            $migrated,
            $failed,
            $dryRun ? 'yes' : 'no'
        ));

        if (!$dryRun) {
            $this->sendSummaryEmail($recipientResolver, $candidates->count(), $migrated, $failed, $rows);
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function sendSummaryEmail(
        ClusterAlertRecipientResolver $recipientResolver,
        int $totalCandidates,
        int $migratedCount,
        int $failedCount,
        array $rows
    ): void {
        $recipients = $recipientResolver->resolve();
        if ($recipients === []) {
            return;
        }

        try {
            Mail::to($recipients)->send(new LegacyTenantMigrationSummaryMail(
                totalCandidates: $totalCandidates,
                migratedCount: $migratedCount,
                failedCount: $failedCount,
                rows: $rows,
            ));
        } catch (\Throwable $e) {
            Log::warning('Failed to send legacy tenant migration summary email', [
                'message' => $e->getMessage(),
            ]);
        }
    }
}
