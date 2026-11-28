<?php

namespace Tests\Feature\Admin;

use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Services\SignupAvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminSignupAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The marketing pages and /register only exist on the admin node.
        config([
            'cluster.node_role' => 'admin',
            'cluster.admin_node_uuid' => 'signup-availability-test-admin',
        ]);

        ServerNode::query()->create([
            'uuid' => 'signup-availability-test-admin',
            'name' => 'Signup Availability Test Admin',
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

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create(['gym_id' => null]);
    }

    private function closeSignups(string $message = 'Registration will reopen soon'): void
    {
        $signups = app(SignupAvailabilityService::class);
        $signups->setOpen(false);
        $signups->setClosedMessage($message);
    }

    #[Test]
    public function signups_are_open_until_an_admin_closes_them(): void
    {
        $signups = app(SignupAvailabilityService::class);

        $this->assertTrue($signups->isOpen());
        $this->assertSame('Registration will reopen soon', $signups->closedMessage());
    }

    #[Test]
    public function the_maintenance_tab_payload_carries_the_signup_control(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->get(route('admin.settings.index', ['tab' => 'maintenance']));

        $response->assertOk();
        $response->assertSee('signups_enabled', false);
        $response->assertSee('signups_closed_message', false);
    }

    #[Test]
    public function closing_signups_saves_the_setting_and_records_an_event(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.system.maintenance-settings.update'), [
            'section' => 'signups',
            'signups_enabled' => false,
            'signups_closed_message' => 'Registration will reopen soon',
        ]);

        $response->assertOk();
        $response->assertJsonPath('maintenanceTab.settings.signups_enabled', false);
        $response->assertJsonPath('maintenanceTab.settings.signups_closed_message', 'Registration will reopen soon');

        $this->assertFalse((bool) Setting::get('signups.enabled', true));
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.signups_closed']);
    }

    #[Test]
    public function reopening_signups_records_the_opposite_event(): void
    {
        $this->closeSignups();
        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.system.maintenance-settings.update'), [
            'section' => 'signups',
            'signups_enabled' => true,
            'signups_closed_message' => 'Registration will reopen soon',
        ])->assertOk();

        $this->assertTrue(app(SignupAvailabilityService::class)->isOpen());
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.signups_opened']);
    }

    #[Test]
    public function the_closed_message_cannot_be_left_blank(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.system.maintenance-settings.update'), [
            'section' => 'signups',
            'signups_enabled' => false,
            'signups_closed_message' => '',
        ])->assertStatus(422)->assertJsonValidationErrors('signups_closed_message');
    }

    #[Test]
    public function the_register_wizard_opens_while_signups_are_open(): void
    {
        $this->get(route('register'))->assertOk();
    }

    #[Test]
    public function the_register_wizard_shows_the_closed_message_once_signups_are_off(): void
    {
        $this->closeSignups('Registration will reopen soon');

        $response = $this->get(route('register'));

        $response->assertStatus(403);
        $response->assertSee('Registration will reopen soon');
        $response->assertSee('class="registration-waitlist-button"', false);
        $response->assertSee('data-registration-waitlist aria-haspopup="dialog"', false);
        $response->assertSee('id="registration-waitlist-props"', false);
        $response->assertSee('Notify me when registration is open');
    }

    #[Test]
    public function the_wizard_json_steps_return_the_closed_message(): void
    {
        $this->closeSignups('Back in a fortnight');

        $this->postJson(route('register.otp.send'), [
            'email' => 'owner@example.com',
            'transactional_consent' => '1',
        ])->assertStatus(403)->assertJsonPath('message', 'Back in a fortnight');
    }

    #[Test]
    public function the_homepage_exposes_signup_availability_and_the_closed_waitlist_button(): void
    {
        // The homepage lives behind the locale prefix (/ redirects to /en).
        $this->get('/en')->assertOk()->assertSee('"signup":{"open":true', false);

        $this->closeSignups('Registration will reopen soon');

        $response = $this->get('/en');

        $response->assertOk();
        $response->assertSee('Registration will reopen soon');
        $response->assertSee('"signup":{"open":false', false);
        $response->assertSee('class="registration-waitlist-button"', false);
        $response->assertSee('<span>Registration will reopen soon</span>', false);
    }

    #[Test]
    public function the_resource_pages_and_owner_sign_in_stop_linking_to_signup_once_closed(): void
    {
        $pages = [
            route('resources.about.localized', ['locale' => 'en']),
            route('resources.localized', ['locale' => 'en']),
            route('resources.blog.localized', ['locale' => 'en']),
            route('resources.blog.member-retention-benchmark-2026.localized', ['locale' => 'en']),
            route('resources.blog.uk-fitness-market-2026.localized', ['locale' => 'en']),
            route('resources.blog.uk-gym-membership-prices-2026.localized', ['locale' => 'en']),
        ];
        $trialLink = 'href="'.route('register', ['currency' => 'USD']).'"';

        foreach ($pages as $page) {
            $this->get($page)->assertOk()->assertSee($trialLink, false);
        }
        $this->get(route('gym.login'))->assertOk()->assertSee('Start a 14-day trial');

        $this->closeSignups('Notify me when registration is open');

        // Each trial button becomes the waitlist button every other page shows,
        // instead of a link to the "not taking signups" page.
        foreach ($pages as $page) {
            $this->get($page)
                ->assertOk()
                ->assertDontSee($trialLink, false)
                ->assertSee('<span>Notify me when registration is open</span>', false);
        }
        $this->get(route('gym.login'))->assertOk()->assertDontSee('Start a 14-day trial');
    }
}
