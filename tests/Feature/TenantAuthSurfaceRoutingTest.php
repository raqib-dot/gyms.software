<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TenantAuthSurfaceRoutingTest extends TestCase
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

    public function test_master_host_admin_login_page_renders(): void
    {
        config(['cluster.node_role' => 'admin']);

        $response = $this->get('https://gyms.software/admin/login');

        $response->assertOk();
        $response->assertSee('Email address');
    }

    public function test_master_host_gym_login_page_renders(): void
    {
        config(['cluster.node_role' => 'admin']);

        $response = $this->get('https://gyms.software/gym/login');

        $response->assertOk();
        $response->assertSee('Email address');
    }

    public function test_master_host_root_login_returns_not_found(): void
    {
        config(['cluster.node_role' => 'admin']);

        $response = $this->get('https://gyms.software/login');

        $response->assertNotFound();
    }

    public function test_tenant_host_admin_login_returns_not_found(): void
    {
        config(['cluster.node_role' => 'client']);

        Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $response = $this->get('http://flexfitness.gyms.software/admin/login');

        $response->assertNotFound();
    }

    public function test_tenant_host_gym_login_page_renders(): void
    {
        config(['cluster.node_role' => 'client']);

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

        $response = $this->get('http://flexfitness.gyms.software/gym/login');

        $response->assertOk();
        $response->assertSee('Email address');
        $response->assertSee('Flex Fitness');
        $response->assertSee('Staff Portal');
        $response->assertSee('Welcome back, team. Sign in to manage members, classes, and daily gym operations.');
        $response->assertSee('Looking for the member portal?');
        $response->assertSee('Member portal');
        $response->assertSee('Staff access for your gym.');
        $response->assertSee('action="/gym/login"', false);
        $response->assertSee('Forgot password?');
        $response->assertDontSee('Use the credentials assigned to this portal. Access stays on the gym hostname, even during onboarding.');
        $response->assertDontSee('Portal access is already live while the public website is still being prepared for this gym.');
        $response->assertDontSee('Run the day-to-day gym dashboard from your tenant host.');
        $response->assertDontSee('Continue onboarding, manage operations, and keep member access live.');
        $response->assertDontSee('If you need help accessing this portal, contact your administrator before retrying.');
    }

    public function test_tenant_host_member_login_page_renders(): void
    {
        config(['cluster.node_role' => 'client']);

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

        $response = $this->get('http://flexfitness.gyms.software/member/login');

        $response->assertOk();
        $response->assertSee('Email address');
        $response->assertSee('Flex Fitness');
        $response->assertSee('Member Portal');
        $response->assertSee('Sign in to view visits, QR access, billing history, bookings, and renewal details in one place.');
        $response->assertSee('Not a member?');
        $response->assertSee('Sign up now');
        $response->assertSee('href="/memberships"', false);
        $response->assertSee('Looking for the staff portal?');
        $response->assertSee('Staff portal');
        $response->assertSee('Member access for your gym account.');
        $response->assertDontSee('Use the credentials assigned to this portal. Access stays on the gym hostname, even during onboarding.');
        $response->assertDontSee('If you need help accessing this portal, contact your administrator before retrying.');
        $response->assertDontSee('Sign in to your command center');
    }

    public function test_tenant_host_root_login_returns_not_found(): void
    {
        config(['cluster.node_role' => 'client']);

        Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $response = $this->get('http://flexfitness.gyms.software/login');

        $response->assertNotFound();
    }

    public function test_tenant_platform_auth_path_redirects_to_custom_domain_when_present(): void
    {
        config(['cluster.node_role' => 'client']);

        Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => 'members.flexfitness.com',
            'custom_domain_live_host' => 'members.flexfitness.com',
            'is_active' => true,
        ]);

        $response = $this->get('https://flexfitness.gyms.software/gym/login');

        $response->assertRedirect('https://members.flexfitness.com/gym/login');
    }

    public function test_guest_request_to_gym_dashboard_redirects_to_gym_login(): void
    {
        config(['cluster.node_role' => 'client']);

        Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $response = $this->get('http://flexfitness.gyms.software/gym/dashboard');

        $response->assertRedirect('http://flexfitness.gyms.software/gym/login');
    }

    public function test_guest_request_to_member_dashboard_redirects_to_member_login(): void
    {
        config(['cluster.node_role' => 'client']);

        Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $response = $this->get('http://flexfitness.gyms.software/member/dashboard');

        $response->assertRedirect('http://flexfitness.gyms.software/member/login');
    }

    public function test_gym_owner_login_lands_on_gym_dashboard(): void
    {
        config(['cluster.node_role' => 'client']);

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        $response = $this->post('http://flexfitness.gyms.software/gym/login', [
            'email' => $owner->email,
            'password' => 'password',
        ]);

        $response->assertRedirect('/gym/dashboard');
        $this->assertAuthenticatedAs($owner);
    }

    public function test_authenticated_owner_visiting_gym_login_redirects_to_gym_dashboard(): void
    {
        config(['cluster.node_role' => 'client']);

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($owner)->get('http://flexfitness.gyms.software/gym/login');

        $response->assertRedirect('/gym/dashboard');
    }

    public function test_authenticated_owner_can_open_member_login_surface_without_redirecting_to_owner_dashboard(): void
    {
        config(['cluster.node_role' => 'client']);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($owner)->get('http://flexfitness.gyms.software/member/login');

        $response->assertOk();
        $response->assertSee('Member Portal');
        $response->assertSee('Flex Fitness');
        $response->assertDontSee('Sign out to access the member portal.');
        $response->assertDontSee('You already have an active session on another portal. Sign out first to continue here.');
        $response->assertDontSee('Track live gym activity and occupancy.');
    }

    public function test_member_login_lands_on_member_dashboard(): void
    {
        config(['cluster.node_role' => 'client']);

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        $response = $this->post('http://flexfitness.gyms.software/member/login', [
            'email' => $member->email,
            'password' => 'password',
        ]);

        $response->assertRedirect('/member/dashboard');
        $this->assertAuthenticatedAs($member, 'member');
    }

    public function test_tenant_platform_member_bookings_path_redirects_to_custom_domain_when_present(): void
    {
        config(['cluster.node_role' => 'client']);

        Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => 'members.flexfitness.com',
            'custom_domain_live_host' => 'members.flexfitness.com',
            'is_active' => true,
        ]);

        $response = $this->get('https://flexfitness.gyms.software/member/bookings');

        $response->assertRedirect('https://members.flexfitness.com/member/bookings');
    }
}
