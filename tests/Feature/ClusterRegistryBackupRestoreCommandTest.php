<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClusterRegistryBackupRestoreCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function backup_and_restore_round_trips_cluster_registry_metadata(): void
    {
        $node = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'EU-1',
            'url' => 'https://eu-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token-a'),
            'api_token_encrypted' => encrypt('token-a'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gymData = [
            'server_node_id' => $node->id,
        ];
        if (Schema::hasColumn('gyms', 'subdomain')) {
            $gymData['subdomain'] = 'alpha';
        }
        if (Schema::hasColumn('gyms', 'cloudflare_hostname_id')) {
            $gymData['cloudflare_hostname_id'] = 'cf-host-001';
        }
        if (Schema::hasColumn('gyms', 'custom_domain')) {
            $gymData['custom_domain'] = 'members.alpha.test';
        }
        if (Schema::hasColumn('gyms', 'custom_domain_hostname_id')) {
            $gymData['custom_domain_hostname_id'] = 'cf-custom-host-001';
        }
        if (Schema::hasColumn('gyms', 'tenant_database')) {
            $gymData['tenant_database'] = 'gym_alpha';
        }

        $gym = Gym::factory()->create($gymData);

        Setting::set('cluster.admin_base_url', 'https://admin-a.example.test');
        Setting::set('cluster.runtime_role', 'admin');

        $backupPath = storage_path('framework/testing/cluster-registry-test.json');
        if (is_file($backupPath)) {
            @unlink($backupPath);
        }

        $this->assertSame(0, Artisan::call('cluster:backup-registry', [
            '--path' => $backupPath,
        ]));
        $this->assertFileExists($backupPath);

        Setting::set('cluster.admin_base_url', 'https://changed.example.test');
        $gymMutation = ['server_node_id' => null];
        if (Schema::hasColumn('gyms', 'subdomain')) {
            $gymMutation['subdomain'] = 'changed';
        }
        if (Schema::hasColumn('gyms', 'cloudflare_hostname_id')) {
            $gymMutation['cloudflare_hostname_id'] = 'cf-host-changed';
        }
        if (Schema::hasColumn('gyms', 'custom_domain')) {
            $gymMutation['custom_domain'] = 'members.changed.test';
        }
        if (Schema::hasColumn('gyms', 'custom_domain_hostname_id')) {
            $gymMutation['custom_domain_hostname_id'] = 'cf-custom-host-changed';
        }

        $gym->update($gymMutation);

        $nodeUuid = $node->uuid;
        $node->delete();

        // Ensure IDs can drift before restore.
        ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'US-1',
            'url' => 'https://us-1.example.test',
            'region' => 'us-east',
            'api_token_hash' => bcrypt('token-b'),
            'api_token_encrypted' => encrypt('token-b'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $this->assertSame(0, Artisan::call('cluster:restore-registry', [
            '--path' => $backupPath,
        ]));

        $restoredNode = ServerNode::query()->where('uuid', $nodeUuid)->firstOrFail();
        $gym->refresh();

        $this->assertSame('https://admin-a.example.test', Setting::get('cluster.admin_base_url'));
        $this->assertSame($restoredNode->id, $gym->server_node_id);
        if (Schema::hasColumn('gyms', 'subdomain')) {
            $this->assertSame('alpha', $gym->subdomain);
        }
        if (Schema::hasColumn('gyms', 'cloudflare_hostname_id')) {
            $this->assertSame('cf-host-001', $gym->cloudflare_hostname_id);
        }
        if (Schema::hasColumn('gyms', 'custom_domain')) {
            $this->assertSame('members.alpha.test', $gym->custom_domain);
        }
        if (Schema::hasColumn('gyms', 'custom_domain_hostname_id')) {
            $this->assertSame('cf-custom-host-001', $gym->custom_domain_hostname_id);
        }
    }

    #[Test]
    public function restore_drops_cached_setting_values_so_restored_rows_are_read(): void
    {
        Setting::set('cluster.admin_base_url', 'https://admin-a.example.test');
        Setting::set('cluster.cloudflare.zone_id', 'zone-from-backup');

        $backupPath = storage_path('framework/testing/cluster-registry-cache-test.json');
        if (is_file($backupPath)) {
            @unlink($backupPath);
        }

        $this->assertSame(0, Artisan::call('cluster:backup-registry', [
            '--path' => $backupPath,
        ]));

        // A node that is already serving requests: one key cached with a newer
        // value, one cached as its default because the row is missing.
        Setting::set('cluster.admin_base_url', 'https://changed.example.test');
        Setting::forget('cluster.cloudflare.zone_id');
        $this->assertSame('https://changed.example.test', Setting::get('cluster.admin_base_url'));
        $this->assertSame('', Setting::get('cluster.cloudflare.zone_id', ''));

        $this->assertSame(0, Artisan::call('cluster:restore-registry', [
            '--path' => $backupPath,
        ]));

        $this->assertSame('https://admin-a.example.test', Setting::get('cluster.admin_base_url'));
        $this->assertSame('zone-from-backup', Setting::get('cluster.cloudflare.zone_id', ''));

        @unlink($backupPath);
    }
}
