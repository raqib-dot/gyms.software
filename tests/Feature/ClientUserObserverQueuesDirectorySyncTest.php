<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\ClusterUserSyncDispatchService;
use App\Services\GymDirectorySyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClientUserObserverQueuesDirectorySyncTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function client_user_create_does_not_queue_directory_sync_shadow_job(): void
    {
        // Create the gym before switching into client mode: gyms created on a
        // client node intentionally queue a gym_directory_sync job to keep the
        // admin directory in sync, and that would pollute the assertion below.
        $gym = Gym::factory()->create();

        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', 'fe8fa278-9c33-4862-9888-db2b0142f8d0');
        config()->set('cluster.admin_url', 'https://gyms.software');
        // The observer is on: members are still never copied to the admin node.
        config()->set('cluster.enable_user_sync_observer_in_tests', true);

        User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'observer-sync@example.test',
        ]);

        $this->assertDatabaseCount('cluster_sync_jobs', 0);
    }

    #[Test]
    public function an_owner_turning_marketing_email_off_on_a_client_node_is_sent_to_the_admin(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'notification_preferences' => ['marketing_opt_in' => true],
        ]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        $this->observeAsClientNode();

        $this->mock(ClusterUserSyncDispatchService::class, function ($mock) use ($owner): void {
            $mock->shouldReceive('dispatchClientUserUpsert')
                ->once()
                ->withArgs(fn (User $user): bool => $user->is($owner)
                    && ($user->notification_preferences['marketing_opt_in'] ?? null) === false)
                ->andReturn(['success' => true, 'queued' => false, 'message' => 'Sync delivered immediately.']);
            $mock->shouldNotReceive('dispatchClientUserDelete');
        });

        // What Settings > Profile saves when the owner unticks marketing email.
        $owner->update([
            'notification_preferences' => [
                'marketing_opt_in' => false,
                'email_consent_collected_at' => now()->toIso8601String(),
                'email_consent_source' => 'profile_update',
            ],
        ]);

        // Signing in, a staff alert switch and a member's change send nothing.
        $owner->recordLogin('203.0.113.5');
        $owner->update([
            'notification_preferences' => array_merge($owner->notification_preferences, ['new_member_alerts' => false]),
        ]);
        $member->update(['name' => 'Renamed Member']);
    }

    #[Test]
    public function an_owner_deleted_on_a_client_node_is_deleted_on_the_admin_copy(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->observeAsClientNode();

        $this->mock(ClusterUserSyncDispatchService::class, function ($mock) use ($owner): void {
            $mock->shouldReceive('dispatchClientUserDelete')
                ->once()
                ->withArgs(fn (User $user): bool => $user->is($owner))
                ->andReturn(['success' => true, 'queued' => false, 'message' => 'Sync delivered immediately.']);
        });

        $owner->delete();
    }

    #[Test]
    public function the_admin_node_sends_nothing_when_an_owner_changes(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        config()->set('cluster.enable_user_sync_observer_in_tests', true);
        config()->set('cluster.node_role', 'admin');

        $this->mock(ClusterUserSyncDispatchService::class, function ($mock): void {
            $mock->shouldNotReceive('dispatchClientUserUpsert');
        });

        $owner->update(['name' => 'Admin Side Rename']);
    }

    #[Test]
    public function an_owner_change_is_sent_only_once_its_transaction_has_committed(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id, 'name' => 'First Name']);

        $this->observeAsClientNode();

        $sent = [];
        $this->mock(ClusterUserSyncDispatchService::class, function ($mock) use (&$sent): void {
            $mock->shouldReceive('dispatchClientUserUpsert')
                ->andReturnUsing(function (User $user) use (&$sent): array {
                    $sent[] = ['name' => $user->name, 'open_transactions' => DB::transactionLevel()];

                    return ['success' => true, 'queued' => false, 'message' => 'Sync delivered immediately.'];
                });
        });

        $levelOutsideTransactions = DB::transactionLevel();

        // Rolled back: the admin is never told.
        DB::beginTransaction();
        $owner->update(['name' => 'Rolled Back Name']);
        DB::rollBack();

        // Committed: sent after the commit, not while the rows are locked.
        DB::transaction(function () use ($owner): void {
            $owner->refresh()->update(['name' => 'Committed Name']);
        });

        $this->assertSame([['name' => 'Committed Name', 'open_transactions' => $levelOutsideTransactions]], $sent);
    }

    #[Test]
    public function an_owner_changed_to_a_member_is_sent_once_more_so_the_admin_copy_stops_being_an_owner(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->observeAsClientNode();

        $this->mock(ClusterUserSyncDispatchService::class, function ($mock) use ($owner): void {
            $mock->shouldReceive('dispatchClientUserUpsert')
                ->once()
                ->withArgs(fn (User $user): bool => $user->is($owner) && $user->role === User::ROLE_MEMBER)
                ->andReturn(['success' => true, 'queued' => false, 'message' => 'Sync delivered immediately.']);
        });

        $owner->update(['role' => User::ROLE_MEMBER]);
        // Now a member: later changes stay on this node.
        $owner->update(['name' => 'Member Now']);
    }

    #[Test]
    public function an_owner_the_admin_node_provisions_here_is_not_sent_back_to_it(): void
    {
        // Made before this node acts as a client node, so creating it queues nothing.
        $gym = Gym::factory()->create();
        ServerNode::query()->create([
            'uuid' => 'fe8fa278-9c33-4862-9888-db2b0142f8d0',
            'name' => 'client-01',
            'url' => 'https://client-01.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token-client-01'),
            'api_token_encrypted' => encrypt('token-client-01'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $this->observeAsClientNode();
        $this->withoutMiddleware(ValidateInternalApiRequest::class);
        $this->mock(GymDirectorySyncService::class, fn ($mock) => $mock->shouldReceive('syncToAdmin'));

        // The copy made here from the admin's partial payload works out its
        // own account status. Sent back, it would overwrite the admin's copy.
        $this->mock(ClusterUserSyncDispatchService::class, function ($mock): void {
            $mock->shouldNotReceive('dispatchClientUserUpsert');
            $mock->shouldNotReceive('dispatchClientUserDelete');
        });

        $ownerUuid = (string) Str::uuid();
        $this->postJson('/api/internal/tenants/provision', [
            'gym' => ['uuid' => (string) $gym->uuid, 'name' => (string) $gym->name],
            'owner' => [
                'uuid' => $ownerUuid,
                'email' => 'provisioned-owner@example.test',
                'name' => 'Pat Owner',
                'role' => User::ROLE_GYM_OWNER,
                'approved_at' => now()->toIso8601String(),
            ],
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertDatabaseHas('users', [
            'uuid' => $ownerUuid,
            'gym_id' => $gym->id,
            'role' => User::ROLE_GYM_OWNER,
        ]);

        // A change the owner makes here later is still sent.
        $this->mock(ClusterUserSyncDispatchService::class, function ($mock) use ($ownerUuid): void {
            $mock->shouldReceive('dispatchClientUserUpsert')
                ->once()
                ->withArgs(fn (User $user): bool => (string) $user->uuid === $ownerUuid)
                ->andReturn(['success' => true, 'queued' => false, 'message' => 'Sync delivered immediately.']);
        });
        User::query()->where('uuid', $ownerUuid)->firstOrFail()->update(['name' => 'Pat Renamed']);
    }

    private function observeAsClientNode(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', 'fe8fa278-9c33-4862-9888-db2b0142f8d0');
        config()->set('cluster.enable_user_sync_observer_in_tests', true);
    }
}
