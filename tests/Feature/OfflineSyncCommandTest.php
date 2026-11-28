<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\OfflineCursor;
use App\Models\User;
use App\Services\CheckInService;
use App\Services\Offline\OfflineCloudContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `offline:sync --json` is the one line the kiosk service reads every half
 * minute to decide what to tell somebody standing in the gym.
 *
 * So what it says has to be true in the cases that matter there: the line is
 * down (normal, the PC is doing its job), the server said no (will not fix
 * itself), and another run already has the job (leave it alone).
 */
class OfflineSyncCommandTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gym = Gym::factory()->create();
    }

    #[Test]
    public function a_cloud_node_says_it_is_not_the_gym_pc_and_touches_nothing(): void
    {
        Http::fake();

        [$exit, $summary] = $this->sync();

        $this->assertSame(0, $exit);
        $this->assertSame(1, $summary['offline_sync']);
        $this->assertTrue($summary['ok']);
        $this->assertSame('not_a_hub', $summary['skipped']);
        Http::assertNothingSent();
    }

    #[Test]
    public function a_pc_that_was_never_connected_to_a_gym_says_so(): void
    {
        Http::fake();
        config(['offline.role' => 'hub']);

        [$exit, $summary] = $this->sync();

        $this->assertSame(1, $exit);
        $this->assertFalse($summary['ok']);
        $this->assertSame('not_activated', $summary['skipped']);
        Http::assertNothingSent();
    }

    #[Test]
    public function with_the_line_down_it_reports_no_contact_and_what_it_is_holding(): void
    {
        $this->asHub();
        $this->queueOneVisit();

        Http::fake(function (): never {
            throw new ConnectionException('cURL error 6: Could not resolve host');
        });

        [$exit, $summary, $output] = $this->sync();

        $this->assertSame(1, $exit);
        $this->assertFalse($summary['ok']);
        $this->assertFalse($summary['cloud_reachable']);
        $this->assertNull($summary['cloud_status']);
        $this->assertSame(1, $summary['pending']);
        $this->assertSame(0, $summary['stuck']);
        $this->assertStringContainsString('Could not resolve host', (string) $summary['push']['failed']);

        // One line and nothing else, or the reader has to guess which is ours.
        $this->assertCount(1, array_filter(explode("\n", trim($output))));
    }

    #[Test]
    public function with_the_line_up_it_reports_contact_and_stamps_every_table_it_fetched(): void
    {
        $this->asHub();
        $this->fakeServerUp();

        [$exit, $summary] = $this->sync();

        $this->assertSame(0, $exit);
        $this->assertTrue($summary['ok']);
        $this->assertTrue($summary['cloud_reachable']);
        $this->assertSame(200, $summary['cloud_status']);
        $this->assertSame(0, $summary['pull']['rows']);
        $this->assertFalse($summary['pull']['busy']);

        // The stamps are how the PC knows it still has the server. Nothing had
        // changed, and they must be written anyway.
        $this->assertSame(
            count((array) config('offline.mirror')),
            OfflineCursor::query()->where('gym_id', $this->gym->id)->whereNotNull('last_pulled_at')->count(),
        );
        $this->assertFalse(app(OfflineCloudContact::class)->isCutOff());
    }

    #[Test]
    public function a_server_that_answers_no_is_not_reported_as_out_of_reach(): void
    {
        $this->asHub();
        Http::fake(['*' => Http::response(['message' => 'Unknown hub.'], 401)]);

        [, $summary] = $this->sync();

        $this->assertFalse($summary['ok']);
        $this->assertTrue($summary['cloud_reachable']);
        $this->assertSame(401, $summary['cloud_status']);
    }

    #[Test]
    public function a_fetch_already_running_is_left_alone(): void
    {
        $this->asHub();
        $this->fakeServerUp();

        $held = fopen(storage_path('framework/offline-sync-pull.lock'), 'c');
        $this->assertNotFalse($held);
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));

        try {
            [$exit, $summary] = $this->sync(['--pull' => true]);
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }

        $this->assertSame(0, $exit);
        $this->assertTrue($summary['pull']['busy']);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/api/offline/sync/pull'));

        // And it let go of its own, so the next run is not locked out.
        [, $after] = $this->sync(['--pull' => true]);
        $this->assertFalse($after['pull']['busy']);
    }

    #[Test]
    public function the_pc_counts_itself_cut_off_once_fetches_have_stopped_landing(): void
    {
        $contact = app(OfflineCloudContact::class);

        // The gym's server has no server of its own to lose.
        $this->assertFalse($contact->isCutOff());

        $this->asHub();

        // Connected, never fetched: no copy of the gym here to protect yet.
        $this->assertFalse($contact->isCutOff());

        $cursor = OfflineCursor::forTable((int) $this->gym->id, 'users');
        $cursor->forceFill(['last_pulled_at' => now()->subSeconds(30)])->save();
        $this->assertFalse($contact->isCutOff());

        $cursor->forceFill(['last_pulled_at' => now()->subMinutes(10)])->save();
        $this->assertTrue($contact->isCutOff());
    }

    // ─────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $options
     * @return array{0: int, 1: array<string, mixed>, 2: string}
     */
    private function sync(array $options = []): array
    {
        $exit = Artisan::call('offline:sync', ['--json' => true] + $options);
        $output = Artisan::output();

        $summary = json_decode(trim($output), true);
        $this->assertIsArray($summary, 'Expected one JSON line, got: '.$output);

        return [$exit, $summary, $output];
    }

    private function asHub(): void
    {
        config([
            'offline.role' => 'hub',
            'offline.hub.gym_id' => (int) $this->gym->id,
            'offline.hub.uuid' => 'hub-uuid',
            'offline.hub.token' => 'hub-token',
            'offline.hub.cloud_url' => 'https://example.test',
        ]);
    }

    private function fakeServerUp(): void
    {
        Http::fake([
            '*/api/offline/sync/pull*' => Http::response([
                'rows' => [],
                'cursor' => ['since_at' => null, 'since_id' => 0],
                'has_more' => false,
            ]),
            '*/api/offline/sync/push' => Http::response(['acks' => []]),
            '*/api/offline/hubs/heartbeat' => Http::response(['ok' => true]),
        ]);
    }

    private function queueOneVisit(): void
    {
        $member = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'member',
            'pin_code' => '10001',
        ]);

        Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => MembershipPlan::factory()->create(['gym_id' => $this->gym->id])->id,
            'status' => 'active',
        ]);

        app(CheckInService::class)->checkInByPin((int) $this->gym->id, '10001');
    }
}
