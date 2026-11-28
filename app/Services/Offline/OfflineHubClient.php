<?php

declare(strict_types=1);

namespace App\Services\Offline;

use App\Models\OfflineCursor;
use App\Models\OfflineHubEvent;
use App\Models\OfflineOutboxEntry;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The hub's one conversation with the cloud.
 *
 * Tablets never sync. They talk to this PC over the LAN and this PC carries the
 * whole exchange, which is what makes a gym with six kiosks no harder to keep
 * straight than a gym with one: there is only ever one party syncing.
 *
 * Nothing in here is allowed to take long. A hub that blocks waiting on a dead
 * line is a hub that has stopped serving the kiosks standing in front of it,
 * and the gym would rather sync late than sign nobody in.
 */
class OfflineHubClient
{
    public function __construct(
        private readonly OfflineMode $mode,
        private readonly OfflineMirrorApplier $applier,
        private readonly OfflineEntitlements $entitlements,
    ) {}

    // ─────────────────────────────────────────────────────────────────────
    // First connection
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Trade an activation code for an identity.
     *
     * @return array{hub_uuid: string, token: string, gym_id: int, gym_name: ?string}
     */
    public function activate(string $cloudUrl, string $code, array $meta = []): array
    {
        $response = Http::acceptJson()
            ->connectTimeout((int) config('offline.sync.connect_timeout', 5))
            ->timeout((int) config('offline.sync.timeout', 30))
            ->post(rtrim($cloudUrl, '/').'/api/offline/hubs/activate', [
                'code' => $code,
            ] + $meta);

        if (! $response->successful()) {
            throw new RuntimeException(
                $this->messageFrom($response->json(), 'The gym’s server refused that activation code.'),
            );
        }

        $body = $response->json();

        if (! is_array($body) || ! isset($body['hub_uuid'], $body['token'], $body['gym_id'])) {
            throw new RuntimeException('The gym’s server replied with something this installer could not read.');
        }

        return [
            'hub_uuid' => (string) $body['hub_uuid'],
            'token' => (string) $body['token'],
            'gym_id' => (int) $body['gym_id'],
            'gym_name' => isset($body['gym_name']) ? (string) $body['gym_name'] : null,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────
    // Pulling the mirror down
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Fetch and land everything this hub has not seen.
     *
     * Tables are pulled in the order config lists them, which is the order
     * their dependencies allow: members before the memberships that point at
     * them. A table that fails is written on its cursor and skipped; the rest
     * of the pull carries on, because one bad table should not leave the gym
     * with a stale copy of everything else.
     *
     * @return array{tables: array<string, array{inserted: int, updated: int, skipped: int}>, errors: array<string, string>}
     */
    public function pull(): array
    {
        $this->assertActivated();

        $gymId = (int) $this->mode->gymId();
        $chunk = (int) config('offline.sync.pull_chunk', 500);
        $tables = array_keys((array) config('offline.mirror', []));

        $this->fetchGymAgainIfMissing($gymId);

        $summary = [];
        $errors = [];

        foreach ($tables as $table) {
            $cursor = OfflineCursor::forTable($gymId, $table);
            $totals = ['inserted' => 0, 'updated' => 0, 'skipped' => 0];

            try {
                // Keep asking while the cloud says there is more, so a hub
                // that has been off for a week catches up in one run rather
                // than one page a minute for a week.
                do {
                    $page = $this->fetchPage($table, $cursor, $chunk);
                    $applied = $this->applier->apply($table, $page['rows'] ?? []);

                    // What the gym pays for comes with its own row. A server
                    // that could not work it out leaves it off, and the last
                    // answer stands.
                    if (array_key_exists('entitlements', $page)) {
                        $this->entitlements->store($gymId, $page['entitlements']);
                    }

                    foreach ($totals as $k => $_) {
                        $totals[$k] += $applied[$k];
                    }

                    $cursor->forceFill([
                        'since_at' => $page['cursor']['since_at'] ?? $cursor->since_at,
                        'since_id' => (int) ($page['cursor']['since_id'] ?? $cursor->since_id),
                        'rows_pulled' => (int) $cursor->rows_pulled + count($page['rows'] ?? []),
                        'last_pulled_at' => now(),
                        'last_error' => null,
                    ])->save();
                } while (($page['has_more'] ?? false) === true);
            } catch (Throwable $e) {
                $errors[$table] = $e->getMessage();
                $cursor->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 1000)])->save();
            }

            $summary[$table] = $totals;
        }

        return ['tables' => $summary, 'errors' => $errors];
    }

    /**
     * Ask for the gym's own row from the start when this PC does not have it.
     *
     * A hub that pulled before the gym row could land has no gym row at all,
     * and its gyms cursor has already moved past it. The cloud only sends a
     * row newer than the cursor, so without this the gym would not come down
     * until somebody next edits it in the cloud. Only the gym's table starts
     * again here: when its row then lands, the applier starts every other
     * table again too, so the members refused for want of it come down. If
     * the row still cannot land, the next pull asks for that one row again
     * rather than for the whole gym every minute.
     */
    private function fetchGymAgainIfMissing(int $gymId): void
    {
        if (DB::table('gyms')->where('id', $gymId)->exists()) {
            return;
        }

        $gymTables = array_keys(array_filter(
            (array) config('offline.mirror', []),
            static fn ($spec) => is_array($spec) && ($spec['scope'] ?? null) === 'id',
        ));

        if ($gymTables === []) {
            return;
        }

        $restarted = OfflineCursor::query()
            ->where('gym_id', $gymId)
            ->whereIn('table_name', $gymTables)
            ->where(fn ($query) => $query->whereNotNull('since_at')->orWhere('since_id', '>', 0))
            ->update(['since_at' => null, 'since_id' => 0]);

        if ($restarted > 0) {
            Log::warning('Offline hub has no row for its gym, so it is fetching it again', [
                'gym_id' => $gymId,
            ]);
        }
    }

    private function fetchPage(string $table, OfflineCursor $cursor, int $chunk): array
    {
        $response = $this->request()->get($this->url('/api/offline/sync/pull'), [
            'table' => $table,
            'limit' => $chunk,
        ] + $cursor->toRequest());

        if (! $response->successful()) {
            throw new RuntimeException(
                $this->messageFrom($response->json(), 'HTTP '.$response->status()),
            );
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw new RuntimeException('The reply was not readable.');
        }

        return $body;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Pushing the outbox up
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Send what happened here, and act on what the cloud says about it.
     *
     * @return array{sent: int, applied: int, duplicate: int, conflict: int, error: int}
     */
    public function push(): array
    {
        $this->assertActivated();

        $gymId = (int) $this->mode->gymId();
        $tally = ['sent' => 0, 'applied' => 0, 'duplicate' => 0, 'conflict' => 0, 'error' => 0];

        $batch = $this->nextBatch($gymId);

        if ($batch === []) {
            return $tally;
        }

        $response = $this->request()->post($this->url('/api/offline/sync/push'), [
            'pending' => OfflineOutboxEntry::query()->where('gym_id', $gymId)->unsent()->count(),
            'events' => array_map(fn (OfflineOutboxEntry $e) => [
                'event_id' => $e->event_id,
                'event_type' => $e->event_type,
                'sequence_no' => (int) $e->sequence_no,
                'stream_key' => $e->stream_key,
                'occurred_at' => $e->occurred_at?->toDateTimeString(),
                'ops' => $e->payload ?? [],
            ], $batch),
        ]);

        if (! $response->successful()) {
            // The whole batch stays. Nothing was acked, so nothing may be
            // dropped — including the items that may well have landed, which
            // is exactly what the duplicate ack is for on the next go.
            //
            // The server turning the whole request away says nothing about
            // any one item, so it never uses up an item's attempts. A server
            // that is ill overnight must not cost the gym the night's visits.
            foreach ($batch as $entry) {
                $this->defer($entry, 'HTTP '.$response->status(), requestRefused: true);
                $tally['error']++;
            }

            return $tally;
        }

        $acks = $response->json('acks');
        $acks = is_array($acks) ? $acks : [];

        foreach ($batch as $entry) {
            $tally['sent']++;
            $ack = $acks[$entry->event_id] ?? null;
            $status = is_array($ack) ? (string) ($ack['status'] ?? '') : '';

            if (! in_array($status, OfflineHubEvent::ACK_STATUSES, true)) {
                $this->defer($entry, 'No answer for this item.');
                $tally['error']++;

                continue;
            }

            $tally[$status]++;

            match ($status) {
                // Done, or already done. Either way it is off our hands.
                OfflineHubEvent::STATUS_APPLIED,
                OfflineHubEvent::STATUS_DUPLICATE => $entry->forceFill([
                    'status' => OfflineOutboxEntry::STATUS_SENT,
                    'ack' => $status,
                    'sent_at' => now(),
                    'last_error' => null,
                ])->save(),

                // Will never work. Stop trying and keep it where the gym can
                // see what was dropped.
                OfflineHubEvent::STATUS_CONFLICT => $entry->forceFill([
                    'status' => OfflineOutboxEntry::STATUS_FAILED,
                    'ack' => $status,
                    'last_error' => is_array($ack) ? ($ack['error'] ?? null) : null,
                ])->save(),

                default => $this->defer($entry, is_array($ack) ? ($ack['error'] ?? null) : null),
            };
        }

        return $tally;
    }

    /**
     * The next items to send, in order, skipping anything whose stream is
     * still stuck.
     *
     * @return array<int, OfflineOutboxEntry>
     */
    private function nextBatch(int $gymId): array
    {
        $blocked = OfflineOutboxEntry::query()->blockedStreams($gymId)->all();

        return OfflineOutboxEntry::query()
            ->where('gym_id', $gymId)
            ->ready()
            ->when($blocked !== [], fn ($q) => $q->where(function ($q2) use ($blocked): void {
                $q2->whereNull('stream_key')->orWhereNotIn('stream_key', $blocked);
            }))
            ->limit((int) config('offline.sync.push_chunk', 100))
            ->get()
            ->all();
    }

    /**
     * Put the items that ran out of attempts back in the queue.
     *
     * Not the ones the server refused outright: it remembers those, and would
     * only give the same answer again.
     */
    public function requeueFailed(): int
    {
        $this->assertActivated();

        return OfflineOutboxEntry::query()
            ->where('gym_id', (int) $this->mode->gymId())
            ->gaveUp()
            ->update([
                'status' => OfflineOutboxEntry::STATUS_PENDING,
                'attempts' => 0,
                'next_attempt_at' => null,
            ]);
    }

    /**
     * Keep it, count the attempt, come back later.
     *
     * When the whole request was refused the item is never given up on, and
     * the count only climbs as far as the longest wait needs. It still has to
     * be above zero, because that is what holds back later items for the same
     * member until this one has gone.
     */
    private function defer(OfflineOutboxEntry $entry, ?string $error, bool $requestRefused = false): void
    {
        $attempts = (int) $entry->attempts;
        $max = (int) config('offline.sync.max_attempts', 25);

        if (! $requestRefused || $attempts < min(OfflineOutboxEntry::attemptsToLongestWait(), $max - 1)) {
            $attempts++;
        }

        $gaveUp = ! $requestRefused && $attempts >= $max;

        $entry->forceFill([
            'attempts' => $attempts,
            'last_error' => $error === null ? null : mb_substr($error, 0, 1000),
            'next_attempt_at' => OfflineOutboxEntry::nextAttemptAfter($attempts),
            'status' => $gaveUp
                ? OfflineOutboxEntry::STATUS_FAILED
                : OfflineOutboxEntry::STATUS_PENDING,
        ])->save();

        if ($gaveUp) {
            Log::warning('Offline outbox item gave up', [
                'event_id' => $entry->event_id,
                'event_type' => $entry->event_type,
                'attempts' => $attempts,
            ]);
        }
    }

    // ─────────────────────────────────────────────────────────────────────

    /** Say hello, and say how much we are holding. */
    public function heartbeat(): bool
    {
        $status = $this->heartbeatStatus();

        return $status !== null && $status >= 200 && $status < 300;
    }

    /**
     * The same hello, keeping what came back: the HTTP status, or null when
     * nothing answered at all.
     *
     * The two are different news for somebody standing in the gym. No answer
     * means the line is down and the PC is doing its job. An answer of 401
     * means the line is fine and the server no longer accepts this PC, which
     * will not fix itself however long anybody waits.
     */
    public function heartbeatStatus(): ?int
    {
        $this->assertActivated();

        $gymId = (int) $this->mode->gymId();

        try {
            return $this->request()->post($this->url('/api/offline/hubs/heartbeat'), [
                'pending' => OfflineOutboxEntry::query()->where('gym_id', $gymId)->unsent()->count(),
                'lan_url' => $this->mode->lanUrl(),
                'app_version' => (string) config('app.version', ''),
            ])->status();
        } catch (Throwable) {
            return null;
        }
    }

    private function request(): PendingRequest
    {
        return Http::acceptJson()
            ->withHeaders([
                'X-Offline-Hub' => (string) $this->mode->hubUuid(),
                'X-Offline-Token' => (string) $this->mode->hubToken(),
            ])
            ->connectTimeout((int) config('offline.sync.connect_timeout', 5))
            ->timeout((int) config('offline.sync.timeout', 30));
    }

    private function url(string $path): string
    {
        return (string) $this->mode->cloudUrl().$path;
    }

    private function assertActivated(): void
    {
        if (! $this->mode->isHub()) {
            throw new RuntimeException('This is not a hub.');
        }

        if (! $this->mode->isActivated()) {
            throw new RuntimeException('This hub has not been activated yet. Run: php artisan offline:activate');
        }
    }

    private function messageFrom(mixed $body, string $fallback): string
    {
        if (is_array($body) && isset($body['message']) && is_string($body['message']) && $body['message'] !== '') {
            return $body['message'];
        }

        return $fallback;
    }
}
