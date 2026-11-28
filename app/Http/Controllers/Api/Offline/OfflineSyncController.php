<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Offline;

use App\Http\Controllers\Controller;
use App\Models\OfflineHub;
use App\Services\Offline\OfflineMirrorService;
use App\Services\Offline\OfflineSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The mirror going down and the gym's day coming up.
 *
 * Both sides of this read the gym from the authenticated hub, never from the
 * request. A machine that can prove it is one gym's hub must not be able to
 * ask for another gym's members by naming them, or file another gym's sales.
 */
class OfflineSyncController extends Controller
{
    public function __construct(
        private readonly OfflineMirrorService $mirror,
        private readonly OfflineSyncService $sync,
    ) {}

    /** One page of one table, from wherever the hub says it got to. */
    public function pull(Request $request): JsonResponse
    {
        /** @var OfflineHub $hub */
        $hub = $request->attributes->get('offline_hub');

        $validated = $request->validate([
            'table' => ['required', 'string', 'max:64'],
            'since_at' => ['nullable', 'string', 'max:64'],
            'since_id' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:2000'],
        ]);

        $table = $validated['table'];

        // Only what config names as mirrored. Without this the endpoint would
        // read any table in the database to anybody holding a hub token.
        if (! array_key_exists($table, (array) config('offline.mirror', []))) {
            return new JsonResponse(['message' => 'That is not something a hub mirrors.'], 422);
        }

        $page = $this->mirror->page(
            (int) $hub->gym_id,
            $table,
            [
                'since_at' => $validated['since_at'] ?? null,
                'since_id' => (int) ($validated['since_id'] ?? 0),
            ],
            (int) ($validated['limit'] ?? config('offline.sync.pull_chunk', 500)),
        );

        $hub->forceFill(['last_pull_at' => now()])->save();

        return new JsonResponse($page);
    }

    /** Everything that happened in the gym while we could not hear it. */
    public function push(Request $request): JsonResponse
    {
        /** @var OfflineHub $hub */
        $hub = $request->attributes->get('offline_hub');

        $validated = $request->validate([
            'pending' => ['nullable', 'integer', 'min:0'],
            'events' => ['required', 'array', 'max:500'],
            'events.*.event_id' => ['required', 'string', 'max:64'],
            'events.*.event_type' => ['required', 'string', 'max:64'],
            'events.*.sequence_no' => ['nullable', 'integer', 'min:0'],
            'events.*.stream_key' => ['nullable', 'string', 'max:64'],
            'events.*.occurred_at' => ['nullable', 'string', 'max:64'],
            'events.*.ops' => ['nullable', 'array'],
        ]);

        if (isset($validated['pending'])) {
            $hub->forceFill(['pending_events' => (int) $validated['pending']])->save();
        }

        return new JsonResponse([
            'acks' => $this->sync->push($hub, $validated['events']),
        ]);
    }
}
