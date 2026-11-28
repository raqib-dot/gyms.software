<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesPosContext;
use App\Models\PosOfflineEvent;
use App\Services\Pos\PosSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Keeping a till that lost the network in step with the server.
 *
 * Three things happen here.
 *
 *   bootstrap  the whole catalogue, so the till can keep selling with nothing
 *              to ask. Sent on every boot.
 *   sync       the till's queue coming up, and the answer to each item in it.
 *              This is where CASH SALES arrive — the till does not post them
 *              anywhere else — so this is a money path, not plumbing.
 *   pull       what changed here while the till was away.
 *
 * The queue is idempotent by design: every item carries an id the device made,
 * that id is claimed in pos_offline_events before any other work, and a second
 * copy of the same item is answered 'duplicate' instead of being rung up
 * again. See App\Services\Pos\PosSyncService for the detail.
 */
class PosSyncController extends Controller
{
    use ResolvesPosContext;

    /** More than a till would ever hold in one flush. */
    private const MAX_EVENTS_PER_FLUSH = 100;

    public function __construct(private readonly PosSyncService $sync) {}

    /**
     * The snapshot the till wakes up with.
     *
     * The till sends the cursor it already has, but the answer is always the
     * full catalogue: the register replaces its whole product list with what
     * comes back, so a partial answer would empty the grid.
     */
    public function bootstrap(Request $request, int|string $register): JsonResponse
    {
        $this->authorize('process-epos');

        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        $staff = $request->user();

        if (! $staff || ! $this->canUseRegister($staff, $till)) {
            return $this->posFail('You are not set up to work on this till. Ask an owner to add you to it.', 403);
        }

        $validated = $request->validate([
            'client' => ['nullable', 'string', 'max:64'],
            'device_id' => ['nullable', 'string', 'max:64'],
            'device_label' => ['nullable', 'string', 'max:191'],
            'last_cursor' => ['nullable', 'integer', 'min:0'],
        ]);

        $this->sync->rememberDevice($gym, $till, [
            'client' => (string) ($validated['client'] ?? ''),
            'device_id' => (string) ($validated['device_id'] ?? ''),
            'label' => $validated['device_label'] ?? null,
            // How far behind this device is is not known here — the next
            // flush says so, and it is never more than 45 seconds away — so
            // whatever it was last time is left alone.
        ]);

        return $this->posOk([
            'snapshot' => $this->sync->snapshot($gym, $till),
        ]);
    }

    /**
     * Whether what the till sells has changed since it last fetched it.
     *
     * Asked every few seconds by every open till, so it answers with one short
     * stamp and writes nothing. The till fetches the snapshot again only when
     * the stamp is not the one it is holding.
     */
    public function catalogVersion(Request $request, int|string $register): JsonResponse
    {
        $this->authorize('process-epos');

        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        $staff = $request->user();

        if (! $staff || ! $this->canUseRegister($staff, $till)) {
            return $this->posFail('You are not set up to work on this till. Ask an owner to add you to it.', 403);
        }

        return $this->posOk([
            'catalog_version' => $this->sync->catalogVersion($gym),
        ]);
    }

    /**
     * The till's queue, flushed.
     *
     * An empty batch is the 45-second heartbeat: the till is telling us it is
     * still there and how much it is still holding.
     */
    public function sync(Request $request, int|string $register): JsonResponse
    {
        $this->authorize('process-epos');

        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        $staff = $request->user();

        if (! $staff || ! $this->canUseRegister($staff, $till)) {
            return $this->posFail('You are not set up to work on this till. Ask an owner to add you to it.', 403);
        }

        // Only the envelope is checked here. Each queued item's payload is
        // validated by whatever handles that item — the sale payload goes
        // through PosSaleService::tillRules() — so nothing is stripped on the
        // way in and a sale cannot lose a field to a rule set written for a
        // different shape.
        $validated = $request->validate([
            'client' => ['nullable', 'string', 'max:64'],
            'device_id' => ['nullable', 'string', 'max:64'],
            'pending_outbox_count' => ['nullable', 'integer', 'min:0'],
            'events' => ['nullable', 'array', 'max:'.self::MAX_EVENTS_PER_FLUSH],
            'events.*' => ['array'],
        ], [
            'events.max' => 'That is too many queued items to send at once. The till will send them in smaller batches.',
        ]);

        $device = $this->sync->rememberDevice($gym, $till, [
            'client' => (string) ($validated['client'] ?? ''),
            'device_id' => (string) ($validated['device_id'] ?? ''),
        ]);

        $events = array_values(array_filter(
            (array) $request->input('events', []),
            static fn ($event): bool => is_array($event)
        ));

        // The device numbers its own queue. Apply them in that order so a
        // parked bill is settled after the lines that went on it.
        usort($events, static fn (array $a, array $b): int => ((int) ($a['sequence_no'] ?? 0)) <=> ((int) ($b['sequence_no'] ?? 0)));

        $options = [
            'can_discount' => $this->canDiscount($staff, $till),
            'session' => $this->openShift($till),
            // What the till's clock read as it sent this batch. A queued sale
            // says when it was rung up by that same clock, so the two together
            // tell us when that was by ours. Older tills do not send it.
            'client_sent_at' => is_string($request->input('sent_at')) ? (string) $request->input('sent_at') : null,
        ];

        $acks = [];
        $hadError = false;

        foreach ($events as $event) {
            try {
                $ack = $this->sync->applyEvent($gym, $till, $staff, $device, $event, $options);
            } catch (\Throwable $e) {
                // Nothing that happens to one queued item may stop the rest of
                // the queue arriving, so this answers for it and moves on.
                Log::error('POS sync could not handle a queued item.', [
                    'gym_id' => (int) $gym->id,
                    'pos_register_id' => (int) $till->id,
                    'event_id' => (string) ($event['event_id'] ?? ''),
                    'event_type' => (string) ($event['event_type'] ?? ''),
                    'exception' => $e->getMessage(),
                ]);

                $ack = [
                    'event_id' => (string) ($event['event_id'] ?? ''),
                    'status' => PosOfflineEvent::STATUS_ERROR,
                    'error' => 'That could not be saved just now. The till will send it again.',
                ];
            }

            if (($ack['status'] ?? '') === PosOfflineEvent::STATUS_ERROR) {
                $hadError = true;
            }

            $acks[] = $ack;
        }

        // Capped rather than refused: a count too big for the column failed
        // the save below, after the queue was applied, and the till got no
        // acknowledgements.
        $pending = min(1000000, max(0, (int) ($validated['pending_outbox_count'] ?? 0)));

        // last_seen_at was already stamped above. A till that is up to date
        // heartbeats every 45 seconds all day, so this writes only when
        // something about the device has actually changed.
        $device->forceFill([
            'pending_outbox_count' => $pending,
            'sync_status' => $this->sync->deviceStatusFor($pending, $hadError),
        ]);

        if ($device->isDirty()) {
            $device->save();
        }

        return $this->posOk([
            'acks' => $acks,
            'next_cursor' => $this->sync->cursor(),
        ]);
    }

    /**
     * What changed here while the till was away.
     */
    public function pull(Request $request, int|string $register): JsonResponse
    {
        $this->authorize('process-epos');

        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        $staff = $request->user();

        if (! $staff || ! $this->canUseRegister($staff, $till)) {
            return $this->posFail('You are not set up to work on this till. Ask an owner to add you to it.', 403);
        }

        $validated = $request->validate([
            'client' => ['nullable', 'string', 'max:64'],
            'device_id' => ['nullable', 'string', 'max:64'],
            'cursor' => ['nullable', 'integer', 'min:0'],
        ]);

        $this->sync->rememberDevice($gym, $till, [
            'client' => (string) ($validated['client'] ?? ''),
            'device_id' => (string) ($validated['device_id'] ?? ''),
        ]);

        return $this->posOk([
            'changes' => $this->sync->changesSince($gym, $till, (int) ($validated['cursor'] ?? 0)),
            'next_cursor' => $this->sync->cursor(),
        ]);
    }
}
