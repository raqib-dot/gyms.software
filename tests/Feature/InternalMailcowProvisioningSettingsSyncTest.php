<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InternalMailcowProvisioningSettingsSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_node_internal_endpoint_persists_mailcow_provisioning_settings_to_database(): void
    {
        config()->set('cluster.node_role', 'client');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/config/mailcow-provisioning/sync', [
                'settings' => [
                    'services.mailcow.provisioning.enabled' => '1',
                    'services.mailcow.provisioning.base_url' => 'https://ms01.gyms.software/',
                    'services.mailcow.provisioning.api_key' => 'mailcow-admin-api-key',
                    'services.mailcow.provisioning.mx_host' => 'ms01.gyms.software',
                    'services.mailcow.provisioning.server_ipv4' => '203.0.113.10',
                    'services.mailcow.provisioning.server_ipv6' => '2001:db8::10',
                    'services.mailcow.provisioning.smtp_tlsa_value' => '3 1 1 abc123',
                    'services.mailcow.provisioning.reply_local_part' => 'reply',
                    'services.mailcow.provisioning.catch_all_enabled' => '1',
                    'services.mailcow.provisioning.local_parts' => ['reply', 'hello'],
                ],
            ]);

        $response->assertOk()->assertJson([
            'success' => true,
        ]);

        $this->assertTrue((bool) Setting::get('services.mailcow.provisioning.enabled'));
        $this->assertSame('https://ms01.gyms.software', Setting::get('services.mailcow.provisioning.base_url'));
        $this->assertSame('mailcow-admin-api-key', Setting::get('services.mailcow.provisioning.api_key'));
        $this->assertSame('ms01.gyms.software', Setting::get('services.mailcow.provisioning.mx_host'));
        $this->assertSame('203.0.113.10', Setting::get('services.mailcow.provisioning.server_ipv4'));
        $this->assertSame('2001:db8::10', Setting::get('services.mailcow.provisioning.server_ipv6'));
        $this->assertSame('3 1 1 abc123', Setting::get('services.mailcow.provisioning.smtp_tlsa_value'));
        $this->assertSame('reply', Setting::get('services.mailcow.provisioning.reply_local_part'));
        $this->assertTrue((bool) Setting::get('services.mailcow.provisioning.catch_all_enabled'));
        $this->assertSame(['reply', 'hello'], Setting::get('services.mailcow.provisioning.local_parts'));
        $this->assertSame('encrypted', (string) Setting::query()->where('key', 'services.mailcow.provisioning.api_key')->value('type'));
        $this->assertSame('json', (string) Setting::query()->where('key', 'services.mailcow.provisioning.local_parts')->value('type'));
    }

    public function test_admin_node_internal_endpoint_returns_mailcow_provisioning_settings_for_clients_to_pull(): void
    {
        config()->set('cluster.node_role', 'admin');

        Setting::set('services.mailcow.provisioning.enabled', true, 'boolean');
        Setting::set('services.mailcow.provisioning.base_url', 'https://ms01.gyms.software');
        Setting::set('services.mailcow.provisioning.api_key', 'mailcow-admin-api-key', 'encrypted');
        Setting::set('services.mailcow.provisioning.mx_host', 'ms01.gyms.software');
        Setting::set('services.mailcow.provisioning.server_ipv4', '203.0.113.10');
        Setting::set('services.mailcow.provisioning.server_ipv6', '2001:db8::10');
        Setting::set('services.mailcow.provisioning.smtp_tlsa_value', '3 1 1 abc123');
        Setting::set('services.mailcow.provisioning.reply_local_part', 'reply');
        Setting::set('services.mailcow.provisioning.catch_all_enabled', true, 'boolean');
        Setting::set('services.mailcow.provisioning.local_parts', ['reply', 'hello'], 'json');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/mailcow-provisioning');

        $response->assertOk()->assertJson([
            'success' => true,
            'settings' => [
                'services.mailcow.provisioning.enabled' => '1',
                'services.mailcow.provisioning.base_url' => 'https://ms01.gyms.software',
                'services.mailcow.provisioning.api_key' => 'mailcow-admin-api-key',
                'services.mailcow.provisioning.mx_host' => 'ms01.gyms.software',
                'services.mailcow.provisioning.server_ipv4' => '203.0.113.10',
                'services.mailcow.provisioning.server_ipv6' => '2001:db8::10',
                'services.mailcow.provisioning.smtp_tlsa_value' => '3 1 1 abc123',
                'services.mailcow.provisioning.reply_local_part' => 'reply',
                'services.mailcow.provisioning.catch_all_enabled' => '1',
                'services.mailcow.provisioning.local_parts' => ['reply', 'hello'],
            ],
        ]);
    }

    public function test_client_node_cannot_request_admin_mailcow_provisioning_settings_endpoint(): void
    {
        config()->set('cluster.node_role', 'client');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/mailcow-provisioning');

        $response->assertStatus(403);
    }
}
