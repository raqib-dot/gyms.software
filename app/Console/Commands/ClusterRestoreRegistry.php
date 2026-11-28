<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ClusterRestoreRegistry extends Command
{
    protected $signature = 'cluster:restore-registry {--path= : Backup file path} {--dry-run : Validate and report changes without writing}';

    protected $description = 'Restore cluster control-plane metadata from a registry backup file.';

    public function handle(): int
    {
        if (!Schema::hasTable('settings') || !Schema::hasTable('server_nodes') || !Schema::hasTable('gyms')) {
            $this->error('Required tables are missing. Expected: settings, server_nodes, gyms.');
            return self::FAILURE;
        }

        $path = $this->resolveBackupPath((string) ($this->option('path') ?? ''));
        if ($path === null) {
            $this->error('No backup file found. Provide --path or create a backup first.');
            return self::FAILURE;
        }

        $payload = $this->loadPayload($path);
        if ($payload === null) {
            $this->error('Backup payload is invalid: ' . $path);
            return self::FAILURE;
        }

        $settings = is_array($payload['settings'] ?? null) ? $payload['settings'] : [];
        $nodes = is_array($payload['server_nodes'] ?? null) ? $payload['server_nodes'] : [];
        $gyms = is_array($payload['gyms'] ?? null) ? $payload['gyms'] : [];

        $changeReport = $this->buildChangeReport($settings, $nodes, $gyms);
        $this->renderReport($path, $changeReport, (bool) $this->option('dry-run'));

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        DB::transaction(function () use ($settings, $nodes, $gyms): void {
            $this->restoreSettings($settings);
            $nodeIdMap = $this->restoreServerNodes($nodes);
            $this->restoreGymAssignments($gyms, $nodes, $nodeIdMap);
        });

        // The rows were written straight to the table, so drop what Setting::get
        // cached before the restore. After the commit, so no request can cache
        // the old value again in between.
        foreach ($settings as $setting) {
            $key = is_array($setting) ? trim((string) ($setting['key'] ?? '')) : '';
            if ($key !== '') {
                Cache::forget('setting.' . $key);
            }
        }

        $this->info('Cluster registry restore completed.');
        return self::SUCCESS;
    }

    private function resolveBackupPath(string $pathOption): ?string
    {
        $pathOption = trim($pathOption);
        if ($pathOption !== '') {
            return is_file($pathOption) ? $pathOption : null;
        }

        $backupDir = storage_path('app/cluster/registry-backups');
        if (!is_dir($backupDir)) {
            return null;
        }

        $files = glob($backupDir . DIRECTORY_SEPARATOR . 'cluster-registry-*');
        if (!is_array($files) || $files === []) {
            return null;
        }

        usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

        return $files[0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadPayload(string $path): ?array
    {
        $raw = @file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        $raw = trim($raw);
        $json = null;

        if (str_starts_with($raw, 'ENC1')) {
            $cipher = trim(substr($raw, 4));
            try {
                $json = decrypt($cipher);
            } catch (\Throwable) {
                return null;
            }
        } else {
            $json = $raw;
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return null;
        }

        if (!isset($decoded['version']) || (int) $decoded['version'] !== 1) {
            return null;
        }

        return $decoded;
    }

    /**
     * @param array<int, mixed> $settings
     * @param array<int, mixed> $nodes
     * @param array<int, mixed> $gyms
     * @return array<string, mixed>
     */
    private function buildChangeReport(array $settings, array $nodes, array $gyms): array
    {
        $existingSettings = DB::table('settings')
            ->whereIn('key', collect($settings)->pluck('key')->filter()->all())
            ->pluck('key')
            ->all();
        $existingSettingsLookup = array_fill_keys(array_map('strval', $existingSettings), true);

        $settingsInsert = 0;
        $settingsUpdate = 0;
        foreach ($settings as $setting) {
            $key = is_array($setting) ? (string) ($setting['key'] ?? '') : '';
            if ($key === '') {
                continue;
            }

            if (isset($existingSettingsLookup[$key])) {
                $settingsUpdate++;
            } else {
                $settingsInsert++;
            }
        }

        $nodeUuids = collect($nodes)->pluck('uuid')->filter()->all();
        $existingNodeUuids = DB::table('server_nodes')
            ->whereIn('uuid', $nodeUuids)
            ->pluck('uuid')
            ->all();
        $existingNodeLookup = array_fill_keys(array_map('strval', $existingNodeUuids), true);

        $nodesInsert = 0;
        $nodesUpdate = 0;
        foreach ($nodes as $node) {
            $uuid = is_array($node) ? (string) ($node['uuid'] ?? '') : '';
            if ($uuid === '') {
                continue;
            }

            if (isset($existingNodeLookup[$uuid])) {
                $nodesUpdate++;
            } else {
                $nodesInsert++;
            }
        }

        $gymUuids = collect($gyms)->pluck('uuid')->filter()->all();
        $existingGymUuids = DB::table('gyms')
            ->whereIn('uuid', $gymUuids)
            ->pluck('uuid')
            ->all();
        $existingGymLookup = array_fill_keys(array_map('strval', $existingGymUuids), true);

        $gymsUpdate = 0;
        $gymsMissing = [];
        foreach ($gyms as $gym) {
            $uuid = is_array($gym) ? (string) ($gym['uuid'] ?? '') : '';
            if ($uuid === '') {
                continue;
            }

            if (isset($existingGymLookup[$uuid])) {
                $gymsUpdate++;
            } else {
                $gymsMissing[] = $uuid;
            }
        }

        return [
            'settings_insert' => $settingsInsert,
            'settings_update' => $settingsUpdate,
            'nodes_insert' => $nodesInsert,
            'nodes_update' => $nodesUpdate,
            'gyms_update' => $gymsUpdate,
            'gyms_missing' => $gymsMissing,
        ];
    }

    /**
     * @param array<int, mixed> $settings
     */
    private function restoreSettings(array $settings): void
    {
        foreach ($settings as $setting) {
            if (!is_array($setting)) {
                continue;
            }

            $key = trim((string) ($setting['key'] ?? ''));
            if ($key === '') {
                continue;
            }

            $exists = DB::table('settings')->where('key', $key)->exists();
            if ($exists) {
                DB::table('settings')
                    ->where('key', $key)
                    ->update([
                        'value' => $setting['value'] ?? null,
                        'type' => (string) ($setting['type'] ?? 'string'),
                        'updated_at' => now(),
                    ]);
            } else {
                DB::table('settings')->insert([
                    'key' => $key,
                    'value' => $setting['value'] ?? null,
                    'type' => (string) ($setting['type'] ?? 'string'),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * @param array<int, mixed> $nodes
     * @return array<string, int> uuid => id
     */
    private function restoreServerNodes(array $nodes): array
    {
        $columns = Schema::getColumnListing('server_nodes');
        $allowed = array_fill_keys($columns, true);

        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            $uuid = trim((string) ($node['uuid'] ?? ''));
            if ($uuid === '') {
                continue;
            }

            $update = [];
            foreach ($node as $key => $value) {
                if (!is_string($key)) {
                    continue;
                }

                if ($key === 'id' || !isset($allowed[$key])) {
                    continue;
                }

                $update[$key] = $value;
            }

            $update['updated_at'] = now();
            if (isset($allowed['created_at']) && !array_key_exists('created_at', $update)) {
                $update['created_at'] = now();
            }

            DB::table('server_nodes')->updateOrInsert(
                ['uuid' => $uuid],
                $update
            );
        }

        return DB::table('server_nodes')->pluck('id', 'uuid')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * @param array<int, mixed> $gyms
     * @param array<int, mixed> $nodes
     * @param array<string, int> $nodeIdMap
     */
    private function restoreGymAssignments(array $gyms, array $nodes, array $nodeIdMap): void
    {
        $nodeIdToUuid = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            $legacyId = isset($node['id']) ? (int) $node['id'] : null;
            $uuid = isset($node['uuid']) ? (string) $node['uuid'] : '';
            if ($legacyId === null || $legacyId <= 0 || trim($uuid) === '') {
                continue;
            }

            $nodeIdToUuid[$legacyId] = $uuid;
        }

        $columns = Schema::getColumnListing('gyms');
        $allowed = array_fill_keys($columns, true);

        foreach ($gyms as $gym) {
            if (!is_array($gym)) {
                continue;
            }

            $uuid = trim((string) ($gym['uuid'] ?? ''));
            if ($uuid === '') {
                continue;
            }

            $updates = [];

            if (isset($allowed['subdomain'])) {
                $updates['subdomain'] = $gym['subdomain'] ?? null;
            }

            if (isset($allowed['cloudflare_hostname_id'])) {
                $updates['cloudflare_hostname_id'] = $gym['cloudflare_hostname_id'] ?? null;
            }

            if (isset($allowed['custom_domain'])) {
                $updates['custom_domain'] = $gym['custom_domain'] ?? null;
            }

            if (isset($allowed['custom_domain_hostname_id'])) {
                $updates['custom_domain_hostname_id'] = $gym['custom_domain_hostname_id'] ?? null;
            }

            if (isset($allowed['tenant_database'])) {
                $updates['tenant_database'] = $gym['tenant_database'] ?? null;
            }

            if (isset($allowed['server_node_id'])) {
                $legacyServerNodeId = isset($gym['server_node_id']) ? (int) $gym['server_node_id'] : null;
                $serverNodeUuid = $legacyServerNodeId !== null ? ($nodeIdToUuid[$legacyServerNodeId] ?? null) : null;
                $updates['server_node_id'] = $serverNodeUuid ? ($nodeIdMap[$serverNodeUuid] ?? null) : null;
            }

            if (isset($allowed['pending_server_node_id'])) {
                $legacyPendingNodeId = isset($gym['pending_server_node_id']) ? (int) $gym['pending_server_node_id'] : null;
                $pendingNodeUuid = $legacyPendingNodeId !== null ? ($nodeIdToUuid[$legacyPendingNodeId] ?? null) : null;
                $updates['pending_server_node_id'] = $pendingNodeUuid ? ($nodeIdMap[$pendingNodeUuid] ?? null) : null;
            }

            if (isset($allowed['updated_at'])) {
                $updates['updated_at'] = now();
            }

            DB::table('gyms')
                ->where('uuid', $uuid)
                ->update($updates);
        }
    }

    /**
     * @param array<string, mixed> $report
     */
    private function renderReport(string $path, array $report, bool $dryRun): void
    {
        $this->info($dryRun ? 'Cluster registry restore dry-run report' : 'Cluster registry restore plan');
        $this->line('File: ' . $path);
        $this->line('Settings: +' . (int) ($report['settings_insert'] ?? 0) . ' new, ~' . (int) ($report['settings_update'] ?? 0) . ' update');
        $this->line('Server nodes: +' . (int) ($report['nodes_insert'] ?? 0) . ' new, ~' . (int) ($report['nodes_update'] ?? 0) . ' update');
        $this->line('Gym assignments: ~' . (int) ($report['gyms_update'] ?? 0) . ' update');

        $missing = array_values(array_unique(array_map('strval', (array) ($report['gyms_missing'] ?? []))));
        if ($missing !== []) {
            $this->warn('Gyms missing locally (skipped): ' . count($missing));
            foreach (array_slice($missing, 0, 10) as $uuid) {
                $this->line(' - ' . $uuid);
            }
        }
    }
}
