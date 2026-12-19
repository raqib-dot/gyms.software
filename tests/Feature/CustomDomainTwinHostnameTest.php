<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Services\CloudflareSaasService;
use App\Services\CustomDomainHostnames;
use App\Services\TenantProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Cloudflare only serves the exact custom hostnames it knows. On 2026-12-18
 * www.flexfitnessgym.uk and www.premiumfitness.one answered error 1014 because
 * only the bare domain had one. A gym's domain is now always registered with
 * and without www, and both go when the gym stops using it.
 */
class CustomDomainTwinHostnameTest extends TestCase
{
    use RefreshDatabase;

    private const ZONE = 'https://api.cloudflare.com/client/v4/zones/db-zone';

    /** @var array<string, array{id: string, hostname: string, custom_origin_server: string}> keyed by id */
    private array $hostnames = [];

    /** @var array<string, array<string, mixed>> keyed by id */
    private array $records = [];

    /** How many of the next lookups by name fail. */
    private int $failedLookups = 0;

    /** @var list<string> names Cloudflare refuses to create */
    private array $refused = [];

    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);
        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'db-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'db-zone');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');
        Setting::set('cluster.cloudflare.fallback_origin', 'app.gyms.software');

        Http::fake(fn (HttpRequest $request) => $this->cloudflare($request));
    }

    #[Test]
    public function saving_a_bare_domain_registers_www_as_well(): void
    {
        $gym = $this->gym(null);

        $this->saveDomain($gym, 'ironworksgym.uk')->assertJsonPath('warnings', []);

        $this->assertRegistered(['ironworksgym.uk', 'www.ironworksgym.uk']);
        $this->assertSame($this->idOf('ironworksgym.uk'), $gym->fresh()->custom_domain_hostname_id);
    }

    #[Test]
    public function saving_a_www_domain_registers_the_bare_domain_as_well(): void
    {
        $gym = $this->gym(null);

        $this->saveDomain($gym, 'www.ironworksgym.uk')->assertJsonPath('warnings', []);

        $this->assertRegistered(['ironworksgym.uk', 'www.ironworksgym.uk']);
        $this->assertSame($this->idOf('www.ironworksgym.uk'), $gym->fresh()->custom_domain_hostname_id);
    }

    #[Test]
    public function saving_again_adds_nothing_twice(): void
    {
        $gym = $this->gym(null);

        $this->saveDomain($gym, 'ironworksgym.uk');
        $before = $this->hostnames;
        $this->saveDomain($gym, 'ironworksgym.uk')->assertJsonPath('warnings', []);

        $this->assertSame($before, $this->hostnames);
    }

    #[Test]
    public function a_new_domain_replaces_both_addresses_of_the_old_one(): void
    {
        $gym = $this->gym(null);
        $this->saveDomain($gym, 'old-gym.uk');

        $this->saveDomain($gym, 'new-gym.uk')->assertJsonPath('warnings', []);

        $this->assertRegistered(['new-gym.uk', 'www.new-gym.uk']);
        $this->assertSame($this->idOf('new-gym.uk'), $gym->fresh()->custom_domain_hostname_id);
    }

    #[Test]
    public function swapping_to_the_www_address_keeps_both_hostnames(): void
    {
        $gym = $this->gym(null);
        $this->saveDomain($gym, 'ironworksgym.uk');
        $bareId = $this->idOf('ironworksgym.uk');
        $wwwId = $this->idOf('www.ironworksgym.uk');

        $this->saveDomain($gym, 'www.ironworksgym.uk')->assertJsonPath('warnings', []);

        // The same two hostnames: a new one would have to be validated again.
        $this->assertRegistered(['ironworksgym.uk', 'www.ironworksgym.uk']);
        $this->assertSame($bareId, $this->idOf('ironworksgym.uk'));
        $this->assertSame($wwwId, $this->idOf('www.ironworksgym.uk'));
        $this->assertSame($wwwId, $gym->fresh()->custom_domain_hostname_id);
    }

    #[Test]
    public function removing_the_domain_removes_both_addresses(): void
    {
        $gym = $this->gym(null);
        $this->saveDomain($gym, 'ironworksgym.uk');

        $this->saveDomain($gym, '')->assertJsonPath('warnings', []);

        $this->assertRegistered([]);
        $this->assertNull($gym->fresh()->custom_domain_hostname_id);
    }

    #[Test]
    public function deleting_the_gym_removes_both_addresses(): void
    {
        $gym = $this->gym(null);
        $this->saveDomain($gym, 'ironworksgym.uk');

        $gym->fresh()->delete();

        $this->assertSame([], $this->names());
    }

    #[Test]
    public function an_address_another_gym_saved_is_left_to_that_gym(): void
    {
        $this->addHostname('www.ironworksgym.uk', 'other-gym-origin.gyms.software');
        $other = $this->gym('www.ironworksgym.uk', 'other');
        $other->forceFill(['custom_domain_hostname_id' => $this->idOf('www.ironworksgym.uk')])->saveQuietly();
        $gym = $this->gym(null);

        $this->saveDomain($gym, 'ironworksgym.uk')->assertJsonPath('warnings', []);
        $this->assertSame('other-gym-origin.gyms.software', $this->originOf('www.ironworksgym.uk'));

        $this->saveDomain($gym, '')->assertJsonPath('warnings', []);
        $this->assertRegistered(['www.ironworksgym.uk']);
    }

    #[Test]
    public function a_refused_www_address_is_a_warning_and_the_domain_still_works(): void
    {
        $this->refused = ['www.ironworksgym.uk'];
        $gym = $this->gym(null);

        $response = $this->saveDomain($gym, 'ironworksgym.uk');

        $this->assertStringContainsString('www.ironworksgym.uk is not', implode(' ', $response->json('warnings')));
        $this->assertStringContainsString('Hostname refused', implode(' ', $response->json('warnings')));
        $this->assertRegistered(['ironworksgym.uk']);
        $this->assertSame($this->idOf('ironworksgym.uk'), $gym->fresh()->custom_domain_hostname_id);
    }

    /**
     * An address somebody added in Cloudflare by hand is taken over, and goes
     * to the server the gym is on.
     */
    #[Test]
    public function an_existing_www_hostname_is_kept_and_put_on_the_gyms_origin(): void
    {
        $this->addHostname('ironworksgym.uk', 'old-node.gyms.software');
        $this->addHostname('www.ironworksgym.uk', 'old-node.gyms.software');
        $wwwId = $this->idOf('www.ironworksgym.uk');
        $gym = $this->gym('ironworksgym.uk');
        $gym->forceFill(['custom_domain_hostname_id' => $this->idOf('ironworksgym.uk')])->saveQuietly();

        $this->assertSame(['success' => true], app(TenantProvisioningService::class)->syncCloudflareRouting($gym->fresh()));
        $this->assertSame('', $this->originOf('ironworksgym.uk'));
        $this->assertSame('', $this->originOf('www.ironworksgym.uk'));

        $node = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'partner',
            'url' => 'https://node.partner-host.example',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('partner-token'),
            'api_token_encrypted' => encrypt('partner-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);
        $gym->forceFill(['server_node_id' => $node->id])->saveQuietly();

        $this->assertSame(['success' => true], app(TenantProvisioningService::class)->syncCloudflareRouting($gym->fresh()));
        $this->assertSame('node.partner-host.example', $this->originOf('ironworksgym.uk'));
        $this->assertSame('node.partner-host.example', $this->originOf('www.ironworksgym.uk'));
        $this->assertSame($wwwId, $this->idOf('www.ironworksgym.uk'));
    }

    /**
     * When the lookup fails, adding the address again says it already exists.
     * That alone does not put it on the gym's server.
     */
    #[Test]
    public function an_existing_www_hostname_the_lookup_missed_still_changes_origin(): void
    {
        $this->addHostname('www.ironworksgym.uk', 'old-node.gyms.software');
        $this->failedLookups = 1;

        $result = app(CloudflareSaasService::class)->ensureCustomHostnameForDomain('www.ironworksgym.uk');

        $this->assertTrue($result['success']);
        $this->assertSame('', $this->originOf('www.ironworksgym.uk'));
    }

    #[Test]
    public function the_platforms_own_domains_never_get_a_second_address(): void
    {
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');
        config()->set('cluster.legacy_base_domains', ['gym.software']);
        $hostnames = app(CustomDomainHostnames::class);

        $this->assertSame('www.ironworksgym.uk', $hostnames->twinOf('IronworksGym.uk.'));
        $this->assertSame('ironworksgym.uk', $hostnames->twinOf('www.ironworksgym.uk'));
        foreach (['www.gyms.software', 'gyms.software', 'flex.gyms.software', 'www.gym.software', 'www.uk', ''] as $domain) {
            $this->assertNull($hostnames->twinOf($domain), $domain);
        }
    }

    private function gym(?string $customDomain, string $subdomain = 'ironworks'): Gym
    {
        return Gym::factory()->create([
            'subdomain' => $subdomain,
            'custom_domain' => $customDomain,
            'server_node_id' => null,
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'subscription_status' => 'active',
        ]);
    }

    private function saveDomain(Gym $gym, string $domain): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs(User::factory()->softwareAdmin()->create())
            ->putJson(route('admin.gyms.update', $gym), [
                'name' => $gym->name,
                'subdomain' => $gym->subdomain,
                'custom_domain' => $domain,
                'timezone' => 'Europe/London',
                'currency' => 'GBP',
                'subscription_status' => 'active',
                'is_active' => 1,
            ])
            ->assertOk();
    }

    /** The custom domains Cloudflare has, leaving out the platform's own names. */
    private function assertRegistered(array $expected): void
    {
        $names = array_values(array_filter($this->names(), fn (string $name): bool => ! str_ends_with($name, '.gyms.software')));
        sort($names);
        sort($expected);

        $this->assertSame($expected, $names);
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_column(array_values($this->hostnames), 'hostname');
    }

    private function idOf(string $name): ?string
    {
        return array_column($this->hostnames, 'id', 'hostname')[$name] ?? null;
    }

    private function originOf(string $name): ?string
    {
        return array_column($this->hostnames, 'custom_origin_server', 'hostname')[$name] ?? null;
    }

    private function addHostname(string $name, string $origin = ''): array
    {
        $id = 'cfh-'.$this->nextId++;

        return $this->hostnames[$id] = ['id' => $id, 'hostname' => $name, 'custom_origin_server' => $origin];
    }

    /**
     * Enough of Cloudflare's API to keep its own list. As in the real one, an
     * update does not rename a hostname and a name can only be added once.
     */
    private function cloudflare(HttpRequest $request)
    {
        $url = strtok($request->url(), '?');
        $data = $request->data();
        $ok = static fn (mixed $result) => Http::response(['success' => true, 'result' => $result]);
        $fail = static fn (int $status, string $message) => Http::response(['success' => false, 'errors' => [['message' => $message]]], $status);

        if ($url === self::ZONE.'/dns_records') {
            if ($request->method() === 'GET') {
                return $ok(array_values(array_filter($this->records, fn (array $record): bool => $record['name'] === $data['name'])));
            }
            $id = 'rec-'.$this->nextId++;

            return $ok($this->records[$id] = ['id' => $id] + $data);
        }

        if (str_starts_with($url, self::ZONE.'/dns_records/')) {
            $id = Str::afterLast($url, '/');
            if ($request->method() === 'DELETE') {
                unset($this->records[$id]);

                return $ok(['id' => $id]);
            }

            return $ok($this->records[$id] = ['id' => $id] + $data);
        }

        if ($url === self::ZONE.'/custom_hostnames') {
            if ($request->method() === 'GET') {
                if ($this->failedLookups > 0) {
                    $this->failedLookups--;

                    return $fail(503, 'Service unavailable');
                }

                return $ok(array_values(array_filter(
                    $this->hostnames,
                    fn (array $hostname): bool => str_contains($hostname['hostname'], (string) ($data['hostname'] ?? ''))
                )));
            }
            if (in_array($data['hostname'], $this->refused, true)) {
                return $fail(400, 'Hostname refused');
            }
            if ($this->idOf($data['hostname']) !== null) {
                return $fail(409, 'Duplicate custom hostname found.');
            }

            return $ok($this->addHostname($data['hostname'], (string) ($data['custom_origin_server'] ?? '')));
        }

        if (str_starts_with($url, self::ZONE.'/custom_hostnames/')) {
            $id = Str::afterLast($url, '/');
            if (! isset($this->hostnames[$id])) {
                return $fail(404, 'The custom hostname was not found.');
            }
            if ($request->method() === 'DELETE') {
                unset($this->hostnames[$id]);

                return $ok(['id' => $id]);
            }
            if ($request->method() === 'PATCH' && array_key_exists('custom_origin_server', $data)) {
                $this->hostnames[$id]['custom_origin_server'] = (string) $data['custom_origin_server'];
            }

            return $ok($this->hostnames[$id]);
        }

        return null;
    }
}
