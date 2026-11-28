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
            'cluster.cloudflare.enabled' => [
                'value' => filter_var(env('CLOUDFLARE_SAAS_ENABLED', false), FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
                'type' => 'boolean',
            ],
            'cluster.cloudflare.api_token' => [
                'value' => (string) env('CLOUDFLARE_SAAS_API_TOKEN', ''),
                'type' => 'encrypted',
            ],
            'cluster.cloudflare.zone_id' => [
                'value' => (string) env('CLOUDFLARE_SAAS_ZONE_ID', ''),
                'type' => 'string',
            ],
            'cluster.cloudflare.base_domain' => [
                'value' => (string) env('CLOUDFLARE_SAAS_BASE_DOMAIN', 'gyms.software'),
                'type' => 'string',
            ],
            'cluster.cloudflare.fallback_origin' => [
                'value' => (string) env('CLOUDFLARE_SAAS_FALLBACK_ORIGIN', ''),
                'type' => 'string',
            ],
        ];

        foreach ($defaults as $key => $definition) {
            $exists = DB::table('settings')->where('key', $key)->exists();
            if ($exists) {
                continue;
            }

            $value = (string) ($definition['value'] ?? '');
            $type = (string) ($definition['type'] ?? 'string');

            if ($type === 'encrypted' && $value !== '') {
                $value = encrypt($value);
            }

            DB::table('settings')->insert([
                'key' => $key,
                'value' => $value,
                'type' => $type,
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
                'cluster.cloudflare.enabled',
                'cluster.cloudflare.api_token',
                'cluster.cloudflare.zone_id',
                'cluster.cloudflare.base_domain',
                'cluster.cloudflare.fallback_origin',
            ])
            ->delete();
    }
};

