<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\CloudflareSaasService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Wire-level spec for the DNS record that makes a tenant hostname resolvable.
 */
class CloudflareTenantHostnameDnsTest extends TestCase
{
    use RefreshDatabase;

    private const DNS = 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records';

    protected function setUp(): void
    {
        parent::setUp();

        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'db.example.test');
    }

    #[Test]
    public function it_creates_a_proxied_cname_at_the_node_origin(): void
    {
        $this->fakeDns(existing: []);

        $result = app(CloudflareSaasService::class)->ensureTenantHostnameDnsRecord(
            'alpha.db.example.test',
            'origin-uk-london-1.db.example.test'
        );

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));
        $this->assertSame('origin-uk-london-1.db.example.test', $result['target']);

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === self::DNS
                && $request['type'] === 'CNAME'
                && $request['name'] === 'alpha.db.example.test'
                && $request['content'] === 'origin-uk-london-1.db.example.test'
                && $request['proxied'] === true;
        });
    }

    #[Test]
    public function it_falls_back_to_the_zone_apex_when_there_is_no_origin(): void
    {
        $this->fakeDns(existing: []);

        $result = app(CloudflareSaasService::class)->ensureTenantHostnameDnsRecord('alpha.db.example.test', null);

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));
        $this->assertSame('db.example.test', $result['target']);

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
            && $request['content'] === 'db.example.test'
            && $request['proxied'] === true);
    }

    #[Test]
    public function it_repoints_an_existing_record_instead_of_adding_a_second_one(): void
    {
        $this->fakeDns(existing: [[
            'id' => 'rec-1',
            'type' => 'CNAME',
            'name' => 'alpha.db.example.test',
            'content' => 'origin-old-node.db.example.test',
            'proxied' => true,
        ]]);

        $result = app(CloudflareSaasService::class)->ensureTenantHostnameDnsRecord(
            'alpha.db.example.test',
            'origin-uk-london-1.db.example.test'
        );

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'PUT'
            && $request->url() === self::DNS . '/rec-1'
            && $request['content'] === 'origin-uk-london-1.db.example.test');
        Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
            && $request->url() === self::DNS);
    }

    #[Test]
    public function it_clears_an_address_record_that_would_conflict_with_the_cname(): void
    {
        $this->fakeDns(existing: [[
            'id' => 'rec-a',
            'type' => 'A',
            'name' => 'alpha.db.example.test',
            'content' => '203.0.113.10',
            'proxied' => true,
        ]]);

        $result = app(CloudflareSaasService::class)->ensureTenantHostnameDnsRecord(
            'alpha.db.example.test',
            'origin-uk-london-1.db.example.test'
        );

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'DELETE'
            && $request->url() === self::DNS . '/rec-a');
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
            && $request['type'] === 'CNAME');
    }

    /**
     * Tenant records are always proxied. A DNS-only record on the name is a
     * server node's own address (or a mail host), and replacing it would
     * send that server's traffic somewhere else.
     */
    #[Test]
    #[DataProvider('dnsOnlyRecords')]
    public function it_leaves_a_dns_only_record_alone_and_fails(array $record): void
    {
        $this->fakeDns(existing: [array_merge($record, [
            'name' => 'alpha.db.example.test',
            'proxied' => false,
        ])]);

        $result = app(CloudflareSaasService::class)->ensureTenantHostnameDnsRecord(
            'alpha.db.example.test',
            'origin-uk-london-1.db.example.test'
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('already points at another server', (string) $result['message']);

        Http::assertNotSent(fn (HttpRequest $request): bool => in_array($request->method(), ['POST', 'PUT', 'DELETE'], true)
            && str_starts_with($request->url(), self::DNS));
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function dnsOnlyRecords(): array
    {
        return [
            'a node address' => [['id' => 'rec-node', 'type' => 'A', 'content' => '203.0.113.30']],
            'a mail host alias' => [['id' => 'rec-mail', 'type' => 'CNAME', 'content' => 'mx.mailhost.example']],
        ];
    }

    #[Test]
    public function it_skips_a_record_that_would_point_at_itself(): void
    {
        $this->fakeDns(existing: []);

        $result = app(CloudflareSaasService::class)->ensureTenantHostnameDnsRecord(
            'alpha.db.example.test',
            'alpha.db.example.test'
        );

        $this->assertTrue($result['success']);
        $this->assertTrue($result['skipped']);

        Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
            && $request->url() === self::DNS);
    }

    #[Test]
    public function it_reads_the_record_a_custom_domain_has_in_its_own_zone(): void
    {
        // www.ironworksgym.uk is no zone; ironworksgym.uk is one in this account.
        Http::fake([
            'https://api.cloudflare.com/client/v4/zones?name=www.ironworksgym.uk' => Http::response(['success' => true, 'result' => []]),
            'https://api.cloudflare.com/client/v4/zones?name=ironworksgym.uk' => Http::response(['success' => true, 'result' => [['id' => 'gym-zone']]]),
            'https://api.cloudflare.com/client/v4/zones/gym-zone/dns_records*' => Http::response(['success' => true, 'result' => [
                ['type' => 'A', 'name' => 'www.ironworksgym.uk', 'content' => '203.0.113.7', 'proxied' => true],
                ['type' => 'TXT', 'name' => 'www.ironworksgym.uk', 'content' => 'v=spf1 -all', 'proxied' => false],
            ]]),
        ]);

        $zone = app(CloudflareSaasService::class)->customDomainZoneRecords('WWW.IronworksGym.uk');

        $this->assertSame([
            'zone' => 'ironworksgym.uk',
            'records' => [['type' => 'A', 'content' => '203.0.113.7', 'proxied' => true]],
        ], $zone);
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://api.cloudflare.com/client/v4/zones/gym-zone/dns_records?name=www.ironworksgym.uk&per_page=100');
        Http::assertNotSent(fn (HttpRequest $request): bool => $request->url() === 'https://api.cloudflare.com/client/v4/zones?name=uk');

        // No zone in this account, or none this token can see.
        Http::fake(['https://api.cloudflare.com/client/v4/*' => Http::response(['success' => true, 'result' => []])]);
        $this->assertNull(app(CloudflareSaasService::class)->customDomainZoneRecords('premiumfitness.one'));
    }

    /**
     * The origin lookup and the tenant lookup hit the same endpoint with
     * different ?name= values; the managed origin must read back as already
     * having its A record, which is what the node launch creates.
     *
     * @param array<int, array<string, mixed>> $existing records for the tenant hostname
     */
    private function fakeDns(array $existing): void
    {
        Http::fake([
            self::DNS . '?name=origin-*' => Http::response([
                'success' => true,
                'result' => [[
                    'id' => 'rec-origin',
                    'type' => 'A',
                    'name' => 'origin-uk-london-1.db.example.test',
                    'content' => '203.0.113.20',
                    'proxied' => true,
                ]],
            ]),
            self::DNS . '?name=alpha*' => Http::response(['success' => true, 'result' => $existing]),
            self::DNS . '*' => Http::response(['success' => true, 'result' => []]),
            'https://api.cloudflare.com/client/v4/*' => Http::response(['success' => true, 'result' => []]),
        ]);
    }
}
