<?php

namespace Tests\Feature;

use App\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthSurfaceSessionRedirectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
    }

    public function test_guest_tenant_owner_surface_request_redirects_to_gym_login(): void
    {
        config(['cluster.node_role' => 'client']);

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $response = $this->get($this->tenantUrl($gym, '/settings'));

        $response->assertRedirect($this->tenantUrl($gym, '/gym/login'));
    }

    public function test_guest_admin_dashboard_request_redirects_to_admin_login(): void
    {
        config(['cluster.node_role' => 'admin']);

        $response = $this->get('https://gyms.software/dashboard');

        $response->assertRedirect(route('admin.login'));
    }

    public function test_expired_owner_logout_request_redirects_to_gym_login_instead_of_page_expired(): void
    {
        config(['cluster.node_role' => 'client']);

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $response = $this->withMiddleware()
            ->from($this->tenantUrl($gym, '/settings'))
            ->post($this->tenantUrl($gym, '/logout'), [
                '_token' => 'stale-token',
            ]);

        $response->assertRedirect($this->tenantUrl($gym, '/gym/login'));
    }

    public function test_expired_admin_logout_request_redirects_to_admin_login_instead_of_page_expired(): void
    {
        config(['cluster.node_role' => 'admin']);

        $response = $this->withMiddleware()
            ->from('https://gyms.software/dashboard')
            ->post('https://gyms.software/logout', [
                '_token' => 'stale-token',
            ]);

        $response->assertRedirect(route('admin.login'));
    }

    private function tenantUrl(Gym $gym, string $path): string
    {
        return 'https://' . $gym->subdomain . '.gyms.software' . $path;
    }
}
