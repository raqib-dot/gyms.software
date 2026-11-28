<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Offline;

use App\Http\Controllers\Controller;
use App\Models\OfflineHub;
use App\Services\Offline\OfflineHubActivationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The cloud end of a hub's first connection, and of it saying hello afterwards.
 */
class OfflineHubController extends Controller
{
    public function __construct(
        private readonly OfflineHubActivationService $activation,
    ) {}

    /**
     * Turn an activation code into an identity.
     *
     * Unauthenticated by necessity — the machine calling has nothing to
     * authenticate with yet. What stands in for that is the code: it is
     * single-use, dies after half an hour, and only exists because somebody
     * signed in to the gym's own account pressed a button to make it.
     */
    public function activate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:120'],
            'label' => ['nullable', 'string', 'max:191'],
            'lan_url' => ['nullable', 'string', 'max:191'],
            'app_version' => ['nullable', 'string', 'max:32'],
        ]);

        $result = $this->activation->redeem($validated['code'], $validated);

        if ($result === null) {
            // One message for a wrong code, an expired code and a code that
            // was already used. Telling them apart would let somebody outside
            // the gym learn which guesses were close.
            // Codes are made on the gym's server with
            // `php artisan offline:hub-code`; there is no page for it yet.
            return new JsonResponse([
                'message' => 'That activation code is not valid. A code works once and only for 30 minutes. Ask for a new one.',
            ], 422);
        }

        /** @var OfflineHub $hub */
        $hub = $result['hub'];

        return new JsonResponse([
            'hub_uuid' => $hub->uuid,
            // Said once. Only the hub has it after this reply.
            'token' => $result['token'],
            'gym_id' => (int) $hub->gym_id,
            'gym_name' => $hub->gym?->name,
        ]);
    }

    /** Still here, and still holding this much. */
    public function heartbeat(Request $request): JsonResponse
    {
        /** @var OfflineHub $hub */
        $hub = $request->attributes->get('offline_hub');

        $validated = $request->validate([
            'pending' => ['nullable', 'integer', 'min:0'],
            'lan_url' => ['nullable', 'string', 'max:191'],
            'app_version' => ['nullable', 'string', 'max:32'],
        ]);

        $hub->forceFill(array_filter([
            'pending_events' => isset($validated['pending']) ? (int) $validated['pending'] : null,
            // Handed to every kiosk page as where to send PINs when the line
            // drops, so anything that is not a plain web address is ignored
            // and the last good one stays (see lanUrl()).
            'lan_url' => $this->activation->lanUrl($validated['lan_url'] ?? null),
            'app_version' => $validated['app_version'] ?? null,
        ], static fn ($v) => $v !== null) + ['last_seen_at' => now()])->save();

        return new JsonResponse(['status' => 'ok']);
    }
}
