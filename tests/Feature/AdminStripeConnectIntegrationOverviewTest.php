<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminStripeConnectIntegrationOverviewTest extends TestCase
{
    use RefreshDatabase;

    private ServerNode $adminNode;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');

        $this->adminNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin Node',
            'url' => 'https://gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.node_id', (string) $this->adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $this->adminNode->uuid);
        config()->set('app.url', (string) $this->adminNode->url);

        Setting::set('services.stripe_connect.enabled', '1', 'string');
        Setting::set('services.stripe_connect.partner_client_id', 'ca_partner_live', 'string');
        Setting::set('services.stripe_connect.partner_client_secret', 'partner_secret_live', 'encrypted');
        Setting::set('services.stripe_connect.partner_scope', 'read_write', 'string');
        Setting::set('services.stripe_connect.authorize_base_sandbox', 'https://connect.stripe.com/oauth/authorize', 'string');
        Setting::set('services.stripe_connect.authorize_base_live', 'https://connect.stripe.com/oauth/authorize', 'string');
        Setting::set('services.stripe_connect.token_url_sandbox', 'https://connect.stripe.com/oauth/token', 'string');
        Setting::set('services.stripe_connect.token_url_live', 'https://connect.stripe.com/oauth/token', 'string');
        Setting::set('services.stripe_connect.webhook_secret_sandbox', 'whsec_sandbox', 'encrypted');
        Setting::set('services.stripe_connect.webhook_secret_live', 'whsec_live', 'encrypted');
    }

    public function test_software_admin_can_view_stripe_partner_overview(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'settings' => [],
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Olivia Owner',
            'email' => 'olivia@example.test',
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_stripe_connected_1',
            'access_token' => 'stripe_access_token_1',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.billing.stripe-connect'));

        $response->assertOk();
        $response->assertSee('Stripe Partner Overview');
        $response->assertSee('Partner OAuth');
        $response->assertSee('Flex Fitness');
        $response->assertSee('Olivia Owner');
        $response->assertSee('acct_stripe_connected_1');
        $response->assertSee('/settings/integrations/stripe/connect/callback');
    }

    public function test_non_software_admin_cannot_view_stripe_partner_overview(): void
    {
        $owner = User::factory()->gymOwner()->create();

        $response = $this->actingAs($owner)->get(route('admin.billing.stripe-connect'));

        $response->assertForbidden();
    }

    public function test_stripe_partner_admin_surface_is_blocked_on_client_runtime(): void
    {
        config()->set('cluster.node_role', 'client');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->get(route('admin.billing.stripe-connect'));

        $response->assertStatus(409);
    }

    public function test_software_admin_can_update_platform_stripe_partner_settings_and_sync_to_client_nodes(): void
    {
        $clientNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'EU Client Node',
            'url' => 'https://eu-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('eu-token'),
            'api_token_encrypted' => encrypt('eu-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        Http::fake([
            'https://eu-node.example.test/api/internal/config/stripe-connect/sync*' => Http::response(['success' => true], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->put(route('admin.billing.stripe-connect.update'), [
            'enabled' => '1',
            'partner_client_id' => 'ca_partner_sync',
            'partner_client_secret' => 'partner_secret_sync',
            'partner_scope' => 'read_write',
            'authorize_base_sandbox' => 'https://connect.stripe.com/oauth/authorize',
            'authorize_base_live' => 'https://connect.stripe.com/oauth/authorize',
            'token_url_sandbox' => 'https://connect.stripe.com/oauth/token',
            'token_url_live' => 'https://connect.stripe.com/oauth/token',
            'webhook_secret_sandbox' => 'whsec_sync_sandbox',
            'webhook_secret_live' => 'whsec_sync_live',
        ]);

        $response->assertRedirect(route('admin.billing.stripe-connect'));
        $response->assertSessionHas('success');

        $this->assertSame('1', Setting::get('services.stripe_connect.enabled'));
        $this->assertSame('ca_partner_sync', Setting::get('services.stripe_connect.partner_client_id'));
        $this->assertSame('partner_secret_sync', Setting::get('services.stripe_connect.partner_client_secret'));
        $this->assertSame('whsec_sync_sandbox', Setting::get('services.stripe_connect.webhook_secret_sandbox'));
        $this->assertSame('whsec_sync_live', Setting::get('services.stripe_connect.webhook_secret_live'));

        Http::assertSent(function (HttpRequest $request) use ($clientNode): bool {
            if (!str_contains($request->url(), (string) $clientNode->url)) {
                return false;
            }

            if (!str_contains($request->url(), '/api/internal/config/stripe-connect/sync')) {
                return false;
            }

            $settings = (array) data_get($request->data(), 'settings', []);

            return ($settings['services.stripe_connect.enabled'] ?? null) === '1'
                && ($settings['services.stripe_connect.partner_client_id'] ?? null) === 'ca_partner_sync'
                && ($settings['services.stripe_connect.partner_client_secret'] ?? null) === 'partner_secret_sync'
                && ($settings['services.stripe_connect.webhook_secret_sandbox'] ?? null) === 'whsec_sync_sandbox'
                && ($settings['services.stripe_connect.webhook_secret_live'] ?? null) === 'whsec_sync_live';
        });
    }

    public function test_admin_can_run_stripe_oauth_partner_test_from_console(): void
    {
        Http::fake([
            // The probe now calls the authorize endpoint too, to catch accounts
            // where Standard OAuth is switched off.
            'https://connect.stripe.com/oauth/authorize*' => Http::response('<html>Stripe sign in</html>', 200),
            'https://connect.stripe.com/oauth/token' => Http::response([
                'error' => 'invalid_grant',
                'error_description' => 'No such grant',
            ], 400),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->post(route('admin.billing.stripe-connect.test'), [
            'environment' => 'sandbox',
            'probe' => 'oauth',
        ]);

        $response->assertRedirect(route('admin.billing.stripe-connect'));
        $response->assertSessionHas('success');

        Http::assertSent(fn (HttpRequest $request): bool =>
            $request->url() === 'https://connect.stripe.com/oauth/token'
        );
        Http::assertSent(fn (HttpRequest $request): bool =>
            str_starts_with($request->url(), 'https://connect.stripe.com/oauth/authorize')
        );
    }

    public function test_validate_uris_flags_a_node_url_missing_from_stripe(): void
    {
        $this->createClientNode('UK Manchester', 'https://uk-man-01.gyms.software');

        $missingUri = 'https://uk-man-01.gyms.software/settings/integrations/stripe/connect/callback';

        Http::fake(function (HttpRequest $request) use ($missingUri) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            if (($query['redirect_uri'] ?? '') === $missingUri) {
                // Real shape from connect.stripe.com: nested error object, not a flat code.
                return Http::response([
                    'error' => ['message' => 'The redirect_uri is not allowed by your application settings.'],
                ], 400);
            }

            return Http::response('<html>Stripe sign in</html>', 200);
        });

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->postJson(route('admin.billing.stripe-connect.test'), [
            'environment' => 'sandbox',
            'probe' => 'redirects',
        ]);

        $response->assertStatus(422);
        $response->assertJson(['success' => false]);
        $this->assertStringContainsString('1 of 2 redirect URIs are not in Stripe', (string) $response->json('message'));

        $byUri = collect($response->json('results'))->keyBy('uri');
        $this->assertSame('missing', $byUri[$missingUri]['status']);
        $this->assertSame(
            'registered',
            $byUri['https://gyms.software/settings/integrations/stripe/connect/callback']['status']
        );
    }

    public function test_validate_uris_passes_when_every_node_url_is_registered(): void
    {
        $this->createClientNode('UK London', 'https://uk-london-1.gyms.software');

        Http::fake([
            'https://connect.stripe.com/oauth/authorize*' => Http::response('<html>Stripe sign in</html>', 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->postJson(route('admin.billing.stripe-connect.test'), [
            'environment' => 'sandbox',
            'probe' => 'redirects',
        ]);

        $response->assertOk();
        $response->assertJson(['success' => true]);
        $this->assertStringContainsString('All 2 redirect URIs are registered', (string) $response->json('message'));

        Http::assertSentCount(2);
    }

    public function test_validate_uris_does_not_report_registered_when_stripe_gives_no_verdict(): void
    {
        // The authorize endpoint answers with an empty-bodied redirect before it
        // validates anything. Reading that as a pass green-ticked every URI.
        Http::fake([
            'https://connect.stripe.com/oauth/authorize*' => Http::response('', 302),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->postJson(route('admin.billing.stripe-connect.test'), [
            'environment' => 'sandbox',
            'probe' => 'redirects',
        ]);

        $response->assertStatus(422);
        $response->assertJson(['success' => false]);

        foreach ($response->json('results') as $result) {
            $this->assertNotSame('registered', $result['status']);
        }
    }

    private function createClientNode(string $name, string $url): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => $url,
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('client-token'),
            'api_token_encrypted' => encrypt('client-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
    }

    public function test_oauth_test_reports_standard_oauth_disabled_on_the_stripe_side(): void
    {
        Http::fake([
            // The authorize endpoint is the only one that reports the disabled state.
            'https://connect.stripe.com/oauth/authorize*' => Http::response([
                'error' => [
                    'message' => 'Standard OAuth is disabled for this Stripe Connect integration. If you own this integration, you can enable the Standard OAuth flow in the Connect Settings page in your dashboard.',
                ],
            ], 400),
            // The token endpoint answers normally in that state.
            'https://connect.stripe.com/oauth/token' => Http::response([
                'error' => 'invalid_grant',
                'error_description' => 'No such grant',
            ], 400),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->postJson(route('admin.billing.stripe-connect.test'), [
            'environment' => 'sandbox',
            'probe' => 'oauth',
        ]);

        $response->assertStatus(422);
        $response->assertJson(['success' => false]);
        $this->assertStringContainsString('Standard OAuth is switched off', (string) $response->json('message'));
        $this->assertStringContainsString('Onboarding options', (string) $response->json('message'));
    }

    public function test_validate_uris_reports_standard_oauth_disabled_instead_of_unknown_per_uri(): void
    {
        $this->createClientNode('UK Leeds', 'https://uk-leeds-01.gyms.software');

        Http::fake([
            'https://connect.stripe.com/oauth/authorize*' => Http::response([
                'error' => [
                    'message' => 'Standard OAuth is disabled for this Stripe Connect integration. If you own this integration, you can enable the Standard OAuth flow in the Connect Settings page in your dashboard.',
                ],
            ], 400),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->postJson(route('admin.billing.stripe-connect.test'), [
            'environment' => 'sandbox',
            'probe' => 'redirects',
        ]);

        $response->assertStatus(422);
        $response->assertJson(['success' => false]);
        $this->assertStringContainsString('Standard OAuth is switched off', (string) $response->json('message'));

        // One clear verdict, not a wall of per-URI unknowns.
        $this->assertSame([], $response->json('results'));
        Http::assertSentCount(1);
    }

    public function test_oauth_test_reports_disabled_partner_toggle_as_missing_requirement(): void
    {
        Setting::set('services.stripe_connect.enabled', '0', 'string');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->post(route('admin.billing.stripe-connect.test'), [
            'environment' => 'sandbox',
            'probe' => 'oauth',
        ]);

        $response->assertRedirect(route('admin.billing.stripe-connect'));
        $response->assertSessionHas('error');
        $this->assertStringContainsString(
            'Stripe Connect enabled',
            (string) session('error')
        );
    }

    public function test_admin_can_run_stripe_platform_api_test_from_console(): void
    {
        config()->set('services.stripe.secret', 'sk_test_platform_admin_probe_123');

        Http::fake([
            'https://api.stripe.com/v1/account' => Http::response([
                'id' => 'acct_platform_admin_probe_1',
                'charges_enabled' => true,
                'payouts_enabled' => true,
            ], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->post(route('admin.billing.stripe-connect.test'), [
            'environment' => 'sandbox',
            'probe' => 'platform',
        ]);

        $response->assertRedirect(route('admin.billing.stripe-connect'));
        $response->assertSessionHas('success');

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api.stripe.com/v1/account'
                && str_starts_with((string) ($request->header('Authorization')[0] ?? ''), 'Basic ');
        });
    }

    public function test_overview_includes_remote_node_stripe_connection_rows(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $clientNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'US Client Node',
            'url' => 'https://us-node.example.test',
            'region' => 'us-east',
            'api_token_hash' => bcrypt('us-token'),
            'api_token_encrypted' => encrypt('us-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gym = Gym::factory()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Remote Stripe Gym',
            'slug' => 'remote-stripe-gym',
            'server_node_id' => $clientNode->id,
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Remote Owner',
            'email' => 'remote-owner@example.test',
        ]);

        Http::fake([
            'https://us-node.example.test/api/internal/billing/stripe-connect/connections-summary*' => Http::response([
                'success' => true,
                'rows' => [
                    [
                        'gym_uuid' => (string) $gym->uuid,
                        'gym_name' => 'Remote Stripe Gym',
                        'gym_slug' => 'remote-stripe-gym',
                        'owner' => [
                            'name' => 'Remote Owner',
                            'email' => 'remote-owner@example.test',
                        ],
                        'connection' => [
                            'provider' => 'stripe',
                            'environment' => 'sandbox',
                            'status' => 'connected',
                            'provider_account_id' => 'acct_remote_truth',
                            'provider_organisation_id' => '',
                            'provider_creditor_id' => '',
                            'token_expires_at' => null,
                            'connected_at' => now()->subHour()->toIso8601String(),
                            'last_verified_at' => now()->subMinutes(5)->toIso8601String(),
                            'metadata' => [
                                'details_submitted' => true,
                                'charges_enabled' => true,
                                'payouts_enabled' => true,
                            ],
                        ],
                        'issues' => [],
                        'status' => 'healthy',
                        'verification' => [
                            'status' => 'connected',
                            'badge_label' => 'Connected',
                            'is_ready_for_payments' => true,
                            'message' => null,
                            'onboarding_url' => null,
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.billing.stripe-connect'));

        $response->assertOk();
        $response->assertSee('Remote Stripe Gym');
        $response->assertSee('Remote Owner');
        $response->assertSee('acct_remote_truth');
        $response->assertSee('US Client Node');
    }

    public function test_admin_can_disconnect_remote_stripe_connection_from_overview(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $clientNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'UK Client Node',
            'url' => 'https://uk-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('uk-token'),
            'api_token_encrypted' => encrypt('uk-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gym = Gym::factory()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Remote Disconnect Gym',
            'server_node_id' => $clientNode->id,
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_shadow_1',
            'access_token' => 'access_shadow_1',
            'refresh_token' => 'refresh_shadow_1',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
        ]);

        Http::fake([
            'https://uk-node.example.test/api/internal/billing/stripe-connect/disconnect*' => Http::response([
                'success' => true,
                'gym_uuid' => (string) $gym->uuid,
            ], 200),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.billing.stripe-connect.disconnect-gym'), [
            'gym_uuid' => (string) $gym->uuid,
        ]);

        $response->assertRedirect(route('admin.billing.stripe-connect'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('gym_payment_connections', [
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'status' => 'disconnected',
            'access_token' => null,
            'refresh_token' => null,
        ]);

        Http::assertSent(function (HttpRequest $request) use ($gym): bool {
            return $request->method() === 'POST'
                && str_contains($request->url(), '/api/internal/billing/stripe-connect/disconnect')
                && (string) ($request['gym_uuid'] ?? '') === (string) $gym->uuid;
        });
    }

    public function test_data_endpoint_returns_full_payload_without_secret_values(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $gym = Gym::factory()->create(['name' => 'Payload Gym', 'settings' => []]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_payload_1',
            'access_token' => 'token_payload_1',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => false,
            ],
        ]);

        \App\Models\AuditLog::query()->create([
            'gym_id' => null,
            'auditable_type' => 'App\\Models\\System',
            'auditable_id' => 0,
            'event' => 'stripe_connect_oauth',
            'new_values' => ['phase' => 'succeeded', 'gym_name' => 'Payload Gym'],
        ]);
        \App\Models\AuditLog::query()->create([
            'gym_id' => null,
            'auditable_type' => 'App\\Models\\System',
            'auditable_id' => 0,
            'event' => 'stripe_webhook',
            'new_values' => [
                'verification_status' => 'verified',
                'event_type' => 'invoice.paid',
                'response_status' => 200,
                'duration_ms' => 120,
            ],
        ]);

        $response = $this->actingAs($admin)->getJson(route('admin.billing.stripe-connect.data'));

        $response->assertOk();
        $response->assertJsonPath('stats.trackedGyms', 1);
        $response->assertJsonPath('stats.connectedGyms', 1);
        $response->assertJsonPath('stats.oauth.successRate', 100);
        $response->assertJsonPath('partner.secrets.partner_client_secret', true);
        $response->assertJsonPath('connections.0.gymName', 'Payload Gym');
        $response->assertJsonPath('connections.0.chargesEnabled', true);
        $response->assertJsonPath('connections.0.payoutsEnabled', false);
        $response->assertJsonPath('funnel.steps.3.count', 1);
        $response->assertJsonPath('funnel.steps.4.count', 0);
        $response->assertJsonPath('webhookHealth.total', 1);
        $response->assertJsonPath('webhookHealth.failed', 0);
        $response->assertJsonPath('recentEvents.0.title', 'Webhook delivered');

        // Secret values must never reach the page payload.
        $this->assertStringNotContainsString('partner_secret_live', $response->getContent());
        $this->assertStringNotContainsString('whsec_sandbox', $response->getContent());
        $this->assertStringNotContainsString('whsec_live', $response->getContent());
    }

    public function test_json_update_preserves_stored_secrets_when_fields_are_omitted(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->putJson(route('admin.billing.stripe-connect.update'), [
            'enabled' => '1',
            'partner_client_id' => 'ca_partner_updated',
            'partner_scope' => 'read_write',
            'authorize_base_sandbox' => 'https://connect.stripe.com/oauth/authorize',
            'authorize_base_live' => 'https://connect.stripe.com/oauth/authorize',
            'token_url_sandbox' => 'https://connect.stripe.com/oauth/token',
            'token_url_live' => 'https://connect.stripe.com/oauth/token',
        ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('partner.values.partner_client_id', 'ca_partner_updated');

        $this->assertSame('ca_partner_updated', Setting::get('services.stripe_connect.partner_client_id'));
        $this->assertSame('partner_secret_live', Setting::get('services.stripe_connect.partner_client_secret'));
        $this->assertSame('whsec_sandbox', Setting::get('services.stripe_connect.webhook_secret_sandbox'));
        $this->assertSame('whsec_live', Setting::get('services.stripe_connect.webhook_secret_live'));
    }

    public function test_stripe_webhook_without_secret_records_delivery_diagnostics(): void
    {
        config()->set('services.stripe.webhook_secret', '');

        $response = $this->post('/webhooks/stripe', [], ['Stripe-Signature' => 't=1,v1=bad']);

        $response->assertStatus(500);

        $log = \App\Models\AuditLog::query()->where('event', 'stripe_webhook')->first();
        $this->assertNotNull($log);
        $this->assertSame('missing_secret', data_get($log->new_values, 'verification_status'));
        $this->assertSame(500, (int) data_get($log->new_values, 'response_status'));
    }

    public function test_disconnect_is_blocked_when_source_node_uuid_does_not_match_gym_assignment(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $gym = Gym::factory()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Assignment Mismatch Gym',
            'server_node_id' => null,
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_mismatch_1',
            'access_token' => 'token_mismatch_1',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.billing.stripe-connect.disconnect-gym'), [
            'gym_uuid' => (string) $gym->uuid,
            'source_node_uuid' => (string) Str::uuid(),
        ]);

        $response->assertRedirect(route('admin.billing.stripe-connect'));
        $response->assertSessionHas('error');

        $this->assertDatabaseHas('gym_payment_connections', [
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'status' => 'connected',
            'provider_account_id' => 'acct_mismatch_1',
        ]);
    }

    public function test_overview_payload_carries_the_platform_fee(): void
    {
        Setting::set('services.stripe_accounts.application_fee_enabled', '1', 'string');
        Setting::set('services.stripe_accounts.application_fee_percent', '2.5', 'string');
        Setting::set('services.stripe_accounts.application_fee_fixed_minor', '20', 'string');
        Setting::set('services.stripe_accounts.application_fee_max_minor', '300', 'string');
        Setting::set('services.stripe_accounts.application_fee_own_accounts', '0', 'string');
        config([
            'services.stripe_accounts.application_fee_enabled' => '1',
            'services.stripe_accounts.application_fee_percent' => '2.5',
            'services.stripe_accounts.application_fee_fixed_minor' => '20',
            'services.stripe_accounts.application_fee_max_minor' => '300',
            'services.stripe_accounts.application_fee_own_accounts' => '0',
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->getJson(route('admin.billing.stripe-connect.data'));

        $response->assertOk();
        $response->assertJsonPath('applicationFee.enabled', true);
        $response->assertJsonPath('applicationFee.percent', 2.5);
        $response->assertJsonPath('applicationFee.fixedMinor', 20);
        $response->assertJsonPath('applicationFee.maxMinor', 300);
        $response->assertJsonPath('applicationFee.ownAccounts', false);
        $this->assertSame(
            route('admin.billing.stripe-connect.application-fee.update'),
            $response->json('urls.applicationFee')
        );
    }

    public function test_software_admin_can_set_the_platform_fee_and_it_reaches_client_nodes_with_the_partner_settings(): void
    {
        $clientNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'EU Client Node',
            'url' => 'https://eu-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('eu-token'),
            'api_token_encrypted' => encrypt('eu-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        Http::fake([
            'https://eu-node.example.test/api/internal/config/stripe-connect/sync*' => Http::response(['success' => true], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->putJson(route('admin.billing.stripe-connect.application-fee.update'), [
            'enabled' => '1',
            'percent' => '2.5',
            'fixed_minor' => '20',
            'max_minor' => '300',
            'own_accounts' => '1',
        ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('applicationFee.enabled', true);
        $response->assertJsonPath('applicationFee.percent', 2.5);
        $response->assertJsonPath('applicationFee.fixedMinor', 20);
        $response->assertJsonPath('applicationFee.maxMinor', 300);
        $response->assertJsonPath('applicationFee.ownAccounts', true);

        $this->assertSame('1', Setting::get('services.stripe_accounts.application_fee_enabled'));
        $this->assertSame('2.5', Setting::get('services.stripe_accounts.application_fee_percent'));
        $this->assertSame('20', Setting::get('services.stripe_accounts.application_fee_fixed_minor'));
        $this->assertSame('300', Setting::get('services.stripe_accounts.application_fee_max_minor'));
        $this->assertSame('1', Setting::get('services.stripe_accounts.application_fee_own_accounts'));

        // The partner settings the page saved earlier are untouched.
        $this->assertSame('ca_partner_live', Setting::get('services.stripe_connect.partner_client_id'));
        $this->assertSame('partner_secret_live', Setting::get('services.stripe_connect.partner_client_secret'));

        Http::assertSent(function (HttpRequest $request) use ($clientNode): bool {
            if (!str_contains($request->url(), (string) $clientNode->url)) {
                return false;
            }

            if (!str_contains($request->url(), '/api/internal/config/stripe-connect/sync')) {
                return false;
            }

            $settings = (array) data_get($request->data(), 'settings', []);

            // A client node clears any partner setting the sync leaves out,
            // so the fee must travel with the full partner settings.
            return ($settings['services.stripe_accounts.application_fee_enabled'] ?? null) === '1'
                && ($settings['services.stripe_accounts.application_fee_percent'] ?? null) === '2.5'
                && ($settings['services.stripe_accounts.application_fee_fixed_minor'] ?? null) === '20'
                && ($settings['services.stripe_accounts.application_fee_max_minor'] ?? null) === '300'
                && ($settings['services.stripe_accounts.application_fee_own_accounts'] ?? null) === '1'
                && ($settings['services.stripe_connect.enabled'] ?? null) === '1'
                && ($settings['services.stripe_connect.partner_client_id'] ?? null) === 'ca_partner_live'
                && ($settings['services.stripe_connect.partner_client_secret'] ?? null) === 'partner_secret_live'
                && ($settings['services.stripe_connect.webhook_secret_live'] ?? null) === 'whsec_live';
        });
    }

    public function test_platform_fee_percent_cannot_exceed_half_the_payment(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->putJson(route('admin.billing.stripe-connect.application-fee.update'), [
            'enabled' => '1',
            'percent' => '60',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['percent']);
        $this->assertFalse(Setting::query()->where('key', 'services.stripe_accounts.application_fee_enabled')->exists());
    }

    public function test_saving_the_partner_settings_does_not_touch_the_platform_fee(): void
    {
        Setting::set('services.stripe_accounts.application_fee_enabled', '1', 'string');
        Setting::set('services.stripe_accounts.application_fee_percent', '3', 'string');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->putJson(route('admin.billing.stripe-connect.update'), [
            'enabled' => '1',
            'partner_client_id' => 'ca_partner_updated',
            'partner_scope' => 'read_write',
            'authorize_base_sandbox' => 'https://connect.stripe.com/oauth/authorize',
            'authorize_base_live' => 'https://connect.stripe.com/oauth/authorize',
            'token_url_sandbox' => 'https://connect.stripe.com/oauth/token',
            'token_url_live' => 'https://connect.stripe.com/oauth/token',
        ]);

        $response->assertOk();

        $this->assertSame('1', Setting::get('services.stripe_accounts.application_fee_enabled'));
        $this->assertSame('3', Setting::get('services.stripe_accounts.application_fee_percent'));
    }
}
