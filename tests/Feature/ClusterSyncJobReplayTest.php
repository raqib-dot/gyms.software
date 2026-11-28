<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\ClusterSyncJob;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Services\ClusterSyncJobService;
use App\Services\ServerConnector;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the sync queue sends when it retries a job, and what it must not send:
 * a copy saved with the password taken out, or an older change that a newer
 * one, already delivered, has replaced.
 */
class ClusterSyncJobReplayTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER_ACTION_ENDPOINT = '/api/internal/admin/gym-owner/action';

    private const IP_RULES_ENDPOINT = '/api/internal/security/ip-rules/sync';

    private const LOGOUT_ENDPOINT = '/api/internal/auth/logout-user';

    private ServerNode $node;

    private bool $nodeUp = true;

    /** @var list<array<string,mixed>> */
    private array $sent = [];

    /**
     * Gyms whose owner the fake node has approved. Like the real node, it
     * refuses onboarding for an owner who is not approved yet.
     *
     * @var array<string, true>
     */
    private array $approvedOnNode = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');

        $this->node = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
    }

    #[Test]
    public function a_password_change_saved_without_the_password_is_never_sent_again(): void
    {
        $service = $this->service();
        $gymUuid = (string) Str::uuid();
        $this->nodeUp = false;

        // What AdminGymOwnerClusterService sends for a new owner password.
        $result = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_admin_update',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'admin_update', 'password' => 'NewSecret123', 'revoke_sessions' => true],
            queueOnFailure: false,
            auditPayload: ['gym_uuid' => $gymUuid, 'action' => 'admin_update', 'password' => '[REDACTED]', 'revoke_sessions' => true],
        );

        $this->assertFalse($result['success']);
        $job = ClusterSyncJob::query()->findOrFail($result['job_id']);
        $this->assertSame('[REDACTED]', $job->payload['password']);
        $this->assertTrue(ClusterSyncJobService::holdsRedactedCopy($job->payload));

        // The queue page neither offers nor accepts a retry.
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin)
            ->postJson(route('admin.cluster-sync-jobs.retry', $job))
            ->assertStatus(422);
        $this->assertSame(ClusterSyncJob::STATUS_FAILED, $job->fresh()->status);

        $row = collect($this->actingAs($admin)->getJson(route('admin.cluster-sync-jobs.data'))->json('jobs'))
            ->firstWhere('id', $job->id);
        $this->assertFalse($row['canRetry']);

        // A copy put back in the queue before the marker existed is still not sent.
        $this->nodeUp = true;
        $job->forceFill([
            'status' => ClusterSyncJob::STATUS_PENDING,
            'next_attempt_at' => now(),
            'max_attempts' => 2,
            'payload' => array_diff_key($job->payload, [ClusterSyncJobService::REDACTED_COPY_MARKER => true]),
        ])->save();

        $service->processDueJobs();

        $this->assertSame([], $this->sent);
        $job->refresh();
        $this->assertSame(ClusterSyncJob::STATUS_FAILED, $job->status);
        $this->assertStringContainsString('passwords and secrets', (string) $job->last_error);
    }

    #[Test]
    public function a_client_node_refuses_a_request_holding_the_redacted_text(): void
    {
        config()->set('cluster.node_role', 'client');

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        DB::table('users')->where('id', $owner->id)->update(['password' => Hash::make('OwnPassword123')]);
        Setting::set('services.stripe_connect.partner_client_secret', 'sk_partner_real', 'encrypted');
        Setting::set('services.gocardless.partner_client_secret', 'gc_partner_real', 'encrypted');
        Setting::set('services.mailcast.api_token', 'mailcast_real', 'encrypted');

        $requests = [
            '/api/internal/admin/gym-owner/action' => [
                'gym_uuid' => (string) $gym->uuid,
                'owner_uuid' => (string) $owner->uuid,
                'action' => 'admin_update',
                'password' => '[REDACTED]',
                'revoke_sessions' => true,
            ],
            '/api/internal/config/stripe-connect/sync' => ['settings' => [
                'services.stripe_connect.enabled' => '1',
                'services.stripe_connect.partner_client_secret' => '[REDACTED]',
            ]],
            '/api/internal/config/gocardless/sync' => ['settings' => [
                'services.gocardless.partner_client_secret' => '[REDACTED]',
            ]],
            '/api/internal/config/mailcast/sync' => ['settings' => [
                'services.mailcast.enabled' => '1',
                'services.mailcast.api_token' => '[REDACTED]',
            ]],
        ];

        foreach ($requests as $path => $body) {
            $this->withoutMiddleware(ValidateInternalApiRequest::class)
                ->postJson($path, $body)
                ->assertStatus(422)
                ->assertJson(['success' => false]);
        }

        $this->assertTrue(Hash::check('OwnPassword123', (string) DB::table('users')->where('id', $owner->id)->value('password')));
        $this->assertSame('sk_partner_real', Setting::get('services.stripe_connect.partner_client_secret'));
        $this->assertSame('gc_partner_real', Setting::get('services.gocardless.partner_client_secret'));
        $this->assertSame('mailcast_real', Setting::get('services.mailcast.api_token'));
    }

    #[Test]
    public function a_queued_suspension_does_not_switch_off_an_owner_the_admin_has_since_turned_back_on(): void
    {
        $service = $this->service();
        $gymUuid = (string) Str::uuid();
        $otherGymUuid = (string) Str::uuid();

        $this->nodeUp = false;
        $suspension = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_admin_update',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'admin_update', 'name' => 'Sam Owner', 'is_active' => false],
        );
        $otherGym = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_approve',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $otherGymUuid, 'action' => 'approve'],
        );
        $this->assertTrue($suspension['queued']);
        $this->assertTrue($otherGym['queued']);

        // The node is back and the admin turns the owner on again.
        $this->nodeUp = true;
        $reactivation = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_admin_update',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'admin_update', 'is_active' => true],
        );
        $this->assertTrue($reactivation['success']);
        $this->assertFalse($reactivation['queued']);
        $this->sent = [];

        $service->processDueJobs();

        // The older job still renames the owner, but no longer suspends them.
        $this->assertCount(2, $this->sent);
        $this->assertSame($gymUuid, $this->sent[0]['gym_uuid']);
        $this->assertSame('Sam Owner', $this->sent[0]['name']);
        $this->assertArrayNotHasKey('is_active', $this->sent[0]);
        // Another gym's owner is not affected.
        $this->assertEquals(['gym_uuid' => $otherGymUuid, 'action' => 'approve'], Arr::only($this->sent[1], ['gym_uuid', 'action']));
        $this->assertSame(ClusterSyncJob::STATUS_DELIVERED, ClusterSyncJob::query()->find($suspension['job_id'])->status);
    }

    #[Test]
    public function a_queued_suspension_with_nothing_else_in_it_is_not_sent_at_all(): void
    {
        $service = $this->service();
        $gymUuid = (string) Str::uuid();

        $this->nodeUp = false;
        $suspension = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_admin_update',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'admin_update', 'is_active' => false, 'revoke_sessions' => true],
        );

        // The admin turns the owner back on and signs them out.
        $this->nodeUp = true;
        $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_admin_update',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'admin_update', 'is_active' => true, 'revoke_sessions' => true],
        );
        $this->sent = [];

        $stats = $service->processDueJobs();

        $this->assertSame([], $this->sent);
        // Stopped on purpose: counted apart from deliveries that failed.
        $this->assertSame(1, $stats['skipped']);
        $this->assertSame(0, $stats['failed']);
        $job = ClusterSyncJob::query()->findOrFail($suspension['job_id']);
        $this->assertSame(ClusterSyncJob::STATUS_FAILED, $job->status);
        $this->assertStringContainsString('newer change', (string) $job->last_error);
    }

    #[Test]
    public function a_queued_suspension_is_not_sent_after_the_owner_was_approved_but_its_sign_out_still_is(): void
    {
        $service = $this->service();
        $gymUuid = (string) Str::uuid();

        $this->nodeUp = false;
        $suspension = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_admin_update',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'admin_update', 'is_active' => false, 'revoke_sessions' => true],
        );

        // Approving switches the owner on but ends no sessions, so the
        // sessions the admin asked to end are still open on the node.
        $this->nodeUp = true;
        $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_approve',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'approve'],
        );
        $this->sent = [];

        $service->processDueJobs();

        $this->assertCount(1, $this->sent);
        $this->assertSame($gymUuid, $this->sent[0]['gym_uuid']);
        $this->assertTrue($this->sent[0]['revoke_sessions']);
        $this->assertArrayNotHasKey('is_active', $this->sent[0]);
        $this->assertSame(ClusterSyncJob::STATUS_DELIVERED, ClusterSyncJob::query()->find($suspension['job_id'])->status);
    }

    #[Test]
    public function a_newer_change_that_ended_no_sessions_does_not_cancel_a_queued_sign_out(): void
    {
        $service = $this->service();
        $gymUuid = (string) Str::uuid();

        $this->nodeUp = false;
        $signOut = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_admin_update',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'admin_update', 'name' => 'Sam Owner', 'revoke_sessions' => true],
        );

        // A newer change that says not to sign the owner out ended nothing.
        $this->nodeUp = true;
        $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_admin_update',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'admin_update', 'phone' => '07700900123', 'is_active' => true, 'revoke_sessions' => false],
        );
        $this->sent = [];

        $service->processDueJobs();

        $this->assertCount(1, $this->sent);
        $this->assertSame('Sam Owner', $this->sent[0]['name']);
        $this->assertTrue($this->sent[0]['revoke_sessions']);
        $this->assertSame(ClusterSyncJob::STATUS_DELIVERED, ClusterSyncJob::query()->find($signOut['job_id'])->status);
    }

    #[Test]
    public function a_queued_email_check_is_still_sent_after_a_newer_change_that_did_not_mark_the_email_checked(): void
    {
        $service = $this->service();
        $gymUuid = (string) Str::uuid();

        // The admin's owner form always sends its three switches, even when
        // they are not ticked.
        $this->nodeUp = false;
        $verification = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_admin_update',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'admin_update', 'is_active' => true, 'email_verified' => true, 'revoke_sessions' => false],
        );

        // A newer change to the phone number. Its unticked email box never
        // marks an email as not checked on the node.
        $this->nodeUp = true;
        $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_admin_update',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'admin_update', 'phone' => '07700900123', 'is_active' => true, 'email_verified' => false, 'revoke_sessions' => false],
        );
        $this->sent = [];

        $service->processDueJobs();

        $this->assertCount(1, $this->sent);
        $this->assertTrue($this->sent[0]['email_verified']);
        $this->assertArrayNotHasKey('is_active', $this->sent[0]);
        $this->assertSame(ClusterSyncJob::STATUS_DELIVERED, ClusterSyncJob::query()->find($verification['job_id'])->status);
    }

    #[Test]
    public function a_job_left_unsent_on_purpose_does_not_mark_the_nodes_sync_queue_unhealthy(): void
    {
        $service = $this->service();
        $gymUuid = (string) Str::uuid();

        $this->nodeUp = false;
        $suspension = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_admin_update',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'admin_update', 'is_active' => false, 'revoke_sessions' => true],
        );
        $this->nodeUp = true;
        $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_admin_update',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'admin_update', 'is_active' => true, 'revoke_sessions' => true],
        );
        $service->processDueJobs();
        $this->assertTrue(ClusterSyncJobService::wasSkippedOnPurpose(ClusterSyncJob::query()->findOrFail($suspension['job_id'])));

        $admin = User::factory()->softwareAdmin()->create();
        $queue = $this->actingAs($admin)->getJson(route('admin.servers.show-data', $this->node))->assertOk()->json('syncQueue');

        $this->assertSame(0, $queue['failed']);
        $this->assertTrue($queue['healthy']);

        // A job that really could not be delivered still counts.
        ClusterSyncJob::query()->create([
            'direction' => 'admin_to_client',
            'event_type' => 'gym_directory_sync',
            'idempotency_key' => (string) Str::uuid(),
            'status' => ClusterSyncJob::STATUS_FAILED,
            'target_kind' => ClusterSyncJob::TARGET_NODE,
            'target_node_uuid' => (string) $this->node->uuid,
            'endpoint' => '/api/internal/sync/gym',
            'method' => 'POST',
            'payload' => ['gym_uuid' => $gymUuid],
            'attempts' => 25,
            'max_attempts' => 25,
            'last_error' => 'Connection error: timed out',
        ]);

        $queue = $this->actingAs($admin)->getJson(route('admin.servers.show-data', $this->node))->assertOk()->json('syncQueue');

        $this->assertSame(1, $queue['failed']);
        $this->assertFalse($queue['healthy']);
    }

    #[Test]
    public function a_queued_job_that_only_quotes_the_redaction_text_is_still_sent(): void
    {
        $service = $this->service();

        $this->nodeUp = false;
        $reply = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'support_ticket_reply_sync',
            endpoint: '/api/internal/support/tickets/reply',
            payload: ['ticket_uuid' => (string) Str::uuid(), 'body' => '[REDACTED]'],
        );
        $this->assertTrue($reply['queued']);

        $job = ClusterSyncJob::query()->findOrFail($reply['job_id']);
        $this->assertFalse(ClusterSyncJobService::jobHoldsRedactedCopy($job));

        $this->nodeUp = true;
        $service->processDueJobs();

        $this->assertCount(1, $this->sent);
        $this->assertSame('[REDACTED]', $this->sent[0]['body']);
        $this->assertSame(ClusterSyncJob::STATUS_DELIVERED, $job->fresh()->status);
    }

    #[Test]
    public function an_approval_and_an_onboarding_queued_while_the_node_was_down_are_both_sent_approval_first(): void
    {
        $service = $this->service();
        $gymUuid = (string) Str::uuid();

        // The admin approves the owner, then activates onboarding, while the
        // node cannot be reached.
        $this->nodeUp = false;
        $approve = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_approve',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'approve', 'approved_by' => 1],
        );
        $onboarding = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_activate_onboarding',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'activate_onboarding'],
        );

        $this->nodeUp = true;
        $service->processDueJobs();

        $this->assertSame(['approve', 'activate_onboarding'], array_column($this->sent, 'action'));
        $this->assertSame(ClusterSyncJob::STATUS_DELIVERED, ClusterSyncJob::query()->find($approve['job_id'])->status);
        $this->assertSame(ClusterSyncJob::STATUS_DELIVERED, ClusterSyncJob::query()->find($onboarding['job_id'])->status);
    }

    #[Test]
    public function an_onboarding_the_node_refuses_does_not_stop_the_approval_it_waits_for(): void
    {
        $service = $this->service();
        $gymUuid = (string) Str::uuid();

        $this->nodeUp = false;
        $approve = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_approve',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'approve'],
        );
        // The approval has been retried a few times and waits a while
        // before its next try.
        ClusterSyncJob::query()->whereKey($approve['job_id'])->update([
            'attempts' => 6,
            'next_attempt_at' => now()->addMinutes(20),
        ]);

        // The node is back. Onboarding is sent straight away and refused,
        // because the owner is not approved there yet.
        $this->nodeUp = true;
        $onboarding = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_activate_onboarding',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $gymUuid, 'action' => 'activate_onboarding'],
        );
        $this->assertTrue($onboarding['queued']);

        // Its retry comes first and is refused again.
        $service->processDueJobs();
        $this->assertSame(['activate_onboarding', 'activate_onboarding'], array_column($this->sent, 'action'));

        // The approval comes due and is still sent, then onboarding goes through.
        $this->travel(21)->minutes();
        $service->processDueJobs();

        $this->assertSame(ClusterSyncJob::STATUS_DELIVERED, ClusterSyncJob::query()->find($approve['job_id'])->status);
        $this->assertSame(ClusterSyncJob::STATUS_DELIVERED, ClusterSyncJob::query()->find($onboarding['job_id'])->status);
        $this->assertSame(
            ['activate_onboarding', 'activate_onboarding', 'approve', 'activate_onboarding'],
            array_column($this->sent, 'action'),
        );
    }

    #[Test]
    public function a_queued_approval_is_dropped_only_when_the_owner_was_switched_off_since(): void
    {
        $service = $this->service();
        $suspendedGym = (string) Str::uuid();
        $reactivatedGym = (string) Str::uuid();

        $this->nodeUp = false;
        $droppedApproval = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_approve',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $suspendedGym, 'action' => 'approve'],
        );
        $keptOnboarding = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'gym_owner_action_activate_onboarding',
            endpoint: self::OWNER_ACTION_ENDPOINT,
            payload: ['gym_uuid' => $reactivatedGym, 'action' => 'activate_onboarding'],
        );

        // Once the node is back the admin suspends one owner, and suspends
        // then re-activates the other.
        $this->nodeUp = true;
        $this->approvedOnNode[$reactivatedGym] = true;
        foreach ([[$suspendedGym, false], [$reactivatedGym, false], [$reactivatedGym, true]] as [$gymUuid, $isActive]) {
            $service->dispatchToNodeOrQueue(
                node: $this->node,
                eventType: 'gym_owner_action_admin_update',
                endpoint: self::OWNER_ACTION_ENDPOINT,
                payload: ['gym_uuid' => $gymUuid, 'action' => 'admin_update', 'is_active' => $isActive],
            );
        }
        $this->sent = [];

        $service->processDueJobs();

        $this->assertSame([[$reactivatedGym, 'activate_onboarding']], array_map(
            fn (array $sent): array => [$sent['gym_uuid'], $sent['action']],
            $this->sent,
        ));
        $this->assertSame(ClusterSyncJob::STATUS_FAILED, ClusterSyncJob::query()->find($droppedApproval['job_id'])->status);
        $this->assertSame(ClusterSyncJob::STATUS_DELIVERED, ClusterSyncJob::query()->find($keptOnboarding['job_id'])->status);
    }

    #[Test]
    public function a_queued_ip_block_is_not_sent_after_the_admin_unblocked_that_ip(): void
    {
        $service = $this->service();

        $this->nodeUp = false;
        $block = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'security_ip_rules_block_upsert',
            endpoint: self::IP_RULES_ENDPOINT,
            payload: ['action' => 'block_upsert', 'ip_address' => '203.0.113.9', 'terminate_sessions' => true],
        );
        $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'security_ip_rules_block_upsert',
            endpoint: self::IP_RULES_ENDPOINT,
            payload: ['action' => 'block_upsert', 'ip_address' => '198.51.100.7'],
        );

        $this->nodeUp = true;
        $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'security_ip_rules_block_remove',
            endpoint: self::IP_RULES_ENDPOINT,
            payload: ['action' => 'block_remove', 'ip_address' => '203.0.113.9'],
        );
        $this->sent = [];

        $service->processDueJobs();

        $this->assertSame(['198.51.100.7'], array_column($this->sent, 'ip_address'));
        $job = ClusterSyncJob::query()->findOrFail($block['job_id']);
        $this->assertSame(ClusterSyncJob::STATUS_FAILED, $job->status);
        $this->assertStringContainsString('newer change', (string) $job->last_error);

        // The queue page does not offer to send it again, and refuses to.
        $admin = User::factory()->softwareAdmin()->create();
        $row = collect($this->actingAs($admin)->getJson(route('admin.cluster-sync-jobs.data'))->json('jobs'))
            ->firstWhere('id', $job->id);
        $this->assertFalse($row['canRetry']);
        $this->actingAs($admin)
            ->postJson(route('admin.cluster-sync-jobs.retry', $job))
            ->assertStatus(422);
        $this->assertSame(ClusterSyncJob::STATUS_FAILED, $job->fresh()->status);
    }

    #[Test]
    public function two_waiting_changes_to_the_same_ip_are_both_sent_oldest_first(): void
    {
        $service = $this->service();

        $this->nodeUp = false;
        foreach (['block_upsert', 'block_remove'] as $action) {
            $service->dispatchToNodeOrQueue(
                node: $this->node,
                eventType: 'security_ip_rules_'.$action,
                endpoint: self::IP_RULES_ENDPOINT,
                payload: ['action' => $action, 'ip_address' => '203.0.113.9'],
            );
        }

        $this->nodeUp = true;
        $service->processDueJobs();

        $this->assertSame(['block_upsert', 'block_remove'], array_column($this->sent, 'action'));
    }

    #[Test]
    public function a_queued_block_that_ends_sessions_still_ends_them_after_a_newer_block_without_that(): void
    {
        $service = $this->service();

        $this->nodeUp = false;
        $olderBlock = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'security_ip_rules_block_upsert',
            endpoint: self::IP_RULES_ENDPOINT,
            payload: [
                'action' => 'block_upsert',
                'ip_address' => '203.0.113.9',
                'reason' => 'Password guessing',
                'blocked_until' => now()->addHour()->toIso8601String(),
                'terminate_sessions' => true,
                'session_role' => 'gym_owner',
            ],
        );

        // Once the node is back the admin extends the block, without asking
        // to end sessions this time.
        $this->nodeUp = true;
        $extendedUntil = now()->addDays(7)->toIso8601String();
        $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'security_ip_rules_block_upsert',
            endpoint: self::IP_RULES_ENDPOINT,
            payload: [
                'action' => 'block_upsert',
                'ip_address' => '203.0.113.9',
                'reason' => 'Extended block',
                'blocked_until' => $extendedUntil,
                'terminate_sessions' => false,
                'session_role' => null,
            ],
        );
        $this->sent = [];

        $service->processDueJobs();

        // The sessions still end, and the block stays as the admin last set it.
        $this->assertCount(1, $this->sent);
        $this->assertSame('203.0.113.9', $this->sent[0]['ip_address']);
        $this->assertTrue($this->sent[0]['terminate_sessions']);
        $this->assertSame('gym_owner', $this->sent[0]['session_role']);
        $this->assertSame('Extended block', $this->sent[0]['reason']);
        $this->assertSame($extendedUntil, $this->sent[0]['blocked_until']);
        $this->assertSame(
            ClusterSyncJob::query()->find($olderBlock['job_id'])->idempotency_key,
            $this->sent[0]['idempotency_key'],
        );
        $this->assertSame(ClusterSyncJob::STATUS_DELIVERED, ClusterSyncJob::query()->find($olderBlock['job_id'])->status);
    }

    #[Test]
    public function a_queued_block_that_ends_sessions_is_dropped_once_a_newer_block_has_ended_them(): void
    {
        $service = $this->service();

        $this->nodeUp = false;
        $olderBlock = $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'security_ip_rules_block_upsert',
            endpoint: self::IP_RULES_ENDPOINT,
            payload: ['action' => 'block_upsert', 'ip_address' => '203.0.113.9', 'terminate_sessions' => true, 'session_role' => 'member'],
        );

        $this->nodeUp = true;
        $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'security_ip_rules_block_upsert',
            endpoint: self::IP_RULES_ENDPOINT,
            payload: ['action' => 'block_upsert', 'ip_address' => '203.0.113.9', 'terminate_sessions' => true, 'session_role' => null],
        );
        $this->sent = [];

        $service->processDueJobs();

        $this->assertSame([], $this->sent);
        $this->assertSame(ClusterSyncJob::STATUS_FAILED, ClusterSyncJob::query()->find($olderBlock['job_id'])->status);
    }

    #[Test]
    public function a_queued_sign_out_is_dropped_only_after_a_newer_sign_out_for_that_person_arrived(): void
    {
        $service = $this->service();
        $signedOutAgain = User::factory()->gymOwner()->create();
        // Signed in again since, but only the node knows about its own
        // sessions, so the sign-out is still sent.
        $signedInAgain = User::factory()->gymOwner()->create(['last_login_at' => now()->addMinute()]);

        $this->nodeUp = false;
        $stale = $this->queueSignOut($service, $signedOutAgain);
        $current = $this->queueSignOut($service, $signedInAgain);

        $this->nodeUp = true;
        $this->queueSignOut($service, $signedOutAgain);
        $this->sent = [];

        $service->processDueJobs();

        $this->assertSame([(string) $signedInAgain->uuid], array_column($this->sent, 'user_uuid'));
        $this->assertSame(ClusterSyncJob::STATUS_DELIVERED, ClusterSyncJob::query()->find($current['job_id'])->status);
        $staleJob = ClusterSyncJob::query()->findOrFail($stale['job_id']);
        $this->assertSame(ClusterSyncJob::STATUS_FAILED, $staleJob->status);
        $this->assertStringContainsString('newer change', (string) $staleJob->last_error);
    }

    /**
     * @return array<string, mixed>
     */
    private function queueSignOut(ClusterSyncJobService $service, User $user): array
    {
        return $service->dispatchToNodeOrQueue(
            node: $this->node,
            eventType: 'auth_logout_user',
            endpoint: self::LOGOUT_ENDPOINT,
            payload: ['user_uuid' => (string) $user->uuid, 'email' => (string) $user->email],
        );
    }

    private function service(): ClusterSyncJobService
    {
        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('postToNode')->andReturnUsing(function (ServerNode $node, string $path, array $data): Response {
            if (! $this->nodeUp) {
                throw new \RuntimeException('Connection refused');
            }

            $this->sent[] = $data;

            if ($path === self::OWNER_ACTION_ENDPOINT) {
                $gymUuid = (string) ($data['gym_uuid'] ?? '');
                if (($data['action'] ?? null) === 'approve') {
                    $this->approvedOnNode[$gymUuid] = true;
                }
                if (($data['action'] ?? null) === 'activate_onboarding' && ! isset($this->approvedOnNode[$gymUuid])) {
                    return $this->response(422, ['success' => false, 'message' => 'Gym owner must be approved before onboarding activation.']);
                }
            }

            return $this->response(200, ['success' => true]);
        });

        return new ClusterSyncJobService($connector);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function response(int $status, array $body): Response
    {
        return new Response(new Psr7Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body)));
    }
}
