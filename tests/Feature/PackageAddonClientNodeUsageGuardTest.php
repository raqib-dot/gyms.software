<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use App\Models\GymPackageAddon;
use App\Models\PackageAddon;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A gym's add-on rows live on the node that hosts the gym. The admin node has
 * to ask each client node before it deletes an add-on or changes its key.
 */
class PackageAddonClientNodeUsageGuardTest extends TestCase
{
    use RefreshDatabase;

    private const USAGE_URL = 'https://client-node.example.test/api/internal/billing/package-addons/usage*';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');

        $adminNode = $this->node('Admin Node', 'https://gyms.software', true);
        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);
    }

    public function test_addon_active_for_gyms_on_a_client_node_cannot_be_deleted(): void
    {
        $addon = $this->customAddon();
        $this->node('London Node', 'https://client-node.example.test');

        Http::fake([
            self::USAGE_URL => Http::response([
                'success' => true,
                'usage' => ['towel_service' => ['gyms' => 3, 'active_gyms' => 3]],
            ]),
        ]);

        $response = $this->actingAs($this->softwareAdmin())
            ->deleteJson(route('admin.addons.destroy', $addon->id))
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertStringContainsString('3 gyms are still paying for Towel Service', (string) $response->json('message'));
        $this->assertDatabaseHas('package_addons', ['key' => 'towel_service']);
    }

    public function test_addon_is_not_deleted_while_a_client_node_cannot_be_checked(): void
    {
        $addon = $this->customAddon();
        $this->node('London Node', 'https://client-node.example.test');

        Http::fake([self::USAGE_URL => Http::response(['success' => false], 500)]);

        $response = $this->actingAs($this->softwareAdmin())
            ->deleteJson(route('admin.addons.destroy', $addon->id))
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertStringContainsString('London Node', (string) $response->json('message'));
        $this->assertDatabaseHas('package_addons', ['key' => 'towel_service']);
    }

    public function test_addon_no_client_node_gym_has_can_be_deleted(): void
    {
        $addon = $this->customAddon();
        $this->node('London Node', 'https://client-node.example.test');

        Http::fake([
            self::USAGE_URL => Http::response([
                'success' => true,
                'usage' => ['pos' => ['gyms' => 2, 'active_gyms' => 2]],
            ]),
        ]);

        $this->actingAs($this->softwareAdmin())
            ->deleteJson(route('admin.addons.destroy', $addon->id))
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('package_addons', ['key' => 'towel_service']);
    }

    public function test_addon_key_cannot_change_once_a_gym_on_a_client_node_has_it(): void
    {
        $addon = $this->customAddon();
        $this->node('London Node', 'https://client-node.example.test');

        // A switched-off row still ties the key, as it does on this node.
        Http::fake([
            self::USAGE_URL => Http::response([
                'success' => true,
                'usage' => ['towel_service' => ['gyms' => 1, 'active_gyms' => 0]],
            ]),
        ]);

        $this->actingAs($this->softwareAdmin())->putJson(route('admin.addons.update-addon', $addon->id), [
            'key' => 'towels',
            'label' => 'Towels',
            'unit_amount_pence' => 500,
        ])->assertStatus(422)->assertJsonValidationErrors('key');

        $this->assertDatabaseHas('package_addons', ['id' => $addon->id, 'key' => 'towel_service', 'label' => 'Towel Service']);
    }

    public function test_addon_key_does_not_change_while_a_client_node_cannot_be_checked(): void
    {
        $addon = $this->customAddon();
        $this->node('London Node', 'https://client-node.example.test');

        Http::fake([self::USAGE_URL => Http::response('Not found', 404)]);

        $this->actingAs($this->softwareAdmin())->putJson(route('admin.addons.update-addon', $addon->id), [
            'key' => 'towels',
            'label' => 'Towels',
            'unit_amount_pence' => 500,
        ])->assertStatus(422)->assertJsonValidationErrors('key');

        $this->assertDatabaseHas('package_addons', ['id' => $addon->id, 'key' => 'towel_service']);

        // Keeping the key needs no check, so the rest of the form still saves.
        $this->actingAs($this->softwareAdmin())->putJson(route('admin.addons.update-addon', $addon->id), [
            'key' => 'towel_service',
            'label' => 'Towels',
            'unit_amount_pence' => 500,
        ])->assertOk();

        $this->assertDatabaseHas('package_addons', ['id' => $addon->id, 'key' => 'towel_service', 'label' => 'Towels']);
    }

    public function test_client_node_reports_how_many_gyms_have_each_addon(): void
    {
        config()->set('cluster.node_role', 'client');

        $this->addonRow(Gym::factory()->create(), 'towel_service', 'active', 1);
        $this->addonRow(Gym::factory()->create(), 'towel_service', 'active', 2);
        $this->addonRow(Gym::factory()->create(), 'towel_service', 'inactive', 0);
        $this->addonRow(Gym::factory()->create(), 'sauna', 'inactive', 0);

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/billing/package-addons/usage')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'usage' => [
                    'towel_service' => ['gyms' => 3, 'active_gyms' => 2],
                    'sauna' => ['gyms' => 1, 'active_gyms' => 0],
                ],
            ]);
    }

    private function customAddon(): PackageAddon
    {
        return PackageAddon::query()->create([
            'key' => 'towel_service',
            'label' => 'Towel Service',
            'unit_amount_pence' => 500,
            'is_system' => false,
            'is_active' => true,
        ]);
    }

    private function node(string $name, string $url, bool $isAdmin = false): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => $url,
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('node-token'),
            'api_token_encrypted' => encrypt('node-token'),
            'is_admin_node' => $isAdmin,
            'status' => 'active',
            'health_status' => 'healthy',
            'retry_attempts' => 0,
        ]);
    }

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    private function addonRow(Gym $gym, string $key, string $status, int $quantity): void
    {
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => $key,
            'status' => $status,
            'quantity' => $quantity,
            'unit_amount_pence' => 500,
            'currency' => 'GBP',
            'stripe_price_id' => "price_{$key}",
            'stripe_subscription_item_id' => "si_{$key}_{$gym->id}",
        ]);
    }
}
