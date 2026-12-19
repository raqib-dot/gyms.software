<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Setting;
use App\Models\User;
use App\Services\CloudflareSaasService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class GymDeletionCloudflareCleanupTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_gym_deletes_platform_cloudflare_hostname_by_stored_id(): void
    {
        $cloudflare = Mockery::mock(CloudflareSaasService::class);
        $cloudflare->shouldReceive('isEnabled')->once()->andReturn(true);
        $cloudflare->shouldReceive('baseDomain')->andReturn('gyms.software');
        $cloudflare->shouldReceive('deleteCustomHostname')
            ->once()
            ->with('cf-platform-123')
            ->andReturn(['success' => true]);
        $cloudflare->shouldReceive('deleteDnsRecordsBySubdomain')
            ->once()
            ->with('sh')
            ->andReturn(['success' => true]);
        $cloudflare->shouldNotReceive('deleteCustomHostnameBySubdomain');

        $this->app->instance(CloudflareSaasService::class, $cloudflare);

        $gym = Gym::factory()->create([
            'subdomain' => 'sh',
            'cloudflare_hostname_id' => 'cf-platform-123',
        ]);

        $gym->delete();

        $this->assertSoftDeleted('gyms', ['id' => $gym->id]);
        $this->assertNull(Gym::withTrashed()->findOrFail($gym->id)->cloudflare_hostname_id);
    }

    public function test_deleting_gym_deletes_platform_cloudflare_hostname_by_subdomain_when_id_is_missing(): void
    {
        $cloudflare = Mockery::mock(CloudflareSaasService::class);
        $cloudflare->shouldReceive('isEnabled')->once()->andReturn(true);
        $cloudflare->shouldReceive('baseDomain')->andReturn('gyms.software');
        $cloudflare->shouldReceive('deleteCustomHostnameBySubdomain')
            ->once()
            ->with('sh')
            ->andReturn(['success' => true]);
        $cloudflare->shouldReceive('deleteDnsRecordsBySubdomain')
            ->once()
            ->with('sh')
            ->andReturn(['success' => true]);
        $cloudflare->shouldNotReceive('deleteCustomHostname');

        $this->app->instance(CloudflareSaasService::class, $cloudflare);

        $gym = Gym::factory()->create([
            'subdomain' => 'sh',
            'cloudflare_hostname_id' => null,
        ]);

        $gym->delete();

        $this->assertSoftDeleted('gyms', ['id' => $gym->id]);
    }

    /**
     * The admin Delete purges the gym row with a query, so the model's
     * deleted event never runs. The delete itself has to remove the gym's
     * own-domain hostname and its subdomain DNS record, not just the
     * subdomain hostname.
     */
    public function test_admin_delete_removes_the_custom_domain_hostname_and_the_subdomain_dns_record(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');

        $cloudflare = Mockery::mock(CloudflareSaasService::class);
        $cloudflare->shouldReceive('isEnabled')->andReturn(true);
        $cloudflare->shouldReceive('baseDomain')->andReturn('gyms.software');
        $cloudflare->shouldReceive('deleteCustomHostname')
            ->once()
            ->with('cf-platform-123')
            ->andReturn(['success' => true]);
        $cloudflare->shouldReceive('deleteDnsRecordsBySubdomain')
            ->once()
            ->with('ironworks')
            ->andReturn(['success' => true]);
        $cloudflare->shouldReceive('deleteCustomHostname')
            ->once()
            ->with('cf-custom-456')
            ->andReturn(['success' => true]);
        $cloudflare->shouldReceive('deleteCustomHostnameByHostname')
            ->once()
            ->with('www.ironworksgym.example')
            ->andReturn(['success' => true]);

        $this->app->instance(CloudflareSaasService::class, $cloudflare);

        $gym = Gym::factory()->create([
            'subdomain' => 'ironworks',
            'cloudflare_hostname_id' => 'cf-platform-123',
            'custom_domain' => 'ironworksgym.example',
            'custom_domain_hostname_id' => 'cf-custom-456',
        ]);

        $this->actingAs(User::factory()->softwareAdmin()->create(['gym_id' => null]))
            ->delete(route('admin.gyms.destroy', $gym))
            ->assertRedirect(route('admin.gyms.index'));

        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);
    }

    public function test_admin_delete_keeps_the_gym_when_its_custom_domain_hostname_cannot_be_removed(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');

        $cloudflare = Mockery::mock(CloudflareSaasService::class);
        $cloudflare->shouldReceive('isEnabled')->andReturn(true);
        $cloudflare->shouldReceive('baseDomain')->andReturn('gyms.software');
        $cloudflare->shouldReceive('deleteCustomHostnameBySubdomain')->with('ironworks')->andReturn(['success' => true]);
        $cloudflare->shouldReceive('deleteDnsRecordsBySubdomain')->with('ironworks')->andReturn(['success' => true]);
        $cloudflare->shouldReceive('deleteCustomHostnameByHostname')
            ->once()
            ->with('ironworksgym.example')
            ->andReturn(['success' => false, 'message' => 'Cloudflare API timed out']);
        $cloudflare->shouldReceive('deleteCustomHostnameByHostname')
            ->with('www.ironworksgym.example')
            ->andReturn(['success' => true]);

        $this->app->instance(CloudflareSaasService::class, $cloudflare);

        $gym = Gym::factory()->create([
            'subdomain' => 'ironworks',
            'cloudflare_hostname_id' => null,
            'custom_domain' => 'ironworksgym.example',
            'custom_domain_hostname_id' => null,
        ]);

        $response = $this->actingAs(User::factory()->softwareAdmin()->create(['gym_id' => null]))
            ->delete(route('admin.gyms.destroy', $gym));

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('error', 'Cloudflare custom-domain deletion failed: Cloudflare API timed out. Nothing was deleted.');
        $this->assertDatabaseHas('gyms', ['id' => $gym->id]);
    }

    /**
     * The gym row holds the only copy of the fingerprint tunnel's ids. The
     * delete has to remove the tunnel and its bio- DNS record before the row
     * goes, or both stay in Cloudflare with nothing left to find them by.
     */
    public function test_admin_delete_removes_the_biometric_tunnel_and_its_dns_record(): void
    {
        $this->useCloudflare();

        Http::fake(function (HttpClientRequest $request) {
            $url = $request->url();
            $method = strtoupper($request->method());

            if (str_starts_with($url, 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records?') && $method === 'GET'
                && str_contains(urldecode($url), 'name=bio-ironworks.gyms.software')) {
                return Http::response(['success' => true, 'result' => [
                    ['id' => 'dns-bio-1', 'type' => 'CNAME', 'name' => 'bio-ironworks.gyms.software'],
                ]], 200);
            }

            return Http::response(['success' => true, 'result' => []], 200);
        });

        $gym = $this->gymWithBiometricTunnel();

        $this->actingAs(User::factory()->softwareAdmin()->create(['gym_id' => null]))
            ->delete(route('admin.gyms.destroy', $gym))
            ->assertRedirect(route('admin.gyms.index'));

        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);

        Http::assertSent(fn (HttpClientRequest $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel/tunnel-abc');
        Http::assertSent(fn (HttpClientRequest $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records/dns-bio-1');
    }

    public function test_admin_delete_keeps_the_gym_when_its_biometric_tunnel_cannot_be_removed(): void
    {
        $this->useCloudflare();

        Http::fake(function (HttpClientRequest $request) {
            if ($request->url() === 'https://api.cloudflare.com/client/v4/accounts/acc-123/cfd_tunnel/tunnel-abc'
                && strtoupper($request->method()) === 'DELETE') {
                return Http::response([
                    'success' => false,
                    'errors' => [['code' => 1022, 'message' => 'Cannot delete tunnel because it has active connections']],
                ], 400);
            }

            return Http::response(['success' => true, 'result' => []], 200);
        });

        $gym = $this->gymWithBiometricTunnel();

        $response = $this->actingAs(User::factory()->softwareAdmin()->create(['gym_id' => null]))
            ->delete(route('admin.gyms.destroy', $gym));

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $error = (string) session('error');
        $this->assertStringStartsWith('Biometric tunnel deletion failed: ', $error);
        $this->assertStringEndsWith(' Nothing was deleted.', $error);

        // The row and its tunnel ids stay, so deleting again can retry.
        $this->assertSame('tunnel-abc', data_get(Gym::query()->findOrFail($gym->id)->settings, 'biometric.tunnel.tunnel_id'));
    }

    private function useCloudflare(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');

        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'saas-api-token', 'encrypted');
        Setting::set('cluster.cloudflare.tunnel_api_token', 'tunnel-api-token', 'encrypted');
        Setting::set('cluster.cloudflare.account_id', 'acc-123');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');
    }

    private function gymWithBiometricTunnel(): Gym
    {
        return Gym::factory()->create([
            'subdomain' => 'ironworks',
            'cloudflare_hostname_id' => null,
            'settings' => [
                'biometric' => [
                    'tunnel' => [
                        'account_id' => 'acc-123',
                        'zone_id' => 'db-zone',
                        'tunnel_id' => 'tunnel-abc',
                        'tunnel_name' => 'gym-1-biometric-ironworks',
                        'hostname' => 'bio-ironworks.gyms.software',
                    ],
                ],
            ],
        ]);
    }
}
