<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminSettingsIntegrationTestButtonsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function non_software_admin_cannot_run_integration_tests(): void
    {
        $user = User::factory()->gymOwner()->create();
        $this->actingAs($user);

        $response = $this->post(route('admin.settings.test-integration', ['integration' => 'turnstile']));

        $response->assertStatus(403);
    }

    #[Test]
    public function software_admin_can_view_cloudflare_tunnel_runtime_fields_on_settings_page(): void
    {
        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.zone_id', 'zone-test');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');
        Setting::set('cluster.cloudflare.account_id', 'acc-123');
        Setting::set('cluster.cloudflare.tunnel_api_token', 'db-tunnel-token', 'encrypted');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $this->actingAs($admin);

        $response = $this->get(route('admin.settings.integrations'));

        $response->assertOk();
        $response->assertSeeText('Cloudflare SaaS Custom Hostnames');
        $response->assertSee('"cloudflare_tunnel_api_token"', false);
        $response->assertSee('"cloudflare_account_id"', false);
        $response->assertSee('"acc-123"', false);
    }

    #[Test]
    public function software_admin_can_view_localization_geo_detection_fields_on_settings_page(): void
    {
        Setting::set('localization.ip_country.enabled', false, 'boolean');
        Setting::set('localization.accept_language.enabled', true, 'boolean');
        Setting::set('localization.country_locale_map', [
            'ES' => 'es',
            'BR' => 'pt_BR',
        ], 'json');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $this->actingAs($admin);

        $response = $this->get(route('admin.settings.index'));

        // The settings page is now a React mount; the localization controls are
        // delivered through the embedded JSON payload rather than server HTML.
        $response->assertOk();
        $response->assertSee('admin-system-settings-props', false);
        $response->assertSee('"localization_ip_country_enabled":false', false);
        $response->assertSee('"localization_accept_language_enabled":true', false);
        $response->assertSee('localization_country_locale_map_json', false);
        $response->assertSee('pt_BR', false);
    }

    #[Test]
    public function software_admin_can_view_mailcast_fields_on_settings_page(): void
    {
        Setting::set('services.mailcast.enabled', true, 'boolean');
        Setting::set('services.mailcast.base_url', 'https://mailcast.example.test');
        Setting::set('services.mailcast.api_token', 'mailcast-enterprise-token', 'encrypted');
        Setting::set('services.mailcast.timeout', 22, 'integer');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $this->actingAs($admin);

        $response = $this->get(route('admin.settings.integrations'));

        $response->assertOk();
        $response->assertSeeText('MailCast Reach Editor');
        $response->assertSee('"enabled":true', false);
        $response->assertSee('"mailcast_base_url"', false);
        $response->assertSee('"mailcast_api_token"', false);
        $response->assertSee('"mailcast_timeout":22', false);
        $response->assertSee('"https://mailcast.example.test"', false);
    }

    #[Test]
    public function software_admin_can_choose_mailcow_as_platform_outbound_mailer(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $this->actingAs($admin);

        $page = $this->get(route('admin.settings.integrations'));

        $page->assertOk();
        $page->assertSee('"mailcow"', false);
        $page->assertSee('"mailcow_host"', false);
        $page->assertSee('"mailcow_password"', false);

        $response = $this->put(route('admin.settings.integrations.mail-outbound.update'), [
            'mail_from_address' => 'noreply@gyms.software',
            'mail_from_name' => 'Gyms Software',
            'platform_mailer' => 'mailcow',
            'mailcow_host' => 'mail.gyms.software',
            'mailcow_port' => '587',
            'mailcow_username' => 'noreply@gyms.software',
            'mailcow_password' => 'mailcow-secret',
            'mailcow_scheme' => 'smtp',
            'mailcow_timeout' => '45',
            'mailcow_ehlo_domain' => 'gyms.software',
        ]);

        $response->assertRedirect(route('admin.settings.integrations'));
        $response->assertSessionHas('success');

        $this->assertSame('mailcow', Setting::get('mail.platform_mailer'));
        $this->assertSame('mail.gyms.software', Setting::get('mail.mailers.mailcow.host'));
        $this->assertSame(587, Setting::get('mail.mailers.mailcow.port'));
        $this->assertSame('noreply@gyms.software', Setting::get('mail.mailers.mailcow.username'));
        $this->assertSame('mailcow-secret', Setting::get('mail.mailers.mailcow.password'));
        $this->assertSame('smtp', Setting::get('mail.mailers.mailcow.scheme'));
        $this->assertSame(45, Setting::get('mail.mailers.mailcow.timeout'));
        $this->assertSame('gyms.software', Setting::get('mail.mailers.mailcow.local_domain'));
        $this->assertSame('mailcow', config('mail.mailers.cluster_relay.admin_mailer'));
        $this->assertSame('mail.gyms.software', config('mail.mailers.mailcow.host'));
        $this->assertSame('noreply@gyms.software', config('mail.mailers.mailcow.username'));
    }

    #[Test]
    public function software_admin_can_test_turnstile_integration(): void
    {
        config()->set('services.cloudflare_turnstile.enabled', true);
        config()->set('services.cloudflare_turnstile.sitekey', 'sitekey-123');
        config()->set('services.cloudflare_turnstile.secret', 'secret-123');

        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response([
                'success' => false,
                'error-codes' => ['invalid-input-response'],
            ], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $this->actingAs($admin);

        $response = $this->post(route('admin.settings.test-integration', ['integration' => 'turnstile']));

        $response->assertRedirect(route('admin.settings.integrations'));
        $response->assertSessionHas('success');

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
                && $request['response'] === 'admin-settings-integration-test-token'
                && $request['secret'] === 'secret-123';
        });
    }

    #[Test]
    public function software_admin_can_test_cloudflare_saas_integration(): void
    {
        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.zone_id', 'zone-test');
        Setting::set('cluster.cloudflare.api_token', 'api-token-test', 'encrypted');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        Http::fake([
            'https://api.cloudflare.com/client/v4/zones/zone-test/custom_hostnames*' => Http::response([
                'success' => true,
                'result' => [],
                'result_info' => [
                    'total_count' => 0,
                ],
            ], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $this->actingAs($admin);

        $response = $this->post(route('admin.settings.test-integration', ['integration' => 'cloudflare_saas']));

        $response->assertRedirect(route('admin.settings.integrations'));
        $response->assertSessionHas('success');

        Http::assertSent(function (HttpRequest $request): bool {
            return str_contains($request->url(), '/zones/zone-test/custom_hostnames')
                && $request->hasHeader('Authorization', 'Bearer api-token-test');
        });
    }

    #[Test]
    public function software_admin_can_test_stripe_integration(): void
    {
        config()->set('services.stripe.billing_enabled', true);
        config()->set('services.stripe.key', 'pk_test_123');
        config()->set('services.stripe.secret', 'sk_test_123');

        Http::fake([
            'https://api.stripe.com/v1/account' => Http::response([
                'id' => 'acct_123',
            ], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $this->actingAs($admin);

        $response = $this->post(route('admin.settings.test-integration', ['integration' => 'stripe']));

        $response->assertRedirect(route('admin.settings.integrations'));
        $response->assertSessionHas('success');

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api.stripe.com/v1/account'
                && $request->hasHeader('Authorization');
        });
    }

    #[Test]
    public function software_admin_vultr_launch_test_reuses_stored_token_when_keep_token_is_set(): void
    {
        Setting::set(
            'cluster.launch.vultr.accounts',
            json_encode([
                [
                    'id' => 'uk-main',
                    'label' => 'UK Main',
                    'token' => 'vultr-stored-token',
                    'default_region' => 'lhr',
                    'default_plan' => 'vc2-2c-4gb',
                    'default_os_id' => '1743',
                    'ssh_key_id' => '12345',
                ],
            ], JSON_UNESCAPED_SLASHES),
            'encrypted'
        );

        Http::fake([
            'https://api.vultr.com/v2/account' => Http::response([
                'account' => [
                    'name' => 'Main Vultr Account',
                ],
            ], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $this->actingAs($admin);

        $response = $this->post(route('admin.settings.test-integration', ['integration' => 'vultr_launch']), [
            'launch_vultr_accounts_json' => json_encode([
                [
                    'id' => 'uk-main',
                    'label' => 'UK Main',
                    'keep_token' => true,
                    'default_region' => 'lhr',
                    'default_plan' => 'vc2-2c-4gb',
                    'default_os_id' => '1743',
                    'ssh_key_id' => '12345',
                ],
            ], JSON_UNESCAPED_SLASHES),
        ]);

        $response->assertRedirect(route('admin.settings.integrations'));
        $response->assertSessionHas('success');

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api.vultr.com/v2/account'
                && $request->hasHeader('Authorization', 'Bearer vultr-stored-token');
        });
    }

    #[Test]
    public function software_admin_vultr_launch_test_uses_shared_vultr_token_when_row_has_no_token(): void
    {
        Setting::set('cluster.launch.vultr.shared_api_token', 'vultr-shared-token', 'encrypted');

        Http::fake([
            'https://api.vultr.com/v2/account' => Http::response([
                'account' => [
                    'name' => 'Shared Vultr Account',
                ],
            ], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $this->actingAs($admin);

        $response = $this->post(route('admin.settings.test-integration', ['integration' => 'vultr_launch']), [
            'launch_vultr_accounts_json' => json_encode([
                [
                    'id' => 'uk-main',
                    'label' => 'UK Main',
                    'default_region' => 'lhr',
                    'default_plan' => 'vc2-2c-4gb',
                    'default_os_id' => '1743',
                    'ssh_key_id' => '12345',
                ],
            ], JSON_UNESCAPED_SLASHES),
        ]);

        $response->assertRedirect(route('admin.settings.integrations'));
        $response->assertSessionHas('success');

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api.vultr.com/v2/account'
                && $request->hasHeader('Authorization', 'Bearer vultr-shared-token');
        });
    }
}
