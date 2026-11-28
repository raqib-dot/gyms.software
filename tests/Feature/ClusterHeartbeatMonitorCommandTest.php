<?php

namespace Tests\Feature;

use App\Mail\ClusterNodeHeartbeatAlertMail;
use App\Models\ServerNode;
use App\Models\ServerNodeOutage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClusterHeartbeatMonitorCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.heartbeat_alert_enabled', true);
        config()->set('cluster.heartbeat_stale_after', 135);
        config()->set('cluster.heartbeat_alert_interval', 300);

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

    public function test_monitor_sends_initial_outage_email_once(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-03-03 10:00:00'));

        $node = $this->createClientNode([
            'last_heartbeat_at' => now()->subMinutes(10),
        ]);

        $this->assertSame(0, Artisan::call('cluster:monitor-heartbeats'));
        $this->assertSame(0, Artisan::call('cluster:monitor-heartbeats'));

        Mail::assertSent(ClusterNodeHeartbeatAlertMail::class, 1);
        Mail::assertSent(ClusterNodeHeartbeatAlertMail::class, function (ClusterNodeHeartbeatAlertMail $mail) use ($node): bool {
            return $mail->alertType === 'initial' && $mail->node->is($node);
        });

        $outage = ServerNodeOutage::query()
            ->where('server_node_id', $node->id)
            ->where('active', true)
            ->first();

        $this->assertNotNull($outage);
        $this->assertNotNull($outage->last_alert_sent_at);
        $this->assertSame('unreachable', $node->fresh()->health_status);
    }

    public function test_monitor_sends_reminders_every_five_minutes_while_stale(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-03-03 12:00:00'));

        $node = $this->createClientNode([
            'last_heartbeat_at' => now()->subMinutes(20),
        ]);

        $this->assertSame(0, Artisan::call('cluster:monitor-heartbeats'));

        Carbon::setTestNow(now()->addMinutes(4));
        $this->assertSame(0, Artisan::call('cluster:monitor-heartbeats'));

        Carbon::setTestNow(now()->addMinute());
        $this->assertSame(0, Artisan::call('cluster:monitor-heartbeats'));

        Mail::assertSent(ClusterNodeHeartbeatAlertMail::class, 2);
        Mail::assertSent(ClusterNodeHeartbeatAlertMail::class, function (ClusterNodeHeartbeatAlertMail $mail) use ($node): bool {
            return $mail->alertType === 'reminder' && $mail->node->is($node);
        });

        $outage = ServerNodeOutage::query()
            ->where('server_node_id', $node->id)
            ->where('active', true)
            ->firstOrFail();
        $this->assertEquals(now(), $outage->last_alert_sent_at);
    }

    public function test_monitor_stops_reminders_after_recovery(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-03-03 14:00:00'));

        $node = $this->createClientNode([
            'last_heartbeat_at' => now()->subMinutes(15),
        ]);

        $this->assertSame(0, Artisan::call('cluster:monitor-heartbeats'));

        $node->update([
            'last_heartbeat_at' => now(),
            'health_status' => 'unreachable',
        ]);

        Carbon::setTestNow(now()->addMinute());
        $this->assertSame(0, Artisan::call('cluster:monitor-heartbeats'));

        Carbon::setTestNow(now()->addMinute());
        $this->assertSame(0, Artisan::call('cluster:monitor-heartbeats'));

        Mail::assertSent(ClusterNodeHeartbeatAlertMail::class, 2);
        Mail::assertSent(ClusterNodeHeartbeatAlertMail::class, function (ClusterNodeHeartbeatAlertMail $mail) use ($node): bool {
            return $mail->alertType === 'recovery' && $mail->node->is($node);
        });

        $outage = ServerNodeOutage::query()
            ->where('server_node_id', $node->id)
            ->orderByDesc('id')
            ->firstOrFail();
        $this->assertFalse($outage->active);
        $this->assertNotNull($outage->resolved_at);
        $this->assertSame('healthy', $node->fresh()->health_status);
    }

    public function test_monitor_stops_reminders_when_node_is_deleted(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-03-03 16:00:00'));

        $node = $this->createClientNode([
            'last_heartbeat_at' => now()->subMinutes(20),
        ]);

        $this->assertSame(0, Artisan::call('cluster:monitor-heartbeats'));

        $outage = ServerNodeOutage::query()
            ->where('server_node_id', $node->id)
            ->where('active', true)
            ->firstOrFail();

        $node->delete();

        Carbon::setTestNow(now()->addMinutes(10));
        $this->assertSame(0, Artisan::call('cluster:monitor-heartbeats'));

        Mail::assertSent(ClusterNodeHeartbeatAlertMail::class, 1);
        $this->assertDatabaseHas('server_node_outages', [
            'id' => $outage->id,
            'active' => false,
        ]);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createClientNode(array $overrides = []): ServerNode
    {
        return ServerNode::query()->create(array_merge([
            'uuid' => (string) Str::uuid(),
            'name' => 'Node-' . Str::random(6),
            'url' => 'https://node-' . Str::random(6) . '.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ], $overrides));
    }
}
