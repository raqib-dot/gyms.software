<?php

namespace Tests\Feature\Settings;

use App\Http\Controllers\Settings\GoCardlessConnectionController;
use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class GoCardlessConnectionTest extends TestCase
{
    use RefreshDatabase;

    private ServerNode $adminNode;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.gocardless.partner_client_id' => 'gc_partner_client',
            'services.gocardless.partner_client_secret' => 'gc_partner_secret',
            'services.gocardless.partner_scope' => 'read_write',
            'services.gocardless.authorize_base_sandbox' => 'https://connect-sandbox.gocardless.com/oauth/authorize',
            'services.gocardless.authorize_base_live' => 'https://connect.gocardless.com/oauth/authorize',
            'services.gocardless.access_token_url_sandbox' => 'https://connect-sandbox.gocardless.com/oauth/access_token',
            'services.gocardless.access_token_url_live' => 'https://connect.gocardless.com/oauth/access_token',
        ]);

        $this->adminNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin Node',
            'url' => 'https://europe-01.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config([
            'cluster.node_role' => 'admin',
            'cluster.node_id' => (string) $this->adminNode->uuid,
            'cluster.admin_node_uuid' => (string) $this->adminNode->uuid,
            'app.url' => (string) $this->adminNode->url,
        ]);
        URL::forceRootUrl((string) $this->adminNode->url);
        URL::forceScheme('https');
    }

    public function test_gym_owner_can_start_gocardless_connect_flow(): void
    {
        $owner = $this->createOwner();

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $response->assertRedirect();

        $location = $response->headers->get('Location');

        $this->assertNotNull($location);
        $this->assertStringStartsWith('https://connect-sandbox.gocardless.com/oauth/authorize?', $location);
        $this->assertStringContainsString('client_id=gc_partner_client', $location);
        $this->assertStringContainsString('scope=read_write', $location);
        $this->assertStringContainsString('redirect_uri=', $location);
        $this->assertStringContainsString('state=', $location);
        $response->assertSessionHas('gocardless_connect_state');
        $response->assertSessionHas('gocardless_connect_context.environment', 'sandbox');
    }

    public function test_platform_subdomain_connect_flow_uses_node_callback_origin(): void
    {
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');
        config()->set('app.url', 'https://europe-01.gyms.software');

        $owner = $this->createOwner();

        $response = $this->actingAs($owner)->post('https://flex-fitness.gyms.software/settings/integrations/gocardless/connect', [
            'environment' => 'sandbox',
        ]);

        $response->assertRedirect();

        $location = (string) $response->headers->get('Location');
        $this->assertNotSame('', $location);

        $parts = parse_url($location);
        parse_str((string) ($parts['query'] ?? ''), $query);

        $this->assertSame(
            'https://europe-01.gyms.software/settings/integrations/gocardless/connect/callback',
            (string) ($query['redirect_uri'] ?? '')
        );
    }

    public function test_platform_subdomain_connect_flow_blocks_when_gym_assignment_differs_from_current_node(): void
    {
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        $owner = $this->createOwner();

        $assignedNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Europe Node 01',
            'url' => 'https://europe-01.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $owner->gym()->update([
            'server_node_id' => $assignedNode->id,
            'subdomain' => 'flex-fitness',
        ]);

        $response = $this->actingAs($owner)->post('https://flex-fitness.gyms.software/settings/integrations/gocardless/connect', [
            'environment' => 'sandbox',
        ]);

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('error', 'GoCardless connect is blocked: this gym is assigned to a client node. Open integrations on that gym node URL.');
    }

    public function test_gocardless_test_flow_blocks_when_gym_is_assigned_to_a_client_node_but_running_on_admin_node(): void
    {
        $owner = $this->createOwner();

        $assignedNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Europe Node 01',
            'url' => 'https://europe-01.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $owner->gym()->update([
            'server_node_id' => $assignedNode->id,
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'gc_sandbox_access',
            'provider_creditor_id' => 'CR_NODE_MISMATCH_1',
            'provider_organisation_id' => 'ORG_NODE_MISMATCH_1',
            'metadata' => [
                'creditor_verification_status' => 'successful',
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.test'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas(
            'error',
            'GoCardless test is blocked: this gym is assigned to a client node. Run the test from the hosting node.'
        );
    }

    public function test_callback_persists_a_connected_gocardless_account_for_the_gym(): void
    {
        Http::fake([
            'https://connect.gocardless.com/oauth/access_token' => Http::response([
                'access_token' => 'gc_live_access',
                'refresh_token' => 'gc_live_refresh',
                'expires_in' => 3600,
                'organisation_id' => 'org_live_123',
                'creditor_id' => 'cr_live_123',
                'merchant_id' => 'acc_live_123',
            ], 200),
            'https://api.gocardless.com/creditors/cr_live_123' => Http::response([
                'creditors' => [
                    'id' => 'cr_live_123',
                    'verification_status' => 'successful',
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();

        $startResponse = $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'live',
        ]);

        $state = session('gocardless_connect_state');

        $this->assertNotEmpty($state);

        $callbackResponse = $this->actingAs($owner)->get(route('settings.integrations.gocardless.connect.callback', [
            'code' => 'oauth_code_live',
            'state' => $state,
        ]));

        $callbackResponse->assertRedirect(route('settings.integrations'));
        $callbackResponse->assertSessionHas('success');

        $connection = GymPaymentConnection::query()
            ->where('gym_id', $owner->gym_id)
            ->where('provider', 'gocardless')
            ->first();

        $this->assertNotNull($connection);
        $this->assertSame('live', $connection->environment);
        $this->assertSame('connected', $connection->status);
        $this->assertSame('org_live_123', $connection->provider_organisation_id);
        $this->assertSame('cr_live_123', $connection->provider_creditor_id);
        $this->assertSame('acc_live_123', $connection->provider_account_id);
        $this->assertSame('gc_live_access', $connection->access_token);

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://connect.gocardless.com/oauth/access_token'
                && $request['code'] === 'oauth_code_live'
                && $request['client_id'] === 'gc_partner_client'
                && $request['client_secret'] === 'gc_partner_secret'
                && $request['grant_type'] === 'authorization_code';
        });
    }

    public function test_callback_can_complete_without_authenticated_user_when_state_cache_exists(): void
    {
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        Http::fake([
            'https://connect-sandbox.gocardless.com/oauth/access_token' => Http::response([
                'access_token' => 'gc_sandbox_access',
                'refresh_token' => 'gc_sandbox_refresh',
                'expires_in' => 3600,
                'organisation_id' => 'org_sandbox_123',
                'creditor_id' => 'cr_sandbox_123',
                'merchant_id' => 'acc_sandbox_123',
            ], 200),
            'https://api-sandbox.gocardless.com/creditors/cr_sandbox_123' => Http::response([
                'creditors' => [
                    'id' => 'cr_sandbox_123',
                    'verification_status' => 'successful',
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();
        $owner->gym()->update([
            'subdomain' => 'flex-fitness',
        ]);

        $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $state = (string) session('gocardless_connect_state', '');
        $this->assertNotSame('', $state);

        session()->forget([
            'gocardless_connect_state',
            'gocardless_connect_context',
        ]);
        Auth::guard('web')->logout();

        $callbackResponse = $this->get(route('settings.integrations.gocardless.connect.callback', [
            'code' => 'oauth_code_sandbox',
            'state' => $state,
        ]));

        $callbackResponse->assertRedirect();

        $location = (string) $callbackResponse->headers->get('Location', '');
        $this->assertStringStartsWith('https://flex-fitness.gyms.software/settings/integrations?', $location);
        $this->assertStringContainsString('gocardless_connect_result=success', $location);
        $this->assertStringContainsString('gocardless_connect_message=GoCardless%20connected%20successfully.', $location);

        $connection = GymPaymentConnection::query()
            ->where('gym_id', $owner->gym_id)
            ->where('provider', 'gocardless')
            ->first();

        $this->assertNotNull($connection);
        $this->assertSame('sandbox', $connection->environment);
        $this->assertSame('connected', $connection->status);
    }

    public function test_authenticated_callback_on_node_host_redirects_back_to_gym_host_integrations(): void
    {
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        Http::fake([
            'https://connect-sandbox.gocardless.com/oauth/access_token' => Http::response([
                'access_token' => 'gc_sandbox_access',
                'refresh_token' => 'gc_sandbox_refresh',
                'expires_in' => 3600,
                'organisation_id' => 'org_sandbox_123',
                'creditor_id' => 'cr_sandbox_123',
                'merchant_id' => 'acc_sandbox_123',
            ], 200),
            'https://api-sandbox.gocardless.com/creditors/cr_sandbox_123' => Http::response([
                'creditors' => [
                    'id' => 'cr_sandbox_123',
                    'verification_status' => 'successful',
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();
        $owner->gym()->update([
            'subdomain' => 'i4i-gym',
        ]);

        $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $state = (string) session('gocardless_connect_state', '');
        $this->assertNotSame('', $state);

        $callbackResponse = $this->actingAs($owner)->get('https://uk-london.gyms.software/settings/integrations/gocardless/connect/callback?code=oauth_code_sandbox&state=' . urlencode($state));

        $callbackResponse->assertRedirect('https://i4i-gym.gyms.software/settings/integrations');
        $callbackResponse->assertSessionHas('success');
    }

    public function test_callback_flags_action_required_when_creditor_verification_is_incomplete(): void
    {
        Http::fake([
            'https://connect-sandbox.gocardless.com/oauth/access_token' => Http::response([
                'access_token' => 'gc_sandbox_access',
                'refresh_token' => 'gc_sandbox_refresh',
                'expires_in' => 3600,
                'organisation_id' => 'org_sandbox_123',
                'creditor_id' => 'cr_sandbox_123',
                'merchant_id' => 'acc_sandbox_123',
            ], 200),
            'https://api-sandbox.gocardless.com/creditors/cr_sandbox_123' => Http::response([
                'creditors' => [
                    'id' => 'cr_sandbox_123',
                    'verification_status' => 'action_required',
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();

        $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $state = (string) session('gocardless_connect_state', '');
        $this->assertNotSame('', $state);

        $callbackResponse = $this->actingAs($owner)->get(route('settings.integrations.gocardless.connect.callback', [
            'code' => 'oauth_code_sandbox',
            'state' => $state,
        ]));

        $callbackResponse->assertRedirect(route('settings.integrations'));
        $callbackResponse->assertSessionHas('error');

        $connection = GymPaymentConnection::query()
            ->where('gym_id', $owner->gym_id)
            ->where('provider', 'gocardless')
            ->first();

        $this->assertNotNull($connection);
        $this->assertSame('action_required', data_get($connection->metadata, 'creditor_verification_status'));
    }

    public function test_callback_flags_pending_verification_when_creditor_status_is_unknown(): void
    {
        Http::fake([
            'https://connect-sandbox.gocardless.com/oauth/access_token' => Http::response([
                'access_token' => 'gc_sandbox_access',
                'refresh_token' => 'gc_sandbox_refresh',
                'expires_in' => 3600,
                'organisation_id' => 'org_sandbox_123',
                'creditor_id' => 'cr_sandbox_123',
                'merchant_id' => 'acc_sandbox_123',
            ], 200),
            'https://api-sandbox.gocardless.com/creditors/cr_sandbox_123' => Http::response([
                'creditors' => [
                    'id' => 'cr_sandbox_123',
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();

        $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $state = (string) session('gocardless_connect_state', '');
        $this->assertNotSame('', $state);

        $callbackResponse = $this->actingAs($owner)->get(route('settings.integrations.gocardless.connect.callback', [
            'code' => 'oauth_code_sandbox',
            'state' => $state,
        ]));

        $callbackResponse->assertRedirect(route('settings.integrations'));
        $callbackResponse->assertSessionHas('error');

        $connection = GymPaymentConnection::query()
            ->where('gym_id', $owner->gym_id)
            ->where('provider', 'gocardless')
            ->first();

        $this->assertNotNull($connection);
        $this->assertSame('unknown', data_get($connection->metadata, 'creditor_verification_status'));
    }

    public function test_callback_flags_setup_required_when_custom_payment_pages_are_disabled(): void
    {
        Http::fake([
            'https://connect-sandbox.gocardless.com/oauth/access_token' => Http::response([
                'access_token' => 'gc_sandbox_access',
                'refresh_token' => 'gc_sandbox_refresh',
                'expires_in' => 3600,
                'organisation_id' => 'org_sandbox_123',
                'creditor_id' => 'cr_sandbox_123',
                'merchant_id' => 'acc_sandbox_123',
            ], 200),
            'https://api-sandbox.gocardless.com/creditors/cr_sandbox_123' => Http::response([
                'creditors' => [
                    'id' => 'cr_sandbox_123',
                    'verification_status' => 'successful',
                    'custom_payment_pages_enabled' => false,
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();

        $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $state = (string) session('gocardless_connect_state', '');
        $this->assertNotSame('', $state);

        $callbackResponse = $this->actingAs($owner)->get(route('settings.integrations.gocardless.connect.callback', [
            'code' => 'oauth_code_sandbox',
            'state' => $state,
        ]));

        $callbackResponse->assertRedirect(route('settings.integrations'));
        $callbackResponse->assertSessionHas('error');

        $connection = GymPaymentConnection::query()
            ->where('gym_id', $owner->gym_id)
            ->where('provider', 'gocardless')
            ->first();

        $this->assertNotNull($connection);
        $this->assertSame('successful', data_get($connection->metadata, 'creditor_verification_status'));
        $this->assertFalse((bool) data_get($connection->metadata, 'creditor_custom_payment_pages_enabled'));
    }

    public function test_callback_flags_setup_required_when_creditor_has_no_active_scheme_identifiers(): void
    {
        Http::fake([
            'https://connect-sandbox.gocardless.com/oauth/access_token' => Http::response([
                'access_token' => 'gc_sandbox_access',
                'refresh_token' => 'gc_sandbox_refresh',
                'expires_in' => 3600,
                'organisation_id' => 'org_sandbox_123',
                'creditor_id' => 'cr_sandbox_124',
                'merchant_id' => 'acc_sandbox_124',
            ], 200),
            'https://api-sandbox.gocardless.com/creditors/cr_sandbox_124' => Http::response([
                'creditors' => [
                    'id' => 'cr_sandbox_124',
                    'verification_status' => 'successful',
                    'custom_payment_pages_enabled' => true,
                    'scheme_identifiers' => [],
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();

        $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $state = (string) session('gocardless_connect_state', '');
        $this->assertNotSame('', $state);

        $callbackResponse = $this->actingAs($owner)->get(route('settings.integrations.gocardless.connect.callback', [
            'code' => 'oauth_code_sandbox',
            'state' => $state,
        ]));

        $callbackResponse->assertRedirect(route('settings.integrations'));
        $callbackResponse->assertSessionHas('error');

        $connection = GymPaymentConnection::query()
            ->where('gym_id', $owner->gym_id)
            ->where('provider', 'gocardless')
            ->first();

        $this->assertNotNull($connection);
        $this->assertSame('successful', data_get($connection->metadata, 'creditor_verification_status'));
        $this->assertSame(0, data_get($connection->metadata, 'creditor_scheme_identifier_total'));
        $this->assertSame(0, data_get($connection->metadata, 'creditor_active_scheme_identifier_count'));
    }

    public function test_guest_callback_without_state_redirects_to_gym_login(): void
    {
        $response = $this->get(route('settings.integrations.gocardless.connect.callback'));

        $response->assertRedirect(route('gym.login'));
        $response->assertSessionHas('error', 'GoCardless connection could not be verified.');
    }

    public function test_integrations_page_consumes_gocardless_callback_success_query_into_flash_message(): void
    {
        $owner = $this->createOwner();

        $response = $this->actingAs($owner)->get(route('settings.integrations', [
            GoCardlessConnectionController::CALLBACK_RESULT_QUERY_KEY => 'success',
            GoCardlessConnectionController::CALLBACK_MESSAGE_QUERY_KEY => 'Connected via callback.',
        ]));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('success', 'Connected via callback.');
    }

    public function test_integrations_page_consumes_gocardless_callback_error_query_with_default_message(): void
    {
        $owner = $this->createOwner();

        $response = $this->actingAs($owner)->get(route('settings.integrations', [
            GoCardlessConnectionController::CALLBACK_RESULT_QUERY_KEY => 'error',
        ]));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('error', 'GoCardless connection could not be completed. Please retry.');
    }

    public function test_callback_resolves_creditor_id_when_token_payload_omits_it(): void
    {
        Http::fake([
            'https://connect-sandbox.gocardless.com/oauth/access_token' => Http::response([
                'access_token' => 'gc_sandbox_access',
                'refresh_token' => 'gc_sandbox_refresh',
                'expires_in' => 3600,
                'organisation_id' => 'org_sandbox_123',
                'merchant_id' => 'acc_sandbox_123',
            ], 200),
            'https://api-sandbox.gocardless.com/creditors/cr_sandbox_456' => Http::response([
                'creditors' => [
                    'id' => 'cr_sandbox_456',
                    'verification_status' => 'successful',
                ],
            ], 200),
            'https://api-sandbox.gocardless.com/creditors*' => Http::response([
                'creditors' => [
                    [
                        'id' => 'cr_sandbox_456',
                        'links' => [
                            'organisation' => 'org_sandbox_123',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();

        $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $state = session('gocardless_connect_state');

        $callbackResponse = $this->actingAs($owner)->get(route('settings.integrations.gocardless.connect.callback', [
            'code' => 'oauth_code_sandbox',
            'state' => $state,
        ]));

        $callbackResponse->assertRedirect(route('settings.integrations'));
        $callbackResponse->assertSessionHas('success');

        $connection = GymPaymentConnection::query()
            ->where('gym_id', $owner->gym_id)
            ->where('provider', 'gocardless')
            ->first();

        $this->assertNotNull($connection);
        $this->assertSame('cr_sandbox_456', $connection->provider_creditor_id);

        Http::assertSent(function (HttpRequest $request): bool {
            return str_starts_with($request->url(), 'https://api-sandbox.gocardless.com/creditors')
                && $request->hasHeader('Authorization')
                && $request->hasHeader('GoCardless-Version');
        });
    }

    public function test_staff_without_permission_cannot_disconnect_gocardless(): void
    {
        $gym = $this->createGymWithCurrentPlan();
        $trainer = User::factory()->trainer()->create([
            'gym_id' => $gym->id,
        ]);

        $connection = GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'trainer-forbidden',
            'connected_at' => now(),
        ]);

        $response = $this->actingAs($trainer)->delete(route('settings.integrations.gocardless.connect.disconnect'));

        $response->assertForbidden();
        $this->assertDatabaseHas('gym_payment_connections', [
            'id' => $connection->id,
            'provider' => 'gocardless',
        ]);
    }

    public function test_owner_disconnect_revokes_remote_partner_token_before_clearing_local_connection(): void
    {
        Http::fake([
            'https://connect-sandbox.gocardless.com/oauth/introspect' => Http::response([
                'active' => true,
                'organisation_id' => 'OR_DISCONNECT_1',
            ], 200),
            'https://connect-sandbox.gocardless.com/oauth/revoke' => Http::response('', 200),
        ]);

        $owner = $this->createOwner();

        $connection = GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'gc_disconnect_token_1',
            'refresh_token' => 'gc_disconnect_refresh_1',
            'provider_account_id' => 'acc_disconnect_1',
            'provider_organisation_id' => 'OR_DISCONNECT_1',
            'provider_creditor_id' => 'CR_DISCONNECT_1',
            'connected_at' => now()->subHour(),
            'last_verified_at' => now()->subMinutes(5),
        ]);

        $response = $this->actingAs($owner)->delete(route('settings.integrations.gocardless.connect.disconnect'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('success', 'GoCardless disconnected.');

        $refreshed = $connection->fresh();
        $this->assertNotNull($refreshed);
        $this->assertSame('disconnected', $refreshed->status);
        $this->assertNull($refreshed->access_token);
        $this->assertNull($refreshed->refresh_token);

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://connect-sandbox.gocardless.com/oauth/introspect'
            && $request->method() === 'POST'
            && $request['token'] === 'gc_disconnect_token_1'
            && $request->hasHeader('Authorization'));

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://connect-sandbox.gocardless.com/oauth/revoke'
            && $request->method() === 'POST'
            && $request['token'] === 'gc_disconnect_token_1'
            && $request->hasHeader('Authorization'));
    }

    public function test_owner_disconnect_is_blocked_when_remote_revoke_fails_so_token_is_not_lost(): void
    {
        Http::fake([
            'https://connect-sandbox.gocardless.com/oauth/introspect' => Http::response([
                'active' => true,
                'organisation_id' => 'OR_DISCONNECT_2',
            ], 200),
            'https://connect-sandbox.gocardless.com/oauth/revoke' => Http::response([
                'error' => 'server_error',
            ], 500),
        ]);

        $owner = $this->createOwner();

        $connection = GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'gc_disconnect_token_2',
            'refresh_token' => 'gc_disconnect_refresh_2',
            'provider_account_id' => 'acc_disconnect_2',
            'provider_organisation_id' => 'OR_DISCONNECT_2',
            'provider_creditor_id' => 'CR_DISCONNECT_2',
            'connected_at' => now()->subHour(),
            'last_verified_at' => now()->subMinutes(5),
        ]);

        $response = $this->actingAs($owner)->delete(route('settings.integrations.gocardless.connect.disconnect'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('error');

        $refreshed = $connection->fresh();
        $this->assertNotNull($refreshed);
        $this->assertSame('connected', $refreshed->status);
        $this->assertSame('gc_disconnect_token_2', (string) $refreshed->access_token);
        $this->assertSame('gc_disconnect_refresh_2', (string) $refreshed->refresh_token);
    }

    public function test_connect_flow_is_blocked_when_platform_partner_config_is_missing(): void
    {
        config([
            'services.gocardless.partner_client_id' => '',
            'services.gocardless.partner_client_secret' => '',
        ]);

        $owner = $this->createOwner();

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('error');
        $this->assertDatabaseCount('gym_payment_connections', 0);
    }

    public function test_connect_flow_can_use_db_backed_partner_config_when_env_config_is_empty(): void
    {
        config([
            'services.gocardless.partner_client_id' => '',
            'services.gocardless.partner_client_secret' => '',
            'services.gocardless.partner_scope' => '',
            'services.gocardless.authorize_base_sandbox' => '',
            'services.gocardless.access_token_url_sandbox' => '',
        ]);

        Setting::set('services.gocardless.partner_client_id', 'gc_partner_client_db');
        Setting::set('services.gocardless.partner_client_secret', 'gc_partner_secret_db');
        Setting::set('services.gocardless.partner_scope', 'read_write');
        Setting::set('services.gocardless.authorize_base_sandbox', 'https://connect-sandbox.gocardless.com/oauth/authorize');
        Setting::set('services.gocardless.access_token_url_sandbox', 'https://connect-sandbox.gocardless.com/oauth/access_token');

        $owner = $this->createOwner();

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertNotNull($location);
        $this->assertStringStartsWith('https://connect-sandbox.gocardless.com/oauth/authorize?', $location);
        $this->assertStringContainsString('client_id=gc_partner_client_db', $location);
    }

    public function test_client_node_connect_flow_auto_pulls_partner_config_from_admin_when_local_values_are_missing(): void
    {
        config([
            'cluster.node_role' => 'client',
            'cluster.admin_url' => 'https://admin-node.example.test',
            'cluster.node_id' => 'client-node-uuid-test',
            'cluster.admin_node_uuid' => (string) $this->adminNode->uuid,
            'app.url' => 'https://client-node.example.test',
            'services.gocardless.partner_client_id' => '',
            'services.gocardless.partner_client_secret' => '',
            'services.gocardless.partner_scope' => '',
            'services.gocardless.authorize_base_sandbox' => '',
            'services.gocardless.authorize_base_live' => '',
            'services.gocardless.access_token_url_sandbox' => '',
            'services.gocardless.access_token_url_live' => '',
            'services.gocardless.webhook_secret' => '',
        ]);

        $this->adminNode->forceFill([
            'url' => 'https://admin-node.example.test',
        ])->save();

        $currentNode = ServerNode::query()->create([
            'uuid' => 'client-node-uuid-test',
            'name' => 'Client Node for Auto Pull',
            'url' => 'https://client-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        Http::fake([
            'https://admin-node.example.test/api/internal/config/gocardless*' => Http::response([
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
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();
        $owner->gym()->update(['server_node_id' => $currentNode->id]);

        $response = $this->withoutMiddleware(EnsureGymHasCurrentPlan::class)
            ->actingAs($owner)
            ->post(route('settings.integrations.gocardless.connect.start'), [
                'environment' => 'sandbox',
            ]);

        $response->assertRedirect();

        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://connect-sandbox.gocardless.com/oauth/authorize?', $location);
        $this->assertStringContainsString('client_id=gc_partner_client_admin', $location);
        $this->assertSame('gc_partner_client_admin', Setting::get('services.gocardless.partner_client_id'));
        $this->assertSame('gc_partner_secret_admin', Setting::get('services.gocardless.partner_client_secret'));
        $this->assertSame('whsec_admin', Setting::get('services.gocardless.webhook_secret'));

        Http::assertSent(function (HttpRequest $request): bool {
            return str_starts_with($request->url(), 'https://admin-node.example.test/api/internal/config/gocardless');
        });
    }

    public function test_client_node_connect_flow_remains_blocked_when_admin_partner_config_pull_fails(): void
    {
        config([
            'cluster.node_role' => 'client',
            'cluster.admin_url' => 'https://admin-node.example.test',
            'cluster.node_id' => 'client-node-uuid-test',
            'cluster.admin_node_uuid' => (string) $this->adminNode->uuid,
            'app.url' => 'https://client-node.example.test',
            'services.gocardless.partner_client_id' => '',
            'services.gocardless.partner_client_secret' => '',
            'services.gocardless.partner_scope' => '',
            'services.gocardless.authorize_base_sandbox' => '',
            'services.gocardless.authorize_base_live' => '',
            'services.gocardless.access_token_url_sandbox' => '',
            'services.gocardless.access_token_url_live' => '',
            'services.gocardless.webhook_secret' => '',
        ]);

        $this->adminNode->forceFill([
            'url' => 'https://admin-node.example.test',
        ])->save();

        $currentNode = ServerNode::query()->create([
            'uuid' => 'client-node-uuid-test',
            'name' => 'Client Node for Auto Pull',
            'url' => 'https://client-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        Http::fake([
            'https://admin-node.example.test/api/internal/config/gocardless*' => Http::response([
                'success' => false,
                'message' => 'partner config unavailable',
            ], 500),
        ]);

        $owner = $this->createOwner();
        $owner->gym()->update(['server_node_id' => $currentNode->id]);

        $response = $this->withoutMiddleware(EnsureGymHasCurrentPlan::class)
            ->actingAs($owner)
            ->post(route('settings.integrations.gocardless.connect.start'), [
                'environment' => 'sandbox',
            ]);

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('error');

        Http::assertSent(function (HttpRequest $request): bool {
            return str_starts_with($request->url(), 'https://admin-node.example.test/api/internal/config/gocardless');
        });
    }

    public function test_integrations_page_hides_legacy_raw_token_form_and_uses_partner_connect_copy(): void
    {
        $owner = $this->createOwner();

        $owner->gym->update([
            'settings' => [
                'integrations' => [
                    'gocardless' => [
                        'access_token' => 'legacy-token',
                        'webhook_secret' => 'legacy-whsec',
                        'sandbox' => true,
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();
        $response->assertSee('Partner Connect');
        $response->assertSee('own GoCardless account for Direct Debit setup', false);
        $response->assertDontSee('gyms.software acts as the platform partner', false);
        $response->assertDontSee('You do not enter API keys on this page', false);
        $response->assertDontSee('Legacy raw token settings are no longer used', false);
        $response->assertDontSee('Save GoCardless Settings');
        $response->assertDontSee('Access token');
    }

    public function test_integrations_page_loads_when_gocardless_storage_is_missing(): void
    {
        $owner = $this->createOwner();

        Schema::dropIfExists('gym_payment_connections');
        // storageReady memoizes "yes" per process; createOwner may already
        // have asked, so the drop must forget that answer.
        GymPaymentConnection::flushStorageReadyMemo();

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();
        $response->assertSee('GoCardless');
        $response->assertSee('Not connected');
    }

    public function test_integrations_page_uses_connect_link_flow_and_wider_environment_select(): void
    {
        $owner = $this->createOwner();

        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'gc_sandbox_access',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();
        $response->assertSee('"basePath":"/settings/integrations/gocardless/connect"', false);
        $response->assertSee('"selected":"sandbox"', false);
        $response->assertSee('"action":"/settings/integrations/gocardless/test"', false);
        $response->assertSee('Open GoCardless member operations');
        $response->assertSee('"href":"/gym/payments/gocardless"', false);
        $response->assertSee('"href":"/payments?provider=gocardless"', false);
    }

    public function test_integrations_page_shows_setup_required_message_when_creditor_verification_needs_action(): void
    {
        $owner = $this->createOwner();

        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'gc_sandbox_access',
            'provider_creditor_id' => 'CR_TEST_123',
            'metadata' => [
                'creditor_verification_status' => 'action_required',
                'creditor_onboarding_url' => 'https://verify-sandbox.gocardless.com',
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();
        $response->assertSee('Setup required');
        $response->assertSee('Complete setup in GoCardless');
        $response->assertSee('https://verify-sandbox.gocardless.com');
    }

    public function test_integrations_page_shows_setup_required_when_connection_is_missing_access_token(): void
    {
        $owner = $this->createOwner();

        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => null,
            'provider_creditor_id' => 'CR_TEST_MISSING_TOKEN',
            'provider_organisation_id' => 'ORG_TEST_MISSING_TOKEN',
            'metadata' => [
                'creditor_verification_status' => 'successful',
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();
        $response->assertSee('Setup required');
        $response->assertSee('GoCardless connection record is missing an access token. Reconnect this gym account.');
    }

    public function test_gocardless_test_endpoint_blocks_when_account_setup_is_incomplete(): void
    {
        $owner = $this->createOwner();

        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'gc_sandbox_access',
            'provider_creditor_id' => 'CR_TEST_123',
            'metadata' => [
                'creditor_verification_status' => 'action_required',
                'creditor_onboarding_url' => 'https://verify-sandbox.gocardless.com',
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.test'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas(
            'error',
            'GoCardless test failed: This GoCardless account still needs additional onboarding details before payments can start. Complete setup in GoCardless: https://verify-sandbox.gocardless.com'
        );
    }

    public function test_gocardless_test_endpoint_blocks_when_creditor_verification_is_unknown(): void
    {
        Http::fake([
            'https://api-sandbox.gocardless.com/creditors/CR_TEST_124' => Http::response([
                'creditors' => [
                    'id' => 'CR_TEST_124',
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();

        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'gc_sandbox_access',
            'provider_creditor_id' => 'CR_TEST_124',
            'metadata' => [
                'creditor_verification_status' => 'unknown',
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.test'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('error');
    }

    public function test_gocardless_test_endpoint_blocks_when_custom_payment_pages_are_disabled(): void
    {
        Http::fake([
            'https://api-sandbox.gocardless.com/creditors/CR_TEST_125' => Http::response([
                'creditors' => [
                    'id' => 'CR_TEST_125',
                    'verification_status' => 'successful',
                    'custom_payment_pages_enabled' => false,
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();

        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'gc_sandbox_access',
            'provider_creditor_id' => 'CR_TEST_125',
            'metadata' => [
                'creditor_verification_status' => 'successful',
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.test'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('error');
    }

    public function test_gocardless_test_endpoint_blocks_when_creditor_has_no_active_scheme_identifiers(): void
    {
        Http::fake([
            'https://api-sandbox.gocardless.com/creditors/CR_TEST_126' => Http::response([
                'creditors' => [
                    'id' => 'CR_TEST_126',
                    'verification_status' => 'successful',
                    'custom_payment_pages_enabled' => true,
                    'scheme_identifiers' => [],
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();

        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'gc_sandbox_access',
            'provider_creditor_id' => 'CR_TEST_126',
            'metadata' => [
                'creditor_verification_status' => 'successful',
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.test'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('error');
    }

    public function test_gocardless_test_endpoint_blocks_when_creditor_is_already_connected_to_another_gym(): void
    {
        Http::fake([
            'https://api-sandbox.gocardless.com/creditors/CR_DUPLICATE_1' => Http::response([
                'creditors' => [
                    'id' => 'CR_DUPLICATE_1',
                    'verification_status' => 'successful',
                    'custom_payment_pages_enabled' => true,
                    'links' => [
                        'organisation' => 'ORG_DUPLICATE_1',
                    ],
                    'scheme_identifiers' => [
                        [
                            'status' => 'active',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();

        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'gc_sandbox_access',
            'provider_creditor_id' => 'CR_DUPLICATE_1',
            'provider_organisation_id' => 'ORG_DUPLICATE_1',
            'metadata' => [
                'creditor_verification_status' => 'successful',
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $otherGym = $this->createGymWithCurrentPlan();
        GymPaymentConnection::query()->create([
            'gym_id' => $otherGym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'gc_sandbox_access_other',
            'provider_creditor_id' => 'CR_DUPLICATE_1',
            'provider_organisation_id' => 'ORG_DUPLICATE_1',
            'metadata' => [
                'creditor_verification_status' => 'successful',
            ],
            'connected_at' => now()->subHour(),
            'last_verified_at' => now()->subHour(),
        ]);

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.test'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('error');
    }

    public function test_gocardless_test_endpoint_blocks_when_creditor_has_historical_links_to_another_gym(): void
    {
        Http::fake([
            'https://api-sandbox.gocardless.com/creditors/CR_DUPLICATE_2' => Http::response([
                'creditors' => [
                    'id' => 'CR_DUPLICATE_2',
                    'verification_status' => 'successful',
                    'custom_payment_pages_enabled' => true,
                    'links' => [
                        'organisation' => 'ORG_DUPLICATE_2',
                    ],
                    'scheme_identifiers' => [
                        [
                            'status' => 'active',
                        ],
                    ],
                ],
            ], 200),
        ]);

        $owner = $this->createOwner();

        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'gc_sandbox_access',
            'provider_creditor_id' => 'CR_DUPLICATE_2',
            'provider_organisation_id' => 'ORG_DUPLICATE_2',
            'metadata' => [
                'creditor_verification_status' => 'successful',
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $otherGym = $this->createGymWithCurrentPlan();
        GymPaymentConnection::query()->create([
            'gym_id' => $otherGym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'disconnected',
            'access_token' => null,
            'provider_creditor_id' => 'CR_DUPLICATE_2',
            'provider_organisation_id' => 'ORG_DUPLICATE_2',
            'metadata' => [
                'creditor_verification_status' => 'successful',
            ],
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.test'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas(
            'error',
            'GoCardless test failed: this creditor was previously linked to another gym record in the platform. Disconnect and reconnect with the correct gym merchant account to restore a one-to-one mapping.'
        );
    }

    public function test_integrations_page_csp_form_action_includes_logged_in_gym_canonical_origin(): void
    {
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        $owner = $this->createOwner();
        $owner->gym()->update([
            'subdomain' => 'flex-fitness',
        ]);

        $response = $this->actingAs($owner)->get('https://europe-01.gyms.software/settings/integrations');

        $response->assertOk();
        $csp = (string) $response->headers->get('Content-Security-Policy', '');
        $this->assertStringContainsString("form-action 'self'", $csp);
        $this->assertStringContainsString('https://europe-01.gyms.software', $csp);
    }

    public function test_connect_start_bootstraps_missing_gocardless_storage_tables_automatically(): void
    {
        $owner = $this->createOwner();

        Schema::dropIfExists('gym_payment_connections');
        Schema::dropIfExists('member_billing_profiles');
        Schema::dropIfExists('billing_intents');
        // storageReady memoizes "yes" per process; createOwner may already
        // have asked, so the drops must forget those answers.
        GymPaymentConnection::flushStorageReadyMemo();
        MemberBillingProfile::flushStorageReadyMemo();

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $response->assertRedirect();
        $this->assertStringStartsWith(
            'https://connect-sandbox.gocardless.com/oauth/authorize?',
            (string) $response->headers->get('Location')
        );
        $this->assertTrue(Schema::hasTable('gym_payment_connections'));
        $this->assertTrue(Schema::hasTable('member_billing_profiles'));
        $this->assertTrue(Schema::hasTable('billing_intents'));
    }

    public function test_gym_owner_can_start_gocardless_connect_flow_via_get_route(): void
    {
        $owner = $this->createOwner();

        $response = $this->actingAs($owner)->get(route('settings.integrations.gocardless.connect.start', [
            'environment' => 'sandbox',
        ]));

        $response->assertRedirect();

        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://connect-sandbox.gocardless.com/oauth/authorize?', $location);
        $this->assertStringContainsString('client_id=gc_partner_client', $location);
    }

    public function test_connect_flow_blocks_with_clear_error_when_current_node_registry_entry_is_missing(): void
    {
        $owner = $this->createOwner();

        $this->adminNode->delete();

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('error', 'GoCardless connect is blocked: admin node registry entry is missing.');
    }

    public function test_callback_clears_legacy_gocardless_token_settings_when_oauth_connection_is_saved(): void
    {
        Http::fake([
            'https://connect-sandbox.gocardless.com/oauth/access_token' => Http::response([
                'access_token' => 'gc_sandbox_access',
                'refresh_token' => 'gc_sandbox_refresh',
                'expires_in' => 3600,
                'organisation_id' => 'org_sandbox_123',
                'creditor_id' => 'cr_sandbox_123',
                'merchant_id' => 'acc_sandbox_123',
            ], 200),
        ]);

        $owner = $this->createOwner();

        $owner->gym->update([
            'settings' => [
                'integrations' => [
                    'gocardless' => [
                        'access_token' => 'legacy-token',
                        'webhook_secret' => 'legacy-whsec',
                        'sandbox' => true,
                    ],
                ],
            ],
        ]);

        $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $state = session('gocardless_connect_state');

        $callbackResponse = $this->actingAs($owner)->get(route('settings.integrations.gocardless.connect.callback', [
            'code' => 'oauth_code_sandbox',
            'state' => $state,
        ]));

        $callbackResponse->assertRedirect(route('settings.integrations'));

        $gym = Gym::query()->findOrFail($owner->gym_id);

        $this->assertNull($gym->getSetting('integrations.gocardless.access_token'));
        $this->assertNull($gym->getSetting('integrations.gocardless.webhook_secret'));
        $this->assertNull($gym->getSetting('integrations.gocardless.sandbox'));
    }

    public function test_connect_flow_opens_the_sign_up_view_prefilled_with_the_gym_and_owner(): void
    {
        $owner = $this->createOwner();
        $owner->forceFill([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.test',
        ])->save();
        $owner->gym->forceFill(['name' => 'Analytical Gym', 'country' => 'gb'])->save();

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'sandbox',
            'initial_view' => 'signup',
        ]);

        $response->assertRedirect();
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->assertSame('signup', $query['initial_view'] ?? null);
        $this->assertSame([
            'email' => 'ada@example.test',
            'given_name' => 'Ada',
            'family_name' => 'Lovelace',
            'organisation_name' => 'Analytical Gym',
            'country_code' => 'GB',
        ], $query['prefill'] ?? null);
    }

    public function test_connect_flow_defaults_to_the_sign_in_view(): void
    {
        $owner = $this->createOwner();

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'sandbox',
        ]);

        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->assertSame('login', $query['initial_view'] ?? null);
        $this->assertSame($owner->email, $query['prefill']['email'] ?? null);
    }

    public function test_connect_flow_rejects_an_unknown_initial_view(): void
    {
        $owner = $this->createOwner();

        $response = $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), [
            'environment' => 'sandbox',
            'initial_view' => 'dashboard',
        ]);

        $response->assertSessionHasErrors('initial_view');
    }

    public function test_integrations_page_reads_a_stale_account_status_back_from_gocardless(): void
    {
        $owner = $this->createOwner();
        $connection = GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_organisation_id' => 'OR_STALE_1',
            'provider_creditor_id' => 'CR_STALE_1',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subDay(),
            'metadata' => [
                'creditor_verification_status' => 'in_review',
                'creditor_verification_checked_at' => now()->subHour()->toIso8601String(),
            ],
        ]);

        Http::fake([
            'https://api-sandbox.gocardless.com/creditors/CR_STALE_1' => Http::response([
                'creditors' => [
                    'id' => 'CR_STALE_1',
                    'verification_status' => 'successful',
                    'custom_payment_pages_enabled' => true,
                    'scheme_identifiers' => [['status' => 'active']],
                ],
            ]),
        ]);

        $this->actingAs($owner)->get(route('settings.integrations'))->assertOk();

        $this->assertSame('successful', data_get($connection->fresh()->metadata, 'creditor_verification_status'));
    }

    public function test_integrations_page_marks_the_connection_revoked_when_the_token_is_no_longer_active(): void
    {
        $owner = $this->createOwner();
        $connection = GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'revoked_token',
            'provider_organisation_id' => 'OR_REVOKED_1',
            'provider_creditor_id' => 'CR_REVOKED_1',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subDay(),
            'metadata' => [
                'creditor_verification_status' => 'successful',
                'creditor_verification_checked_at' => now()->subHour()->toIso8601String(),
            ],
        ]);

        Http::fake([
            'https://api-sandbox.gocardless.com/*' => Http::response(['error' => ['message' => 'Access token not active']], 401),
            'https://connect-sandbox.gocardless.com/oauth/introspect' => Http::response(['active' => false]),
        ]);

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();
        $this->assertSame('revoked', $connection->fresh()->status);
        $this->assertNull($connection->fresh()->access_token);
    }

    public function test_callback_is_refused_when_this_browser_started_a_different_connection(): void
    {
        Http::fake();
        $owner = $this->createOwner();

        $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), ['environment' => 'sandbox']);
        $firstState = (string) session('gocardless_connect_state');
        $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), ['environment' => 'sandbox']);

        // The first flow's state is still in the cache, but this browser is
        // now expecting the second one.
        $response = $this->actingAs($owner)->get(route('settings.integrations.gocardless.connect.callback', [
            'code' => 'oauth_code_old',
            'state' => $firstState,
        ]));

        $response->assertRedirect();
        Http::assertNothingSent();
        $this->assertNull(GymPaymentConnection::findForGym($owner->gym_id, 'gocardless'));
        $this->assertNull(\Illuminate\Support\Facades\Cache::get('gocardless:connect:state:' . $firstState));
    }

    public function test_cached_state_is_refused_for_a_different_signed_in_colleague(): void
    {
        Http::fake();
        $owner = $this->createOwner();
        $colleague = User::factory()->gymOwner()->create([
            'gym_id' => $owner->gym_id,
            'approved_at' => now(),
        ]);

        $this->actingAs($owner)->post(route('settings.integrations.gocardless.connect.start'), ['environment' => 'sandbox']);
        $state = (string) session('gocardless_connect_state');
        session()->forget(['gocardless_connect_state', 'gocardless_connect_context']);

        $response = $this->actingAs($colleague)->get(route('settings.integrations.gocardless.connect.callback', [
            'code' => 'oauth_code_colleague',
            'state' => $state,
        ]));

        $response->assertRedirect();
        Http::assertNothingSent();
        $this->assertNull(GymPaymentConnection::findForGym($owner->gym_id, 'gocardless'));
    }

    public function test_in_review_banner_links_to_the_gocardless_verification_page(): void
    {
        $owner = $this->createOwner();
        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_creditor_id' => 'CR_REVIEW_BANNER',
            'connected_at' => now(),
            'last_verified_at' => now(),
            'metadata' => [
                'creditor_verification_status' => 'in_review',
                'creditor_verification_checked_at' => now()->toIso8601String(),
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();
        $response->assertSee('"actionUrl":"https://verify-sandbox.gocardless.com","actionLabel":"View verification in GoCardless"', false);
    }

    private function createOwner(): User
    {
        $gym = $this->createGymWithCurrentPlan();

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
    }

    private function createGymWithCurrentPlan(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'gc-connect-' . fake()->unique()->bothify('??##??'),
            'name' => 'GoCardless Connect Plan',
            'description' => 'Billing-enabled plan',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);
    }
}
