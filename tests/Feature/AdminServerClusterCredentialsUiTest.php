<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminServerClusterCredentialsUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_servers_index_payload_exposes_register_and_launch_urls(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $response = $this->get(route('admin.servers.index'));

        $response->assertOk();
        $response->assertSee('id="admin-server-nodes-root"', false);
        $response->assertViewHas('serverNodesPayload', function (array $payload): bool {
            return $payload['urls']['create'] === route('admin.servers.create')
                && $payload['urls']['launchCreate'] === route('admin.servers.launch.create')
                && $payload['urls']['registerCurrent'] === route('admin.servers.register-current')
                && $payload['urls']['data'] === route('admin.servers.data');
        });
    }

    public function test_servers_data_endpoint_returns_node_rows(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('client-node-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'max_tenants' => 50,
        ]);

        $response = $this->getJson(route('admin.servers.data'));

        $response->assertOk();
        $response->assertJsonPath('nodes.0.name', 'europe-1');
        $response->assertJsonPath('nodes.0.state', 'offline');
        $response->assertJsonPath('nodes.0.maxTenants', 50);
        $response->assertJsonPath('summary.nodesTotal', 1);
        $response->assertJsonStructure([
            'generatedAt',
            'heartbeat' => ['interval', 'staleAfter'],
            'cluster' => ['monitor', 'pendingMoves'],
            'summary',
            'nodes',
            'alerts',
            'regions',
            'incidents',
            'launches',
            'currentServer',
            'urls',
        ]);
    }

    public function test_create_page_shows_cluster_id_field_for_node_id_configuration(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $response = $this->get(route('admin.servers.create'));

        $response->assertOk();
        $response->assertSee('id="admin-server-node-create-root"', false);
        $response->assertSee('id="admin-server-node-create-props"', false);
        $response->assertViewHas('serverNodeCreatePayload', function (array $payload): bool {
            return Str::isUuid($payload['node']['uuid'])
                && $payload['node']['status'] === 'active'
                && $payload['urls']['store'] === route('admin.servers.store')
                && $payload['urls']['launchCreate'] === route('admin.servers.launch.create')
                && $payload['urls']['index'] === route('admin.servers.index')
                && collect($payload['options']['regions'])->pluck('value')->contains('eu-west');
        });
    }

    public function test_show_page_displays_cluster_api_token_and_node_id_for_client_server(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $nodeId = (string) Str::uuid();
        $plainToken = 'client-node-token-visible-in-admin';

        $node = ServerNode::query()->create([
            'uuid' => $nodeId,
            'name' => 'Client Node 1',
            'url' => 'https://client-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt($plainToken),
            'api_token_encrypted' => encrypt($plainToken),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $response = $this->get(route('admin.servers.show', $node));

        $response->assertOk();
        $response->assertSee('id="admin-server-node-view-root"', false);
        $response->assertViewHas('serverNodePayload', function (array $payload) use ($nodeId, $plainToken): bool {
            return $payload['config']['clientEnv']['nodeId'] === $nodeId
                && $payload['config']['clientEnv']['clusterApiToken'] === $plainToken
                && $payload['urls']['data'] === route('admin.servers.show-data', ['server' => $payload['node']['id']]);
        });
    }

    public function test_show_data_endpoint_returns_live_payload(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $node = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'europe-2',
            'url' => 'https://europe-2.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('client-node-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $response = $this->getJson(route('admin.servers.show-data', $node));

        $response->assertOk();
        $response->assertJsonPath('node.name', 'europe-2');
        $response->assertJsonPath('node.state', 'offline');
        $response->assertJsonStructure([
            'generatedAt',
            'node',
            'heartbeat' => ['interval', 'staleAfter', 'graph', 'monitor'],
            'stats',
            'metricSamples',
            'outages',
            'tenants',
            'network',
            'events',
            'config',
            'diagnostics' => ['summary', 'payload', 'cliCommand'],
            'danger',
            'urls',
        ]);
    }

    public function test_admin_server_show_lists_local_tenants_with_null_server_node_id(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $adminNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'master',
            'url' => 'https://gyms.software',
            'api_token_hash' => bcrypt('admin-node-token'),
            'is_admin_node' => true,
            'status' => 'active',
        ]);

        $clientNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu',
            'api_token_hash' => bcrypt('client-node-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        Gym::factory()->create([
            'name' => 'Legacy Local Gym',
            'server_node_id' => null,
        ]);

        Gym::factory()->create([
            'name' => 'Remote Hosted Gym',
            'server_node_id' => $clientNode->id,
        ]);

        $response = $this->get(route('admin.servers.show', $adminNode));

        $response->assertOk();
        $response->assertViewHas('serverNodePayload', function (array $payload): bool {
            $names = array_column($payload['tenants'], 'name');

            return in_array('Legacy Local Gym', $names, true)
                && ! in_array('Remote Hosted Gym', $names, true)
                && $payload['node']['isAdmin'] === true;
        });
    }

    public function test_store_rejects_duplicate_server_name_when_registering_existing_node(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Europe 01',
            'url' => 'https://europe-01.gyms.software',
            'api_token_hash' => bcrypt('token-1'),
            'api_token_encrypted' => encrypt('token-1'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $response = $this->post(route('admin.servers.store'), [
            'name' => 'Europe 01',
            'url' => 'https://europe-02.gyms.software',
            'region' => 'eu-west',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors(['name']);
        $this->assertDatabaseCount('server_nodes', 1);
    }

    public function test_store_rejects_duplicate_server_url_when_registering_existing_node(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Europe 01',
            'url' => 'https://europe-01.gyms.software',
            'api_token_hash' => bcrypt('token-1'),
            'api_token_encrypted' => encrypt('token-1'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $response = $this->post(route('admin.servers.store'), [
            'name' => 'Europe 02',
            'url' => 'https://europe-01.gyms.software/',
            'region' => 'eu-west',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors(['url']);
        $this->assertDatabaseCount('server_nodes', 1);
    }

    public function test_store_registers_existing_node_successfully(): void
    {
        // Register the current (admin) node so the post-store connectivity
        // ping can resolve a signing identity; without it the ping fails and
        // the controller flashes a warning instead of success.
        $adminNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin Node',
            'url' => 'https://gyms.software',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
        ]);
        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);

        Http::fake([
            'https://europe-03.gyms.software/api/internal/ping*' => Http::response([
                'ok' => true,
            ], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $response = $this->post(route('admin.servers.store'), [
            'name' => 'Europe 03',
            'url' => 'https://europe-03.gyms.software',
            'region' => 'eu-west',
        ]);

        $node = ServerNode::query()->where('name', 'Europe 03')->first();
        $this->assertNotNull($node);

        $response->assertRedirect(route('admin.servers.show', $node));
        $response->assertSessionHas('success');
        $this->assertDatabaseHas('server_nodes', [
            'name' => 'Europe 03',
            'url' => 'https://europe-03.gyms.software',
            'is_admin_node' => false,
        ]);
    }

    public function test_store_via_json_registers_node_with_operational_settings_and_returns_redirect(): void
    {
        $adminNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin Node',
            'url' => 'https://gyms.software',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
        ]);
        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);

        Http::fake([
            'https://europe-04.gyms.software/api/internal/ping*' => Http::response(['ok' => true], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);
        $uuid = (string) Str::uuid();

        $response = $this->postJson(route('admin.servers.store'), [
            'uuid' => $uuid,
            'name' => '  Europe 04 ',
            'url' => 'https://europe-04.gyms.software/',
            'region' => 'EU-West',
            'is_default_assignment' => true,
            'max_tenants' => 25,
            'request_timeout_seconds' => 20,
            'retry_attempts' => 2,
            'rate_limit_per_minute' => 600,
            'data_center' => 'lhr',
            'availability_zone' => 'eu-west-2a',
            'internal_ip' => '10.1.0.5',
            'tags' => ['primary', 'PRIMARY', 'gpu'],
            'notes' => 'Registered from the React form',
        ]);

        $node = ServerNode::query()->where('uuid', $uuid)->first();
        $this->assertNotNull($node);

        $response->assertStatus(201);
        $response->assertJsonPath('status', 'success');
        $response->assertJsonPath('pingOk', true);
        $response->assertJsonPath('redirect', route('admin.servers.show', $node));
        $response->assertJsonPath('node.uuid', $uuid);
        $response->assertSessionHas('success');

        $this->assertSame('Europe 04', $node->name);
        $this->assertSame('https://europe-04.gyms.software', $node->url);
        $this->assertSame('eu-west', $node->region);
        $this->assertSame('active', $node->status);
        $this->assertTrue($node->is_default_assignment);
        $this->assertSame(25, $node->max_tenants);
        $this->assertSame(20, $node->request_timeout_seconds);
        $this->assertSame(2, $node->retry_attempts);
        $this->assertSame(600, $node->rate_limit_per_minute);
        $this->assertSame('lhr', $node->data_center);
        $this->assertSame('10.1.0.5', $node->internal_ip);
        $this->assertSame(['primary', 'gpu'], $node->tags);
        $this->assertSame($admin->id, $node->created_by);
        $this->assertNotNull($node->api_token_encrypted);
        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => ServerNode::class,
            'auditable_id' => $node->id,
            'event' => 'created',
        ]);
    }

    public function test_store_via_json_returns_field_errors_for_duplicates_and_bad_values(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Europe 01',
            'url' => 'https://europe-01.gyms.software',
            'api_token_hash' => bcrypt('token-1'),
            'api_token_encrypted' => encrypt('token-1'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $this->postJson(route('admin.servers.store'), [
            'uuid' => 'not-a-uuid',
            'name' => 'europe 01',
            'url' => 'https://europe-02.gyms.software',
            'retry_attempts' => 99,
        ])->assertStatus(422)->assertJsonValidationErrors(['uuid', 'retry_attempts']);

        $this->postJson(route('admin.servers.store'), [
            'name' => 'europe 01',
            'url' => 'https://europe-02.gyms.software',
        ])->assertStatus(422)->assertJsonValidationErrors(['name']);

        $this->postJson(route('admin.servers.store'), [
            'name' => 'Europe 02',
            'url' => 'https://EUROPE-01.gyms.software/',
        ])->assertStatus(422)->assertJsonValidationErrors(['url']);

        $this->assertDatabaseCount('server_nodes', 1);
    }
}
