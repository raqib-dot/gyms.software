<?php

namespace Tests\Feature;

use App\Http\Middleware\TrustProxies;
use App\Http\Requests\ContactInquiryRequest;
use App\Models\Enquiry;
use App\Models\ServerNode;
use App\Support\ClientIp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every node is behind Cloudflare, so the address PHP sees is a Cloudflare edge.
 * On 2026-09-14 every row in enquiries.ip_address on gyms.software was one, and a
 * spam bot shared one edge's contact-form limit with the real visitors behind it.
 */
class ClientIpResolutionTest extends TestCase
{
    use RefreshDatabase;

    // An edge address from enquiries.ip_address on gyms.software (29 of 59 rows).
    private const EDGE = '104.23.162.160';

    private const VISITOR = '198.51.100.23';

    // The software-admin bypass address hard-coded in config/security.php: the
    // one address a forger would most want to claim.
    private const ADMIN_BYPASS = '192.248.151.38';

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/__test/client-ip', fn (Request $request) => [
            'ip' => $request->ip(),
            'ips' => $request->ips(),
            'source' => ClientIp::forRequest($request)->source,
            'proxy' => ClientIp::forRequest($request)->proxyType,
        ]);
    }

    protected function tearDown(): void
    {
        // Symfony keeps trusted proxies in static state; do not hand them to the next test.
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);

        parent::tearDown();
    }

    #[Test]
    public function a_direct_connection_is_the_client(): void
    {
        $this->clientIpFrom('203.0.113.9')->assertExactJson([
            'ip' => '203.0.113.9',
            'ips' => ['203.0.113.9'],
            'source' => ClientIp::SOURCE_REMOTE_ADDR,
            'proxy' => ClientIp::PROXY_DIRECT,
        ]);
    }

    #[Test]
    public function cloudflare_headers_from_an_address_outside_cloudflare_are_ignored(): void
    {
        // The origin answers direct requests, so anyone who knows its address can
        // send these headers.
        $this->clientIpFrom('203.0.113.9', [
            'CF-Connecting-IP' => self::ADMIN_BYPASS,
            'CF-Ray' => 'forged0001-LHR',
            'CF-IPCountry' => 'GB',
            'X-Forwarded-For' => self::ADMIN_BYPASS,
        ])->assertExactJson([
            'ip' => '203.0.113.9',
            'ips' => ['203.0.113.9'],
            'source' => ClientIp::SOURCE_REMOTE_ADDR,
            'proxy' => ClientIp::PROXY_DIRECT,
        ]);
    }

    /**
     * Every edge address found in enquiries.ip_address on 2026-09-14.
     *
     * @return array<string, array{string}>
     */
    public static function productionEdgeAddresses(): array
    {
        $edges = ['104.23.162.160', '141.101.105.143', '172.68.50.74', '172.68.50.75', '172.69.68.58', '172.71.241.156', '108.162.221.47'];

        return array_combine($edges, array_map(fn (string $edge) => [$edge], $edges));
    }

    #[Test]
    #[DataProvider('productionEdgeAddresses')]
    public function a_request_relayed_by_cloudflare_is_the_visitor_in_cf_connecting_ip(string $edge): void
    {
        $this->clientIpFrom($edge, [
            'CF-Connecting-IP' => self::VISITOR,
            'X-Forwarded-For' => self::VISITOR,
        ])->assertExactJson([
            'ip' => self::VISITOR,
            'ips' => [self::VISITOR],
            'source' => ClientIp::SOURCE_CF_CONNECTING_IP,
            'proxy' => ClientIp::PROXY_CLOUDFLARE,
        ]);
    }

    #[Test]
    public function forwarded_for_entries_a_visitor_adds_never_reach_ip(): void
    {
        // Cloudflare appends to an X-Forwarded-For the visitor sent, so the left
        // of the header is whatever they chose to put there.
        $this->clientIpFrom(self::EDGE, [
            'CF-Connecting-IP' => self::VISITOR,
            'X-Forwarded-For' => self::ADMIN_BYPASS.', 10.0.0.1, '.self::VISITOR,
        ])->assertJson(['ip' => self::VISITOR, 'ips' => [self::VISITOR]]);
    }

    /**
     * Cloudflare marks every Worker subrequest with CF-Worker, naming the zone the
     * Worker belongs to.
     *
     * @return array<string, array{array<string, string>}>
     */
    public static function cloudflareWorkerRequests(): array
    {
        return [
            // A Worker in another zone calling one of our hostnames: Cloudflare puts
            // the Worker's own address in CF-Connecting-IP.
            'calling our zone' => [[
                'CF-Worker' => 'someone-else.example',
                'CF-Connecting-IP' => '2a06:98c0:3600::103',
                'X-Forwarded-For' => self::ADMIN_BYPASS.', 2a06:98c0:3600::103',
            ]],
            // A Worker sending a request through its own zone, pointed at our origin:
            // Cloudflare copies CF-Connecting-IP from the x-real-ip the Worker set.
            'through its own zone' => [[
                'CF-Worker' => 'attacker.example',
                'CF-Connecting-IP' => self::ADMIN_BYPASS,
                'CF-IPCountry' => 'GB',
            ]],
        ];
    }

    #[Test]
    #[DataProvider('cloudflareWorkerRequests')]
    public function a_request_sent_by_a_cloudflare_worker_counts_as_the_edge(array $headers): void
    {
        $this->clientIpFrom(self::EDGE, $headers)->assertExactJson([
            'ip' => self::EDGE,
            'ips' => [self::EDGE],
            'source' => ClientIp::SOURCE_REMOTE_ADDR,
            'proxy' => ClientIp::PROXY_CLOUDFLARE_WORKER,
        ]);
    }

    #[Test]
    public function a_dual_stack_listener_still_recognises_a_cloudflare_edge(): void
    {
        // nginx on a dual-stack socket reports an IPv4 peer as ::ffff:a.b.c.d.
        $this->clientIpFrom('::ffff:'.self::EDGE, ['CF-Connecting-IP' => self::VISITOR])->assertExactJson([
            'ip' => self::VISITOR,
            'ips' => [self::VISITOR],
            'source' => ClientIp::SOURCE_CF_CONNECTING_IP,
            'proxy' => ClientIp::PROXY_CLOUDFLARE,
        ]);
    }

    #[Test]
    public function an_ipv6_edge_and_visitor_resolve_the_same_way(): void
    {
        $this->clientIpFrom('2606:4700:10::6816:1', [
            'CF-Connecting-IP' => '2001:db8::42',
        ])->assertJson([
            'ip' => '2001:db8::42',
            'source' => ClientIp::SOURCE_CF_CONNECTING_IP,
            'proxy' => ClientIp::PROXY_CLOUDFLARE,
        ]);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function unusableCfConnectingIpHeaders(): array
    {
        return [
            'missing' => [['X-Forwarded-For' => self::VISITOR]],
            'not an address' => [['CF-Connecting-IP' => 'unknown', 'X-Forwarded-For' => self::VISITOR]],
            'a list' => [['CF-Connecting-IP' => self::ADMIN_BYPASS.', '.self::VISITOR]],
        ];
    }

    #[Test]
    #[DataProvider('unusableCfConnectingIpHeaders')]
    public function a_cloudflare_edge_without_a_usable_cf_connecting_ip_stays_the_edge(array $headers): void
    {
        $this->clientIpFrom(self::EDGE, $headers)->assertExactJson([
            'ip' => self::EDGE,
            'ips' => [self::EDGE],
            'source' => ClientIp::SOURCE_REMOTE_ADDR,
            'proxy' => ClientIp::PROXY_CLOUDFLARE,
        ]);
    }

    #[Test]
    public function cloudflare_headers_can_be_switched_off(): void
    {
        config()->set('security.proxy.trust_cloudflare_headers', false);

        $this->clientIpFrom(self::EDGE, ['CF-Connecting-IP' => self::VISITOR])->assertExactJson([
            'ip' => self::EDGE,
            'ips' => [self::EDGE],
            'source' => ClientIp::SOURCE_REMOTE_ADDR,
            'proxy' => ClientIp::PROXY_DIRECT,
        ]);
    }

    #[Test]
    public function a_configured_proxy_hands_over_the_nearest_address_it_did_not_add(): void
    {
        config()->set('security.proxy.trusted_proxies', ['10.0.0.0/8']);

        $this->clientIpFrom('10.0.0.2', [
            'X-Forwarded-For' => self::ADMIN_BYPASS.', '.self::VISITOR.', 10.0.0.3',
        ])->assertExactJson([
            'ip' => self::VISITOR,
            'ips' => [self::VISITOR],
            'source' => ClientIp::SOURCE_X_FORWARDED_FOR,
            'proxy' => ClientIp::PROXY_GENERIC,
        ]);
    }

    #[Test]
    public function cloudflare_in_front_of_a_configured_proxy_still_means_cf_connecting_ip(): void
    {
        config()->set('security.proxy.trusted_proxies', ['10.0.0.0/8']);

        $this->clientIpFrom('10.0.0.2', [
            'CF-Connecting-IP' => self::VISITOR,
            'X-Forwarded-For' => self::ADMIN_BYPASS.', '.self::EDGE,
        ])->assertExactJson([
            'ip' => self::VISITOR,
            'ips' => [self::VISITOR],
            'source' => ClientIp::SOURCE_CF_CONNECTING_IP,
            'proxy' => ClientIp::PROXY_CLOUDFLARE,
        ]);
    }

    #[Test]
    public function visitors_behind_one_cloudflare_edge_get_their_own_contact_form_limit(): void
    {
        $this->registerAdminNode();

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->submitContactForm(self::EDGE, ['CF-Connecting-IP' => self::VISITOR], $attempt)->assertOk();
        }

        $this->submitContactForm(self::EDGE, ['CF-Connecting-IP' => self::VISITOR], 11)->assertStatus(429);

        // Someone else reaching the site through the same edge is not caught by
        // the first visitor's limit.
        $this->submitContactForm(self::EDGE, ['CF-Connecting-IP' => '198.51.100.24'], 12)->assertOk();

        $this->assertSame(
            [self::VISITOR => 10, '198.51.100.24' => 1],
            Enquiry::query()->pluck('ip_address')->countBy()->all(),
        );
    }

    #[Test]
    public function rotating_a_forged_cf_connecting_ip_does_not_get_past_the_contact_form_limit(): void
    {
        $this->registerAdminNode();

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->submitContactForm('203.0.113.50', [
                'CF-Connecting-IP' => '198.51.100.'.$attempt,
                'CF-Ray' => 'forged'.$attempt.'-LHR',
            ], $attempt)->assertOk();
        }

        $this->submitContactForm('203.0.113.50', [
            'CF-Connecting-IP' => '198.51.100.11',
            'CF-Ray' => 'forged11-LHR',
        ], 11)->assertStatus(429);

        $this->assertSame(['203.0.113.50' => 10], Enquiry::query()->pluck('ip_address')->countBy()->all());
    }

    #[Test]
    public function turnstile_is_sent_the_visitors_address(): void
    {
        $request = Request::create('/en/contact', 'POST', [], [], [], [
            'REMOTE_ADDR' => self::EDGE,
            'HTTP_CF_CONNECTING_IP' => self::VISITOR,
            'HTTP_X_FORWARDED_FOR' => self::ADMIN_BYPASS.', '.self::VISITOR,
        ]);
        (new TrustProxies)->handle($request, fn () => response('ok'));

        // Turnstile is only checked outside local and testing.
        app()->instance('env', 'production');
        config()->set('services.cloudflare_turnstile', ['enabled' => true, 'sitekey' => 'test', 'secret' => 'test']);
        Http::fake(['challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response(['success' => true])]);

        $rules = ContactInquiryRequest::createFrom($request)->rules();
        Validator::make(['cf-turnstile-response' => 'widget-token'], ['cf-turnstile-response' => $rules['cf-turnstile-response']])->passes();

        Http::assertSent(fn ($sent) => $sent['remoteip'] === self::VISITOR);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function clientIpFrom(string $remoteAddr, array $headers = []): TestResponse
    {
        return $this->flushHeaders()
            ->withServerVariables(['REMOTE_ADDR' => $remoteAddr])
            ->withHeaders($headers)
            ->getJson('/__test/client-ip')
            ->assertOk();
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function submitContactForm(string $remoteAddr, array $headers, int $attempt): TestResponse
    {
        $this->flushHeaders()
            ->withServerVariables(['REMOTE_ADDR' => $remoteAddr])
            ->withHeaders($headers)
            ->get(route('contact.localized', ['locale' => 'en']))
            ->assertOk();

        // A fresh address each time, so only the hourly per-IP limit applies.
        return $this->postJson(route('contact.submit.localized', ['locale' => 'en']), [
            'submission_token' => session('contact_submit_token'),
            'first_name' => 'Edge',
            'last_name' => 'Visitor',
            'email' => "visitor{$attempt}@example.test",
            'topic' => Enquiry::TOPIC_SALES,
            'message' => "Submission number {$attempt}.",
        ]);
    }

    private function registerAdminNode(): void
    {
        Mail::fake();

        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_node_uuid', 'client-ip-admin-node');

        // The contact page only exists on the master host, which
        // TenantHostContext resolves from the admin node row.
        ServerNode::query()->create([
            'uuid' => 'client-ip-admin-node',
            'name' => 'Admin Node',
            'url' => 'http://127.0.0.1:8000',
            'region' => 'local',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
    }
}
