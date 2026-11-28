<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Offline\OfflineHubActivationService;
use App\Services\Offline\OfflinePinWire;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Proving a request really is the PC in the gym it claims to be.
 *
 * A hub carries a uuid and a token on every call. The token is checked against
 * the stored hash each time rather than trusted once at activation, because
 * the thing this protects is a gym's entire membership list and the point of
 * revoking a stolen PC is that it stops working immediately.
 *
 * The gym is taken from the hub row, never from the request. A machine that
 * can prove it is one gym's hub must not be able to ask for another gym's
 * members by naming them.
 */
class AuthenticateOfflineHub
{
    public function __construct(
        private readonly OfflineHubActivationService $activation,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $hub = $this->activation->authenticate(
            $request->header('X-Offline-Hub'),
            $request->header('X-Offline-Token'),
        );

        if ($hub === null) {
            return new JsonResponse([
                'message' => 'This machine is not signed in to a gym.',
            ], 401);
        }

        $hub->forceFill(['last_seen_at' => now()])->save();

        // Everything downstream reads the gym from here, so nothing has to
        // take a gym id off the wire and remember to check it.
        $request->attributes->set('offline_hub', $hub);

        // Both ends seal PINs for the trip with a key made from this token.
        // Only its hash is stored here, so this request is the one place the
        // server has it.
        $request->attributes->set(OfflinePinWire::REQUEST_TOKEN, (string) $request->header('X-Offline-Token'));

        return $next($request);
    }
}
