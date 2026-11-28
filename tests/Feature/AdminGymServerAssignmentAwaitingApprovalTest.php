<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminGymServerAssignmentAwaitingApprovalTest extends TestCase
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

    #[Test]
    public function assigning_new_unapproved_gym_to_client_node_keeps_it_in_awaiting_approval_until_owner_is_approved(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Pending Atlas Gym',
            'server_node_id' => null,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'pending-owner@atlas-gym.test',
            'password' => bcrypt('OwnerPass123!'),
            'approved_at' => null,
            'approved_by' => null,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'onboarding_checkout_completed_at' => now(),
            'is_active' => true,
        ]);

        $targetNode = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response([
                'success' => true,
            ], 200),
            'https://europe-1.example.test/api/internal/admin/gym-owner/action*' => Http::response([
                'success' => true,
                'owner' => [
                    'email' => $owner->email,
                ],
            ], 200),
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.gyms.assign-server', $gym), [
                'server_node_id' => $targetNode->id,
            ]);

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('gyms', [
            'id' => $gym->id,
            'server_node_id' => $targetNode->id,
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $owner->id,
            'approved_at' => null,
            'approved_by' => null,
        ]);

        Http::assertSent(function (HttpClientRequest $request) use ($owner): bool {
            if (!str_starts_with($request->url(), 'https://europe-1.example.test/api/internal/tenants/provision')) {
                return false;
            }

            return ($request['owner']['email'] ?? null) === $owner->email
                && array_key_exists('approved_at', $request['owner'])
                && $request['owner']['approved_at'] === null
                && array_key_exists('approved_by', $request['owner'])
                && $request['owner']['approved_by'] === null;
        });

        $this->actingAs($admin)
            ->get(route('admin.users.awaiting-approval'))
            ->assertOk()
            ->assertSee($owner->email);

        $this->actingAs($admin)
            ->get(route('admin.gyms.awaiting-onboarding'))
            ->assertOk()
            ->assertDontSee($gym->name);

        $approveResponse = $this->actingAs($admin)
            ->post(route('admin.users.approve', $owner));

        $approveResponse->assertRedirect(route('admin.gyms.awaiting-onboarding'));

        $this->assertDatabaseHas('users', [
            'id' => $owner->id,
        ]);
        $this->assertNotNull($owner->fresh()->approved_at);

        $this->actingAs($admin)
            ->get(route('admin.gyms.awaiting-onboarding'))
            ->assertOk()
            ->assertSee($gym->name);
    }

    #[Test]
    public function admin_can_manually_approve_a_gym_owner_without_checkout_completion(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Manual Approval Gym',
            'server_node_id' => null,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'manual-owner@atlas-gym.test',
            'approved_at' => null,
            'approved_by' => null,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
        ]);

        $blockedResponse = $this->actingAs($admin)
            ->post(route('admin.users.approve', $owner));

        $blockedResponse->assertRedirect(route('admin.users.awaiting-approval'));
        $blockedResponse->assertSessionHas('error', 'Cannot approve this gym owner until package selection and card setup are complete.');

        $this->assertNull($owner->fresh()->approved_at);

        $manualApproveResponse = $this->actingAs($admin)
            ->post(route('admin.users.approve', $owner), [
                'manual_approval' => 1,
            ]);

        $manualApproveResponse->assertRedirect(route('admin.gyms.awaiting-onboarding'));
        $manualApproveResponse->assertSessionHas('success', 'Gym owner approved manually. The gym is now in Awaiting Onboarding.');
        $manualApproveResponse->assertSessionHas('warning');

        $owner = $owner->fresh();
        $this->assertNotNull($owner->approved_at);
        $this->assertSame($admin->id, (int) $owner->approved_by);
        $this->assertTrue((bool) $owner->is_active);
        $this->assertSame(User::ACCOUNT_STATUS_PRE_ONBOARDING, $owner->account_status);

        $this->actingAs($admin)
            ->get(route('admin.users.awaiting-approval'))
            ->assertOk()
            ->assertDontSee($owner->email);

        $this->actingAs($admin)
            ->get(route('admin.gyms.awaiting-onboarding'))
            ->assertOk()
            ->assertSee($gym->name);
    }

    #[Test]
    public function standard_approval_still_requires_checkout_and_routes_checked_out_owners_to_awaiting_onboarding(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Standard Approval Gym',
            'server_node_id' => null,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'standard-owner@atlas-gym.test',
            'approved_at' => null,
            'approved_by' => null,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'onboarding_checkout_completed_at' => now(),
            'is_active' => false,
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.users.approve', $owner));

        $response->assertRedirect(route('admin.gyms.awaiting-onboarding'));
        $response->assertSessionHas('success', 'Gym owner approved. The gym is now in Awaiting Onboarding.');

        $owner = $owner->fresh();
        $this->assertNotNull($owner->approved_at);
        $this->assertSame($admin->id, (int) $owner->approved_by);
        $this->assertTrue((bool) $owner->is_active);

        $this->actingAs($admin)
            ->get(route('admin.gyms.awaiting-onboarding'))
            ->assertOk()
            ->assertSee($gym->name);
    }

    #[Test]
    public function manual_approval_from_awaiting_approval_works_for_remote_gym_owners(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $node = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Remote Manual Approval Gym',
            'server_node_id' => $node->id,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'remote-manual-owner@atlas-gym.test',
            'approved_at' => null,
            'approved_by' => null,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/admin/gym-owner/action*' => Http::response([
                'success' => true,
                'owner' => [
                    'uuid' => (string) $owner->uuid,
                    'email' => $owner->email,
                    'approved_at' => now()->toIso8601String(),
                    'approved_by' => $admin->id,
                    'is_active' => true,
                ],
            ], 200),
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.users.approve', $owner), [
                'manual_approval' => 1,
            ]);

        $response->assertRedirect(route('admin.gyms.awaiting-onboarding'));
        $response->assertSessionHas('success', 'Gym owner approved manually. The gym is now in Awaiting Onboarding.');
        $response->assertSessionHas('warning');

        $owner = $owner->fresh();
        $this->assertNotNull($owner->approved_at);
        $this->assertSame($admin->id, (int) $owner->approved_by);
        $this->assertTrue((bool) $owner->is_active);
        $this->assertSame(User::ACCOUNT_STATUS_PRE_ONBOARDING, $owner->account_status);

        Http::assertSent(function (HttpClientRequest $request) use ($gym, $owner, $admin): bool {
            if (!str_starts_with($request->url(), 'https://europe-1.example.test/api/internal/admin/gym-owner/action')) {
                return false;
            }

            return ($request['action'] ?? null) === 'approve'
                && ($request['gym_uuid'] ?? null) === $gym->uuid
                && (($request['owner_uuid'] ?? null) === $owner->uuid || ($request['owner_email'] ?? null) === $owner->email)
                && (int) ($request['approved_by'] ?? 0) === $admin->id;
        });
    }
}
