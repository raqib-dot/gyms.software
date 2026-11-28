<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Setting;
use App\Models\User;
use App\Services\GoCardlessPartnerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use Tests\TestCase;

class InternalGoCardlessSettingsSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_node_internal_endpoint_persists_partner_settings_to_database(): void
    {
        config()->set('cluster.node_role', 'client');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/config/gocardless/sync', [
                'settings' => [
                    'services.gocardless.partner_client_id' => 'gc_partner_client_db',
                    'services.gocardless.partner_client_secret' => 'gc_partner_secret_db',
                    'services.gocardless.partner_scope' => 'read_write',
                    'services.gocardless.webhook_secret' => 'whsec_db',
                    'services.gocardless.authorize_base_sandbox' => 'https://connect-sandbox.gocardless.com/oauth/authorize',
                    'services.gocardless.authorize_base_live' => 'https://connect.gocardless.com/oauth/authorize',
                    'services.gocardless.access_token_url_sandbox' => 'https://connect-sandbox.gocardless.com/oauth/access_token',
                    'services.gocardless.access_token_url_live' => 'https://connect.gocardless.com/oauth/access_token',
                    'services.gocardless.app_fees_enabled' => '1',
                    'services.gocardless.app_fee_percent' => '2.5',
                    'services.gocardless.app_fee_fixed_minor' => '10',
                    'services.gocardless.app_fee_max_minor' => '500',
                    'services.gocardless.success_plus_enabled' => '1',
                    'services.gocardless.protect_plus_enabled' => '1',
                    'services.gocardless.protect_plus_mandate_verify' => 'minimum',
                    'services.gocardless.outbound_payments_enabled' => '1',
                ],
            ]);

        $response->assertOk()->assertJson(['success' => true]);

        $this->assertSame('gc_partner_client_db', Setting::get('services.gocardless.partner_client_id'));
        $this->assertSame('gc_partner_secret_db', Setting::get('services.gocardless.partner_client_secret'));
        $this->assertSame('whsec_db', Setting::get('services.gocardless.webhook_secret'));
        $this->assertSame('1', Setting::get('services.gocardless.app_fees_enabled'));
        $this->assertSame('2.5', Setting::get('services.gocardless.app_fee_percent'));
        $this->assertSame('10', Setting::get('services.gocardless.app_fee_fixed_minor'));
        $this->assertSame('500', Setting::get('services.gocardless.app_fee_max_minor'));
        $this->assertSame('1', Setting::get('services.gocardless.success_plus_enabled'));
        $this->assertSame('1', Setting::get('services.gocardless.protect_plus_enabled'));
        $this->assertSame('minimum', Setting::get('services.gocardless.protect_plus_mandate_verify'));
        $this->assertSame('1', Setting::get('services.gocardless.outbound_payments_enabled'));
        $this->assertSame('encrypted', (string) Setting::query()->where('key', 'services.gocardless.partner_client_secret')->value('type'));
        $this->assertSame('encrypted', (string) Setting::query()->where('key', 'services.gocardless.webhook_secret')->value('type'));
    }

    public function test_admin_node_rejects_client_settings_sync_endpoint(): void
    {
        config()->set('cluster.node_role', 'admin');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/config/gocardless/sync', [
                'settings' => [
                    'services.gocardless.partner_client_id' => 'gc_partner_client_db',
                ],
            ]);

        $response->assertStatus(400);
    }

    public function test_client_sync_endpoint_bootstraps_billing_storage_when_missing(): void
    {
        config()->set('cluster.node_role', 'client');

        Schema::dropIfExists('gym_payment_connections');
        Schema::dropIfExists('member_billing_profiles');
        Schema::dropIfExists('billing_intents');
        // storageReady memoizes "yes" per process; the setup above may already
        // have asked, so the drop must forget that answer.
        GymPaymentConnection::flushStorageReadyMemo();
        MemberBillingProfile::flushStorageReadyMemo();

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/config/gocardless/sync', [
                'settings' => [
                    'services.gocardless.partner_client_id' => 'gc_partner_client_db',
                    'services.gocardless.partner_client_secret' => 'gc_partner_secret_db',
                    'services.gocardless.partner_scope' => 'read_write',
                    'services.gocardless.webhook_secret' => 'whsec_db',
                    'services.gocardless.authorize_base_sandbox' => 'https://connect-sandbox.gocardless.com/oauth/authorize',
                    'services.gocardless.authorize_base_live' => 'https://connect.gocardless.com/oauth/authorize',
                    'services.gocardless.access_token_url_sandbox' => 'https://connect-sandbox.gocardless.com/oauth/access_token',
                    'services.gocardless.access_token_url_live' => 'https://connect.gocardless.com/oauth/access_token',
                    'services.gocardless.app_fees_enabled' => '1',
                    'services.gocardless.success_plus_enabled' => '1',
                    'services.gocardless.protect_plus_enabled' => '1',
                    'services.gocardless.outbound_payments_enabled' => '1',
                ],
            ]);

        $response->assertOk()->assertJson([
            'success' => true,
            'storage_ready' => true,
        ]);

        $this->assertTrue(Schema::hasTable('gym_payment_connections'));
        $this->assertTrue(Schema::hasTable('member_billing_profiles'));
        $this->assertTrue(Schema::hasTable('billing_intents'));
    }

    public function test_admin_node_internal_endpoint_returns_partner_settings_for_clients_to_pull(): void
    {
        config()->set('cluster.node_role', 'admin');

        Setting::set('services.gocardless.partner_client_id', 'gc_partner_client_admin', 'string');
        Setting::set('services.gocardless.partner_client_secret', 'gc_partner_secret_admin', 'encrypted');
        Setting::set('services.gocardless.partner_scope', 'read_write', 'string');
        Setting::set('services.gocardless.webhook_secret', 'whsec_admin', 'encrypted');
        Setting::set('services.gocardless.authorize_base_sandbox', 'https://connect-sandbox.gocardless.com/oauth/authorize', 'string');
        Setting::set('services.gocardless.authorize_base_live', 'https://connect.gocardless.com/oauth/authorize', 'string');
        Setting::set('services.gocardless.access_token_url_sandbox', 'https://connect-sandbox.gocardless.com/oauth/access_token', 'string');
        Setting::set('services.gocardless.access_token_url_live', 'https://connect.gocardless.com/oauth/access_token', 'string');
        Setting::set('services.gocardless.app_fees_enabled', '1', 'string');
        Setting::set('services.gocardless.app_fee_percent', '2.5', 'string');
        Setting::set('services.gocardless.app_fee_fixed_minor', '10', 'string');
        Setting::set('services.gocardless.app_fee_max_minor', '500', 'string');
        Setting::set('services.gocardless.success_plus_enabled', '1', 'string');
        Setting::set('services.gocardless.protect_plus_enabled', '1', 'string');
        Setting::set('services.gocardless.protect_plus_mandate_verify', 'minimum', 'string');
        Setting::set('services.gocardless.outbound_payments_enabled', '1', 'string');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/gocardless');

        $response->assertOk()->assertJson([
            'success' => true,
            'settings' => [
                'services.gocardless.partner_client_id' => 'gc_partner_client_admin',
                'services.gocardless.partner_client_secret' => 'gc_partner_secret_admin',
                'services.gocardless.partner_scope' => 'read_write',
                'services.gocardless.webhook_secret' => 'whsec_admin',
                'services.gocardless.authorize_base_sandbox' => 'https://connect-sandbox.gocardless.com/oauth/authorize',
                'services.gocardless.authorize_base_live' => 'https://connect.gocardless.com/oauth/authorize',
                'services.gocardless.access_token_url_sandbox' => 'https://connect-sandbox.gocardless.com/oauth/access_token',
                'services.gocardless.access_token_url_live' => 'https://connect.gocardless.com/oauth/access_token',
                'services.gocardless.app_fees_enabled' => '1',
                'services.gocardless.app_fee_percent' => '2.5',
                'services.gocardless.app_fee_fixed_minor' => '10',
                'services.gocardless.app_fee_max_minor' => '500',
                'services.gocardless.success_plus_enabled' => '1',
                'services.gocardless.protect_plus_enabled' => '1',
                'services.gocardless.protect_plus_mandate_verify' => 'minimum',
                'services.gocardless.outbound_payments_enabled' => '1',
            ],
        ]);
    }

    public function test_admin_partner_settings_endpoint_does_not_fall_back_to_runtime_config_when_db_row_missing(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('services.gocardless.partner_client_id', 'env_only_partner_client');
        config()->set('services.gocardless.partner_client_secret', 'env_only_partner_secret');
        config()->set('services.gocardless.webhook_secret', 'env_only_whsec');

        Setting::query()->whereIn('key', [
            'services.gocardless.partner_client_id',
            'services.gocardless.partner_client_secret',
            'services.gocardless.webhook_secret',
        ])->delete();

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/gocardless');

        $response->assertOk()->assertJson([
            'success' => true,
            'settings' => [
                'services.gocardless.partner_client_id' => '',
                'services.gocardless.partner_client_secret' => '',
                'services.gocardless.webhook_secret' => '',
            ],
        ]);
    }

    public function test_client_node_cannot_request_admin_partner_settings_endpoint(): void
    {
        config()->set('cluster.node_role', 'client');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/gocardless');

        $response->assertStatus(403);
    }

    public function test_client_node_connections_summary_returns_connected_rows(): void
    {
        config()->set('cluster.node_role', 'client');

        $gym = Gym::factory()->create([
            'name' => 'Client Node Gym',
            'slug' => 'client-node-gym',
            'settings' => [],
        ]);
        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Owner One',
            'email' => 'owner@example.test',
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acc_1',
            'provider_organisation_id' => 'org_1',
            'provider_creditor_id' => 'cr_1',
            'access_token' => 'token_1',
            'connected_at' => now()->subHour(),
            'last_verified_at' => now()->subMinutes(10),
        ]);

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/billing/gocardless/connections-summary');

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'rows' => [
                    [
                        'gym_uuid' => (string) $gym->uuid,
                        'gym_name' => 'Client Node Gym',
                        'gym_slug' => 'client-node-gym',
                        'status' => 'healthy',
                    ],
                ],
            ]);
    }

    public function test_client_node_connections_summary_ignores_legacy_token_only_rows(): void
    {
        config()->set('cluster.node_role', 'client');

        Gym::factory()->create([
            'name' => 'Legacy Token Gym',
            'slug' => 'legacy-token-gym',
            'settings' => [
                'integrations' => [
                    'gocardless' => [
                        'access_token' => 'legacy-token-only',
                    ],
                ],
            ],
        ]);

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/billing/gocardless/connections-summary');

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'rows' => [],
            ]);
    }

    public function test_admin_node_rejects_client_connections_summary_endpoint(): void
    {
        config()->set('cluster.node_role', 'admin');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/billing/gocardless/connections-summary');

        $response->assertStatus(400);
    }

    public function test_client_disconnect_endpoint_delegates_to_partner_service(): void
    {
        config()->set('cluster.node_role', 'client');

        $gym = Gym::factory()->create();

        $this->mock(GoCardlessPartnerService::class, function (MockInterface $mock) use ($gym): void {
            $mock->shouldReceive('disconnect')
                ->once()
                ->withArgs(fn (Gym $passedGym): bool => (int) $passedGym->id === (int) $gym->id);
        });

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/billing/gocardless/disconnect', [
                'gym_uuid' => (string) $gym->uuid,
            ]);

        $response->assertOk()->assertJson([
            'success' => true,
            'gym_uuid' => (string) $gym->uuid,
        ]);
    }
}
