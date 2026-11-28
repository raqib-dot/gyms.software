<?php

namespace Tests\Feature;

use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClusterDiagnoseNodeCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_outputs_expected_json_payload_with_remote_checks(): void
    {
        $adminUuid = (string) Str::uuid();

        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.node_id', $adminUuid);
        config()->set('cluster.admin_node_uuid', $adminUuid);
        config()->set('cluster.admin_url', 'https://admin.example.test');
        config()->set('app.url', 'https://admin.example.test');

        // The signed connector resolves the current node's identity from the
        // server_nodes registry, so the admin node must be registered too.
        ServerNode::query()->create([
            'uuid' => $adminUuid,
            'name' => 'Admin Node',
            'url' => 'https://admin.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
            'last_heartbeat_at' => now(),
        ]);

        $node = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Client Node A',
            'url' => 'https://client-a.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('node-token-a'),
            'api_token_encrypted' => encrypt('node-token-a'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'healthy',
            'last_heartbeat_at' => now()->subMinutes(10),
        ]);

        // The signed connector appends nonce query parameters (__cn/cn) to
        // every request, so the fakes must match with a wildcard suffix.
        Http::fake([
            'https://client-a.example.test/api/internal/ping*' => Http::response([
                'success' => true,
                'node_role' => 'client',
                'node_id' => $node->uuid,
                'timestamp' => now()->toIso8601String(),
            ], 200),
            'https://client-a.example.test/api/internal/stats*' => Http::response([
                'success' => true,
                'stats' => [
                    'version' => 4,
                    'timestamp' => now()->toIso8601String(),
                    'tenant_count' => 3,
                    'stripe_sync_ok' => true,
                ],
            ], 200),
        ]);

        $exitCode = Artisan::call('cluster:diagnose-node', [
            'node' => (string) $node->id,
            '--json' => true,
        ]);

        $this->assertSame(0, $exitCode);

        $payload = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame($node->id, data_get($payload, 'node_record.id'));
        $this->assertTrue((bool) data_get($payload, 'node_record.is_stale_by_threshold'));
        $this->assertTrue((bool) data_get($payload, 'monitor_scope.eligible'));
        $this->assertTrue((bool) data_get($payload, 'remote_checks.ping.successful_http'));
        $this->assertTrue((bool) data_get($payload, 'remote_checks.ping.node_id_matches_record'));
        $this->assertTrue((bool) data_get($payload, 'remote_checks.stats.successful_http'));
    }

    public function test_command_reports_missing_node(): void
    {
        $exitCode = Artisan::call('cluster:diagnose-node', [
            'node' => '999999',
            '--json' => true,
            '--skip-remote' => true,
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Server node not found', Artisan::output());
    }
}
