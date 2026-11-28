<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MaintenanceModeAllowlistTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedAdminNode();
    }

    public function test_maintenance_mode_allows_auth_and_kiosk_entrypoints_but_blocks_other_guest_pages()
    {
        config()->set('app.soft_maintenance_mode', true);

        // Normal guest and marketing pages should be blocked.
        $this->get('/')->assertStatus(503);
        $this->get('/pricing')->assertStatus(503);
        $this->get('/en/pricing')->assertStatus(503);
        $this->get('/features')->assertStatus(503);
        $this->get('/en/features')->assertStatus(503);

        // Current auth entrypoints should still be reachable.
        $this->get('/login')->assertStatus(404);
        $this->get('/admin/login')->assertStatus(200);
        $this->get('/forgot-password')->assertStatus(200);

        $adminLogin = $this->post('/admin/login', []);
        $this->assertNotEquals(503, $adminLogin->getStatusCode());

        // Kiosk pages + kiosk API endpoints should not be blocked by maintenance mode.
        // (They are protected by kiosk.secret and will reject invalid tokens/secrets.)
        $this->get('/kiosk/invalid-token')->assertStatus(404);
        $this->post('/api/kiosk/invalid-token/check-in/pin')->assertStatus(404);

        // Payment webhooks should still hit the controller (it will likely reject due to missing signature).
        $stripe = $this->post('/webhooks/stripe', []);
        $this->assertNotEquals(503, $stripe->getStatusCode());
    }

    public function test_maintenance_mode_lets_an_owner_in_onboarding_reach_and_finish_the_wizard(): void
    {
        config()->set('app.soft_maintenance_mode', true);

        // The wizard sends an unauthenticated owner to gym.login, so that page has
        // to be reachable or onboarding is a dead end.
        $this->get('/gym/login')->assertStatus(200);

        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => User::ROLE_GYM_OWNER,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
        ]);

        $this->actingAs($owner);

        $this->get('/onboarding')->assertStatus(200);
        $this->assertNotEquals(503, $this->post('/onboarding/step/address', [])->getStatusCode());
        $this->assertNotEquals(503, $this->post('/onboarding/complete', [])->getStatusCode());

        // Maintenance still applies to the rest of the owner's surface.
        $this->get('/dashboard')->assertStatus(503);
    }

    public function test_maintenance_mode_lets_a_new_owner_sign_up(): void
    {
        config()->set('app.soft_maintenance_mode', true);

        $this->get('/register')->assertStatus(200);

        // The form posts here, and its JS calls the OTP endpoints before that.
        foreach (['/register', '/register/details', '/register/otp/send', '/register/otp/verify'] as $path) {
            $this->assertNotEquals(503, $this->post($path, [])->getStatusCode(), $path.' is blocked by maintenance mode');
        }
    }

    public function test_maintenance_mode_lets_a_registered_owner_reach_package_selection(): void
    {
        config()->set('app.soft_maintenance_mode', true);

        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => User::ROLE_GYM_OWNER,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'registration_email_otp_verified_at' => now(),
        ]);

        $this->actingAs($owner);

        $this->get('/register/packages')->assertStatus(200);

        // Checkout, Stripe's return leg, and the page an owner waits on.
        $this->assertNotEquals(503, $this->post('/register/packages/checkout', [])->getStatusCode());
        $this->assertNotEquals(503, $this->get('/register/packages/success')->getStatusCode());
        $this->assertNotEquals(503, $this->get('/register/awaiting-approval')->getStatusCode());

        // Maintenance still applies to the rest of the owner's surface.
        $this->get('/dashboard')->assertStatus(503);
    }

    public function test_maintenance_mode_still_blocks_the_marketing_pages_that_lead_to_sign_up(): void
    {
        config()->set('app.soft_maintenance_mode', true);

        // Allowlisting sign-up opens the funnel, not the shop window: a visitor
        // can still complete a registration they have a link to, but the
        // marketing site stays closed.
        $this->get('/')->assertStatus(503);
        $this->get('/pricing')->assertStatus(503);
    }

    public function test_maintenance_mode_still_keeps_non_onboarding_users_out_of_the_wizard(): void
    {
        config()->set('app.soft_maintenance_mode', true);

        $gym = Gym::factory()->create();
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        // Allowlisting the path does not grant access: the route's own middleware
        // still decides who may see the wizard, and turns both of these away.
        $this->actingAs($member)->get('/onboarding')->assertRedirect();

        $this->app['auth']->guard('web')->logout();
        $this->get('/onboarding')->assertRedirect();
    }

    public function test_maintenance_page_does_not_render_a_sign_in_cta(): void
    {
        config()->set('app.soft_maintenance_mode', true);

        $response = $this->get('/');

        $response->assertStatus(503);
        $response->assertDontSee('href="'.route('login').'"', false);
        $response->assertDontSeeText('Sign in');
        $response->assertSee("We'll be back shortly");
    }

    public function test_maintenance_mode_blocks_non_admin_sessions_from_customer_facing_pages()
    {
        config()->set('app.soft_maintenance_mode', true);

        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($user);

        $this->get('/en')->assertStatus(503);
        $this->get('/pricing')->assertStatus(503);
        $this->get('/dashboard')->assertStatus(503);
    }

    public function test_maintenance_mode_allows_signed_in_software_admin_to_view_homepage(): void
    {
        config()->set('app.soft_maintenance_mode', true);

        $admin = User::factory()->softwareAdmin()->create([
            'password' => bcrypt('password'),
        ]);

        $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertRedirect('/dashboard');

        $this->get('/en')
            ->assertOk()
            ->assertSeeText('Member management, access control, billing, classes, marketing and reports')
            ->assertSeeText('Built to handle sign-in, sign-up, payments and member self-service.');
    }

    public function test_maintenance_mode_allows_signed_in_software_admin_to_view_pricing_page(): void
    {
        config()->set('app.soft_maintenance_mode', true);

        $admin = User::factory()->softwareAdmin()->create([
            'password' => bcrypt('password'),
        ]);

        $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertRedirect('/dashboard');

        $this->get('/en/pricing')
            ->assertOk()
            ->assertSeeText('Pick the plan that fits the gym you run today.');
    }

    public function test_maintenance_mode_blocks_platform_pricing_pages_for_guests(): void
    {
        config()->set('app.soft_maintenance_mode', true);
        config()->set('app.url', 'https://gyms.software');
        config()->set('cluster.admin_url', 'https://gyms.software');
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        ServerNode::query()
            ->where('uuid', 'maintenance-allowlist-test-admin')
            ->update(['url' => 'https://gyms.software']);

        $this->get('https://gyms.software/en/pricing')
            ->assertStatus(503)
            ->assertSeeText('maintenance');
    }

    public function test_maintenance_mode_blocks_platform_marketing_pages_for_guests(): void
    {
        config()->set('app.soft_maintenance_mode', true);
        config()->set('app.url', 'https://gyms.software');
        config()->set('cluster.admin_url', 'https://gyms.software');
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        ServerNode::query()
            ->where('uuid', 'maintenance-allowlist-test-admin')
            ->update(['url' => 'https://gyms.software']);

        foreach ([
            '/en/solutions',
            '/en/features',
            '/en/pricing',
            '/en/customers',
            '/en/resources',
        ] as $path) {
            $this->get('https://gyms.software'.$path)
                ->assertStatus(503)
                ->assertSeeText('maintenance');
        }
    }

    public function test_maintenance_mode_requires_admin_guard_for_authenticated_bypass(): void
    {
        config()->set('app.soft_maintenance_mode', true);

        $admin = User::factory()->softwareAdmin()->create();

        $this->actingAs($admin);
        $this->get('/pricing')->assertStatus(503);

        auth()->guard('web')->logout();
        $this->actingAs($admin, 'admin');
        $this->get('/pricing')->assertRedirect('/en/pricing');
    }

    public function test_maintenance_mode_allows_signed_in_software_admin_to_view_localized_pricing_page_on_platform_domain(): void
    {
        config()->set('app.soft_maintenance_mode', true);
        config()->set('app.url', 'https://gyms.software');
        config()->set('cluster.admin_url', 'https://gyms.software');
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        ServerNode::query()
            ->where('uuid', 'maintenance-allowlist-test-admin')
            ->update(['url' => 'https://gyms.software']);

        $admin = User::factory()->softwareAdmin()->create([
            'password' => bcrypt('password'),
        ]);

        $this->post('https://gyms.software/admin/login', [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertRedirect('/dashboard');

        $this->get('https://gyms.software/en/pricing')
            ->assertOk()
            ->assertSeeText('Pick the plan that fits the gym you run today.')
            ->assertDontSeeText('maintenance');
    }

    public function test_maintenance_mode_blocks_member_guard_sessions(): void
    {
        config()->set('app.soft_maintenance_mode', true);

        $gym = Gym::factory()->create();
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => User::ROLE_MEMBER,
        ]);

        $this->actingAs($member, 'member');

        $this->get('/pricing')->assertStatus(503);
    }

    private function seedAdminNode(): void
    {
        config([
            'cluster.node_role' => 'admin',
            'cluster.admin_node_uuid' => 'maintenance-allowlist-test-admin',
        ]);

        ServerNode::query()->create([
            'uuid' => 'maintenance-allowlist-test-admin',
            'name' => 'Maintenance Allowlist Test Admin',
            'url' => 'http://127.0.0.1',
            'region' => 'test',
            'api_token_hash' => 'test-token-hash',
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
            'max_tenants' => 100,
        ]);
    }
}
