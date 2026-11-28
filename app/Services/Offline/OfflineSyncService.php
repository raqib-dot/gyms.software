<?php

declare(strict_types=1);

namespace App\Services\Offline;

use App\Models\OfflineHub;
use App\Models\OfflineHubEvent;
use App\Services\MemberNumberGenerator;
use App\Services\Pos\PosSaleService;
use App\Support\MemberFilePaths;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Taking what a gym did while we could not hear it.
 *
 * The hub never waits for us. It writes what it did into its own MySQL and
 * sends the queue up when it can, so the same item can arrive twice: once from
 * the send that worked but whose reply was lost, once from the retry. Every
 * item carries an event_id the hub made, and that id is claimed in
 * offline_hub_events before any other work happens. The second copy finds the
 * claim and is answered 'duplicate' instead of taking the money again.
 *
 * Four words of the answer are load-bearing, because the hub acts on them:
 *   applied   — done. Drop it from the outbox.
 *   duplicate — already done. Drop it.
 *   conflict  — this will never work. Drop it and tell the gym why.
 *   error     — something went wrong here. Keep it, send it again later.
 *
 * So anything we cannot make sense of — including event types a hub on an old
 * build is still holding — is accepted and dropped rather than refused. One
 * item this server has never heard of must not be able to stop every sale
 * queued behind it from ever arriving.
 *
 * What an event actually is: a list of rows to write, identified by uuid.
 * The hub ran the same code we would have run and already has the result, so
 * we are recording history, not re-deciding it. Re-running the rules here
 * would let a membership that lapsed overnight reject a visit by somebody the
 * gym already let through the door yesterday.
 */
class OfflineSyncService
{
    /** Write this row, matched on uuid. */
    public const OP_UPSERT = 'upsert';

    /**
     * Add to a number. Stock is the case this exists for: two tills selling
     * the same shelf cannot both write an absolute count without one of them
     * losing the other's sale.
     */
    public const OP_ADJUST = 'adjust';

    /** How many numbers from the gym's own sequence to try for a renumbered member. */
    private const MEMBER_NUMBER_ATTEMPTS = 5;

    /**
     * Numbers a hub may move on tables it may not otherwise write.
     *
     * A class's places are the case this exists for. The hub books, cancels,
     * promotes and ticks off attendance, and each of those moves a count on
     * the session. They were dropped here without a word, so the cloud kept
     * selling places the PC had already sold. The session itself is the
     * cloud's (times, capacity, the coach), so a hub may add to these counts
     * and change nothing else on the row.
     *
     * @var array<string, array<int, string>>
     */
    private const ADJUST_ONLY = [
        'class_schedules' => ['booked_count', 'waitlist_count', 'attended_count'],
    ];

    /**
     * The largest step a hub may move an ADJUST_ONLY number by in one op.
     * A booking, a cancellation, a promotion or an attendance each move a
     * count by one, so anything else is not something an honest PC sends.
     */
    private const ADJUST_ONLY_MAX_STEP = 1;

    /**
     * Keys in a kiosk pay-at-reception note that hold the PC's own row ids.
     *
     * The note is plain text, so nothing turns them into this server's ids
     * the way the row's own columns are. Left in, the desk read the PC's plan
     * id as one of ours and moved the member onto a different plan. Without
     * them the till reads the sale's member, membership and order lines,
     * which do cross by uuid.
     */
    private const RECALL_NOTE_LOCAL_IDS = ['customer_id', 'membership_id', 'membership_plan_id', 'items'];

    public function __construct(
        private readonly OfflineMirrorApplier $applier,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $events
     * @return array<string, array{status: string, error: ?string}>
     */
    public function push(OfflineHub $hub, array $events): array
    {
        $acks = [];

        // Streams with an item answered 'error' in this request. The hub
        // holds a member's later items back while an earlier one waits to be
        // sent again, but only between requests. Inside one request a
        // membership would be applied before the registration it belongs to,
        // be answered 'conflict', and never be sent again.
        $heldStreams = [];

        foreach ($events as $event) {
            $eventId = $this->stringOrNull($event['event_id'] ?? null);

            if ($eventId === null) {
                // Nothing to ack against. Skipping it would make the hub
                // retry forever, so this is the one case we answer without an
                // id and let the hub drop it on shape alone.
                continue;
            }

            $streamKey = $this->shortString($event['stream_key'] ?? null, 64);

            if ($streamKey !== null && isset($heldStreams[$streamKey])) {
                // Not claimed and not applied: the hub keeps it and sends it
                // again behind the item it is waiting for.
                $acks[$eventId] = ['status' => OfflineHubEvent::STATUS_ERROR, 'error' => 'The server could not record this yet.'];

                continue;
            }

            $acks[$eventId] = $this->handle($hub, $eventId, $event);

            if ($streamKey !== null && $acks[$eventId]['status'] === OfflineHubEvent::STATUS_ERROR) {
                $heldStreams[$streamKey] = true;
            }
        }

        $hub->forceFill([
            'last_push_at' => now(),
            'last_seen_at' => now(),
        ])->save();

        return $acks;
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array{status: string, error: ?string}
     */
    private function handle(OfflineHub $hub, string $eventId, array $event): array
    {
        $claim = $this->claim($hub, $eventId, $event);

        if ($claim['ack'] !== null) {
            return $claim['ack'];
        }

        /** @var OfflineHubEvent $row */
        $row = $claim['event'];

        try {
            // The claim row is locked for the whole attempt, and the outcome
            // is written in the same transaction as the work. A 'pending' claim
            // looks the same whether its first attempt crashed or is still
            // running: the hub times out after 30 seconds and sends the batch
            // again while the first request carries on here. The lock makes
            // the retry wait for that attempt, and the status read under it
            // says whether the work was done, so counters move once.
            return DB::transaction(function () use ($hub, $event, $row): array {
                $locked = OfflineHubEvent::query()
                    ->withoutGlobalScopes()
                    ->whereKey($row->getKey())
                    ->lockForUpdate()
                    ->first();

                if (! $locked instanceof OfflineHubEvent) {
                    return ['status' => OfflineHubEvent::STATUS_ERROR, 'error' => 'The server could not record this yet.'];
                }

                if ($locked->status === OfflineHubEvent::STATUS_APPLIED) {
                    return ['status' => OfflineHubEvent::STATUS_DUPLICATE, 'error' => null];
                }

                if ($locked->status === OfflineHubEvent::STATUS_CONFLICT) {
                    return ['status' => OfflineHubEvent::STATUS_CONFLICT, 'error' => $locked->error];
                }

                try {
                    // Its own nested transaction, so a conflict undoes the
                    // event's writes but not the status recorded below.
                    $result = $this->applyOps($hub, $event);
                } catch (OfflineConflictException $e) {
                    // Will never work however many times it is sent. Say so once.
                    $locked->forceFill([
                        'status' => OfflineHubEvent::STATUS_CONFLICT,
                        'error' => $e->getMessage(),
                        'processed_at' => now(),
                    ])->save();

                    return ['status' => OfflineHubEvent::STATUS_CONFLICT, 'error' => $e->getMessage()];
                }

                $locked->forceFill([
                    'status' => OfflineHubEvent::STATUS_APPLIED,
                    'error' => null,
                    'result_type' => $result['result_type'],
                    'result_id' => $result['result_id'],
                    'processed_at' => now(),
                ])->save();

                return ['status' => OfflineHubEvent::STATUS_APPLIED, 'error' => null];
            });
        } catch (Throwable $e) {
            Log::warning('Offline hub event failed', [
                'hub' => $hub->uuid,
                'event_id' => $eventId,
                'event_type' => $event['event_type'] ?? null,
                'error' => $e->getMessage(),
            ]);

            try {
                // Only over a claim nobody has finished. If this attempt gave
                // up waiting for another one that then succeeded, writing
                // 'error' over its 'applied' would let the next retry run the
                // event a second time.
                OfflineHubEvent::query()
                    ->withoutGlobalScopes()
                    ->whereKey($row->getKey())
                    ->whereNotIn('status', [OfflineHubEvent::STATUS_APPLIED, OfflineHubEvent::STATUS_CONFLICT])
                    ->update([
                        'status' => OfflineHubEvent::STATUS_ERROR,
                        'error' => mb_substr($e->getMessage(), 0, 2000),
                    ]);
            } catch (Throwable) {
                // The claim is still held elsewhere. The hub keeps the event
                // either way, and the next go reads whatever that attempt left.
            }

            // Deliberately vague to the hub. The hub only needs to know to
            // keep it; the detail is ours and is on the row above.
            return ['status' => OfflineHubEvent::STATUS_ERROR, 'error' => 'The server could not record this yet.'];
        }
    }

    /**
     * Claim the id before doing anything else.
     *
     * The unique index on (gym_id, event_id) is what makes a replay free. The
     * insert either wins the race or loses it, and losing it means somebody
     * already has this event — so we answer with what became of it rather than
     * doing it again.
     *
     * @param  array<string, mixed>  $event
     * @return array{ack: ?array{status: string, error: ?string}, event: ?OfflineHubEvent}
     */
    private function claim(OfflineHub $hub, string $eventId, array $event): array
    {
        try {
            $row = OfflineHubEvent::query()->create([
                'gym_id' => (int) $hub->gym_id,
                'offline_hub_id' => (int) $hub->id,
                'event_id' => $eventId,
                'sequence_no' => (int) ($event['sequence_no'] ?? 0),
                'event_type' => (string) ($event['event_type'] ?? 'unknown'),
                'stream_key' => $this->shortString($event['stream_key'] ?? null, 64),
                'payload' => is_array($event['ops'] ?? null) ? $event['ops'] : null,
                'status' => OfflineHubEvent::STATUS_PENDING,
                'occurred_at' => $this->parseTime($event['occurred_at'] ?? null),
            ]);

            return ['ack' => null, 'event' => $row];
        } catch (QueryException) {
            // Lost the race, or this is the retry.
        }

        $existing = OfflineHubEvent::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $hub->gym_id)
            ->where('event_id', $eventId)
            ->first();

        if (! $existing instanceof OfflineHubEvent) {
            // The insert failed for some other reason. Retryable.
            return [
                'ack' => ['status' => OfflineHubEvent::STATUS_ERROR, 'error' => 'The server could not record this yet.'],
                'event' => null,
            ];
        }

        if ($existing->status === OfflineHubEvent::STATUS_APPLIED) {
            return [
                'ack' => ['status' => OfflineHubEvent::STATUS_DUPLICATE, 'error' => null],
                'event' => null,
            ];
        }

        if ($existing->status === OfflineHubEvent::STATUS_CONFLICT) {
            return [
                'ack' => ['status' => OfflineHubEvent::STATUS_CONFLICT, 'error' => $existing->error],
                'event' => null,
            ];
        }

        // pending or error: we crashed partway, the last go failed, or another
        // request is still working on it. handle() takes the row's lock before
        // doing anything, which waits out the last case and then reads what
        // that request decided.
        return ['ack' => null, 'event' => $existing];
    }

    /**
     * Do the work: a list of row writes, all or nothing.
     *
     * @param  array<string, mixed>  $event
     * @return array{result_type: ?string, result_id: ?int}
     */
    private function applyOps(OfflineHub $hub, array $event): array
    {
        $ops = $event['ops'] ?? null;

        if (! is_array($ops) || $ops === []) {
            // An event carrying nothing to do is not a failure. A hub on a
            // newer build may be telling us about something this server does
            // not model yet; acking it keeps the queue moving.
            return ['result_type' => null, 'result_id' => null];
        }

        $resultType = null;
        $resultId = null;

        DB::transaction(function () use ($hub, $ops, &$resultType, &$resultId): void {
            foreach ($ops as $op) {
                if (! is_array($op)) {
                    continue;
                }

                $table = $this->stringOrNull($op['table'] ?? null);

                if ($table === null || ! $this->mayWrite($table, $op)) {
                    // Not a table a hub may write. Skipped, not refused: a
                    // newer hub naming a table we do not have must not wedge
                    // everything behind it.
                    continue;
                }

                $written = match ((string) ($op['op'] ?? self::OP_UPSERT)) {
                    self::OP_ADJUST => $this->adjust($hub, $table, $op),
                    default => $this->upsert($hub, $table, $op),
                };

                if ($written !== null && $resultType === null) {
                    $resultType = $table;
                    $resultId = $written;
                }
            }
        });

        return ['result_type' => $resultType, 'result_id' => $resultId];
    }

    /**
     * Write one row, matched on uuid, scoped to the hub's gym.
     *
     * gym_id is forced rather than trusted. It is the one field that decides
     * whose data this becomes, and it arrives over the wire from a machine in
     * somebody's gym.
     */
    private function upsert(OfflineHub $hub, string $table, array $op): ?int
    {
        $row = $op['row'] ?? null;

        if (! is_array($row)) {
            return null;
        }

        if (Schema::hasColumn($table, 'gym_id')) {
            $row['gym_id'] = (int) $hub->gym_id;
        }

        if ($table === 'users' && $this->isDeletedHere($hub, $row)) {
            // Deleted here while the PC stood in. The PC's copy does not know,
            // and nothing it sends about the member is kept: a deleted member
            // is not given back a finger or anything else.
            Log::info('Offline push left alone a member who is deleted here', [
                'hub' => $hub->uuid,
                'user_uuid' => $row['uuid'] ?? null,
            ]);

            return null;
        }

        if ($table === 'users') {
            $row = $this->withFreeMemberNumber($hub, $row);
        }

        if ($table === 'users' || $table === 'memberships') {
            $row = $this->withoutOlderLastVisit($hub, $table, $row);
        }

        if ($table === 'users') {
            $row = $this->withoutPhotoMissingHere($hub, $row);
            $row = $this->withoutOlderStamp($hub, $table, $row);
        }

        if ($table === 'transactions') {
            $row = $this->withoutLocalIdsInRecallNote($row);
        }

        $applied = $this->applier->apply($table, [$row], (int) $hub->gym_id);

        if ($applied['skipped'] > 0) {
            throw new OfflineConflictException(
                "A {$table} row could not be written here: it has no id, belongs to another gym, or is a staff account.",
            );
        }

        $match = $this->applier->matchColumn($table);
        $identity = $row[$match] ?? null;

        if ($identity === null) {
            return null;
        }

        $id = DB::table($table)->where($match, $identity)->value('id');

        if ($table === 'check_ins' && is_numeric($id)) {
            $this->moveLastVisitForward((int) $id);
        }

        if ($table === 'users' && is_numeric($id)) {
            $this->markFingerprintUsable($hub, (int) $id, $row);
        }

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * Keep a member's photo pointing at a picture this server has.
     *
     * The PC sends photo_path, not the picture. A member who joined at a
     * kiosk while the PC stood in arrived with a path to a file that only
     * exists on the PC, so staff saw a broken photo and nothing asked the
     * member for a new one. Left out here, a new member has no photo and the
     * kiosk asks for one at their next visit, and a member who already has a
     * photo here keeps it.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function withoutPhotoMissingHere(OfflineHub $hub, array $row): array
    {
        if (! array_key_exists('photo_path', $row) || ! Schema::hasColumn('users', 'photo_path')) {
            return $row;
        }

        $path = $this->stringOrNull($row['photo_path']);

        if ($path === null) {
            return $row;
        }

        $uuid = $this->stringOrNull($row['uuid'] ?? null);
        $current = $uuid === null ? null : DB::table('users')
            ->where('uuid', $uuid)
            ->where('gym_id', (int) $hub->gym_id)
            ->value('photo_path');

        // The path this server already holds: the PC is only repeating it.
        if (is_string($current) && $current === $path) {
            return $row;
        }

        $safePath = MemberFilePaths::memberPhoto($path, (int) $hub->gym_id);

        if ($safePath !== null && Storage::disk('local')->exists($safePath)) {
            return $row;
        }

        unset($row['photo_path'], $row['photo_captured_at']);

        Log::info('Offline push left out a member photo that only exists on the gym PC', [
            'hub' => $hub->uuid,
            'user_uuid' => $uuid,
        ]);

        return $row;
    }

    /**
     * Take the PC's own row ids out of a kiosk pay-at-reception note.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function withoutLocalIdsInRecallNote(array $row): array
    {
        $notes = $row['staff_notes'] ?? null;

        if (($row['source'] ?? null) !== PosSaleService::RECALL_SOURCE || ! is_string($notes) || trim($notes) === '') {
            return $row;
        }

        $payload = json_decode($notes, true);

        if (! is_array($payload) || array_intersect(array_keys($payload), self::RECALL_NOTE_LOCAL_IDS) === []) {
            return $row;
        }

        foreach (self::RECALL_NOTE_LOCAL_IDS as $key) {
            unset($payload[$key]);
        }

        $row['staff_notes'] = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $row;
    }

    /**
     * Let a finger saved on the PC sign the member in here too.
     *
     * Finger sign-in only looks at members with a fingerprint_id. The PC sent
     * a kiosk registration before the finger was saved, so the member arrived
     * with the scans but no fingerprint_id. They were never matched by finger
     * here, and never offered setup again because the scans were already on
     * the row. The scans are what the engine matches, so a member who
     * arrives with them and marked enrolled gets the same kind of id any
     * member of this gym is enrolled under. A PC on an older build still
     * sends rows like that.
     *
     * @param  array<string, mixed>  $row
     */
    private function markFingerprintUsable(OfflineHub $hub, int $userId, array $row): void
    {
        if (! Schema::hasColumn('users', 'fingerprint_id')
            || empty($row['has_biometric_enrolled'])
            || $this->stringOrNull($row['biometric_template'] ?? null) === null
            || $this->stringOrNull($row['fingerprint_id'] ?? null) !== null) {
            return;
        }

        DB::table('users')
            ->where('id', $userId)
            ->where('gym_id', (int) $hub->gym_id)
            ->whereNull('fingerprint_id')
            ->whereNotNull('biometric_template')
            ->update([
                'fingerprint_id' => 'enroll:'.(int) $hub->gym_id.':'.$userId,
                'fingerprint_enrolled_at' => DB::raw('COALESCE(fingerprint_enrolled_at, created_at, CURRENT_TIMESTAMP)'),
            ]);
    }

    /**
     * Record a visit from the PC as the member's latest visit, when it is.
     *
     * A sign-in here sets users.last_check_in_at and the membership's
     * last_check_in_at in CheckInService. A visit from the PC arrives as a
     * plain row, so nothing did, and Reach's "visited in the last 7 days" and
     * "no visits for 14/30 days" segments treated people who trained at a hub
     * gym as if they never came.
     *
     * Only ever forward: the same visit comes again when the member leaves,
     * and visits from a long outage arrive after newer ones from the desk.
     * Straight to the tables, like CheckInService, so a visit does not move
     * updated_at or fire the user observers.
     */
    private function moveLastVisitForward(int $checkInId): void
    {
        $visit = DB::table('check_ins')
            ->where('id', $checkInId)
            ->first(['user_id', 'membership_id', 'status', 'checked_in_at']);

        if ($visit === null || $visit->status !== 'success' || $visit->checked_in_at === null) {
            return;
        }

        foreach (['users' => $visit->user_id, 'memberships' => $visit->membership_id] as $table => $rowId) {
            if (! is_numeric($rowId) || ! Schema::hasColumn($table, 'last_check_in_at')) {
                continue;
            }

            DB::table($table)
                ->where('id', (int) $rowId)
                ->where(function ($query) use ($visit): void {
                    $query->whereNull('last_check_in_at')
                        ->orWhere('last_check_in_at', '<', $visit->checked_in_at);
                })
                ->update(['last_check_in_at' => $visit->checked_in_at]);
        }
    }

    /**
     * Whether the member a users row names is deleted on this server.
     *
     * @param  array<string, mixed>  $row
     */
    private function isDeletedHere(OfflineHub $hub, array $row): bool
    {
        $uuid = $this->stringOrNull($row['uuid'] ?? null);

        if ($uuid === null || ! Schema::hasColumn('users', 'deleted_at')) {
            return false;
        }

        return DB::table('users')
            ->where('uuid', $uuid)
            ->where('gym_id', (int) $hub->gym_id)
            ->whereNotNull('deleted_at')
            ->exists();
    }

    /**
     * Never move a member's updated_at back.
     *
     * The PC stamps a row with its own clock at the moment it changed it,
     * which during an outage can be earlier than a change this server made
     * to the same member since. Written as sent, the stamp went backwards,
     * and a PC that had already fetched past it never fetched this server's
     * change. The later of the two stays.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function withoutOlderStamp(OfflineHub $hub, string $table, array $row): array
    {
        $uuid = $this->stringOrNull($row['uuid'] ?? null);

        if ($uuid === null || ! array_key_exists('updated_at', $row)
            || ! Schema::hasColumn($table, 'updated_at')) {
            return $row;
        }

        $current = $this->parseTime($this->stringOrNull(DB::table($table)
            ->where('uuid', $uuid)
            ->where('gym_id', (int) $hub->gym_id)
            ->value('updated_at')));

        if ($current === null) {
            return $row;
        }

        $incoming = $this->parseTime($row['updated_at']);

        if ($incoming === null || $incoming->lessThan($current)) {
            unset($row['updated_at']);
        }

        return $row;
    }

    /**
     * Keep the later of the two last-visit dates on a member or membership
     * the PC sends whole.
     *
     * A membership renewed at a kiosk goes up with the PC's idea of the last
     * visit. The desk may have signed the member in since, and writing the
     * older date over it would put them back in the "no visits" segments.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function withoutOlderLastVisit(OfflineHub $hub, string $table, array $row): array
    {
        $uuid = $this->stringOrNull($row['uuid'] ?? null);

        if ($uuid === null || ! array_key_exists('last_check_in_at', $row)
            || ! Schema::hasColumn($table, 'last_check_in_at')) {
            return $row;
        }

        $current = $this->parseTime($this->stringOrNull(DB::table($table)
            ->where('uuid', $uuid)
            ->where('gym_id', (int) $hub->gym_id)
            ->value('last_check_in_at')));

        if ($current === null) {
            return $row;
        }

        $incoming = $this->parseTime($row['last_check_in_at']);

        if ($incoming === null || $incoming->lessThan($current)) {
            unset($row['last_check_in_at']);
        }

        return $row;
    }

    /**
     * Give a member from the hub a number nobody here holds.
     *
     * With auto-generated member IDs switched on, the hub and this server
     * each hand out the gym's next number from their own copy of the counter.
     * During an outage both can give out the same one, and users.member_number
     * is unique, so the kiosk registration would be refused as a conflict and
     * every visit and membership queued behind it would fail too. This server
     * decides numbers: a new member gets the next free one here, and an
     * existing member keeps the number they already have here. updated_at is
     * stamped now so the hub's next pull brings the new number down to the PC.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function withFreeMemberNumber(OfflineHub $hub, array $row): array
    {
        $number = $this->stringOrNull($row['member_number'] ?? null);
        $uuid = $this->stringOrNull($row['uuid'] ?? null);

        if ($number === null || $uuid === null || ! Schema::hasColumn('users', 'member_number')) {
            return $row;
        }

        $taken = DB::table('users')
            ->where('member_number', $number)
            ->where('uuid', '!=', $uuid)
            ->exists();

        if (! $taken) {
            return $row;
        }

        if (DB::table('users')->where('uuid', $uuid)->exists()) {
            unset($row['member_number']);
        } else {
            $row['member_number'] = $this->freeMemberNumber((int) $hub->gym_id);

            if ($row['member_number'] === null) {
                Log::warning('Offline push stored a kiosk member with no member number, because every number tried was taken', [
                    'hub' => $hub->uuid,
                    'user_uuid' => $uuid,
                    'hub_number' => $number,
                ]);
            }
        }

        $row['updated_at'] = now()->toDateTimeString();

        Log::info('Offline push renumbered a member whose number was already taken here', [
            'hub' => $hub->uuid,
            'user_uuid' => $uuid,
            'hub_number' => $number,
            'number' => $row['member_number'] ?? null,
        ]);

        return $row;
    }

    /**
     * A member number nobody on this server holds, or null if none turns up.
     *
     * The check is across every gym and includes deleted members, because
     * that is what users.member_number's unique index covers. The gym's own
     * sequence is tried a few times, since each call moves its counter on;
     * then the random format used for gyms without a sequence.
     */
    private function freeMemberNumber(int $gymId): ?string
    {
        $generator = app(MemberNumberGenerator::class);

        for ($attempt = 0; $attempt <= self::MEMBER_NUMBER_ATTEMPTS; $attempt++) {
            // The last try passes no gym, which gives the random format.
            $candidate = $this->stringOrNull($generator->generate(
                $attempt < self::MEMBER_NUMBER_ATTEMPTS ? $gymId : null,
            ));

            if ($candidate !== null && ! DB::table('users')->where('member_number', $candidate)->exists()) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Add to a number on an existing row.
     *
     * Deliberately a delta. The hub sold two off a shelf; so did the front
     * desk while it was offline. Writing an absolute count would throw one of
     * those away, and the count the gym ends up with would depend on which
     * arrived last.
     */
    private function adjust(OfflineHub $hub, string $table, array $op): ?int
    {
        $column = $this->stringOrNull($op['column'] ?? null);
        $identity = $this->stringOrNull($op['uuid'] ?? null);
        $by = $op['by'] ?? null;

        if ($column === null || $identity === null || ! is_numeric($by)) {
            return null;
        }

        if (! Schema::hasColumn($table, $column) || ! Schema::hasColumn($table, 'uuid')) {
            return null;
        }

        $query = DB::table($table)->where('uuid', $identity);

        if (Schema::hasColumn($table, 'gym_id')) {
            $query->where('gym_id', (int) $hub->gym_id);
        }

        $id = (clone $query)->value('id');

        if ($id === null) {
            // The row is not here. That is a real disagreement about the
            // world, not a transient failure, so it is dropped and shown to
            // the gym rather than retried until the hub gives up.
            throw new OfflineConflictException(
                "No {$table} row here matches the one the hub adjusted.",
            );
        }

        $amount = (float) $by;
        $changes = [
            $column => DB::raw(sprintf('%s + (%s)', $column, $amount)),
        ];

        // A place count never goes below nothing. A cancellation of a booking
        // whose place this server never counted would otherwise leave the
        // class with more places than it has.
        if (in_array($column, self::ADJUST_ONLY[$table] ?? [], true)) {
            $changes[$column] = DB::raw(sprintf('GREATEST(%s + (%d), 0)', $column, (int) $by));
        }

        // Stamped so the corrected count goes back down to the hub. A delta
        // usually lands minutes after the hub last fetched this row, and the
        // fetch cursor has often moved past the row's old stamp by then. An
        // unstamped row would stay behind the cursor, and the hub would keep
        // its lower count and could overbook in the next outage.
        if ($column !== 'updated_at' && Schema::hasColumn($table, 'updated_at')) {
            $changes['updated_at'] = now();
        }

        $query->update($changes);

        return (int) $id;
    }

    /**
     * Whether a hub may carry out this op: anything on a table it may write,
     * or a delta on one of the numbers in ADJUST_ONLY.
     *
     * @param  array<string, mixed>  $op
     */
    private function mayWrite(string $table, array $op): bool
    {
        if ($this->isWritable($table)) {
            return true;
        }

        if ((string) ($op['op'] ?? self::OP_UPSERT) !== self::OP_ADJUST
            || ! in_array($this->stringOrNull($op['column'] ?? null), self::ADJUST_ONLY[$table] ?? [], true)
            || ! Schema::hasTable($table)) {
            return false;
        }

        // Whole steps of one place only. A fraction is rounded by the
        // database, and a large step would mark a class full or empty.
        $by = $op['by'] ?? null;
        $step = is_int($by) || is_float($by) || is_string($by)
            ? filter_var($by, FILTER_VALIDATE_INT)
            : false;

        if ($step === false || $step === 0 || abs($step) > self::ADJUST_ONLY_MAX_STEP) {
            Log::warning('Offline push skipped a place count change that is not a single step', [
                'table' => $table,
                'column' => $op['column'] ?? null,
                'uuid' => $op['uuid'] ?? null,
                'by' => $by,
            ]);

            return false;
        }

        return true;
    }

    /**
     * Tables a hub is allowed to write.
     *
     * An allow-list, not a deny-list. The request comes from a PC in a gym,
     * and the difference between the two is whether a new table added next
     * year is writable by default.
     */
    private function isWritable(string $table): bool
    {
        $writable = [
            'check_ins',
            'class_bookings',
            'transactions',
            'transaction_items',
            'payments',
            'users',
            'memberships',
            'webcam_captures',
            'turnstile_events',
            'passes',
            'pass_usages',
            'products',
            'incidents',
            'feedback',
        ];

        return in_array($table, $writable, true) && Schema::hasTable($table);
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function shortString(mixed $value, int $length): ?string
    {
        $value = $this->stringOrNull($value);

        return $value === null ? null : mb_substr($value, 0, $length);
    }

    private function parseTime(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
