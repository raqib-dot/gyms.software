<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\TenantMigration;
use App\Services\TenantFileTransferService;
use App\Services\TenantMigrationService;
use Illuminate\Console\Command;

/**
 * Moves that finished before the move copied every kind of file left some on
 * the old node: the public website's pictures and icons, support attachments,
 * class thumbnails, raw inbound mail, files in the gym's own folders that no
 * record names. Their records, and the website settings, still name the old
 * node's folders, often by its host. This copies every kind (or the ones
 * named) from the node the gym left to the node it is on now, into the gym's
 * own folders there, and points the records and settings at the copies. It
 * never deletes anything and never writes over a different file, so it is
 * safe to run again; a record the gym has changed since is left alone.
 */
class CopyTenantGymFiles extends Command
{
    protected $signature = 'tenant:copy-gym-files
        {gym : Gym id, uuid or subdomain}
        {--from= : The node the gym was moved from: node id, uuid or name, or "admin"}
        {--only= : Only these kinds, comma-separated (see the list in the output)}
        {--dry-run : List what would be copied and which settings would change, and write nothing}';

    protected $description = "Copy a moved gym's files from the node it left to the node it is on now, and point its records and website settings at them. Safe to run again.";

    public function handle(TenantMigrationService $migrations): int
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            $this->error('Run this on the admin node.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        try {
            $kinds = $this->kinds();
            if ($kinds === null) {
                return self::FAILURE;
            }

            $gym = $this->resolveGym(trim((string) $this->argument('gym')));
            if (! $gym) {
                $this->error("No gym has the id, uuid or subdomain '{$this->argument('gym')}'.");

                return self::FAILURE;
            }

            if ($gym->pending_server_node_id !== null) {
                $this->error('Refusing to copy: a move of this gym is under way. Run this once it has finished.');

                return self::FAILURE;
            }

            $currentNode = TenantMigrationService::gymHostedOnAdminNode($gym)
                ? $this->adminNode()
                : ServerNode::query()->find($gym->server_node_id);
            if (! $currentNode) {
                $this->error('The node this gym is on has no server node row.');

                return self::FAILURE;
            }

            $fromInput = trim((string) $this->option('from'));
            if ($fromInput === '') {
                $this->error('Name the node the gym was moved from with --from.');

                return self::FAILURE;
            }

            $fromNode = $this->resolveNode($fromInput);
            if (! $fromNode) {
                $this->error("No node has the id, uuid or name '{$fromInput}'.");

                return self::FAILURE;
            }

            if ((int) $fromNode->id === (int) $currentNode->id) {
                $this->error("The gym is on {$fromNode->name} now. Name the node it was moved from.");

                return self::FAILURE;
            }

            // Only from the node of the move that put the gym where it is. A
            // node it left before that holds older files, which would come
            // back under the names the gym uses now.
            $sourceNode = (bool) $fromNode->is_admin_node ? null : $fromNode;
            $migration = TenantMigration::query()
                ->where('gym_id', $gym->id)
                ->where('status', 'completed')
                ->orderByDesc('id')
                ->first();
            $fromMatches = $migration !== null && ($sourceNode === null
                ? $migration->from_node_id === null || (int) $migration->from_node_id === (int) $fromNode->id
                : (int) $migration->from_node_id === (int) $fromNode->id);
            if (! $migration || ! $fromMatches || (int) $migration->to_node_id !== (int) $currentNode->id) {
                $this->error("Refusing to copy: the gym's last finished move was not from {$fromNode->name} to {$currentNode->name}, so that node may not hold the files the gym uses now.");

                return self::FAILURE;
            }

            $this->info('Gym: '.$gym->name.' ('.$gym->id.', '.$gym->uuid.')');
            $this->info('From: '.$fromNode->name.'  To: '.$currentNode->name.'  Move: '.$migration->id);
            if ($dryRun) {
                $this->warn('Dry run: nothing is written.');
            }

            $result = $migrations->copyGymFiles($gym, $sourceNode, $currentNode, $kinds, $dryRun);

            $actions = [];
            foreach ($result['files'] as $file) {
                $actions[$file['kind']][$file['action']] = ($actions[$file['kind']][$file['action']] ?? 0) + 1;
            }
            $this->table(
                ['Files', 'On '.$fromNode->name, 'Already on '.$currentNode->name, $dryRun ? 'Would copy' : 'Copied', 'Not saved', 'Named but missing on '.$fromNode->name],
                array_map(fn (string $kind): array => [
                    $kind.' ('.TenantFileTransferService::LABELS[$kind].')',
                    $result['counts'][$kind]['sent'] ?? 0,
                    $actions[$kind]['in_place'] ?? 0,
                    $actions[$kind]['copy'] ?? 0,
                    ($result['counts'][$kind]['sent'] ?? 0) - ($result['counts'][$kind]['copied'] ?? 0),
                    $result['counts'][$kind]['missing_on_source'] ?? 0,
                ], array_keys($result['counts']))
            );

            // Each file is listed for the website, where paths change, and
            // for everything with -v.
            $listed = array_values(array_filter(
                $result['files'],
                fn (array $file): bool => $this->output->isVerbose() || $file['kind'] === TenantFileTransferService::KIND_WEBSITE_MEDIA
            ));
            if ($listed !== []) {
                $this->table(
                    ['On '.$fromNode->name, 'On '.$currentNode->name, $dryRun ? 'Would' : 'Done'],
                    array_map(fn (array $file): array => [
                        $file['path'],
                        $file['destination'],
                        $file['action'] === 'in_place' ? 'already there' : ($dryRun ? 'copy' : 'copied'),
                    ], $listed)
                );
            }

            if ($result['settings_changed'] !== []) {
                $this->line($dryRun ? 'Settings that would change:' : 'Settings changed:');
                foreach ($result['settings_changed'] as $key) {
                    $this->line(' - '.$key);
                }
            } else {
                $this->line($dryRun ? 'No setting would change.' : 'No setting changed.');
            }

            foreach (array_slice($result['failed'], 0, 20) as $failure) {
                $this->line(' - '.$failure['kind'].' '.$failure['path'].': '.$failure['reason']);
            }

            if (! $dryRun) {
                $migration->addLogEntry('gym_files_repair', $result['message'], [
                    'from_node_id' => (int) $fromNode->id,
                    'kinds' => $kinds,
                    'counts' => $result['counts'],
                    'settings_changed' => $result['settings_changed'],
                    'failed' => array_slice($result['failed'], 0, 50),
                ]);
            }

            if (! $result['success']) {
                $this->error($result['message']);

                return self::FAILURE;
            }

            $this->info($result['message']);

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Could not copy the files: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * The kinds to copy: every kind, or the ones named with --only.
     *
     * @return list<string>|null null when --only names an unknown kind
     */
    private function kinds(): ?array
    {
        $only = trim((string) $this->option('only'));
        if ($only === '') {
            return TenantFileTransferService::KINDS;
        }

        $kinds = array_values(array_unique(array_filter(array_map('trim', explode(',', $only)))));
        $unknown = array_diff($kinds, TenantFileTransferService::KINDS);
        if ($kinds === [] || $unknown !== []) {
            $this->error('Unknown kind: '.implode(', ', $unknown ?: [$only]).'. Kinds: '.implode(', ', TenantFileTransferService::KINDS).'.');

            return null;
        }

        // In the move's own order, so the folder sweep finds what the others placed.
        return array_values(array_intersect(TenantFileTransferService::KINDS, $kinds));
    }

    private function resolveGym(string $input): ?Gym
    {
        if ($input === '') {
            return null;
        }

        if (ctype_digit($input)) {
            return Gym::query()->find((int) $input);
        }

        return Gym::query()
            ->where('uuid', $input)
            ->orWhere('subdomain', $input)
            ->first();
    }

    private function resolveNode(string $input): ?ServerNode
    {
        if (strcasecmp($input, 'admin') === 0) {
            return $this->adminNode();
        }

        if (ctype_digit($input)) {
            return ServerNode::query()->find((int) $input);
        }

        return ServerNode::query()
            ->where('uuid', $input)
            ->orWhere('name', $input)
            ->first();
    }

    private function adminNode(): ?ServerNode
    {
        return ServerNode::query()->where('is_admin_node', true)->orderBy('id')->first();
    }
}
