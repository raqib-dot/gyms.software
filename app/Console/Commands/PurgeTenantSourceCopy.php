<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\TenantMigration;
use App\Services\ServerConnector;
use App\Services\TenantMigrationService;
use Illuminate\Console\Command;

class PurgeTenantSourceCopy extends Command
{
    protected $signature = 'tenant:purge-source-copy
        {migration_id : Tenant migration id}
        {--force : Actually purge the source copy}
        {--routing-verified : Confirm the gym\'s address now reaches the target node. Needed when the move held the purge or Cloudflare routing failed}
        {--discard-source-changes : Purge even though the source changed since the export. Only after the new rows are safe on the target}';

    protected $description = 'Purge the source copy (a client node or the admin node) after a tenant migration (destructive). Supports both single_db and multi_db modes.';

    public function handle(ServerConnector $connector, TenantMigrationService $migrations): int
    {
        $migrationId = (int) $this->argument('migration_id');
        $force = (bool) $this->option('force');

        $migration = TenantMigration::query()->find($migrationId);
        if (!$migration) {
            $this->error('TenantMigration not found: ' . $migrationId);
            return self::FAILURE;
        }

        $gym = Gym::query()->find($migration->gym_id);
        if (!$gym) {
            $this->error('Gym not found for migration gym_id=' . $migration->gym_id);
            return self::FAILURE;
        }

        // No from_node_id: the gym moved off the admin node, so the copy to
        // purge is the admin's own.
        $sourceNode = null;
        if ($migration->from_node_id) {
            $sourceNode = ServerNode::query()->find($migration->from_node_id);
            if (!$sourceNode) {
                $this->error('Source ServerNode not found: id=' . $migration->from_node_id);
                return self::FAILURE;
            }
        }

        $tenancyMode = (string) config('tenancy.mode', 'single_db');
        $useSingleDb = $tenancyMode === 'single_db';

        $this->info('Gym: ' . $gym->name . ' (' . $gym->uuid . ')');
        $this->info('Source node: ' . ($sourceNode
            ? $sourceNode->name . ' (' . $sourceNode->uuid . ')'
            : 'admin (local)'));
        $this->info('Tenancy mode: ' . $tenancyMode);
        $this->info('Migration status: ' . (string) $migration->status);

        $refusal = $this->refusalReason($migration, $gym, $useSingleDb, $sourceNode === null);
        if ($refusal !== null) {
            $this->error('Refusing to purge the source copy: ' . $refusal);
            return self::FAILURE;
        }

        $meta = is_array($migration->metadata) ? $migration->metadata : [];
        $heldReason = $this->heldReason($meta);

        // The move kept the source because traffic may still reach it. The
        // gym already points at the target here, so nothing in the database
        // shows whether Cloudflare now sends visitors there. Only the operator
        // can confirm that.
        if ($heldReason !== null && !$this->option('routing-verified')) {
            $this->error('Refusing to purge the source copy: the move kept it on purpose. ' . $heldReason);
            $this->line("Check that the gym's address now reaches the target node, then re-run with --routing-verified.");
            return self::FAILURE;
        }

        // Anything written on the source since the export is only there.
        $sourceChange = null;
        if ($useSingleDb && is_array($meta['export_counts'] ?? null)) {
            $sourceChange = $migrations->sourceWritesSinceExport($migration, $gym);
        } elseif ($heldReason !== null) {
            $sourceChange = $useSingleDb
                ? 'this move did not record its export counts, so writes made on the source since then cannot be ruled out.'
                : 'multi_db sources cannot be checked for writes made since the export.';
        }

        if ($sourceChange !== null) {
            if (!$this->option('discard-source-changes')) {
                $this->error('Refusing to purge the source copy: ' . $sourceChange);
                $this->line('Copy any new rows to the target first. If they are safe there, or a failed purge already removed part of the source copy, re-run with --discard-source-changes.');
                return self::FAILURE;
            }

            $this->warn('Purging even though the source changed since the export: ' . $sourceChange);
        }

        if (!$force) {
            $this->warn('Dry run only. Re-run with --force to actually purge the source copy.');
            return self::SUCCESS;
        }

        if ($sourceNode === null) {
            return $this->purgeAdminLocal($migrations, $gym, $migration);
        }

        if ($useSingleDb) {
            return $this->purgeSingleDb($connector, $migrations, $gym, $sourceNode, $migration);
        }

        return $this->purgeMultiDb($connector, $migrations, $gym, $sourceNode, $migration);
    }

    /**
     * Why the move itself kept the source copy, if it did.
     *
     * @param array<string,mixed> $meta
     */
    private function heldReason(array $meta): ?string
    {
        $held = trim((string) ($meta['source_purge_held'] ?? ''));
        if ($held !== '') {
            return 'Reason: ' . $held;
        }

        $dnsError = trim((string) ($meta['dns_error'] ?? ''));
        if ($dnsError !== '') {
            return 'Cloudflare routing failed during the move: ' . $dnsError;
        }

        return null;
    }

    /**
     * The purge hard-deletes the gym on the source node, so it may only run
     * once the gym has really left that node. A failed move, or an old move
     * whose gym was later brought back, would otherwise wipe the only live copy.
     */
    private function refusalReason(TenantMigration $migration, Gym $gym, bool $useSingleDb, bool $adminLocalSource): ?string
    {
        $status = (string) $migration->status;
        if (!in_array($status, ['completed', 'cleanup_failed'], true)) {
            return "the migration's status is '{$status}'. Only a completed move (or one whose cleanup failed) has a source copy to purge; the gym may still be running on the source node.";
        }

        // Older rows have no cutover flag; for them a completed or cleanup_failed
        // status already means the cutover ran.
        $meta = is_array($migration->metadata) ? $migration->metadata : [];
        if (array_key_exists('cutover_applied', $meta) && !(bool) $meta['cutover_applied']) {
            return 'the migration never switched the gym to the target node.';
        }

        // Purged once already, by the move or by an earlier run of this command.
        // Runs before the metadata flag existed left only the log entry.
        $manualPurgeLogged = collect(is_array($migration->migration_log) ? $migration->migration_log : [])
            ->contains(fn ($entry): bool => is_array($entry) && ($entry['step'] ?? null) === 'manual_purge');
        if (($meta['source_cleanup_succeeded'] ?? false) === true || $manualPurgeLogged) {
            $when = trim((string) ($meta['manual_purge_at'] ?? ''));

            return 'the source copy was already purged' . ($when !== '' ? ' (on ' . $when . ')' : '') . '. There is nothing left to purge.';
        }

        if ($adminLocalSource) {
            // A gym on the admin has no server node, or points at the admin's own row.
            if ($gym->server_node_id === null || $this->isAdminNodeId((int) $gym->server_node_id)) {
                return 'the gym is hosted on the admin node right now (it was moved back after this migration).';
            }

            if ($gym->pending_server_node_id !== null && $this->isAdminNodeId((int) $gym->pending_server_node_id)) {
                return 'a move of the gym back to the admin node is in progress.';
            }
        } else {
            $fromNodeId = (int) $migration->from_node_id;
            if ($gym->server_node_id !== null && (int) $gym->server_node_id === $fromNodeId) {
                return 'the gym is hosted on the source node right now (it was moved back after this migration).';
            }

            if ($gym->pending_server_node_id !== null && (int) $gym->pending_server_node_id === $fromNodeId) {
                return 'a move of the gym back to the source node is in progress.';
            }
        }

        // Without the recorded name the only fallback is the gym's current
        // database, which is the live one, so do not guess.
        if (!$useSingleDb) {
            $oldTenantDb = trim((string) ($meta['old_tenant_database'] ?? ''));
            if ($oldTenantDb === '') {
                return 'the migration did not record the old tenant database name.';
            }

            if ($gym->tenant_database !== null && strcasecmp($oldTenantDb, (string) $gym->tenant_database) === 0) {
                return 'the recorded old tenant database is the one the gym uses now.';
            }
        }

        return null;
    }

    private function isAdminNodeId(int $nodeId): bool
    {
        return ServerNode::query()->whereKey($nodeId)->where('is_admin_node', true)->exists();
    }

    private function purgeAdminLocal(TenantMigrationService $migrations, Gym $gym, TenantMigration $migration): int
    {
        $this->info('Purging the admin node copy...');

        $result = $migrations->purgeAdminLocalSourceCopy($migration, $gym);
        if ($result['success'] ?? false) {
            $this->info('Purge succeeded.');
            $this->line('details=' . json_encode($result['details'] ?? []));

            return self::SUCCESS;
        }

        $this->error((string) ($result['message'] ?? 'Purge of the admin node copy failed.'));

        return self::FAILURE;
    }

    private function purgeSingleDb(ServerConnector $connector, TenantMigrationService $migrations, Gym $gym, ServerNode $sourceNode, TenantMigration $migration): int
    {
        $this->info('Purging single_db tenant data from source node...');

        $response = $connector
            ->toNode($sourceNode)
            ->timeout(300)
            ->post('/api/internal/tenants/purge-single-db', [
                'gym_uuid' => $gym->uuid,
            ]);

        if ($response->successful() && $response->json('success')) {
            $this->info('Purge succeeded.');
            $this->info('Purged users: ' . ($response->json('purged_users') ?? '?'));

            // The source keeps the gym's files; record which ones and where.
            $kept = $migrations->recordSourceFilesKept($migration, $sourceNode, $response->json('file_cleanup'));
            $migrations->recordManualSourcePurge($migration, 'Manual purge via artisan command (single_db)', [
                'purged_users' => $response->json('purged_users'),
                'purged_gym_id' => $response->json('purged_gym_id'),
                'files_kept' => $kept,
            ]);
            $this->info('Files kept on the source node: ' . ($kept['count'] ?? 'not listed')
                . ($kept['list_file'] !== null ? ' (list on this node: storage/app/private/' . $kept['list_file'] . ')' : ''));

            return self::SUCCESS;
        }

        $message = (string) ($response->json('message') ?? 'Purge API failed.');
        $this->error($message);
        if ($response->json('debug')) {
            $this->line('debug=' . json_encode($response->json('debug')));
        }

        return self::FAILURE;
    }

    private function purgeMultiDb(ServerConnector $connector, TenantMigrationService $migrations, Gym $gym, ServerNode $sourceNode, TenantMigration $migration): int
    {
        $meta = is_array($migration->metadata) ? $migration->metadata : [];
        // Never fall back to $gym->tenant_database: that is the database the gym uses now.
        $oldTenantDb = $meta['old_tenant_database'] ?? null;

        if (!$oldTenantDb) {
            $this->error('Cannot determine the old tenant database name. Check migration metadata.');
            return self::FAILURE;
        }

        $this->info('Purging multi_db tenant data from source node...');
        $this->info('Tenant database to drop: ' . $oldTenantDb);

        $response = $connector
            ->toNode($sourceNode)
            ->timeout(300)
            ->post('/api/internal/tenants/purge-multi-db', [
                'gym_uuid' => $gym->uuid,
                'tenant_database' => $oldTenantDb,
            ]);

        if ($response->successful() && $response->json('success')) {
            $this->info('Purge succeeded.');
            $this->info('Dropped database: ' . ($response->json('dropped_database') ?? '?'));
            $this->info('Purged users: ' . ($response->json('purged_users') ?? '?'));

            $migrations->recordManualSourcePurge($migration, 'Manual purge via artisan command (multi_db)', [
                'dropped_database' => $response->json('dropped_database'),
                'purged_users' => $response->json('purged_users'),
            ]);

            return self::SUCCESS;
        }

        $message = (string) ($response->json('message') ?? 'Purge multi-db API failed.');
        $this->error($message);
        if ($response->json('debug')) {
            $this->line('debug=' . json_encode($response->json('debug')));
        }

        return self::FAILURE;
    }
}
