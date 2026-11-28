<?php

namespace App\Http\Middleware;

use App\Models\GymInvitation;
use App\Services\SignupAvailabilityService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Closes the gym self-signup wizard while new signups are switched off in
 * Settings → System Settings → Maintenance.
 *
 * Hiding the buttons on the marketing pages is not enough on its own: the
 * /register URL gets bookmarked, shared and linked from old emails, so the
 * wizard itself has to refuse.
 */
class EnsureSignupsOpen
{
    public function __construct(private readonly SignupAvailabilityService $signups)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->signups->isOpen() || $this->invitedThrough($request)) {
            return $next($request);
        }

        $message = $this->signups->closedMessage();

        // The wizard's OTP and detail steps post as JSON, so they need the
        // message back as JSON rather than a full page.
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        return response()->view('registration-closed', ['message' => $message], 403);
    }

    /**
     * Someone who opened an admin's invitation link signs up as normal, but
     * only with the address the invitation went to. Any other address in
     * the same session meets the closed page like everyone else.
     */
    private function invitedThrough(Request $request): bool
    {
        $invitation = GymInvitation::usableFromSession($request);
        if (! $invitation) {
            return false;
        }

        $email = $request->input('email');

        return $email === null || $invitation->matchesEmail((string) $email);
    }
}
