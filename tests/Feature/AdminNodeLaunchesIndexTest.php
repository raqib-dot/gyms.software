<?php

namespace Tests\Feature;

use App\Jobs\LaunchServerNodeJob;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Models\User;
use App\Services\NodeLaunchesPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminNodeLaunchesIndexTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsAdmin(): User
    {
        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        return $admin;
    }

    private function makeNode(array $overrides = []): ServerNode
    {
        return ServerNode::query()->create(array_merge([
            'uuid' => (string) Str::uuid(),
            'name' => 'Flex Fitness Manchester',
            'url' => 'https://man-flexfitness.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => 'hash',
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ], $overrides));
    }

    private function makeLaunch(array $overrides = []): ServerNodeLaunch
    {
        return ServerNodeLaunch::query()->create(array_merge([
            'status' => ServerNodeLaunch::STATUS_SUCCEEDED,
            'progress_percent' => 100,
            'request_payload' => [
                'name' => 'Flex Fitness Manchester',
                'region' => 'eu-west',
                'node_subdomain' => 'man-flexfitness',
                'vultr_region' => 'lhr',
                'vultr_plan' => 'vc2-1c-1gb',
            ],
            'started_at' => now()->subMinutes(20),
            'finished_at' => now()->subMinutes(8),
        ], $overrides));
    }

    public function test_index_renders_react_root_and_payload(): void
    {
        $this->actingAsAdmin();
        $node = $this->makeNode();
        $this->makeLaunch(['server_node_id' => $node->id]);

        $response = $this->get(route('admin.servers.launches.index'));

        $response->assertOk();
        $response->assertSee('id="admin-node-launches-root"', false);
        $response->assertSee('id="admin-node-launches-props"', false);
        $response->assertSeeText('Node Launches');
        $response->assertViewHas('nodeLaunchesPayload', function (array $payload) use ($node): bool {
            $row = $payload['launches'][0] ?? null;

            return $payload['tableMissing'] === false
                && $payload['stats']['total'] === 1
                && $payload['stats']['completed'] === 1
                && $row !== null
                && $row['node']['name'] === 'Flex Fitness Manchester'
                && $row['server']['id'] === $node->id
                && $row['server']['host'] === 'man-flexfitness.gyms.software'
                && $row['durationSeconds'] === 720
                && $row['statusLabel'] === 'Completed'
                && $payload['urls']['data'] === route('admin.servers.launches.data')
                && $payload['urls']['export'] === route('admin.servers.launches.export')
                && $payload['pagination']['total'] === 1;
        });
    }

    public function test_index_shows_up_in_admin_sidebar(): void
    {
        $this->actingAsAdmin();

        $response = $this->get(route('admin.servers.launches.index'));

        $response->assertOk();
        $response->assertSee('Node Launches', false);
        $response->assertSee(route('admin.servers.launches.index'), false);
    }

    public function test_guests_and_non_admins_cannot_view(): void
    {
        $this->get(route('admin.servers.launches.index'))->assertRedirect();

        $user = User::factory()->create();
        $this->actingAs($user);
        $this->get(route('admin.servers.launches.data'))->assertForbidden();
    }

    public function test_data_endpoint_counts_stats_and_filters_by_status(): void
    {
        $this->actingAsAdmin();

        $this->makeLaunch();
        $this->makeLaunch(['status' => ServerNodeLaunch::STATUS_FAILED, 'progress_percent' => 18, 'finished_at' => null, 'failed_at' => now()->subMinutes(2), 'error_message' => 'Vultr rejected the plan.']);
        $this->makeLaunch(['status' => ServerNodeLaunch::STATUS_RUNNING, 'progress_percent' => 55, 'current_step' => 'create_vultr_instance', 'finished_at' => null]);
        $this->makeLaunch(['status' => ServerNodeLaunch::STATUS_PENDING, 'progress_percent' => 0, 'started_at' => null, 'finished_at' => null]);

        $all = $this->getJson(route('admin.servers.launches.data'))->assertOk()->json();
        $this->assertSame(['total' => 4, 'running' => 2, 'completed' => 1, 'failed' => 1, 'queued' => 1], $all['stats']);
        $this->assertCount(4, $all['launches']);

        $failed = $this->getJson(route('admin.servers.launches.data', ['status' => 'failed']))->assertOk()->json();
        $this->assertCount(1, $failed['launches']);
        $this->assertSame('failed', $failed['launches'][0]['status']);
        $this->assertSame('Vultr rejected the plan.', $failed['launches'][0]['errorMessage']);
        $this->assertTrue($failed['launches'][0]['canRetry']);
        $this->assertSame('failed', $failed['filters']['status']);

        $running = $this->getJson(route('admin.servers.launches.data', ['status' => 'running']))->assertOk()->json();
        $this->assertSame('Create Vultr instance', $running['launches'][0]['currentStepLabel']);
        $this->assertTrue($running['launches'][0]['isInFlight']);

        // Unknown status values are ignored rather than erroring.
        $bogus = $this->getJson(route('admin.servers.launches.data', ['status' => 'exploded']))->assertOk()->json();
        $this->assertNull($bogus['filters']['status']);
        $this->assertCount(4, $bogus['launches']);
    }

    public function test_data_endpoint_searches_and_filters_by_server_and_source(): void
    {
        $this->actingAsAdmin();

        $nodeA = $this->makeNode(['name' => 'Alpha Node', 'url' => 'https://alpha.gyms.software']);
        $nodeB = $this->makeNode(['name' => 'Beta Node', 'url' => 'https://beta.gyms.software']);
        $gym = Gym::factory()->create(['name' => 'Iron Paradise Gym']);

        $alpha = $this->makeLaunch(['server_node_id' => $nodeA->id, 'request_payload' => ['name' => 'Alpha Node', 'node_subdomain' => 'alpha']]);
        $beta = $this->makeLaunch(['server_node_id' => $nodeB->id, 'gym_id' => $gym->id, 'request_payload' => ['name' => 'Beta Node', 'node_subdomain' => 'beta', 'source' => 'gym_auto_launch']]);
        $orphan = $this->makeLaunch(['status' => ServerNodeLaunch::STATUS_FAILED, 'request_payload' => ['name' => 'Gamma Node', 'node_subdomain' => 'gamma']]);

        $byServer = $this->getJson(route('admin.servers.launches.data', ['server' => $nodeA->id]))->assertOk()->json();
        $this->assertSame([$alpha->id], array_column($byServer['launches'], 'id'));

        $noServer = $this->getJson(route('admin.servers.launches.data', ['server' => 'none']))->assertOk()->json();
        $this->assertSame([$orphan->id], array_column($noServer['launches'], 'id'));

        $auto = $this->getJson(route('admin.servers.launches.data', ['source' => 'auto']))->assertOk()->json();
        $this->assertSame([$beta->id], array_column($auto['launches'], 'id'));
        $this->assertSame('auto', $auto['launches'][0]['source']);
        $this->assertSame('Iron Paradise Gym', $auto['launches'][0]['gym']['name']);

        $manual = $this->getJson(route('admin.servers.launches.data', ['source' => 'manual']))->assertOk()->json();
        $this->assertEqualsCanonicalizing([$alpha->id, $orphan->id], array_column($manual['launches'], 'id'));

        $byName = $this->getJson(route('admin.servers.launches.data', ['q' => 'gamma']))->assertOk()->json();
        $this->assertSame([$orphan->id], array_column($byName['launches'], 'id'));

        $byId = $this->getJson(route('admin.servers.launches.data', ['q' => '#'.$beta->id]))->assertOk()->json();
        $this->assertContains($beta->id, array_column($byId['launches'], 'id'));

        $byUuid = $this->getJson(route('admin.servers.launches.data', ['q' => substr($alpha->uuid, 0, 8)]))->assertOk()->json();
        $this->assertSame([$alpha->id], array_column($byUuid['launches'], 'id'));

        $byGym = $this->getJson(route('admin.servers.launches.data', ['q' => 'Iron Paradise']))->assertOk()->json();
        $this->assertSame([$beta->id], array_column($byGym['launches'], 'id'));

        $servers = collect($byServer['options']['servers']);
        $this->assertSame(['Alpha Node', 'Beta Node', 'No node yet'], $servers->pluck('label')->all());
        $this->assertSame(1, $servers->firstWhere('value', 'none')['count']);
    }

    public function test_data_endpoint_paginates_and_sorts(): void
    {
        $this->actingAsAdmin();

        foreach (range(1, 12) as $index) {
            $this->makeLaunch([
                'progress_percent' => $index,
                'started_at' => now()->subHours($index),
                'finished_at' => now()->subHours($index)->addMinutes($index),
            ]);
        }

        $page1 = $this->getJson(route('admin.servers.launches.data'))->assertOk()->json();
        $this->assertSame(10, $page1['pagination']['perPage']);
        $this->assertSame(12, $page1['pagination']['total']);
        $this->assertSame(2, $page1['pagination']['lastPage']);
        $this->assertCount(10, $page1['launches']);
        // Newest started first by default.
        $this->assertSame(1, $page1['launches'][0]['progressPercent']);

        $page2 = $this->getJson(route('admin.servers.launches.data', ['page' => 2]))->assertOk()->json();
        $this->assertCount(2, $page2['launches']);
        $this->assertSame(11, $page2['pagination']['from']);

        $perPage = $this->getJson(route('admin.servers.launches.data', ['per_page' => 25]))->assertOk()->json();
        $this->assertCount(12, $perPage['launches']);
        $this->assertSame(25, $perPage['filters']['perPage']);

        $badPerPage = $this->getJson(route('admin.servers.launches.data', ['per_page' => 7]))->assertOk()->json();
        $this->assertSame(10, $badPerPage['filters']['perPage']);

        $byDuration = $this->getJson(route('admin.servers.launches.data', ['sort' => 'duration', 'dir' => 'desc']))->assertOk()->json();
        $this->assertSame(12 * 60, $byDuration['launches'][0]['durationSeconds']);

        $byProgressAsc = $this->getJson(route('admin.servers.launches.data', ['sort' => 'progress', 'dir' => 'asc']))->assertOk()->json();
        $this->assertSame(1, $byProgressAsc['launches'][0]['progressPercent']);

        $byIdAsc = $this->getJson(route('admin.servers.launches.data', ['sort' => 'id', 'dir' => 'asc']))->assertOk()->json();
        $ids = array_column($byIdAsc['launches'], 'id');
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids);
    }

    public function test_data_endpoint_filters_by_date_range(): void
    {
        $this->actingAsAdmin();

        $recent = $this->makeLaunch();
        $old = $this->makeLaunch();
        ServerNodeLaunch::query()->whereKey($old->id)->update(['created_at' => now()->subDays(45)]);

        $last30 = $this->getJson(route('admin.servers.launches.data', ['range' => '30d']))->assertOk()->json();
        $this->assertSame([$recent->id], array_column($last30['launches'], 'id'));

        $custom = $this->getJson(route('admin.servers.launches.data', [
            'range' => 'custom',
            'from' => now()->subDays(60)->toDateString(),
            'to' => now()->subDays(40)->toDateString(),
        ]))->assertOk()->json();
        $this->assertSame([$old->id], array_column($custom['launches'], 'id'));
        $this->assertSame('custom', $custom['filters']['range']);

        // from/to are ignored unless the range is custom; bad dates never 500.
        $ignored = $this->getJson(route('admin.servers.launches.data', ['range' => 'all', 'from' => 'not-a-date', 'to' => '2026-13-45']))->assertOk()->json();
        $this->assertCount(2, $ignored['launches']);
        $this->assertNull($ignored['filters']['from']);
    }

    public function test_export_streams_csv_for_current_filters(): void
    {
        $this->actingAsAdmin();

        $this->makeLaunch(['request_payload' => ['name' => 'Exported Node', 'node_subdomain' => 'exported']]);
        $this->makeLaunch(['status' => ServerNodeLaunch::STATUS_FAILED, 'finished_at' => null, 'request_payload' => ['name' => 'Broken Node', 'node_subdomain' => 'broken']]);

        $response = $this->get(route('admin.servers.launches.export', ['status' => 'succeeded']));

        $response->assertOk();
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('attachment; filename=node-launches-', (string) $response->headers->get('content-disposition'));

        $csv = $response->streamedContent();
        $this->assertStringContainsString('"Launch ID",UUID,Status', $csv);
        $this->assertStringContainsString('Exported Node', $csv);
        $this->assertStringNotContainsString('Broken Node', $csv);
    }

    public function test_retry_returns_json_for_ajax_requests(): void
    {
        Queue::fake();
        $this->actingAsAdmin();

        $pending = $this->makeLaunch(['status' => ServerNodeLaunch::STATUS_PENDING, 'started_at' => null, 'finished_at' => null]);
        $this->postJson(route('admin.servers.launches.retry', $pending))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Only failed launches can be retried.');
        Queue::assertNothingPushed();

        $failed = $this->makeLaunch(['status' => ServerNodeLaunch::STATUS_FAILED, 'finished_at' => null, 'failed_at' => now(), 'error_message' => 'boom']);
        $response = $this->postJson(route('admin.servers.launches.retry', $failed));

        $response->assertOk()
            ->assertJsonPath('message', 'Launch retry queued.')
            ->assertJsonPath('launch.status', 'pending')
            ->assertJsonPath('launch.progressPercent', 0)
            ->assertJsonPath('launch.canRetry', false);

        Queue::assertPushed(LaunchServerNodeJob::class, fn (LaunchServerNodeJob $job): bool => $job->launchId === (int) $failed->id);
    }

    public function test_cleanup_returns_json_for_ajax_requests(): void
    {
        $this->actingAsAdmin();

        $node = $this->makeNode(['name' => 'Stale Launch Node', 'url' => 'https://stale-node.test', 'status' => 'maintenance', 'health_status' => 'degraded']);
        $launch = $this->makeLaunch(['status' => ServerNodeLaunch::STATUS_FAILED, 'server_node_id' => $node->id, 'finished_at' => null, 'request_payload' => []]);

        $response = $this->postJson(route('admin.servers.launches.cleanup', $launch));

        $response->assertOk()
            ->assertJsonPath('launch.id', $launch->id)
            ->assertJsonPath('launch.server', null);
        $this->assertStringContainsString('Cleanup completed', $response->json('message'));
        $this->assertDatabaseMissing('server_nodes', ['id' => $node->id]);
    }

    public function test_payload_service_handles_missing_request_payload_and_step_labels(): void
    {
        $launch = $this->makeLaunch([
            'request_payload' => null,
            'status' => ServerNodeLaunch::STATUS_RUNNING,
            'current_step' => 'some_new_step',
            'finished_at' => null,
        ]);

        $row = app(NodeLaunchesPayload::class)->presentLaunch($launch->fresh(['serverNode', 'gym', 'requestedBy']));

        $this->assertSame('Launch #'.$launch->id, $row['node']['name']);
        $this->assertSame('Some new step', $row['currentStepLabel']);
        $this->assertNull($row['server']);
        $this->assertSame('manual', $row['source']);
        $this->assertGreaterThanOrEqual(20 * 60 - 5, $row['durationSeconds']);
    }
}
