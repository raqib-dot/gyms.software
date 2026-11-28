<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Services\GoCardlessBillingService;
use App\Services\GoCardlessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminGoCardlessIntegrationOverviewTest extends TestCase
{
    use RefreshDatabase;

    protected ?string $originalEnvContents = null;
    private bool $envFileExistedBeforeTest = false;
    private ServerNode $adminNode;

    protected function setUp(): void
    {
        $envPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.env';
        $this->envFileExistedBeforeTest = file_exists($envPath);
        $this->originalEnvContents = $this->envFileExistedBeforeTest ? file_get_contents($envPath) : null;

        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('services.gocardless.partner_client_id', 'partner-client-id');
        config()->set('services.gocardless.partner_client_secret', 'partner-client-secret');
        config()->set('services.gocardless.webhook_secret', 'whsec_partner');
        config()->set('services.gocardless.webhook_secret_sandbox', 'whsec_partner_sandbox');
        config()->set('services.gocardless.webhook_secret_live', 'whsec_partner_live');
        config()->set('services.gocardless.app_fees_enabled', false);
        config()->set('services.gocardless.success_plus_enabled', false);
        config()->set('services.gocardless.protect_plus_enabled', false);
        config()->set('services.gocardless.outbound_payments_enabled', false);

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
    }

    protected function tearDown(): void
    {
        $envPath = base_path('.env');

        if ($this->envFileExistedBeforeTest && $this->originalEnvContents !== null) {
            file_put_contents($envPath, $this->originalEnvContents);
        } elseif (!$this->envFileExistedBeforeTest && file_exists($envPath)) {
            unlink($envPath);
        }

        parent::tearDown();
    }

    public function test_software_admin_can_view_gocardless_partner_overview(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $healthyGym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'settings' => [],
        ]);
        $healthyOwner = User::factory()->gymOwner()->create([
            'gym_id' => $healthyGym->id,
            'name' => 'Olivia Owner',
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $healthyGym->id,
            'provider' => 'gocardless',
            'environment' => 'live',
            'status' => 'connected',
            'provider_account_id' => 'acc_live_1',
            'provider_organisation_id' => 'org_live_1',
            'provider_creditor_id' => 'cr_live_1',
            'access_token' => 'live_token_1',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
        ]);

        MemberBillingProfile::query()->create([
            'gym_id' => $healthyGym->id,
            'user_id' => $healthyOwner->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_HEALTHY_1',
            'provider_mandate_id' => 'MD_HEALTHY_1',
            'provider_subscription_id' => 'SB_HEALTHY_1',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
            'next_billing_date' => now()->addMonth()->toDateString(),
        ]);

        $warningGym = Gym::factory()->create([
            'name' => 'Pulse Studio',
            'settings' => [],
        ]);
        User::factory()->gymOwner()->create([
            'gym_id' => $warningGym->id,
            'name' => 'Harry Owner',
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $warningGym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acc_sandbox_1',
            'provider_organisation_id' => null,
            'provider_creditor_id' => null,
            'access_token' => 'sandbox_token_1',
            'token_expires_at' => now()->subMinutes(10),
            'connected_at' => now()->subDays(3),
            'last_verified_at' => null,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.billing.gocardless'));

        // The page is a React island; the blade embeds the full JSON payload.
        $response->assertOk();
        $response->assertSee('GoCardless Partner Overview');
        $response->assertSee('admin-gocardless-root');
        $response->assertSee('admin-gocardless-props');
        $response->assertSee('Flex Fitness');
        $response->assertSee('Olivia Owner');
        $response->assertSee('Pulse Studio');
        $response->assertSee('Missing creditor ID');
        $response->assertSee('Token expired');
        $response->assertSee('Refund capabilities');
        $response->assertSee('process GoCardless refunds');
        $response->assertSee('App fees');
        $response->assertSee('App fee flow is implemented but currently disabled in platform settings.');
        $response->assertSee('Success+');
        $response->assertSee('Success+ support is implemented but currently disabled in platform settings.');
        $response->assertSee('Protect+');
        $response->assertSee('Protect+ support is implemented but currently disabled in platform settings.');
        $response->assertSee('Outbound Payments');
        $response->assertSee('Outbound Payments API actions are implemented in this admin console but currently disabled in platform settings.');
        $response->assertSee('/settings/integrations/gocardless/connect/callback');
        $response->assertSee('/settings/integrations');
        $response->assertSee('/webhooks/gocardless');
        $response->assertSee('/billing/gocardless/return');
        $response->assertSee('/admin/billing/gocardless/webhooks');
        $response->assertSee('webhookHealth');
        $response->assertSee('outboundPaymentsEnabled');
    }

    public function test_non_software_admin_cannot_view_gocardless_partner_overview(): void
    {
        config()->set('cluster.node_role', 'admin');

        $owner = User::factory()->gymOwner()->create();

        $response = $this->actingAs($owner)->get(route('admin.billing.gocardless'));

        $response->assertForbidden();
    }

    public function test_refresh_partner_token_status_checks_live_token_state_on_overview(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create([
            'name' => 'Atlas Gym',
            'settings' => [],
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Ava Admin',
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'live',
            'status' => 'connected',
            'provider_account_id' => 'acc_live_refresh',
            'provider_organisation_id' => 'org_live_refresh',
            'provider_creditor_id' => 'cr_live_refresh',
            'access_token' => 'live_token_refresh',
            'connected_at' => now()->subHour(),
            'last_verified_at' => now()->subMinutes(10),
        ]);

        Http::fake([
            'https://connect.gocardless.com/oauth/introspect' => Http::response([
                'active' => true,
                'organisation_id' => 'org_live_refresh',
                'scope' => 'read_write',
            ], 200),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.billing.gocardless', [
            'refresh_partner_token_state' => 1,
        ]));

        $response->assertOk();
        $response->assertSee('Active');
        $response->assertSee('Organisation: org_live_refresh');
    }

    public function test_overview_flags_connected_rows_with_missing_access_token(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $gym = Gym::factory()->create([
            'name' => 'Token Gap Gym',
            'settings' => [],
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Token Gap Owner',
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => null,
            'provider_organisation_id' => 'org_token_gap',
            'provider_creditor_id' => 'cr_token_gap',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.billing.gocardless'));

        $response->assertOk();
        $response->assertSee('Token Gap Gym');
        $response->assertSee('Missing access token');
    }

    public function test_overview_includes_remote_node_connection_rows_when_admin_has_no_local_connection_row(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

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

        $gym = Gym::factory()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Remote Connected Gym',
            'slug' => 'remote-connected-gym',
            'server_node_id' => $clientNode->id,
        ]);
        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Remote Owner',
            'email' => 'remote-owner@example.test',
        ]);

        Http::fake([
            'https://eu-node.example.test/api/internal/billing/gocardless/connections-summary*' => Http::response([
                'success' => true,
                'rows' => [
                    [
                        'gym_uuid' => (string) $gym->uuid,
                        'gym_name' => 'Remote Connected Gym',
                        'gym_slug' => 'remote-connected-gym',
                        'owner' => [
                            'name' => 'Remote Owner',
                            'email' => 'remote-owner@example.test',
                        ],
                        'connection' => [
                            'provider' => 'gocardless',
                            'environment' => 'sandbox',
                            'status' => 'connected',
                            'provider_account_id' => 'acc_remote_1',
                            'provider_organisation_id' => 'org_remote_1',
                            'provider_creditor_id' => 'cr_remote_1',
                            'token_expires_at' => null,
                            'connected_at' => now()->subHour()->toIso8601String(),
                            'last_verified_at' => now()->subMinutes(5)->toIso8601String(),
                            'metadata' => [],
                        ],
                        'legacy_token_present' => false,
                        'issues' => [],
                        'status' => 'healthy',
                        'partner_token' => [
                            'status' => 'not_checked',
                            'label' => 'Not checked',
                            'details' => 'Remote summary test',
                            'organisation_id' => null,
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.billing.gocardless'));

        $response->assertOk();
        $response->assertSee('Remote Connected Gym');
        $response->assertSee('Remote Owner');
        $response->assertSee('cr_remote_1');
        $response->assertSee('EU Client Node');
    }

    public function test_overview_prefers_remote_node_row_and_flags_node_assignment_mismatch(): void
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
            'name' => 'Mismatch Gym',
            'slug' => 'mismatch-gym',
            'server_node_id' => null,
        ]);
        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Mismatch Owner',
            'email' => 'mismatch-owner@example.test',
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acc_admin_shadow',
            'provider_organisation_id' => 'org_admin_shadow',
            'provider_creditor_id' => 'cr_admin_shadow',
            'access_token' => 'admin_shadow_token',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
        ]);

        Http::fake([
            'https://uk-node.example.test/api/internal/billing/gocardless/connections-summary*' => Http::response([
                'success' => true,
                'rows' => [
                    [
                        'gym_uuid' => (string) $gym->uuid,
                        'gym_name' => 'Mismatch Gym',
                        'gym_slug' => 'mismatch-gym',
                        'owner' => [
                            'name' => 'Mismatch Owner',
                            'email' => 'mismatch-owner@example.test',
                        ],
                        'connection' => [
                            'provider' => 'gocardless',
                            'environment' => 'live',
                            'status' => 'connected',
                            'provider_account_id' => 'acc_remote_truth',
                            'provider_organisation_id' => 'org_remote_truth',
                            'provider_creditor_id' => 'cr_remote_truth',
                            'token_expires_at' => null,
                            'connected_at' => now()->subHour()->toIso8601String(),
                            'last_verified_at' => now()->subMinutes(5)->toIso8601String(),
                            'metadata' => [],
                        ],
                        'legacy_token_present' => false,
                        'issues' => [],
                        'status' => 'healthy',
                        'partner_token' => [
                            'status' => 'not_checked',
                            'label' => 'Not checked',
                            'details' => 'Remote summary test',
                            'organisation_id' => null,
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.billing.gocardless'));

        $response->assertOk();
        $response->assertSee('Mismatch Gym');
        $response->assertSee('cr_remote_truth');
        $response->assertDontSee('cr_admin_shadow');
        $response->assertSee('Gym node assignment mismatch: gym is not assigned to this source node in admin.');
    }

    public function test_overview_shows_remote_fetch_errors_when_node_summary_request_fails(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        ServerNode::query()->create([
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
            'https://eu-node.example.test/api/internal/billing/gocardless/connections-summary*' => Http::response([
                'success' => false,
                'message' => 'Invalid cluster signature.',
            ], 403),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.billing.gocardless'));

        $response->assertOk();
        $response->assertSee('EU Client Node');
        $response->assertSee('Invalid cluster signature');
    }

    public function test_admin_can_disconnect_remote_gym_connection_from_overview(): void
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
            'name' => 'Remote Disconnect Gym',
            'server_node_id' => $clientNode->id,
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'shadow_token',
            'refresh_token' => 'shadow_refresh',
            'provider_creditor_id' => 'cr_shadow_1',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
        ]);

        Http::fake([
            'https://us-node.example.test/api/internal/billing/gocardless/disconnect*' => Http::response([
                'success' => true,
                'gym_uuid' => (string) $gym->uuid,
            ], 200),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.billing.gocardless.disconnect-gym'), [
            'gym_uuid' => (string) $gym->uuid,
        ]);

        $response->assertRedirect(route('admin.billing.gocardless'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('gym_payment_connections', [
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'status' => 'disconnected',
            'access_token' => null,
            'refresh_token' => null,
        ]);

        Http::assertSent(function (HttpRequest $request) use ($gym): bool {
            return $request->method() === 'POST'
                && str_contains($request->url(), '/api/internal/billing/gocardless/disconnect')
                && (string) ($request['gym_uuid'] ?? '') === (string) $gym->uuid;
        });
    }

    public function test_disconnect_is_blocked_when_row_source_node_does_not_match_gym_assignment(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $gym = Gym::factory()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Assignment Mismatch Disconnect Gym',
            'server_node_id' => null,
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'mismatch_token',
            'provider_creditor_id' => 'cr_mismatch_1',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.billing.gocardless.disconnect-gym'), [
            'gym_uuid' => (string) $gym->uuid,
            'source_node_uuid' => (string) Str::uuid(),
        ]);

        $response->assertRedirect(route('admin.billing.gocardless'));
        $response->assertSessionHas('error');

        $this->assertDatabaseHas('gym_payment_connections', [
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'status' => 'connected',
            'provider_creditor_id' => 'cr_mismatch_1',
        ]);
    }

    public function test_software_admin_can_update_platform_gocardless_partner_settings(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->put(route('admin.billing.gocardless.update'), [
            'partner_client_id' => 'gc_partner_live',
            'partner_client_secret' => 'gc_secret_live',
            'partner_scope' => 'read_write',
            'webhook_secret' => 'whsec_live',
            'webhook_secret_sandbox' => 'whsec_sandbox_live',
            'webhook_secret_live' => 'whsec_live_live',
            'authorize_base_sandbox' => 'https://connect-sandbox.gocardless.com/oauth/authorize',
            'authorize_base_live' => 'https://connect.gocardless.com/oauth/authorize',
            'access_token_url_sandbox' => 'https://connect-sandbox.gocardless.com/oauth/access_token',
            'access_token_url_live' => 'https://connect.gocardless.com/oauth/access_token',
            'app_fees_enabled' => '1',
            'app_fee_percent' => '4.25',
            'app_fee_fixed_minor' => '15',
            'app_fee_max_minor' => '300',
            'success_plus_enabled' => '1',
            'protect_plus_enabled' => '1',
            'protect_plus_mandate_verify' => 'minimum',
            'outbound_payments_enabled' => '1',
        ]);

        $response->assertRedirect(route('admin.billing.gocardless'));
        $response->assertSessionHas('success');

        $followUp = $this->actingAs($admin)->getJson(route('admin.billing.gocardless.data'));

        $followUp->assertOk();
        $followUp->assertJsonPath('partner.isReady', true);
        $followUp->assertJsonPath('partner.values.partner_client_id', 'gc_partner_live');

        $this->assertSame('gc_partner_live', Setting::get('services.gocardless.partner_client_id'));
        $this->assertSame('gc_secret_live', Setting::get('services.gocardless.partner_client_secret'));
        $this->assertSame('whsec_live', Setting::get('services.gocardless.webhook_secret'));
        $this->assertSame('whsec_sandbox_live', Setting::get('services.gocardless.webhook_secret_sandbox'));
        $this->assertSame('whsec_live_live', Setting::get('services.gocardless.webhook_secret_live'));
        $this->assertSame('https://connect-sandbox.gocardless.com/oauth/authorize', Setting::get('services.gocardless.authorize_base_sandbox'));
        $this->assertSame('https://connect.gocardless.com/oauth/authorize', Setting::get('services.gocardless.authorize_base_live'));
        $this->assertSame('https://connect-sandbox.gocardless.com/oauth/access_token', Setting::get('services.gocardless.access_token_url_sandbox'));
        $this->assertSame('https://connect.gocardless.com/oauth/access_token', Setting::get('services.gocardless.access_token_url_live'));
        $this->assertSame('1', Setting::get('services.gocardless.app_fees_enabled'));
        $this->assertSame('4.25', Setting::get('services.gocardless.app_fee_percent'));
        $this->assertSame('15', Setting::get('services.gocardless.app_fee_fixed_minor'));
        $this->assertSame('300', Setting::get('services.gocardless.app_fee_max_minor'));
        $this->assertSame('1', Setting::get('services.gocardless.success_plus_enabled'));
        $this->assertSame('1', Setting::get('services.gocardless.protect_plus_enabled'));
        $this->assertSame('minimum', Setting::get('services.gocardless.protect_plus_mandate_verify'));
        $this->assertSame('1', Setting::get('services.gocardless.outbound_payments_enabled'));

        if (!$this->envFileExistedBeforeTest) {
            $this->assertFileDoesNotExist(base_path('.env'));
        } else {
            $this->assertSame($this->originalEnvContents, file_get_contents(base_path('.env')));
        }
    }

    public function test_software_admin_can_run_partner_gocardless_test_for_selected_environment(): void
    {
        config()->set('services.gocardless.authorize_base_sandbox', 'https://connect-sandbox.gocardless.test/oauth/authorize');
        config()->set('services.gocardless.access_token_url_sandbox', 'https://connect-sandbox.gocardless.test/oauth/access_token');

        Http::fake([
            'https://connect-sandbox.gocardless.test/oauth/authorize*' => Http::response('', 302),
            'https://connect-sandbox.gocardless.test/oauth/access_token' => Http::response([
                'error' => 'invalid_grant',
                'error_description' => 'Authorization code is invalid.',
            ], 400),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->post(route('admin.billing.gocardless.test'), [
            'environment' => 'sandbox',
        ]);

        $response->assertRedirect(route('admin.billing.gocardless'));
        $response->assertSessionHas('success');

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->method() === 'GET'
                && str_starts_with($request->url(), 'https://connect-sandbox.gocardless.test/oauth/authorize?')
                && str_contains($request->url(), 'client_id=')
                && str_contains($request->url(), 'redirect_uri=');
        });

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://connect-sandbox.gocardless.test/oauth/access_token'
                && $request['grant_type'] === 'authorization_code'
                && $request['client_id'] === 'partner-client-id'
                && $request['client_secret'] === 'partner-client-secret';
        });
    }

    public function test_partner_gocardless_test_reports_unauthorized_client_as_app_configuration_issue(): void
    {
        config()->set('services.gocardless.authorize_base_sandbox', 'https://connect-sandbox.gocardless.test/oauth/authorize');
        config()->set('services.gocardless.access_token_url_sandbox', 'https://connect-sandbox.gocardless.test/oauth/access_token');

        Http::fake([
            'https://connect-sandbox.gocardless.test/oauth/authorize*' => Http::response('', 302),
            'https://connect-sandbox.gocardless.test/oauth/access_token' => Http::response([
                'error' => 'unauthorized_client',
                'error_description' => 'The client is not authorized to use this grant type.',
            ], 400),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->post(route('admin.billing.gocardless.test'), [
            'environment' => 'sandbox',
        ]);

        $response->assertRedirect(route('admin.billing.gocardless'));
        $response->assertSessionHas('error');
        $this->assertStringContainsString(
            'OAuth app is not authorised for SANDBOX',
            (string) session('error')
        );
    }

    public function test_updating_partner_settings_pushes_settings_to_client_nodes(): void
    {
        config()->set('cluster.node_role', 'admin');

        ServerNode::query()->create([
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
            'https://eu-node.example.test/api/internal/config/gocardless/sync*' => Http::response(['success' => true], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->put(route('admin.billing.gocardless.update'), [
            'partner_client_id' => 'gc_partner_sync',
            'partner_client_secret' => 'gc_secret_sync',
            'partner_scope' => 'read_write',
            'webhook_secret' => 'whsec_sync',
            'webhook_secret_sandbox' => 'whsec_sync_sandbox',
            'webhook_secret_live' => 'whsec_sync_live',
            'authorize_base_sandbox' => 'https://connect-sandbox.gocardless.com/oauth/authorize',
            'authorize_base_live' => 'https://connect.gocardless.com/oauth/authorize',
            'access_token_url_sandbox' => 'https://connect-sandbox.gocardless.com/oauth/access_token',
            'access_token_url_live' => 'https://connect.gocardless.com/oauth/access_token',
            'app_fees_enabled' => '1',
            'app_fee_percent' => '3',
            'app_fee_fixed_minor' => '10',
            'app_fee_max_minor' => '200',
            'success_plus_enabled' => '1',
            'protect_plus_enabled' => '1',
            'protect_plus_mandate_verify' => 'recommended',
            'outbound_payments_enabled' => '1',
        ]);

        $response->assertRedirect(route('admin.billing.gocardless'));

        Http::assertSent(function (HttpRequest $request): bool {
            if (!str_contains($request->url(), '/api/internal/config/gocardless/sync')) {
                return false;
            }

            $settings = (array) data_get($request->data(), 'settings', []);

            return ($settings['services.gocardless.partner_client_id'] ?? null) === 'gc_partner_sync'
                && ($settings['services.gocardless.partner_client_secret'] ?? null) === 'gc_secret_sync'
                && ($settings['services.gocardless.webhook_secret'] ?? null) === 'whsec_sync'
                && ($settings['services.gocardless.webhook_secret_sandbox'] ?? null) === 'whsec_sync_sandbox'
                && ($settings['services.gocardless.webhook_secret_live'] ?? null) === 'whsec_sync_live'
                && ($settings['services.gocardless.app_fees_enabled'] ?? null) === '1'
                && ($settings['services.gocardless.success_plus_enabled'] ?? null) === '1'
                && ($settings['services.gocardless.protect_plus_enabled'] ?? null) === '1'
                && ($settings['services.gocardless.outbound_payments_enabled'] ?? null) === '1';
        });
    }

    public function test_software_admin_can_create_outbound_withdrawal_from_console(): void
    {
        config()->set('services.gocardless.outbound_payments_enabled', true);
        Setting::set('services.gocardless.outbound_payments_enabled', '1', 'string');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create();

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acc_sandbox_5',
            'provider_organisation_id' => 'org_sandbox_5',
            'provider_creditor_id' => 'cr_sandbox_5',
            'access_token' => 'sandbox_token_5',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
        ]);

        $this->mock(GoCardlessService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createWithdrawalOutboundPayment')
                ->once()
                ->andReturn([
                    'id' => 'OUT_TEST_1',
                    'status' => 'pending_approval',
                    'currency' => 'GBP',
                ]);
        });

        $response = $this->actingAs($admin)->post(route('admin.billing.gocardless.outbound.create'), [
            'gym_id' => $gym->id,
            'mode' => 'withdrawal',
            'amount_minor' => 1500,
            'description' => 'Payout test',
        ]);

        $response->assertRedirect(route('admin.billing.gocardless'));
        $response->assertSessionHas('success');
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'gocardless_outbound_payment',
            'gym_id' => $gym->id,
        ]);
    }

    public function test_data_endpoint_returns_full_payload_without_secret_values(): void
    {
        Setting::set('services.gocardless.partner_client_secret', 'gc_secret_hidden', 'encrypted');
        Setting::set('services.gocardless.webhook_secret_sandbox', 'gc_whsec_sandbox_hidden', 'encrypted');
        Setting::set('services.gocardless.webhook_secret_live', 'gc_whsec_live_hidden', 'encrypted');
        config()->set('services.gocardless.partner_client_secret', 'gc_secret_hidden');
        config()->set('services.gocardless.webhook_secret_sandbox', 'gc_whsec_sandbox_hidden');
        config()->set('services.gocardless.webhook_secret_live', 'gc_whsec_live_hidden');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $gym = Gym::factory()->create(['name' => 'Payload Gym', 'settings' => []]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Payload Owner',
            'email' => 'payload-owner@example.test',
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acc_payload_1',
            'provider_organisation_id' => 'org_payload_1',
            'provider_creditor_id' => 'cr_payload_1',
            'access_token' => 'gc_access_hidden_1',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
        ]);

        AuditLog::query()->create([
            'gym_id' => null,
            'auditable_type' => 'App\\Models\\System',
            'auditable_id' => 0,
            'event' => 'gocardless_webhook',
            'new_values' => [
                'verification_status' => 'verified',
                'event_types' => ['payments.confirmed'],
                'response_status' => 200,
                'duration_ms' => 130,
            ],
        ]);
        AuditLog::query()->create([
            'gym_id' => $gym->id,
            'auditable_type' => 'App\\Models\\System',
            'auditable_id' => 0,
            'event' => 'gocardless_connect_oauth',
            'new_values' => ['phase' => 'succeeded', 'gym_name' => 'Payload Gym'],
        ]);

        $response = $this->actingAs($admin)->getJson(route('admin.billing.gocardless.data'));

        $response->assertOk();
        $response->assertJsonPath('stats.trackedGyms', 1);
        $response->assertJsonPath('stats.connectedGyms', 1);
        $response->assertJsonPath('stats.environment', 'sandbox');
        $response->assertJsonPath('partner.secrets.partner_client_secret', true);
        $response->assertJsonPath('connections.0.gymName', 'Payload Gym');
        $response->assertJsonPath('connections.0.ownerName', 'Payload Owner');
        $response->assertJsonPath('connections.0.creditorId', 'cr_payload_1');
        $response->assertJsonPath('webhookHealth.total', 1);
        $response->assertJsonPath('webhookHealth.successRate', 100);
        $response->assertJsonPath('webhookHealth.avgResponseMs', 130);
        $response->assertJsonPath('recentWebhookEvents.0.eventTypes.0', 'payments.confirmed');
        $response->assertJsonPath('recentActivity.0.title', 'Gym connected via OAuth');
        $response->assertJsonPath('outbound.enabled', false);
        $response->assertJsonPath('outbound.connectedGyms.0.id', $gym->id);

        // Secret values must never reach the page payload.
        $this->assertStringNotContainsString('gc_secret_hidden', $response->getContent());
        $this->assertStringNotContainsString('gc_whsec_sandbox_hidden', $response->getContent());
        $this->assertStringNotContainsString('gc_whsec_live_hidden', $response->getContent());
        $this->assertStringNotContainsString('gc_access_hidden_1', $response->getContent());
    }

    public function test_json_update_preserves_stored_secrets_when_fields_are_omitted(): void
    {
        Setting::set('services.gocardless.partner_client_id', 'gc_partner_before', 'string');
        Setting::set('services.gocardless.partner_client_secret', 'gc_secret_before', 'encrypted');
        Setting::set('services.gocardless.webhook_secret', 'gc_whsec_before', 'encrypted');
        Setting::set('services.gocardless.webhook_secret_sandbox', 'gc_whsec_sandbox_before', 'encrypted');
        Setting::set('services.gocardless.webhook_secret_live', 'gc_whsec_live_before', 'encrypted');
        config()->set('services.gocardless.partner_client_secret', 'gc_secret_before');
        config()->set('services.gocardless.webhook_secret', 'gc_whsec_before');
        config()->set('services.gocardless.webhook_secret_sandbox', 'gc_whsec_sandbox_before');
        config()->set('services.gocardless.webhook_secret_live', 'gc_whsec_live_before');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->putJson(route('admin.billing.gocardless.update'), [
            'partner_client_id' => 'gc_partner_updated',
            'partner_scope' => 'read_write',
            'authorize_base_sandbox' => 'https://connect-sandbox.gocardless.com/oauth/authorize',
            'authorize_base_live' => 'https://connect.gocardless.com/oauth/authorize',
            'access_token_url_sandbox' => 'https://connect-sandbox.gocardless.com/oauth/access_token',
            'access_token_url_live' => 'https://connect.gocardless.com/oauth/access_token',
        ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('partner.values.partner_client_id', 'gc_partner_updated');
        $response->assertJsonPath('partner.secrets.partner_client_secret', true);

        $this->assertSame('gc_partner_updated', Setting::get('services.gocardless.partner_client_id'));
        $this->assertSame('gc_secret_before', Setting::get('services.gocardless.partner_client_secret'));
        $this->assertSame('gc_whsec_before', Setting::get('services.gocardless.webhook_secret'));
        $this->assertSame('gc_whsec_sandbox_before', Setting::get('services.gocardless.webhook_secret_sandbox'));
        $this->assertSame('gc_whsec_live_before', Setting::get('services.gocardless.webhook_secret_live'));

        $activity = AuditLog::query()->where('event', 'gocardless_connect_admin')->latest('id')->first();
        $this->assertNotNull($activity);
        $this->assertSame('settings_updated', data_get($activity->new_values, 'action'));
    }

    public function test_json_update_of_advanced_flows_keeps_partner_credentials(): void
    {
        Setting::set('services.gocardless.partner_client_id', 'gc_partner_keep', 'string');
        Setting::set('services.gocardless.partner_client_secret', 'gc_secret_keep', 'encrypted');
        config()->set('services.gocardless.partner_client_id', 'gc_partner_keep');
        config()->set('services.gocardless.partner_client_secret', 'gc_secret_keep');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->putJson(route('admin.billing.gocardless.update'), [
            'app_fees_enabled' => '1',
            'app_fee_percent' => '2.5',
            'app_fee_fixed_minor' => '20',
            'app_fee_max_minor' => '500',
            'success_plus_enabled' => '1',
            'protect_plus_enabled' => '1',
            'protect_plus_mandate_verify' => 'minimum',
            'outbound_payments_enabled' => '1',
        ]);

        $response->assertOk();
        $response->assertJsonPath('advanced.appFeesEnabled', true);
        $response->assertJsonPath('advanced.protectPlusMandateVerify', 'minimum');
        $response->assertJsonPath('advanced.outboundPaymentsEnabled', true);

        $this->assertSame('gc_partner_keep', Setting::get('services.gocardless.partner_client_id'));
        $this->assertSame('gc_secret_keep', Setting::get('services.gocardless.partner_client_secret'));
        $this->assertSame('1', Setting::get('services.gocardless.app_fees_enabled'));
        $this->assertSame('minimum', Setting::get('services.gocardless.protect_plus_mandate_verify'));
    }

    #[DataProvider('protectPlusVerifyLevels')]
    public function test_saved_protect_plus_verify_level_is_sent_on_new_mandates(string $level): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->putJson(route('admin.billing.gocardless.update'), [
            'protect_plus_enabled' => '1',
            'protect_plus_mandate_verify' => $level,
        ]);

        $response->assertOk();
        $response->assertJsonPath('advanced.protectPlusMandateVerify', $level);
        $this->assertSame($level, Setting::get('services.gocardless.protect_plus_mandate_verify'));

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 49.99,
            'billing_period' => 'monthly',
            'auto_renew' => true,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'payment_method' => 'card',
            'auto_renew' => true,
            'end_date' => now()->subDay()->toDateString(),
            'next_billing_date' => now()->subDay()->toDateString(),
        ]);
        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_creditor_id' => 'CR_VERIFY_1',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        config()->set('services.gocardless.force_http_client', true);
        Http::fake([
            'https://api-sandbox.gocardless.com/billing_requests' => Http::response([
                'billing_requests' => ['id' => 'BRQ_VERIFY_1'],
            ], 201),
            'https://api-sandbox.gocardless.com/billing_request_flows' => Http::response([
                'billing_request_flows' => [
                    'id' => 'BRF_VERIFY_1',
                    'authorisation_url' => 'https://pay-sandbox.gocardless.com/flow/verify-1',
                    'expires_at' => now()->addDays(7)->toIso8601String(),
                ],
            ], 201),
        ]);

        app(GoCardlessBillingService::class)->startMemberRenewal($membership, 'flex-fitness.gyms.software');

        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/billing_requests')
            && data_get($request->data(), 'billing_requests.mandate_request.verify') === $level);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function protectPlusVerifyLevels(): array
    {
        return [
            'when available' => ['when_available'],
            'always' => ['always'],
        ];
    }

    public function test_admin_can_disconnect_local_gym_connection_as_json(): void
    {
        // Local disconnect introspects/revokes the OAuth token first.
        Http::fake([
            'https://connect-sandbox.gocardless.com/oauth/introspect' => Http::response(['active' => false], 200),
            'https://connect.gocardless.com/oauth/introspect' => Http::response(['active' => false], 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $gym = Gym::factory()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'JSON Disconnect Gym',
            'server_node_id' => null,
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acc_json_disc',
            'access_token' => 'token_json_disc',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
        ]);

        $response = $this->actingAs($admin)->postJson(route('admin.billing.gocardless.disconnect-gym'), [
            'gym_uuid' => (string) $gym->uuid,
        ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);

        $this->assertDatabaseHas('gym_payment_connections', [
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'status' => 'disconnected',
        ]);

        $activity = AuditLog::query()->where('event', 'gocardless_connect_admin')->latest('id')->first();
        $this->assertNotNull($activity);
        $this->assertSame('disconnect', data_get($activity->new_values, 'action'));
    }

    public function test_outbound_create_is_rejected_as_json_when_disabled(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create();

        $response = $this->actingAs($admin)->postJson(route('admin.billing.gocardless.outbound.create'), [
            'gym_id' => $gym->id,
            'mode' => 'withdrawal',
            'amount_minor' => 1000,
            'description' => 'Test payout',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('success', false);
    }

    public function test_outbound_console_lists_only_gyms_hosted_on_the_admin_node(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $clientNode = $this->createOutboundClientNode();

        $localGym = Gym::factory()->create(['name' => 'Admin Node Gym', 'server_node_id' => null]);
        $this->createOutboundConnection($localGym, 'cr_outbound_local');

        // Connected on the client node; the admin node holds no row for it.
        $remoteGym = Gym::factory()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Client Node Gym',
            'server_node_id' => $clientNode->id,
        ]);

        // Hosted on the client node, with an old row left behind on the admin node.
        $shadowGym = Gym::factory()->create(['name' => 'Shadow Row Gym', 'server_node_id' => $clientNode->id]);
        $this->createOutboundConnection($shadowGym, 'cr_outbound_shadow');

        Http::fake([
            'https://outbound-node.example.test/api/internal/billing/gocardless/connections-summary*' => Http::response([
                'success' => true,
                'rows' => [
                    [
                        'gym_uuid' => (string) $remoteGym->uuid,
                        'gym_name' => 'Client Node Gym',
                        'connection' => [
                            'provider' => 'gocardless',
                            'environment' => 'live',
                            'status' => 'connected',
                            'provider_creditor_id' => 'cr_outbound_remote',
                        ],
                        'issues' => [],
                        'status' => 'healthy',
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($admin)->getJson(route('admin.billing.gocardless.data'));

        $response->assertOk();
        $response->assertJsonPath('stats.connectedGyms', 3);
        $response->assertJsonCount(1, 'outbound.connectedGyms');
        $response->assertJsonPath('outbound.connectedGyms.0.id', $localGym->id);
        $response->assertJsonPath('outbound.otherNodeGymCount', 2);
    }

    #[DataProvider('outboundActions')]
    public function test_outbound_actions_refuse_a_gym_hosted_on_a_client_node(string $routeName, array $fields): void
    {
        config()->set('services.gocardless.outbound_payments_enabled', true);
        Setting::set('services.gocardless.outbound_payments_enabled', '1', 'string');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $clientNode = $this->createOutboundClientNode();

        $gym = Gym::factory()->create(['name' => 'Client Node Gym', 'server_node_id' => $clientNode->id]);
        // An old admin-side row must not be used to move the gym's money.
        $this->createOutboundConnection($gym, 'cr_outbound_shadow');

        $this->mock(GoCardlessService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('createWithdrawalOutboundPayment');
            $mock->shouldNotReceive('createOutboundPayment');
            $mock->shouldNotReceive('approveOutboundPayment');
            $mock->shouldNotReceive('cancelOutboundPayment');
        });

        $response = $this->actingAs($admin)->postJson(route($routeName), ['gym_id' => $gym->id] + $fields);

        $response->assertStatus(422);
        $response->assertJsonPath('success', false);
        $response->assertJsonPath(
            'message',
            'Client Node Gym is hosted on Outbound Client Node. This console only works for gyms hosted on the admin node. Nothing was sent to GoCardless.'
        );
        $this->assertDatabaseMissing('audit_logs', ['event' => 'gocardless_outbound_payment']);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function outboundActions(): array
    {
        return [
            'create' => ['admin.billing.gocardless.outbound.create', [
                'mode' => 'withdrawal',
                'amount_minor' => 1000,
                'description' => 'Test payout',
            ]],
            'approve' => ['admin.billing.gocardless.outbound.approve', ['outbound_payment_id' => 'OUT_REMOTE_1']],
            'cancel' => ['admin.billing.gocardless.outbound.cancel', ['outbound_payment_id' => 'OUT_REMOTE_1']],
        ];
    }

    private function createOutboundClientNode(): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Outbound Client Node',
            'url' => 'https://outbound-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('outbound-token'),
            'api_token_encrypted' => encrypt('outbound-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
    }

    private function createOutboundConnection(Gym $gym, string $creditorId): GymPaymentConnection
    {
        return GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acc_'.$creditorId,
            'provider_organisation_id' => 'org_'.$creditorId,
            'provider_creditor_id' => $creditorId,
            'access_token' => 'token_'.$creditorId,
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
        ]);
    }

    public function test_gocardless_webhook_records_duration_diagnostics(): void
    {
        config()->set('services.gocardless.webhook_secret', '');
        config()->set('services.gocardless.webhook_secret_sandbox', '');
        config()->set('services.gocardless.webhook_secret_live', '');

        $response = $this->post('/api/webhooks/gocardless', [], ['Webhook-Signature' => 'bad']);

        $response->assertStatus(500);

        $log = AuditLog::query()->where('event', 'gocardless_webhook')->first();
        $this->assertNotNull($log);
        $this->assertSame('missing_secret', data_get($log->new_values, 'verification_status'));
        $this->assertGreaterThan(0, (int) data_get($log->new_values, 'duration_ms'));
    }

    public function test_software_admin_can_view_gocardless_webhook_diagnostics_page(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        AuditLog::query()->create([
            'gym_id' => null,
            'user_id' => null,
            'auditable_type' => 'App\\Models\\System',
            'auditable_id' => 0,
            'event' => 'gocardless_webhook',
            'new_values' => [
                'verification_status' => 'invalid_signature',
                'environment_hint' => 'sandbox',
                'origin' => 'https://api-sandbox.gocardless.com',
                'response_status' => 401,
                'response_message' => 'Invalid signature',
                'events_count' => 0,
                'payload_sha256' => 'abc123',
                'payload_preview' => '{"events":[]}',
            ],
            'notes' => 'Invalid signature',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.billing.gocardless.webhooks'));

        $response->assertOk();
        $response->assertSee('GoCardless Webhook Diagnostics');
        $response->assertSee('admin-gocardless-webhooks-root', false);
        $response->assertSee('Invalid signature');
        $response->assertSee('https://api-sandbox.gocardless.com');
        $response->assertSee('401');
    }

    public function test_gocardless_webhook_diagnostics_json_supports_status_filter(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        AuditLog::query()->create([
            'gym_id' => null,
            'user_id' => null,
            'auditable_type' => 'App\\Models\\System',
            'auditable_id' => 0,
            'event' => 'gocardless_webhook',
            'new_values' => [
                'verification_status' => 'verified',
                'environment_hint' => 'sandbox',
                'origin' => 'https://api-sandbox.gocardless.com',
                'response_status' => 200,
                'response_message' => 'OK',
                'events_count' => 1,
                'event_types' => ['payments.confirmed'],
            ],
            'notes' => 'Verified',
        ]);

        AuditLog::query()->create([
            'gym_id' => null,
            'user_id' => null,
            'auditable_type' => 'App\\Models\\System',
            'auditable_id' => 0,
            'event' => 'gocardless_webhook',
            'new_values' => [
                'verification_status' => 'invalid_signature',
                'environment_hint' => 'live',
                'origin' => 'https://api.gocardless.com',
                'response_status' => 401,
                'response_message' => 'Invalid signature',
                'events_count' => 0,
            ],
            'notes' => 'Invalid signature',
        ]);

        $response = $this->actingAs($admin)->getJson(route('admin.billing.gocardless.webhooks', ['status' => 'verified']));

        $response->assertOk();
        $response->assertJsonPath('totalMatching', 1);
        $response->assertJsonPath('logs.0.verificationStatus', 'verified');
        $response->assertJsonPath('logs.0.environmentHint', 'sandbox');
        $response->assertJsonPath('logs.0.eventTypes.0', 'payments.confirmed');
        $response->assertJsonPath('health.total', 2);
        $response->assertJsonPath('health.verified', 1);
        $response->assertJsonPath('health.invalidSignatures', 1);
        $response->assertJsonPath('eventTypeGroups.0.key', 'payments.*');
        $response->assertJsonPath('eventTypeGroups.0.count', 1);
        $response->assertJsonPath('secret.configured', true);
        $response->assertJsonPath('filterOptions.eventTypes.0', 'payments.confirmed');
    }

    public function test_gocardless_webhook_diagnostics_csv_export_contains_rows(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        AuditLog::query()->create([
            'gym_id' => null,
            'user_id' => null,
            'auditable_type' => 'App\\Models\\System',
            'auditable_id' => 0,
            'event' => 'gocardless_webhook',
            'new_values' => [
                'verification_status' => 'verified',
                'environment_hint' => 'sandbox',
                'origin' => 'https://api-sandbox.gocardless.com',
                'response_status' => 200,
                'response_message' => 'OK',
                'events_count' => 1,
                'event_types' => ['payments.confirmed'],
            ],
            'notes' => 'Verified',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.billing.gocardless.webhooks', ['export' => 'csv']));

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));

        $csv = $response->streamedContent();
        $this->assertStringContainsString('payments.confirmed', $csv);
        $this->assertStringContainsString('verified', $csv);
        $this->assertStringContainsString('https://api-sandbox.gocardless.com', $csv);
    }
}
