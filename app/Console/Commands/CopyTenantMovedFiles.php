<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\TenantMigration;
use App\Services\TenantFileTransferService;
use App\Services\TenantMigrationService;
use Illuminate\Console\Command;

/**
 * Moves that finished before the move copied every kind of file (member
 * documents, email attachments, pictures, support attachments, website files,
 * the gym's own folders) left those files on the old node only. This copies
 * them to the node the gym is on now. It only writes files where the gym's
 * rows point (for folders named by the gym id, into the gym's own folder)
 * and never deletes anything, so it is safe to run again.
 * tenant:copy-gym-files does the same by gym and node, with a dry run.
 */
class CopyTenantMovedFiles extends Command
{
    protected $signature = 'tenant:copy-moved-files
        {migration_id : Tenant migration id}';

    protected $description = "Copy a moved gym's files of every kind from its old node to the node it is on now. Safe to run again.";

    public function handle(TenantMigrationService $migrations): int
    {
        try {
            $migration = TenantMigration::query()->find((int) $this->argument('migration_id'));
            if (! $migration) {
                $this->error('TenantMigration not found: '.$this->argument('migration_id'));

                return self::FAILURE;
            }

            $gym = Gym::query()->find($migration->gym_id);
            if (! $gym) {
                $this->error('Gym not found for migration gym_id='.$migration->gym_id);

                return self::FAILURE;
            }

            $targetNode = ServerNode::query()->find($migration->to_node_id);
            if (! $targetNode) {
                $this->error('Target ServerNode not found: id='.$migration->to_node_id);

                return self::FAILURE;
            }

            // The files must go to the node that serves the gym now. After a
            // later move, or a move that never switched over, that is not this
            // move's target.
            $gymOnTarget = (bool) $targetNode->is_admin_node
                ? TenantMigrationService::gymHostedOnAdminNode($gym)
                : (int) $gym->server_node_id === (int) $targetNode->id;
            if (! $gymOnTarget) {
                $this->error('Refusing to copy: the gym is not on the target node of this move, so the files would go to the wrong node.');

                return self::FAILURE;
            }

            // No from_node_id: the gym moved off the admin node.
            $sourceNode = null;
            if ($migration->from_node_id) {
                $sourceNode = ServerNode::query()->find($migration->from_node_id);
                if (! $sourceNode) {
                    $this->error('Source ServerNode not found: id='.$migration->from_node_id);

                    return self::FAILURE;
                }
            }

            $this->info('Gym: '.$gym->name.' ('.$gym->uuid.')');
            $this->info('From: '.($sourceNode ? $sourceNode->name : 'admin (local)').'  To: '.$targetNode->name);

            $result = $migrations->copyGymFiles($gym, $sourceNode, $targetNode);

            $this->table(
                ['Files', 'Sent', 'In place on target', 'Not on the old node either'],
                array_map(fn (string $kind): array => [
                    TenantFileTransferService::LABELS[$kind],
                    $result['counts'][$kind]['sent'] ?? 0,
                    $result['counts'][$kind]['copied'] ?? 0,
                    $result['counts'][$kind]['missing_on_source'] ?? 0,
                ], array_keys($result['counts']))
            );

            foreach (array_slice($result['failed'], 0, 20) as $failure) {
                $this->line(' - '.$failure['path'].': '.$failure['reason']);
            }

            $migration->addLogEntry('file_transfer_repair', $result['message'], [
                'counts' => $result['counts'],
                'failed' => array_slice($result['failed'], 0, 50),
            ]);

            if (! $result['success']) {
                $this->error($result['message']);

                $listFile = $migration->metadata['source_files_kept']['list_file'] ?? null;
                if (is_string($listFile) && $listFile !== '') {
                    $this->line("If the old node no longer has this gym's rows, copy the files by hand from the list at storage/app/private/{$listFile}.");
                }

                return self::FAILURE;
            }

            $this->info($result['message']);

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Could not copy the files: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
