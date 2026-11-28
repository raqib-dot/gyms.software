<?php

namespace Tests\Feature;

use App\Models\ClusterSyncJob;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminGymOwnerAccountActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_owner_account_action_routes_to_remote_hosting_node(): void
    {
        config()->set('cluster.node_role', 'admin');

        // Register the current (admin) node so the ServerConnector can sign
        // outbound requests; without it the action is queued with a warning
        // flash instead of being delivered immediately with a success flash.
        $adminNode = ServerNode::query()->create([
            'uuid' => 'c8a1197c-0061-40de-98d0-867cdfc212a8',
            'name' => 'Admin Node',
            'url' => 'https://gyms.software',
            'api_token_hash' => Hash::make('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);

        $admin = User::factory()->softwareAdmin()->create();

        $node = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu',
            'api_token_hash' => Hash::make('node-token'),
            'api_token_encrypted' => encrypt('node-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $node->id,
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/admin/gym-owner/action*' => Http::response([
                'success' => true,
                'owner' => [
                    'uuid' => '6e7d66ea-4f0c-4ed6-a40d-2c36f6bb8ee8',
                    'email' => 'remote-owner@example.test',
                    'is_active' => false,
                ],
            ], 200),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.gyms.owner.account-action', $gym), [
            'action' => 'admin_update',
            'owner_uuid' => '6e7d66ea-4f0c-4ed6-a40d-2c36f6bb8ee8',
            'owner_email' => 'remote-owner@example.test',
            'is_active' => 0,
        ]);

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('success');

        $gym->refresh();
        $this->assertFalse((bool) $gym->is_active);

        Http::assertSent(function (HttpClientRequest $request) use ($gym): bool {
            if (!str_starts_with($request->url(), 'https://europe-1.example.test/api/internal/admin/gym-owner/action')) {
                return false;
            }

            return ($request['action'] ?? null) === 'admin_update'
                && ($request['gym_uuid'] ?? null) === $gym->uuid
                && (($request['is_active'] ?? null) === false || (string) ($request['is_active'] ?? '') === '0');
        });
    }

    public function test_admin_owner_account_action_updates_local_owner_when_gym_is_admin_hosted(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'server_node_id' => null,
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.gyms.owner.account-action', $gym), [
            'action' => 'admin_update',
            'owner_uuid' => $owner->uuid,
            'owner_email' => $owner->email,
            'is_active' => 0,
        ]);

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('success');

        $owner->refresh();
        $gym->refresh();
        $this->assertFalse((bool) $owner->is_active);
        $this->assertFalse((bool) $gym->is_active);

        $reactivateResponse = $this->actingAs($admin)->post(route('admin.gyms.owner.account-action', $gym), [
            'action' => 'admin_update',
            'owner_uuid' => $owner->uuid,
            'owner_email' => $owner->email,
            'is_active' => 1,
        ]);

        $reactivateResponse->assertRedirect(route('admin.gyms.show', $gym));
        $reactivateResponse->assertSessionHas('success');

        $owner->refresh();
        $gym->refresh();
        $this->assertTrue((bool) $owner->is_active);
        $this->assertTrue((bool) $gym->is_active);
    }

    public function test_admin_owner_account_action_rejects_email_change_on_local_gym(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'server_node_id' => null,
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);
        $originalEmail = $owner->email;

        $response = $this->actingAs($admin)->post(route('admin.gyms.owner.account-action', $gym), [
            'action' => 'admin_update',
            'owner_uuid' => $owner->uuid,
            'owner_email' => $owner->email,
            'email' => 'tampered-owner@example.test',
        ]);

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('error', 'Gym owner email cannot be changed from this screen.');

        $owner->refresh();
        $this->assertSame(mb_strtolower((string) $originalEmail), mb_strtolower((string) $owner->email));
    }

    public function test_remote_owner_action_is_queued_when_node_is_unreachable(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.node_id', 'c8a1197c-0061-40de-98d0-867cdfc212a8');

        $admin = User::factory()->softwareAdmin()->create();

        $node = ServerNode::query()->create([
            'uuid' => 'b3aaf1b5-77e3-4fd2-a21f-9dac6b568435',
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu',
            'api_token_hash' => Hash::make('node-token'),
            'api_token_encrypted' => encrypt('node-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $node->id,
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/admin/gym-owner/action*' => Http::response([
                'success' => false,
                'message' => 'node unavailable',
            ], 503),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.gyms.owner.account-action', $gym), [
            'action' => 'approve',
            'owner_uuid' => '6e7d66ea-4f0c-4ed6-a40d-2c36f6bb8ee8',
            'owner_email' => 'remote-owner@example.test',
        ]);

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('warning');

        $this->assertDatabaseHas('cluster_sync_jobs', [
            'event_type' => 'gym_owner_action_approve',
            'direction' => 'admin_to_client',
            'status' => ClusterSyncJob::STATUS_PENDING,
            'target_kind' => ClusterSyncJob::TARGET_NODE,
            'target_node_uuid' => $node->uuid,
            'endpoint' => '/api/internal/admin/gym-owner/action',
        ]);
    }

    public function test_remote_owner_password_action_does_not_queue_when_node_is_unreachable(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        $node = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu',
            'api_token_hash' => Hash::make('node-token'),
            'api_token_encrypted' => encrypt('node-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $node->id,
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/admin/gym-owner/action*' => fn () => throw new \RuntimeException('Connection refused'),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.gyms.owner.account-action', $gym), [
            'action' => 'admin_update',
            'owner_uuid' => '6e7d66ea-4f0c-4ed6-a40d-2c36f6bb8ee8',
            'owner_email' => 'remote-owner@example.test',
            'password' => 'NewPassword#2026',
            'password_confirmation' => 'NewPassword#2026',
        ]);

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('error');
        $this->assertDatabaseHas('cluster_sync_jobs', [
            'event_type' => 'gym_owner_action_admin_update',
            'direction' => 'admin_to_client',
            'status' => ClusterSyncJob::STATUS_FAILED,
            'target_kind' => ClusterSyncJob::TARGET_NODE,
            'endpoint' => '/api/internal/admin/gym-owner/action',
        ]);
    }
}
