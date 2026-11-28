<?php

namespace Tests\Feature;

use App\Jobs\LaunchServerNodeJob;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Models\Setting;
use App\Models\TenantMigration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Launch cleanup deletes real servers and databases, so it has to refuse
 * before it touches anything when the node is in use.
 */
class ServerNodeLaunchCleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::set('cluster.launch.vultr.accounts', json_encode([[
            'id' => 'uk-main',
            'label' => 'UK Main',
            'token' => 'vultr-token',
        ]]), 'encrypted');
        Setting::set('cluster.launch.nodepanel.base_url', 'https://panel.example.test');
        Setting::set('cluster.launch.nodepanel.api_token', 'panel-token', 'encrypted');

        $this->actingAs(User::factory()->softwareAdmin()->create());
    }

    private function makeNode(array $overrides = []): ServerNode
    {
        return ServerNode::query()->create(array_merge([
            'uuid' => (string) Str::uuid(),
            'name' => 'UK London 2',
            'url' => 'https://uk-lon-2.example.test',
            'api_token_hash' => 'hash',
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ], $overrides));
    }

    private function makeLaunch(ServerNode $node, array $overrides = []): ServerNodeLaunch
    {
        return ServerNodeLaunch::query()->create(array_merge([
            'status' => ServerNodeLaunch::STATUS_FAILED,
            'server_node_id' => $node->id,
            'request_payload' => ['name' => 'UK London 2', 'node_subdomain' => 'uk-lon-2'],
            'vultr_account_id' => 'uk-main',
            'vultr_instance_id' => 'inst-1',
            'vultr_instance_ip' => '203.0.113.10',
            'nodepanel_server_id' => 'srv_1',
            'nodepanel_site_id' => 'site_1',
        ], $overrides));
    }

    private function assertNothingWasRemoved(ServerNode $node, ServerNodeLaunch $launch): void
    {
        Http::assertNothingSent();

        $this->assertDatabaseHas('server_nodes', ['id' => $node->id]);
        $launch->refresh();
        $this->assertSame((int) $node->id, (int) $launch->server_node_id);
        $this->assertSame('inst-1', $launch->vultr_instance_id);
        $this->assertSame('site_1', $launch->nodepanel_site_id);
        $this->assertSame('srv_1', $launch->nodepanel_server_id);
    }

    public function test_cleanup_removes_nothing_when_the_node_has_gyms(): void
    {
        Http::fake();

        // Launch failed at the last step, the node was repaired by hand and gyms moved onto it.
        $node = $this->makeNode();
        Gym::factory()->create(['server_node_id' => $node->id]);
        $launch = $this->makeLaunch($node);

        $response = $this->postJson(route('admin.servers.launches.cleanup', $launch));

        $response->assertStatus(422);
        $this->assertStringContainsString('has gyms on it', (string) $response->json('message'));
        $this->assertNothingWasRemoved($node, $launch);
    }

    public function test_cleanup_removes_nothing_while_a_gym_is_being_moved_to_the_node(): void
    {
        Http::fake();

        $node = $this->makeNode();
        $gym = Gym::factory()->create();
        TenantMigration::query()->create([
            'gym_id' => $gym->id,
            'to_node_id' => $node->id,
            'status' => 'importing',
        ]);
        $launch = $this->makeLaunch($node);

        $response = $this->post(route('admin.servers.launches.cleanup', $launch));

        $response->assertRedirect(route('admin.servers.launches.show', $launch));
        $response->assertSessionHas('error');
        $this->assertNothingWasRemoved($node, $launch);
    }

    public function test_cleanup_refuses_a_finished_launch_whose_node_is_live(): void
    {
        Http::fake();

        // A stale list page still offers "Run cleanup" after the launch has succeeded.
        $node = $this->makeNode();
        $launch = $this->makeLaunch($node, ['status' => ServerNodeLaunch::STATUS_SUCCEEDED]);

        $response = $this->postJson(route('admin.servers.launches.cleanup', $launch));

        $response->assertStatus(422);
        $this->assertStringContainsString('Delete node', (string) $response->json('message'));
        $this->assertNothingWasRemoved($node, $launch);
    }

    public function test_deleting_a_node_removes_nothing_while_a_gym_is_being_moved_to_it(): void
    {
        Http::fake();

        $node = $this->makeNode();
        $gym = Gym::factory()->create();
        TenantMigration::query()->create([
            'gym_id' => $gym->id,
            'to_node_id' => $node->id,
            'status' => 'exporting',
        ]);
        $launch = $this->makeLaunch($node, ['status' => ServerNodeLaunch::STATUS_SUCCEEDED]);

        $response = $this->delete(route('admin.servers.destroy', $node));

        $response->assertSessionHas('error');
        $this->assertNothingWasRemoved($node, $launch);
    }

    public function test_cleanup_removes_nothing_when_the_vultr_account_is_no_longer_in_settings(): void
    {
        Http::fake();

        // The account was renamed in Launch automation after this node was launched under "main".
        $node = $this->makeNode(['status' => 'maintenance', 'health_status' => 'degraded']);
        $launch = $this->makeLaunch($node, ['vultr_account_id' => 'main']);

        $response = $this->postJson(route('admin.servers.launches.cleanup', $launch));

        $response->assertStatus(422);
        $this->assertStringContainsString('Vultr account "main"', (string) $response->json('message'));
        $this->assertStringContainsString('inst-1', (string) $response->json('message'));
        $this->assertNothingWasRemoved($node, $launch);
    }

    public function test_deleting_a_node_keeps_it_when_its_vultr_account_is_no_longer_in_settings(): void
    {
        Http::fake();

        $node = $this->makeNode();
        $launch = $this->makeLaunch($node, [
            'status' => ServerNodeLaunch::STATUS_SUCCEEDED,
            'vultr_account_id' => 'main',
        ]);

        $response = $this->delete(route('admin.servers.destroy', $node));

        $response->assertSessionHas('error');
        $response->assertSessionMissing('success');
        $this->assertNothingWasRemoved($node, $launch);
    }

    /**
     * A launch that failed while installing the NodePanel agent.
     */
    private function makeLaunchFailedAtAgentInstall(ServerNode $node): ServerNodeLaunch
    {
        $completed = ['status' => 'completed', 'completed_at' => now()->toIso8601String()];

        return $this->makeLaunch($node, [
            'nodepanel_site_id' => null,
            'current_step' => 'install_nodepanel_agent',
            'state_payload' => [
                'steps' => [
                    'validate_settings' => $completed,
                    'create_server_node_record' => $completed,
                    'create_vultr_instance' => $completed,
                    'wait_for_vultr_instance' => $completed,
                    'create_nodepanel_server' => $completed,
                ],
                'runtime' => ['nodepanel_server_name' => 'UK London 2'],
                'resolved' => ['hostname' => 'uk-lon-2.example.test'],
            ],
        ]);
    }

    public function test_cleanup_clears_the_step_markers_so_a_retry_builds_the_node_again(): void
    {
        Http::fake([
            'api.vultr.com/*' => Http::response('', 204),
            'panel.example.test/*' => Http::response(['data' => ['confirmationToken' => 'tok', 'modes' => ['panel_remove']]], 200),
        ]);

        $node = $this->makeNode(['status' => 'maintenance', 'health_status' => 'degraded']);
        $launch = $this->makeLaunchFailedAtAgentInstall($node);
        $keyBefore = $this->idempotencyKey($launch, 'database');

        $this->postJson(route('admin.servers.launches.cleanup', $launch))->assertOk();

        $launch->refresh();
        $this->assertNull($launch->server_node_id);
        $this->assertNull($launch->vultr_instance_id);
        // Retry skips completed steps, so none may stay marked once their resources are gone.
        $this->assertFalse($launch->isStepCompleted('create_server_node_record'));
        $this->assertFalse($launch->isStepCompleted('create_vultr_instance'));
        $this->assertFalse($launch->isStepCompleted('create_nodepanel_server'));
        $this->assertNull(data_get($launch->state_payload, 'runtime'));
        $this->assertSame('uk-lon-2.example.test', data_get($launch->state_payload, 'resolved.hostname'));
        $this->assertNotEmpty(data_get($launch->state_payload, 'diagnostic.events'));

        // NodePanel rejects a remembered key when the request differs, as it will for the new server.
        $this->assertNotSame($keyBefore, $this->idempotencyKey($launch, 'database'));
    }

    public function test_cleanup_forgets_a_database_that_never_got_a_site(): void
    {
        Http::fake([
            'api.vultr.com/*' => Http::response('', 204),
            'panel.example.test/*' => Http::response(['data' => ['confirmationToken' => 'tok', 'modes' => ['panel_remove']]], 200),
        ]);

        // Failed while creating the site: the database exists, the site id was never stored.
        $node = $this->makeNode(['status' => 'maintenance', 'health_status' => 'degraded']);
        $launch = $this->makeLaunchFailedAtAgentInstall($node);
        $launch->forceFill([
            'nodepanel_database_id' => 'db_1',
            'current_step' => 'create_nodepanel_site',
        ])->save();

        $this->postJson(route('admin.servers.launches.cleanup', $launch))->assertOk();

        $launch->refresh();
        $this->assertNull($launch->nodepanel_server_id);
        // The database went with its server. A kept id makes the retry add a user to it on the new server.
        $this->assertNull($launch->nodepanel_database_id);
    }

    public function test_cleanup_that_leaves_the_server_running_keeps_the_step_markers(): void
    {
        Http::fake([
            'api.vultr.com/*' => Http::response(['error' => 'Server error'], 500),
            'panel.example.test/*' => Http::response(['data' => ['confirmationToken' => 'tok', 'modes' => ['panel_remove']]], 200),
        ]);

        $node = $this->makeNode(['status' => 'maintenance', 'health_status' => 'degraded']);
        $launch = $this->makeLaunchFailedAtAgentInstall($node);
        $keyBefore = $this->idempotencyKey($launch, 'database');

        $this->postJson(route('admin.servers.launches.cleanup', $launch))->assertOk();

        $launch->refresh();
        $this->assertSame('inst-1', $launch->vultr_instance_id);
        $this->assertTrue($launch->isStepCompleted('create_vultr_instance'));
        $this->assertSame($keyBefore, $this->idempotencyKey($launch, 'database'));
    }

    /**
     * A launch whose create request reached Vultr but whose answer was lost:
     * the server exists under the launch's tag and the launch holds no id.
     */
    private function makeLaunchFailedAtVultrCreate(ServerNode $node, array $overrides = []): ServerNodeLaunch
    {
        $completed = ['status' => 'completed', 'completed_at' => now()->toIso8601String()];

        return $this->makeLaunch($node, array_merge([
            'vultr_instance_id' => null,
            'vultr_instance_ip' => null,
            'nodepanel_server_id' => null,
            'nodepanel_site_id' => null,
            'current_step' => 'create_vultr_instance',
            'state_payload' => [
                'steps' => [
                    'validate_settings' => $completed,
                    'create_server_node_record' => $completed,
                ],
                'runtime' => ['vultr_create_requested' => true],
            ],
        ], $overrides));
    }

    /**
     * Vultr lists one server under the launch's tag and one that belongs to another launch.
     */
    private function fakeVultrListingFor(ServerNodeLaunch $launch): void
    {
        Http::fake(function ($request) use ($launch) {
            if ($request->method() === 'GET' && str_contains($request->url(), 'api.vultr.com/v2/instances')) {
                return Http::response(['instances' => [
                    ['id' => 'inst-unrecorded', 'tags' => ['gsl-' . $launch->uuid], 'date_created' => '2026-10-01T10:00:00+00:00'],
                    ['id' => 'inst-other-launch', 'tags' => ['gsl-' . Str::uuid()], 'date_created' => '2026-10-01T11:00:00+00:00'],
                ], 'meta' => ['links' => ['next' => '']]]);
            }

            return Http::response('', 204);
        });
    }

    public function test_cleanup_deletes_the_server_vultr_created_without_answering(): void
    {
        $node = $this->makeNode(['status' => 'maintenance', 'health_status' => 'degraded']);
        $launch = $this->makeLaunchFailedAtVultrCreate($node);
        $this->fakeVultrListingFor($launch);

        $this->postJson(route('admin.servers.launches.cleanup', $launch))->assertOk();

        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), 'api.vultr.com/v2/instances/inst-unrecorded'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'inst-other-launch'));

        $launch->refresh();
        $this->assertSame([], data_get($launch->state_payload, 'cleanup.errors'));
        // With the server gone the retry may create a new one.
        $this->assertNull(data_get($launch->state_payload, 'runtime'));
    }

    public function test_cleanup_keeps_the_create_marker_when_vultr_cannot_be_asked_for_the_server(): void
    {
        Http::fake(['api.vultr.com/*' => Http::response(['error' => 'Server error'], 500)]);

        $node = $this->makeNode(['status' => 'maintenance', 'health_status' => 'degraded']);
        $launch = $this->makeLaunchFailedAtVultrCreate($node);

        $this->postJson(route('admin.servers.launches.cleanup', $launch))->assertOk();

        $launch->refresh();
        $this->assertNotEmpty(data_get($launch->state_payload, 'cleanup.errors'));
        // The retry looks for the tagged server only while this marker is set.
        $this->assertTrue((bool) data_get($launch->state_payload, 'runtime.vultr_create_requested'));
        $this->assertSame('Cleanup completed with errors. See diagnostic log.', $launch->message);
    }

    public function test_cleanup_removes_nothing_when_a_server_may_exist_and_its_vultr_account_is_gone(): void
    {
        Http::fake();

        $node = $this->makeNode(['status' => 'maintenance', 'health_status' => 'degraded']);
        $launch = $this->makeLaunchFailedAtVultrCreate($node, ['vultr_account_id' => 'main']);

        $response = $this->postJson(route('admin.servers.launches.cleanup', $launch));

        $response->assertStatus(422);
        $this->assertStringContainsString('Vultr account "main"', (string) $response->json('message'));
        Http::assertNothingSent();
        $this->assertDatabaseHas('server_nodes', ['id' => $node->id]);
        $this->assertTrue((bool) data_get($launch->refresh()->state_payload, 'runtime.vultr_create_requested'));
    }

    public function test_deleting_a_node_deletes_the_server_vultr_created_without_answering(): void
    {
        $node = $this->makeNode(['status' => 'maintenance', 'health_status' => 'degraded']);
        $launch = $this->makeLaunchFailedAtVultrCreate($node);
        $this->fakeVultrListingFor($launch);

        $this->delete(route('admin.servers.destroy', $node))
            ->assertRedirect(route('admin.servers.index'));

        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), 'api.vultr.com/v2/instances/inst-unrecorded'));
        $this->assertDatabaseMissing('server_nodes', ['id' => $node->id]);
    }

    public function test_cleanup_also_deletes_a_second_server_under_the_launch_tag(): void
    {
        // The launch recorded inst-1; a lost answer left another server under the same tag.
        $node = $this->makeNode(['status' => 'maintenance', 'health_status' => 'degraded']);
        $launch = $this->makeLaunchFailedAtVultrCreate($node, ['vultr_instance_id' => 'inst-1']);
        $this->fakeVultrListingFor($launch);

        $this->postJson(route('admin.servers.launches.cleanup', $launch))->assertOk();

        foreach (['inst-1', 'inst-unrecorded'] as $instanceId) {
            Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
                && str_ends_with($request->url(), 'api.vultr.com/v2/instances/' . $instanceId));
        }
        $this->assertSame([], data_get($launch->refresh()->state_payload, 'cleanup.errors'));
    }

    private function idempotencyKey(ServerNodeLaunch $launch, string $action): string
    {
        $method = new \ReflectionMethod(LaunchServerNodeJob::class, 'idempotencyKey');
        $method->setAccessible(true);

        return (string) $method->invoke(new LaunchServerNodeJob((int) $launch->id), $launch, $action);
    }

    /**
     * Cloudflare holds an A record for the node and one for its origin host.
     *
     * @param  array<string, string>  $recordIps  record id => the address it points at
     */
    private function fakeVultrAndCloudflareDns(int $vultrStatus, array $recordIps): void
    {
        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'cf-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'zone-1');
        Setting::set('cluster.cloudflare.base_domain', 'example.test');

        Http::fake(function ($request) use ($vultrStatus, $recordIps) {
            $url = urldecode($request->url());
            if (str_contains($url, 'api.vultr.com')) {
                return Http::response($vultrStatus >= 400 ? ['error' => 'Server error'] : '', $vultrStatus);
            }
            if ($request->method() === 'DELETE') {
                return Http::response(['success' => true, 'result' => []]);
            }

            $isOrigin = str_contains($url, 'name=origin-uk-lon-2.example.test');
            $id = $isOrigin ? 'rec-origin' : 'rec-node';

            return Http::response(['success' => true, 'result' => [[
                'id' => $id,
                'type' => 'A',
                'name' => ($isOrigin ? 'origin-' : '') . 'uk-lon-2.example.test',
                'content' => $recordIps[$id],
            ]]]);
        });
    }

    private function makeLaunchWithDnsRecords(ServerNode $node): ServerNodeLaunch
    {
        return $this->makeLaunch($node, [
            'status' => ServerNodeLaunch::STATUS_SUCCEEDED,
            'nodepanel_server_id' => null,
            'nodepanel_site_id' => null,
            'state_payload' => ['runtime' => ['cloudflare' => ['dns' => [
                'node_hostname' => 'uk-lon-2.example.test',
                'origin_hostname' => 'origin-uk-lon-2.example.test',
                'origin_ip' => '203.0.113.10',
            ]]]],
        ]);
    }

    public function test_deleting_a_node_removes_its_dns_records_that_point_at_the_released_address(): void
    {
        // The origin record has since been pointed at another server, so it must stay.
        $this->fakeVultrAndCloudflareDns(204, ['rec-node' => '203.0.113.10', 'rec-origin' => '198.51.100.7']);

        $node = $this->makeNode();
        $this->makeLaunchWithDnsRecords($node);

        $this->delete(route('admin.servers.destroy', $node))
            ->assertRedirect(route('admin.servers.index'))
            ->assertSessionHas('success');

        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), 'zones/zone-1/dns_records/rec-node'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'dns_records/rec-origin'));
        $this->assertDatabaseMissing('server_nodes', ['id' => $node->id]);
    }

    public function test_dns_records_stay_while_the_vultr_server_could_not_be_deleted(): void
    {
        $this->fakeVultrAndCloudflareDns(500, ['rec-node' => '203.0.113.10', 'rec-origin' => '203.0.113.10']);

        $node = $this->makeNode();
        $this->makeLaunchWithDnsRecords($node);

        $this->delete(route('admin.servers.destroy', $node))->assertSessionHas('warning');

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'api.cloudflare.com'));
    }

    public function test_deleting_an_empty_node_still_cleans_up_its_finished_launch(): void
    {
        Http::fake([
            'api.vultr.com/*' => Http::response('', 204),
            '*' => Http::response(['data' => []], 200),
        ]);

        $node = $this->makeNode();
        $launch = $this->makeLaunch($node, [
            'status' => ServerNodeLaunch::STATUS_SUCCEEDED,
            'nodepanel_server_id' => null,
            'nodepanel_site_id' => null,
        ]);

        $this->delete(route('admin.servers.destroy', $node))
            ->assertRedirect(route('admin.servers.index'));

        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_contains($request->url(), 'api.vultr.com/v2/instances/inst-1'));
        $this->assertDatabaseMissing('server_nodes', ['id' => $node->id]);
        $this->assertNull($launch->refresh()->vultr_instance_id);
    }
}
