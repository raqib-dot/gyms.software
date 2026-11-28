<?php

namespace Tests\Feature;

use App\Http\Controllers\Internal\ClusterController;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\ClusterSyncJobService;
use App\Services\GymDirectorySyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The admin decides which node hosts a gym (provisioning and the move's
 * cutover). A directory sync from a node must not move that assignment: during
 * a move the target writes the gym row before the import has been checked, and
 * a failed import used to leave the admin pointing at the target for good.
 */
class ClusterGymDirectorySyncHostingTest extends TestCase
{
    use RefreshDatabase;

    private ServerNode $source;

    private ServerNode $target;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');

        $admin = $this->node('admin-01', true, 'admin-token');
        $this->source = $this->node('client-source', false, 'source-token');
        $this->target = $this->node('client-target', false, 'target-token');

        config()->set('cluster.node_id', (string) $admin->uuid);
        config()->set('cluster.admin_node_uuid', (string) $admin->uuid);
    }

    #[Test]
    public function the_move_target_writing_the_gym_mid_import_does_not_take_over_hosting(): void
    {
        $gym = Gym::factory()->create([
            'name' => 'Iron Works',
            'server_node_id' => $this->source->id,
            'pending_server_node_id' => $this->target->id,
        ]);

        $this->sync($this->target, 'target-token', $gym, ['name' => 'Iron Works'])->assertOk();

        $gym->refresh();
        $this->assertSame($this->source->id, (int) $gym->server_node_id);
        $this->assertSame($this->target->id, (int) $gym->pending_server_node_id);
    }

    #[Test]
    public function a_stale_copy_on_the_old_node_does_not_pull_the_gym_back(): void
    {
        $gym = Gym::factory()->create([
            'name' => 'Iron Works',
            'server_node_id' => $this->target->id,
        ]);

        $this->sync($this->source, 'source-token', $gym, ['name' => 'Old Name'])->assertOk();

        $gym->refresh();
        $this->assertSame($this->target->id, (int) $gym->server_node_id);
        $this->assertSame('Iron Works', $gym->name);
    }

    #[Test]
    public function a_client_node_cannot_claim_a_gym_hosted_on_the_admin(): void
    {
        $gym = Gym::factory()->create([
            'name' => 'Admin Hosted',
            'server_node_id' => null,
        ]);

        $this->sync($this->source, 'source-token', $gym, ['name' => 'Hijacked'])->assertOk();

        $gym->refresh();
        $this->assertNull($gym->server_node_id);
        $this->assertSame('Admin Hosted', $gym->name);
    }

    #[Test]
    public function ignored_syncs_are_counted_so_a_wrong_host_record_shows_up(): void
    {
        $gym = Gym::factory()->create([
            'name' => 'Iron Works',
            'server_node_id' => $this->target->id,
        ]);

        $this->sync($this->source, 'source-token', $gym, ['name' => 'Iron Works'])->assertOk();
        $this->sync($this->source, 'source-token', $gym, ['name' => 'Iron Works'])->assertOk();

        $seen = Cache::get(ClusterController::IGNORED_GYM_DIRECTORY_SYNC_CACHE_PREFIX.$gym->uuid);
        $this->assertSame(2, $seen['count']);
        $this->assertSame($this->source->id, $seen['caller_node_id']);

        // A sync from the real host is not counted.
        $this->sync($this->target, 'target-token', $gym, ['name' => 'Iron Works'])->assertOk();
        $this->assertSame(2, Cache::get(ClusterController::IGNORED_GYM_DIRECTORY_SYNC_CACHE_PREFIX.$gym->uuid)['count']);
    }

    #[Test]
    public function refused_user_directory_syncs_are_logged_and_counted_too(): void
    {
        // The admin records the gym on the wrong node; its real host keeps
        // syncing accounts, and each refusal must leave a trace for the audit.
        $gym = Gym::factory()->create([
            'name' => 'Iron Works',
            'server_node_id' => $this->target->id,
        ]);

        Log::spy();

        $this->signedPost($this->source, 'source-token', '/api/internal/users/directory/upsert', [
            'gym_uuid' => (string) $gym->uuid,
            'user_uuid' => (string) Str::uuid(),
            'name' => 'Jo Staff',
            'email' => 'jo.staff@example.test',
            'role' => User::ROLE_GYM_MANAGER,
        ])->assertForbidden();

        $this->signedPost($this->source, 'source-token', '/api/internal/users/directory/delete', [
            'gym_uuid' => (string) $gym->uuid,
            'user_uuid' => (string) Str::uuid(),
        ])->assertForbidden();

        $seen = Cache::get(ClusterController::IGNORED_GYM_DIRECTORY_SYNC_CACHE_PREFIX.$gym->uuid);
        $this->assertIsArray($seen);
        $this->assertSame(2, $seen['count']);
        $this->assertSame($this->source->id, $seen['caller_node_id']);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'User directory sync refused')
                && ($context['gym_uuid'] ?? null) === (string) $gym->uuid
                && ($context['caller_node_id'] ?? null) === $this->source->id
                && (int) ($context['server_node_id'] ?? 0) === $this->target->id)
            ->once(); // the counter has both; the log gets one line an hour per gym
    }

    #[Test]
    public function the_hosting_node_still_updates_its_gym(): void
    {
        $gym = Gym::factory()->create([
            'name' => 'Iron Works',
            'server_node_id' => $this->source->id,
        ]);

        $this->sync($this->source, 'source-token', $gym, ['name' => 'Iron Works Gym'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $gym->refresh();
        $this->assertSame('Iron Works Gym', $gym->name);
        $this->assertSame($this->source->id, (int) $gym->server_node_id);
    }

    #[Test]
    public function a_gym_created_on_a_node_is_recorded_on_that_node(): void
    {
        $uuid = (string) Str::uuid();

        $this->signedPost($this->source, 'source-token', '/api/internal/gyms/sync', [
            'gym_uuid' => $uuid,
            'name' => 'Brand New Gym',
        ])->assertOk();

        $this->assertSame(
            $this->source->id,
            (int) Gym::query()->where('uuid', $uuid)->value('server_node_id')
        );
    }

    /**
     * The owner edits the website address on the hosting node. The admin
     * pushes its own copy back with every gym edit, so that copy has to
     * follow the node's or the push puts the old address back.
     */
    #[Test]
    public function the_hosting_node_sends_the_website_the_owner_set(): void
    {
        $gym = Gym::factory()->create(['website' => 'https://new.example']);

        config()->set('cluster.node_role', 'client');

        $jobs = Mockery::mock(ClusterSyncJobService::class);
        $jobs->shouldReceive('dispatchToAdminOrQueue')
            ->once()
            ->withArgs(fn (string $eventType, string $endpoint, array $payload): bool => $endpoint === '/api/internal/gyms/sync'
                && array_key_exists('website', $payload)
                && $payload['website'] === 'https://new.example')
            ->andReturn(['success' => true, 'queued' => false]);

        (new GymDirectorySyncService($jobs))->syncToAdmin($gym);
    }

    #[Test]
    public function the_admin_copy_of_the_website_follows_the_hosting_node(): void
    {
        $gym = Gym::factory()->create([
            'name' => 'Iron Works',
            'website' => 'https://old.example',
            'server_node_id' => $this->source->id,
        ]);

        $this->sync($this->source, 'source-token', $gym, ['website' => 'https://new.example'])->assertOk();
        $this->assertSame('https://new.example', $gym->refresh()->website);

        // A node that has not been updated yet sends no website: keep ours.
        $this->sync($this->source, 'source-token', $gym, [])->assertOk();
        $this->assertSame('https://new.example', $gym->refresh()->website);

        // The owner cleared it.
        $this->sync($this->source, 'source-token', $gym, ['website' => null])->assertOk();
        $this->assertNull($gym->refresh()->website);
    }

    private function sync(ServerNode $caller, string $token, Gym $gym, array $overrides): TestResponse
    {
        return $this->signedPost($caller, $token, '/api/internal/gyms/sync', array_merge([
            'gym_uuid' => (string) $gym->uuid,
            'name' => (string) $gym->name,
        ], $overrides));
    }

    private function node(string $name, bool $isAdmin, string $token): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => 'https://'.$name.'.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt($token),
            'api_token_encrypted' => encrypt($token),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => $isAdmin,
        ]);
    }

    private function signedPost(ServerNode $caller, string $token, string $path, array $data): TestResponse
    {
        $body = json_encode($data);
        $nonce = Str::random(32);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', implode('.', [
            'POST',
            $path,
            hash('sha256', $body),
            $timestamp,
            $nonce,
        ]), $token);

        return $this->withHeaders([
            'X-Cluster-Node-Id' => (string) $caller->uuid,
            'X-Cluster-Timestamp' => $timestamp,
            'X-Cluster-Nonce' => $nonce,
            'X-Cluster-Signature' => $signature,
        ])->postJson($path, $data);
    }
}
