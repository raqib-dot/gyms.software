<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\ServerNode;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClusterPromoteAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function promote_admin_updates_node_flags_and_runtime_settings(): void
    {
        $oldAdmin = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin A',
            'url' => 'https://admin-a.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token-a'),
            'api_token_encrypted' => encrypt('token-a'),
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $newAdmin = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin B',
            'url' => 'https://admin-b.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token-b'),
            'api_token_encrypted' => encrypt('token-b'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.node_id', $newAdmin->uuid);
        Setting::set('cluster.runtime_role', 'client');

        $this->assertSame(0, Artisan::call('cluster:promote-admin', [
            '--node-uuid' => $newAdmin->uuid,
            '--admin-url' => 'https://admin-new.example.test',
        ]));

        $this->assertFalse((bool) $oldAdmin->fresh()->is_admin_node);
        $this->assertTrue((bool) $newAdmin->fresh()->is_admin_node);
        $this->assertSame('https://admin-new.example.test', Setting::get('cluster.admin_base_url'));
        $this->assertSame($newAdmin->uuid, Setting::get('cluster.admin_node_uuid'));
        $this->assertSame('admin', Setting::get('cluster.runtime_role'));
        $this->assertSame('local', Setting::get('cluster.auth_strategy'));
    }
}
