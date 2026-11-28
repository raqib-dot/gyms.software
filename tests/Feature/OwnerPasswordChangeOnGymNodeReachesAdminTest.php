<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\ClusterSyncJob;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\ClusterUserDirectorySyncService;
use App\Services\ClusterUserSyncDispatchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The admin node keeps a copy of each gym owner, password included, and the
 * main site's gym sign-in checks that copy first. A password the owner
 * changed or reset on their gym's own node never reached it, so the old
 * password still signed in on the main site.
 */
class OwnerPasswordChangeOnGymNodeReachesAdminTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_PASSWORD = 'Old-password-123';

    private const NEW_PASSWORD = 'New-password-4567';

    #[Test]
    public function the_old_password_stops_working_on_the_main_site_once_the_gyms_node_sends_the_new_one(): void
    {
        [$gymNode, $gym] = $this->actAsAdminNodeWithRemoteGym();
        $owner = $this->owner($gym, ['remember_token' => 'intruder-remember-token']);

        config()->set('session.driver', 'database');
        DB::table('sessions')->insert([
            'id' => 'intruder-session',
            'user_id' => $owner->id,
            'ip_address' => '203.0.113.9',
            'user_agent' => 'test',
            'payload' => base64_encode('a:0:{}'),
            'last_activity' => time(),
        ]);

        $this->sendFromGymNode($gymNode, $gym, $owner, [
            'password_hash' => Hash::make(self::NEW_PASSWORD),
            'password_changed' => true,
        ])->assertOk();

        $owner->refresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, (string) $owner->password));
        $this->assertFalse(Hash::check(self::OLD_PASSWORD, (string) $owner->password));

        // Whoever was signed in here with the old password is out.
        $this->assertDatabaseMissing('sessions', ['id' => 'intruder-session']);
        config()->set('session.driver', 'array');
        $this->assertNotSame('intruder-remember-token', $owner->remember_token);

        // The gym's node no longer accepts the old password either.
        Http::fake(fn () => Http::response(['success' => false, 'message' => 'Invalid credentials.'], 401));

        $this->signInOnMainSite($owner->email, self::OLD_PASSWORD)->assertSessionHasErrors('email');
        $this->assertGuest('web');

        $this->signInOnMainSite($owner->email, self::NEW_PASSWORD)
            ->assertRedirect(route('gym.login.host', absolute: false));
        $this->assertAuthenticatedAs($owner, 'web');
    }

    #[Test]
    public function a_sync_that_only_carries_the_current_password_does_not_sign_the_owner_out(): void
    {
        [$gymNode, $gym] = $this->actAsAdminNodeWithRemoteGym();
        $owner = $this->owner($gym, ['remember_token' => 'owners-remember-token']);

        // A name change on the gym's node carries the password as it stands.
        $this->sendFromGymNode($gymNode, $gym, $owner, [
            'password_hash' => Hash::make(self::NEW_PASSWORD),
            'password_changed' => false,
        ])->assertOk();

        $owner->refresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, (string) $owner->password));
        $this->assertSame('owners-remember-token', $owner->remember_token);
    }

    #[Test]
    public function a_sync_without_a_usable_password_leaves_the_admin_copy_alone(): void
    {
        [$gymNode, $gym] = $this->actAsAdminNodeWithRemoteGym();
        $owner = $this->owner($gym);

        // A node on older code sends no password at all.
        $this->sendFromGymNode($gymNode, $gym, $owner, [])->assertOk();
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, (string) $owner->refresh()->password));

        // Text that is not a password hash is never stored as one.
        $this->sendFromGymNode($gymNode, $gym, $owner, [
            'password_hash' => 'not-a-hash',
            'password_changed' => true,
        ])->assertOk();
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, (string) $owner->refresh()->password));
    }

    #[Test]
    public function a_gyms_node_sends_the_owners_new_password_to_the_admin_node(): void
    {
        $gym = Gym::factory()->create();
        $owner = $this->owner($gym);
        $manager = User::factory()->create([
            'gym_id' => $gym->id,
            'uuid' => (string) Str::uuid(),
            'role' => User::ROLE_GYM_MANAGER,
        ]);

        $this->actAsClientNode();

        $owner->update(['password' => Hash::make(self::NEW_PASSWORD)]);

        $sent = $this->lastUserSyncPayload();
        $this->assertSame((string) $owner->uuid, $sent['user_uuid']);
        $this->assertSame((string) $owner->fresh()->getAttributes()['password'], $sent['password_hash']);
        $this->assertTrue($sent['password_changed']);

        // Any other change carries the password as it stands, not as a change.
        $owner->update(['name' => 'Renamed Owner']);

        $sent = $this->lastUserSyncPayload();
        $this->assertSame((string) $owner->fresh()->getAttributes()['password'], $sent['password_hash']);
        $this->assertFalse($sent['password_changed']);

        // Only owners sign in on the main site, so only their password is sent.
        $staffPayload = $this->payloadSentFor($manager);
        $this->assertArrayNotHasKey('password_hash', $staffPayload);
    }

    #[Test]
    public function a_node_whose_accounts_sign_in_through_the_admin_node_never_sends_its_placeholder_passwords(): void
    {
        $gym = Gym::factory()->create();
        $owner = $this->owner($gym);

        $this->actAsClientNode();
        config()->set('cluster.auth_strategy', 'legacy_sso');

        $this->assertArrayNotHasKey('password_hash', $this->payloadSentFor($owner));
    }

    #[Test]
    public function a_password_the_admin_node_sets_is_not_sent_back_to_it_as_a_change(): void
    {
        $gym = Gym::factory()->create();
        $owner = $this->owner($gym, ['must_change_password' => true]);

        $this->actAsClientNode();

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/admin/gym-owner/action', [
                'gym_uuid' => $gym->uuid,
                'action' => 'admin_update',
                'owner_uuid' => $owner->uuid,
                'password' => self::NEW_PASSWORD,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $owner->refresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, (string) $owner->password));
        $this->assertFalse((bool) $owner->must_change_password);

        // The admin node's copy gets the password as it now stands here.
        // Marked as a change, it would end the session of an owner who has
        // just changed their password on the admin node.
        $sent = $this->lastUserSyncPayload();
        $this->assertSame((string) $owner->getAttributes()['password'], $sent['password_hash']);
        $this->assertFalse($sent['password_changed']);
        $this->assertSame(0, ClusterSyncJob::query()
            ->where('event_type', 'user_directory_upsert')
            ->get()
            ->filter(fn (ClusterSyncJob $job): bool => ($job->payload['password_changed'] ?? false) === true)
            ->count());
    }

    /**
     * @return array{0: ServerNode, 1: Gym}
     */
    private function actAsAdminNodeWithRemoteGym(): array
    {
        config([
            'cluster.node_role' => 'admin',
            'cluster.auth_strategy' => 'local',
            'cluster.admin_hosts_tenants' => false,
            'cluster.admin_url' => 'https://gyms.software',
            'app.url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
        ]);

        $admin = $this->node('admin-01', 'https://gyms.software', true, 'admin-token');
        $gymNode = $this->node('client-01', 'https://client-01.gyms.software', false, 'client-token');

        config()->set('cluster.node_id', (string) $admin->uuid);
        config()->set('cluster.admin_node_uuid', (string) $admin->uuid);

        return [$gymNode, Gym::factory()->create(['server_node_id' => $gymNode->id])];
    }

    private function actAsClientNode(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.auth_strategy', 'local');
        config()->set('cluster.node_id', 'fe8fa278-9c33-4862-9888-db2b0142f8d0');
        config()->set('cluster.enable_user_sync_observer_in_tests', true);
    }

    /**
     * @param  array<string,mixed>  $attributes
     */
    private function owner(Gym $gym, array $attributes = []): User
    {
        return User::factory()->gymOwner()->create(array_merge([
            'gym_id' => $gym->id,
            'uuid' => (string) Str::uuid(),
            'email' => 'owner@example.test',
            'password' => Hash::make(self::OLD_PASSWORD),
            'email_verified_at' => now(),
            'approved_at' => now(),
            'is_active' => true,
        ], $attributes));
    }

    /**
     * The account sync the gym's node last tried to send. The admin node is
     * not reachable in this test, so the send is kept in the queue.
     *
     * @return array<string,mixed>
     */
    private function lastUserSyncPayload(): array
    {
        $job = ClusterSyncJob::query()
            ->where('event_type', 'user_directory_upsert')
            ->orderByDesc('id')
            ->firstOrFail();

        return (array) $job->payload;
    }

    /**
     * @return array<string,mixed>
     */
    private function payloadSentFor(User $user): array
    {
        app(ClusterUserSyncDispatchService::class)->dispatchClientUserUpsert($user->fresh());

        $sent = $this->lastUserSyncPayload();
        $this->assertSame((string) $user->uuid, $sent['user_uuid']);

        return $sent;
    }

    /**
     * @param  array<string,mixed>  $extra
     */
    private function sendFromGymNode(ServerNode $gymNode, Gym $gym, User $owner, array $extra): TestResponse
    {
        $copyOnGymNode = $owner->replicate();
        $copyOnGymNode->uuid = $owner->uuid;
        $copyOnGymNode->setRelation('gym', $gym);

        $data = array_merge(
            app(ClusterUserDirectorySyncService::class)->buildDirectoryPayload($copyOnGymNode),
            $extra,
        );

        $path = '/api/internal/users/directory/upsert';
        $body = json_encode($data);
        $nonce = Str::random(32);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', implode('.', [
            'POST',
            $path,
            hash('sha256', $body),
            $timestamp,
            $nonce,
        ]), 'client-token');

        return $this->withHeaders([
            'X-Cluster-Node-Id' => (string) $gymNode->uuid,
            'X-Cluster-Timestamp' => $timestamp,
            'X-Cluster-Nonce' => $nonce,
            'X-Cluster-Signature' => $signature,
        ])->postJson($path, $data);
    }

    private function signInOnMainSite(string $email, string $password): TestResponse
    {
        return $this->from('https://gyms.software/gym/login')
            ->post('https://gyms.software/gym/login', [
                'email' => $email,
                'password' => $password,
            ]);
    }

    private function node(string $name, string $url, bool $isAdmin, string $token): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => $url,
            'region' => 'eu-west',
            'api_token_hash' => bcrypt($token),
            'api_token_encrypted' => encrypt($token),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => $isAdmin,
        ]);
    }
}
