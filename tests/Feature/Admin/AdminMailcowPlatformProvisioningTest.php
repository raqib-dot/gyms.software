<?php

namespace Tests\Feature\Admin;

use App\Models\Setting;
use App\Models\User;
use App\Services\DnsRecordInspector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminMailcowPlatformProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_integrations_page_shows_mailcow_api_provisioning_settings(): void
    {
        Setting::set('services.mailcow.provisioning.enabled', true, 'boolean');
        Setting::set('services.mailcow.provisioning.base_url', 'https://ms01.gyms.software');
        Setting::set('services.mailcow.provisioning.api_key', 'mailcow-api-key', 'encrypted');
        Setting::set('services.mailcow.provisioning.mx_host', 'ms01.gyms.software');
        Setting::set('services.mailcow.provisioning.server_ipv4', '203.0.113.10');
        Setting::set('services.mailcow.provisioning.server_ipv6', '2001:db8::10');
        Setting::set('services.mailcow.provisioning.smtp_tlsa_value', '3 1 1 f76d9dbf45ac53a00b97b3bd64bec7dcb595626f40bab1c928dbfea56ab405ec');
        Setting::set('services.mailcow.provisioning.reply_local_part', 'reply');
        Setting::set('services.mailcow.provisioning.catch_all_enabled', true, 'boolean');
        Setting::set('services.mailcow.provisioning.local_parts', ['reply'], 'json');
        Setting::set('mail.mailcow.inbound.mx_host', 'ms01.gyms.software');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.settings.integrations'));

        $response->assertOk();
        $response->assertSee('Mailcow API provisioning');
        $response->assertSee('MAILCOW_PROVISIONING_ENABLED');
        $response->assertSee('"mailcow_provisioning_enabled"', false);
        $response->assertSee('"mailcow_api_base_url"', false);
        $response->assertSee('"https://ms01.gyms.software"', false);
        $response->assertSee('"mailcow_api_key"', false);
        $response->assertSee('"********"', false);
        $response->assertSee('MAILCOW_MX_HOST');
        $response->assertSee('MAILCOW_SERVER_IPV4');
        $response->assertSee('"mailcow_server_ipv4"', false);
        $response->assertSee('"203.0.113.10"', false);
        $response->assertSee('MAILCOW_SERVER_IPV6');
        $response->assertSee('"mailcow_server_ipv6"', false);
        $response->assertSee('"2001:db8::10"', false);
        $response->assertSee('MAILCOW_SMTP_TLSA_VALUE');
        $response->assertSee('"mailcow_smtp_tlsa_value"', false);
        $response->assertSee('"3 1 1 f76d9dbf45ac53a00b97b3bd64bec7dcb595626f40bab1c928dbfea56ab405ec"', false);
        $response->assertSee('MAILCOW_TENANT_REPLY_LOCAL_PART');
        $response->assertSee('"mailcow_tenant_reply_local_part"', false);
        $response->assertSee('MAILCOW_TENANT_CATCH_ALL_ENABLED');
        $response->assertSee('"mailcow_tenant_catch_all_enabled"', false);
        $response->assertSee('MAILCOW_TENANT_LOCAL_PARTS');
        $response->assertSee('"mailcow_tenant_local_parts"', false);
    }

    public function test_inbound_mail_settings_save_mailcow_api_provisioning_settings(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->put(route('admin.settings.integrations.mailcow-inbound.update'), [
            'mailcow_inbound_platform_domain' => 'gyms.software',
            'mailcow_inbound_mx_host' => 'ms01.gyms.software',
            'mailcow_inbound_storage_path' => 'mailcow-inbound',
            'mailcow_inbound_webhook_secret' => 'webhook-secret',
            'mailcow_provisioning_enabled' => '1',
            'mailcow_api_base_url' => 'https://ms01.gyms.software',
            'mailcow_api_key' => 'mailcow-api-key',
            'mailcow_server_ipv4' => '203.0.113.10',
            'mailcow_server_ipv6' => '2001:db8::10',
            'mailcow_smtp_tlsa_value' => '3 1 1 f76d9dbf45ac53a00b97b3bd64bec7dcb595626f40bab1c928dbfea56ab405ec',
            'mailcow_tenant_reply_local_part' => 'reply',
            'mailcow_tenant_catch_all_enabled' => '1',
            'mailcow_tenant_local_parts' => 'reply',
        ]);

        $response->assertRedirect(route('admin.settings.integrations'));

        $this->assertTrue((bool) Setting::get('services.mailcow.provisioning.enabled'));
        $this->assertSame('https://ms01.gyms.software', Setting::get('services.mailcow.provisioning.base_url'));
        $this->assertSame('mailcow-api-key', Setting::get('services.mailcow.provisioning.api_key'));
        $this->assertSame('ms01.gyms.software', Setting::get('services.mailcow.provisioning.mx_host'));
        $this->assertSame('203.0.113.10', Setting::get('services.mailcow.provisioning.server_ipv4'));
        $this->assertSame('2001:db8::10', Setting::get('services.mailcow.provisioning.server_ipv6'));
        $this->assertSame('3 1 1 f76d9dbf45ac53a00b97b3bd64bec7dcb595626f40bab1c928dbfea56ab405ec', Setting::get('services.mailcow.provisioning.smtp_tlsa_value'));
        $this->assertSame('reply', Setting::get('services.mailcow.provisioning.reply_local_part'));
        $this->assertTrue((bool) Setting::get('services.mailcow.provisioning.catch_all_enabled'));
        $this->assertSame(['reply'], Setting::get('services.mailcow.provisioning.local_parts'));
        $this->assertSame('ms01.gyms.software', Setting::get('mail.mailcow.inbound.mx_host'));
    }

    public function test_integrations_page_shows_platform_mailcow_provision_button_and_dns_records(): void
    {
        Setting::set('mail.mailcow.inbound.platform_domain', 'gyms.software');
        Setting::set('mail.mailcow.inbound.mx_host', 'ms01.gyms.software');
        Setting::set('services.mailcow.provisioning.server_ipv4', '203.0.113.10');
        Setting::set('services.mailcow.provisioning.server_ipv6', '2001:db8::10');
        Setting::set('services.mailcow.provisioning.smtp_tlsa_value', '3 1 1 f76d9dbf45ac53a00b97b3bd64bec7dcb595626f40bab1c928dbfea56ab405ec');
        Setting::set('mail.mailcow.inbound.platform_provisioning', [
            'status' => 'provisioned',
            'domain' => 'gyms.software',
            'reply_mailbox' => 'reply@gyms.software',
            'catch_all_alias' => [
                'address' => '@gyms.software',
                'goto' => 'reply@gyms.software',
            ],
            'mx' => [
                'type' => 'MX',
                'name' => 'gyms.software',
                'value' => 'ms01.gyms.software',
                'priority' => 10,
            ],
            'dkim' => [
                'type' => 'TXT',
                'name' => 'dkim._domainkey.gyms.software',
                'value' => 'v=DKIM1; k=rsa; p=abc123',
            ],
            'dns_records' => [
                [
                    'type' => 'MX',
                    'name' => 'gyms.software',
                    'value' => 'ms01.gyms.software',
                    'priority' => 10,
                ],
                [
                    'type' => 'TXT',
                    'name' => 'gyms.software',
                    'value' => 'v=spf1 mx a -all',
                ],
                [
                    'type' => 'TXT',
                    'name' => '_dmarc.gyms.software',
                    'value' => 'v=DMARC1; p=reject; rua=mailto:mailauth-reports@gyms.software',
                ],
            ],
        ], 'json');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.settings.integrations'));

        $response->assertOk();
        $response->assertSee('Provision Platform Mailcow Inbox');
        $response->assertSee('reply@gyms.software');
        $response->assertSee('@gyms.software', false);
        $response->assertSee('ms01.gyms.software');
        $response->assertSee('dkim._domainkey.gyms.software');
        $response->assertSee('203.0.113.10');
        $response->assertSee('2001:db8::10');
        $response->assertSee('v=spf1 ip4:203.0.113.10 ip6:2001:db8::10 -all');
        $response->assertSee('_dmarc.gyms.software');
        $response->assertSee('/admin/settings/integrations/mailcow-platform/provision', false);
        $response->assertSee('Recheck Mailcow DNS');
        $response->assertSee('/admin/settings/integrations/mailcow-inbound/recheck-dns', false);
    }

    public function test_admin_can_recheck_mailcow_inbound_dns_from_integrations_page(): void
    {
        $this->app->bind(DnsRecordInspector::class, fn () => new class extends DnsRecordInspector
        {
            protected function lookupRecords(string $name, string $type): array
            {
                return match ([$name, $type]) {
                    ['gyms.software', 'MX'] => [[
                        'type' => 'MX',
                        'name' => $name,
                        'value' => 'ms01.gyms.software',
                        'priority' => 10,
                    ]],
                    ['gyms.software', 'TXT'] => [[
                        'type' => 'TXT',
                        'name' => $name,
                        'value' => 'v=spf1 mx a -all',
                    ]],
                    ['_dmarc.gyms.software', 'TXT'] => [[
                        'type' => 'TXT',
                        'name' => $name,
                        'value' => 'v=DMARC1; p=reject; rua=mailto:mailauth-reports@gyms.software',
                    ]],
                    default => [],
                };
            }
        });

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->post(route('admin.settings.integrations.mailcow-inbound.dns.recheck'), [
            'mailcow_inbound_platform_domain' => 'gyms.software',
            'mailcow_inbound_mx_host' => 'ms01.gyms.software',
            'mailcow_inbound_storage_path' => 'mailcow-inbound',
            'mailcow_inbound_webhook_secret' => 'webhook-secret',
            'mailcow_provisioning_enabled' => '1',
            'mailcow_api_base_url' => 'https://ms01.gyms.software',
            'mailcow_api_key' => 'mailcow-api-key',
            'mailcow_tenant_reply_local_part' => 'reply',
            'mailcow_tenant_catch_all_enabled' => '1',
            'mailcow_tenant_local_parts' => 'reply',
        ]);

        $response->assertRedirect(route('admin.settings.integrations'));
        $response->assertSessionHas('success', 'Mailcow DNS recheck complete: All expected Mailcow DNS records are published for gyms.software.');

        $this->assertSame('gyms.software', Setting::get('mail.mailcow.inbound.platform_domain'));
        $this->assertSame('ms01.gyms.software', Setting::get('mail.mailcow.inbound.mx_host'));
    }

    public function test_admin_can_provision_platform_mailcow_catch_all_from_integrations_page(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('services.mailcow.provisioning.local_parts', ['noreply']);
        config()->set('services.mailcow.provisioning.aliases', []);

        Setting::set('services.mailcow.provisioning.enabled', true, 'boolean');
        Setting::set('services.mailcow.provisioning.base_url', 'https://ms01.gyms.software');
        Setting::set('services.mailcow.provisioning.api_key', 'mailcow-api-key', 'encrypted');
        Setting::set('services.mailcow.provisioning.mx_host', 'ms01.gyms.software');
        Setting::set('services.mailcow.provisioning.server_ipv4', '203.0.113.10');
        Setting::set('services.mailcow.provisioning.smtp_tlsa_value', '3 1 1 f76d9dbf45ac53a00b97b3bd64bec7dcb595626f40bab1c928dbfea56ab405ec');
        Setting::set('services.mailcow.provisioning.reply_local_part', 'reply');
        Setting::set('services.mailcow.provisioning.catch_all_enabled', true, 'boolean');
        Setting::set('services.mailcow.provisioning.local_parts', ['reply'], 'json');
        Setting::set('mail.mailcow.inbound.platform_domain', 'gyms.software');
        Setting::set('mail.mailcow.inbound.mx_host', 'ms01.gyms.software');

        Http::fake([
            'https://ms01.gyms.software/api/v1/add/domain' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/edit/domain' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/add/mailbox' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/add/alias' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/get/dkim/gyms.software' => Http::response([
                'dkim_txt' => 'v=DKIM1; k=rsa; p=abc123',
            ], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->post('/admin/settings/integrations/mailcow-platform/provision');

        $response->assertRedirect(route('admin.settings.integrations'));

        $provisioning = Setting::get('mail.mailcow.inbound.platform_provisioning');
        $this->assertSame('provisioned', data_get($provisioning, 'status'));
        $this->assertSame('gyms.software', data_get($provisioning, 'domain'));
        $this->assertSame('reply@gyms.software', data_get($provisioning, 'reply_mailbox'));
        $this->assertSame('@gyms.software', data_get($provisioning, 'catch_all_alias.address'));
        $this->assertSame('reply@gyms.software', data_get($provisioning, 'catch_all_alias.goto'));
        $this->assertSame('ms01.gyms.software', data_get($provisioning, 'mx.value'));
        $this->assertContains('v=spf1 ip4:203.0.113.10 -all', array_column(data_get($provisioning, 'dns_records', []), 'value'));
        $this->assertNotContains('_25._tcp.ms01.gyms.software', array_column(data_get($provisioning, 'dns_records', []), 'name'));
        $this->assertNotContains('_submission._tcp.gyms.software', array_column(data_get($provisioning, 'dns_records', []), 'name'));
        $this->assertNotContains('autoconfig.gyms.software', array_column(data_get($provisioning, 'dns_records', []), 'name'));

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gyms.software/api/v1/add/domain'
                && $request['domain'] === 'gyms.software';
        });

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gyms.software/api/v1/add/mailbox'
                && $request['local_part'] === 'reply'
                && $request['domain'] === 'gyms.software';
        });

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gyms.software/api/v1/add/alias'
                && $request['address'] === '@gyms.software'
                && $request['goto'] === 'reply@gyms.software';
        });
    }

    public function test_admin_can_provision_platform_outbound_mailer_from_integrations_page(): void
    {
        config()->set('cluster.node_role', 'admin');

        Setting::set('services.mailcow.provisioning.enabled', true, 'boolean');
        Setting::set('services.mailcow.provisioning.base_url', 'https://ms01.gyms.software');
        Setting::set('services.mailcow.provisioning.api_key', 'mailcow-api-key', 'encrypted');
        Setting::set('services.mailcow.provisioning.mx_host', 'ms01.gyms.software');
        Setting::set('mail.mailcow.inbound.platform_domain', 'gyms.software');
        Setting::set('mail.mailcow.inbound.mx_host', 'ms01.gyms.software');

        Http::fake([
            'https://ms01.gyms.software/api/v1/add/domain' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/edit/domain' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/add/mailbox' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/edit/mailbox' => Http::response([['type' => 'success']], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $page = $this->actingAs($admin)->get(route('admin.settings.integrations'));

        $page->assertOk();
        $page->assertSee('Provision Platform Outbound Mailer');
        $page->assertSee('/admin/settings/integrations/mail-outbound/provision', false);

        $response = $this->actingAs($admin)->post(route('admin.settings.integrations.mail-outbound.provision'));

        $response->assertRedirect(route('admin.settings.integrations'));
        $response->assertSessionHas('success', 'Platform outbound Mailcow mailer provisioned for noreply@gyms.software.');

        $password = Setting::get('mail.mailers.mailcow.password');

        $this->assertIsString($password);
        $this->assertNotSame('', $password);
        $this->assertSame('mailcow', Setting::get('mail.platform_mailer'));
        $this->assertSame('noreply@gyms.software', Setting::get('mail_from_address'));
        $this->assertSame('Gyms Software', Setting::get('mail_from_name'));
        $this->assertSame('ms01.gyms.software', Setting::get('mail.mailers.mailcow.host'));
        $this->assertSame(587, Setting::get('mail.mailers.mailcow.port'));
        $this->assertSame('noreply@gyms.software', Setting::get('mail.mailers.mailcow.username'));
        $this->assertSame('smtp', Setting::get('mail.mailers.mailcow.scheme'));
        $this->assertSame(60, Setting::get('mail.mailers.mailcow.timeout'));
        $this->assertSame('gyms.software', Setting::get('mail.mailers.mailcow.local_domain'));
        $this->assertSame('mailcow', config('mail.mailers.cluster_relay.admin_mailer'));
        $this->assertSame('ms01.gyms.software', config('mail.mailers.mailcow.host'));
        $this->assertSame('noreply@gyms.software', config('mail.mailers.mailcow.username'));
        $this->assertSame($password, config('mail.mailers.mailcow.password'));

        $provisioning = Setting::get('mail.mailcow.outbound.platform_provisioning');
        $this->assertSame('provisioned', data_get($provisioning, 'status'));
        $this->assertSame('gyms.software', data_get($provisioning, 'domain'));
        $this->assertSame('noreply@gyms.software', data_get($provisioning, 'mailbox'));
        $this->assertSame('ms01.gyms.software', data_get($provisioning, 'smtp.host'));

        Http::assertSent(function (HttpClientRequest $request) use ($password): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gyms.software/api/v1/add/mailbox'
                && $request['local_part'] === 'noreply'
                && $request['domain'] === 'gyms.software'
                && $request['password'] === $password
                && $request['password2'] === $password;
        });

        Http::assertSent(function (HttpClientRequest $request) use ($password): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gyms.software/api/v1/edit/mailbox'
                && $request['items'] === ['noreply@gyms.software']
                && $request['attr']['password'] === $password
                && $request['attr']['password2'] === $password;
        });
    }
}
