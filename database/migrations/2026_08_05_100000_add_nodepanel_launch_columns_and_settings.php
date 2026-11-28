<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('server_node_launches')) {
            Schema::table('server_node_launches', function (Blueprint $table): void {
                // NodePanel resource ids are prefixed ULID strings (srv_…, site_…, db_…).
                if (!Schema::hasColumn('server_node_launches', 'nodepanel_server_id')) {
                    $table->string('nodepanel_server_id', 64)->nullable()->index()->after('vultr_instance_ip');
                }
                if (!Schema::hasColumn('server_node_launches', 'nodepanel_site_id')) {
                    $table->string('nodepanel_site_id', 64)->nullable()->index()->after('nodepanel_server_id');
                }
                if (!Schema::hasColumn('server_node_launches', 'nodepanel_database_id')) {
                    $table->string('nodepanel_database_id', 64)->nullable()->index()->after('nodepanel_site_id');
                }
            });
        }

        if (!DB::getSchemaBuilder()->hasTable('settings')) {
            return;
        }

        $defaults = [
            'cluster.launch.nodepanel.base_url' => [
                'value' => '',
                'type' => 'string',
            ],
            'cluster.launch.nodepanel.api_token' => [
                'value' => '',
                'type' => 'encrypted',
            ],
            'cluster.launch.nodepanel.defaults' => [
                'value' => json_encode([
                    'siteType' => 'laravel',
                    'phpVersion' => '8.4',
                    'databaseEngine' => 'mariadb',
                ], JSON_UNESCAPED_SLASHES),
                'type' => 'json',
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
        if (Schema::hasTable('server_node_launches')) {
            Schema::table('server_node_launches', function (Blueprint $table): void {
                foreach (['nodepanel_server_id', 'nodepanel_site_id', 'nodepanel_database_id'] as $column) {
                    if (Schema::hasColumn('server_node_launches', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (DB::getSchemaBuilder()->hasTable('settings')) {
            DB::table('settings')->whereIn('key', [
                'cluster.launch.nodepanel.base_url',
                'cluster.launch.nodepanel.api_token',
                'cluster.launch.nodepanel.defaults',
            ])->delete();
        }
    }
};
