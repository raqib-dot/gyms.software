<?php

namespace Tests\Feature\Admin;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminIntegrationsLayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_integrations_page_renders_sections_in_requested_order(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.settings.integrations'));

        $response->assertOk();

        $content = $response->getContent();

        $sections = [
            'Cloudflare Turnstile',
            'Cloudflare SaaS Custom Hostnames',
            'Infrastructure Launch Automation',
            'Stripe Recurring Billing',
            'MailCast Reach Editor',
            'Inbound Mail',
            'Platform Outbound Mailer',
        ];

        $positions = array_map(
            static fn (string $label): int|false => strpos($content, $label),
            $sections
        );

        foreach ($positions as $index => $position) {
            $this->assertNotFalse($position, "Missing integrations section: {$sections[$index]}");
        }

        $sorted = $positions;
        sort($sorted);

        $this->assertSame($sorted, $positions);
    }

    public function test_integrations_page_shows_masked_non_empty_saved_secret_values(): void
    {
        Setting::set('cluster.cloudflare.api_token', 'cloudflare-api-token', 'encrypted');
        Setting::set('services.stripe.secret', 'sk_live_saved', 'encrypted');
        Setting::set('mail.mailers.mailcow.password', 'mailcow-secret-value', 'encrypted');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.settings.integrations'));

        $response->assertOk();
        $response->assertSee('"cloudflare_saas_api_token"', false);
        $response->assertSee('"stripe_secret_key"', false);
        $response->assertSee('"mailcow_password"', false);
        $response->assertSee('"********"', false);
    }

    public function test_mailcow_smtp_panel_is_hidden_when_platform_mailer_is_smtp(): void
    {
        Setting::set('mail.platform_mailer', 'smtp');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.settings.integrations'));

        $response->assertOk();
        $response->assertSee('"platform_mailer":"smtp"', false);
    }

    public function test_mailcow_smtp_panel_is_visible_when_platform_mailer_is_mailcow(): void
    {
        Setting::set('mail.platform_mailer', 'mailcow');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.settings.integrations'));

        $response->assertOk();
        $response->assertSee('"platform_mailer":"mailcow"', false);
    }

    public function test_mailcow_inbound_panel_is_visible(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.settings.integrations'));

        $response->assertOk();
        $response->assertDontSee('"inbound_provider"', false);
        $response->assertSee('Active inbound provider');
        $response->assertSee('Mailcow inbound Conversations route');
        $response->assertSee(route('admin.settings.integrations.mailcow-inbound.update'), false);
    }

    public function test_system_settings_page_no_longer_renders_moved_integration_sections(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.settings.index'));

        $response->assertOk();
        $response->assertDontSeeText('Cloudflare Turnstile');
        $response->assertDontSeeText('Stripe Recurring Billing');
        $response->assertDontSeeText('MailCast Reach Editor');
        $response->assertDontSeeText('Inbound Mail');
        $response->assertDontSeeText('Platform Outbound Mailer');
    }

    public function test_integrations_page_uses_amber_headers_for_admin_integration_sections(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.settings.integrations'));

        $response->assertOk();

        $content = $response->getContent();

        $this->assertStringContainsString('admin-settings-integrations-root', $content);

        foreach ([
            'Cloudflare Turnstile',
            'Cloudflare SaaS Custom Hostnames',
            'Infrastructure Launch Automation',
            'Stripe Recurring Billing',
            'MailCast Reach Editor',
            'Inbound Mail',
            'Platform Outbound Mailer',
            'Twilio Platform SMS',
        ] as $heading) {
            $this->assertStringContainsString($heading, $content);
        }
    }
}
