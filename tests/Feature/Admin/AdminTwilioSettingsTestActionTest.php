<?php

namespace Tests\Feature\Admin;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminTwilioSettingsTestActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_software_admin_can_test_twilio_connectivity_with_submitted_values(): void
    {
        Http::fake([
            'https://api.twilio.com/2010-04-01/Accounts/ACsubmitted.json' => Http::response([
                'sid' => 'ACsubmitted',
                'friendly_name' => 'Test Twilio Account',
            ], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->post(route('admin.settings.integrations.twilio.test'), [
            'account_sid' => 'ACsubmitted',
            'auth_token' => 'submitted-token',
            'webhook_base_url' => 'https://admin.example.test',
        ]);

        $response->assertRedirect(route('admin.settings.integrations'));
        $response->assertSessionHas('success');

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api.twilio.com/2010-04-01/Accounts/ACsubmitted.json'
                && $request->hasHeader('Authorization');
        });
    }

    public function test_twilio_connectivity_test_uses_stored_token_when_secret_field_is_blank(): void
    {
        Setting::set('services.twilio.account_sid', 'ACstored');
        Setting::set('services.twilio.auth_token', 'stored-token', 'encrypted');

        Http::fake([
            'https://api.twilio.com/2010-04-01/Accounts/ACstored.json' => Http::response([
                'sid' => 'ACstored',
            ], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->post(route('admin.settings.integrations.twilio.test'), [
            'account_sid' => 'ACstored',
            'auth_token' => '',
            'webhook_base_url' => 'https://admin.example.test',
        ]);

        $response->assertRedirect(route('admin.settings.integrations'));
        $response->assertSessionHas('success');
    }

    public function test_twilio_connectivity_test_fails_cleanly_when_credentials_are_missing(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->post(route('admin.settings.integrations.twilio.test'), [
            'account_sid' => '',
            'auth_token' => '',
            'webhook_base_url' => '',
        ]);

        $response->assertRedirect(route('admin.settings.integrations'));
        $response->assertSessionHas('error');
    }
}
