<?php

namespace Tests\Feature;

use App\Models\ServerNode;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClusterSyncRuntimeRegistryCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_syncs_local_and_admin_registry_rows_and_runtime_settings(): void
    {
        config()->set('cluster.node_role', 'client');

        $nodeUuid = (string) Str::uuid();
        $adminUuid = (string) Str::uuid();

        $this->assertSame(0, Artisan::call('cluster:sync-runtime-registry', [
            '--node-id' => $nodeUuid,
            '--node-url' => 'https://europe-7.gyms.software',
            '--node-token' => 'node-token-123',
            '--admin-node-uuid' => $adminUuid,
            '--admin-url' => 'https://gyms.software',
        ]));

        $localNode = ServerNode::query()->where('uuid', $nodeUuid)->first();
        $this->assertNotNull($localNode);
        $this->assertFalse((bool) $localNode->is_admin_node);
        $this->assertSame('https://europe-7.gyms.software', rtrim((string) $localNode->url, '/'));
        $this->assertNotEmpty((string) $localNode->api_token_encrypted);

        $adminNode = ServerNode::query()->where('uuid', $adminUuid)->first();
        $this->assertNotNull($adminNode);
        $this->assertTrue((bool) $adminNode->is_admin_node);
        $this->assertSame('https://gyms.software', rtrim((string) $adminNode->url, '/'));

        $this->assertSame('client', (string) Setting::get('cluster.runtime_role'));
        $this->assertSame('local', (string) Setting::get('cluster.auth_strategy'));
        $this->assertSame($nodeUuid, (string) Setting::get('cluster.node_uuid'));
        $this->assertSame($adminUuid, (string) Setting::get('cluster.admin_node_uuid'));
        $this->assertSame('https://gyms.software', rtrim((string) Setting::get('cluster.admin_base_url'), '/'));
    }
}

