<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MemberPortalAccessTest extends TestCase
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

    public function test_master_host_member_dashboard_returns_not_found(): void
    {
        config(['cluster.node_role' => 'admin']);

        $response = $this->get('https://gyms.software/member/dashboard');

        $response->assertNotFound();
    }

    public function test_guest_tenant_request_to_member_dashboard_redirects_to_member_login(): void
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

    public function test_authenticated_owner_is_redirected_away_from_member_portal(): void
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

        $response = $this->actingAs($owner)->get('http://flexfitness.gyms.software/member/dashboard');

        $response->assertRedirect('/gym/dashboard');
    }

    public function test_authenticated_member_can_reach_member_dashboard(): void
    {
        config(['cluster.node_role' => 'client']);

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($member)->get('http://flexfitness.gyms.software/member/dashboard');

        $response->assertOk();
        $response->assertSee('id="member-dashboard-root"', false);
    }

    public function test_member_with_must_change_password_is_redirected_to_the_profile_page(): void
    {
        config(['cluster.node_role' => 'client']);

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'must_change_password' => true,
            'password' => bcrypt('TempPass123!'),
        ]);

        $loginResponse = $this->post('http://flexfitness.gyms.software/member/login', [
            'email' => $member->email,
            'password' => 'TempPass123!',
        ]);

        $loginResponse->assertRedirect('/member/profile');
        $this->assertAuthenticatedAs($member, 'member');

        $dashboardResponse = $this->actingAs($member)
            ->get('http://flexfitness.gyms.software/member/dashboard');

        $dashboardResponse->assertRedirect('/member/profile');

        $profileResponse = $this->actingAs($member)
            ->get('http://flexfitness.gyms.software/member/profile');

        $profileResponse->assertOk();
        $profileResponse->assertSee('id="member-profile-root"', false);
    }

    public function test_platform_subdomain_member_dashboard_redirects_to_custom_domain_when_present(): void
    {
        config(['cluster.node_role' => 'client']);

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => 'members.flexfitness.com',
            'custom_domain_live_host' => 'members.flexfitness.com',
            'is_active' => true,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/dashboard');

        $response->assertRedirect('https://members.flexfitness.com/member/dashboard');
    }

    public function test_authenticated_member_is_redirected_away_from_owner_staff_get_routes(): void
    {
        config(['cluster.node_role' => 'client']);

        $gym = $this->createSubscribedGym('flexfitness');
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        foreach (['/profile', '/dashboard/activity', '/members', '/gym/memberships'] as $path) {
            $response = $this->actingAs($member)->get("http://flexfitness.gyms.software{$path}");
            $response->assertRedirect('/member/dashboard');
        }
    }

    public function test_authenticated_member_is_forbidden_from_owner_staff_mutation_routes(): void
    {
        config(['cluster.node_role' => 'client']);

        $gym = $this->createSubscribedGym('flexfitness');
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $target = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $response = $this->actingAs($member)->post("http://flexfitness.gyms.software/members/{$target->id}/send-credentials-email");

        $response->assertForbidden();
    }

    private function createSubscribedGym(string $subdomain): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'starter-' . uniqid(),
            'name' => 'Starter',
            'description' => null,
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => true,
                'reports_enabled' => true,
                'website_enabled' => true,
            ],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'subdomain' => $subdomain,
            'custom_domain' => null,
            'is_active' => true,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'gym_package_id' => $package->id,
        ]);
    }
}
