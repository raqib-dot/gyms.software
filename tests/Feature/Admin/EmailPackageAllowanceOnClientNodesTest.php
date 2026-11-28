<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Jobs\PushEmailPackageAllowancesJob;
use App\Models\EmailPackage;
use App\Models\EmailPackageAssignment;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\EmailPackageAllowanceSyncService;
use App\Services\GymEmailLimitService;
use App\Services\ServerConnector;
use App\Services\TenantProvisioningService;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Email packages are assigned on the admin node, but a gym on a client node
 * sends its mail from that node, which only looked in its own empty
 * assignments table. The gym stayed on its package's limit while the admin
 * was told the package was assigned. The allowance now goes to the gym's node
 * and the node enforces it.
 */
class EmailPackageAllowanceOnClientNodesTest extends TestCase
{
    use RefreshDatabase;

    private const NODE_URL = 'https://client-mail-1.example.test';

    /** @var array<int, array{path: string, payload: array<string, mixed>}> */
    private array $nodeRequests = [];

    private ?ServerNode $node = null;

    #[Test]
    public function assigning_a_package_sends_the_allowance_to_the_gyms_node(): void
    {
        config()->set('cluster.node_role', 'admin');
        $this->fakeNode(200);

        $gym = $this->remoteGym();
        $package = $this->emailPackage(['name' => 'Big Sender', 'monthly_email_limit' => 50000]);

        $this->actingAs($this->admin())
            ->postJson(route('admin.email-packages.assign', $package), ['gym_id' => $gym->id])
            ->assertOk()
            ->assertJson(['message' => "\"Big Sender\" assigned to {$gym->name}."]);

        $allowance = $this->lastAllowanceSent($gym);
        $this->assertTrue($allowance['assigned']);
        $this->assertSame(50000, $allowance['monthly_email_limit']);
        $this->assertSame(EmailPackage::STATUS_ACTIVE, $allowance['package_status']);

        // Only the allowance goes: not the whole gym with its billing fields.
        $this->assertSame([], $this->requestsTo('/api/internal/tenants/provision'));
    }

    #[Test]
    public function cancelling_an_assignment_tells_the_node_it_has_ended(): void
    {
        config()->set('cluster.node_role', 'admin');
        $this->fakeNode(200);

        $gym = $this->remoteGym();
        $assignment = EmailPackageAssignment::query()->create([
            'gym_id' => $gym->id,
            'email_package_id' => $this->emailPackage()->id,
            'status' => EmailPackageAssignment::STATUS_ACTIVE,
            'assigned_at' => now(),
        ]);

        $this->actingAs($this->admin())
            ->deleteJson(route('admin.email-packages.assignments.cancel', $assignment))
            ->assertOk();

        $allowance = $this->lastAllowanceSent($gym);
        $this->assertFalse($allowance['assigned']);
        // Every key is sent, so the node's old limit is replaced, not kept.
        $this->assertArrayHasKey('monthly_email_limit', $allowance);
        $this->assertNull($allowance['monthly_email_limit']);
    }

    #[Test]
    public function the_admin_is_told_when_the_node_did_not_take_it_and_it_is_queued(): void
    {
        config()->set('cluster.node_role', 'admin');
        $this->fakeNode(500);

        $gym = $this->remoteGym();
        $package = $this->emailPackage(['name' => 'Big Sender']);

        $response = $this->actingAs($this->admin())
            ->postJson(route('admin.email-packages.assign', $package), ['gym_id' => $gym->id])
            ->assertOk();

        $this->assertSame(
            "\"Big Sender\" assigned to {$gym->name}. The server that sends email for {$gym->name} (client-mail-1) did not take the change yet, so the old email limit still applies there. It is sent again automatically.",
            $response->json('message'),
        );

        $this->assertDatabaseHas('cluster_sync_jobs', [
            'event_type' => 'email_package_allowance',
            'endpoint' => EmailPackageAllowanceSyncService::ENDPOINT,
            'status' => 'pending',
        ]);
    }

    #[Test]
    public function changing_a_package_many_gyms_use_sends_their_allowances_through_the_queue(): void
    {
        config()->set('cluster.node_role', 'admin');
        $this->fakeNode(200);
        Bus::fake([PushEmailPackageAllowancesJob::class]);

        $package = $this->emailPackage(['name' => 'Big Sender']);
        $gyms = collect(range(1, 11))->map(function () use ($package): Gym {
            $gym = $this->remoteGym();
            EmailPackageAssignment::query()->create([
                'gym_id' => $gym->id,
                'email_package_id' => $package->id,
                'status' => EmailPackageAssignment::STATUS_ACTIVE,
                'assigned_at' => now(),
            ]);

            return $gym;
        });

        $response = $this->actingAs($this->admin())
            ->postJson(route('admin.email-packages.status', $package), ['action' => 'deactivate'])
            ->assertOk();

        $this->assertStringEndsWith(
            ' 11 of these gyms send email from their own server. The change is being sent to those servers now.',
            (string) $response->json('message'),
        );
        $this->assertSame([], $this->nodeRequests, 'The request itself must not call every node.');

        Bus::assertDispatched(PushEmailPackageAllowancesJob::class, function (PushEmailPackageAllowancesJob $job) use ($gyms): bool {
            return collect($job->gymIds)->sort()->values()->all() === $gyms->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        });
    }

    #[Test]
    public function the_command_sends_assignments_made_before_allowances_reached_nodes(): void
    {
        config()->set('cluster.node_role', 'admin');
        $this->fakeNode(200);

        $remote = $this->remoteGym();
        $local = Gym::factory()->create();
        $package = $this->emailPackage(['name' => 'Big Sender', 'monthly_email_limit' => 50000]);
        foreach ([$remote, $local] as $gym) {
            EmailPackageAssignment::query()->create([
                'gym_id' => $gym->id,
                'email_package_id' => $package->id,
                'status' => EmailPackageAssignment::STATUS_ACTIVE,
                'assigned_at' => now()->subMonth(),
            ]);
        }

        // Read-only by default.
        $this->artisan('email-packages:push-allowances')
            ->expectsOutputToContain('Nothing was sent.')
            ->assertSuccessful();
        $this->assertSame([], $this->nodeRequests);

        $this->artisan('email-packages:push-allowances', ['--apply' => true])
            ->expectsOutputToContain('Sent the allowance of 1 gym(s).')
            ->assertSuccessful();

        // The gym hosted here enforces its own table, so only the remote one is sent.
        $this->assertCount(1, $this->nodeRequests);
        $allowance = $this->lastAllowanceSent($remote);
        $this->assertTrue($allowance['assigned']);
        $this->assertSame(50000, $allowance['monthly_email_limit']);
    }

    #[Test]
    public function the_command_names_the_gyms_whose_server_did_not_take_it(): void
    {
        config()->set('cluster.node_role', 'admin');
        $this->fakeNode(503);

        $gym = $this->remoteGym();
        EmailPackageAssignment::query()->create([
            'gym_id' => $gym->id,
            'email_package_id' => $this->emailPackage()->id,
            'status' => EmailPackageAssignment::STATUS_ACTIVE,
            'assigned_at' => now(),
        ]);

        $this->artisan('email-packages:push-allowances', ['--apply' => true])
            ->expectsOutputToContain("These gyms did not get their allowance: {$gym->name} (#{$gym->id}, client-mail-1).")
            ->assertSuccessful();

        $this->assertDatabaseHas('cluster_sync_jobs', [
            'event_type' => 'email_package_allowance',
            'status' => 'pending',
        ]);
    }

    #[Test]
    public function the_node_keeps_the_newest_allowance_and_never_creates_a_gym(): void
    {
        config()->set('cluster.node_role', 'client');
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = $this->gymWithBaseline(100);
        $allowance = [
            'managed_by' => 'admin',
            'assigned' => true,
            'package_name' => 'Big Sender',
            'package_status' => EmailPackage::STATUS_ACTIVE,
            'monthly_email_limit' => 50000,
            'assignment_status' => EmailPackageAssignment::STATUS_ACTIVE,
            'trial_ends_at' => null,
            'synced_at' => '2026-09-27T10:00:00.000002+00:00',
        ];

        $this->postJson(EmailPackageAllowanceSyncService::ENDPOINT, ['gym_uuid' => $gym->uuid, 'email_package' => $allowance])
            ->assertOk()
            ->assertJson(['success' => true, 'applied' => true]);

        // A retry of an earlier change arriving late does not undo the later one.
        $this->postJson(EmailPackageAllowanceSyncService::ENDPOINT, ['gym_uuid' => $gym->uuid, 'email_package' => array_merge($allowance, [
            'assigned' => false,
            'monthly_email_limit' => null,
            'synced_at' => '2026-09-27T10:00:00.000001+00:00',
        ])])
            ->assertOk()
            ->assertJson(['success' => true, 'applied' => false]);

        $this->assertSame(50000, app(GymEmailLimitService::class)->usageSummary($gym->fresh())['total']['limit']);

        // A gym deleted here stays deleted.
        $missingUuid = '9d6c3f38-0000-4000-8000-00000000abcd';
        $this->postJson(EmailPackageAllowanceSyncService::ENDPOINT, ['gym_uuid' => $missingUuid, 'email_package' => $allowance])
            ->assertNotFound();
        $this->assertDatabaseMissing('gyms', ['uuid' => $missingUuid]);

        // A limit left out must not be read as unlimited.
        $withoutLimit = $allowance;
        unset($withoutLimit['monthly_email_limit']);
        $this->postJson(EmailPackageAllowanceSyncService::ENDPOINT, ['gym_uuid' => $gym->uuid, 'email_package' => $withoutLimit])
            ->assertUnprocessable();
    }

    #[Test]
    public function the_full_gym_sync_carries_the_allowance_into_the_node(): void
    {
        config()->set('cluster.node_role', 'admin');

        $captured = null;
        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('postToNode')
            ->andReturnUsing(function (ServerNode $node, string $path, array $payload) use (&$captured): Response {
                if ($path === '/api/internal/tenants/provision') {
                    $captured = $payload;
                }

                return new Response(new GuzzleResponse(200, [], json_encode(['success' => true])));
            });
        $this->app->instance(ServerConnector::class, $connector);

        $gym = $this->remoteGym();
        $baseline = $this->gymWithBaseline(100);
        $gym->forceFill(['gym_package_id' => $baseline->gym_package_id])->save();
        EmailPackageAssignment::query()->create([
            'gym_id' => $gym->id,
            'email_package_id' => $this->emailPackage(['monthly_email_limit' => 50000])->id,
            'status' => EmailPackageAssignment::STATUS_ACTIVE,
            'assigned_at' => now(),
        ]);

        $sync = app(TenantProvisioningService::class)->syncGymToNode($gym->fresh(), $gym->serverNode);
        $this->assertTrue($sync['success']);
        $this->assertIsArray($captured);

        // Now be the client node, whose own assignments table knows nothing.
        EmailPackageAssignment::query()->delete();
        $gym->forceFill(['settings' => []])->save();
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', (string) $gym->serverNode->uuid);

        $this->assertSame(100, app(GymEmailLimitService::class)->usageSummary($gym->fresh())['total']['limit']);

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/tenants/provision', $captured)
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame(50000, app(GymEmailLimitService::class)->usageSummary($gym->fresh())['total']['limit']);
    }

    #[Test]
    public function the_client_node_enforces_the_allowance_it_was_sent(): void
    {
        config()->set('cluster.node_role', 'client');

        $gym = $this->gymWithBaseline(100);
        $gym->forceFill(['settings' => ['email_package' => [
            'managed_by' => 'admin',
            'assigned' => true,
            'package_name' => 'Big Sender',
            'package_status' => EmailPackage::STATUS_ACTIVE,
            'monthly_email_limit' => 50000,
            'assignment_status' => EmailPackageAssignment::STATUS_ACTIVE,
            'trial_ends_at' => null,
        ]]])->save();

        $this->assertSame(50000, app(GymEmailLimitService::class)->usageSummary($gym->fresh())['total']['limit']);
    }

    #[Test]
    public function the_client_node_ends_a_trial_allowance_on_time_by_itself(): void
    {
        config()->set('cluster.node_role', 'client');

        $gym = $this->gymWithBaseline(100);
        $gym->forceFill(['settings' => ['email_package' => [
            'managed_by' => 'admin',
            'assigned' => true,
            'package_name' => 'Trial Sender',
            'package_status' => EmailPackage::STATUS_TRIAL,
            'monthly_email_limit' => 50000,
            'assignment_status' => EmailPackageAssignment::STATUS_TRIAL,
            'trial_ends_at' => now()->subHour()->toIso8601String(),
        ]]])->save();

        $this->assertSame(100, app(GymEmailLimitService::class)->usageSummary($gym->fresh())['total']['limit']);
    }

    #[Test]
    public function the_admin_node_goes_by_its_own_assignments_only(): void
    {
        config()->set('cluster.node_role', 'admin');

        $gym = $this->gymWithBaseline(100);
        $gym->forceFill(['settings' => ['email_package' => [
            'assigned' => true,
            'package_status' => EmailPackage::STATUS_ACTIVE,
            'monthly_email_limit' => 50000,
            'assignment_status' => EmailPackageAssignment::STATUS_ACTIVE,
        ]]])->save();

        $this->assertSame(100, app(GymEmailLimitService::class)->usageSummary($gym->fresh())['total']['limit']);
    }

    private function admin(): User
    {
        return User::factory()->softwareAdmin()->create(['gym_id' => null]);
    }

    private function fakeNode(int $status): void
    {
        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('postToNode')
            ->andReturnUsing(function (ServerNode $node, string $path, array $payload) use ($status): Response {
                $this->nodeRequests[] = ['path' => $path, 'payload' => $payload];

                return new Response(new GuzzleResponse($status, [], json_encode(['success' => $status === 200])));
            });
        $this->app->instance(ServerConnector::class, $connector);
    }

    /**
     * @return array<int, array{path: string, payload: array<string, mixed>}>
     */
    private function requestsTo(string $path): array
    {
        return array_values(array_filter(
            $this->nodeRequests,
            static fn (array $request): bool => $request['path'] === $path,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function lastAllowanceSent(Gym $gym): array
    {
        $sent = $this->requestsTo(EmailPackageAllowanceSyncService::ENDPOINT);
        $this->assertNotSame([], $sent, 'Nothing was sent to the gym\'s node.');

        $payload = $sent[count($sent) - 1]['payload'];
        $this->assertSame((string) $gym->uuid, $payload['gym_uuid'] ?? null);

        $allowance = $payload['email_package'] ?? null;
        $this->assertIsArray($allowance);

        return $allowance;
    }

    private function remoteGym(): Gym
    {
        $this->node ??= ServerNode::query()->create([
            'name' => 'client-mail-1',
            'url' => self::NODE_URL,
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        return Gym::factory()->create(['server_node_id' => $this->node->id]);
    }

    private function emailPackage(array $attributes = []): EmailPackage
    {
        return EmailPackage::query()->create(array_merge([
            'slug' => 'sender-'.strtolower(str()->random(5)),
            'name' => 'Sender '.str()->random(4),
            'monthly_email_limit' => 5000,
            'price' => 19.00,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'status' => EmailPackage::STATUS_ACTIVE,
        ], $attributes));
    }

    private function gymWithBaseline(int $limit): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'baseline-'.strtolower(str()->random(5)),
            'name' => 'Baseline',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => ['monthly_email_limit' => $limit],
        ]);

        return Gym::factory()->create(['gym_package_id' => $package->id]);
    }
}
