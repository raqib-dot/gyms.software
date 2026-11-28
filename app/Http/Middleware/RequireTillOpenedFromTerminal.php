<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the till page to the two ways in: the POS app, and the terminal link
 * on the Terminals page.
 *
 * The till is not in the staff menu. A signed-in staff member who types /pos,
 * or follows an old bookmark, has not come through either, so they are sent
 * to the Terminals page for the link if they can see it, and told to ask for
 * it if they cannot. SignInPosTerminal is what marks a session as having come
 * through the app or the link, and checks that mark against the licence.
 */
class RequireTillOpenedFromTerminal
{
    public function __construct(private readonly SignInPosTerminal $terminalSignIn)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->terminalSignIn->tillOpenedBy($request)) {
            return $next($request);
        }

        $user = $request->user();
        if ($user !== null && method_exists($user, 'canManageGym') && $user->canManageGym()) {
            return redirect()
                ->route('settings.kiosk.links.index')
                ->with('error', 'The till is not in the menu. Open it from the POS terminal link on this page, or from the POS app.');
        }

        abort(403, 'The till opens from its terminal link or the POS app. Ask the gym owner for the link.');
    }
}
