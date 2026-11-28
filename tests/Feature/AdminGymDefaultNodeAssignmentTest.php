<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminGymDefaultNodeAssignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $adminNode = ServerNode::query()->create([
            'uuid' => 'admin-node-uuid',
            'name' => 'Admin Node',
            'url' => 'https://admin.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);
        config()->set('cluster.admin_url', (string) $adminNode->url);
    }

    public function test_admin_gym_creation_auto_assigns_default_node_when_none_selected(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        $defaultNode = ServerNode::query()->create([
            'name' => 'Default Node',
            'url' => 'https://default-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        Http::fake([
            'https://default-node.example.test/api/internal/tenants/provision*' => Http::response([
                'success' => true,
            ], 200),
            'https://default-node.example.test/*' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.gyms.store'), [
            'name' => 'Auto Node Gym',
            'owner_name' => 'Owner One',
            'owner_email' => 'owner-auto-node@example.test',
            'owner_password' => 'Password123!',
            'transactional_consent' => '1',
            // Intentionally omit server_node_id to trigger auto default assignment.
        ]);

        $response->assertRedirect(route('admin.gyms.index'));

        $gym = Gym::query()->where('name', 'Auto Node Gym')->firstOrFail();
        $this->assertSame($defaultNode->id, (int) $gym->server_node_id);
    }

    public function test_admin_gym_auto_assignment_uses_default_pool_only(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        // This node is healthy but should be ignored because it's not in the default pool.
        ServerNode::query()->create([
            'name' => 'Non Default Node',
            'url' => 'https://non-default.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token-a'),
            'api_token_encrypted' => encrypt('token-a'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $defaultNode = ServerNode::query()->create([
            'name' => 'Default Node',
            'url' => 'https://default.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token-b'),
            'api_token_encrypted' => encrypt('token-b'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        Http::fake([
            'https://default.example.test/*' => Http::response(['success' => true], 200),
            '*' => Http::response(['success' => true], 200),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.gyms.store'), [
            'name' => 'Default Pool Only Gym',
            'owner_name' => 'Owner Two',
            'owner_email' => 'owner-default-pool@example.test',
            'owner_password' => 'Password123!',
            'transactional_consent' => '1',
        ]);

        $response->assertRedirect(route('admin.gyms.index'));

        $gym = Gym::query()->where('name', 'Default Pool Only Gym')->firstOrFail();
        $this->assertSame($defaultNode->id, (int) $gym->server_node_id);
    }

    public function test_admin_gym_creation_persists_custom_domain_when_provided(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        $defaultNode = ServerNode::query()->create([
            'name' => 'Default Node',
            'url' => 'https://default-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        Http::fake([
            'https://default-node.example.test/*' => Http::response(['success' => true], 200),
            '*' => Http::response(['success' => true], 200),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.gyms.store'), [
            'name' => 'Custom Domain Gym',
            'owner_name' => 'Owner Three',
            'owner_email' => 'owner-custom-domain@example.test',
            'owner_password' => 'Password123!',
            'transactional_consent' => '1',
            'custom_domain' => 'Members.Client-Example.com',
        ]);

        $response->assertRedirect(route('admin.gyms.index'));

        $gym = Gym::query()->where('name', 'Custom Domain Gym')->firstOrFail();
        $this->assertSame($defaultNode->id, (int) $gym->server_node_id);

        if (Schema::hasColumn('gyms', 'custom_domain')) {
            $this->assertSame('members.client-example.com', $gym->custom_domain);
        }
    }
}
