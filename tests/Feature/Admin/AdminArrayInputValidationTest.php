<?php

namespace Tests\Feature\Admin;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\ShopProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * An array sent where one id or one URL belongs must come back as a
 * validation error. 'exists' and 'starts_with' throw on arrays, so each of
 * these used to answer 500.
 */
class AdminArrayInputValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
    }

    public function test_security_settings_reject_a_webhook_url_sent_as_an_array(): void
    {
        $response = $this->actingAs($this->softwareAdmin())
            ->putJson(route('admin.settings.security.update'), $this->securityPayload([
                'alerts_webhook_url' => ['https://hooks.example.test/a'],
            ]));

        $response->assertStatus(422)->assertJsonValidationErrors('alerts_webhook_url');
    }

    public function test_security_settings_still_accept_an_https_webhook_url(): void
    {
        $this->actingAs($this->softwareAdmin())
            ->putJson(route('admin.settings.security.update'), $this->securityPayload([
                'alerts_webhook_url' => 'https://hooks.example.test/a',
            ]))
            ->assertOk();

        $this->actingAs($this->softwareAdmin())
            ->putJson(route('admin.settings.security.update'), $this->securityPayload([
                'alerts_webhook_url' => 'http://hooks.example.test/a',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('alerts_webhook_url');
    }

    public function test_users_bulk_action_rejects_a_gym_id_sent_as_an_array(): void
    {
        $admin = $this->softwareAdmin();
        $gym = Gym::factory()->create();
        $target = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($admin)
            ->postJson('/api/super-admin/users/bulk-action', [
                'action' => 'change_role',
                'ids' => [$target->id],
                'role' => User::ROLE_GYM_MANAGER,
                'gym_id' => [[$gym->id]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('gym_id');

        $this->assertSame(User::ROLE_GYM_OWNER, $target->fresh()->role);
    }

    public function test_creating_and_editing_a_user_reject_a_gym_id_sent_as_an_array(): void
    {
        $admin = $this->softwareAdmin();
        $gym = Gym::factory()->create();
        $target = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $payload = [
            'name' => 'Paul Roberts',
            'email' => 'paul.roberts@example.test',
            'role' => User::ROLE_GYM_OWNER,
            'gym_id' => [[$gym->id]],
            'password' => 'a-long-password-1',
        ];

        $this->actingAs($admin)
            ->postJson('/api/super-admin/users', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('gym_id');

        $this->actingAs($admin)
            ->putJson("/api/super-admin/users/{$target->id}", $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('gym_id');

        $this->actingAs($admin)
            ->put(route('admin.users.update', $target), $payload)
            ->assertSessionHasErrors('gym_id');

        $this->assertDatabaseMissing('users', ['email' => 'paul.roberts@example.test']);
    }

    public function test_hardware_products_reject_a_category_sent_as_an_array(): void
    {
        $admin = $this->softwareAdmin();
        $product = ShopProduct::create([
            'name' => 'Desk Scanner Pro',
            'price' => 129.99,
            'currency' => 'GBP',
            'sku' => 'SCAN-PRO',
            'is_active' => true,
        ]);

        $payload = [
            'name' => 'Wall Reader',
            'shop_category_id' => [[1]],
            'price' => '49.00',
            'currency' => 'GBP',
        ];

        $this->actingAs($admin)
            ->post(route('admin.shop.hardware.products.store'), $payload)
            ->assertSessionHasErrors('shop_category_id');

        $this->actingAs($admin)
            ->put(route('admin.shop.hardware.products.update', $product), $payload)
            ->assertSessionHasErrors('shop_category_id');

        $this->assertDatabaseMissing('shop_products', ['name' => 'Wall Reader']);
    }

    public function test_assigning_a_gym_to_a_server_rejects_ids_sent_as_arrays(): void
    {
        $admin = $this->softwareAdmin();
        $gym = Gym::factory()->create();
        $otherGym = Gym::factory()->create();

        // A nested array made the 'exists' rule itself throw.
        $this->actingAs($admin)
            ->post(route('admin.servers.assign-tenant'), ['gym_id' => [[$gym->id]]])
            ->assertSessionHasErrors('gym_id');

        // A flat list of real ids passed 'exists' and reached Gym::findOrFail() as an array.
        $this->actingAs($admin)
            ->post(route('admin.servers.assign-tenant'), ['gym_id' => [$gym->id, $otherGym->id]])
            ->assertSessionHasErrors('gym_id');

        $this->actingAs($admin)
            ->post(route('admin.servers.assign-tenant'), ['gym_id' => $gym->id, 'server_node_id' => [[1]]])
            ->assertSessionHasErrors('server_node_id');
    }

    public function test_assigning_a_gym_to_a_server_still_accepts_one_gym_id(): void
    {
        $admin = $this->softwareAdmin();
        $node = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Client Node',
            'url' => 'https://node.example.test',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
        $gym = Gym::factory()->create(['server_node_id' => $node->id]);

        // The id arrives from the form as a string. It passes validation and
        // stops at the "already assigned" check, before anything is provisioned.
        $this->actingAs($admin)
            ->post(route('admin.servers.assign-tenant'), ['gym_id' => (string) $gym->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('error');
    }

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function securityPayload(array $overrides = []): array
    {
        return array_merge([
            'two_factor_enforce' => false,
            'recovery_codes_enabled' => true,
            'webauthn_enabled' => true,
            'single_session' => false,
            'idle_timeout_minutes' => 120,
            'login_throttle_enabled' => true,
            'login_max_attempts' => 5,
            'login_lockout_minutes' => 1,
            'password_min_length' => 12,
            'password_require_uppercase' => true,
            'password_require_lowercase' => true,
            'password_require_numbers' => true,
            'password_require_symbols' => false,
            'password_uncompromised' => false,
            'password_force_reset_first_login' => false,
            'api_rate_limit_enabled' => true,
            'api_rate_limit_per_minute' => 120,
            'audit_retention_days' => 365,
            'alerts_email' => 'security@example.test',
            'alerts_notify_suspicious_login' => false,
            'alerts_notify_role_changes' => false,
            'alerts_webhook_url' => '',
            'ip_allowlist' => '',
        ], $overrides);
    }
}
