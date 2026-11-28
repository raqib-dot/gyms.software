<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Setting;
use App\Services\ServerConnector;
use App\Services\StripePartnerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class InternalStripeConnectSettingsSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_node_internal_endpoint_persists_partner_settings_to_database(): void
    {
        config()->set('cluster.node_role', 'client');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/config/stripe-connect/sync', [
                'settings' => [
                    'services.stripe_connect.enabled' => '1',
                    'services.stripe_connect.partner_client_id' => 'ca_client_123',
                    'services.stripe_connect.partner_client_secret' => 'shhh_stripe_partner_secret',
                    'services.stripe_connect.partner_scope' => 'read_write',
                    'services.stripe_connect.authorize_base_sandbox' => 'https://connect.stripe.sandbox/oauth/authorize',
                    'services.stripe_connect.authorize_base_live' => 'https://connect.stripe.com/oauth/authorize',
                    'services.stripe_connect.token_url_sandbox' => 'https://connect.stripe.sandbox/oauth/token',
                    'services.stripe_connect.token_url_live' => 'https://connect.stripe.com/oauth/token',
                    'services.stripe_connect.webhook_secret_sandbox' => 'whsec_sandbox',
                    'services.stripe_connect.webhook_secret_live' => 'whsec_live',
                ],
            ]);

        $response->assertOk()->assertJson([
            'success' => true,
        ]);

        $this->assertSame('1', Setting::get('services.stripe_connect.enabled'));
        $this->assertSame('ca_client_123', Setting::get('services.stripe_connect.partner_client_id'));
        $this->assertSame('shhh_stripe_partner_secret', Setting::get('services.stripe_connect.partner_client_secret'));
        $this->assertSame('read_write', Setting::get('services.stripe_connect.partner_scope'));
        $this->assertSame('https://connect.stripe.sandbox/oauth/authorize', Setting::get('services.stripe_connect.authorize_base_sandbox'));
        $this->assertSame('https://connect.stripe.com/oauth/authorize', Setting::get('services.stripe_connect.authorize_base_live'));
        $this->assertSame('https://connect.stripe.sandbox/oauth/token', Setting::get('services.stripe_connect.token_url_sandbox'));
        $this->assertSame('https://connect.stripe.com/oauth/token', Setting::get('services.stripe_connect.token_url_live'));
        $this->assertSame('whsec_sandbox', Setting::get('services.stripe_connect.webhook_secret_sandbox'));
        $this->assertSame('whsec_live', Setting::get('services.stripe_connect.webhook_secret_live'));
        $this->assertSame('encrypted', (string) Setting::query()->where('key', 'services.stripe_connect.partner_client_secret')->value('type'));
        $this->assertSame('encrypted', (string) Setting::query()->where('key', 'services.stripe_connect.webhook_secret_sandbox')->value('type'));
        $this->assertSame('encrypted', (string) Setting::query()->where('key', 'services.stripe_connect.webhook_secret_live')->value('type'));
    }

    public function test_admin_node_rejects_client_settings_sync_endpoint(): void
    {
        config()->set('cluster.node_role', 'admin');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/config/stripe-connect/sync', [
                'settings' => [
                    'services.stripe_connect.partner_client_id' => 'ca_client_123',
                ],
            ]);

        $response->assertStatus(400);
    }

    public function test_admin_node_internal_endpoint_returns_partner_settings_for_clients_to_pull(): void
    {
        config()->set('cluster.node_role', 'admin');

        Setting::set('services.stripe_connect.enabled', '1', 'string');
        Setting::set('services.stripe_connect.partner_client_id', 'ca_admin_123', 'string');
        Setting::set('services.stripe_connect.partner_client_secret', 'secret_admin_123', 'encrypted');
        Setting::set('services.stripe_connect.partner_scope', 'read_write', 'string');
        Setting::set('services.stripe_connect.authorize_base_sandbox', 'https://connect.stripe.sandbox/oauth/authorize', 'string');
        Setting::set('services.stripe_connect.authorize_base_live', 'https://connect.stripe.com/oauth/authorize', 'string');
        Setting::set('services.stripe_connect.token_url_sandbox', 'https://connect.stripe.sandbox/oauth/token', 'string');
        Setting::set('services.stripe_connect.token_url_live', 'https://connect.stripe.com/oauth/token', 'string');
        Setting::set('services.stripe_connect.webhook_secret_sandbox', 'whsec_sandbox_admin', 'encrypted');
        Setting::set('services.stripe_connect.webhook_secret_live', 'whsec_live_admin', 'encrypted');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/stripe-connect');

        $response->assertOk()->assertJson([
            'success' => true,
            'settings' => [
                'services.stripe_connect.enabled' => '1',
                'services.stripe_connect.partner_client_id' => 'ca_admin_123',
                'services.stripe_connect.partner_client_secret' => 'secret_admin_123',
                'services.stripe_connect.partner_scope' => 'read_write',
                'services.stripe_connect.authorize_base_sandbox' => 'https://connect.stripe.sandbox/oauth/authorize',
                'services.stripe_connect.authorize_base_live' => 'https://connect.stripe.com/oauth/authorize',
                'services.stripe_connect.token_url_sandbox' => 'https://connect.stripe.sandbox/oauth/token',
                'services.stripe_connect.token_url_live' => 'https://connect.stripe.com/oauth/token',
                'services.stripe_connect.webhook_secret_sandbox' => 'whsec_sandbox_admin',
                'services.stripe_connect.webhook_secret_live' => 'whsec_live_admin',
            ],
        ]);
    }

    public function test_admin_partner_settings_endpoint_does_not_fall_back_to_runtime_config_when_db_rows_missing(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('services.stripe_connect.enabled', true);
        config()->set('services.stripe_connect.partner_client_id', 'env_only_client_id');
        config()->set('services.stripe_connect.partner_client_secret', 'env_only_client_secret');
        config()->set('services.stripe_connect.webhook_secret_sandbox', 'env_only_whsec_sandbox');

        Setting::query()->whereIn('key', [
            'services.stripe_connect.enabled',
            'services.stripe_connect.partner_client_id',
            'services.stripe_connect.partner_client_secret',
            'services.stripe_connect.webhook_secret_sandbox',
        ])->delete();

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/stripe-connect');

        $response->assertOk()->assertJson([
            'success' => true,
            'settings' => [
                'services.stripe_connect.enabled' => '0',
                'services.stripe_connect.partner_client_id' => '',
                'services.stripe_connect.partner_client_secret' => '',
                'services.stripe_connect.webhook_secret_sandbox' => '',
            ],
        ]);
    }

    public function test_client_node_cannot_request_admin_partner_settings_endpoint(): void
    {
        config()->set('cluster.node_role', 'client');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/stripe-connect');

        $response->assertStatus(403);
    }

    public function test_client_runtime_status_does_not_fallback_to_env_values_when_db_rows_are_missing(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('services.stripe_connect.enabled', true);
        config()->set('services.stripe_connect.partner_client_id', 'env_only_client_id');
        config()->set('services.stripe_connect.partner_client_secret', 'env_only_client_secret');

        $this->assertFalse(Setting::query()->where('key', 'services.stripe_connect.partner_client_id')->exists());

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->andThrow(new \RuntimeException('admin unreachable'));
        $this->app->instance(ServerConnector::class, $connector);

        $service = $this->app->make(StripePartnerService::class);
        $status = $service->configurationStatus();

        $this->assertFalse((bool) ($status['oauth_ready'] ?? false));
        $this->assertSame('', (string) data_get($status, 'values.partner_client_id', ''));
        $this->assertContains('Partner OAuth client ID', (array) ($status['oauth_missing'] ?? []));
    }

    public function test_client_node_persists_the_platform_fee_sent_with_the_partner_settings(): void
    {
        config()->set('cluster.node_role', 'client');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/config/stripe-connect/sync', [
                'settings' => [
                    'services.stripe_connect.enabled' => '1',
                    'services.stripe_connect.partner_client_id' => 'ca_client_123',
                    'services.stripe_connect.partner_client_secret' => 'shhh_stripe_partner_secret',
                    'services.stripe_connect.authorize_base_sandbox' => 'https://connect.stripe.com/oauth/authorize',
                    'services.stripe_connect.authorize_base_live' => 'https://connect.stripe.com/oauth/authorize',
                    'services.stripe_connect.token_url_sandbox' => 'https://connect.stripe.com/oauth/token',
                    'services.stripe_connect.token_url_live' => 'https://connect.stripe.com/oauth/token',
                    'services.stripe_accounts.application_fee_enabled' => '1',
                    'services.stripe_accounts.application_fee_percent' => '2.5',
                    'services.stripe_accounts.application_fee_fixed_minor' => '20',
                    'services.stripe_accounts.application_fee_max_minor' => '300',
                    'services.stripe_accounts.application_fee_own_accounts' => '1',
                ],
            ]);

        $response->assertOk()->assertJson(['success' => true]);

        $this->assertSame('1', Setting::get('services.stripe_accounts.application_fee_enabled'));
        $this->assertSame('2.5', Setting::get('services.stripe_accounts.application_fee_percent'));
        $this->assertSame('20', Setting::get('services.stripe_accounts.application_fee_fixed_minor'));
        $this->assertSame('300', Setting::get('services.stripe_accounts.application_fee_max_minor'));
        $this->assertSame('1', Setting::get('services.stripe_accounts.application_fee_own_accounts'));

        // What this request put into config is what the next charge reads.
        $this->assertSame('1', config('services.stripe_accounts.application_fee_enabled'));
        $this->assertSame('2.5', config('services.stripe_accounts.application_fee_percent'));
    }

    public function test_a_sync_without_the_platform_fee_leaves_this_nodes_fee_alone(): void
    {
        config()->set('cluster.node_role', 'client');

        Setting::set('services.stripe_accounts.application_fee_enabled', '1', 'string');
        Setting::set('services.stripe_accounts.application_fee_percent', '3', 'string');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/config/stripe-connect/sync', [
                'settings' => [
                    'services.stripe_connect.enabled' => '1',
                    'services.stripe_connect.partner_client_id' => 'ca_client_123',
                    'services.stripe_connect.partner_client_secret' => 'shhh_stripe_partner_secret',
                ],
            ]);

        $response->assertOk()->assertJson(['success' => true]);

        $this->assertSame('1', Setting::get('services.stripe_accounts.application_fee_enabled'));
        $this->assertSame('3', Setting::get('services.stripe_accounts.application_fee_percent'));
    }

    public function test_admin_node_serves_the_platform_fee_with_the_partner_settings(): void
    {
        config()->set('cluster.node_role', 'admin');

        Setting::set('services.stripe_connect.partner_client_id', 'ca_partner', 'string');
        Setting::set('services.stripe_accounts.application_fee_enabled', '1', 'string');
        Setting::set('services.stripe_accounts.application_fee_percent', '2.5', 'string');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/stripe-connect');

        $response->assertOk();

        $settings = (array) $response->json('settings');
        $this->assertSame('1', $settings['services.stripe_accounts.application_fee_enabled'] ?? null);
        $this->assertSame('2.5', $settings['services.stripe_accounts.application_fee_percent'] ?? null);
        $this->assertSame('0', $settings['services.stripe_accounts.application_fee_fixed_minor'] ?? null);
        $this->assertSame('ca_partner', $settings['services.stripe_connect.partner_client_id'] ?? null);
    }
}

