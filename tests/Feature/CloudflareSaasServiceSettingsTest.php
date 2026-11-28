<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Models\Setting;
use App\Services\CloudflareSaasService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CloudflareSaasServiceSettingsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function cloudflare_service_uses_database_settings_over_env_config(): void
    {
        config()->set('cluster.cloudflare.enabled', false);
        config()->set('cluster.cloudflare.api_token', 'env-token');
        config()->set('cluster.cloudflare.zone_id', 'env-zone');
        config()->set('cluster.cloudflare.base_domain', 'env.example.test');

        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'db.example.test');

        Http::fake([
            'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames' => Http::response([
                'success' => true,
                'result' => [
                    'id' => 'hostname-123',
                    'hostname' => 'alpha.db.example.test',
                ],
            ], 200),
        ]);

        $service = app(CloudflareSaasService::class);

        $this->assertTrue($service->isEnabled());
        $this->assertSame('db.example.test', $service->baseDomain());

        $result = $service->createCustomHostname('alpha', 'https://target-node.example.test');

        $this->assertTrue((bool) ($result['success'] ?? false));
        $this->assertSame('hostname-123', $result['hostname_id'] ?? null);

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames'
                && $request->hasHeader('Authorization', 'Bearer db-token')
                && $request['hostname'] === 'alpha.db.example.test'
                && $request['custom_origin_server'] === 'target-node.example.test';
        });
    }

    #[Test]
    public function fallback_origin_is_normalised_and_its_zone_record_read_with_proxy_status(): void
    {
        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.fallback_origin', 'https://origin.example.test:8443/');

        Http::fake([
            'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records*' => Http::response([
                'success' => true,
                'result' => [
                    ['type' => 'TXT', 'name' => 'origin.example.test', 'content' => 'v=spf1 -all', 'proxied' => false],
                    ['type' => 'A', 'name' => 'origin.example.test', 'content' => '45.32.238.250', 'proxied' => true],
                ],
            ], 200),
        ]);

        $service = app(CloudflareSaasService::class);

        $this->assertSame('origin.example.test:8443', $service->fallbackOrigin());

        $record = $service->originDnsRecord($service->fallbackOrigin());

        $this->assertTrue($record['success']);
        $this->assertTrue($record['found']);
        $this->assertSame('A', $record['type']);
        $this->assertSame('45.32.238.250', $record['content']);
        $this->assertTrue($record['proxied']);
        Http::assertSent(fn (HttpRequest $request): bool => str_starts_with($request->url(), 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records?')
            && str_contains($request->url(), 'name=origin.example.test')
            && $request->hasHeader('Authorization', 'Bearer db-token'));
    }

    #[Test]
    public function origin_dns_record_tells_a_missing_record_from_a_failed_lookup(): void
    {
        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');

        Http::fake([
            'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records?name=missing.example.test*' => Http::response(['success' => true, 'result' => []], 200),
            'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records?name=broken.example.test*' => Http::response(['success' => false, 'errors' => [['message' => 'Authentication error']]], 403),
        ]);

        $service = app(CloudflareSaasService::class);

        $this->assertSame(['success' => true, 'found' => false], $service->originDnsRecord('missing.example.test'));

        $broken = $service->originDnsRecord('broken.example.test');
        $this->assertFalse($broken['success']);
        $this->assertFalse($broken['found']);
        $this->assertSame('Authentication error', $broken['message']);
        $this->assertSame('', app(CloudflareSaasService::class)->fallbackOrigin(), 'Nothing configured means an empty origin, not the apex.');
    }

    #[Test]
    public function encrypted_setting_values_are_not_stored_as_plaintext(): void
    {
        Setting::set('cluster.cloudflare.api_token', 'sensitive-token', 'encrypted');

        $stored = \DB::table('settings')->where('key', 'cluster.cloudflare.api_token')->first(['value', 'type']);

        $this->assertNotNull($stored);
        $this->assertSame('encrypted', $stored->type);
        $this->assertNotSame('sensitive-token', (string) $stored->value);
        $this->assertSame('sensitive-token', Setting::get('cluster.cloudflare.api_token'));
    }

    #[Test]
    public function create_custom_hostname_maps_ip_origin_to_managed_zone_dns_hostname(): void
    {
        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        Http::fake([
            'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records*' => Http::response([
                'success' => true,
                'result' => [],
            ], 200),
            'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records' => Http::response([
                'success' => true,
                'result' => [
                    'id' => 'dns-123',
                    'name' => 'origin-node1.gyms.software',
                    'type' => 'A',
                    'content' => '155.138.220.25',
                ],
            ], 200),
            'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames' => Http::response([
                'success' => true,
                'result' => [
                    'id' => 'hostname-456',
                    'hostname' => 'node1.gyms.software',
                ],
            ], 200),
        ]);

        $service = app(CloudflareSaasService::class);
        $result = $service->createCustomHostname('node1', '155.138.220.25');

        $this->assertTrue((bool) ($result['success'] ?? false));
        $this->assertSame('hostname-456', $result['hostname_id'] ?? null);

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records'
                && $request['type'] === 'A'
                && $request['name'] === 'origin-node1.gyms.software'
                && $request['content'] === '155.138.220.25'
                && $request['proxied'] === true;
        });

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames'
                && $request['hostname'] === 'node1.gyms.software'
                && $request['custom_origin_server'] === 'origin-node1.gyms.software';
        });
    }

    #[Test]
    public function create_custom_hostname_repairs_missing_managed_origin_dns_record_for_origin_hostname(): void
    {
        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        $node = ServerNode::query()->create([
            'name' => 'Europe Node',
            'url' => 'https://europe-01.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('node-token'),
            'api_token_encrypted' => encrypt('node-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        ServerNodeLaunch::query()->create([
            'server_node_id' => $node->id,
            'status' => ServerNodeLaunch::STATUS_SUCCEEDED,
            'vultr_instance_ip' => '155.138.220.25',
        ]);

        Http::fake([
            'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records*' => Http::response([
                'success' => true,
                'result' => [],
            ], 200),
            'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records' => Http::response([
                'success' => true,
                'result' => [
                    'id' => 'dns-origin-001',
                    'name' => 'origin-europe-01.gyms.software',
                    'type' => 'A',
                    'content' => '155.138.220.25',
                ],
            ], 200),
            'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames' => Http::response([
                'success' => true,
                'result' => [
                    'id' => 'hostname-999',
                    'hostname' => 'flexfitness.gyms.software',
                ],
            ], 200),
        ]);

        $service = app(CloudflareSaasService::class);
        $result = $service->createCustomHostname('flexfitness', 'origin-europe-01.gyms.software');

        $this->assertTrue((bool) ($result['success'] ?? false));
        $this->assertSame('hostname-999', $result['hostname_id'] ?? null);

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records'
                && $request['type'] === 'A'
                && $request['name'] === 'origin-europe-01.gyms.software'
                && $request['content'] === '155.138.220.25'
                && $request['proxied'] === true;
        });

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames'
                && $request['hostname'] === 'flexfitness.gyms.software'
                && $request['custom_origin_server'] === 'origin-europe-01.gyms.software';
        });
    }

    #[Test]
    public function create_custom_hostname_using_node_hostname_enforces_dns_only_node_record(): void
    {
        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        $node = ServerNode::query()->create([
            'name' => 'Europe Node',
            'url' => 'https://europe-01.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('node-token'),
            'api_token_encrypted' => encrypt('node-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        ServerNodeLaunch::query()->create([
            'server_node_id' => $node->id,
            'status' => ServerNodeLaunch::STATUS_SUCCEEDED,
            'vultr_instance_ip' => '155.138.220.25',
        ]);

        Http::fake([
            'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records*' => Http::response([
                'success' => true,
                'result' => [],
            ], 200),
            'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records' => Http::response([
                'success' => true,
                'result' => [
                    'id' => 'dns-node-001',
                    'name' => 'europe-01.gyms.software',
                    'type' => 'A',
                    'content' => '155.138.220.25',
                    'proxied' => false,
                ],
            ], 200),
            'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames' => Http::response([
                'success' => true,
                'result' => [
                    'id' => 'hostname-node-origin-001',
                    'hostname' => 'flexfitness.gyms.software',
                ],
            ], 200),
        ]);

        $service = app(CloudflareSaasService::class);
        $result = $service->createCustomHostname('flexfitness', 'europe-01.gyms.software');

        $this->assertTrue((bool) ($result['success'] ?? false));
        $this->assertSame('hostname-node-origin-001', $result['hostname_id'] ?? null);

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records'
                && $request['type'] === 'A'
                && $request['name'] === 'europe-01.gyms.software'
                && $request['content'] === '155.138.220.25'
                && $request['proxied'] === false;
        });

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames'
                && $request['hostname'] === 'flexfitness.gyms.software'
                && $request['custom_origin_server'] === 'origin-europe-01.gyms.software';
        });

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records'
                && $request['type'] === 'A'
                && $request['name'] === 'origin-europe-01.gyms.software'
                && $request['content'] === '155.138.220.25'
                && $request['proxied'] === true;
        });
    }

    #[Test]
    public function create_custom_hostname_repairs_existing_gray_cloud_managed_origin_record(): void
    {
        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        $node = ServerNode::query()->create([
            'name' => 'Europe Node',
            'url' => 'https://europe-01.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('node-token'),
            'api_token_encrypted' => encrypt('node-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        ServerNodeLaunch::query()->create([
            'server_node_id' => $node->id,
            'status' => ServerNodeLaunch::STATUS_SUCCEEDED,
            'vultr_instance_ip' => '155.138.220.25',
        ]);

        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            $method = strtoupper($request->method());

            if ($method === 'GET' && str_starts_with($url, 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records')) {
                $query = parse_url($url, PHP_URL_QUERY);
                parse_str(is_string($query) ? $query : '', $params);
                $name = strtolower(trim((string) ($params['name'] ?? ''), '.'));

                if ($name === 'origin-europe-01.gyms.software') {
                    return Http::response([
                        'success' => true,
                        'result' => [[
                            'id' => 'dns-origin-gray',
                            'type' => 'A',
                            'name' => 'origin-europe-01.gyms.software',
                            'content' => '155.138.220.25',
                            'proxied' => false,
                        ]],
                    ], 200);
                }

                return Http::response(['success' => true, 'result' => []], 200);
            }

            if ($method === 'POST' && $url === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'dns-node-001',
                    ],
                ], 200);
            }

            if ($method === 'PUT' && $url === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records/dns-origin-gray') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'dns-origin-gray',
                    ],
                ], 200);
            }

            if ($method === 'POST' && $url === 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames') {
                return Http::response([
                    'success' => true,
                    'result' => [
                        'id' => 'hostname-1010',
                        'hostname' => 'flexfitness.gyms.software',
                    ],
                ], 200);
            }

            return Http::response([
                'success' => false,
                'errors' => [['message' => "Unexpected {$method} {$url}"]],
            ], 500);
        });

        $service = app(CloudflareSaasService::class);
        $result = $service->createCustomHostname('flexfitness', 'europe-01.gyms.software');

        $this->assertTrue((bool) ($result['success'] ?? false));

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->method() === 'PUT'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records/dns-origin-gray'
                && $request['type'] === 'A'
                && $request['name'] === 'origin-europe-01.gyms.software'
                && $request['content'] === '155.138.220.25'
                && $request['proxied'] === true;
        });

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames'
                && $request['hostname'] === 'flexfitness.gyms.software'
                && $request['custom_origin_server'] === 'origin-europe-01.gyms.software';
        });
    }

    #[Test]
    public function delete_dns_records_by_subdomain_removes_all_exact_cloudflare_dns_records(): void
    {
        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            $method = strtoupper($request->method());

            if ($method === 'GET' && str_starts_with($url, 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records')) {
                return Http::response([
                    'success' => true,
                    'result' => [
                        [
                            'id' => 'dns-a-001',
                            'type' => 'A',
                            'name' => 'sh.gyms.software',
                        ],
                        [
                            'id' => 'dns-cname-002',
                            'type' => 'CNAME',
                            'name' => 'sh.gyms.software',
                        ],
                    ],
                ], 200);
            }

            if ($method === 'DELETE' && str_starts_with($url, 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records/')) {
                return Http::response(['success' => true], 200);
            }

            return Http::response([
                'success' => false,
                'errors' => [['message' => "Unexpected {$method} {$url}"]],
            ], 500);
        });

        $result = app(CloudflareSaasService::class)->deleteDnsRecordsBySubdomain('sh');

        $this->assertTrue((bool) ($result['success'] ?? false));
        $this->assertSame(2, $result['deleted'] ?? null);

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->method() === 'GET'
                && str_starts_with($request->url(), 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records')
                && $request['name'] === 'sh.gyms.software';
        });

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records/dns-a-001';
        });

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/dns_records/dns-cname-002';
        });
    }

    /**
     * A gym on the admin node names no origin. The local Fallback Origin
     * setting is deliberately set here to show it is no longer written into
     * the hostname: Cloudflare's Default origin server follows the zone.
     */
    #[Test]
    public function a_hostname_created_without_an_origin_is_left_on_the_default_origin_server(): void
    {
        $this->cloudflareSettings();
        Setting::set('cluster.cloudflare.fallback_origin', 'app.db.example.test');

        Http::fake([
            'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames' => Http::response([
                'success' => true,
                'result' => ['id' => 'hostname-default', 'hostname' => 'flex.db.example.test'],
            ]),
        ]);

        $result = app(CloudflareSaasService::class)->createCustomHostname('flex', null);

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));
        $this->assertSame('hostname-default', $result['hostname_id']);

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames'
            && $request['hostname'] === 'flex.db.example.test'
            && ! array_key_exists('custom_origin_server', $request->data()));
    }

    /**
     * Cloudflare does not document what clears custom_origin_server. Here it
     * ignores the empty string and honours null, so the service has to read
     * the hostname it gets back instead of trusting a 200.
     */
    #[Test]
    public function updating_a_hostname_with_no_origin_clears_its_custom_origin_and_checks_the_answer(): void
    {
        $this->cloudflareSettings();
        $endpoint = 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames/hostname-flex';

        Http::fake(function (HttpRequest $request) use ($endpoint) {
            if ($request->url() !== $endpoint) {
                return Http::response(['success' => false, 'errors' => [['message' => 'Unexpected '.$request->url()]]], 500);
            }

            $hostname = ['id' => 'hostname-flex', 'hostname' => 'flex.db.example.test'];
            $data = $request->method() === 'PATCH' ? $request->data() : [];
            $cleared = array_key_exists('custom_origin_server', $data) && $data['custom_origin_server'] === null;
            if (! $cleared) {
                $hostname['custom_origin_server'] = 'origin-uk-london-1.db.example.test';
            }

            return Http::response(['success' => true, 'result' => $hostname]);
        });

        $result = app(CloudflareSaasService::class)->updateCustomHostname('hostname-flex', 'flex', null);

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));

        $patches = Http::recorded(fn (HttpRequest $request): bool => $request->method() === 'PATCH')
            ->map(fn (array $pair): array => $pair[0]->data())
            ->values();
        $this->assertCount(2, $patches);
        $this->assertSame('', $patches[0]['custom_origin_server']);
        $this->assertSame('flex.db.example.test', $patches[0]['hostname']);
        $this->assertArrayHasKey('custom_origin_server', $patches[1]);
        $this->assertNull($patches[1]['custom_origin_server']);
    }

    #[Test]
    public function a_hostname_already_on_the_default_origin_is_not_patched(): void
    {
        $this->cloudflareSettings();
        $endpoint = 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames/hostname-flex';

        Http::fake([
            $endpoint => Http::response(['success' => true, 'result' => ['id' => 'hostname-flex', 'hostname' => 'flex.db.example.test']]),
        ]);

        $result = app(CloudflareSaasService::class)->updateCustomHostname('hostname-flex', null, null);

        $this->assertTrue($result['success']);
        $this->assertTrue($result['skipped']);
        Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'PATCH');
    }

    #[Test]
    public function a_custom_origin_cloudflare_keeps_is_reported_rather_than_assumed_cleared(): void
    {
        $this->cloudflareSettings();
        $endpoint = 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames/hostname-flex';

        Http::fake([
            $endpoint => Http::response(['success' => true, 'result' => [
                'id' => 'hostname-flex',
                'hostname' => 'flex.db.example.test',
                'custom_origin_server' => 'origin-uk-london-1.db.example.test',
            ]]),
        ]);

        $result = app(CloudflareSaasService::class)->updateCustomHostname('hostname-flex', 'flex', null);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Cloudflare kept the origin server origin-uk-london-1.db.example.test on flex.db.example.test', $result['message']);
        $this->assertStringContainsString('set Origin server to Default', $result['message']);
        Http::assertSentCount(3); // the read, then the two attempts
    }

    #[Test]
    public function the_zone_fallback_origin_is_read_from_cloudflare(): void
    {
        $this->cloudflareSettings();
        $url = 'https://api.cloudflare.com/client/v4/zones/db-zone/custom_hostnames/fallback_origin';

        Http::fakeSequence($url)
            ->push(['success' => true, 'result' => ['origin' => 'App.db.example.test.', 'status' => 'active', 'errors' => []]])
            ->push(['success' => false, 'errors' => [['code' => 1407, 'message' => 'Fallback origin not found']]], 404)
            ->push(['success' => true, 'result' => ['origin' => 'app.db.example.test', 'status' => 'pending_deployment', 'errors' => ['Origin DNS record is not proxied.']]])
            ->push(['success' => false, 'errors' => [['message' => 'Authentication error']]], 403);

        $service = app(CloudflareSaasService::class);

        $this->assertSame(
            ['success' => true, 'origin' => 'app.db.example.test', 'status' => 'active', 'errors' => []],
            $service->zoneFallbackOrigin()
        );
        $this->assertSame(
            ['success' => true, 'origin' => '', 'status' => '', 'errors' => []],
            $service->zoneFallbackOrigin(),
            'A zone without a fallback origin answers 404: that is "none set", not an error.'
        );

        $pending = $service->zoneFallbackOrigin();
        $this->assertTrue($pending['success']);
        $this->assertSame('pending_deployment', $pending['status']);
        $this->assertSame(['Origin DNS record is not proxied.'], $pending['errors']);

        $broken = $service->zoneFallbackOrigin();
        $this->assertFalse($broken['success']);
        $this->assertSame('Authentication error', $broken['message']);
    }

    private function cloudflareSettings(): void
    {
        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'db.example.test');
    }
}
