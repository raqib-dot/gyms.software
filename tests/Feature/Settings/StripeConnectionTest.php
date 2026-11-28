<?php

namespace Tests\Feature\Settings;

use App\Http\Controllers\Settings\StripeConnectionController;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class StripeConnectionTest extends TestCase
{
    use RefreshDatabase;

    private ServerNode $adminNode;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin Node',
            'url' => 'https://uk-london.gyms.software',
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
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.url' => (string) $this->adminNode->url,
        ]);
        URL::forceRootUrl((string) $this->adminNode->url);
        URL::forceScheme('https');

        Setting::set('services.stripe_connect.enabled', '1', 'string');
        Setting::set('services.stripe_connect.partner_client_id', 'ca_partner_123', 'string');
        Setting::set('services.stripe_connect.partner_client_secret', 'shhh_partner_secret', 'encrypted');
        Setting::set('services.stripe_connect.partner_scope', 'read_write', 'string');
        Setting::set('services.stripe_connect.authorize_base_sandbox', 'https://connect.stripe.com/oauth/authorize', 'string');
        Setting::set('services.stripe_connect.authorize_base_live', 'https://connect.stripe.com/oauth/authorize', 'string');
        Setting::set('services.stripe_connect.token_url_sandbox', 'https://connect.stripe.com/oauth/token', 'string');
        Setting::set('services.stripe_connect.token_url_live', 'https://connect.stripe.com/oauth/token', 'string');
    }

    public function test_gym_owner_can_start_stripe_connect_flow(): void
    {
        $owner = $this->createOwner();

        $response = $this->actingAs($owner)->post(route('settings.integrations.stripe.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $response->assertRedirect();

        $location = (string) $response->headers->get('Location', '');
        $this->assertStringStartsWith('https://connect.stripe.com/oauth/authorize?', $location);
        $this->assertStringContainsString('client_id=ca_partner_123', $location);
        $this->assertStringContainsString('response_type=code', $location);
        $this->assertStringContainsString('scope=read_write', $location);
        $this->assertStringContainsString('redirect_uri=', $location);
        $this->assertStringContainsString('state=', $location);
        $response->assertSessionHas('stripe_connect_state');
        $response->assertSessionHas('stripe_connect_context.environment', 'sandbox');
    }

    public function test_callback_persists_connected_stripe_account_for_the_gym(): void
    {
        Http::fake([
            'https://connect.stripe.com/oauth/token' => Http::response([
                'access_token' => 'sk_live_connected_access',
                'refresh_token' => 'rt_live_connected_refresh',
                'token_type' => 'bearer',
                'scope' => 'read_write',
                'stripe_user_id' => 'acct_live_123',
                'stripe_publishable_key' => 'pk_live_connected',
                'livemode' => true,
            ], 200),
        ]);

        $owner = $this->createOwner();

        $this->actingAs($owner)->post(route('settings.integrations.stripe.connect.start'), [
            'environment' => 'live',
        ]);

        $state = (string) session('stripe_connect_state', '');
        $this->assertNotSame('', $state);

        $callbackResponse = $this->actingAs($owner)->get(route('settings.integrations.stripe.connect.callback', [
            'code' => 'oauth_code_live',
            'state' => $state,
        ]));

        $callbackResponse->assertRedirect(route('settings.integrations'));
        $callbackResponse->assertSessionHas('success');

        $connection = GymPaymentConnection::query()
            ->where('gym_id', $owner->gym_id)
            ->where('provider', 'stripe')
            ->first();

        $this->assertNotNull($connection);
        $this->assertSame('connected', $connection->status);
        $this->assertSame('live', $connection->environment);
        $this->assertSame('acct_live_123', $connection->provider_account_id);
        $this->assertSame('sk_live_connected_access', $connection->access_token);

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://connect.stripe.com/oauth/token'
                && $request['grant_type'] === 'authorization_code'
                && $request['code'] === 'oauth_code_live'
                && $request['client_id'] === 'ca_partner_123'
                && $request['client_secret'] === 'shhh_partner_secret';
        });
    }

    public function test_callback_without_user_redirects_to_gym_integrations_with_query_status(): void
    {
        Http::fake([
            'https://connect.stripe.com/oauth/token' => Http::response([
                'access_token' => 'sk_test_connected_access',
                'refresh_token' => 'rt_test_connected_refresh',
                'token_type' => 'bearer',
                'scope' => 'read_write',
                'stripe_user_id' => 'acct_test_123',
                'stripe_publishable_key' => 'pk_test_connected',
                'livemode' => false,
            ], 200),
        ]);

        $owner = $this->createOwner();
        $owner->gym()->update([
            'subdomain' => 'flex-fitness-gym',
        ]);

        $this->actingAs($owner)->post(route('settings.integrations.stripe.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $state = (string) session('stripe_connect_state', '');
        $this->assertNotSame('', $state);

        session()->forget([
            'stripe_connect_state',
            'stripe_connect_context',
        ]);
        Auth::guard('web')->logout();

        $callbackResponse = $this->get(route('settings.integrations.stripe.connect.callback', [
            'code' => 'oauth_code_sandbox',
            'state' => $state,
        ]));

        $callbackResponse->assertRedirect();
        $location = (string) $callbackResponse->headers->get('Location', '');
        $this->assertStringStartsWith('https://flex-fitness-gym.gyms.software/settings/integrations?', $location);
        $this->assertStringContainsString('stripe_connect_result=success', $location);
        $this->assertStringContainsString('stripe_connect_message=Stripe%20connected%20successfully.', $location);
    }

    public function test_owner_can_disconnect_stripe_connection(): void
    {
        $owner = $this->createOwner();

        GymPaymentConnection::query()->create([
            'gym_id' => $owner->gym_id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_to_disconnect',
            'access_token' => 'sk_test_connected_access',
            'refresh_token' => 'rt_test_connected_refresh',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($owner)->delete(route('settings.integrations.stripe.connect.disconnect'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('success', 'Stripe disconnected.');

        $this->assertDatabaseHas('gym_payment_connections', [
            'gym_id' => $owner->gym_id,
            'provider' => 'stripe',
            'status' => 'disconnected',
            'provider_account_id' => 'acct_to_disconnect',
        ]);
    }

    public function test_callback_rejects_stripe_account_already_connected_to_a_different_gym(): void
    {
        Http::fake([
            'https://connect.stripe.com/oauth/token' => Http::response([
                'access_token' => 'sk_test_connected_access',
                'refresh_token' => 'rt_test_connected_refresh',
                'token_type' => 'bearer',
                'scope' => 'read_write',
                'stripe_user_id' => 'acct_shared_123',
                'stripe_publishable_key' => 'pk_test_connected',
                'livemode' => false,
            ], 200),
        ]);

        $existingOwner = $this->createOwner();
        GymPaymentConnection::query()->create([
            'gym_id' => $existingOwner->gym_id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_shared_123',
            'access_token' => 'existing_access_token',
            'refresh_token' => 'existing_refresh_token',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
        ]);

        $newOwner = $this->createOwner();
        $this->actingAs($newOwner)->post(route('settings.integrations.stripe.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $state = (string) session('stripe_connect_state', '');
        $this->assertNotSame('', $state);

        $callbackResponse = $this->actingAs($newOwner)->get(route('settings.integrations.stripe.connect.callback', [
            'code' => 'oauth_code_sandbox',
            'state' => $state,
        ]));

        $callbackResponse->assertRedirect(route('settings.integrations'));
        $callbackResponse->assertSessionHas('error', 'This Stripe account is already connected to another gym. Disconnect it first before connecting here.');

        $this->assertDatabaseCount('gym_payment_connections', 1);
        $this->assertDatabaseHas('gym_payment_connections', [
            'gym_id' => $existingOwner->gym_id,
            'provider' => 'stripe',
            'provider_account_id' => 'acct_shared_123',
            'status' => 'connected',
        ]);
    }

    public function test_connect_start_blocks_when_gym_assignment_differs_from_current_node(): void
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
            'subdomain' => 'flex-fitness-gym',
        ]);

        $response = $this->actingAs($owner)->post('https://flex-fitness-gym.gyms.software/settings/integrations/stripe/connect', [
            'environment' => 'sandbox',
        ]);

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('error', 'Stripe connect is blocked: this gym is assigned to a client node. Open integrations on that gym node URL.');
    }

    public function test_callback_error_redirects_back_with_actionable_message(): void
    {
        $owner = $this->createOwner();

        $this->actingAs($owner)->post(route('settings.integrations.stripe.connect.start'), [
            'environment' => 'sandbox',
        ]);

        $state = (string) session('stripe_connect_state', '');
        $this->assertNotSame('', $state);

        $response = $this->actingAs($owner)->get(route('settings.integrations.stripe.connect.callback', [
            'state' => $state,
            'error' => 'invalid_grant',
            'error_description' => 'Authorization code expired',
        ]));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('error', 'Stripe connection could not be completed: Authorization code expired');
    }

    private function createOwner(): User
    {
        $gym = $this->createGymWithCurrentPlan();

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    private function createGymWithCurrentPlan(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'stripe-connect-' . fake()->unique()->bothify('??##??'),
            'name' => 'Stripe Connect Plan',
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
