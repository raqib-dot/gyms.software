<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\StripeReconnectRequiredNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class StripeConnectStaleResetTest extends TestCase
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

        // The sweep resolves the platform secret through StripeBillingConfigService,
        // which prefers the settings row over runtime config and the .env file.
        Setting::set('services.stripe.billing_enabled', true, 'boolean');
        Setting::set('services.stripe.key', 'pk_test_stale_sweep', 'string');
        Setting::set('services.stripe.secret', 'sk_test_stale_sweep', 'encrypted');
        Setting::set('services.stripe.webhook_secret', 'whsec_stale_sweep', 'encrypted');
    }

    private function createConnectedGym(string $name, string $accountId, ?int $serverNodeId = null): Gym
    {
        $gym = Gym::factory()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'server_node_id' => $serverNodeId,
            'settings' => [],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => $accountId,
            'access_token' => 'access_token_'.$accountId,
            'refresh_token' => 'refresh_token_'.$accountId,
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
            ],
        ]);

        return $gym;
    }

    private function fakeStripeSaysGone(): void
    {
        Http::fake([
            // Platform key can no longer see the connected account.
            'https://api.stripe.com/v1/accounts/*' => Http::response([
                'error' => [
                    'code' => 'account_invalid',
                    'message' => 'The provided key does not have access to this account.',
                ],
            ], 403),
            // The stored OAuth token is dead too.
            'https://api.stripe.com/v1/account' => Http::response([
                'error' => ['message' => 'Invalid API Key provided.'],
            ], 401),
        ]);
    }

    public function test_dry_run_reports_stale_connections_without_changing_them(): void
    {
        $this->fakeStripeSaysGone();
        $gym = $this->createConnectedGym('Stale Gym', 'acct_stale_1');
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->postJson(route('admin.billing.stripe-connect.reset-stale'), [
            'dry_run' => true,
        ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('dryRun', true);
        $response->assertJsonPath('checked', 1);
        $response->assertJsonPath('stale', 1);
        $response->assertJsonPath('rows.0.gymName', 'Stale Gym');
        $response->assertJsonPath('rows.0.accountId', 'acct_stale_1');
        $response->assertJsonPath('rows.0.nodeName', 'Admin node');

        $this->assertDatabaseHas('gym_payment_connections', [
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'status' => 'connected',
        ]);
    }

    public function test_live_run_disconnects_stale_connections_and_records_audit(): void
    {
        $this->fakeStripeSaysGone();
        $gym = $this->createConnectedGym('Stale Gym', 'acct_stale_1');
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->postJson(route('admin.billing.stripe-connect.reset-stale'), [
            'dry_run' => false,
        ]);

        $response->assertOk();
        $response->assertJsonPath('stale', 1);
        $this->assertStringContainsString('Disconnected 1 of 1', (string) $response->json('message'));

        $this->assertDatabaseHas('gym_payment_connections', [
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'status' => 'disconnected',
            'access_token' => null,
            'refresh_token' => null,
        ]);

        $connection = GymPaymentConnection::query()->where('gym_id', $gym->id)->first();
        $this->assertSame('account_unreachable', data_get($connection->metadata, 'stale_reset.reason'));

        $audit = AuditLog::query()->where('event', 'stripe_connect_admin')->first();
        $this->assertNotNull($audit);
        $this->assertSame('stale_reset', data_get($audit->new_values, 'action'));
    }

    public function test_reachable_connections_are_left_alone(): void
    {
        Http::fake([
            'https://api.stripe.com/v1/accounts/*' => Http::response([
                'id' => 'acct_alive_1',
                'charges_enabled' => true,
            ], 200),
        ]);

        $gym = $this->createConnectedGym('Healthy Gym', 'acct_alive_1');
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->postJson(route('admin.billing.stripe-connect.reset-stale'), [
            'dry_run' => false,
        ]);

        $response->assertOk();
        $response->assertJsonPath('checked', 1);
        $response->assertJsonPath('stale', 0);
        $this->assertStringContainsString('Nothing to reset', (string) $response->json('message'));

        $this->assertDatabaseHas('gym_payment_connections', [
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'status' => 'connected',
        ]);
    }

    public function test_ambiguous_stripe_answers_leave_the_connection_alone(): void
    {
        Http::fake([
            'https://api.stripe.com/*' => Http::response(['error' => ['message' => 'Server error.']], 500),
        ]);

        $gym = $this->createConnectedGym('Unverifiable Gym', 'acct_unknown_1');
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->postJson(route('admin.billing.stripe-connect.reset-stale'), [
            'dry_run' => false,
        ]);

        $response->assertOk();
        $response->assertJsonPath('stale', 0);

        $this->assertDatabaseHas('gym_payment_connections', [
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'status' => 'connected',
        ]);
    }

    public function test_reset_sweeps_client_nodes_and_flips_local_shadow_rows(): void
    {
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

        $gym = $this->createConnectedGym('Remote Stale Gym', 'acct_remote_stale_1', $clientNode->id);

        Http::fake([
            'https://uk-node.example.test/api/internal/billing/stripe-connect/reset-stale*' => Http::response([
                'success' => true,
                'dry_run' => false,
                'checked' => 1,
                'stale' => 1,
                'rows' => [
                    [
                        'gym_id' => 99,
                        'gym_uuid' => (string) $gym->uuid,
                        'gym_name' => 'Remote Stale Gym',
                        'account_id' => 'acct_remote_stale_1',
                        'environment' => 'sandbox',
                        'reason' => 'token_revoked',
                        'description' => 'Stripe rejected the stored access token',
                    ],
                ],
            ], 200),
            'https://api.stripe.com/*' => Http::response(['error' => ['message' => 'Server error.']], 500),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->postJson(route('admin.billing.stripe-connect.reset-stale'), [
            'dry_run' => false,
        ]);

        $response->assertOk();
        $response->assertJsonPath('stale', 1);
        $response->assertJsonPath('rows.0.gymName', 'Remote Stale Gym');
        $response->assertJsonPath('rows.0.nodeName', 'UK Client Node');

        // The admin-local shadow row follows the hosting node's reset.
        $this->assertDatabaseHas('gym_payment_connections', [
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'status' => 'disconnected',
            'access_token' => null,
        ]);

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->method() === 'POST'
                && str_contains($request->url(), '/api/internal/billing/stripe-connect/reset-stale');
        });
    }

    public function test_non_software_admin_cannot_run_the_reset(): void
    {
        $owner = User::factory()->gymOwner()->create();

        $response = $this->actingAs($owner)->postJson(route('admin.billing.stripe-connect.reset-stale'), [
            'dry_run' => true,
        ]);

        $response->assertForbidden();
    }

    public function test_live_reset_emails_gym_owners_a_reconnect_link(): void
    {
        Notification::fake();
        $this->fakeStripeSaysGone();
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        $gym = $this->createConnectedGym('Stale Gym', 'acct_stale_1');
        $gym->forceFill(['subdomain' => 'stale-gym'])->save();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner@stale-gym.test',
        ]);
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->postJson(route('admin.billing.stripe-connect.reset-stale'), [
            'dry_run' => false,
        ]);

        $response->assertOk();
        $response->assertJsonPath('ownersEmailed', 1);
        $this->assertStringContainsString('Emailed 1 gym owner a reconnect link.', (string) $response->json('message'));

        Notification::assertSentTo(
            $owner,
            StripeReconnectRequiredNotification::class,
            function (StripeReconnectRequiredNotification $notification): bool {
                return $notification->integrationsUrl() === 'https://stale-gym.gyms.software/settings/integrations';
            }
        );
    }

    public function test_dry_run_sends_no_reconnect_emails(): void
    {
        Notification::fake();
        $this->fakeStripeSaysGone();

        $gym = $this->createConnectedGym('Stale Gym', 'acct_stale_1');
        User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $this->actingAs($admin)->postJson(route('admin.billing.stripe-connect.reset-stale'), [
            'dry_run' => true,
        ])->assertOk();

        Notification::assertNothingSent();
    }

    public function test_admin_can_send_a_reconnect_email_on_demand(): void
    {
        Notification::fake();

        $gym = Gym::factory()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Disconnected Gym',
            'settings' => [],
        ]);
        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'disconnected',
            'provider_account_id' => 'acct_gone_1',
        ]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->postJson(route('admin.billing.stripe-connect.reconnect-email'), [
            'gym_uuid' => (string) $gym->uuid,
        ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $this->assertStringContainsString('Reconnect email sent to 1 owner', (string) $response->json('message'));

        Notification::assertSentTo($owner, StripeReconnectRequiredNotification::class);

        $audit = AuditLog::query()->where('event', 'stripe_connect_admin')->first();
        $this->assertSame('reconnect_email', data_get($audit?->new_values, 'action'));
    }

    public function test_reconnect_email_is_blocked_for_a_connected_gym(): void
    {
        Notification::fake();

        $gym = $this->createConnectedGym('Still Connected Gym', 'acct_alive_2');
        User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->postJson(route('admin.billing.stripe-connect.reconnect-email'), [
            'gym_uuid' => (string) $gym->uuid,
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('already has a connected Stripe account', (string) $response->json('message'));
        Notification::assertNothingSent();
    }

    public function test_reconnect_email_reports_a_gym_without_owner_users(): void
    {
        Notification::fake();

        $gym = Gym::factory()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Ownerless Gym',
            'settings' => [],
        ]);
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->postJson(route('admin.billing.stripe-connect.reconnect-email'), [
            'gym_uuid' => (string) $gym->uuid,
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('no gym owner user', (string) $response->json('message'));
        Notification::assertNothingSent();
    }

    public function test_non_software_admin_cannot_send_reconnect_emails(): void
    {
        Notification::fake();
        $owner = User::factory()->gymOwner()->create();

        $this->actingAs($owner)->postJson(route('admin.billing.stripe-connect.reconnect-email'), [
            'gym_uuid' => (string) Str::uuid(),
        ])->assertForbidden();

        Notification::assertNothingSent();
    }

    public function test_verification_refresh_flags_revoked_access_and_overview_shows_reconnect_required(): void
    {
        $this->fakeStripeSaysGone();
        config()->set('services.stripe.secret', 'sk_test_current_platform');

        $gym = $this->createConnectedGym('Revoked Gym', 'acct_revoked_1');
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->getJson(route('admin.billing.stripe-connect.data'));

        $response->assertOk();
        $response->assertJsonPath('connections.0.gymName', 'Revoked Gym');
        $response->assertJsonPath('connections.0.status', 'attention');
        $response->assertJsonPath('connections.0.verification.status', 'action_required');
        $response->assertJsonPath('connections.0.verification.badgeLabel', 'Reconnect required');

        $connection = GymPaymentConnection::query()->where('gym_id', $gym->id)->first();
        $this->assertSame('account_unreachable', data_get($connection->metadata, 'access_revoked.reason'));
        // The row itself stays connected until the admin runs the stale reset.
        $this->assertSame('connected', (string) $connection->status);
    }

    public function test_verification_refresh_clears_the_revoked_flag_when_stripe_recovers(): void
    {
        config()->set('services.stripe.secret', 'sk_test_current_platform');

        Http::fake([
            'https://api.stripe.com/v1/accounts/*' => Http::response([
                'id' => 'acct_back_alive_1',
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => ['currently_due' => [], 'disabled_reason' => null],
            ], 200),
        ]);

        $gym = $this->createConnectedGym('Recovered Gym', 'acct_back_alive_1');
        $connection = GymPaymentConnection::query()->where('gym_id', $gym->id)->first();
        $metadata = $connection->metadata;
        $metadata['access_revoked'] = ['reason' => 'token_revoked', 'detected_at' => now()->toIso8601String()];
        $connection->forceFill(['metadata' => $metadata])->save();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $response = $this->actingAs($admin)->getJson(route('admin.billing.stripe-connect.data'));

        $response->assertOk();
        $response->assertJsonPath('connections.0.verification.status', 'connected');

        $connection->refresh();
        $this->assertNull(data_get($connection->metadata, 'access_revoked'));
    }

    public function test_gym_integration_test_reports_reconnect_needed_for_revoked_access(): void
    {
        $this->fakeStripeSaysGone();
        config()->set('services.stripe.secret', 'sk_test_current_platform');

        $package = \App\Models\GymPackage::query()->create([
            'code' => 'core',
            'name' => 'Core',
            'description' => 'Core package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_core',
            'features' => [],
            'limits' => [],
        ]);

        $gym = $this->createConnectedGym('Owner Test Gym', 'acct_owner_test_1');
        $gym->forceFill([
            'server_node_id' => null,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
        ])->save();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $response = $this->actingAs($owner)->post(route('settings.integrations.stripe.test'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('error');
        $this->assertStringContainsString(
            'Reconnect Stripe for this gym',
            (string) session('error')
        );
    }

    public function test_console_command_resets_stale_connections(): void
    {
        $this->fakeStripeSaysGone();
        $gym = $this->createConnectedGym('Command Gym', 'acct_command_1');

        $this->artisan('billing:reset-stale-stripe-connections')
            ->expectsOutputToContain('1 of 1 connected gym(s) had their Stripe Connect link reset.')
            ->assertExitCode(0);

        $this->assertDatabaseHas('gym_payment_connections', [
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'status' => 'disconnected',
        ]);
    }

    public function test_console_command_dry_run_changes_nothing(): void
    {
        $this->fakeStripeSaysGone();
        $gym = $this->createConnectedGym('Command Dry Gym', 'acct_command_dry_1');

        $this->artisan('billing:reset-stale-stripe-connections', ['--dry-run' => true])
            ->expectsOutputToContain('1 of 1 connected gym(s) would have their Stripe Connect link reset.')
            ->assertExitCode(0);

        $this->assertDatabaseHas('gym_payment_connections', [
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'status' => 'connected',
        ]);
    }
}
