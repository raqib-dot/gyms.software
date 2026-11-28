<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Services\TenantMigrationService;
use Illuminate\Console\Command;

class ClusterMoveGym extends Command
{
    protected $signature = 'cluster:move-gym
        {gym : Gym id, uuid, or slug}
        {target : Target node id, uuid, name, or URL. "admin" moves the gym onto the admin node}
        {--dry-run : Run preflight checks only}
        {--json : Emit JSON output}';

    protected $description = 'Automate moving a single gym between cluster nodes with preflight validation';

    public function handle(TenantMigrationService $migrationService): int
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            $this->emitError('This command can only run on admin nodes.');
            return self::FAILURE;
        }

        $gymInput = trim((string) $this->argument('gym'));
        $targetInput = trim((string) $this->argument('target'));
        $dryRun = (bool) $this->option('dry-run');
        $asJson = (bool) $this->option('json');

        $gym = $this->resolveGym($gymInput);
        if (!$gym) {
            $this->emitPayload([
                'success' => false,
                'message' => "Gym '{$gymInput}' not found.",
            ], $asJson);

            return self::FAILURE;
        }

        $targetNode = $this->resolveNode($targetInput);
        if (!$targetNode) {
            $this->emitPayload([
                'success' => false,
                'message' => "Target node '{$targetInput}' not found.",
            ], $asJson);

            return self::FAILURE;
        }

        $preflight = $migrationService->previewMove($gym, $targetNode);
        $preflightOk = (bool) ($preflight['success'] ?? false);

        if ($dryRun) {
            $payload = [
                'success' => $preflightOk,
                'dry_run' => true,
                'gym' => $this->serializeGym($gym),
                'target_node' => $this->serializeNode($targetNode),
                'preflight' => $preflight,
            ];

            $this->emitPayload($payload, $asJson);

            return $preflightOk ? self::SUCCESS : self::FAILURE;
        }

        if (!$preflightOk) {
            $payload = [
                'success' => false,
                'dry_run' => false,
                'gym' => $this->serializeGym($gym),
                'target_node' => $this->serializeNode($targetNode),
                'message' => (string) ($preflight['reason'] ?? 'Preflight failed.'),
                'preflight' => $preflight,
            ];

            $this->emitPayload($payload, $asJson);

            return self::FAILURE;
        }

        $result = $migrationService->migrate($gym, $targetNode);
        $ok = (bool) ($result['success'] ?? false);

        $payload = [
            'success' => $ok,
            'dry_run' => false,
            'gym' => $this->serializeGym($gym->fresh()),
            'target_node' => $this->serializeNode($targetNode),
            'message' => (string) ($result['message'] ?? ($ok ? 'Tenant migrated successfully.' : 'Tenant migration failed.')),
            'migration_id' => isset($result['migration_id']) && is_numeric($result['migration_id']) ? (int) $result['migration_id'] : null,
        ];

        $this->emitPayload($payload, $asJson);

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function resolveGym(string $input): ?Gym
    {
        if (is_numeric($input)) {
            return Gym::query()->find((int) $input);
        }

        return Gym::query()
            ->where('uuid', $input)
            ->orWhere('slug', $input)
            ->first();
    }

    private function resolveNode(string $input): ?ServerNode
    {
        if (strcasecmp($input, 'admin') === 0) {
            return ServerNode::query()->where('is_admin_node', true)->orderBy('id')->first();
        }

        if (is_numeric($input)) {
            return ServerNode::query()->find((int) $input);
        }

        return ServerNode::query()
            ->where('uuid', $input)
            ->orWhere('name', $input)
            ->orWhere('url', $input)
            ->first();
    }

    /**
     * @return array<string,mixed>
     */
    private function serializeGym(?Gym $gym): array
    {
        if (!$gym) {
            return [];
        }

        return [
            'id' => (int) $gym->id,
            'uuid' => (string) $gym->uuid,
            'name' => (string) $gym->name,
            'server_node_id' => $gym->server_node_id ? (int) $gym->server_node_id : null,
            'pending_server_node_id' => $gym->pending_server_node_id ? (int) $gym->pending_server_node_id : null,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function serializeNode(?ServerNode $node): array
    {
        if (!$node) {
            return [];
        }

        return [
            'id' => (int) $node->id,
            'uuid' => (string) $node->uuid,
            'name' => (string) $node->name,
            'url' => (string) $node->url,
            'status' => (string) $node->status,
            'health_status' => (string) $node->health_status,
        ];
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function emitPayload(array $payload, bool $asJson): void
    {
        if ($asJson) {
            $this->line((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return;
        }

        if (!empty($payload['gym'])) {
            $gym = is_array($payload['gym']) ? $payload['gym'] : [];
            $this->line(sprintf(
                'Gym: %s (id=%s, uuid=%s)',
                (string) ($gym['name'] ?? 'unknown'),
                (string) ($gym['id'] ?? 'n/a'),
                (string) ($gym['uuid'] ?? 'n/a')
            ));
        }

        if (!empty($payload['target_node'])) {
            $node = is_array($payload['target_node']) ? $payload['target_node'] : [];
            $this->line(sprintf(
                'Target node: %s (id=%s, uuid=%s)',
                (string) ($node['name'] ?? 'unknown'),
                (string) ($node['id'] ?? 'n/a'),
                (string) ($node['uuid'] ?? 'n/a')
            ));
        }

        if (!empty($payload['dry_run'])) {
            $preflight = is_array($payload['preflight'] ?? null) ? $payload['preflight'] : [];
            $passed = (bool) ($preflight['passed'] ?? false);
            if ($passed) {
                $this->info('Preflight passed.');
            } else {
                $this->error('Preflight failed: ' . (string) ($preflight['reason'] ?? 'unknown'));
            }
            return;
        }

        if ((bool) ($payload['success'] ?? false)) {
            $message = (string) ($payload['message'] ?? 'Success.');
            $this->info($message);
            if (!empty($payload['migration_id'])) {
                $this->line('Migration ID: ' . (int) $payload['migration_id']);
            }
            return;
        }

        $this->error((string) ($payload['message'] ?? 'Command failed.'));
    }

    private function emitError(string $message): void
    {
        if ((bool) $this->option('json')) {
            $this->line((string) json_encode([
                'success' => false,
                'message' => $message,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return;
        }

        $this->error($message);
    }
}

