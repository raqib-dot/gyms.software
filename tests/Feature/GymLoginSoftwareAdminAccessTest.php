<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class GymLoginSoftwareAdminAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
            'app.soft_maintenance_mode' => false,
        ]);

        $adminNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin Node',
            'url' => 'https://gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);
    }

    protected function tearDown(): void
    {
        Auth::forgetGuards();

        parent::tearDown();
    }

    public function test_software_admin_session_can_open_master_host_gym_login_page(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $response = $this->actingAs($admin, 'admin')
            ->get('https://gyms.software/gym/login');

        $response->assertOk();
        $response->assertSee('Email address');
        $response->assertSee('name="email"', false);
        $response->assertSee(route('gym.login.store', absolute: false), false);
    }

    public function test_software_admin_web_guard_session_can_open_master_host_gym_login_page(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $response = $this->actingAs($admin, 'web')
            ->get('https://gyms.software/gym/login');

        $response->assertOk();
        $response->assertSee('Email address');
        $response->assertSee('name="email"', false);
        $response->assertSee(route('gym.login.store', absolute: false), false);
    }

    public function test_software_admin_session_can_open_tenant_gym_login_page(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
            'settings' => [
                'website' => [
                    'status' => 'draft',
                ],
            ],
        ]);

        $response = $this->actingAs($admin, 'admin')
            ->get('https://flexfitness.gyms.software/gym/login');

        $response->assertOk();
        $response->assertSee('Email address');
        $response->assertSee('Flex Fitness');
        $response->assertSee('Staff Portal');
    }
}
