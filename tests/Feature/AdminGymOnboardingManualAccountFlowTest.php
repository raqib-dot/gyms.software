<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\AdminGymOwnerClusterService;
use App\Services\ServerConnector;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminGymOnboardingManualAccountFlowTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function onboarding_page_prefers_the_approved_owner_and_shows_activation_for_manual_accounts(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness Gym',
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'older-unapproved-owner@example.test',
            'approved_at' => null,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'is_active' => false,
            'created_at' => now()->subDay(),
        ]);

        $approvedOwner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'approved-owner@example.test',
            'approved_at' => now(),
            'approved_by' => $admin->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'onboarding_checkout_completed_at' => null,
            'is_active' => true,
            'created_at' => now(),
        ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.gyms.onboarding', $gym));

        $response->assertOk()
            ->assertSee('Activate Account')
            ->assertSee($approvedOwner->email)
            ->assertSee('name="owner_uuid"', false)
            ->assertSee('value="' . $approvedOwner->uuid . '"', false)
            ->assertSee('name="owner_email"', false)
            ->assertSee('value="' . $approvedOwner->email . '"', false)
            ->assertDontSee('Approve this gym owner first')
            ->assertSee('srcdoc="&lt;!DOCTYPE html&gt;', false)
            ->assertSee('font-family:Arial,Helvetica,sans-serif', false)
            ->assertDontSee('&amp;lt;table', false);
    }

    #[Test]
    public function activate_moves_legacy_active_owner_into_onboarding_status(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Legacy Status Gym',
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'approved_by' => $admin->id,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'onboarding_checkout_completed_at' => null,
            'onboarding_completed_at' => null,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)
            ->from(route('admin.gyms.onboarding', $gym))
            ->post(route('admin.gyms.activate', $gym));

        $response->assertRedirect(route('admin.gyms.onboarding', $gym));
        $response->assertSessionHas('success', 'Onboarding activated. The gym owner will now see the onboarding wizard on login.');

        $owner = $owner->fresh();
        $this->assertSame(User::ACCOUNT_STATUS_ONBOARDING, $owner->account_status);
        $this->assertTrue((bool) $owner->is_active);
    }

    #[Test]
    public function activation_targets_the_owner_that_still_needs_onboarding_when_another_owner_is_already_onboarding(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Mixed Owner Status Gym',
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'already-onboarding-owner@example.test',
            'approved_at' => now()->subDay(),
            'approved_by' => $admin->id,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'onboarding_completed_at' => null,
            'is_active' => true,
            'created_at' => now()->subDay(),
        ]);

        $pendingOwner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'pending-owner@example.test',
            'approved_at' => now(),
            'approved_by' => $admin->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'onboarding_completed_at' => null,
            'is_active' => true,
            'created_at' => now(),
        ]);

        $page = $this->actingAs($admin)
            ->get(route('admin.gyms.onboarding', $gym));

        $page->assertOk()
            ->assertSee('Activate Account')
            ->assertSee($pendingOwner->email);

        $response = $this->actingAs($admin)
            ->from(route('admin.gyms.onboarding', $gym))
            ->post(route('admin.gyms.activate', $gym));

        $response->assertRedirect(route('admin.gyms.onboarding', $gym));
        $response->assertSessionHas('success', 'Onboarding activated. The gym owner will now see the onboarding wizard on login.');

        $pendingOwner = $pendingOwner->fresh();
        $this->assertSame(User::ACCOUNT_STATUS_ONBOARDING, $pendingOwner->account_status);
    }

    #[Test]
    public function activation_prefers_non_standard_pending_status_over_owner_already_onboarding(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Manual Insert Status Gym',
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'already-onboarding@example.test',
            'approved_at' => now()->subHour(),
            'approved_by' => $admin->id,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'onboarding_completed_at' => null,
            'is_active' => true,
        ]);

        $manualStatusOwner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'manual-status-owner@example.test',
            'approved_at' => now(),
            'approved_by' => $admin->id,
            'account_status' => 'manual_pending_activation',
            'onboarding_completed_at' => null,
            'is_active' => true,
        ]);

        $page = $this->actingAs($admin)
            ->get(route('admin.gyms.onboarding', $gym));

        $page->assertOk()
            ->assertSee('Activate Account')
            ->assertSee($manualStatusOwner->email);

        $response = $this->actingAs($admin)
            ->from(route('admin.gyms.onboarding', $gym))
            ->post(route('admin.gyms.activate', $gym));

        $response->assertRedirect(route('admin.gyms.onboarding', $gym));
        $response->assertSessionHas('success', 'Onboarding activated. The gym owner will now see the onboarding wizard on login.');

        $manualStatusOwner = $manualStatusOwner->fresh();
        $this->assertSame(User::ACCOUNT_STATUS_ONBOARDING, $manualStatusOwner->account_status);
    }

    #[Test]
    public function activate_auto_approves_owner_when_approval_timestamp_is_missing(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Missing Approval Timestamp Gym',
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => null,
            'approved_by' => null,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'onboarding_completed_at' => null,
            'is_active' => true,
        ]);

        $page = $this->actingAs($admin)
            ->get(route('admin.gyms.onboarding', $gym));

        $page->assertOk()
            ->assertSee('Activate Account');

        $response = $this->actingAs($admin)
            ->from(route('admin.gyms.onboarding', $gym))
            ->post(route('admin.gyms.activate', $gym));

        $response->assertRedirect(route('admin.gyms.onboarding', $gym));
        $response->assertSessionHas('success', 'Onboarding activated. The gym owner will now see the onboarding wizard on login.');

        $owner = $owner->fresh();
        $this->assertNotNull($owner->approved_at);
        $this->assertSame($admin->id, (int) $owner->approved_by);
        $this->assertSame(User::ACCOUNT_STATUS_ONBOARDING, $owner->account_status);
    }

    #[Test]
    public function activate_updates_local_owner_status_for_remote_hosted_gyms(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $node = ServerNode::query()->create([
            'name' => 'client-eu-1',
            'url' => 'https://client-eu-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Remote Hosted Manual Gym',
            'server_node_id' => $node->id,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'approved_by' => $admin->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'onboarding_completed_at' => null,
            'is_active' => true,
        ]);

        $this->mock(AdminGymOwnerClusterService::class, function ($mock) use ($gym, $owner): void {
            $mock->shouldReceive('performAction')
                ->once()
                ->withArgs(function (Gym $resolvedGym, string $action, array $payload) use ($gym, $owner): bool {
                    return $resolvedGym->is($gym)
                        && $action === 'activate_onboarding'
                        && (($payload['owner_uuid'] ?? null) === $owner->uuid)
                        && !array_key_exists('owner_email', $payload);
                })
                ->andReturn([
                    'success' => true,
                ]);
        });

        $response = $this->actingAs($admin)
            ->from(route('admin.gyms.onboarding', $gym))
            ->post(route('admin.gyms.activate', $gym));

        $response->assertRedirect(route('admin.gyms.onboarding', $gym));
        $response->assertSessionHas('success', 'Onboarding activated. The gym owner will now see the onboarding wizard on login.');

        $owner = $owner->fresh();
        $this->assertSame(User::ACCOUNT_STATUS_ONBOARDING, $owner->account_status);
        $this->assertTrue((bool) $owner->is_active);
    }

    #[Test]
    public function activate_honours_explicit_owner_identifiers_for_remote_hosted_gyms(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $node = ServerNode::query()->create([
            'name' => 'client-eu-2',
            'url' => 'https://client-eu-2.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Remote Hosted Multi Owner Gym',
            'server_node_id' => $node->id,
        ]);

        $olderOwner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'older-owner@example.test',
            'approved_at' => now()->subDay(),
            'approved_by' => $admin->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'onboarding_completed_at' => null,
            'is_active' => true,
            'created_at' => now()->subDay(),
        ]);

        $targetOwner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'target-owner@example.test',
            'approved_at' => now(),
            'approved_by' => $admin->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'onboarding_completed_at' => null,
            'is_active' => true,
            'created_at' => now(),
        ]);

        $this->mock(AdminGymOwnerClusterService::class, function ($mock) use ($gym, $targetOwner): void {
            $mock->shouldReceive('performAction')
                ->once()
                ->withArgs(function (Gym $resolvedGym, string $action, array $payload) use ($gym, $targetOwner): bool {
                    return $resolvedGym->is($gym)
                        && $action === 'activate_onboarding'
                        && (($payload['owner_uuid'] ?? null) === $targetOwner->uuid)
                        && !array_key_exists('owner_email', $payload);
                })
                ->andReturn([
                    'success' => true,
                ]);
        });

        $response = $this->actingAs($admin)
            ->from(route('admin.gyms.onboarding', $gym))
            ->post(route('admin.gyms.activate', $gym), [
                'owner_uuid' => $targetOwner->uuid,
                'owner_email' => $targetOwner->email,
            ]);

        $response->assertRedirect(route('admin.gyms.onboarding', $gym));
        $response->assertSessionHas('success', 'Onboarding activated. The gym owner will now see the onboarding wizard on login.');

        $olderOwner = $olderOwner->fresh();
        $targetOwner = $targetOwner->fresh();

        $this->assertSame(User::ACCOUNT_STATUS_PRE_ONBOARDING, $olderOwner->account_status);
        $this->assertSame(User::ACCOUNT_STATUS_ONBOARDING, $targetOwner->account_status);
    }

    #[Test]
    public function activate_approves_an_unapproved_owner_on_the_hosting_node_before_starting_onboarding(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);
        [$gym, $owner] = $this->remoteHostedGymWithUnapprovedOwner('client-eu-3');

        // The node as ClusterController::adminGymOwnerAction behaves: it
        // refuses onboarding for an owner it has not approved.
        $sent = [];
        $approvedOnNode = false;
        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('postToNode')->andReturnUsing(function (ServerNode $node, string $path, array $data) use (&$sent, &$approvedOnNode): Response {
            $sent[] = $data;
            if (($data['action'] ?? null) === 'approve') {
                $approvedOnNode = true;
            }
            if (($data['action'] ?? null) === 'activate_onboarding' && ! $approvedOnNode) {
                return $this->nodeResponse(422, ['success' => false, 'message' => 'Gym owner must be approved before onboarding activation.']);
            }

            return $this->nodeResponse(200, ['success' => true]);
        });
        $this->app->instance(ServerConnector::class, $connector);

        $response = $this->actingAs($admin)
            ->from(route('admin.gyms.onboarding', $gym))
            ->post(route('admin.gyms.activate', $gym));

        $response->assertRedirect(route('admin.gyms.onboarding', $gym));
        $response->assertSessionHas('success', 'Onboarding activated. The gym owner will now see the onboarding wizard on login.');

        $this->assertSame(['approve', 'activate_onboarding'], array_column($sent, 'action'));
        $this->assertSame($owner->uuid, $sent[0]['owner_uuid'] ?? null);
        $this->assertSame($admin->id, (int) ($sent[0]['approved_by'] ?? 0));

        $owner = $owner->fresh();
        $this->assertNotNull($owner->approved_at);
        $this->assertSame($admin->id, (int) $owner->approved_by);
        $this->assertSame(User::ACCOUNT_STATUS_ONBOARDING, $owner->account_status);
    }

    #[Test]
    public function activate_does_not_report_success_when_the_hosting_node_has_not_taken_it(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);
        [$gym, $owner] = $this->remoteHostedGymWithUnapprovedOwner('client-eu-4');

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('postToNode')->andThrow(new \RuntimeException('Connection refused'));
        $this->app->instance(ServerConnector::class, $connector);

        $response = $this->actingAs($admin)
            ->from(route('admin.gyms.onboarding', $gym))
            ->post(route('admin.gyms.activate', $gym));

        $response->assertRedirect(route('admin.gyms.onboarding', $gym));
        $response->assertSessionMissing('success');
        $response->assertSessionHas('warning');

        // The admin's copy still shows the owner as waiting, so the button
        // stays and the owner stays on the Awaiting Approval list.
        $owner = $owner->fresh();
        $this->assertNull($owner->approved_at);
        $this->assertSame(User::ACCOUNT_STATUS_PRE_ONBOARDING, $owner->account_status);
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function remoteHostedGymWithUnapprovedOwner(string $nodeName): array
    {
        $node = ServerNode::query()->create([
            'name' => $nodeName,
            'url' => 'https://'.$nodeName.'.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $node->id,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => null,
            'approved_by' => null,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'onboarding_completed_at' => null,
            'is_active' => true,
        ]);

        return [$gym, $owner];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function nodeResponse(int $status, array $body): Response
    {
        return new Response(new Psr7Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body)));
    }
}
