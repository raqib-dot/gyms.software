<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (!DB::getSchemaBuilder()->hasTable('settings')) {
            return;
        }

        $defaults = [
            'cluster.launch.runcloud.api_token' => [
                'value' => '',
                'type' => 'encrypted',
            ],
            'cluster.launch.vultr.accounts' => [
                'value' => '',
                'type' => 'encrypted',
            ],
            'cluster.launch.github.api_token' => [
                'value' => '',
                'type' => 'encrypted',
            ],
            'cluster.launch.github.default_repo' => [
                'value' => json_encode([
                    'owner' => '',
                    'name' => '',
                    'branch' => 'main',
                ], JSON_UNESCAPED_SLASHES),
                'type' => 'json',
            ],
            'cluster.launch.runcloud.defaults' => [
                'value' => json_encode([
                    'webServerType' => 'nginx',
                    'installationType' => 'native',
                    'databaseType' => 'mariadb',
                    'stack' => 'nativenginx',
                    'phpVersion' => 'php84',
                ], JSON_UNESCAPED_SLASHES),
                'type' => 'json',
            ],
            'cluster.launch.bootstrap_ssh.private_key' => [
                'value' => '',
                'type' => 'encrypted',
            ],
            'cluster.launch.bootstrap_ssh.username' => [
                'value' => 'root',
                'type' => 'string',
            ],
        ];

        foreach ($defaults as $key => $definition) {
            if (DB::table('settings')->where('key', $key)->exists()) {
                continue;
            }

            DB::table('settings')->insert([
                'key' => $key,
                'value' => (string) ($definition['value'] ?? ''),
                'type' => (string) ($definition['type'] ?? 'string'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (!DB::getSchemaBuilder()->hasTable('settings')) {
            return;
        }

        DB::table('settings')->whereIn('key', [
            'cluster.launch.runcloud.api_token',
            'cluster.launch.vultr.accounts',
            'cluster.launch.github.api_token',
            'cluster.launch.github.default_repo',
            'cluster.launch.runcloud.defaults',
            'cluster.launch.bootstrap_ssh.private_key',
            'cluster.launch.bootstrap_ssh.username',
        ])->delete();
    }
};
