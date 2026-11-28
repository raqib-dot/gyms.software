<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Setting;
use App\Models\User;
use App\Services\TenantProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class AdminGymBiometricTunnelProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_gym_provisions_cloudflared_tunnel_settings(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);

        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        $this->fakeCloudflareApisForTunnelProvisioning();

        $tenantProvisioning = Mockery::mock(TenantProvisioningService::class);
        $tenantProvisioning->shouldReceive('provision')
            ->once()
            ->andReturn(['success' => true]);
        $this->app->instance(TenantProvisioningService::class, $tenantProvisioning);

        $admin = User::factory()->softwareAdmin()->create();

        $response = $this->actingAs($admin)->post(route('admin.gyms.store'), [
            'name' => 'Tunnel Provision Gym',
            'owner_name' => 'Tunnel Owner',
            'owner_email' => 'tunnel-owner@example.test',
            'owner_password' => 'Password123!',
            'transactional_consent' => '1',
        ]);

        $response->assertRedirect(route('admin.gyms.index'));

        $gym = Gym::query()->where('name', 'Tunnel Provision Gym')->firstOrFail();
        $expectedHostname = 'bio-' . strtolower((string) $gym->subdomain) . '.gyms.software';

        $this->assertSame('existing-or-new-tunnel-id', (string) data_get($gym->settings, 'biometric.tunnel.tunnel_id'));
        $this->assertSame('token-abc123', (string) data_get($gym->settings, 'biometric.tunnel.tunnel_token'));
        $this->assertSame($expectedHostname, (string) data_get($gym->settings, 'biometric.tunnel.hostname'));
        $this->assertSame('http://127.0.0.1:8766', (string) data_get($gym->settings, 'biometric.tunnel.service_url'));
        $this->assertTrue((bool) data_get($gym->settings, 'biometric.tunnel.auto_managed'));
        $this->assertNotSame('', trim((string) data_get($gym->settings, 'biometric.api_key', '')));
        $this->assertSame(
            (string) data_get($gym->settings, 'biometric.api_key', ''),
            (string) data_get($gym->settings, 'biometric.tunnel.fingerprint_engine_api_key', '')
        );

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel';
        });

        Http::assertSent(function (HttpClientRequest $request) use ($expectedHostname): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records'
                && (string) ($request['name'] ?? '') === $expectedHostname
                && (string) ($request['content'] ?? '') === 'existing-or-new-tunnel-id.cfargotunnel.com';
        });
    }

    public function test_updating_gym_subdomain_rebuilds_cloudflared_tunnel_hostname_settings(): void
    {
        config()->set('cluster.node_role', 'admin');

        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        $this->fakeCloudflareApisForTunnelProvisioning(
            oldTunnelHostname: 'bio-old-subdomain.gyms.software',
            newTunnelHostname: 'bio-new-subdomain.gyms.software'
        );

        $admin = User::factory()->softwareAdmin()->create();

        $gym = Gym::factory()->create([
            'subdomain' => 'old-subdomain',
            'settings' => [
                'biometric' => [
                    'tunnel' => [
                        'auto_managed' => true,
                        'tunnel_id' => 'existing-or-new-tunnel-id',
                        'tunnel_token' => 'token-abc123',
                        'hostname' => 'bio-old-subdomain.gyms.software',
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($admin)->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, [
            'subdomain' => 'new-subdomain',
        ]));

        $response->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        $gym->refresh();

        $this->assertSame('new-subdomain', (string) $gym->subdomain);
        $this->assertSame('bio-new-subdomain.gyms.software', (string) data_get($gym->settings, 'biometric.tunnel.hostname'));
        $this->assertSame('existing-or-new-tunnel-id', (string) data_get($gym->settings, 'biometric.tunnel.tunnel_id'));
        $this->assertSame('http://127.0.0.1:8766', (string) data_get($gym->settings, 'biometric.tunnel.service_url'));

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'PUT'
                && $request->url() === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel/existing-or-new-tunnel-id/configurations';
        });

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records/dns-old-tunnel-host';
        });
    }

    /**
     * A tunnel's hostname is "bio-" plus the gym's subdomain, in the same zone
     * as gym web addresses. When another gym already has that name, the DNS
     * record on it is that gym's site, so the tunnel must leave it alone.
     */
    public function test_tunnel_is_not_created_over_a_name_another_gym_uses_as_its_web_address(): void
    {
        $this->useCloudflareSettings();
        $this->fakeCloudflareApisForTunnelProvisioning(oldTunnelHostname: 'bio-ironworks.gyms.software');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create(['subdomain' => 'ironworks', 'settings' => []]);
        Gym::factory()->create(['subdomain' => 'bio-ironworks']);

        $response = $this->actingAs($admin)->post(route('admin.gyms.biometric-tunnel.create', $gym));

        $response->assertRedirect(route('admin.gyms.edit', $gym));
        $this->assertStringContainsString('bio-ironworks.gyms.software', (string) session('error'));
        $this->assertNull(data_get($gym->fresh()->settings, 'biometric.tunnel'));

        Http::assertNotSent(fn (HttpClientRequest $request): bool => $request->method() !== 'GET');
    }

    public function test_deleting_a_tunnel_keeps_the_dns_record_of_a_gym_that_uses_the_same_name(): void
    {
        $this->useCloudflareSettings();
        $this->fakeCloudflareApisForTunnelProvisioning(oldTunnelHostname: 'bio-ironworks.gyms.software');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'ironworks',
            'settings' => [
                'biometric' => [
                    'tunnel' => [
                        'auto_managed' => true,
                        'account_id' => 'acc-123',
                        'zone_id' => 'db-zone',
                        'tunnel_id' => 'existing-or-new-tunnel-id',
                        'tunnel_token' => 'token-abc123',
                        'hostname' => 'bio-ironworks.gyms.software',
                    ],
                ],
            ],
        ]);
        Gym::factory()->create(['subdomain' => 'bio-ironworks']);

        $response = $this->actingAs($admin)->delete(route('admin.gyms.biometric-tunnel.delete', $gym));

        $response->assertSessionHas('success');
        $this->assertNull(data_get($gym->fresh()->settings, 'biometric'));

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel/existing-or-new-tunnel-id';
        });
        Http::assertNotSent(function (HttpClientRequest $request): bool {
            return $request->method() !== 'GET' && str_contains($request->url(), '/dns_records');
        });
    }

    public function test_moving_a_tunnel_keeps_the_dns_record_of_a_gym_that_uses_the_old_name(): void
    {
        $this->useCloudflareSettings();
        $this->fakeCloudflareApisForTunnelProvisioning(
            oldTunnelHostname: 'bio-old-subdomain.gyms.software',
            newTunnelHostname: 'bio-new-subdomain.gyms.software'
        );

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'subdomain' => 'old-subdomain',
            'settings' => [
                'biometric' => [
                    'tunnel' => [
                        'auto_managed' => true,
                        'tunnel_id' => 'existing-or-new-tunnel-id',
                        'tunnel_token' => 'token-abc123',
                        'hostname' => 'bio-old-subdomain.gyms.software',
                    ],
                ],
            ],
        ]);
        Gym::factory()->create(['subdomain' => 'bio-old-subdomain']);

        $this->actingAs($admin)
            ->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, ['subdomain' => 'new-subdomain']))
            ->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        $this->assertSame('bio-new-subdomain.gyms.software', (string) data_get($gym->fresh()->settings, 'biometric.tunnel.hostname'));

        Http::assertNotSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records/dns-old-tunnel-host';
        });
    }

    public function test_admin_cannot_give_a_gym_a_subdomain_kept_for_tunnels(): void
    {
        $this->useCloudflareSettings();
        $this->fakeCloudflareApisForTunnelProvisioning();

        $admin = User::factory()->softwareAdmin()->create();
        $owner = [
            'owner_name' => 'Tunnel Owner',
            'owner_email' => 'tunnel-owner@example.test',
            'owner_password' => 'Password123!',
            'transactional_consent' => '1',
        ];

        // Typed in, and built from the gym's name when the field is left blank.
        $this->actingAs($admin)
            ->post(route('admin.gyms.store'), ['name' => 'Ironworks Two', 'subdomain' => 'Bio-Ironworks'] + $owner)
            ->assertSessionHasErrors('subdomain');
        $this->actingAs($admin)
            ->post(route('admin.gyms.store'), ['name' => 'Bio Fitness'] + $owner)
            ->assertSessionHasErrors('subdomain');
        $this->assertDatabaseMissing('gyms', ['name' => 'Ironworks Two']);
        $this->assertDatabaseMissing('gyms', ['name' => 'Bio Fitness']);

        $gym = Gym::factory()->create(['subdomain' => 'ironworks']);
        $this->actingAs($admin)
            ->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, ['subdomain' => 'bio-ironworks']))
            ->assertSessionHasErrors('subdomain');
        $this->assertSame('ironworks', (string) $gym->fresh()->subdomain);

        // A gym that already has such a name can still be edited.
        $legacy = Gym::factory()->create(['subdomain' => 'bio-legacy']);
        $this->actingAs($admin)
            ->put(route('admin.gyms.update', $legacy), $this->gymUpdatePayload($legacy, ['name' => 'Legacy Renamed']))
            ->assertSessionDoesntHaveErrors('subdomain');
        $this->assertSame('Legacy Renamed', (string) $legacy->fresh()->name);
    }

    private function useCloudflareSettings(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);

        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');
    }

    private function fakeCloudflareApisForTunnelProvisioning(?string $oldTunnelHostname = null, ?string $newTunnelHostname = null): void
    {
        Http::fake(function (HttpClientRequest $request) use ($oldTunnelHostname, $newTunnelHostname) {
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
                        'id' => 'existing-or-new-tunnel-id',
                        'name' => 'gym-tunnel',
                        'token' => 'token-abc123',
                    ],
                ], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel/existing-or-new-tunnel-id' && $method === 'GET') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'existing-or-new-tunnel-id',
                    ],
                ], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel/existing-or-new-tunnel-id/configurations' && $method === 'PUT') {
                return Http::response([
                    'success' => true,
                ], 200);
            }

            if (
                str_starts_with($url, 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records')
                && $method === 'GET'
            ) {
                $hostname = (string) ($request['name'] ?? '');
                if ($oldTunnelHostname !== null && $hostname === $oldTunnelHostname) {
                    return Http::response([
                        'success' => true,
                        'result' => [
                            [
                                'id' => 'dns-old-tunnel-host',
                                'type' => 'CNAME',
                                'name' => $oldTunnelHostname,
                                'content' => 'existing-or-new-tunnel-id.cfargotunnel.com',
                            ],
                        ],
                    ], 200);
                }

                return Http::response([
                    'success' => true,
                    'result' => [],
                ], 200);
            }

            if (
                $url === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records/dns-old-tunnel-host'
                && $method === 'DELETE'
            ) {
                return Http::response([
                    'success' => true,
                ], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records' && $method === 'POST') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'dns-new-tunnel-host',
                        'name' => $newTunnelHostname,
                    ],
                ], 200);
            }

            if (
                str_starts_with($url, 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames')
                && $method === 'GET'
            ) {
                return Http::response([
                    'success' => true,
                    'result' => [],
                    'result_info' => [
                        'total_count' => 0,
                    ],
                ], 200);
            }

            if ($url === 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames' && $method === 'POST') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'platform-hostname-id',
                    ],
                ], 200);
            }

            return Http::response([
                'success' => true,
                'result' => [],
            ], 200);
        });
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function gymUpdatePayload(Gym $gym, array $overrides = []): array
    {
        $payload = [
            'name' => $gym->name,
            'email' => $gym->email,
            'phone' => $gym->phone,
            'website' => $gym->website,
            'description' => $gym->description,
            'address_line_1' => $gym->address_line_1,
            'address_line_2' => $gym->address_line_2,
            'city' => $gym->city,
            'county' => $gym->county,
            'postcode' => $gym->postcode,
            'country' => $gym->country,
            'timezone' => $gym->timezone,
            'currency' => $gym->currency,
            'subscription_status' => $gym->subscription_status,
            'trial_ends_at' => $gym->trial_ends_at?->toISOString(),
            'is_active' => $gym->is_active ? 1 : 0,
            'tenant_database' => $gym->tenant_database,
            'subdomain' => $gym->subdomain,
            'custom_domain' => $gym->custom_domain,
        ];

        return array_merge($payload, $overrides);
    }
}
