<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Models\KioskLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Checks the PIN a gym owner types into a kiosk tablet's hidden admin menu.
 *
 * The tablet asks its own gym's address, like its update check, and proves
 * which gym it belongs to with the licence secret it was linked with. The PIN
 * itself is the gym's kiosk admin PIN, set on the Terminals page. Only a yes
 * or no comes back; what the menu then does (signing the tablet out) happens
 * on the tablet.
 */
class KioskAdminPinController extends Controller
{
    private const SECRET_HEADER = 'X-Kiosk-Secret';

    private const MAX_ATTEMPTS = 5;

    private const LOCKOUT_SECONDS = 900;

    public function verify(Request $request): JsonResponse
    {
        $secret = $request->header(self::SECRET_HEADER);
        $link = is_string($secret) ? KioskLink::resolveSecret($secret) : null;
        $gym = $link ? Gym::query()->find((int) $link->gym_id) : null;

        if (! $gym instanceof Gym) {
            return response()->json([
                'success' => false,
                'error' => 'not_linked',
                'message' => 'This tablet is not linked to a gym.',
            ], 401);
        }

        $validated = $request->validate([
            'pin' => ['required', 'string', 'max:32'],
        ]);

        $hash = (string) ($gym->kiosk_admin_pin_hash ?? '');
        if ($hash === '') {
            return response()->json([
                'success' => false,
                'error' => 'no_pin',
                'message' => 'No kiosk admin PIN is set. Set one in Settings, Terminals.',
            ], 409);
        }

        // Counted per tablet, so one tablet being guessed at does not lock the
        // owner out of the others, and per PIN, so an owner who sets a new PIN
        // on the Terminals page can use it straight away on a locked-out tablet.
        $throttleKey = 'kiosk-admin-pin:'.(int) $link->id.':'.substr(sha1($hash), 0, 16);
        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($throttleKey) / 60));

            return response()->json([
                'success' => false,
                'error' => 'locked_out',
                'message' => "Too many wrong PINs. Try again in {$minutes} minute".($minutes === 1 ? '' : 's').'.',
            ], 429);
        }

        if (! Hash::check((string) $validated['pin'], $hash)) {
            RateLimiter::hit($throttleKey, self::LOCKOUT_SECONDS);

            return response()->json([
                'success' => false,
                'error' => 'invalid_pin',
                'message' => 'That PIN was not recognised.',
                'attempts_remaining' => max(0, self::MAX_ATTEMPTS - RateLimiter::attempts($throttleKey)),
            ], 401);
        }

        RateLimiter::clear($throttleKey);

        return response()->json(['success' => true]);
    }
}
