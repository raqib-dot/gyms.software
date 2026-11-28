<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Models\ShopOrder;
use App\Models\TenantMigration;
use App\Models\User;
use App\Services\GymDataPurgeService;
use App\Services\TenantMigrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Some rows with a gym_id belong to the platform, not the gym: the launch record of
 * the gym's own server and its hardware orders. Deleting the gym must leave them.
 */
class GymDataPurgeKeepsPlatformRecordsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');
        Storage::fake('local');
    }

    private function makeNode(): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Gym Node 1',
            'url' => 'https://gym-node-1.example.test',
            'api_token_hash' => 'hash',
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
    }

    private function makeLaunch(Gym $gym, ServerNode $node): ServerNodeLaunch
    {
        return ServerNodeLaunch::query()->create([
            'status' => ServerNodeLaunch::STATUS_SUCCEEDED,
            'server_node_id' => $node->id,
            'gym_id' => $gym->id,
            'request_payload' => ['name' => 'Gym Node 1', 'node_subdomain' => 'gym-node-1'],
            'vultr_account_id' => 'uk-main',
            'vultr_instance_id' => 'inst-1',
            'vultr_instance_ip' => '203.0.113.10',
            'nodepanel_server_id' => 'srv_1',
            'nodepanel_site_id' => 'site_1',
        ]);
    }

    private function makeOrder(Gym $gym, ?User $owner = null): ShopOrder
    {
        $order = ShopOrder::query()->create([
            'order_number' => 'HW-261003-000001',
            'gym_id' => $gym->id,
            'gym_uuid' => $gym->uuid,
            'gym_name' => $gym->name,
            'owner_user_id' => $owner?->id,
            'owner_name' => $owner?->name ?? 'Sach Owner',
            'owner_email' => $owner?->email ?? 'owner@sachgym.test',
            'status' => ShopOrder::STATUS_PENDING,
            'currency' => 'GBP',
            'subtotal' => 259.98,
            'total' => 259.98,
        ]);
        $order->items()->create([
            'product_name' => 'Desk Scanner Pro',
            'sku' => 'SCAN-PRO',
            'currency' => 'GBP',
            'unit_price' => 129.99,
            'quantity' => 2,
            'line_total' => 259.98,
        ]);

        return $order;
    }

    public function test_deleting_a_gym_keeps_the_launch_record_of_its_own_node(): void
    {
        $gym = Gym::factory()->create();
        $node = $this->makeNode();
        $launch = $this->makeLaunch($gym, $node);

        $result = app(GymDataPurgeService::class)->purgeSingleDbGym($gym);

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));
        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);
        $this->assertDatabaseHas('server_node_launches', [
            'id' => $launch->id,
            'gym_id' => null,
            'server_node_id' => $node->id,
            'vultr_account_id' => 'uk-main',
            'vultr_instance_id' => 'inst-1',
            'nodepanel_server_id' => 'srv_1',
            'nodepanel_site_id' => 'site_1',
        ]);
    }

    public function test_deleting_a_gym_keeps_its_hardware_orders(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => 'owner']);
        $order = $this->makeOrder($gym, $owner);

        $result = app(GymDataPurgeService::class)->purgeSingleDbGym($gym);

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));
        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);
        $this->assertDatabaseMissing('users', ['id' => $owner->id]);
        $this->assertDatabaseHas('shop_orders', [
            'id' => $order->id,
            'gym_id' => null,
            'owner_user_id' => null,
            'gym_uuid' => $gym->uuid,
            'gym_name' => $gym->name,
            'status' => ShopOrder::STATUS_PENDING,
        ]);
        $this->assertDatabaseHas('shop_order_items', ['shop_order_id' => $order->id]);
    }

    /**
     * A client node never creates these rows. Any it has came over with a move, and the
     * admin node holds the originals, so they go with the gym.
     */
    public function test_a_client_node_still_removes_its_copies_with_the_gym(): void
    {
        config()->set('cluster.node_role', 'client');

        $gym = Gym::factory()->create();
        $launch = $this->makeLaunch($gym, $this->makeNode());
        $order = $this->makeOrder($gym);

        $result = app(GymDataPurgeService::class)->purgeSingleDbGym($gym);

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));
        $this->assertDatabaseMissing('server_node_launches', ['id' => $launch->id]);
        $this->assertDatabaseMissing('shop_orders', ['id' => $order->id]);
    }

    /**
     * The gym moved to its own node and the admin node clears its old copy of the gym's
     * data. The gym row stays here, and so do the launch record and the orders.
     */
    public function test_clearing_the_admin_copy_after_a_move_keeps_the_launch_record_and_orders(): void
    {
        $node = $this->makeNode();
        $gym = Gym::factory()->create(['server_node_id' => $node->id]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $launch = $this->makeLaunch($gym, $node);
        $order = $this->makeOrder($gym);

        $migration = TenantMigration::query()->create([
            'gym_id' => $gym->id,
            'from_node_id' => null,
            'to_node_id' => $node->id,
            'status' => 'completed',
            'metadata' => ['flow_version' => 2, 'cutover_applied' => true],
            'migration_log' => [],
        ]);

        $result = app(TenantMigrationService::class)->purgeAdminLocalSourceCopy($migration, $gym);

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));
        $this->assertDatabaseMissing('users', ['id' => $member->id]);
        $this->assertDatabaseHas('server_node_launches', [
            'id' => $launch->id,
            'gym_id' => $gym->id,
            'vultr_instance_id' => 'inst-1',
        ]);
        $this->assertDatabaseHas('shop_orders', ['id' => $order->id, 'gym_id' => $gym->id]);
        $this->assertDatabaseHas('shop_order_items', ['shop_order_id' => $order->id]);
    }
}
