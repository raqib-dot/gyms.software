<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminSystemSettingsPageTest extends TestCase
{
    use RefreshDatabase;

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);
    }

    #[Test]
    public function settings_page_renders_react_mount_with_payload(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->get(route('admin.settings.index'));

        $response->assertOk();
        $response->assertSee('admin-system-settings-root', false);
        $response->assertSee('admin-system-settings-props', false);
        $response->assertSee('"activeTab":"general"', false);
        $response->assertSee('localization_country_locale_map_json', false);
    }

    #[Test]
    public function settings_page_accepts_known_tabs_and_falls_back_to_general(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->get(route('admin.settings.index', ['tab' => 'maintenance']))
            ->assertOk()
            ->assertSee('"activeTab":"maintenance"', false);

        $this->get(route('admin.settings.index', ['tab' => 'nonsense']))
            ->assertOk()
            ->assertSee('"activeTab":"general"', false);
    }

    #[Test]
    public function non_software_admin_cannot_open_system_settings(): void
    {
        $user = User::factory()->gymOwner()->create();

        $this->actingAs($user);

        $this->get(route('admin.settings.index'))->assertForbidden();
    }

    #[Test]
    public function invalid_country_locale_map_is_rejected_with_inline_error(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.system.update'), [
            'app_name' => 'Gyms Software',
            'debug_mode' => false,
            'localization_ip_country_enabled' => true,
            'localization_accept_language_enabled' => true,
            'localization_country_locale_map_json' => '{"TOOLONG":"es"}',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['localization_country_locale_map_json']);
    }

    #[Test]
    public function queue_status_returns_connection_details(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->getJson(route('admin.settings.system.queue-status'));

        $response->assertOk();
        $response->assertJsonStructure(['connection', 'driver', 'queue', 'pending', 'failed', 'checkedAt']);
    }

    #[Test]
    public function system_events_endpoint_returns_event_list(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->getJson(route('admin.settings.system.events'));

        $response->assertOk();
        $response->assertJsonStructure(['events']);
    }

    #[Test]
    public function system_endpoints_reject_non_software_admins(): void
    {
        $user = User::factory()->gymOwner()->create();

        $this->actingAs($user);

        $this->getJson(route('admin.settings.system.queue-status'))->assertForbidden();
        $this->postJson(route('admin.settings.system.maintenance'), ['enabled' => true])->assertForbidden();
    }
}
