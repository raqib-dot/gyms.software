<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Services\CloudflareSaasService;
use App\Services\TenantProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * Selecting a subdomain has to leave the tenant hostname resolvable.
 *
 * A custom hostname inside our own zone does not create a DNS record, so on its
 * own the name is NXDOMAIN: no traffic arrives and Cloudflare's HTTP DV check
 * never validates it, leaving the hostname at pending_validation forever. The
 * deletion path has always removed these records; nothing created them.
 */
class TenantSubdomainDnsRecordTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_the_custom_hostname_also_points_dns_at_the_origin(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'premium-fitness',
            'cloudflare_hostname_id' => null,
            'custom_domain' => null,
            'server_node_id' => null,
        ]);

        $cloudflare = $this->cloudflareExpecting(function ($mock) {
            $mock->shouldReceive('createCustomHostname')
                ->once()
                ->with('premium-fitness', null)
                ->andReturn(['success' => true, 'hostname_id' => 'cf-new-1']);
            $mock->shouldReceive('ensureTenantHostnameDnsRecord')
                ->once()
                ->with('premium-fitness.gyms.software', null)
                ->andReturn(['success' => true, 'target' => 'gyms.software']);
        });

        $result = $this->syncPlatformSubdomain($gym, null);

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));
        $this->assertSame('cf-new-1', $gym->fresh()->cloudflare_hostname_id);

        unset($cloudflare);
    }

    public function test_updating_an_existing_custom_hostname_also_repoints_dns(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'premium-fitness',
            'cloudflare_hostname_id' => 'cf-existing-1',
            'custom_domain' => null,
            'server_node_id' => null,
        ]);

        $this->cloudflareExpecting(function ($mock) {
            $mock->shouldReceive('updateCustomHostname')
                ->once()
                ->with('cf-existing-1', 'premium-fitness', 'uk-london-1.gyms.software')
                ->andReturn(['success' => true]);
            $mock->shouldReceive('ensureTenantHostnameDnsRecord')
                ->once()
                ->with('premium-fitness.gyms.software', 'uk-london-1.gyms.software')
                ->andReturn(['success' => true, 'target' => 'origin-uk-london-1.gyms.software']);
        });

        $result = $this->syncPlatformSubdomain($gym, 'uk-london-1.gyms.software');

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));
    }

    public function test_a_failed_dns_record_fails_the_sync_rather_than_reporting_success(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'premium-fitness',
            'cloudflare_hostname_id' => 'cf-existing-1',
            'custom_domain' => null,
            'server_node_id' => null,
        ]);

        $this->cloudflareExpecting(function ($mock) {
            $mock->shouldReceive('updateCustomHostname')->once()->andReturn(['success' => true]);
            $mock->shouldReceive('ensureTenantHostnameDnsRecord')
                ->once()
                ->andReturn(['success' => false, 'message' => 'zone is read only']);
        });

        $result = $this->syncPlatformSubdomain($gym, 'uk-london-1.gyms.software');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('zone is read only', (string) $result['message']);
    }

    public function test_no_subdomain_asks_for_no_dns_record(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => null,
            'cloudflare_hostname_id' => null,
            'custom_domain' => null,
            'server_node_id' => null,
        ]);

        $this->cloudflareExpecting(function ($mock) {
            $mock->shouldNotReceive('ensureTenantHostnameDnsRecord');
            $mock->shouldNotReceive('createCustomHostname');
        });

        $this->assertTrue($this->syncPlatformSubdomain($gym, null)['success']);
    }

    /**
     * A gym that already holds a server node's name (from before names were
     * checked, or set by hand) must not be routed or cleaned up: both would
     * rewrite or delete the DNS record that node answers on.
     */
    public function test_a_gym_holding_a_server_nodes_name_is_never_routed_or_cleaned_up(): void
    {
        \App\Models\ServerNode::query()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'UK London 1',
            'url' => 'https://uk-london-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gym = Gym::factory()->create([
            'subdomain' => 'uk-london-1',
            'cloudflare_hostname_id' => null,
            'custom_domain' => null,
            'server_node_id' => null,
        ]);
        $originTwin = Gym::factory()->create([
            'subdomain' => 'origin-uk-london-1',
            'cloudflare_hostname_id' => null,
            'custom_domain' => null,
            'server_node_id' => null,
        ]);

        $this->cloudflareExpecting(function ($mock) {
            $mock->shouldNotReceive('createCustomHostname');
            $mock->shouldNotReceive('updateCustomHostname');
            $mock->shouldNotReceive('ensureTenantHostnameDnsRecord');
            $mock->shouldNotReceive('deleteCustomHostnameBySubdomain');
            $mock->shouldNotReceive('deleteDnsRecordsBySubdomain');
        });

        $result = $this->syncPlatformSubdomain($gym, null);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('uk-london-1.gyms.software is used by one of our servers', (string) $result['message']);

        $this->assertFalse($this->syncPlatformSubdomain($originTwin, null)['success']);

        $this->assertTrue(app(TenantProvisioningService::class)->deleteGymCloudflareRouting($gym)['success']);
        $this->assertTrue(app(TenantProvisioningService::class)->deleteGymCloudflareRouting($originTwin)['success']);
    }

    private function cloudflareExpecting(callable $expectations): CloudflareSaasService
    {
        /** @var CloudflareSaasService&Mockery\MockInterface $mock */
        $mock = Mockery::mock(CloudflareSaasService::class);
        $mock->shouldReceive('isEnabled')->andReturn(true);
        $mock->shouldReceive('baseDomain')->andReturn('gyms.software');
        $mock->shouldReceive('hostnameForSubdomain')
            ->andReturnUsing(static fn (string $subdomain): string => $subdomain.'.gyms.software');

        $expectations($mock);

        $this->app->instance(CloudflareSaasService::class, $mock);

        return $mock;
    }

    /**
     * @return array{success: bool, message?: string}
     */
    private function syncPlatformSubdomain(Gym $gym, ?string $origin): array
    {
        $service = app(TenantProvisioningService::class);
        $method = new \ReflectionMethod($service, 'syncPlatformSubdomainHostname');
        $method->setAccessible(true);

        return $method->invoke($service, $gym, $origin);
    }
}
