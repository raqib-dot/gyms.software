<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ClusterBackupRegistry extends Command
{
    protected $signature = 'cluster:backup-registry {--path= : Output file path} {--encrypt : Encrypt backup payload}';

    protected $description = 'Backup cluster control-plane metadata (settings, server nodes, gym assignments).';

    public function handle(): int
    {
        if (!Schema::hasTable('settings') || !Schema::hasTable('server_nodes') || !Schema::hasTable('gyms')) {
            $this->error('Required tables are missing. Expected: settings, server_nodes, gyms.');
            return self::FAILURE;
        }

        $preferredGymColumns = [
            'id',
            'uuid',
            'name',
            'subdomain',
            'cloudflare_hostname_id',
            'custom_domain',
            'custom_domain_hostname_id',
            'tenant_database',
            'server_node_id',
            'pending_server_node_id',
            'created_at',
            'updated_at',
        ];
        $availableGymColumns = Schema::getColumnListing('gyms');
        $gymColumns = array_values(array_intersect($preferredGymColumns, $availableGymColumns));

        $payload = [
            'version' => 1,
            'generated_at' => now()->toIso8601String(),
            'generated_by' => 'cluster:backup-registry',
            'settings' => DB::table('settings')
                ->where('key', 'like', 'cluster.%')
                ->orderBy('key')
                ->get(['key', 'value', 'type'])
                ->map(fn (object $row): array => [
                    'key' => (string) $row->key,
                    'value' => $row->value,
                    'type' => (string) $row->type,
                ])
                ->all(),
            'server_nodes' => DB::table('server_nodes')
                ->orderBy('id')
                ->get()
                ->map(fn (object $row): array => (array) $row)
                ->all(),
            'gyms' => DB::table('gyms')
                ->orderBy('id')
                ->get($gymColumns)
                ->map(fn (object $row): array => (array) $row)
                ->all(),
        ];

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            $this->error('Failed to encode registry backup payload.');
            return self::FAILURE;
        }

        $encrypt = (bool) $this->option('encrypt');
        $path = $this->resolvePath((string) ($this->option('path') ?? ''), $encrypt);

        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->error('Failed to create backup directory: ' . $dir);
            return self::FAILURE;
        }

        $contents = $encrypt ? ("ENC1\n" . encrypt($json)) : $json;
        if (@file_put_contents($path, $contents) === false) {
            $this->error('Failed to write backup file: ' . $path);
            return self::FAILURE;
        }

        $this->info('Cluster registry backup created.');
        $this->line('Path: ' . $path);
        $this->line('Encrypted: ' . ($encrypt ? 'yes' : 'no'));
        $this->line('Settings: ' . count($payload['settings']));
        $this->line('Server nodes: ' . count($payload['server_nodes']));
        $this->line('Gyms: ' . count($payload['gyms']));

        return self::SUCCESS;
    }

    private function resolvePath(string $pathOption, bool $encrypt): string
    {
        $pathOption = trim($pathOption);
        if ($pathOption !== '') {
            return $pathOption;
        }

        $filename = sprintf(
            'cluster-registry-%s.%s',
            now()->format('Ymd-His'),
            $encrypt ? 'enc' : 'json'
        );

        return storage_path('app/cluster/registry-backups/' . $filename);
    }
}
