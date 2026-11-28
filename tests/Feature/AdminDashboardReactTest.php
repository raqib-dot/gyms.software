<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AdminDashboardReactTest extends TestCase
{
    use RefreshDatabase;

    public function test_software_admin_dashboard_bootstraps_react_payload(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $response = $this->actingAs($admin)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('id="admin-dashboard-root"', false);
        $response->assertSee('id="admin-dashboard-props"', false);
        $response->assertSee('data-admin-dashboard-entry="resources/js/admin-dashboard/index.jsx"', false);
        $response->assertSee('api\/super-admin\/dashboard', false);
        $response->assertSee('api\/super-admin\/search', false);
        $response->assertSee('api\/super-admin\/notifications', false);
        $response->assertSee('gym-software-theme');
    }

    public function test_super_admin_dashboard_alias_mounts_same_react_app(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $response = $this->actingAs($admin)->get('/super-admin/dashboard');

        $response->assertOk();
        $response->assertSee('id="admin-dashboard-root"', false);
        $response->assertSee('api\/super-admin\/dashboard', false);
    }

    public function test_super_admin_dashboard_api_uses_web_session_stack(): void
    {
        $route = Route::getRoutes()->match(Request::create('/api/super-admin/dashboard', 'GET'));
        $middleware = array_values($route->gatherMiddleware());

        // The dashboard API must inherit the full web session stack rather than
        // the api group, otherwise EncryptCookies/StartSession ordering relative
        // to the api group caused session cookies to be silently regenerated in
        // production (resulting in a 401 even for a freshly logged-in admin).
        $this->assertContains('web', $middleware, 'Super-admin dashboard API routes must use the web middleware group.');
        $this->assertContains('auth', $middleware, 'Super-admin dashboard API routes must include auth middleware.');
        $this->assertNotContains('api', $middleware, 'Super-admin dashboard API routes must NOT mount under the api middleware group.');
        $this->assertContains('cluster.role:admin', $middleware, 'Super-admin dashboard API must be admin-cluster scoped.');
    }

    public function test_super_admin_dashboard_api_accepts_admin_guard_sessions(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $this->actingAs($admin, 'admin')
            ->getJson('/api/super-admin/dashboard')
            ->assertOk();
    }

    public function test_super_admin_dashboard_api_is_not_cacheable_by_cdn(): void
    {
        $response = $this->getJson('/api/super-admin/dashboard')
            ->assertUnauthorized()
            ->assertHeader('CDN-Cache-Control', 'no-store')
            ->assertHeader('Cloudflare-CDN-Cache-Control', 'no-store');

        $cacheControl = (string) $response->headers->get('Cache-Control');

        foreach (['no-store', 'no-cache', 'must-revalidate', 'private', 'max-age=0'] as $directive) {
            $this->assertStringContainsString($directive, $cacheControl);
        }
    }
}
