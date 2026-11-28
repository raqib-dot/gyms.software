<?php

namespace Tests\Feature\Admin;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminTwilioSettingsPersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_software_admin_can_save_twilio_settings_to_database(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->put(route('admin.settings.integrations.twilio.update'), [
            'account_sid' => 'AC1234567890abcdef',
            'auth_token' => 'twilio-auth-token',
            'webhook_base_url' => 'https://admin.example.test',
        ]);

        $response->assertRedirect(route('admin.settings.integrations'));
        $response->assertSessionHas('success');

        $this->assertSame('AC1234567890abcdef', Setting::get('services.twilio.account_sid'));
        $this->assertSame('twilio-auth-token', Setting::get('services.twilio.auth_token'));
        $this->assertSame('https://admin.example.test', Setting::get('services.twilio.webhook_base_url'));
        $this->assertSame('encrypted', Setting::query()->where('key', 'services.twilio.auth_token')->value('type'));
    }

    public function test_blank_auth_token_keeps_existing_value(): void
    {
        Setting::set('services.twilio.account_sid', 'ACold');
        Setting::set('services.twilio.auth_token', 'existing-token', 'encrypted');
        Setting::set('services.twilio.webhook_base_url', 'https://old.example.test');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->put(route('admin.settings.integrations.twilio.update'), [
            'account_sid' => 'ACnew',
            'auth_token' => '',
            'webhook_base_url' => 'https://new.example.test',
        ]);

        $response->assertRedirect(route('admin.settings.integrations'));
        $response->assertSessionHas('success');

        $this->assertSame('ACnew', Setting::get('services.twilio.account_sid'));
        $this->assertSame('existing-token', Setting::get('services.twilio.auth_token'));
        $this->assertSame('https://new.example.test', Setting::get('services.twilio.webhook_base_url'));
    }

    public function test_clear_flag_removes_existing_auth_token(): void
    {
        Setting::set('services.twilio.auth_token', 'existing-token', 'encrypted');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->put(route('admin.settings.integrations.twilio.update'), [
            'account_sid' => 'ACclear',
            'auth_token' => '',
            'auth_token_clear' => '1',
            'webhook_base_url' => 'https://clear.example.test',
        ]);

        $response->assertRedirect(route('admin.settings.integrations'));
        $response->assertSessionHas('success');

        $this->assertSame('', Setting::get('services.twilio.auth_token'));
    }
}
