<?php

namespace Tests\Feature;

use App\Models\ClusterSyncJob;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\AdminGymOwnerClusterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminAwaitingApprovalReactPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_awaiting_approval_page_bootstraps_react_payload_with_queue_metrics(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $ironworks = Gym::factory()->create(['name' => 'Ironworks Fitness']);
        $fitLife = Gym::factory()->create(['name' => 'FitLife HQ']);

        $readyUser = User::factory()->trainer()->create([
            'name' => 'James Thompson',
            'email' => 'james@ironworks.test',
            'gym_id' => $ironworks->id,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => now(),
            'created_at' => now()->subMinutes(3),
        ]);

        $manualUser = User::factory()->gymOwner()->create([
            'name' => 'Maria Gomez',
            'email' => 'maria@fitlife.test',
            'gym_id' => $fitLife->id,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => null,
            'created_at' => now()->subMinutes(18),
        ]);

        User::factory()->trainer()->create([
            'name' => 'Already Approved',
            'email' => 'approved@ironworks.test',
            'gym_id' => $ironworks->id,
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.users.awaiting-approval'));

        $response->assertOk();
        $response->assertSee('id="admin-awaiting-approval-root"', false);
        $response->assertSee('id="admin-awaiting-approval-props"', false);
        $response->assertSee('data-admin-awaiting-approval-entry="resources/js/admin-awaiting-approval/index.jsx"', false);

        $payload = $this->extractAwaitingApprovalPayload($response->getContent());

        $this->assertSame('Awaiting Approval', $payload['meta']['title']);
        $this->assertSame(2, $payload['table']['total']);

        $metrics = collect($payload['metrics'])->keyBy('id');
        $this->assertSame('2', $metrics->get('totalPending')['value']);
        $this->assertSame('1', $metrics->get('manualReview')['value']);
        $this->assertSame('1', $metrics->get('readyToApprove')['value']);

        $rows = collect($payload['table']['rows'])->keyBy('email');

        $this->assertArrayHasKey($readyUser->email, $rows);
        $this->assertSame('Low Risk', $rows->get($readyUser->email)['risk']['label']);
        $this->assertSame('Approve', $rows->get($readyUser->email)['actions']['primary']['label']);

        $this->assertArrayHasKey($manualUser->email, $rows);
        $this->assertSame('Medium Risk', $rows->get($manualUser->email)['risk']['label']);
        $this->assertSame('No package selected', $rows->get($manualUser->email)['risk']['detail']);
        $this->assertSame('Manual Review', $rows->get($manualUser->email)['actions']['primary']['label']);
        $this->assertSame('No package selected', $rows->get($manualUser->email)['gym']['plan']);
    }

    public function test_recent_pending_approval_displays_sub_minute_average_wait_time(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $gym = Gym::factory()->create(['name' => 'Fast Queue Gym']);

        User::factory()->gymOwner()->create([
            'name' => 'Fresh Owner',
            'email' => 'fresh-owner@gym.test',
            'gym_id' => $gym->id,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => null,
            'created_at' => now()->subSeconds(7),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.users.awaiting-approval'));
        $payload = $this->extractAwaitingApprovalPayload($response->getContent());
        $metrics = collect($payload['metrics'])->keyBy('id');

        $response->assertOk();
        $this->assertSame('<1m', $metrics->get('avgWaitTime')['value']);

        $this->actingAs($admin)
            ->getJson('/api/super-admin/approvals/summary')
            ->assertOk()
            ->assertJsonPath('avg_wait_time', '<1m');
    }

    public function test_approve_all_ready_only_approves_users_that_do_not_need_manual_review(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $readyGym = Gym::factory()->create(['name' => 'Peak Performance']);
        $manualGym = Gym::factory()->create(['name' => 'StrongLab']);

        $readyOwner = User::factory()->gymOwner()->create([
            'name' => 'Alex Lee',
            'email' => 'alex@peak.test',
            'gym_id' => $readyGym->id,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => now(),
            'is_active' => false,
        ]);

        $manualOwner = User::factory()->gymOwner()->create([
            'name' => 'Sarah Rodriguez',
            'email' => 'sarah@stronglab.test',
            'gym_id' => $manualGym->id,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
        ]);

        $response = $this->actingAs($admin)->post('/admin/users/awaiting-approval/approve-ready');

        $response->assertRedirect(route('admin.users.awaiting-approval'));
        $response->assertSessionHas('success', 'Approved 1 ready signup.');

        $this->assertNotNull($readyOwner->fresh()->approved_at);
        $this->assertTrue((bool) $readyOwner->fresh()->is_active);
        $this->assertNull($manualOwner->fresh()->approved_at);
        $this->assertFalse((bool) $manualOwner->fresh()->is_active);
    }

    public function test_export_pending_list_streams_awaiting_approval_csv(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);
        $gym = Gym::factory()->create(['name' => 'Export Gym']);

        User::factory()->trainer()->create([
            'name' => 'Export Pending',
            'email' => 'export-pending@gym.test',
            'gym_id' => $gym->id,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.users.awaiting-approval', [
            'export' => 'csv',
        ]));

        $response->assertOk();
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $content = $response->streamedContent();
        $csvRows = collect(preg_split('/\r\n|\r|\n/', trim($content)))
            ->map(fn (string $line): array => str_getcsv($line));
        $header = $csvRows->shift();
        $pendingRow = $csvRows->first(fn (array $row): bool => ($row[1] ?? null) === 'export-pending@gym.test');

        $this->assertSame(['Name', 'Email', 'Role', 'Gym', 'Plan', 'Status', 'Risk', 'Submitted'], $header);
        $this->assertNotNull($pendingRow);
        $this->assertSame([
            'Export Pending',
            'export-pending@gym.test',
            'Coach',
            'Export Gym',
            'Package selected',
            'Ready to Approve',
            'Low Risk',
        ], array_slice($pendingRow, 0, 7));
    }

    public function test_approval_api_returns_live_queue_summary_options_and_manual_filter(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $readyGym = Gym::factory()->create(['name' => 'Ready Gym']);
        $manualGym = Gym::factory()->create(['name' => 'Manual Gym']);

        User::factory()->trainer()->create([
            'name' => 'Ready Coach',
            'email' => 'ready-coach@gym.test',
            'gym_id' => $readyGym->id,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => now(),
            'created_at' => now()->subMinutes(4),
        ]);

        $manualOwner = User::factory()->gymOwner()->create([
            'name' => 'Manual Owner',
            'email' => 'manual-owner@gym.test',
            'gym_id' => $manualGym->id,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => null,
            'created_at' => now()->subMinutes(18),
        ]);

        $response = $this->actingAs($admin)->getJson('/api/super-admin/approvals?status=manual_review');

        $response->assertOk()
            ->assertJsonPath('summary.total_pending', 2)
            ->assertJsonPath('summary.manual_review', 1)
            ->assertJsonPath('summary.ready_to_approve', 1)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $manualOwner->id)
            ->assertJsonPath('data.0.user.email', 'manual-owner@gym.test')
            ->assertJsonPath('data.0.role', 'gym_owner')
            ->assertJsonPath('data.0.status', 'manual_review')
            ->assertJsonPath('data.0.risk_level', 'medium')
            ->assertJsonPath('data.0.gym.package_selected', false)
            ->assertJsonPath('filter_options.gyms.0.name', 'Manual Gym');

        $this->assertContains('No package selected', $response->json('data.0.flags'));
    }

    public function test_approval_api_detail_approve_reject_and_bulk_actions_are_live(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
        ]);

        $readyGym = Gym::factory()->create(['name' => 'Bulk Ready Gym']);
        $manualGym = Gym::factory()->create(['name' => 'Bulk Manual Gym']);
        $rejectGym = Gym::factory()->create(['name' => 'Reject Gym']);

        $readyUser = User::factory()->trainer()->create([
            'name' => 'Bulk Ready',
            'email' => 'bulk-ready@gym.test',
            'gym_id' => $readyGym->id,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => now(),
            'is_active' => false,
        ]);

        $manualOwner = User::factory()->gymOwner()->create([
            'name' => 'Bulk Manual',
            'email' => 'bulk-manual@gym.test',
            'gym_id' => $manualGym->id,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
        ]);

        $rejectUser = User::factory()->trainer()->create([
            'name' => 'Reject Pending',
            'email' => 'reject-pending@gym.test',
            'gym_id' => $rejectGym->id,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => now(),
        ]);

        $this->actingAs($admin)
            ->getJson("/api/super-admin/approvals/{$manualOwner->id}")
            ->assertOk()
            ->assertJsonPath('approval.user.email', 'bulk-manual@gym.test')
            ->assertJsonPath('approval.checklist.package_selected.passed', false)
            ->assertJsonPath('approval.checklist.owner_details_completed.passed', true)
            ->assertJsonPath('approval.actions.approve.mode', 'manual');

        $this->actingAs($admin)
            ->postJson("/api/super-admin/approvals/{$manualOwner->id}/approve", [
                'mode' => 'standard',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('mode');

        $this->actingAs($admin)
            ->postJson("/api/super-admin/approvals/{$manualOwner->id}/approve", [
                'mode' => 'manual',
                'notes' => 'Approved after phone verification.',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Manual approval successful.');

        $this->assertNotNull($manualOwner->fresh()->approved_at);
        $this->assertTrue((bool) $manualOwner->fresh()->is_active);

        $this->actingAs($admin)
            ->postJson('/api/super-admin/approvals/bulk', [
                'action' => 'approve_ready',
                'ids' => [$readyUser->id, $rejectUser->id],
            ])
            ->assertOk()
            ->assertJsonPath('approved_count', 2)
            ->assertJsonPath('skipped_count', 0);

        $this->assertNotNull($readyUser->fresh()->approved_at);
        $this->assertNotNull($rejectUser->fresh()->approved_at);

        $rejectedUser = User::factory()->trainer()->create([
            'name' => 'Reject Later',
            'email' => 'reject-later@gym.test',
            'gym_id' => $rejectGym->id,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => now(),
        ]);

        $this->actingAs($admin)
            ->postJson("/api/super-admin/approvals/{$rejectedUser->id}/reject", [
                'reason' => 'Duplicate gym signup',
                'notes' => 'Owner confirmed this was accidental.',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'User rejected.');

        $this->assertSoftDeleted('users', [
            'id' => $rejectedUser->id,
        ]);
    }

    public function test_an_approval_the_hosting_node_only_queued_leaves_the_owner_awaiting_approval(): void
    {
        [$admin, $owner, $node] = $this->remoteOwnerAwaitingApproval(503);

        $this->actingAs($admin)
            ->postJson("/api/super-admin/approvals/{$owner->id}/approve", ['mode' => 'standard'])
            ->assertStatus(202)
            ->assertJsonPath('queued', true)
            ->assertJsonPath('approval.id', $owner->id);

        $this->assertNodeWasAskedToApprove($owner);

        $owner->refresh();
        $this->assertNull($owner->approved_at);
        $this->assertNull($owner->approved_by);
        $this->assertFalse((bool) $owner->is_active);

        $this->assertDatabaseHas('cluster_sync_jobs', [
            'event_type' => 'gym_owner_action_approve',
            'status' => ClusterSyncJob::STATUS_PENDING,
            'target_node_uuid' => $node->uuid,
            'last_http_status' => 503,
        ]);
    }

    public function test_bulk_approve_does_not_count_an_approval_the_hosting_node_only_queued(): void
    {
        [$admin, $owner] = $this->remoteOwnerAwaitingApproval(503);

        $this->actingAs($admin)
            ->postJson('/api/super-admin/approvals/bulk', [
                'action' => 'approve_ready',
                'ids' => [$owner->id],
            ])
            ->assertOk()
            ->assertJsonPath('approved_count', 0)
            ->assertJsonPath('queued_count', 1);

        $this->assertNodeWasAskedToApprove($owner);

        $owner->refresh();
        $this->assertNull($owner->approved_at);
        $this->assertFalse((bool) $owner->is_active);

        $job = ClusterSyncJob::query()->where('event_type', 'gym_owner_action_approve')->sole();
        $this->assertSame(ClusterSyncJob::STATUS_PENDING, $job->status);
        $this->assertSame(503, (int) $job->last_http_status);
        // The retry carries the gym's uuid, or the node would refuse it every time.
        $this->assertSame($owner->gym->uuid, $job->payload['gym_uuid'] ?? null);
    }

    public function test_bulk_approve_sends_the_gym_uuid_to_the_hosting_node_and_approves_the_owner(): void
    {
        [$admin, $owner] = $this->remoteOwnerAwaitingApproval(200);

        $this->actingAs($admin)
            ->postJson('/api/super-admin/approvals/bulk', [
                'action' => 'approve_ready',
                'ids' => [$owner->id],
            ])
            ->assertOk()
            ->assertJsonPath('approved_count', 1)
            ->assertJsonPath('queued_count', 0)
            ->assertJsonPath('skipped_count', 0);

        $this->assertNodeWasAskedToApprove($owner);

        $owner->refresh();
        $this->assertNotNull($owner->approved_at);
        $this->assertSame($admin->id, (int) $owner->approved_by);
        $this->assertTrue((bool) $owner->is_active);

        $this->assertDatabaseMissing('cluster_sync_jobs', [
            'event_type' => 'gym_owner_action_approve',
            'status' => ClusterSyncJob::STATUS_PENDING,
        ]);
    }

    public function test_bulk_approve_carries_on_past_a_signup_that_cannot_be_approved_here(): void
    {
        [$admin, $owner] = $this->remoteOwnerAwaitingApproval(200);

        // Staff of a gym on another node cannot be approved from the admin node.
        $remoteTrainer = User::factory()->trainer()->create([
            'email' => 'remote-trainer@example.test',
            'gym_id' => $owner->gym_id,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => now(),
            'is_active' => false,
        ]);

        $localTrainer = $this->localTrainerAwaitingApproval();

        $response = $this->actingAs($admin)
            ->postJson('/api/super-admin/approvals/bulk', [
                'action' => 'approve_ready',
                'ids' => [$owner->id, $remoteTrainer->id, $localTrainer->id],
            ])
            ->assertOk()
            ->assertJsonPath('approved_count', 2)
            ->assertJsonPath('queued_count', 0)
            ->assertJsonPath('skipped_count', 1)
            ->assertJsonPath('skipped.0.id', $remoteTrainer->id)
            ->assertJsonPath('skipped.0.reason', 'Remote tenant accounts are managed on their hosting node.');

        $this->assertStringContainsString(
            '1 signup was not approved. ' . $remoteTrainer->full_name . ': Remote tenant accounts are managed on their hosting node.',
            (string) $response->json('message'),
        );

        $this->assertNotNull($owner->fresh()->approved_at);
        $this->assertNotNull($localTrainer->fresh()->approved_at);
        $this->assertNull($remoteTrainer->fresh()->approved_at);
    }

    public function test_bulk_approve_carries_on_when_an_approval_can_neither_be_sent_nor_queued(): void
    {
        [$admin, $owner] = $this->remoteOwnerAwaitingApproval(200);

        $this->mock(AdminGymOwnerClusterService::class)
            ->shouldReceive('performAction')
            ->once()
            ->andReturn(['success' => false, 'message' => 'Gym owner not found.']);

        $localTrainer = $this->localTrainerAwaitingApproval();

        $this->actingAs($admin)
            ->postJson('/api/super-admin/approvals/bulk', [
                'action' => 'approve_ready',
                'ids' => [$owner->id, $localTrainer->id],
            ])
            ->assertOk()
            ->assertJsonPath('approved_count', 1)
            ->assertJsonPath('skipped_count', 1)
            ->assertJsonPath('skipped.0.id', $owner->id)
            ->assertJsonPath('skipped.0.reason', 'Gym owner not found.');

        $this->assertNull($owner->fresh()->approved_at);
        $this->assertNotNull($localTrainer->fresh()->approved_at);
    }

    /**
     * A gym owner who has finished checkout, whose gym is on a client node
     * that answers the approval with the given status and body.
     *
     * @param  array<string,mixed>|null  $nodeBody
     * @return array{0: User, 1: User, 2: ServerNode}
     */
    private function remoteOwnerAwaitingApproval(int $nodeStatus, ?array $nodeBody = null): array
    {
        config()->set('cluster.node_role', 'admin');

        // This node has to be registered, or the request is never signed and
        // sent: it would be queued before the client node is asked at all.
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

        $admin = User::factory()->softwareAdmin()->create(['approved_at' => now()]);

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

        $gym = Gym::factory()->create(['server_node_id' => $node->id]);

        $owner = User::factory()->gymOwner()->create([
            'email' => 'remote-owner@example.test',
            'gym_id' => $gym->id,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => now(),
            'is_active' => false,
        ]);

        $nodeBody ??= $nodeStatus === 200
            ? ['success' => true, 'owner' => ['uuid' => $owner->uuid, 'email' => $owner->email, 'is_active' => true]]
            : ['success' => false, 'message' => 'node unavailable'];

        Http::fake([
            'https://europe-1.example.test/api/internal/admin/gym-owner/action*' => Http::response($nodeBody, $nodeStatus),
        ]);

        return [$admin, $owner, $node];
    }

    private function localTrainerAwaitingApproval(): User
    {
        return User::factory()->trainer()->create([
            'email' => 'local-trainer@example.test',
            'gym_id' => Gym::factory()->create(['server_node_id' => null])->id,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => now(),
            'is_active' => false,
        ]);
    }

    private function assertNodeWasAskedToApprove(User $owner): void
    {
        $gymUuid = (string) Gym::query()->whereKey($owner->gym_id)->value('uuid');
        $this->assertNotSame('', $gymUuid);

        Http::assertSent(fn (HttpClientRequest $request): bool => str_starts_with($request->url(), 'https://europe-1.example.test/api/internal/admin/gym-owner/action')
            && ($request['action'] ?? null) === 'approve'
            && ($request['gym_uuid'] ?? null) === $gymUuid
            && ($request['owner_uuid'] ?? null) === $owner->uuid);
    }

    private function extractAwaitingApprovalPayload(string $html): array
    {
        $this->assertMatchesRegularExpression(
            '/<script\b(?=[^>]*\bnonce="[^"]+")(?=[^>]*\btype="application\/json")(?=[^>]*\bid="admin-awaiting-approval-props")[^>]*>\s*(.*?)\s*<\/script>/s',
            $html
        );

        preg_match(
            '/<script\b(?=[^>]*\bnonce="[^"]+")(?=[^>]*\btype="application\/json")(?=[^>]*\bid="admin-awaiting-approval-props")[^>]*>\s*(.*?)\s*<\/script>/s',
            $html,
            $matches
        );

        $payload = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);

        $this->assertIsArray($payload);

        return $payload;
    }
}
