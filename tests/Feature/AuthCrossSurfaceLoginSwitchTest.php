<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthCrossSurfaceLoginSwitchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'client',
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

    public function test_member_and_gym_owner_sessions_can_coexist_in_same_browser_session(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('member-password'),
            'approved_at' => now(),
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('owner-password'),
            'approved_at' => now(),
        ]);

        $ownerLogin = $this->post('http://flexfitness.gyms.software/gym/login', [
            'email' => $owner->email,
            'password' => 'owner-password',
        ]);
        $ownerLogin->assertRedirect('/gym/dashboard');

        $this->assertAuthenticatedAs($owner, 'web');
        $this->assertGuest('member');

        $memberLogin = $this->withSession([
            '2fa:user_id' => 999999,
            '2fa:login_surface' => 'member',
        ])->post('http://flexfitness.gyms.software/member/login', [
            'email' => $member->email,
            'password' => 'member-password',
        ]);

        $memberLogin->assertRedirect('/member/dashboard');
        $this->assertAuthenticatedAs($owner, 'web');
        $this->assertAuthenticatedAs($member, 'member');
        $memberLogin->assertSessionMissing('2fa:user_id');
        $memberLogin->assertSessionMissing('2fa:login_surface');
        $memberLogin->assertSessionMissing('2fa:auth_guard');
    }

    public function test_member_logout_does_not_terminate_gym_owner_session(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('owner-password'),
            'approved_at' => now(),
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('member-password'),
            'approved_at' => now(),
        ]);

        $this->post('http://flexfitness.gyms.software/gym/login', [
            'email' => $owner->email,
            'password' => 'owner-password',
        ])->assertRedirect('/gym/dashboard');

        $this->post('http://flexfitness.gyms.software/member/login', [
            'email' => $member->email,
            'password' => 'member-password',
        ])->assertRedirect('/member/dashboard');

        $logout = $this->from('http://flexfitness.gyms.software/member/dashboard')
            ->post('http://flexfitness.gyms.software/logout');

        $logout->assertRedirect('/');
        $this->assertGuest('member');
        $this->assertAuthenticatedAs($owner, 'web');
    }

    public function test_admin_and_owner_sessions_can_coexist_without_overwriting_each_other(): void
    {
        config([
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
        ]);

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $admin = User::factory()->softwareAdmin()->create([
            'password' => bcrypt('admin-password'),
            'approved_at' => now(),
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('owner-password'),
            'approved_at' => now(),
        ]);

        $adminLogin = $this->post('http://gyms.software/admin/login', [
            'email' => $admin->email,
            'password' => 'admin-password',
        ]);
        $adminLogin->assertRedirect('/dashboard');

        $ownerLogin = $this->post('http://flexfitness.gyms.software/gym/login', [
            'email' => $owner->email,
            'password' => 'owner-password',
        ]);
        $ownerLogin->assertRedirect('/gym/dashboard');

        $this->assertAuthenticatedAs($admin, 'admin');
        $this->assertAuthenticatedAs($owner, 'web');

        $masterDashboard = $this->get('http://gyms.software/dashboard');
        $masterDashboard->assertOk();
        $masterDashboard->assertViewIs('dashboard.admin');

        $tenantDashboard = $this->get('http://flexfitness.gyms.software/gym/dashboard');
        $tenantDashboard->assertOk();
        $tenantDashboard->assertViewIs('dashboard.index');
    }

    public function test_owner_logout_does_not_terminate_admin_session_when_both_are_active(): void
    {
        config([
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
        ]);

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $admin = User::factory()->softwareAdmin()->create([
            'password' => bcrypt('admin-password'),
            'approved_at' => now(),
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('owner-password'),
            'approved_at' => now(),
        ]);

        $this->post('http://gyms.software/admin/login', [
            'email' => $admin->email,
            'password' => 'admin-password',
        ])->assertRedirect('/dashboard');

        $this->post('http://flexfitness.gyms.software/gym/login', [
            'email' => $owner->email,
            'password' => 'owner-password',
        ])->assertRedirect('/gym/dashboard');

        $logout = $this->from('http://flexfitness.gyms.software/gym/dashboard')
            ->post('http://flexfitness.gyms.software/logout');

        $logout->assertRedirect('/');
        $this->assertGuest('web');
        $this->assertAuthenticatedAs($admin, 'admin');

        $masterDashboard = $this->get('http://gyms.software/dashboard');
        $masterDashboard->assertOk();
        $masterDashboard->assertViewIs('dashboard.admin');
    }

    public function test_admin_logout_does_not_terminate_owner_session_when_both_are_active(): void
    {
        config([
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
        ]);

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $admin = User::factory()->softwareAdmin()->create([
            'password' => bcrypt('admin-password'),
            'approved_at' => now(),
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('owner-password'),
            'approved_at' => now(),
        ]);

        $this->post('http://gyms.software/admin/login', [
            'email' => $admin->email,
            'password' => 'admin-password',
        ])->assertRedirect('/dashboard');

        $this->post('http://flexfitness.gyms.software/gym/login', [
            'email' => $owner->email,
            'password' => 'owner-password',
        ])->assertRedirect('/gym/dashboard');

        $logout = $this->from('http://gyms.software/dashboard')
            ->post('http://gyms.software/logout');

        $logout->assertRedirect('/');
        $this->assertGuest('admin');
        $this->assertAuthenticatedAs($owner, 'web');

        $tenantDashboard = $this->get('http://flexfitness.gyms.software/gym/dashboard');
        $tenantDashboard->assertOk();
        $tenantDashboard->assertViewIs('dashboard.index');
    }

    public function test_staff_can_sign_in_at_their_gym_while_a_member_of_another_gym_is_signed_in(): void
    {
        config([
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
        ]);

        $gymA = Gym::factory()->create([
            'subdomain' => 'alphagym',
            'custom_domain' => null,
            'is_active' => true,
        ]);
        $gymB = Gym::factory()->create([
            'subdomain' => 'bravogym',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gymA->id,
            'password' => bcrypt('member-password'),
            'approved_at' => now(),
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gymB->id,
            'password' => bcrypt('owner-password'),
            'approved_at' => now(),
        ]);

        $this->post('http://alphagym.gyms.software/member/login', [
            'email' => $member->email,
            'password' => 'member-password',
        ])->assertRedirect('/member/dashboard');

        $ownerLogin = $this->post('http://bravogym.gyms.software/gym/login', [
            'email' => $owner->email,
            'password' => 'owner-password',
        ]);

        $ownerLogin->assertSessionHasNoErrors();
        $ownerLogin->assertRedirect('/gym/dashboard');
        $this->assertAuthenticatedAs($owner, 'web');
        $this->assertAuthenticatedAs($member, 'member');
        $this->assertDatabaseMissing('login_attempts', [
            'email' => $owner->email,
            'status' => 'failed',
        ]);
    }

    public function test_staff_with_two_step_sign_in_can_finish_it_while_a_member_of_another_gym_is_signed_in(): void
    {
        config([
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
        ]);

        $gymA = Gym::factory()->create([
            'subdomain' => 'alphagym',
            'custom_domain' => null,
            'is_active' => true,
        ]);
        $gymB = Gym::factory()->create([
            'subdomain' => 'bravogym',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gymA->id,
            'password' => bcrypt('member-password'),
            'approved_at' => now(),
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gymB->id,
            'password' => bcrypt('owner-password'),
            'approved_at' => now(),
            'two_factor_enabled' => true,
            'two_factor_secret' => 'secret',
            'two_factor_confirmed_at' => now(),
        ]);

        $this->post('http://alphagym.gyms.software/member/login', [
            'email' => $member->email,
            'password' => 'member-password',
        ])->assertRedirect('/member/dashboard');

        $this->post('http://bravogym.gyms.software/gym/login', [
            'email' => $owner->email,
            'password' => 'owner-password',
        ])->assertRedirect('/two-factor-challenge');

        $this->post('http://bravogym.gyms.software/two-factor-challenge', [
            'code' => '123456',
        ])->assertRedirect('/gym/dashboard');

        $this->assertAuthenticatedAs($owner, 'web');
        $this->assertAuthenticatedAs($member, 'member');
    }

    public function test_member_can_sign_in_at_their_gym_while_staff_of_another_gym_is_signed_in(): void
    {
        config([
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
        ]);

        $gymA = Gym::factory()->create([
            'subdomain' => 'alphagym',
            'custom_domain' => null,
            'is_active' => true,
        ]);
        $gymB = Gym::factory()->create([
            'subdomain' => 'bravogym',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gymB->id,
            'password' => bcrypt('owner-password'),
            'approved_at' => now(),
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gymA->id,
            'password' => bcrypt('member-password'),
            'approved_at' => now(),
        ]);

        $this->post('http://bravogym.gyms.software/gym/login', [
            'email' => $owner->email,
            'password' => 'owner-password',
        ])->assertRedirect('/gym/dashboard');

        $memberLogin = $this->post('http://alphagym.gyms.software/member/login', [
            'email' => $member->email,
            'password' => 'member-password',
        ]);

        $memberLogin->assertSessionHasNoErrors();
        $memberLogin->assertRedirect('/member/dashboard');
        $this->assertAuthenticatedAs($member, 'member');
        $this->assertAuthenticatedAs($owner, 'web');
    }

    public function test_software_admin_can_sign_in_while_gym_staff_are_signed_in(): void
    {
        config([
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
        ]);

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('owner-password'),
            'approved_at' => now(),
        ]);

        $admin = User::factory()->softwareAdmin()->create([
            'password' => bcrypt('admin-password'),
            'approved_at' => now(),
        ]);

        $this->post('http://flexfitness.gyms.software/gym/login', [
            'email' => $owner->email,
            'password' => 'owner-password',
        ])->assertRedirect('/gym/dashboard');

        $adminLogin = $this->post('http://gyms.software/admin/login', [
            'email' => $admin->email,
            'password' => 'admin-password',
        ]);

        $adminLogin->assertSessionHasNoErrors();
        $adminLogin->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($admin, 'admin');
        $this->assertAuthenticatedAs($owner, 'web');
    }

    public function test_visiting_tenant_website_does_not_terminate_existing_admin_session(): void
    {
        config([
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
        ]);

        Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        $admin = User::factory()->softwareAdmin()->create([
            'password' => bcrypt('admin-password'),
            'approved_at' => now(),
        ]);

        $this->post('http://gyms.software/admin/login', [
            'email' => $admin->email,
            'password' => 'admin-password',
        ])->assertRedirect('/dashboard');

        // Tenant website roots redirect to their locale-prefixed URL
        // (TenantLocalePrefixRedirect), so follow the redirect to the page.
        $tenantWebsite = $this->get('http://flexfitness.gyms.software/');
        $tenantWebsite->assertStatus(302);
        $tenantWebsite->assertRedirect('http://flexfitness.gyms.software/en');

        $tenantHome = $this->get('http://flexfitness.gyms.software/en');
        $tenantHome->assertOk();

        $this->assertAuthenticatedAs($admin, 'admin');

        $masterDashboard = $this->get('http://gyms.software/dashboard');
        $masterDashboard->assertOk();
        $masterDashboard->assertViewIs('dashboard.admin');
    }
}
