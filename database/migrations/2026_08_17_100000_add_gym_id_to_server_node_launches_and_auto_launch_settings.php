<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('server_node_launches') && ! Schema::hasColumn('server_node_launches', 'gym_id')) {
            Schema::table('server_node_launches', function (Blueprint $table): void {
                // Set when a launch provisions a gym's own node (auto-launch after
                // paid signup). Admin-triggered launches leave it null.
                $table->foreignId('gym_id')
                    ->nullable()
                    ->after('server_node_id')
                    ->constrained('gyms')
                    ->nullOnDelete();
            });
        }

        if (! DB::getSchemaBuilder()->hasTable('settings')) {
            return;
        }

        $defaults = [
            'cluster.launch.auto.enabled' => ['value' => '0', 'type' => 'boolean'],
            'cluster.launch.auto.vultr_account_id' => ['value' => '', 'type' => 'string'],
            'cluster.launch.auto.plan' => ['value' => 'vc2-1c-1gb', 'type' => 'string'],
            'cluster.launch.auto.os_id' => ['value' => '', 'type' => 'string'],
        ];

        foreach ($defaults as $key => $definition) {
            if (DB::table('settings')->where('key', $key)->exists()) {
                continue;
            }

            DB::table('settings')->insert([
                'key' => $key,
                'value' => (string) $definition['value'],
                'type' => (string) $definition['type'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('server_node_launches') && Schema::hasColumn('server_node_launches', 'gym_id')) {
            Schema::table('server_node_launches', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('gym_id');
            });
        }

        if (DB::getSchemaBuilder()->hasTable('settings')) {
            DB::table('settings')->whereIn('key', [
                'cluster.launch.auto.enabled',
                'cluster.launch.auto.vultr_account_id',
                'cluster.launch.auto.plan',
                'cluster.launch.auto.os_id',
            ])->delete();
        }
    }
};
