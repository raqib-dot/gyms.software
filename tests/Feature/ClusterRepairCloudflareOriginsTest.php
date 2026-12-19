<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Services\CloudflareSaasService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * cluster:repair-cloudflare-origins can be pointed at one gym, and its dry
 * run names the origin Cloudflare will be sent, not just the node's host.
 * The gym pass syncs the platform hostname, its DNS record and the gym's own
 * domain together, as a move does.
 */
class ClusterRepairCloudflareOriginsTest extends TestCase
{
    use RefreshDatabase;

    private ServerNode $admin;

    private ServerNode $london;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');

        $this->admin = $this->node('admin-01', true);
        $this->london = $this->node('uk-london-1', false);
    }

    #[Test]
    public function gym_option_repairs_that_gym_alone_and_skips_the_nodes(): void
    {
        $premium = Gym::factory()->create([
            'subdomain' => 'premium',
            'server_node_id' => $this->london->id,
            'cloudflare_hostname_id' => 'cf-premium',
        ]);
        $other = Gym::factory()->create(['subdomain' => 'other', 'server_node_id' => $this->london->id]);

        $cloudflare = $this->cloudflareOn('app.gyms.software');
        $cloudflare->shouldReceive('updateCustomHostname')
            ->once()
            ->with('cf-premium', 'premium', 'uk-london-1.gyms.software')
            ->andReturn(['success' => true]);
        $cloudflare->shouldReceive('ensureTenantHostnameDnsRecord')
            ->once()
            ->with('premium.gyms.software', 'uk-london-1.gyms.software')
            ->andReturn(['success' => true]);
        $cloudflare->shouldNotReceive('createCustomHostname');
        $cloudflare->shouldNotReceive('upsertPublicDnsARecord');
        $cloudflare->shouldNotReceive('deleteCustomHostnameBySubdomain');

        $this->artisan('cluster:repair-cloudflare-origins', ['--gym' => 'premium'])
            ->expectsOutputToContain("Gym: {$premium->id} premium")
            ->expectsOutputToContain("GYM {$premium->id} premium: updated custom hostname origin; DNS record synced.")
            ->doesntExpectOutputToContain("GYM {$other->id} other")
            ->doesntExpectOutputToContain('Nodes ->')
            ->expectsOutputToContain('Gyms  -> processed=1 updated=1 created=0 skipped=0 failed=0')
            ->assertExitCode(0);
    }

    #[Test]
    public function gym_option_takes_an_id_and_runs_the_nodes_when_asked(): void
    {
        $premium = Gym::factory()->create(['subdomain' => 'premium', 'server_node_id' => $this->london->id]);

        $cloudflare = $this->cloudflareOn('app.gyms.software');
        $cloudflare->shouldReceive('customOriginServerFor')->andReturn('origin-uk-london-1.gyms.software');

        // The node has no launch record, so the node pass fails it: proof it ran.
        $this->artisan('cluster:repair-cloudflare-origins', ['--gym' => (string) $premium->id, '--nodes' => true, '--dry-run' => true])
            ->expectsOutputToContain("NODE {$this->london->id} uk-london-1: no launch record found.")
            ->expectsOutputToContain("GYM {$premium->id} premium: would create hostname")
            ->assertExitCode(1);
    }

    #[Test]
    public function an_unknown_gym_is_refused(): void
    {
        $this->cloudflareOn('app.gyms.software');

        $this->artisan('cluster:repair-cloudflare-origins', ['--gym' => 'nowhere'])
            ->expectsOutputToContain("No gym has the id or subdomain 'nowhere'.")
            ->assertExitCode(1);
    }

    #[Test]
    public function dry_run_names_the_twin_for_a_client_node_gym_and_the_fallback_for_an_admin_one(): void
    {
        $premium = Gym::factory()->create(['subdomain' => 'premium', 'server_node_id' => $this->london->id]);
        $flex = Gym::factory()->create([
            'subdomain' => 'flex',
            'server_node_id' => null,
            'cloudflare_hostname_id' => 'cf-flex',
            'custom_domain' => 'flexgym.uk',
            'custom_domain_hostname_id' => 'cf-flexgym',
        ]);

        $cloudflare = $this->cloudflareOn('app.gyms.software');
        $cloudflare->shouldReceive('customOriginServerFor')
            ->with('premium', 'uk-london-1.gyms.software')
            ->andReturn('origin-uk-london-1.gyms.software');
        $cloudflare->shouldNotReceive('createCustomHostname');
        $cloudflare->shouldNotReceive('updateCustomHostname');
        $cloudflare->shouldNotReceive('updateCustomHostnameByHostname');
        $cloudflare->shouldNotReceive('ensureTenantHostnameDnsRecord');

        $this->artisan('cluster:repair-cloudflare-origins', ['--include-gyms' => true, '--dry-run' => true])
            ->expectsOutputToContain(
                "GYM {$premium->id} premium: would create hostname using origin 'uk-london-1.gyms.software' (sent as 'origin-uk-london-1.gyms.software'), plus its DNS record."
            )
            ->expectsOutputToContain(
                "GYM {$flex->id} flex: would update hostname using the Default origin server (the zone's fallback origin), plus its DNS record and custom domain flexgym.uk (update) with www.flexgym.uk."
            )
            ->assertExitCode(1); // the london node has no launch record
    }

    /**
     * A gym the admin node serves is handed no origin, which puts its hostname
     * back on Cloudflare's Default origin server. The local Fallback Origin
     * setting plays no part, so it is blank here.
     */
    #[Test]
    public function an_admin_hosted_gym_is_put_back_on_the_default_origin(): void
    {
        $flex = Gym::factory()->create([
            'subdomain' => 'flex',
            'server_node_id' => $this->admin->id,
            'cloudflare_hostname_id' => 'cf-flex',
        ]);

        $cloudflare = $this->cloudflareOn('');
        $cloudflare->shouldReceive('updateCustomHostname')
            ->once()
            ->with('cf-flex', 'flex', null)
            ->andReturn(['success' => true]);
        $cloudflare->shouldReceive('ensureTenantHostnameDnsRecord')
            ->once()
            ->with('flex.gyms.software', null)
            ->andReturn(['success' => true]);
        $cloudflare->shouldNotReceive('createCustomHostname');

        $this->artisan('cluster:repair-cloudflare-origins', ['--gym' => 'flex'])
            ->expectsOutputToContain("GYM {$flex->id} flex: updated custom hostname origin; DNS record synced.")
            ->expectsOutputToContain('Gyms  -> processed=1 updated=1 created=0 skipped=0 failed=0')
            ->assertExitCode(0);
    }

    /**
     * The repair that left flexfitnessgym.uk behind on 2026-10-17: the gym's
     * own domain and its platform name's DNS record go with the hostname.
     */
    #[Test]
    public function a_gym_is_repaired_with_its_dns_record_and_custom_domain(): void
    {
        $flex = $this->flexWithCustomDomain();

        $cloudflare = $this->cloudflareOn('app.gyms.software');
        $cloudflare->shouldReceive('updateCustomHostname')->once()->with('cf-flex', 'flex', null)->andReturn(['success' => true]);
        $cloudflare->shouldReceive('ensureTenantHostnameDnsRecord')->once()->with('flex.gyms.software', null)->andReturn(['success' => true]);
        $cloudflare->shouldReceive('updateCustomHostnameByHostname')->once()->with('cf-flexgym', 'flexgym.uk', null)->andReturn(['success' => true]);
        $cloudflare->shouldReceive('ensureCustomHostnameForDomain')->once()->with('www.flexgym.uk', null)->andReturn(['success' => true]);
        $cloudflare->shouldNotReceive('createCustomHostname');
        $cloudflare->shouldNotReceive('createCustomHostnameForDomain');
        $cloudflare->shouldNotReceive('deleteCustomHostname');

        $this->artisan('cluster:repair-cloudflare-origins', ['--gym' => 'flex'])
            ->expectsOutputToContain("GYM {$flex->id} flex: updated custom hostname origin; DNS record and custom domain flexgym.uk synced.")
            ->expectsOutputToContain("GYM {$flex->id} flex: www.flexgym.uk covered too.")
            ->expectsOutputToContain('Gyms  -> processed=1 updated=1 created=0 skipped=0 failed=0')
            ->assertExitCode(0);
    }

    /**
     * --recreate starts the platform hostname over, but the gym's own domain is
     * updated in place: recreating it would send it back through Cloudflare's
     * validation, and the domain would be down until it passed.
     */
    #[Test]
    public function recreate_starts_the_platform_hostname_over_and_keeps_the_custom_domain_hostname(): void
    {
        $flex = $this->flexWithCustomDomain();

        $cloudflare = $this->cloudflareOn('app.gyms.software');
        $cloudflare->shouldReceive('deleteCustomHostname')->once()->with('cf-flex')->andReturn(['success' => true]);
        $cloudflare->shouldReceive('createCustomHostname')->once()->with('flex', null)
            ->andReturn(['success' => true, 'hostname_id' => 'cf-flex-new']);
        $cloudflare->shouldReceive('ensureTenantHostnameDnsRecord')->once()->with('flex.gyms.software', null)->andReturn(['success' => true]);
        $cloudflare->shouldReceive('updateCustomHostnameByHostname')->once()->with('cf-flexgym', 'flexgym.uk', null)->andReturn(['success' => true]);
        $cloudflare->shouldReceive('ensureCustomHostnameForDomain')->once()->with('www.flexgym.uk', null)->andReturn(['success' => true]);
        $cloudflare->shouldNotReceive('createCustomHostnameForDomain');

        $this->artisan('cluster:repair-cloudflare-origins', ['--gym' => 'flex', '--recreate' => true])
            ->expectsOutputToContain("GYM {$flex->id} flex: recreated custom hostname; DNS record and custom domain flexgym.uk synced.")
            ->expectsOutputToContain('Gyms  -> processed=1 updated=0 created=1 skipped=0 failed=0')
            ->assertExitCode(0);

        $this->assertSame('cf-flex-new', $flex->fresh()->cloudflare_hostname_id);
        $this->assertSame('cf-flexgym', $flex->fresh()->custom_domain_hostname_id);
    }

    #[Test]
    public function a_failed_sync_is_counted_and_says_why(): void
    {
        $flex = $this->flexWithCustomDomain();

        $cloudflare = $this->cloudflareOn('app.gyms.software');
        $cloudflare->shouldReceive('updateCustomHostname')->once()
            ->andReturn(['success' => false, 'message' => 'Cloudflare API unavailable']);
        $cloudflare->shouldNotReceive('ensureTenantHostnameDnsRecord');
        $cloudflare->shouldNotReceive('updateCustomHostnameByHostname');

        $this->artisan('cluster:repair-cloudflare-origins', ['--gym' => 'flex'])
            ->expectsOutputToContain("GYM {$flex->id} flex: Cloudflare hostname update failed: Cloudflare API unavailable")
            ->expectsOutputToContain('Gyms  -> processed=1 updated=0 created=0 skipped=0 failed=1')
            ->assertExitCode(1);
    }

    #[Test]
    public function the_origin_preview_maps_a_client_node_host_to_its_twin_without_calling_cloudflare(): void
    {
        // A migration seeds this setting from .env, and the setting wins over config.
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');
        Http::fake();

        $service = new CloudflareSaasService;

        $this->assertSame('origin-uk-london-1.gyms.software', $service->customOriginServerFor('premium', 'uk-london-1.gyms.software'));
        $this->assertSame('origin-uk-london-1.gyms.software:8443', $service->customOriginServerFor('premium', 'https://uk-london-1.gyms.software:8443/'));
        $this->assertSame('app.gyms.software', $service->customOriginServerFor('flex', 'app.gyms.software'));
        $this->assertSame('origin-premium.gyms.software', $service->customOriginServerFor('premium', '203.0.113.7'));
        $this->assertNull($service->customOriginServerFor('premium', ''));

        Http::assertNothingSent();
    }

    /**
     * Cloudflare switched on with the given fallback origin, as in
     * TenantMoveToAdminNodeTest. Each test adds the calls it expects.
     */
    private function cloudflareOn(string $fallbackOrigin): MockInterface
    {
        $cloudflare = Mockery::mock(CloudflareSaasService::class);
        $cloudflare->shouldReceive('baseDomain')->andReturn('gyms.software');
        $cloudflare->shouldReceive('isEnabled')->andReturnTrue();
        $cloudflare->shouldReceive('fallbackOrigin')->andReturn($fallbackOrigin);
        $cloudflare->shouldReceive('hostnameForSubdomain')->andReturnUsing(fn (string $subdomain): string => $subdomain.'.gyms.software');
        $this->app->instance(CloudflareSaasService::class, $cloudflare);

        return $cloudflare;
    }

    /**
     * A gym the admin node serves, with a platform hostname and a domain of
     * its own on Cloudflare, as Flex Fitness has.
     */
    private function flexWithCustomDomain(): Gym
    {
        return Gym::factory()->create([
            'subdomain' => 'flex',
            'server_node_id' => null,
            'cloudflare_hostname_id' => 'cf-flex',
            'custom_domain' => 'flexgym.uk',
            'custom_domain_hostname_id' => 'cf-flexgym',
        ]);
    }

    private function node(string $name, bool $isAdmin): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => 'https://'.$name.'.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt($name.'-token'),
            'api_token_encrypted' => encrypt($name.'-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => $isAdmin,
        ]);
    }
}
