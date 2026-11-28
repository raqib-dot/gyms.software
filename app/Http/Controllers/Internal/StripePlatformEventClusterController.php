<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Webhooks\StripeWebhookController;
use App\Models\Gym;
use App\Support\Billing\PlatformGymLocator;
use App\Services\ClusterContext;
use App\Services\GymBillingSyncService;
use App\Services\StripeBillingConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Stripe\Event as StripeEvent;
use Stripe\Stripe;

/**
 * Admin → node: a platform Stripe webhook (a gym's own subscription, its
 * invoices, or SMS credit it paid for) about a gym this node hosts.
 *
 * Stripe sends platform webhooks to the admin node only, so without this a
 * gym hosted here never heard about its renewals, failed payments or a top-up
 * whose owner closed the tab. The admin passes on only the event id. This
 * node reads the event back from Stripe with its own key, so what it writes
 * comes from Stripe, not from the request.
 */
class StripePlatformEventClusterController extends Controller
{
    public function forwarded(
        Request $request,
        StripeBillingConfigService $stripeBillingConfig,
        GymBillingSyncService $billingSync,
    ): JsonResponse {
        // Only the admin node passes events on, so it never takes them back.
        if (app(ClusterContext::class)->role() === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Forwarded Stripe events are for client nodes only.',
            ], 400);
        }

        $validated = $request->validate([
            'event_id' => ['required', 'string', 'max:255', 'starts_with:evt_'],
            'gym_uuid' => ['nullable', 'string', 'max:64'],
        ]);

        $secret = trim((string) ($stripeBillingConfig->resolveConfig()['secret'] ?? ''));
        if ($secret === '') {
            // The admin node tries again later.
            return response()->json([
                'success' => false,
                'message' => 'Stripe is not configured on this node.',
            ], 503);
        }

        $webhooks = app(StripeWebhookController::class);
        Stripe::setApiKey($secret);

        try {
            $event = StripeEvent::retrieve((string) $validated['event_id']);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Could not read the event from Stripe.',
            ], 502);
        }

        $gymUuid = trim((string) ($validated['gym_uuid'] ?? ''));
        // The admin matched the gym by the event or by Stripe's subscription id.
        // The event's own gym uuid still decides when it has one.
        $response = $webhooks->handleForwardedEvent($event, $gymUuid);
        $message = mb_substr((string) $response->getContent(), 0, 240);

        if ($response->getStatusCode() >= 500) {
            // Stripe would have resent it; the admin node's retry does the same.
            return response()->json([
                'success' => false,
                'message' => $message,
            ], 502);
        }

        $this->syncGymToAdmin($gymUuid, $billingSync);

        return response()->json([
            'success' => true,
            'message' => $message,
        ]);
    }

    /**
     * The admin node keeps its own copy of each gym's plan status for its
     * dashboards. It no longer writes that copy from the webhook itself.
     */
    private function syncGymToAdmin(string $gymUuid, GymBillingSyncService $billingSync): void
    {
        if ($gymUuid === '') {
            return;
        }

        try {
            // The same rule the event handlers used: the admin named this gym
            // for this node, so its copy here is the one to report back.
            $gym = PlatformGymLocator::gymPlacedHereByUuid($gymUuid);
            if ($gym instanceof Gym) {
                $billingSync->syncToAdmin($gym);
            }
        } catch (\Throwable $e) {
            Log::warning('Could not send the gym plan to the admin node after a forwarded Stripe event', [
                'gym_uuid' => $gymUuid,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
