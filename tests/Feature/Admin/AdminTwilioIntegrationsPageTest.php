<?php

namespace Tests\Feature\Admin;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminTwilioIntegrationsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_software_admin_can_view_twilio_integrations_page(): void
    {
        Setting::set('services.twilio.account_sid', 'AC1234567890');
        Setting::set('services.twilio.webhook_base_url', 'https://admin.example.test');
        Setting::set('services.twilio.auth_token', 'twilio-secret', 'encrypted');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.settings.integrations'));

        $response->assertOk();
        $response->assertSeeText('Twilio Platform SMS');
        $response->assertSee('"account_sid"', false);
        $response->assertSee('"auth_token"', false);
        $response->assertSee('"webhook_base_url"', false);
        $response->assertSee(route('admin.settings.integrations.twilio.test'), false);
        $response->assertSee('https://admin.example.test', false);
    }

    public function test_non_admin_cannot_view_twilio_integrations_page(): void
    {
        $owner = User::factory()->gymOwner()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($owner)
            ->get(route('admin.settings.integrations'))
            ->assertStatus(403);
    }
}
