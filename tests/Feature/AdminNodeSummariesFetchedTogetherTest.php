<?php

namespace Tests\Feature;

use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The admin Stripe Connect, GoCardless and Sync Queue pages ask every active
 * client node for a summary. They must ask all nodes at once, so the page
 * waits for the slowest node rather than for the sum of them.
 */
class AdminNodeSummariesFetchedTogetherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');

        $adminNode = $this->createNode('Admin Node', 'https://gyms.software', true);
        config()->set('cluster.node_id', (string) $adminNode->uuid);
    }

    private function createNode(string $name, string $url, bool $isAdmin = false): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => $url,
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token-'.$name),
            'api_token_encrypted' => encrypt('token-'.$name),
            'is_admin_node' => $isAdmin,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string>, 2: string, 3: array<string, mixed>}>
     */
    public static function pages(): array
    {
        return [
            'stripe connect' => [
                'admin.billing.stripe-connect.data',
                [],
                '/api/internal/billing/stripe-connect/connections-summary',
                ['success' => true, 'rows' => []],
            ],
            'gocardless' => [
                'admin.billing.gocardless.data',
                [],
                '/api/internal/billing/gocardless/connections-summary',
                ['success' => true, 'rows' => []],
            ],
            'sync queue' => [
                'admin.cluster-sync-jobs.data',
                ['remote' => '1'],
                '/api/internal/sync-jobs/summary',
                ['success' => true, 'counts' => ['pending' => 2, 'retrying' => 0, 'failed' => 1, 'delivered' => 5]],
            ],
        ];
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $body
     */
    #[DataProvider('pages')]
    public function test_every_node_is_asked_before_the_first_answer_is_awaited(string $route, array $query, string $path, array $body): void
    {
        $this->createNode('Node A', 'https://node-a.example.test');
        $this->createNode('Node B', 'https://node-b.example.test');
        $this->createNode('Node C', 'https://node-c.example.test');

        Http::fake([
            'https://node-*.example.test'.$path.'*' => Http::response($body, 200),
        ]);

        $order = [];
        Event::listen(RequestSending::class, function (RequestSending $event) use (&$order, $path): void {
            if (str_contains($event->request->url(), $path)) {
                $order[] = 'asked';
            }
        });
        Event::listen(ResponseReceived::class, function (ResponseReceived $event) use (&$order, $path): void {
            if (str_contains($event->request->url(), $path)) {
                $order[] = 'answered';
            }
        });

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $this->actingAs($admin)->getJson(route($route, $query))->assertOk();

        $this->assertSame(
            ['asked', 'asked', 'asked', 'answered', 'answered', 'answered'],
            $order,
            'The nodes were asked one after another instead of together.'
        );

        // Requests sent together are still signed like any other cluster call.
        $unsigned = Http::recorded(fn (HttpRequest $request): bool => str_contains($request->url(), $path)
            && (! $request->hasHeader('X-Cluster-Signature') || ! str_contains($request->url(), 'cn=')));
        $this->assertCount(0, $unsigned);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $body
     */
    #[DataProvider('pages')]
    public function test_a_failing_node_is_asked_once_and_does_not_hide_the_others(string $route, array $query, string $path, array $body): void
    {
        $down = $this->createNode('Node Down', 'https://node-down.example.test');
        $noUrl = $this->createNode('Node No Url', '');
        $up = $this->createNode('Node Up', 'https://node-up.example.test');

        Http::fake([
            'https://node-down.example.test'.$path.'*' => Http::response(['success' => false, 'message' => 'Node is restarting.'], 503),
            'https://node-up.example.test'.$path.'*' => Http::response($body, 200),
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)->getJson(route($route, $query))->assertOk();

        // A page load does not repeat the call to a node that failed.
        $asked = Http::recorded(fn (HttpRequest $request): bool => str_contains($request->url(), $path));
        $this->assertSame(1, $asked->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'node-down'))->count());
        $this->assertSame(1, $asked->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'node-up'))->count());

        if ($route === 'admin.cluster-sync-jobs.data') {
            $nodes = collect($response->json('nodes'))->keyBy('id');

            $this->assertSame(['pending' => 2, 'retrying' => 0, 'failed' => 1, 'delivered' => 5], $nodes[$up->id]['queue']);
            $this->assertNull($nodes[$down->id]['queue']);
            $this->assertNull($nodes[$noUrl->id]['queue']);

            return;
        }

        $errors = collect($response->json('remoteErrors'))->keyBy('node_uuid');

        $this->assertEqualsCanonicalizing([(string) $down->uuid, (string) $noUrl->uuid], $errors->keys()->all());
        $this->assertSame('Node is restarting.', $errors[(string) $down->uuid]['message']);
        $this->assertStringStartsWith('Connection failed: Cluster routing error', $errors[(string) $noUrl->uuid]['message']);
    }
}
