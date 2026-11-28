<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\OfflineOutboxEntry;
use App\Services\Offline\OfflineHubClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The gym's server being ill is not the fault of what the PC is holding.
 *
 * A night of HTTP 500s used to use up every queued item's attempts, mark the
 * lot failed, and leave the visits and sales on the PC for good.
 */
class OfflineOutboxRefusedPushTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    /** What the faked server does with a push: an HTTP status, or an ack word. */
    private string|int $server = 500;

    /** @var array<int, array<int, string>> The event ids of each push that arrived. */
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->gym = Gym::factory()->create();

        config([
            'offline.role' => 'hub',
            'offline.hub.gym_id' => (int) $this->gym->id,
            'offline.hub.uuid' => 'hub-uuid',
            'offline.hub.token' => 'hub-token',
            'offline.hub.cloud_url' => 'https://example.test',
        ]);

        Http::fake(function (Request $request) {
            if (! str_contains($request->url(), '/api/offline/sync/push')) {
                return Http::response(['ok' => true]);
            }

            if (is_int($this->server)) {
                return Http::response(['message' => 'Server Error'], $this->server);
            }

            $ids = array_column($request->data()['events'] ?? [], 'event_id');
            $this->pushes[] = $ids;

            return Http::response([
                'acks' => array_fill_keys($ids, ['status' => $this->server, 'error' => null]),
            ]);
        });
    }

    #[Test]
    public function a_server_that_refuses_every_push_for_hours_does_not_make_the_pc_give_up(): void
    {
        $visit = $this->queue('member:1');
        $max = (int) config('offline.sync.max_attempts');

        // Longer than it takes to run out of attempts at the longest wait.
        for ($i = 0; $i < $max + 5; $i++) {
            app(OfflineHubClient::class)->push();
            $this->travel(16)->minutes();
        }

        $visit->refresh();
        $this->assertSame(OfflineOutboxEntry::STATUS_PENDING, $visit->status);
        $this->assertLessThan($max, $visit->attempts);
        $this->assertSame('HTTP 500', $visit->last_error);

        // Still waiting its turn, so something newer for the same member must
        // not go up ahead of it.
        $this->travelBack();
        $visit->forceFill(['next_attempt_at' => now()->addMinutes(10)])->save();
        $later = $this->queue('member:1');

        $this->server = 'applied';
        app(OfflineHubClient::class)->push();
        $this->assertSame([], $this->pushes);

        $this->travel(11)->minutes();
        app(OfflineHubClient::class)->push();

        $this->assertSame([[$visit->event_id, $later->event_id]], $this->pushes);
        $this->assertSame(OfflineOutboxEntry::STATUS_SENT, $visit->refresh()->status);
    }

    #[Test]
    public function an_item_the_server_keeps_answering_error_for_still_gives_up(): void
    {
        config(['offline.sync.max_attempts' => 3]);
        $visit = $this->queue('member:1');
        $this->server = 'error';

        for ($i = 0; $i < 3; $i++) {
            app(OfflineHubClient::class)->push();
            $this->travel(16)->minutes();
        }

        $this->assertSame(OfflineOutboxEntry::STATUS_FAILED, $visit->refresh()->status);
    }

    #[Test]
    public function retry_failed_sends_what_ran_out_of_attempts_and_leaves_what_the_server_refused(): void
    {
        $gaveUp = $this->queue('member:1', [
            'status' => OfflineOutboxEntry::STATUS_FAILED,
            'attempts' => 25,
            'last_error' => 'HTTP 500',
            'next_attempt_at' => now()->subDay(),
        ]);
        $refused = $this->queue('member:2', [
            'status' => OfflineOutboxEntry::STATUS_FAILED,
            'ack' => 'conflict',
        ]);
        $this->server = 'applied';

        // Without the flag a failed item stays where it is.
        Artisan::call('offline:sync', ['--push' => true]);
        $this->assertSame([], $this->pushes);

        Artisan::call('offline:sync', ['--push' => true, '--retry-failed' => true]);

        $this->assertSame([[$gaveUp->event_id]], $this->pushes);
        $this->assertSame(OfflineOutboxEntry::STATUS_SENT, $gaveUp->refresh()->status);
        $this->assertSame(OfflineOutboxEntry::STATUS_FAILED, $refused->refresh()->status);
    }

    /** @param array<string, mixed> $overrides */
    private function queue(string $stream, array $overrides = []): OfflineOutboxEntry
    {
        return OfflineOutboxEntry::query()->create($overrides + [
            'gym_id' => (int) $this->gym->id,
            'event_id' => (string) Str::uuid(),
            'sequence_no' => (int) OfflineOutboxEntry::query()->max('sequence_no') + 1,
            'event_type' => 'check_in',
            'stream_key' => $stream,
            'payload' => [],
            'status' => OfflineOutboxEntry::STATUS_PENDING,
            'occurred_at' => now(),
        ]);
    }
}
