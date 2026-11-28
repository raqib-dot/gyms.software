<?php

namespace Tests\Feature;

use App\Models\ServerNode;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminServerHeartbeatGraphTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_graph_uses_heartbeat_samples_per_segment(): void
    {
        $now = Carbon::parse('2026-03-04 12:00:00');
        Carbon::setTestNow($now);

        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $node = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Europe 1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu',
            'api_token_hash' => bcrypt('token-123'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
            'last_heartbeat_at' => $now,
            'stats' => [
                // Segment bins are 5 minutes: this should light the -15..-10 and latest segment.
                'heartbeat_samples' => [
                    $now->copy()->subMinutes(14)->timestamp,
                    $now->timestamp,
                ],
            ],
        ]);

        $response = $this->get(route('admin.servers.show', $node));
        $response->assertOk();

        /** @var array<string,mixed> $payload */
        $payload = $response->viewData('serverNodePayload');
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 0, 0, 1, 0, 1], $payload['heartbeat']['graph']);
    }

    public function test_graph_fallback_does_not_paint_all_segments_green_from_single_recent_heartbeat(): void
    {
        $now = Carbon::parse('2026-03-04 12:00:00');
        Carbon::setTestNow($now);

        $admin = User::factory()->softwareAdmin()->create();
        $this->actingAs($admin);

        $node = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Mumbai 1',
            'url' => 'https://mumbai-1.gyms.software',
            'region' => 'asia',
            'api_token_hash' => bcrypt('token-456'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
            'last_heartbeat_at' => $now,
            'stats' => [],
        ]);

        $response = $this->get(route('admin.servers.show', $node));
        $response->assertOk();

        /** @var array<string,mixed> $payload */
        $payload = $response->viewData('serverNodePayload');
        $graph = $payload['heartbeat']['graph'];

        $this->assertCount(12, $graph);
        $this->assertGreaterThanOrEqual(1, array_sum($graph));
        $this->assertLessThanOrEqual(2, array_sum($graph));
    }
}

