<?php

namespace Tests\Feature;

use App\Http\Controllers\Internal\ClusterController;
use App\Models\Gym;
use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Directory syncs no longer re-point a gym to the calling node, so a host
 * record that is already wrong stays wrong. cluster:audit-gym-hosting finds
 * those gyms by asking every node which gyms it holds. It changes nothing.
 */
class ClusterAuditGymHostingCommandTest extends TestCase
{
    use RefreshDatabase;

    private ServerNode $nodeA;

    private ServerNode $nodeB;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');

        $admin = $this->node('admin-01', true);
        $this->nodeA = $this->node('client-a', false);
        $this->nodeB = $this->node('client-b', false);

        config()->set('cluster.node_id', (string) $admin->uuid);
        config()->set('cluster.admin_node_uuid', (string) $admin->uuid);
    }

    #[Test]
    public function it_lists_gyms_whose_recorded_host_does_not_hold_their_data(): void
    {
        $correct = Gym::factory()->create(['server_node_id' => $this->nodeA->id]);
        // Recorded on A, but A does not have it and members check in on B.
        $wrongNode = Gym::factory()->create(['server_node_id' => $this->nodeA->id]);
        // Recorded on the admin, but members check in on B.
        $wrongAdmin = Gym::factory()->create(['server_node_id' => null]);
        // Hosted on B, with an idle copy left on A after a move.
        $leftover = Gym::factory()->create(['server_node_id' => $this->nodeB->id]);

        Cache::put(ClusterController::IGNORED_GYM_DIRECTORY_SYNC_CACHE_PREFIX.$wrongNode->uuid, [
            'count' => 14,
            'caller_node_id' => $this->nodeB->id,
            'caller_node_name' => 'client-b',
            'last_at' => now()->toIso8601String(),
        ]);

        Http::fake(function (Request $request) use ($correct, $wrongNode, $wrongAdmin, $leftover) {
            if (str_starts_with($request->url(), 'https://client-a.gyms.software/')) {
                return Http::response(['success' => true, 'gym_stats' => [
                    $correct->uuid => ['recent_check_in_count' => 40],
                    $leftover->uuid => ['recent_check_in_count' => 0],
                ]]);
            }

            return Http::response(['success' => true, 'gym_stats' => [
                $wrongNode->uuid => ['recent_check_in_count' => 12],
                $wrongAdmin->uuid => ['recent_check_in_count' => 3],
                $leftover->uuid => ['recent_check_in_count' => 25],
            ]]);
        });

        $before = Gym::query()->orderBy('id')->get(['id', 'server_node_id', 'pending_server_node_id'])->toArray();

        $exitCode = Artisan::call('cluster:audit-gym-hosting', ['--json' => true]);
        $report = json_decode(Artisan::output(), true);

        $this->assertSame(1, $exitCode);
        $this->assertSame(2, $report['gyms_with_mismatches']);

        $byGym = collect($report['findings'])->keyBy('gym_id');
        $this->assertFalse($byGym->has($correct->id));
        $this->assertNotEmpty($byGym[$wrongNode->id]['mismatches']);
        $this->assertStringContainsString('14 directory syncs', implode(' ', $byGym[$wrongNode->id]['notes']));
        $this->assertNotEmpty($byGym[$wrongAdmin->id]['mismatches']);
        $this->assertSame([], $byGym[$leftover->id]['mismatches']);
        $this->assertNotEmpty($byGym[$leftover->id]['notes']);

        // Read-only: nothing moved, and only the stats endpoint was called.
        $this->assertSame($before, Gym::query()->orderBy('id')->get(['id', 'server_node_id', 'pending_server_node_id'])->toArray());
        Http::assertNotSent(fn (Request $request): bool => ! str_ends_with((string) strtok($request->url(), '?'), '/api/internal/gym-stats'));
    }

    #[Test]
    public function it_passes_when_every_gym_is_where_the_admin_says(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => $this->nodeA->id]);

        Http::fake(function (Request $request) use ($gym) {
            return str_starts_with($request->url(), 'https://client-a.gyms.software/')
                ? Http::response(['success' => true, 'gym_stats' => [$gym->uuid => ['recent_check_in_count' => 5]]])
                : Http::response(['success' => true, 'gym_stats' => []]);
        });

        $this->artisan('cluster:audit-gym-hosting')
            ->expectsOutputToContain('Every gym is recorded on the node that holds its data.')
            ->assertExitCode(0);
    }

    #[Test]
    public function it_lists_the_gyms_a_node_says_it_holds_and_does_not_bill(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => $this->nodeA->id]);

        // Node B's heartbeat: it runs this gym, and one the admin has no
        // record of, and bills neither (ClusterGymHostingReport).
        $this->nodeB->update([
            'last_heartbeat_at' => now(),
            'stats' => ['gym_hosting' => [
                'checked_at' => now()->toIso8601String(),
                'not_billed' => [
                    ['uuid' => $gym->uuid, 'name' => $gym->name, 'since' => now()->subHour()->toIso8601String(), 'problem' => 'the admin records it on node #'.$this->nodeA->id],
                    ['uuid' => 'gym-with-no-record', 'name' => 'Lost Gym', 'since' => now()->subHour()->toIso8601String(), 'problem' => 'the admin has no record of this gym'],
                ],
                'left_copies' => [],
            ]],
        ]);

        Http::fake(fn (Request $request) => str_starts_with($request->url(), 'https://client-a.gyms.software/')
            ? Http::response(['success' => true, 'gym_stats' => [$gym->uuid => ['recent_check_in_count' => 0]]])
            : Http::response(['success' => true, 'gym_stats' => [$gym->uuid => ['recent_check_in_count' => 0]]]));

        $exitCode = Artisan::call('cluster:audit-gym-hosting', ['--json' => true]);
        $report = json_decode(Artisan::output(), true);

        $this->assertSame(1, $exitCode);
        $this->assertSame(2, $report['gyms_with_mismatches']);

        $byUuid = collect($report['findings'])->keyBy('gym_uuid');
        $this->assertStringContainsString('holds this gym and does not bill it', implode(' ', $byUuid[$gym->uuid]['mismatches']));
        $this->assertNull($byUuid['gym-with-no-record']['gym_id']);
        $this->assertStringContainsString('no record of this gym', implode(' ', $byUuid['gym-with-no-record']['mismatches']));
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
