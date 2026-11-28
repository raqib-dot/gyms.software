<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminGymEditBiometricTunnelTest extends TestCase
{
    use RefreshDatabase;

    public function test_edit_page_bootstraps_create_tunnel_state_when_tunnel_is_missing(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'flex-fitness-gym',
            'settings' => [],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.edit', $gym));

        $response->assertOk();
        $response->assertSee('id="admin-gym-edit-root"', false);

        $payload = $this->adminGymEditPayload($response->getContent());

        $this->assertFalse((bool) data_get($payload, 'services.cloudflareTunnelActive'));
        $this->assertSame([], data_get($payload, 'services.biometricTunnel'));
        $this->assertSame(
            route('admin.gyms.biometric-tunnel.create', $gym, absolute: false),
            data_get($payload, 'routes.createBiometricTunnel'),
        );
    }

    public function test_edit_page_bootstraps_configured_tunnel_details_when_present(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'flex-fitness-gym',
            'settings' => [
                'biometric' => [
                    'api_key' => 'engine-key-abc',
                    'tunnel' => [
                        'tunnel_id' => 'cf-tunnel-001',
                        'hostname' => 'bio-flex-fitness-gym.gyms.software',
                        'tunnel_token' => 'token-xyz',
                        'install_command' => 'cloudflared service install token-xyz',
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.edit', $gym));

        $response->assertOk();
        $response->assertSee('id="admin-gym-edit-root"', false);

        $payload = $this->adminGymEditPayload($response->getContent());

        $this->assertTrue((bool) data_get($payload, 'services.cloudflareTunnelActive'));
        $this->assertSame('cf-tunnel-001', data_get($payload, 'services.biometricTunnel.tunnel_id'));
        $this->assertSame(
            'bio-flex-fitness-gym.gyms.software',
            data_get($payload, 'services.biometricTunnel.hostname'),
        );
        // The admin page shows the token and install command, so both must reach the client payload.
        $this->assertSame('token-xyz', data_get($payload, 'services.biometricTunnel.tunnel_token'));
        $this->assertSame(
            'cloudflared service install token-xyz',
            data_get($payload, 'services.biometricTunnel.install_command'),
        );
        $this->assertSame('engine-key-abc', data_get($payload, 'services.biometricEngineApiKey'));
        $this->assertSame(
            route('admin.gyms.biometric-engine-key.regenerate', $gym, absolute: false),
            data_get($payload, 'routes.regenerateBiometricEngineKey'),
        );
        $this->assertSame(
            route('admin.gyms.biometric-tunnel.delete', $gym, absolute: false),
            data_get($payload, 'routes.deleteBiometricTunnel'),
        );
    }

    public function test_edit_page_falls_back_to_the_tunnel_copy_of_the_engine_key(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'flex-fitness-gym',
            'settings' => [
                'biometric' => [
                    'tunnel' => [
                        'tunnel_id' => 'cf-tunnel-001',
                        'hostname' => 'bio-flex-fitness-gym.gyms.software',
                        'fingerprint_engine_api_key' => 'legacy-tunnel-key',
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.edit', $gym));

        $response->assertOk();
        $payload = $this->adminGymEditPayload($response->getContent());

        $this->assertSame('legacy-tunnel-key', data_get($payload, 'services.biometricEngineApiKey'));
    }

    public function test_admin_can_generate_a_new_engine_api_key_for_a_gym(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'flex-fitness-gym',
            'settings' => [
                'biometric' => [
                    'url' => 'https://bio-flex-fitness-gym.gyms.software',
                    'api_key' => 'old-engine-key',
                    'tunnel' => [
                        'tunnel_id' => 'cf-tunnel-001',
                        'hostname' => 'bio-flex-fitness-gym.gyms.software',
                        'fingerprint_engine_api_key' => 'old-engine-key',
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.gyms.biometric-engine-key.regenerate', $gym), ['confirmation' => 'DESTROY']);

        $response->assertRedirect(route('admin.gyms.edit', $gym->fresh()));
        $response->assertSessionHas('success');

        $gym->refresh();
        $newKey = (string) data_get($gym->settings, 'biometric.api_key');

        $this->assertNotSame('old-engine-key', $newKey);
        $this->assertSame(48, strlen($newKey));
        // The tunnel record keeps a copy so the owner's Access page and the admin page agree.
        $this->assertSame($newKey, data_get($gym->settings, 'biometric.tunnel.fingerprint_engine_api_key'));
        // Nothing else under biometric is disturbed.
        $this->assertSame('https://bio-flex-fitness-gym.gyms.software', data_get($gym->settings, 'biometric.url'));
        $this->assertSame('cf-tunnel-001', data_get($gym->settings, 'biometric.tunnel.tunnel_id'));
    }

    public function test_replacing_an_existing_engine_key_requires_typing_destroy(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'flex-fitness-gym',
            'settings' => [
                'biometric' => [
                    'api_key' => 'old-engine-key',
                ],
            ],
        ]);

        foreach (['', 'destroy', 'Destroy', 'yes', 'DESTROY everything'] as $wrongWord) {
            $response = $this->actingAs($admin)
                ->post(route('admin.gyms.biometric-engine-key.regenerate', $gym), ['confirmation' => $wrongWord]);

            $response->assertRedirect(route('admin.gyms.edit', $gym));
            $response->assertSessionHas('error');
            $response->assertSessionMissing('success');
            $this->assertSame('old-engine-key', data_get($gym->fresh()->settings, 'biometric.api_key'), "Word '{$wrongWord}' must not rotate the key.");
        }
    }

    public function test_first_engine_key_is_generated_without_a_confirmation_word(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'flex-fitness-gym',
            'settings' => [
                'biometric' => [
                    'tunnel' => [
                        'tunnel_id' => 'cf-tunnel-001',
                        'hostname' => 'bio-flex-fitness-gym.gyms.software',
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.gyms.biometric-engine-key.regenerate', $gym));

        $response->assertRedirect(route('admin.gyms.edit', $gym->fresh()));
        $response->assertSessionHas('success');

        $newKey = (string) data_get($gym->fresh()->settings, 'biometric.api_key');
        $this->assertSame(48, strlen($newKey));
        $this->assertSame($newKey, data_get($gym->fresh()->settings, 'biometric.tunnel.fingerprint_engine_api_key'));
    }

    public function test_admin_can_create_biometric_tunnel_from_edit_page_for_existing_gym(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);

        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        Http::fake(function (HttpClientRequest $request) {
            $url = $request->url();
            $method = strtoupper($request->method());

            if ($url === 'https://api.cloudflare.com/client/v4/zones/db-zone' && $method === 'GET') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'account' => [
                            'id' => 'acc-123',
                        ],
                    ],
                ], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel' && $method === 'POST') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'existing-gym-tunnel-id',
                        'token' => 'existing-gym-tunnel-token',
                    ],
                ], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel/existing-gym-tunnel-id/configurations' && $method === 'PUT') {
                return Http::response([
                    'success' => true,
                ], 200);
            }

            if (str_starts_with($url, 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records') && $method === 'GET') {
                return Http::response([
                    'success' => true,
                    'result' => [],
                ], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records' && $method === 'POST') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'dns-tunnel-record',
                    ],
                ], 200);
            }

            return Http::response([
                'success' => true,
                'result' => [],
            ], 200);
        });

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'flex-fitness-gym',
            'settings' => [],
        ]);

        $response = $this->actingAs($admin)->post(route('admin.gyms.biometric-tunnel.create', $gym));

        $response->assertRedirect(route('admin.gyms.edit', $gym->fresh()));
        $response->assertSessionHas('success');

        $gym->refresh();

        $this->assertSame('existing-gym-tunnel-id', (string) data_get($gym->settings, 'biometric.tunnel.tunnel_id'));
        $this->assertSame('bio-flex-fitness-gym.gyms.software', (string) data_get($gym->settings, 'biometric.tunnel.hostname'));
        $this->assertNotSame('', trim((string) data_get($gym->settings, 'biometric.api_key', '')));
        $this->assertSame(
            (string) data_get($gym->settings, 'biometric.api_key', ''),
            (string) data_get($gym->settings, 'biometric.tunnel.fingerprint_engine_api_key', '')
        );

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel';
        });
    }

    public function test_admin_can_delete_biometric_tunnel_and_clear_all_biometric_settings_for_existing_gym(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);

        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'saas-api-token', 'encrypted');
        Setting::set('cluster.cloudflare.tunnel_api_token', 'tunnel-api-token', 'encrypted');
        Setting::set('cluster.cloudflare.account_id', 'acc-123');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        Http::fake(function (HttpClientRequest $request) {
            $url = $request->url();
            $method = strtoupper($request->method());

            if (str_starts_with($url, 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records') && $method === 'GET') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        [
                            'id' => 'dns-record-123',
                            'type' => 'CNAME',
                            'name' => 'bio-flex-fitness-gym.gyms.software',
                            'content' => 'existing-gym-tunnel-id.cfargotunnel.com',
                        ],
                    ],
                ], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records/dns-record-123' && $method === 'DELETE') {
                return Http::response([
                    'success' => true,
                ], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel/existing-gym-tunnel-id' && $method === 'DELETE') {
                return Http::response([
                    'success' => true,
                ], 200);
            }

            return Http::response([
                'success' => true,
                'result' => [],
            ], 200);
        });

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'flex-fitness-gym',
            'settings' => [
                'biometric' => [
                    'url' => 'https://bio-flex-fitness-gym.gyms.software',
                    'api_key' => 'biometric-api-key',
                    'master_node' => [
                        'enabled' => true,
                        'name' => 'primary-engine',
                    ],
                    'child_nodes' => [
                        [
                            'name' => 'scanner-a',
                            'host' => '10.10.1.50',
                        ],
                    ],
                    'tunnel' => [
                        'auto_managed' => true,
                        'provider' => 'cloudflare',
                        'account_id' => 'acc-123',
                        'zone_id' => 'db-zone',
                        'tunnel_id' => 'existing-gym-tunnel-id',
                        'tunnel_name' => 'gym-1-biometric-flex-fitness-gym',
                        'tunnel_token' => 'existing-gym-tunnel-token',
                        'hostname' => 'bio-flex-fitness-gym.gyms.software',
                        'service_url' => 'http://127.0.0.1:8766',
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($admin)->delete(route('admin.gyms.biometric-tunnel.delete', $gym));

        $response->assertRedirect(route('admin.gyms.edit', $gym->fresh()));
        $response->assertSessionHas('success');

        $gym->refresh();

        $this->assertIsArray($gym->settings);
        $this->assertArrayNotHasKey('biometric', $gym->settings);
        $this->assertNull(data_get($gym->settings, 'biometric'));

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel/existing-gym-tunnel-id';
        });

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records/dns-record-123';
        });
    }

    public function test_creating_a_tunnel_adopts_the_existing_cloudflare_tunnel_with_the_same_name(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);

        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        Http::fake(function (HttpClientRequest $request) {
            $url = $request->url();
            $method = strtoupper($request->method());

            if ($url === 'https://api.cloudflare.com/client/v4/zones/db-zone' && $method === 'GET') {
                return Http::response(['success' => true, 'result' => ['account' => ['id' => 'acc-123']]], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel' && $method === 'POST') {
                return Http::response([
                    'success' => false,
                    'errors' => [[
                        'code' => 1013,
                        'message' => 'You already have a tunnel with this name. Delete the existing tunnel, or choose a different name for your new tunnel',
                    ]],
                ], 409);
            }

            if (str_starts_with($url, 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel?') && $method === 'GET') {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

                return Http::response([
                    'success' => true,
                    'result' => [['id' => 'orphaned-tunnel-id', 'name' => $query['name'] ?? '', 'deleted_at' => null]],
                ], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel/orphaned-tunnel-id/token' && $method === 'GET') {
                return Http::response(['success' => true, 'result' => 'orphaned-tunnel-token'], 200);
            }

            return Http::response(['success' => true, 'result' => []], 200);
        });

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'flex-fitness-gym',
            'settings' => [],
        ]);

        $response = $this->actingAs($admin)->post(route('admin.gyms.biometric-tunnel.create', $gym));

        $response->assertSessionHas('success');
        $gym->refresh();
        $this->assertSame('orphaned-tunnel-id', (string) data_get($gym->settings, 'biometric.tunnel.tunnel_id'));
        $this->assertSame('orphaned-tunnel-token', (string) data_get($gym->settings, 'biometric.tunnel.tunnel_token'));
    }

    public function test_deleting_a_tunnel_drops_its_connections_and_keeps_settings_when_cloudflare_refuses(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);

        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'saas-api-token', 'encrypted');
        Setting::set('cluster.cloudflare.tunnel_api_token', 'tunnel-api-token', 'encrypted');
        Setting::set('cluster.cloudflare.account_id', 'acc-123');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        Http::fake(function (HttpClientRequest $request) {
            if ($request->url() === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel/stuck-tunnel-id'
                && strtoupper($request->method()) === 'DELETE') {
                return Http::response([
                    'success' => false,
                    'errors' => [['code' => 1022, 'message' => 'Cannot delete tunnel because it has active connections']],
                ], 400);
            }

            return Http::response(['success' => true, 'result' => []], 200);
        });

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'flex-fitness-gym',
            'settings' => [
                'biometric' => [
                    'tunnel' => [
                        'account_id' => 'acc-123',
                        'zone_id' => 'db-zone',
                        'tunnel_id' => 'stuck-tunnel-id',
                        'hostname' => 'bio-flex-fitness-gym.gyms.software',
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($admin)->delete(route('admin.gyms.biometric-tunnel.delete', $gym));

        $response->assertSessionHas('error');
        $this->assertSame('stuck-tunnel-id', data_get($gym->fresh()->settings, 'biometric.tunnel.tunnel_id'));

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel/stuck-tunnel-id/connections';
        });
    }

    public function test_deleting_biometric_tunnel_pushes_biometric_clear_payload_to_hosting_child_node(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);

        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'saas-api-token', 'encrypted');
        Setting::set('cluster.cloudflare.tunnel_api_token', 'tunnel-api-token', 'encrypted');
        Setting::set('cluster.cloudflare.account_id', 'acc-123');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        $admin = User::factory()->softwareAdmin()->create();
        $adminNode = \App\Models\ServerNode::query()->create([
            'uuid' => 'admin-node-uuid',
            'name' => 'Admin Node',
            'url' => 'https://admin.example.test',
            'region' => 'eu-west',
            'api_token_hash' => \Illuminate\Support\Facades\Hash::make('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
        ]);
        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);
        config()->set('cluster.admin_url', (string) $adminNode->url);

        $nodeUrl = 'https://' . \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(16)) . '.example.test';
        $provisionUrl = rtrim($nodeUrl, '/') . '/api/internal/tenants/provision';
        $node = \App\Models\ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => $nodeUrl,
            'region' => 'eu-west',
            'api_token_hash' => \Illuminate\Support\Facades\Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $node->id,
            'subdomain' => 'flex-fitness-gym',
            'settings' => [
                'biometric' => [
                    'url' => 'https://bio-flex-fitness-gym.gyms.software',
                    'api_key' => 'biometric-api-key',
                    'tunnel' => [
                        'auto_managed' => true,
                        'provider' => 'cloudflare',
                        'account_id' => 'acc-123',
                        'zone_id' => 'db-zone',
                        'tunnel_id' => 'existing-gym-tunnel-id',
                        'tunnel_token' => 'existing-gym-tunnel-token',
                        'hostname' => 'bio-flex-fitness-gym.gyms.software',
                    ],
                ],
            ],
        ]);

        Http::fake(function (HttpClientRequest $request) use ($provisionUrl) {
            $url = $request->url();
            $method = strtoupper($request->method());

            if (str_starts_with($url, 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records') && $method === 'GET') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        [
                            'id' => 'dns-record-123',
                            'type' => 'CNAME',
                            'name' => 'bio-flex-fitness-gym.gyms.software',
                            'content' => 'existing-gym-tunnel-id.cfargotunnel.com',
                        ],
                    ],
                ], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records/dns-record-123' && $method === 'DELETE') {
                return Http::response(['success' => true], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel/existing-gym-tunnel-id' && $method === 'DELETE') {
                return Http::response(['success' => true], 200);
            }

            if ($url === $provisionUrl && $method === 'POST') {
                return Http::response(['success' => true], 200);
            }

            return Http::response(['success' => true, 'result' => []], 200);
        });

        $response = $this->actingAs($admin)->delete(route('admin.gyms.biometric-tunnel.delete', $gym));

        $response->assertRedirect(route('admin.gyms.edit', $gym->fresh()));
        $response->assertSessionHas('success');

        Http::assertSent(function (HttpClientRequest $request) use ($provisionUrl): bool {
            return $request->method() === 'POST'
                && str_starts_with($request->url(), $provisionUrl);
        });

        Http::assertSent(function (HttpClientRequest $request) use ($gym, $provisionUrl): bool {
            if ($request->method() !== 'POST' || !str_starts_with($request->url(), $provisionUrl)) {
                return false;
            }

            $gymPayload = $request['gym'] ?? null;
            if (!is_array($gymPayload) || ($gymPayload['uuid'] ?? null) !== $gym->uuid) {
                return false;
            }

            $settingsPayload = $gymPayload['settings'] ?? null;
            return is_array($settingsPayload)
                && array_key_exists('biometric', $settingsPayload)
                && $settingsPayload['biometric'] === [];
        });
    }

    public function test_create_tunnel_uses_dedicated_tunnel_api_token_from_runtime_settings_when_configured(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);

        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'saas-api-token', 'encrypted');
        Setting::set('cluster.cloudflare.tunnel_api_token', 'tunnel-api-token', 'encrypted');
        Setting::set('cluster.cloudflare.account_id', 'acc-123');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        Http::fake(function (HttpClientRequest $request) {
            $url = $request->url();
            $method = strtoupper($request->method());

            if ($url === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel' && $method === 'POST') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'dedicated-token-tunnel-id',
                        'token' => 'dedicated-token-tunnel-token',
                    ],
                ], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel/dedicated-token-tunnel-id/configurations' && $method === 'PUT') {
                return Http::response(['success' => true], 200);
            }

            if (str_starts_with($url, 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records') && $method === 'GET') {
                return Http::response(['success' => true, 'result' => []], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records' && $method === 'POST') {
                return Http::response(['success' => true, 'result' => ['id' => 'dns-record-id']], 200);
            }

            return Http::response(['success' => true, 'result' => []], 200);
        });

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'flex-fitness-gym',
            'settings' => [],
        ]);

        $response = $this->actingAs($admin)->post(route('admin.gyms.biometric-tunnel.create', $gym));

        $response->assertRedirect(route('admin.gyms.edit', $gym->fresh()));
        $response->assertSessionHas('success');

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->url() === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel'
                && $request->hasHeader('Authorization', 'Bearer tunnel-api-token');
        });

        Http::assertSent(function (HttpClientRequest $request): bool {
            return str_starts_with($request->url(), 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records')
                && $request->hasHeader('Authorization', 'Bearer saas-api-token');
        });

        Http::assertNotSent(function (HttpClientRequest $request): bool {
            return $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone'
                && $request->method() === 'GET';
        });
    }

    public function test_create_tunnel_falls_back_to_zone_resolved_account_when_configured_account_is_wrong(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);

        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'saas-api-token', 'encrypted');
        Setting::set('cluster.cloudflare.tunnel_api_token', 'tunnel-api-token', 'encrypted');
        Setting::set('cluster.cloudflare.account_id', 'acc-wrong');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        Http::fake(function (HttpClientRequest $request) {
            $url = $request->url();
            $method = strtoupper($request->method());

            if ($url === 'https://api.cloudflare.com/client/v4/accounts/acc-wrong/cfd_tunnel' && $method === 'POST') {
                return Http::response([
                    'success' => false,
                    'errors' => [
                        ['message' => 'Authentication error'],
                    ],
                ], 403);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/zones/db-zone' && $method === 'GET') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'account' => ['id' => 'acc-right'],
                    ],
                ], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/accounts/acc-right/cfd_tunnel' && $method === 'POST') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'fallback-account-tunnel-id',
                        'token' => 'fallback-account-tunnel-token',
                    ],
                ], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/accounts/acc-right/cfd_tunnel/fallback-account-tunnel-id/configurations' && $method === 'PUT') {
                return Http::response(['success' => true], 200);
            }

            if (str_starts_with($url, 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records') && $method === 'GET') {
                return Http::response(['success' => true, 'result' => []], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records' && $method === 'POST') {
                return Http::response(['success' => true, 'result' => ['id' => 'dns-record-id']], 200);
            }

            return Http::response(['success' => true, 'result' => []], 200);
        });

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'flex-fitness-gym',
            'settings' => [],
        ]);

        $response = $this->actingAs($admin)->post(route('admin.gyms.biometric-tunnel.create', $gym));

        $response->assertRedirect(route('admin.gyms.edit', $gym->fresh()));
        $response->assertSessionHas('success');

        $gym->refresh();
        $this->assertSame('acc-right', (string) data_get($gym->settings, 'biometric.tunnel.account_id'));

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->url() === 'https://api.cloudflare.com/client/v4/accounts/acc-wrong/cfd_tunnel'
                && $request->hasHeader('Authorization', 'Bearer tunnel-api-token');
        });

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->url() === 'https://api.cloudflare.com/client/v4/accounts/acc-right/cfd_tunnel'
                && $request->hasHeader('Authorization', 'Bearer tunnel-api-token');
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function adminGymEditPayload(string $html): array
    {
        preg_match(
            '/<script\b(?=[^>]*\bnonce="[^"]+")(?=[^>]*\btype="application\/json")(?=[^>]*\bid="admin-gym-edit-props")[^>]*>\s*(.*?)\s*<\/script>/s',
            $html,
            $matches,
        );
        $this->assertNotEmpty($matches[1] ?? '', 'The admin gym edit payload script was not found.');

        return json_decode(html_entity_decode($matches[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
    }
}
