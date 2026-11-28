<?php

namespace Tests\Feature\Admin;

use App\Http\Requests\Auth\LoginRequest;
use App\Models\Setting;
use App\Models\User;
use App\Support\GoogleAnalyticsTag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminIntegrationSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create(['gym_id' => null]);
    }

    #[Test]
    public function integrations_payload_is_included_on_the_integrations_tab(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->get(route('admin.settings.index', ['tab' => 'integrations']));

        $response->assertOk();
        $response->assertSee('"activeTab":"integrations"', false);
        $response->assertSee('integrationsTab', false);
        $response->assertSee('Twilio SMS', false);
        $response->assertSee('Stripe Billing', false);
        $response->assertSee('webhookEvents', false);
        $response->assertSee('apiKeys', false);
    }

    #[Test]
    public function integrations_payload_never_contains_stored_secrets(): void
    {
        Setting::set('services.stripe.secret', 'sk_live_super-secret-stripe-key', 'encrypted');
        Setting::set('services.twilio.auth_token', 'twilio-super-secret-token', 'encrypted');
        Setting::set('services.mailcast.api_token', 'mailcast-super-secret-token', 'encrypted');
        $this->actingAs($this->softwareAdmin());

        $response = $this->get(route('admin.settings.index', ['tab' => 'integrations']));

        $response->assertOk();
        $response->assertDontSee('sk_live_super-secret-stripe-key', false);
        $response->assertDontSee('twilio-super-secret-token', false);
        $response->assertDontSee('mailcast-super-secret-token', false);
    }

    #[Test]
    public function non_admins_cannot_use_the_integrations_endpoints(): void
    {
        $this->actingAs(User::factory()->create());

        $this->getJson(route('admin.settings.integrations-hub.state'))->assertForbidden();
        $this->putJson(route('admin.settings.integrations-hub.save', 'stripe'))->assertForbidden();
        $this->postJson(route('admin.settings.integrations-hub.toggle', 'stripe'))->assertForbidden();
        $this->postJson(route('admin.settings.integrations-hub.disable-all'))->assertForbidden();
    }

    #[Test]
    public function unknown_integration_keys_are_rejected(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.integrations-hub.save', 'nope'))->assertNotFound();
        $this->postJson(route('admin.settings.integrations-hub.test', 'nope'))->assertNotFound();
    }

    #[Test]
    public function saving_the_stripe_integration_persists_through_the_legacy_code_path(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.integrations-hub.save', 'stripe'), [
            'stripe_billing_enabled' => true,
            'stripe_publishable_key' => 'pk_test_abc123',
            'stripe_secret_key' => 'sk_test_def456',
            'stripe_webhook_secret' => 'whsec_ghi789',
        ]);

        $response->assertOk();
        $response->assertDontSee('sk_test_def456', false);
        $this->assertTrue((bool) Setting::get('services.stripe.billing_enabled'));
        $this->assertSame('pk_test_abc123', Setting::get('services.stripe.key'));
        $this->assertSame('sk_test_def456', Setting::get('services.stripe.secret'));
        $this->assertSame('whsec_ghi789', Setting::get('services.stripe.webhook_secret'));
    }

    #[Test]
    public function saving_with_a_blank_secret_keeps_the_stored_value(): void
    {
        Setting::set('services.twilio.account_sid', 'AC123');
        Setting::set('services.twilio.auth_token', 'existing-token', 'encrypted');
        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.integrations-hub.save', 'twilio'), [
            'account_sid' => 'AC456',
            'auth_token' => '',
        ])->assertOk();

        $this->assertSame('AC456', Setting::get('services.twilio.account_sid'));
        $this->assertSame('existing-token', Setting::get('services.twilio.auth_token'));
    }

    #[Test]
    public function toggling_an_integration_flips_its_enabled_setting(): void
    {
        Setting::set('services.mailcast.enabled', true, 'boolean');
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.integrations-hub.toggle', 'mailcast'), [
            'enabled' => false,
        ]);

        $response->assertOk();
        $this->assertFalse((bool) Setting::get('services.mailcast.enabled'));
    }

    #[Test]
    public function integrations_without_a_switch_cannot_be_toggled(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.integrations-hub.toggle', 'twilio'), [
            'enabled' => false,
        ])->assertStatus(422);
    }

    #[Test]
    public function a_connection_test_stores_its_result_for_the_health_panel(): void
    {
        Setting::set('services.stripe.billing_enabled', true, 'boolean');
        Setting::set('services.stripe.key', 'pk_test_abc');
        Setting::set('services.stripe.secret', 'sk_test_def', 'encrypted');
        config(['services.stripe.secret' => 'sk_test_def', 'services.stripe.billing_enabled' => true]);
        Http::fake([
            'api.stripe.com/v1/account' => Http::response(['id' => 'acct_123']),
        ]);

        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.integrations-hub.test', 'stripe'));

        $response->assertOk();
        $this->assertTrue($response->json('ok'));

        $stored = Setting::get('integrations.last_test.stripe');
        $stored = is_string($stored) ? json_decode($stored, true) : $stored;
        $this->assertTrue((bool) ($stored['ok'] ?? false));
        $this->assertArrayHasKey('durationMs', $stored);
    }

    #[Test]
    public function a_failed_connection_test_returns_422_with_the_fresh_payload(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.integrations-hub.test', 'stripe'));

        $response->assertStatus(422);
        $this->assertFalse($response->json('ok'));
        $this->assertIsArray($response->json('integrationsTab.integrations'));
    }

    #[Test]
    public function disable_all_requires_typed_confirmation_and_flips_every_switch(): void
    {
        Setting::set('services.stripe.billing_enabled', true, 'boolean');
        Setting::set('services.mailcast.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.integrations-hub.disable-all'), [
            'confirm_text' => 'nope',
        ])->assertStatus(422);

        $this->postJson(route('admin.settings.integrations-hub.disable-all'), [
            'confirm_text' => 'DISABLE',
        ])->assertOk();

        $this->assertFalse((bool) Setting::get('services.stripe.billing_enabled'));
        $this->assertFalse((bool) Setting::get('services.mailcast.enabled'));
        $this->assertFalse((bool) Setting::get('cluster.cloudflare.enabled'));
    }

    #[Test]
    public function revoking_tokens_deletes_every_stored_secret(): void
    {
        Setting::set('services.stripe.secret', 'sk_test_def', 'encrypted');
        Setting::set('services.twilio.auth_token', 'twilio-token', 'encrypted');
        Setting::set('cluster.launch.github.api_token', 'gh-token', 'encrypted');
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.integrations-hub.revoke-tokens'), [
            'confirm_text' => 'REVOKE',
        ])->assertOk();

        $this->assertFalse(Setting::query()->where('key', 'services.stripe.secret')->exists());
        $this->assertFalse(Setting::query()->where('key', 'services.twilio.auth_token')->exists());
        $this->assertFalse(Setting::query()->where('key', 'cluster.launch.github.api_token')->exists());
    }

    #[Test]
    public function reset_removes_every_saved_integration_setting(): void
    {
        Setting::set('services.stripe.key', 'pk_test_abc');
        Setting::set('services.twilio.account_sid', 'AC123');
        Setting::set('services.mailcast.base_url', 'https://mailcast.example');
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.integrations-hub.reset'), [
            'confirm_text' => 'DELETE',
        ])->assertOk();

        $this->assertFalse(Setting::query()->where('key', 'services.stripe.key')->exists());
        $this->assertFalse(Setting::query()->where('key', 'services.twilio.account_sid')->exists());
        $this->assertFalse(Setting::query()->where('key', 'services.mailcast.base_url')->exists());
    }

    #[Test]
    public function the_state_endpoint_returns_the_full_tab_payload(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->getJson(route('admin.settings.integrations-hub.state'));

        $response->assertOk();
        $payload = $response->json('integrationsTab');
        $this->assertIsArray($payload['integrations']);
        $this->assertIsArray($payload['categories']);
        $this->assertIsArray($payload['overview']);
        $this->assertIsArray($payload['webhooks']['endpoints']);
        $this->assertIsArray($payload['apiKeys']);
        $this->assertIsArray($payload['health']['checks']);
        $this->assertCount(9, $payload['integrations']);
    }

    #[Test]
    public function the_logs_endpoint_returns_rows_for_a_known_integration(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->getJson(route('admin.settings.integrations-hub.logs', 'stripe'));

        $response->assertOk();
        $this->assertSame('stripe', $response->json('integration'));
        $this->assertIsArray($response->json('logs'));
    }

    #[Test]
    public function audit_events_show_in_an_integrations_logs_and_name_it_in_recent_activity(): void
    {
        $admin = $this->softwareAdmin();
        $this->actingAs($admin);

        $saved = $this->putJson(route('admin.settings.integrations-hub.save', 'google_analytics'), [
            'google_analytics_enabled' => true,
            'google_analytics_measurement_id' => 'G-AB12CD34EF',
        ]);
        $saved->assertOk();

        $logs = $this->getJson(route('admin.settings.integrations-hub.logs', 'google_analytics'))->json('logs');
        $this->assertCount(1, $logs);
        $this->assertSame($admin->email, $logs[0]['detail']);

        // Another integration's Logs tab must not pick up that event.
        $this->assertSame([], $this->getJson(route('admin.settings.integrations-hub.logs', 'mailcast'))->json('logs'));

        $event = collect($saved->json('integrationsTab.activity'))
            ->first(fn (array $item): bool => str_starts_with((string) $item['id'], 'evt-'));
        $this->assertNotNull($event);
        $this->assertSame('google_analytics', $event['integration']);
        $this->assertStringContainsString($admin->email, $event['detail']);
        $this->assertNotSame($admin->email, $event['detail']);
    }

    #[Test]
    public function saving_google_analytics_stores_an_upper_cased_measurement_id(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.integrations-hub.save', 'google_analytics'), [
            'google_analytics_enabled' => true,
            'google_analytics_measurement_id' => ' g-ab12cd34ef ',
        ]);

        $response->assertOk();
        $this->assertTrue((bool) Setting::get(GoogleAnalyticsTag::PLATFORM_ENABLED_SETTING));
        $this->assertSame('G-AB12CD34EF', Setting::get(GoogleAnalyticsTag::PLATFORM_MEASUREMENT_ID_SETTING));

        $row = collect($response->json('integrationsTab.integrations'))->firstWhere('key', 'google_analytics');
        $this->assertSame('active', $row['status']);
        $this->assertSame('marketing', $row['category']);
    }

    #[Test]
    public function google_analytics_rejects_ids_that_are_not_measurement_ids(): void
    {
        $this->actingAs($this->softwareAdmin());

        foreach (['UA-12345-1', 'GTM-ABC123', 'G-<script>'] as $invalid) {
            $this->putJson(route('admin.settings.integrations-hub.save', 'google_analytics'), [
                'google_analytics_enabled' => true,
                'google_analytics_measurement_id' => $invalid,
            ])->assertStatus(422)->assertJsonValidationErrors('google_analytics_measurement_id');
        }

        $this->assertNull(Setting::query()->where('key', GoogleAnalyticsTag::PLATFORM_MEASUREMENT_ID_SETTING)->first());
    }

    #[Test]
    public function google_analytics_can_be_switched_off_without_losing_its_id(): void
    {
        Setting::set(GoogleAnalyticsTag::PLATFORM_ENABLED_SETTING, true, 'boolean');
        Setting::set(GoogleAnalyticsTag::PLATFORM_MEASUREMENT_ID_SETTING, 'G-AB12CD34EF');
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.integrations-hub.toggle', 'google_analytics'), [
            'enabled' => false,
        ])->assertOk();

        $this->assertFalse((bool) Setting::get(GoogleAnalyticsTag::PLATFORM_ENABLED_SETTING));
        $this->assertSame('G-AB12CD34EF', Setting::get(GoogleAnalyticsTag::PLATFORM_MEASUREMENT_ID_SETTING));
    }

    #[Test]
    public function the_google_analytics_test_checks_the_saved_tag_without_calling_google(): void
    {
        Http::fake();
        $this->actingAs($this->softwareAdmin());

        Setting::set(GoogleAnalyticsTag::PLATFORM_ENABLED_SETTING, false, 'boolean');
        Setting::set(GoogleAnalyticsTag::PLATFORM_MEASUREMENT_ID_SETTING, 'G-AB12CD34EF');
        $this->postJson(route('admin.settings.integrations-hub.test', 'google_analytics'))
            ->assertStatus(422)
            ->assertJson(['ok' => false]);

        Setting::set(GoogleAnalyticsTag::PLATFORM_ENABLED_SETTING, true, 'boolean');
        $response = $this->postJson(route('admin.settings.integrations-hub.test', 'google_analytics'));

        $response->assertOk()->assertJson(['ok' => true]);
        $this->assertStringContainsString('G-AB12CD34EF', (string) $response->json('message'));
        Http::assertNothingSent();
    }

    #[Test]
    public function the_platform_integrations_page_saves_google_analytics(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->get(route('admin.settings.integrations'))
            ->assertOk()
            ->assertSee('"googleAnalytics"', false);

        $this->put(route('admin.settings.integrations.google-analytics.update'), [
            'google_analytics_enabled' => '1',
            'google_analytics_measurement_id' => 'G-AB12CD34EF',
        ])->assertRedirect(route('admin.settings.integrations'))->assertSessionHas('success');

        $this->assertTrue((bool) Setting::get(GoogleAnalyticsTag::PLATFORM_ENABLED_SETTING));
        $this->assertSame('G-AB12CD34EF', Setting::get(GoogleAnalyticsTag::PLATFORM_MEASUREMENT_ID_SETTING));

        $this->put(route('admin.settings.integrations.google-analytics.update'), [
            'google_analytics_measurement_id' => '',
        ])->assertRedirect(route('admin.settings.integrations'));

        $this->assertFalse((bool) Setting::get(GoogleAnalyticsTag::PLATFORM_ENABLED_SETTING));
        $this->assertSame('', Setting::get(GoogleAnalyticsTag::PLATFORM_MEASUREMENT_ID_SETTING));
    }

    #[Test]
    public function revoking_tokens_switches_turnstile_off_with_its_secret(): void
    {
        // Left on with no secret, every sign-in on the server failed the
        // security check, software admins included.
        config([
            'services.cloudflare_turnstile.enabled' => true,
            'services.cloudflare_turnstile.sitekey' => 'site-key',
            'services.cloudflare_turnstile.secret' => 'secret-key',
        ]);
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.integrations-hub.revoke-tokens'), [
            'confirm_text' => 'REVOKE',
        ])->assertOk()->assertJsonPath('message', fn (string $message) => str_contains($message, 'Turnstile is switched off'));

        $this->assertFalse((bool) config('services.cloudflare_turnstile.enabled'));
        $this->assertSame('', config('services.cloudflare_turnstile.secret'));
    }

    #[Test]
    public function turnstile_cannot_be_switched_on_without_both_keys(): void
    {
        config([
            'services.cloudflare_turnstile.enabled' => false,
            'services.cloudflare_turnstile.sitekey' => 'site-key',
            'services.cloudflare_turnstile.secret' => '',
        ]);
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.integrations-hub.toggle', 'turnstile'), [
            'enabled' => true,
        ])->assertStatus(422);

        $this->putJson(route('admin.settings.integrations-hub.save', 'turnstile'), [
            'cloudflare_turnstile_enabled' => true,
            'cloudflare_sitekey' => 'site-key',
            'cloudflare_secretkey' => '',
        ])->assertStatus(422);

        $this->assertFalse((bool) config('services.cloudflare_turnstile.enabled'));
    }

    #[Test]
    public function sign_in_only_asks_for_turnstile_when_both_keys_are_saved(): void
    {
        $environment = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            config([
                'services.cloudflare_turnstile.enabled' => true,
                'services.cloudflare_turnstile.sitekey' => 'site-key',
                'services.cloudflare_turnstile.secret' => '',
            ]);
            $this->assertFalse(LoginRequest::turnstileRequired());

            config(['services.cloudflare_turnstile.secret' => 'secret-key']);
            $this->assertTrue(LoginRequest::turnstileRequired());

            config(['services.cloudflare_turnstile.sitekey' => '']);
            $this->assertFalse(LoginRequest::turnstileRequired());
        } finally {
            $this->app['env'] = $environment;
        }
    }
}
