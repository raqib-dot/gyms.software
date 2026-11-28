<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthLoginSurfaceSeparationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.soft_maintenance_mode', false);
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');
        config()->set('app.url', 'https://gyms.software');
        config()->set('cluster.admin_url', 'https://gyms.software');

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

    public function test_software_admin_can_login_via_admin_login_surface(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'password' => bcrypt('password'),
        ]);

        $response = $this->post('https://gyms.software/admin/login', [
            'email' => $admin->email,
            'password' => 'password',
        ]);

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($admin, 'admin');
    }

    public function test_admin_login_surface_ignores_stale_cluster_redirect_context(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'password' => bcrypt('password'),
        ]);

        $response = $this->withSession([
            'cluster_redirect_url' => 'https://europe-1.gyms.software',
        ])->post('https://gyms.software/admin/login', [
            'email' => $admin->email,
            'password' => 'password',
        ]);

        $response->assertRedirect('/dashboard');
        $response->assertSessionMissing('cluster_redirect_url');
        $this->assertAuthenticatedAs($admin, 'admin');
        $this->assertStringNotContainsString('/auth/cluster/issue-token', (string) $response->headers->get('Location'));
    }

    public function test_gym_owner_cannot_login_via_admin_login_surface(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        $response = $this->post('https://gyms.software/admin/login', [
            'email' => $owner->email,
            'password' => 'password',
        ]);

        $response->assertRedirect(route('gym.login'));
        $response->assertSessionHas('auth_notice', 'This account cannot sign in from this page.');
        $this->assertGuest();
    }

    public function test_software_admin_cannot_use_gym_login_surface_without_cluster_context(): void
    {
        Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'is_active' => true,
        ]);

        $admin = User::factory()->softwareAdmin()->create([
            'password' => bcrypt('password'),
        ]);

        $response = $this->post('http://flexfitness.gyms.software/gym/login', [
            'email' => $admin->email,
            'password' => 'password',
        ]);

        $response->assertRedirect('http://flexfitness.gyms.software/admin/login');
        $response->assertSessionHas('auth_notice', 'This account cannot sign in from this page.');
        $this->assertGuest();
    }

    public function test_unauthenticated_admin_routes_redirect_to_admin_login_surface(): void
    {
        $response = $this->get('https://gyms.software/admin/gyms');

        $response->assertRedirect(route('admin.login'));
    }

    public function test_admin_login_page_does_not_render_admin_explainer_copy(): void
    {
        $response = $this->get('https://gyms.software/admin/login');

        $response->assertOk();
        $response->assertSee('Email address');
        $response->assertSee('Password');
        $response->assertDontSee('Admin Control Access');
        $response->assertDontSee('Sign in as a software admin');
        $response->assertDontSee('Go to standard login');
    }
}
