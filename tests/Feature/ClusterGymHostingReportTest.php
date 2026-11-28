<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Mail\ClusterGymHostingAlertMail;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\TenantMigration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A client node only bills the gyms the admin records on it, and nodes can
 * no longer re-point the admin's record. A gym whose record is wrong was
 * then not billed anywhere, with no error. The node's heartbeat now says
 * which gyms it holds and does not bill; the admin keeps the ones no move
 * explains, shows them on the Server Nodes page and emails the software
 * admins once a day. It never changes the record or bills anything.
 */
class ClusterGymHostingReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.heartbeat_alert_enabled', true);
        // No calls leave the test.
        Http::fake();

        User::factory()->softwareAdmin()->create([
            'email' => 'ops-admin@example.test',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function the_admin_keeps_the_gyms_a_node_holds_and_does_not_bill_that_no_move_explains(): void
    {
        $node = $this->node('client-a');
        $other = $this->node('client-b');

        // A move from this node failed, but the admin's record points at the
        // target anyway: the gym runs here and nobody bills it.
        $wrongRecord = Gym::factory()->create(['server_node_id' => $other->id]);
        $this->move($wrongRecord, $node, $other, 'failed', false);

        // Moved away for real: the copy here must not bill.
        $movedAway = Gym::factory()->create(['server_node_id' => $other->id]);
        $this->move($movedAway, $node, $other, 'completed', true);

        // On its way here, not switched over yet.
        $arriving = Gym::factory()->create(['server_node_id' => $other->id, 'pending_server_node_id' => $node->id]);
        $this->move($arriving, $other, $node, 'importing', false);

        // The node checked against an older list; this answer lists it.
        $listedNow = Gym::factory()->create(['server_node_id' => $node->id]);

        $this->heartbeatFrom($node, [
            ['uuid' => $wrongRecord->uuid, 'name' => 'Wrong record', 'reason' => 'not_listed'],
            ['uuid' => $movedAway->uuid, 'name' => 'Moved away', 'reason' => 'not_listed'],
            ['uuid' => $arriving->uuid, 'name' => 'Arriving', 'reason' => 'not_listed'],
            ['uuid' => $listedNow->uuid, 'name' => 'Listed now', 'reason' => 'not_listed'],
            ['uuid' => 'gym-the-admin-never-heard-of', 'name' => 'Lost Gym', 'reason' => 'not_listed'],
        ])
            ->assertOk()
            ->assertJsonPath('hosted_gym_uuids', [$listedNow->uuid]);

        $report = $node->fresh()->stats['gym_hosting'];

        $this->assertSame(
            [$wrongRecord->uuid, 'gym-the-admin-never-heard-of'],
            array_column($report['not_billed'], 'uuid')
        );
        $this->assertStringContainsString("node #{$other->id} (client-b)", $report['not_billed'][0]['problem']);
        $this->assertSame('the admin has no record of this gym', $report['not_billed'][1]['problem']);
        $this->assertSame([$movedAway->uuid, $arriving->uuid], array_column($report['left_copies'], 'uuid'));

        // Read only: the record stays where it was.
        $this->assertSame((int) $other->id, (int) $wrongRecord->fresh()->server_node_id);

        // A node cannot plant a report through its own stats, and a node that
        // sends none has none.
        $this->heartbeatFrom($node, null, [
            'version' => 3,
            'gym_hosting' => ['checked_at' => now()->toIso8601String(), 'not_billed' => [['uuid' => 'fake']]],
        ])->assertOk();

        $this->assertNull($node->fresh()->stats['gym_hosting']);
    }

    #[Test]
    public function software_admins_see_it_on_the_server_nodes_page_and_get_one_email_a_day_while_it_lasts(): void
    {
        Mail::fake();
        Carbon::setTestNow('2026-10-01 09:00:00');

        $node = $this->node('client-a');
        $other = $this->node('client-b');
        $gym = Gym::factory()->create(['name' => 'Iron Paradise', 'server_node_id' => $other->id]);
        $report = [['uuid' => $gym->uuid, 'name' => 'Iron Paradise', 'reason' => 'not_listed']];

        // Just reported: a gym created or moved a moment ago settles first.
        $this->heartbeatFrom($node, $report)->assertOk();
        Artisan::call('cluster:monitor-heartbeats');
        Mail::assertNotSent(ClusterGymHostingAlertMail::class);

        // Still there after the grace period: one email, not one a minute.
        Carbon::setTestNow(now()->addMinutes(11));
        $this->heartbeatFrom($node, $report)->assertOk();
        Artisan::call('cluster:monitor-heartbeats');
        Carbon::setTestNow(now()->addMinute());
        $this->heartbeatFrom($node, $report)->assertOk();
        Artisan::call('cluster:monitor-heartbeats');

        Mail::assertSent(ClusterGymHostingAlertMail::class, 1);
        Mail::assertSent(ClusterGymHostingAlertMail::class, function (ClusterGymHostingAlertMail $mail) use ($node, $gym): bool {
            return $mail->node->is($node)
                && $mail->hasTo('ops-admin@example.test')
                && array_column($mail->gyms, 'uuid') === [$gym->uuid];
        });

        // Where software admins look at node health.
        $this->actingAs(User::query()->where('email', 'ops-admin@example.test')->firstOrFail());
        $alerts = collect($this->getJson(route('admin.servers.data'))->assertOk()->json('alerts'))
            ->where('nodeId', $node->id)
            ->where('title', 'Gyms not billed');
        $this->assertCount(1, $alerts);
        $this->assertSame('critical', $alerts->first()['severity']);
        $this->assertStringContainsString('Iron Paradise', $alerts->first()['detail']);

        // The next day it is still wrong: another email.
        Carbon::setTestNow(now()->addDay()->addMinute());
        $this->heartbeatFrom($node, $report)->assertOk();
        Artisan::call('cluster:monitor-heartbeats');
        Mail::assertSent(ClusterGymHostingAlertMail::class, 2);

        // Fixed: no more emails and no alert.
        $this->heartbeatFrom($node, [])->assertOk();
        Artisan::call('cluster:monitor-heartbeats');
        Mail::assertSent(ClusterGymHostingAlertMail::class, 2);
        $this->assertCount(0, collect($this->getJson(route('admin.servers.data'))->json('alerts'))->where('title', 'Gyms not billed'));
    }

    #[Test]
    public function a_copy_the_admin_has_no_record_of_is_a_warning_on_the_page_and_is_not_emailed(): void
    {
        Mail::fake();
        Carbon::setTestNow('2026-10-01 09:00:00');

        $node = $this->node('client-a');
        // A gym deleted outright on the admin that left a copy on the node.
        $report = [['uuid' => (string) Str::uuid(), 'name' => 'Closed Gym', 'reason' => 'not_listed']];

        $this->heartbeatFrom($node, $report)->assertOk();
        Carbon::setTestNow(now()->addMinutes(11));
        $this->heartbeatFrom($node, $report)->assertOk();
        Artisan::call('cluster:monitor-heartbeats');

        $this->assertTrue($node->fresh()->stats['gym_hosting']['not_billed'][0]['unknown_to_admin']);
        Mail::assertNotSent(ClusterGymHostingAlertMail::class);

        $this->actingAs(User::query()->where('email', 'ops-admin@example.test')->firstOrFail());
        $alerts = collect($this->getJson(route('admin.servers.data'))->assertOk()->json('alerts'))
            ->where('nodeId', $node->id)
            ->where('title', 'Gyms not billed');
        $this->assertCount(1, $alerts);
        $this->assertSame('warning', $alerts->first()['severity']);
        $this->assertStringContainsString('Closed Gym', $alerts->first()['detail']);
        $this->assertStringContainsString('remove its copy', $alerts->first()['detail']);
    }

    /**
     * @param  list<array<string, string>>|null  $notBilled
     * @param  array<string, mixed>  $stats
     */
    private function heartbeatFrom(ServerNode $node, ?array $notBilled, array $stats = ['version' => 3]): TestResponse
    {
        $this->app->instance('cluster_caller_node_id', $node->uuid);

        $body = ['stats' => $stats];
        if ($notBilled !== null) {
            $body['gyms_not_billed_here'] = $notBilled;
        }

        return $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/heartbeat', $body);
    }

    private function move(Gym $gym, ServerNode $from, ServerNode $to, string $status, bool $switchedOver): void
    {
        TenantMigration::query()->create([
            'gym_id' => $gym->id,
            'from_node_id' => $from->id,
            'to_node_id' => $to->id,
            'status' => $status,
            'metadata' => ['cutover_applied' => $switchedOver],
        ]);
    }

    private function node(string $name): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => 'https://' . $name . '.example.test',
            'region' => 'test',
            'api_token_hash' => 'test-token-hash',
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
            'last_heartbeat_at' => now(),
        ]);
    }
}
