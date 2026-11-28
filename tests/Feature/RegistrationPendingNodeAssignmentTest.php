<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RegistrationPendingNodeAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_self_signup_sets_pending_node_without_immediate_server_assignment(): void
    {
        config()->set('cluster.node_role', 'admin');

        ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Not Default',
            'url' => 'https://not-default.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token-a'),
            'api_token_encrypted' => encrypt('token-a'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $defaultNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Default Node',
            'url' => 'https://default-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token-b'),
            'api_token_encrypted' => encrypt('token-b'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $response = $this->withSession([
            'registration_wizard.verified_email' => 'owner@example.test',
            'registration_wizard.verified_at' => now()->toIso8601String(),
            'registration_wizard.transactional_consent' => true,
        ])->post(route('register.details'), [
            'gym_name' => 'Pending Node Gym',
            'first_name' => 'Owner',
            'last_name' => 'One',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response->assertRedirect(route('register.packages.show'));

        $gym = Gym::query()->where('name', 'Pending Node Gym')->firstOrFail();
        $this->assertNull($gym->server_node_id);
        $this->assertSame($defaultNode->id, (int) $gym->pending_server_node_id);
    }

    public function test_self_signup_preserves_requested_package_into_package_selection(): void
    {
        config()->set('cluster.node_role', 'admin');

        $package = GymPackage::query()->create([
            'code' => 'growth',
            'name' => 'Growth',
            'description' => 'Growth package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 279.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $response = $this->withSession([
            'registration_wizard.verified_email' => 'owner-package@example.test',
            'registration_wizard.verified_at' => now()->toIso8601String(),
            'registration_wizard.transactional_consent' => true,
            'registration_wizard.package_id' => (string) $package->id,
        ])->post(route('register.details'), [
            'gym_name' => 'Requested Package Gym',
            'first_name' => 'Owner',
            'last_name' => 'Package',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);

        $response->assertRedirect(route('register.packages.show', ['package' => $package->id]));
    }

    public function test_signup_entry_stores_requested_package_for_later_package_selection(): void
    {
        config()->set('cluster.node_role', 'admin');

        $package = GymPackage::query()->create([
            'code' => 'starter',
            'name' => 'Starter',
            'description' => 'Starter package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 149.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $response = $this->get(route('register', ['package' => $package->id]));

        $response->assertOk();
        $response->assertSessionHas('registration_wizard.package_id', (string) $package->id);
    }
}
