<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * An admin saves a gym's custom domain before the owner has added the DNS
 * records, and the certificate can take days. Until the domain has served the
 * gym over HTTPS, the platform subdomain must keep working instead of sending
 * members, staff, kiosks and tills to a host that does not answer.
 */
class CustomDomainGoLiveRedirectTest extends TestCase
{
    use RefreshDatabase;

    /** Inside Cloudflare's published 172.64.0.0/13. */
    private const CLOUDFLARE_EDGE = '172.68.10.11';

    private ServerNode $adminNode;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.admin_url' => 'https://gyms.software',
            'app.url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
        ]);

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
    }

    public function test_a_saved_custom_domain_that_is_not_live_yet_leaves_the_subdomain_working(): void
    {
        Gym::factory()->create([
            'subdomain' => 'flexgym',
            'custom_domain' => 'flexgym.co.uk',
            'is_active' => true,
        ]);

        $this->get('https://flexgym.gyms.software/gym/login')->assertOk();
        $this->get('https://flexgym.gyms.software/member/login')->assertOk();

        $post = $this->post('https://flexgym.gyms.software/gym/login', []);
        $this->assertNotSame(308, $post->getStatusCode());
        $this->assertStringNotContainsString('flexgym.co.uk', (string) $post->headers->get('Location'));
    }

    public function test_the_first_https_visit_on_the_custom_domain_makes_it_the_main_address(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'flexgym',
            'custom_domain' => 'flexgym.co.uk',
            'is_active' => true,
        ]);

        // Recording it must not save the model: that would send the gym to
        // the admin node and run its update hooks on a visitor's request.
        Http::fake();
        Event::fake(['eloquent.updating: '.Gym::class, 'eloquent.updated: '.Gym::class, 'eloquent.saved: '.Gym::class]);

        $this->throughCloudflare('https')->get('https://flexgym.co.uk/gym/login')->assertOk();

        $this->assertSame('flexgym.co.uk', $gym->fresh()->custom_domain_live_host);
        Http::assertNothingSent();
        Event::assertNotDispatched('eloquent.updating: '.Gym::class);
        Event::assertNotDispatched('eloquent.updated: '.Gym::class);
        Event::assertNotDispatched('eloquent.saved: '.Gym::class);

        $this->get('https://flexgym.gyms.software/gym/login?x=1')
            ->assertStatus(301)
            ->assertRedirect('https://flexgym.co.uk/gym/login?x=1');

        $this->post('https://flexgym.gyms.software/gym/login', [])
            ->assertStatus(308)
            ->assertRedirect('https://flexgym.co.uk/gym/login');
    }

    public function test_a_www_custom_domain_is_recorded_by_its_www_host(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'flexgym',
            'custom_domain' => 'www.flexgym.co.uk',
            'is_active' => true,
        ]);

        $this->throughCloudflare('https')->get('https://www.flexgym.co.uk/gym/login')->assertOk();

        $this->assertSame('www.flexgym.co.uk', $gym->fresh()->custom_domain_live_host);
        $this->get('https://flexgym.gyms.software/gym/login')
            ->assertStatus(301)
            ->assertRedirect('https://www.flexgym.co.uk/gym/login');
    }

    public function test_a_plain_http_visit_does_not_count_as_live(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'flexgym',
            'custom_domain' => 'flexgym.co.uk',
            'is_active' => true,
        ]);

        // Without a certificate the domain can still answer over plain HTTP.
        $this->throughCloudflare('http')->get('http://flexgym.co.uk/gym/login')->assertOk();

        $this->assertNull($gym->fresh()->custom_domain_live_host);
        $this->get('https://flexgym.gyms.software/gym/login')->assertOk();
    }

    /**
     * Cloudflare can pull from the origin over HTTPS while the visitor is on
     * plain HTTP, for example while the certificate is still being validated.
     * What counts is the visitor's scheme, from CF-Visitor.
     */
    public function test_an_https_origin_pull_for_a_plain_http_visitor_does_not_count_as_live(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'flexgym',
            'custom_domain' => 'flexgym.co.uk',
            'is_active' => true,
        ]);

        $this->throughCloudflare('http')->get('https://flexgym.co.uk/gym/login')->assertOk();

        $this->assertNull($gym->fresh()->custom_domain_live_host);
        $this->get('https://flexgym.gyms.software/gym/login')->assertOk();
    }

    /**
     * Anyone can open HTTPS straight to a node and send any Host header, with
     * CF-Visitor too. Only a request that came through Cloudflare counts.
     */
    public function test_an_https_request_sent_straight_to_the_node_does_not_count_as_live(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'flexgym',
            'custom_domain' => 'flexgym.co.uk',
            'is_active' => true,
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->withHeaders(['CF-Visitor' => '{"scheme":"https"}', 'CF-Connecting-IP' => '198.51.100.7'])
            ->get('https://flexgym.co.uk/gym/login')
            ->assertOk();

        $this->assertNull($gym->fresh()->custom_domain_live_host);
        $this->get('https://flexgym.gyms.software/gym/login')->assertOk();
    }

    public function test_the_page_is_still_served_when_recording_the_domain_fails(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'flexgym',
            'custom_domain' => 'flexgym.co.uk',
            'is_active' => true,
        ]);

        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_starts_with(strtolower(ltrim($query)), 'update') && str_contains($query, 'custom_domain_live_host')) {
                throw new \RuntimeException('The database went away.');
            }
        });
        Log::spy();

        $this->throughCloudflare('https')->get('https://flexgym.co.uk/gym/login')->assertOk();

        $this->assertNull($gym->fresh()->custom_domain_live_host);
        Log::shouldHaveReceived('warning')
            ->with('Could not record that a custom domain is live', Mockery::on(
                fn (array $context): bool => ($context['host'] ?? null) === 'flexgym.co.uk'
            ));
    }

    public function test_a_new_custom_domain_has_to_go_live_again(): void
    {
        Gym::factory()->create([
            'subdomain' => 'flexgym',
            'custom_domain' => 'flexfitnessgym.uk',
            'custom_domain_live_host' => 'flexgym.co.uk',
            'is_active' => true,
        ]);

        $this->get('https://flexgym.gyms.software/gym/login')->assertOk();
    }

    /**
     * A domain is often removed because its DNS or certificate broke. Added
     * back, it has to prove itself again before the subdomain sends anyone.
     */
    public function test_a_custom_domain_removed_and_added_back_has_to_go_live_again(): void
    {
        Http::fake();

        $gym = Gym::factory()->create([
            'subdomain' => 'flexgym',
            'custom_domain' => 'flexgym.co.uk',
            'custom_domain_live_host' => 'flexgym.co.uk',
            'is_active' => true,
        ]);

        // Only a spelling change of the same domain keeps it.
        $gym->update(['custom_domain' => 'FlexGym.co.uk']);
        $this->assertSame('flexgym.co.uk', $gym->fresh()->custom_domain_live_host);

        $gym->update(['custom_domain' => null]);
        $this->assertNull($gym->fresh()->custom_domain_live_host);

        $gym->update(['custom_domain' => 'flexgym.co.uk']);
        $this->assertNull($gym->fresh()->custom_domain_live_host);

        $this->get('https://flexgym.gyms.software/gym/login')->assertOk();
    }

    public function test_the_apex_of_a_www_domain_that_is_not_live_goes_to_the_subdomain(): void
    {
        Gym::factory()->create([
            'subdomain' => 'flexgym',
            'custom_domain' => 'www.flexgym.co.uk',
            'is_active' => true,
        ]);

        $this->get('https://flexgym.co.uk/gym/login')
            ->assertStatus(301)
            ->assertRedirect('https://flexgym.gyms.software/gym/login');
    }

    /**
     * After a deploy or a move, the node knows of no live domain until one is
     * visited. The scheduled check opens each domain this node hosts that is
     * not known to be live, and leaves the rest alone.
     */
    public function test_the_check_opens_only_this_nodes_custom_domains_not_yet_live(): void
    {
        $otherNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Client Node',
            'url' => 'https://europe-01.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('client-token'),
            'api_token_encrypted' => encrypt('client-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        Gym::factory()->create(['subdomain' => 'pending', 'custom_domain' => 'pending-gym.co.uk', 'is_active' => true, 'server_node_id' => $this->adminNode->id]);
        Gym::factory()->create(['subdomain' => 'live', 'custom_domain' => 'live-gym.co.uk', 'custom_domain_live_host' => 'live-gym.co.uk', 'is_active' => true, 'server_node_id' => $this->adminNode->id]);
        Gym::factory()->create(['subdomain' => 'closed', 'custom_domain' => 'closed-gym.co.uk', 'is_active' => false, 'server_node_id' => $this->adminNode->id]);
        Gym::factory()->create(['subdomain' => 'elsewhere', 'custom_domain' => 'elsewhere-gym.co.uk', 'is_active' => true, 'server_node_id' => $otherNode->id]);
        Gym::factory()->create(['subdomain' => 'plain', 'is_active' => true, 'server_node_id' => $this->adminNode->id]);

        Http::fake(['*' => Http::response('', 200)]);

        $this->artisan('custom-domains:confirm-live')
            ->expectsOutput('pending-gym.co.uk: not live on this node yet, the subdomain keeps working.')
            ->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://pending-gym.co.uk/');
    }

    private function throughCloudflare(string $visitorScheme): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => self::CLOUDFLARE_EDGE])
            ->withHeaders([
                'CF-Connecting-IP' => '198.51.100.7',
                'CF-Visitor' => json_encode(['scheme' => $visitorScheme]),
            ]);
    }
}
