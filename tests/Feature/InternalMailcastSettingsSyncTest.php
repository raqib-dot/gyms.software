<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InternalMailcastSettingsSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_node_internal_endpoint_persists_mailcast_settings_to_database(): void
    {
        config()->set('cluster.node_role', 'client');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/config/mailcast/sync', [
                'settings' => [
                    'services.mailcast.enabled' => '1',
                    'services.mailcast.base_url' => 'https://mailcast.example.test/',
                    'services.mailcast.api_token' => 'mailcast-platform-token',
                    'services.mailcast.timeout' => '22',
                ],
            ]);

        $response->assertOk()->assertJson([
            'success' => true,
        ]);

        $this->assertTrue((bool) Setting::get('services.mailcast.enabled'));
        $this->assertSame('https://mailcast.example.test', Setting::get('services.mailcast.base_url'));
        $this->assertSame('mailcast-platform-token', Setting::get('services.mailcast.api_token'));
        $this->assertSame(22, Setting::get('services.mailcast.timeout'));
        $this->assertSame('boolean', (string) Setting::query()->where('key', 'services.mailcast.enabled')->value('type'));
        $this->assertSame('encrypted', (string) Setting::query()->where('key', 'services.mailcast.api_token')->value('type'));
        $this->assertSame('integer', (string) Setting::query()->where('key', 'services.mailcast.timeout')->value('type'));
    }

    public function test_admin_node_rejects_client_mailcast_sync_endpoint(): void
    {
        config()->set('cluster.node_role', 'admin');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/config/mailcast/sync', [
                'settings' => [
                    'services.mailcast.enabled' => '1',
                ],
            ]);

        $response->assertStatus(400);
    }

    public function test_admin_node_internal_endpoint_returns_mailcast_settings_for_clients_to_pull(): void
    {
        config()->set('cluster.node_role', 'admin');

        Setting::set('services.mailcast.enabled', true, 'boolean');
        Setting::set('services.mailcast.base_url', 'https://mailcast.admin.test');
        Setting::set('services.mailcast.api_token', 'admin-mailcast-token', 'encrypted');
        Setting::set('services.mailcast.timeout', 28, 'integer');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/mailcast');

        $response->assertOk()->assertJson([
            'success' => true,
            'settings' => [
                'services.mailcast.enabled' => '1',
                'services.mailcast.base_url' => 'https://mailcast.admin.test',
                'services.mailcast.api_token' => 'admin-mailcast-token',
                'services.mailcast.timeout' => '28',
            ],
        ]);
    }

    public function test_admin_mailcast_settings_endpoint_falls_back_to_runtime_config_when_db_rows_are_missing(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('services.mailcast.enabled', true);
        config()->set('services.mailcast.base_url', 'https://mailcast.env.test');
        config()->set('services.mailcast.api_token', 'env-mailcast-token');
        config()->set('services.mailcast.timeout', 30);

        Setting::query()->whereIn('key', [
            'services.mailcast.enabled',
            'services.mailcast.base_url',
            'services.mailcast.api_token',
            'services.mailcast.timeout',
        ])->delete();

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/mailcast');

        $response->assertOk()->assertJson([
            'success' => true,
            'settings' => [
                'services.mailcast.enabled' => '1',
                'services.mailcast.base_url' => 'https://mailcast.env.test',
                'services.mailcast.api_token' => 'env-mailcast-token',
                'services.mailcast.timeout' => '30',
            ],
        ]);
    }

    public function test_client_node_cannot_request_admin_mailcast_settings_endpoint(): void
    {
        config()->set('cluster.node_role', 'client');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/mailcast');

        $response->assertStatus(403);
    }
}
