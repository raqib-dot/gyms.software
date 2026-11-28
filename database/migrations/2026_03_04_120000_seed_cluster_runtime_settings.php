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

        $adminNodeUuid = null;
        $adminUrl = null;

        if (DB::getSchemaBuilder()->hasTable('server_nodes')) {
            $adminNode = DB::table('server_nodes')
                ->where('is_admin_node', true)
                ->first(['uuid', 'url']);

            $adminNodeUuid = is_object($adminNode) ? ($adminNode->uuid ?? null) : null;
            $adminUrl = is_object($adminNode) ? ($adminNode->url ?? null) : null;
        }

        $defaults = [
            'cluster.runtime_role' => [
                'value' => (string) env('NODE_ROLE', 'admin'),
                'type' => 'string',
            ],
            'cluster.auth_strategy' => [
                'value' => 'local',
                'type' => 'string',
            ],
            'cluster.admin_hosts_tenants' => [
                'value' => filter_var(env('CLUSTER_ADMIN_HOSTS_TENANTS', true), FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
                'type' => 'boolean',
            ],
            'cluster.admin_node_uuid' => [
                'value' => $adminNodeUuid ?: '',
                'type' => 'string',
            ],
            'cluster.admin_base_url' => [
                'value' => $adminUrl ?: (string) env('CLUSTER_ADMIN_URL', env('APP_URL', '')),
                'type' => 'string',
            ],
        ];

        foreach ($defaults as $key => $definition) {
            $exists = DB::table('settings')->where('key', $key)->exists();
            if ($exists) {
                continue;
            }

            DB::table('settings')->insert([
                'key' => $key,
                'value' => $definition['value'],
                'type' => $definition['type'],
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

        DB::table('settings')
            ->whereIn('key', [
                'cluster.runtime_role',
                'cluster.auth_strategy',
                'cluster.admin_hosts_tenants',
                'cluster.admin_node_uuid',
                'cluster.admin_base_url',
            ])
            ->delete();
    }
};
