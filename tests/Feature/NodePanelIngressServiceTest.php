<?php

namespace Tests\Feature;

use App\Services\NodePanelApiClient;
use App\Services\NodePanelIngressService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Ingress SSL spec for launched nodes.
 *
 * NodePanel issues one site-level certificate covering the primary domain plus
 * every attached domain, and points the vhost at whichever certificate it
 * issued last. A per-domain certificate therefore narrows the vhost to a single
 * name — which on 2026-08-06 left uk-london-1.gyms.software serving a cert whose
 * only SAN was origin-uk-london-1.gyms.software, and cluster ping failed on it.
 */
class NodePanelIngressServiceTest extends TestCase
{
    private const BASE = 'https://panel.example.test';
    private const SITE = 'site_01test';
    private const NODE_HOST = 'uk-london-1.example.test';
    private const ORIGIN_HOST = 'origin-uk-london-1.example.test';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(NodePanelIngressService::class, fn (): NodePanelIngressService => new class (app(NodePanelApiClient::class)) extends NodePanelIngressService {
            protected function pause(int $seconds): void
            {
            }
        });
    }

    public function test_it_issues_one_site_level_certificate_and_never_a_per_domain_one(): void
    {
        $this->fakePanel(certificates: []);

        $result = $this->ensureIngress(uncoveredHosts: [self::NODE_HOST, self::ORIGIN_HOST]);

        $this->assertSame('issued', $result['ssl_action']);
        $this->assertSame([self::NODE_HOST, self::ORIGIN_HOST], $result['ssl_hosts']);

        $sslRequests = $this->sslRequestBodies();
        $this->assertCount(1, $sslRequests, 'Exactly one certificate request may be sent.');
        $this->assertSame([], $sslRequests[0], 'A site-level request carries no domainId.');
    }

    public function test_it_skips_issuance_when_the_node_already_serves_every_hostname(): void
    {
        $this->fakePanel(certificates: []);

        $result = $this->ensureIngress(uncoveredHosts: []);

        $this->assertSame('already_covered', $result['ssl_action']);
        $this->assertSame([], $this->sslRequestBodies());
    }

    public function test_it_reissues_when_the_served_certificate_misses_the_node_hostname(): void
    {
        // The panel reports an issued certificate, but its record says nothing
        // about coverage (domainName is null), so only the node's answer counts.
        $this->fakePanel(certificates: [
            ['id' => 'ssl_01', 'status' => 'issued', 'domainName' => null],
        ]);

        $result = $this->ensureIngress(uncoveredHosts: [self::NODE_HOST]);

        $this->assertSame('issued', $result['ssl_action']);
        $this->assertCount(1, $this->sslRequestBodies());
    }

    public function test_it_fails_loudly_when_the_node_still_serves_an_uncovered_hostname(): void
    {
        $this->fakePanel(certificates: []);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('still serves a certificate that does not cover: ' . self::NODE_HOST);

        // Always uncovered: issuance happens, re-probing never clears it.
        $this->ensureIngress(uncoveredHosts: [self::NODE_HOST], clearAfterIssue: false);
    }

    public function test_without_a_probe_it_issues_only_when_the_site_has_no_certificate(): void
    {
        $this->fakePanel(certificates: [
            ['id' => 'ssl_01', 'status' => 'issued', 'domainName' => null],
        ]);

        $result = $this->ensureIngress(uncoveredHosts: null);

        $this->assertSame('already_covered', $result['ssl_action']);
        $this->assertSame([], $this->sslRequestBodies());
    }

    public function test_a_probe_that_cannot_run_falls_back_to_the_panel_records(): void
    {
        $this->fakePanel(certificates: []);

        $result = $this->ensureIngress(uncoveredHosts: null, probeThrows: true);

        $this->assertSame('issued', $result['ssl_action']);
        $this->assertCount(1, $this->sslRequestBodies());
    }

    /**
     * @param array<int, string>|null $uncoveredHosts null omits the probe entirely
     * @return array{attached_domains: array<int, string>, wildcard_attached: bool, wildcard_error: string|null, ssl_hosts: array<int, string>, ssl_action: string}
     */
    private function ensureIngress(
        ?array $uncoveredHosts,
        bool $clearAfterIssue = true,
        bool $probeThrows = false,
    ): array {
        $probeCalls = 0;
        $probe = null;

        if ($probeThrows) {
            $probe = function (array $hosts): array {
                throw new \RuntimeException('ssh unavailable');
            };
        } elseif ($uncoveredHosts !== null) {
            $probe = function (array $hosts) use ($uncoveredHosts, $clearAfterIssue, &$probeCalls): array {
                $probeCalls++;

                return $probeCalls > 1 && $clearAfterIssue ? [] : $uncoveredHosts;
            };
        }

        return app(NodePanelIngressService::class)->ensureIngress(
            baseUrl: self::BASE,
            apiToken: 'token',
            siteId: self::SITE,
            nodeHostname: self::NODE_HOST,
            originHostname: self::ORIGIN_HOST,
            wildcardHostname: '*.example.test',
            idempotencyKeyPrefix: 'gsl-test',
            tlsCoverageProbe: $probe,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $certificates
     */
    private function fakePanel(array $certificates): void
    {
        $operation = [
            'data' => [
                'id' => 'op_01',
                'status' => 'succeeded',
                'type' => 'ssl.issue',
                'resource' => ['type' => 'ssl_certificate', 'id' => 'ssl_new'],
            ],
        ];

        Http::fake([
            self::BASE . '/v1/sites/' . self::SITE . '/ssl-certificates' => Http::response($operation, 202),
            self::BASE . '/v1/ssl-certificates*' => Http::response(['data' => $certificates]),
            self::BASE . '/v1/sites/' . self::SITE . '/domains' => Http::response([
                'data' => [
                    'id' => 'dom_new',
                    'status' => 'succeeded',
                    'type' => 'domain.attach',
                    'resource' => ['type' => 'domain', 'id' => 'dom_new'],
                ],
            ], 202),
            self::BASE . '/v1/domains*' => Http::response([
                'data' => [
                    ['id' => 'dom_origin', 'domain' => self::ORIGIN_HOST],
                    ['id' => 'dom_wildcard', 'domain' => '*.example.test'],
                ],
            ]),
            self::BASE . '/v1/sites/' . self::SITE => Http::response([
                'data' => ['id' => self::SITE, 'primaryDomain' => self::NODE_HOST],
            ]),
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function sslRequestBodies(): array
    {
        $bodies = [];
        foreach (Http::recorded() as [$request]) {
            if ($request->method() !== 'POST') {
                continue;
            }
            if (!str_ends_with($request->url(), '/sites/' . self::SITE . '/ssl-certificates')) {
                continue;
            }

            $data = $request->data();
            $bodies[] = is_array($data) ? $data : [];
        }

        return $bodies;
    }
}
