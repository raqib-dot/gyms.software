<?php

namespace Tests\Feature\Settings;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Services\DnsRecordInspector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentIntegrationSurfaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_integrations_page_groups_payment_methods_and_describes_surfaces(): void
    {
        config()->set('services.gocardless.partner_client_id', 'partner-client-id');
        config()->set('services.gocardless.partner_client_secret', 'partner-client-secret');
        config()->set('services.gocardless.webhook_secret', 'whsec_partner');

        $gym = $this->createGym([
            'payments' => [
                'providers' => [
                    'gocardless' => ['enabled' => true],
                    'stripe' => ['enabled' => true],
                    'paypal' => ['enabled' => true],
                ],
                'surfaces' => [
                    'public_website' => ['methods' => ['gocardless', 'paypal']],
                    'member_portal' => ['methods' => ['gocardless', 'paypal']],
                    'kiosk_registration' => [
                        'methods' => ['card_present'],
                        'phone_handoff' => ['gocardless' => true],
                        'pay_at_reception' => true,
                    ],
                ],
            ],
            'integrations' => [
                'paypal' => ['enabled' => true, 'client_id' => 'paypal-client', 'secret' => 'paypal-secret'],
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'sandbox_token',
            'provider_creditor_id' => 'CR_TEST_1',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_test_settings',
            'access_token' => 'stripe_access_token',
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => ['currently_due' => []],
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();
        $response->assertSeeTextInOrder([
            'Payment Methods',
            'Email delivery',
        ]);
        $response->assertSeeText('GoCardless');
        $response->assertSeeText('Stripe');
        $response->assertSeeText('PayPal');
        $response->assertSeeText('Public website');
        $response->assertSeeText('Member portal');
        $response->assertSeeText('Kiosk handoff');
        $response->assertSeeText('Customer-present');
        $response->assertSeeText('Remote only');
        $response->assertSeeText('own Stripe account for kiosk and staff-led card collection');
        $response->assertSeeText('Reconnect Stripe');
        $response->assertSeeText('Log in to Stripe');
        $response->assertSee('https://dashboard.stripe.com/acct_test_settings/test/payments', false);
        $response->assertDontSeeText('Stripe secret key (this gym)');
        $response->assertDontSeeText('Save Stripe Settings');
        $response->assertDontSeeText('PayPal checkout payments');
        $response->assertDontSeeText('Other Integrations');
        $response->assertDontSeeText('Email Integration');
    }

    public function test_the_access_page_shows_cloudflared_tunnel_setup_details_when_available(): void
    {
        // The Biometric Service Engine card lives on Settings → Access now,
        // with the tunnel details it always carried.
        $owner = $this->createOwnerWithGymSettings([
            'biometric' => [
                'api_key' => 'engine-key-abc',
                'tunnel' => [
                    'auto_managed' => true,
                    'tunnel_id' => 'cf-tunnel-123',
                    'tunnel_token' => 'tunnel-token-xyz',
                    'fingerprint_engine_api_key' => 'engine-key-abc',
                    'hostname' => 'bio-iron-paradise.gyms.software',
                    'service_url' => 'http://127.0.0.1:8080',
                ],
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('settings.access'));

        $response->assertOk();
        $response->assertSee('bio-iron-paradise.gyms.software');
        $response->assertSee('cf-tunnel-123');
        $response->assertSee('tunnel-token-xyz');
        $response->assertSee('FINGERPRINT_ENGINE_API_KEY');
        $response->assertSee('engine-key-abc');

        $this->actingAs($owner)->get(route('settings.integrations'))
            ->assertOk()
            ->assertDontSeeText('Biometric Service Engine');
    }

    public function test_integrations_page_shows_provisioned_mailcow_inbox_and_outbox_settings(): void
    {
        Setting::set('services.mailcow.provisioning.base_url', 'https://ms01.gym.software');
        Setting::set('services.mailcow.provisioning.mx_host', 'ms01.gym.software');
        Setting::set('mail.mailcow.inbound.mx_host', 'ms01.gym.software');
        Setting::set('mail.mailers.mailcow.host', 'ms01.gym.software');
        Setting::set('mail.mailers.mailcow.port', 587, 'integer');
        Setting::set('mail.mailers.mailcow.scheme', 'smtp');

        $owner = $this->createOwnerWithGymSettings([
            'mailcow' => [
                'provisioning' => [
                    'status' => 'provisioned',
                    'domain' => 'theirgym.com',
                    'reply_mailbox' => 'hello@theirgym.com',
                    'catch_all_alias' => [
                        'address' => '@theirgym.com',
                        'goto' => 'hello@theirgym.com',
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();
        $response->assertSeeText('Email delivery');
        $response->assertSeeText('Inbox settings');
        $response->assertSeeText('Outbox settings');
        $response->assertSeeText('hello@theirgym.com');
        $response->assertSee('@theirgym.com', false);
        $response->assertSeeText('IMAP');
        $response->assertSeeText('993');
        $response->assertSeeText('SMTP');
        $response->assertSeeText('587');
        $response->assertSee('settings-integrations-root', false);
        $this->assertMatchesRegularExpression(
            '/"outbox".*hello@theirgym\.com/s',
            $response->getContent()
        );
    }

    public function test_integrations_page_uses_managed_sender_for_outbox_without_custom_mailcow_domain(): void
    {
        Setting::set('services.mailcow.provisioning.base_url', 'https://ms01.gym.software');
        Setting::set('mail.mailcow.inbound.mx_host', 'ms01.gym.software');

        $owner = $this->createOwnerWithGymSettings([
            'mail' => [
                'managed_sender' => [
                    'status' => 'provisioned',
                    'address' => 'shgym@gyms.software',
                    'smtp' => [
                        'host' => 'ms01.gym.software',
                        'port' => 587,
                        'username' => 'shgym@gyms.software',
                        'scheme' => 'smtp',
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();
        $response->assertSeeText('Outbox settings');
        $response->assertSeeText('shgym@gyms.software');
        $this->assertMatchesRegularExpression(
            '/"outbox".*shgym@gyms\.software/s',
            $response->getContent()
        );
    }

    public function test_integrations_page_shows_mailcow_provision_action_and_dns_records_for_custom_domain(): void
    {
        Setting::set('services.mailcow.provisioning.enabled', true, 'boolean');
        Setting::set('services.mailcow.provisioning.api_key', 'mailcow-api-key', 'encrypted');
        Setting::set('services.mailcow.provisioning.base_url', 'https://ms01.gym.software');
        Setting::set('services.mailcow.provisioning.mx_host', 'ms01.gym.software');
        Setting::set('services.mailcow.provisioning.server_ipv4', '203.0.113.10');
        Setting::set('services.mailcow.provisioning.server_ipv6', '2001:db8::10');
        Setting::set('services.mailcow.provisioning.smtp_tlsa_value', '3 1 1 abc123');
        Setting::set('mail.mailcow.inbound.mx_host', 'ms01.gym.software');

        $gym = $this->createGym();
        $gym->update(['custom_domain' => 'theirgym.com']);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();
        $response->assertSeeText('Provision Mailcow Inbox');
        $response->assertSee(route('settings.integrations.mailcow.provision'), false);
        $response->assertSeeText('Nameserver / DNS setup');
        $response->assertSeeText('Publish these records at the DNS host for theirgym.com.');
        $response->assertSeeText('MX');
        $response->assertSeeText('TXT');
        $response->assertSeeText('theirgym.com');
        $response->assertSeeText('ms01.gym.software');
        $response->assertSeeText('v=spf1 ip4:203.0.113.10 ip6:2001:db8::10 -all');
        $response->assertSeeText('_dmarc.theirgym.com');
        // The expected record set is intentionally limited to what platform
        // email depends on (MX + SPF/DKIM/DMARC) — no CNAME/TLSA records.
        $response->assertDontSeeText('CNAME');
        $response->assertSee('settings-integrations-root', false);
    }

    public function test_integrations_page_disables_mailcow_provision_action_when_admin_api_key_is_missing(): void
    {
        Setting::set('services.mailcow.provisioning.enabled', false, 'boolean');
        Setting::set('services.mailcow.provisioning.base_url', 'https://ms01.gym.software');
        Setting::set('services.mailcow.provisioning.api_key', '', 'encrypted');

        $gym = $this->createGym();
        $gym->update(['custom_domain' => 'theirgym.com']);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();
        $response->assertSeeText('Mailcow API provisioning is not configured.');
        $response->assertSeeText('Add Mailcow API key');
        $response->assertSeeText('Provisioning not configured');
        $response->assertDontSee(route('settings.integrations.mailcow.provision'), false);

        $postResponse = $this->actingAs($owner)->post(route('settings.integrations.mailcow.provision'), [
            'mailcow_reply_address' => 'hello@theirgym.com',
        ]);

        $postResponse->assertRedirect(route('settings.integrations'));
        $postResponse->assertSessionHas(
            'error',
            'Mailcow API provisioning is not configured. Add a Mailcow API key.'
        );
    }

    public function test_owner_can_provision_mailcow_reply_inbox_using_admin_api_key_when_toggle_is_off(): void
    {
        config()->set('services.mailcow.provisioning.enabled', false);
        config()->set('services.mailcow.provisioning.local_parts', ['reply']);
        config()->set('services.mailcow.provisioning.aliases', []);
        Setting::set('services.mailcow.provisioning.enabled', false, 'boolean');
        Setting::set('services.mailcow.provisioning.base_url', 'https://ms01.gym.software');
        Setting::set('services.mailcow.provisioning.api_key', 'mailcow-api-key', 'encrypted');

        Http::fake([
            'https://ms01.gym.software/api/v1/add/domain' => Http::response([['type' => 'success']], 200),
            'https://ms01.gym.software/api/v1/edit/domain' => Http::response([['type' => 'success']], 200),
            'https://ms01.gym.software/api/v1/add/mailbox' => Http::response([['type' => 'success']], 200),
            'https://ms01.gym.software/api/v1/add/alias' => Http::response([['type' => 'success']], 200),
            'https://ms01.gym.software/api/v1/get/dkim/theirgym.com' => Http::response([
                'dkim_txt' => 'v=DKIM1; k=rsa; p=abc123',
            ], 200),
        ]);

        $gym = $this->createGym();
        $gym->update(['custom_domain' => 'theirgym.com']);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $page = $this->actingAs($owner)->get(route('settings.integrations'));

        $page->assertOk();
        $page->assertSee(route('settings.integrations.mailcow.provision'), false);
        $page->assertDontSeeText('Mailcow API provisioning is not configured.');

        $response = $this->actingAs($owner)->post(route('settings.integrations.mailcow.provision'), [
            'mailcow_reply_address' => 'hello@theirgym.com',
        ]);

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('success', 'Mailcow inbox provisioned for theirgym.com.');

        $gym->refresh();
        $this->assertSame('provisioned', data_get($gym->settings, 'mailcow.provisioning.status'));
        $this->assertSame('hello@theirgym.com', data_get($gym->settings, 'mailcow.provisioning.reply_mailbox'));

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gym.software/api/v1/add/mailbox'
                && data_get($request->headers(), 'X-API-Key.0') === 'mailcow-api-key'
                && $request['local_part'] === 'hello'
                && $request['domain'] === 'theirgym.com';
        });
    }

    /**
     * A client node no longer talks to Mailcow itself: the page still pulls the
     * provisioning settings from the admin node, but the inbox is provisioned
     * by asking the admin node, which owns the Mailcow API key.
     */
    public function test_client_node_owner_mailcow_inbox_is_provisioned_through_the_admin_node(): void
    {
        config([
            'cluster.node_role' => 'client',
            'cluster.admin_url' => 'https://admin-node.example.test',
            'cluster.node_id' => 'client-node-uuid-test',
            'cluster.admin_node_uuid' => 'admin-node-uuid-test',
            'app.url' => 'https://client-node.example.test',
            'services.mailcow.provisioning.base_url' => 'https://ms01.gym.software',
            'services.mailcow.provisioning.api_key' => '',
        ]);

        ServerNode::query()->create([
            'uuid' => 'admin-node-uuid-test',
            'name' => 'Admin Node',
            'url' => 'https://admin-node.example.test',
            'region' => 'global',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $currentNode = ServerNode::query()->create([
            'uuid' => 'client-node-uuid-test',
            'name' => 'Client Node',
            'url' => 'https://client-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('client-token'),
            'api_token_encrypted' => encrypt('client-token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        Setting::set('services.mailcow.provisioning.api_key', '', 'encrypted');
        Setting::set('services.mailcow.provisioning.base_url', 'https://ms01.gym.software');
        Setting::set('services.mailcow.provisioning.local_parts', ['reply'], 'json');
        Setting::set('services.mailcow.provisioning.aliases', [], 'json');

        Http::fake([
            'https://admin-node.example.test/api/internal/config/mailcow-provisioning*' => Http::response([
                'success' => true,
                'settings' => [
                    'services.mailcow.provisioning.enabled' => '0',
                    'services.mailcow.provisioning.base_url' => 'https://ms01.gym.software',
                    'services.mailcow.provisioning.api_key' => 'mailcow-admin-api-key',
                    'services.mailcow.provisioning.mx_host' => 'ms01.gym.software',
                    'services.mailcow.provisioning.reply_local_part' => 'reply',
                    'services.mailcow.provisioning.catch_all_enabled' => '1',
                    'services.mailcow.provisioning.local_parts' => ['reply'],
                ],
            ], 200),
            'https://admin-node.example.test/api/internal/mailcow/tenant-domain/provision*' => Http::response([
                'success' => true,
                'provisioning' => [
                    'status' => 'provisioned',
                    'domain' => 'theirgym.com',
                    'reply_mailbox' => 'hello@theirgym.com',
                ],
            ], 200),
            'https://ms01.gym.software/*' => Http::response(['type' => 'danger'], 500),
        ]);

        $gym = $this->createGym();
        $gym->update([
            'custom_domain' => 'theirgym.com',
            'server_node_id' => $currentNode->id,
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $page = $this->withoutMiddleware(EnsureGymHasCurrentPlan::class)
            ->actingAs($owner)
            ->get(route('settings.integrations'));

        $page->assertOk();
        $page->assertSee(route('settings.integrations.mailcow.provision'), false);
        $page->assertDontSeeText('Mailcow API provisioning is not configured.');
        $this->assertSame('mailcow-admin-api-key', Setting::get('services.mailcow.provisioning.api_key'));

        $response = $this->withoutMiddleware(EnsureGymHasCurrentPlan::class)
            ->actingAs($owner)
            ->post(route('settings.integrations.mailcow.provision'), [
                'mailcow_reply_address' => 'hello@theirgym.com',
            ]);

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('success', 'Mailcow inbox provisioned for theirgym.com.');

        Http::assertSent(function (HttpClientRequest $request): bool {
            return str_starts_with($request->url(), 'https://admin-node.example.test/api/internal/config/mailcow-provisioning');
        });

        Http::assertSent(function (HttpClientRequest $request) use ($gym): bool {
            return $request->method() === 'POST'
                && str_starts_with($request->url(), 'https://admin-node.example.test/api/internal/mailcow/tenant-domain/provision')
                && $request['gym_uuid'] === (string) $gym->uuid
                && $request['custom_domain'] === 'theirgym.com'
                && $request['reply_local_part'] === 'hello';
        });

        Http::assertNotSent(fn (HttpClientRequest $request): bool => str_starts_with($request->url(), 'https://ms01.gym.software/'));

        $this->assertSame('provisioned', data_get($gym->fresh()->settings, 'mailcow.provisioning.status'));
        $this->assertSame('hello@theirgym.com', data_get($gym->fresh()->settings, 'mailcow.provisioning.reply_mailbox'));
    }

    public function test_integrations_page_shows_mailcow_nameserver_verification_tool_for_custom_domain(): void
    {
        $gym = $this->createGym();
        $gym->update(['custom_domain' => 'theirgym.com']);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();
        $this->assertTrue(Route::has('settings.integrations.mailcow.verify-nameservers'));
        $response->assertSeeText('Nameserver verification');
        $response->assertSeeText('Verify nameservers');
        $response->assertSee(route('settings.integrations.mailcow.verify-nameservers'), false);
    }

    public function test_owner_can_verify_mailcow_nameservers_and_expected_dns_from_integrations_page(): void
    {
        $this->app->bind(DnsRecordInspector::class, fn () => new class extends DnsRecordInspector
        {
            protected function lookupRecords(string $name, string $type): array
            {
                return match ([$name, $type]) {
                    ['theirgym.com', 'NS'] => [
                        [
                            'type' => 'NS',
                            'name' => $name,
                            'target' => 'ns2.registrar.test.',
                        ],
                        [
                            'type' => 'NS',
                            'name' => $name,
                            'value' => 'ns1.registrar.test.',
                        ],
                    ],
                    ['theirgym.com', 'MX'] => [[
                        'type' => 'MX',
                        'name' => $name,
                        'value' => 'ms01.gym.software',
                        'priority' => 10,
                    ]],
                    default => [],
                };
            }
        });

        $gym = $this->createGym([
            'mailcow' => [
                'provisioning' => [
                    'status' => 'provisioned',
                    'domain' => 'theirgym.com',
                    'dns_records' => [[
                        'type' => 'MX',
                        'name' => 'theirgym.com',
                        'value' => 'ms01.gym.software',
                        'priority' => 10,
                    ]],
                ],
            ],
        ]);
        $gym->update(['custom_domain' => 'theirgym.com']);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)
            ->post(route('settings.integrations.mailcow.verify-nameservers'));

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas(
            'success',
            'Nameserver verification complete for theirgym.com. All expected Mailcow DNS records are published for theirgym.com.'
        );

        $gym->refresh();
        $this->assertSame('verified', data_get($gym->settings, 'mailcow.nameserver_verification.status'));
        $this->assertSame(['ns1.registrar.test', 'ns2.registrar.test'], data_get($gym->settings, 'mailcow.nameserver_verification.nameservers'));
        $this->assertSame(['verified'], data_get($gym->settings, 'mailcow.nameserver_verification.dns_statuses'));

        $followUp = $this->actingAs($owner)->get(route('settings.integrations'));

        $followUp->assertOk();
        $followUp->assertSeeText('Current nameservers');
        $followUp->assertSeeText('ns1.registrar.test');
        $followUp->assertSeeText('ns2.registrar.test');
        $followUp->assertSeeText('Verified');
    }

    public function test_owner_can_provision_mailcow_reply_inbox_from_integrations_page(): void
    {
        config()->set('services.mailcow.provisioning.enabled', true);
        config()->set('services.mailcow.provisioning.base_url', 'https://ms01.gym.software');
        config()->set('services.mailcow.provisioning.api_key', 'mailcow-api-key');
        config()->set('services.mailcow.provisioning.mailbox_quota_mb', 1024);
        config()->set('services.mailcow.provisioning.local_parts', ['reply']);
        config()->set('services.mailcow.provisioning.aliases', []);

        Http::fake([
            'https://ms01.gym.software/api/v1/add/domain' => Http::response([['type' => 'success']], 200),
            'https://ms01.gym.software/api/v1/edit/domain' => Http::response([['type' => 'success']], 200),
            'https://ms01.gym.software/api/v1/add/mailbox' => Http::response([['type' => 'success']], 200),
            'https://ms01.gym.software/api/v1/add/alias' => Http::response([['type' => 'success']], 200),
            'https://ms01.gym.software/api/v1/get/dkim/theirgym.com' => Http::response([
                'dkim_txt' => 'v=DKIM1; k=rsa; p=abc123',
            ], 200),
        ]);

        $gym = $this->createGym();
        $gym->update(['custom_domain' => 'theirgym.com']);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->post(route('settings.integrations.mailcow.provision'), [
            'mailcow_reply_address' => 'hello@theirgym.com',
        ]);

        $response->assertRedirect(route('settings.integrations'));
        $response->assertSessionHas('success', 'Mailcow inbox provisioned for theirgym.com.');

        $gym->refresh();
        $this->assertSame('provisioned', data_get($gym->settings, 'mailcow.provisioning.status'));
        $this->assertSame('hello@theirgym.com', data_get($gym->settings, 'mailcow.provisioning.reply_mailbox'));
        $this->assertSame('@theirgym.com', data_get($gym->settings, 'mailcow.provisioning.catch_all_alias.address'));

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gym.software/api/v1/add/mailbox'
                && $request['local_part'] === 'hello'
                && $request['domain'] === 'theirgym.com';
        });
    }

    public function test_terminal_licensing_stays_on_the_terminals_settings_page(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'access-terminal-package',
            'name' => 'Access Terminal Package',
            'description' => 'Access Terminal Package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 99,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk_signin_register_enabled' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 1,
                'kiosk_signin_register_licenses' => 1,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        // The turnstile relay moved to Settings → Access; integrations keeps
        // a pointer there and no relay form of its own.
        $response->assertOk();
        $response->assertDontSeeText('Turnstile Relay Controller');
        $response->assertSee(route('settings.access'));
        $response->assertDontSeeText('Terminal Licensing');
        $response->assertDontSeeText('Sign-in & Registration Terminal');

        $terminalsResponse = $this->actingAs($owner)->get(route('settings.kiosk.links.index'));

        $terminalsResponse->assertOk();
        $terminalsResponse->assertSeeText('Terminal Licensing');
        $terminalsResponse->assertSeeText('Sign-in & Registration Terminal');
        $terminalsResponse->assertDontSeeText('Turnstile Relay Controller');
    }

    public function test_integrations_page_uses_modern_overview_shell_and_operations_section(): void
    {
        $owner = $this->createOwnerWithGymSettings();

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();
        $response->assertSeeText('Integrations');
        $response->assertSeeText('Manage operational integrations for your gym');
        $response->assertDontSeeText('Operational Integrations');
        $response->assertDontSeeText('BYOD');
        $response->assertDontSeeText('Tide Banking');
        $response->assertDontSeeText('Mailchimp');
        $response->assertDontSeeText('Google Calendar');
        $response->assertDontSeeText('Payment Integrations');
        $response->assertDontSeeText('Connection overview');
        $response->assertDontSeeText('Member payments ready');
        $response->assertDontSeeText('Remote billing');
        $response->assertDontSeeText('Providers currently healthy and ready for checkout.');
        $response->assertDontSeeText('Website + member portal');
        $response->assertDontSeeText('Supports customer-not-present billing journeys.');
        $response->assertDontSeeText('Kiosk + front desk');
        $response->assertDontSeeText('Supports card collection at in-gym payment points.');
        $response->assertDontSeeText('Phone-assisted');
        $response->assertDontSeeText('Supports phone handoff for Direct Debit setup.');
    }

    public function test_integrations_page_hides_legacy_operational_cards_when_custom_domain_is_present(): void
    {
        $gym = $this->createGym();
        $gym->update([
            'custom_domain' => 'members.ironparadise.com',
            'custom_domain_hostname_id' => 'cf-custom-host-001',
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();
        $response->assertDontSeeText('BYOD');
        $response->assertSeeText('members.ironparadise.com');
        $response->assertSeeText('Nameserver / DNS setup');
        $response->assertDontSeeText('Configured');
    }

    public function test_integrations_page_uses_amber_headers_for_owner_integration_sections(): void
    {
        $owner = $this->createOwnerWithGymSettings();

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();

        $content = $response->getContent();

        $this->assertStringContainsString('settings-integrations-root', $content);
        $response->assertSeeText('Payment Methods');
        $this->assertStringNotContainsString('Email Integration', $content);
    }

    public function test_integrations_page_offers_no_api_key_while_keys_cannot_be_generated(): void
    {
        $owner = $this->createOwnerWithGymSettings();

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();

        // Nothing on the server makes or stores a gym API key, so the page
        // must not show a key, a Generate button or a heading that promises one.
        $response->assertDontSee('sk_live_', false);
        $response->assertDontSeeText('API Access');
        $response->assertDontSeeText('Generate key');
        $response->assertDontSeeText('View API documentation');

        $matched = preg_match(
            '/<script[^>]*id="settings-integrations-props"[^>]*>(.*?)<\/script>/s',
            $response->getContent(),
            $matches
        );
        $this->assertSame(1, $matched, 'The integrations page did not render its props.');
        $payload = json_decode(html_entity_decode($matches[1]), true, 512, JSON_THROW_ON_ERROR);

        $this->assertNull($payload['accessControl']['apiAccess']);
        // The pointer to the Access page stays.
        $this->assertSame(route('settings.access'), $payload['accessControl']['movedUrl']);
        $this->assertNotSame('', $payload['accessControl']['movedNotice']);
    }

    private function createGym(array $settings = []): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(Str::random(8)),
            'name' => 'Integration Settings Package',
            'description' => 'Integration Settings Package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 79,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => $settings,
        ]);
    }

    private function createOwnerWithGymSettings(array $settings = []): User
    {
        $gym = $this->createGym($settings);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }
}
