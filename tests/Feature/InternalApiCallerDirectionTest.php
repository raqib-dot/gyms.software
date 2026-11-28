<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\ShopOrder;
use App\Models\ShopProduct;
use App\Models\User;
use App\Services\ClusterSyncJobService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * On the admin node, a client node's token only lets it make client → admin
 * calls. The admin → node endpoints (provision, purge, export, credential
 * checks...) must refuse it, or one node's secret reaches every gym.
 */
class InternalApiCallerDirectionTest extends TestCase
{
    use RefreshDatabase;

    private ServerNode $adminNode;

    private ServerNode $clientNode;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');

        $this->adminNode = $this->node('admin-01', true, 'admin-token');
        $this->clientNode = $this->node('client-eu-01', false, 'client-token');

        config()->set('cluster.node_id', (string) $this->adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $this->adminNode->uuid);
    }

    #[Test]
    public function a_client_node_cannot_purge_a_gym_on_the_admin_node(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => null]);
        User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->signedPost($this->clientNode, 'client-token', '/api/internal/tenants/purge-single-db', [
            'gym_uuid' => $gym->uuid,
        ])->assertForbidden();

        $this->assertDatabaseHas('gyms', ['id' => $gym->id, 'deleted_at' => null]);
        $this->assertSame(1, User::query()->where('gym_id', $gym->id)->count());
    }

    #[Test]
    public function a_client_node_cannot_drop_databases_on_the_admin_node(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => null]);

        $this->signedPost($this->clientNode, 'client-token', '/api/internal/tenants/purge-multi-db', [
            'gym_uuid' => $gym->uuid,
            'tenant_database' => 'gym_does_not_exist_anywhere',
        ])->assertForbidden();

        $this->assertDatabaseHas('gyms', ['id' => $gym->id]);
    }

    #[Test]
    public function a_client_node_cannot_provision_accounts_on_the_admin_node(): void
    {
        $gymUuid = (string) Str::uuid();
        $ownerUuid = (string) Str::uuid();

        $this->signedPost($this->clientNode, 'client-token', '/api/internal/tenants/provision', [
            'gym' => [
                'uuid' => $gymUuid,
                'name' => 'Takeover Gym',
                'slug' => 'takeover-gym',
            ],
            'owner' => [
                'uuid' => $ownerUuid,
                'name' => 'Not An Admin',
                'email' => 'takeover@example.test',
                'role' => 'software_admin',
                'password_hash' => bcrypt('attacker-password'),
            ],
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['uuid' => $ownerUuid]);
        $this->assertDatabaseMissing('gyms', ['uuid' => $gymUuid]);
    }

    #[Test]
    public function a_client_node_cannot_use_the_admin_node_to_check_passwords_or_export_gyms(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => null]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('right-password'),
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $this->signedPost($this->clientNode, 'client-token', '/api/internal/auth/verify-credentials', [
            'email' => $owner->email,
            'password' => 'right-password',
        ])->assertForbidden();

        $this->signedPost($this->clientNode, 'client-token', '/api/internal/tenants/export-single-db-package', [
            'gym_uuid' => $gym->uuid,
        ])->assertForbidden();

        $this->signedPost($this->clientNode, 'client-token', '/api/internal/gym-stats', [
            'gym_uuids' => [$gym->uuid],
        ])->assertForbidden();
    }

    #[Test]
    public function the_admin_node_can_still_call_its_own_admin_to_node_endpoints(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => null]);

        $this->signedPost($this->adminNode, 'admin-token', '/api/internal/gym-stats', [
            'gym_uuids' => [$gym->uuid],
        ])->assertOk()->assertJsonPath('success', true);
    }

    #[Test]
    public function a_client_node_can_still_make_client_to_admin_calls(): void
    {
        $gym = Gym::factory()->create([
            'server_node_id' => $this->clientNode->id,
            'subscription_status' => 'trial',
        ]);

        $this->signedPost($this->clientNode, 'client-token', '/api/internal/billing/sync', [
            'gym_uuid' => $gym->uuid,
            'subscription_status' => 'active',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertSame('active', $gym->fresh()->subscription_status);
    }

    #[Test]
    public function billing_sync_is_refused_for_a_gym_the_calling_node_does_not_host(): void
    {
        $otherNode = $this->node('client-eu-02', false, 'other-token');

        $hostedElsewhere = Gym::factory()->create([
            'server_node_id' => $otherNode->id,
            'subscription_status' => 'active',
            'stripe_subscription_id' => 'sub_real',
        ]);
        $onAdmin = Gym::factory()->create([
            'server_node_id' => null,
            'subscription_status' => 'active',
            'stripe_subscription_id' => 'sub_admin',
        ]);

        foreach ([$hostedElsewhere, $onAdmin] as $gym) {
            $this->signedPost($this->clientNode, 'client-token', '/api/internal/billing/sync', [
                'gym_uuid' => $gym->uuid,
                'stripe_subscription_id' => 'sub_attacker',
                'subscription_status' => 'canceled',
            ])->assertForbidden();
        }

        $this->assertSame('sub_real', $hostedElsewhere->fresh()->stripe_subscription_id);
        $this->assertSame('active', $hostedElsewhere->fresh()->subscription_status);
        $this->assertSame('sub_admin', $onAdmin->fresh()->stripe_subscription_id);
    }

    #[Test]
    public function a_client_node_cannot_add_or_change_users_of_a_gym_it_does_not_host(): void
    {
        $otherNode = $this->node('client-eu-02', false, 'other-token');
        $onAdmin = Gym::factory()->create(['server_node_id' => null]);
        $hostedElsewhere = Gym::factory()->create(['server_node_id' => $otherNode->id]);

        foreach ([$onAdmin, $hostedElsewhere] as $gym) {
            $owner = User::factory()->gymOwner()->create([
                'gym_id' => $gym->id,
                'email' => 'owner-'.$gym->id.'@example.test',
            ]);
            $newUuid = (string) Str::uuid();

            // A brand new owner with the attacker's email.
            $this->signedPost($this->clientNode, 'client-token', '/api/internal/users/directory/upsert', [
                'gym_uuid' => $gym->uuid,
                'user_uuid' => $newUuid,
                'name' => 'Takeover',
                'email' => 'attacker@example.test',
                'role' => User::ROLE_GYM_OWNER,
            ])->assertForbidden();

            // The real owner's email swapped for the attacker's.
            $this->signedPost($this->clientNode, 'client-token', '/api/internal/users/directory/upsert', [
                'gym_uuid' => $gym->uuid,
                'user_uuid' => $owner->uuid,
                'name' => 'Takeover',
                'email' => 'attacker@example.test',
                'role' => User::ROLE_GYM_OWNER,
            ])->assertForbidden();

            $this->signedPost($this->clientNode, 'client-token', '/api/internal/users/directory/delete', [
                'gym_uuid' => $gym->uuid,
                'user_uuid' => $owner->uuid,
            ])->assertForbidden();

            $this->assertDatabaseMissing('users', ['uuid' => $newUuid]);
            $fresh = User::withTrashed()->findOrFail($owner->id);
            $this->assertSame('owner-'.$gym->id.'@example.test', $fresh->email);
            $this->assertNull($fresh->deleted_at);
        }
    }

    #[Test]
    public function a_client_node_cannot_pull_another_gyms_user_or_an_admin_into_its_own_gym(): void
    {
        $ownGym = Gym::factory()->create(['server_node_id' => $this->clientNode->id]);
        $otherGym = Gym::factory()->create(['server_node_id' => null]);

        $otherOwner = User::factory()->gymOwner()->create([
            'gym_id' => $otherGym->id,
            'email' => 'other-owner@example.test',
        ]);
        $softwareAdmin = User::factory()->softwareAdmin()->create([
            'email' => 'platform-admin@example.test',
        ]);

        foreach ([$otherOwner, $softwareAdmin] as $victim) {
            $before = $victim->fresh()->only(['gym_id', 'email', 'role', 'is_active']);

            $this->signedPost($this->clientNode, 'client-token', '/api/internal/users/directory/upsert', [
                'gym_uuid' => $ownGym->uuid,
                'user_uuid' => $victim->uuid,
                'name' => 'Takeover',
                'email' => 'attacker@example.test',
                'role' => User::ROLE_GYM_OWNER,
            ])->assertForbidden();

            $this->signedPost($this->clientNode, 'client-token', '/api/internal/users/directory/delete', [
                'gym_uuid' => $ownGym->uuid,
                'user_uuid' => $victim->uuid,
            ])->assertForbidden();

            $fresh = User::withTrashed()->findOrFail($victim->id);
            $this->assertSame($before, $fresh->only(['gym_id', 'email', 'role', 'is_active']));
            $this->assertNull($fresh->deleted_at);
        }
    }

    #[Test]
    public function the_hosting_node_can_still_sync_its_own_gyms_users(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => $this->clientNode->id]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'member@example.test',
        ]);
        $newUuid = (string) Str::uuid();

        $this->signedPost($this->clientNode, 'client-token', '/api/internal/users/directory/upsert', [
            'gym_uuid' => $gym->uuid,
            'user_uuid' => $newUuid,
            'name' => 'New Coach',
            'email' => 'coach@example.test',
            'role' => User::ROLE_GYM_COACH,
        ])->assertOk()->assertJsonPath('success', true);

        $this->signedPost($this->clientNode, 'client-token', '/api/internal/users/directory/upsert', [
            'gym_uuid' => $gym->uuid,
            'user_uuid' => $member->uuid,
            'name' => 'Renamed Member',
            'email' => 'renamed@example.test',
            'role' => User::ROLE_MEMBER,
        ])->assertOk()->assertJsonPath('success', true);

        $this->signedPost($this->clientNode, 'client-token', '/api/internal/users/directory/delete', [
            'gym_uuid' => $gym->uuid,
            'user_uuid' => $newUuid,
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertSame('renamed@example.test', $member->fresh()->email);
        $this->assertNotNull(User::withTrashed()->where('uuid', $newUuid)->value('deleted_at'));
    }

    #[Test]
    public function a_client_node_cannot_sign_out_users_of_gyms_it_does_not_host(): void
    {
        $otherNode = $this->node('client-eu-02', false, 'other-token');
        $onAdmin = Gym::factory()->create(['server_node_id' => null]);
        $hostedElsewhere = Gym::factory()->create(['server_node_id' => $otherNode->id]);
        $sent = $this->recordLogoutFanOut();

        $victims = [
            User::factory()->softwareAdmin()->create(['remember_token' => 'still-signed-in']),
            User::factory()->gymOwner()->create(['gym_id' => $onAdmin->id, 'remember_token' => 'still-signed-in']),
            User::factory()->gymOwner()->create(['gym_id' => $hostedElsewhere->id, 'remember_token' => 'still-signed-in']),
        ];

        foreach ($victims as $victim) {
            $this->signedPost($this->clientNode, 'client-token', '/api/internal/auth/logout-sync', [
                'email' => $victim->email,
            ])->assertOk()->assertJsonPath('local_revoked', 0)->assertJsonPath('attempted', 0);

            $this->signedPost($this->clientNode, 'client-token', '/api/internal/auth/logout-sync', [
                'user_uuid' => $victim->uuid,
            ])->assertOk()->assertJsonPath('attempted', 0);

            $this->assertSame('still-signed-in', $victim->fresh()->remember_token);
        }

        $this->assertSame([], $sent->getArrayCopy());
    }

    #[Test]
    public function a_client_node_can_still_sign_out_a_user_of_a_gym_it_hosts(): void
    {
        $otherNode = $this->node('client-eu-02', false, 'other-token');
        $ownGym = Gym::factory()->create(['server_node_id' => $this->clientNode->id]);
        $sent = $this->recordLogoutFanOut();

        $ownUser = User::factory()->gymManager()->create([
            'gym_id' => $ownGym->id,
            'remember_token' => 'signed-in',
        ]);
        $softwareAdmin = User::factory()->softwareAdmin()->create(['remember_token' => 'still-signed-in']);

        // The victim's email rides along with a real user of the caller's gym,
        // and the caller names another node as the origin to stay in the fan-out.
        $this->signedPost($this->clientNode, 'client-token', '/api/internal/auth/logout-sync', [
            'user_uuid' => $ownUser->uuid,
            'email' => $softwareAdmin->email,
            'origin_node_id' => (string) $otherNode->uuid,
        ])->assertOk()->assertJsonPath('success', true)->assertJsonPath('attempted', 1);

        $this->assertNotSame('signed-in', $ownUser->fresh()->remember_token);
        $this->assertSame('still-signed-in', $softwareAdmin->fresh()->remember_token);

        $this->assertSame([[
            'node' => (string) $otherNode->uuid,
            'user_uuid' => (string) $ownUser->uuid,
            'email' => null,
        ]], $sent->getArrayCopy());
    }

    #[Test]
    public function a_client_node_cannot_read_or_place_hardware_orders_for_a_gym_it_does_not_host(): void
    {
        $otherNode = $this->node('client-eu-02', false, 'other-token');
        $onAdmin = Gym::factory()->create(['server_node_id' => null]);
        $hostedElsewhere = Gym::factory()->create(['server_node_id' => $otherNode->id]);
        $product = $this->hardwareProduct();

        foreach ([$onAdmin, $hostedElsewhere] as $gym) {
            $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
            $this->hardwareOrder($gym, $owner);

            $this->signedGet($this->clientNode, 'client-token', '/api/internal/shop/hardware/orders', [
                'gym_uuid' => $gym->uuid,
            ])->assertForbidden()->assertJsonMissingPath('orders');

            $this->signedPost($this->clientNode, 'client-token', '/api/internal/shop/hardware/orders', [
                'gym' => ['uuid' => $gym->uuid, 'name' => $gym->name],
                'owner' => ['uuid' => $owner->uuid, 'name' => $owner->name, 'email' => $owner->email],
                'items' => [['id' => $product->id, 'quantity' => 1]],
            ])->assertForbidden();

            $this->assertSame(1, ShopOrder::query()->where('gym_uuid', $gym->uuid)->count());
        }

        // A gym the admin has no record of cannot be shown to be the caller's.
        $unknownUuid = (string) Str::uuid();
        $this->signedPost($this->clientNode, 'client-token', '/api/internal/shop/hardware/orders', [
            'gym' => ['uuid' => $unknownUuid, 'name' => 'Nobody Gym'],
            'owner' => ['uuid' => (string) Str::uuid(), 'name' => 'Nobody', 'email' => 'nobody@example.test'],
            'items' => [['id' => $product->id, 'quantity' => 1]],
        ])->assertForbidden();

        $this->assertSame(0, ShopOrder::query()->where('gym_uuid', $unknownUuid)->count());
    }

    #[Test]
    public function the_hosting_node_can_still_read_and_place_its_own_gyms_hardware_orders(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => $this->clientNode->id]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id, 'email' => 'owner@example.test']);
        $softwareAdmin = User::factory()->softwareAdmin()->create(['email' => 'platform-admin@example.test']);
        $product = $this->hardwareProduct();
        $existing = $this->hardwareOrder($gym, $owner);

        $this->signedGet($this->clientNode, 'client-token', '/api/internal/shop/hardware/orders', [
            'gym_uuid' => $gym->uuid,
        ])->assertOk()->assertJsonPath('orders.0.order_number', $existing->order_number);

        $this->signedPost($this->clientNode, 'client-token', '/api/internal/shop/hardware/orders', [
            'gym' => ['uuid' => $gym->uuid, 'name' => $gym->name],
            'owner' => ['uuid' => $owner->uuid, 'name' => 'Sent Name', 'email' => 'sent@example.test'],
            'items' => [['id' => $product->id, 'quantity' => 2]],
        ])->assertOk()->assertJsonPath('order.owner_email', 'owner@example.test');

        // Naming someone outside the gym as the owner must not hand back their details.
        $this->signedPost($this->clientNode, 'client-token', '/api/internal/shop/hardware/orders', [
            'gym' => ['uuid' => $gym->uuid, 'name' => $gym->name],
            'owner' => ['uuid' => $softwareAdmin->uuid, 'name' => 'Sent Name', 'email' => 'sent@example.test'],
            'items' => [['id' => $product->id, 'quantity' => 1]],
        ])->assertOk()
            ->assertJsonPath('order.owner_email', 'sent@example.test')
            ->assertJsonPath('order.owner_user_id', null);

        $this->assertSame(3, ShopOrder::query()->where('gym_uuid', $gym->uuid)->count());
    }

    /**
     * Stands in for the calls the admin makes to client nodes, and records them.
     *
     * @return \ArrayObject<int, array{node: string, user_uuid: mixed, email: mixed}>
     */
    private function recordLogoutFanOut(): \ArrayObject
    {
        $sent = new \ArrayObject;

        $syncJobs = Mockery::mock(ClusterSyncJobService::class);
        $syncJobs->shouldReceive('dispatchToNodeOrQueue')->andReturnUsing(
            function (ServerNode $node, string $eventType, string $endpoint, array $payload) use ($sent): array {
                $sent[] = [
                    'node' => (string) $node->uuid,
                    'user_uuid' => $payload['user_uuid'] ?? null,
                    'email' => $payload['email'] ?? null,
                ];

                return ['success' => true, 'queued' => false];
            }
        );
        $this->app->instance(ClusterSyncJobService::class, $syncJobs);

        return $sent;
    }

    private function hardwareProduct(): ShopProduct
    {
        return ShopProduct::query()->create([
            'name' => 'Desk Scanner Pro',
            'price' => 129.99,
            'currency' => 'GBP',
            'sku' => 'SCAN-PRO',
            'is_active' => true,
            'display_order' => 1,
        ]);
    }

    private function hardwareOrder(Gym $gym, User $owner): ShopOrder
    {
        return ShopOrder::query()->create([
            'order_number' => 'HW-261003-'.str_pad((string) $gym->id, 6, '0', STR_PAD_LEFT),
            'gym_id' => $gym->id,
            'gym_uuid' => $gym->uuid,
            'gym_name' => $gym->name,
            'owner_user_id' => $owner->id,
            'owner_uuid' => $owner->uuid,
            'owner_name' => $owner->name,
            'owner_email' => $owner->email,
            'status' => 'processing',
            'currency' => 'GBP',
            'subtotal' => 129.99,
            'total' => 129.99,
            'admin_note' => 'Internal note.',
        ]);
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

    private function signedGet(ServerNode $caller, string $token, string $path, array $query): TestResponse
    {
        $nonce = Str::random(32);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', implode('.', [
            'GET',
            $path,
            hash('sha256', ''),
            $timestamp,
            $nonce,
        ]), $token);

        return $this->withHeaders([
            'Accept' => 'application/json',
            'X-Cluster-Node-Id' => (string) $caller->uuid,
            'X-Cluster-Timestamp' => $timestamp,
            'X-Cluster-Nonce' => $nonce,
            'X-Cluster-Signature' => $signature,
        ])->get($path.'?'.http_build_query($query));
    }
}
