<?php

namespace App\Http\Middleware;

use App\Models\Gym;
use App\Models\KioskLink;
use App\Models\LoginAttempt;
use App\Models\LoginIpBlock;
use App\Models\User;
use App\Services\AuthFlowLogger;
use App\Support\TenantHostContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opens the till for a POS terminal, and for nothing else.
 *
 * The till at /pos is not in the staff menu. It opens two ways, both from the
 * POS licence on the Terminals page:
 *
 *  - The POS app sends the licence secret in the X-Kiosk-Secret header when
 *    it opens the till.
 *  - The terminal link on the Terminals page carries the same secret as
 *    ?secret=, for a browser on the till computer.
 *
 * A device with nobody signed in is signed in here as the gym's till account,
 * for the till and nothing else. The header or the link only arrives once, so
 * an accepted secret leaves a year-long cookie behind, and a device whose
 * session has run out (or whose cashier pressed Sign out) is signed straight
 * back in from that cookie. That session is marked as a terminal session,
 * which is held to /pos: the account behind it is the owner's, and a tablet
 * on the counter must not be a way into the rest of the staff portal.
 *
 * A staff member who is already signed in and opens the terminal link stays
 * themselves: the session is marked as having opened the till from its link,
 * and sales are recorded against their own account. RequireTillOpenedFromTerminal
 * turns away a signed-in session that has done neither.
 *
 * Revoking or rotating the licence ends all of it: the cookie, the terminal
 * session and the opened-from-link mark are each checked against the link's
 * current secret.
 */
class SignInPosTerminal
{
    public const SESSION_KEY = 'pos_terminal.link_id';

    /**
     * Set on a staff member's own session once they open the till from its
     * terminal link: ['id' => link id, 'secret_hash' => the secret it carried].
     */
    public const OPENED_KEY = 'pos_terminal.opened_link';

    private const SECRET_HEADER = 'X-Kiosk-Secret';

    private const SECRET_QUERY = 'secret';

    private const COOKIE = 'pos_terminal_auth';

    private const GUARD = 'web';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        if (Auth::guard(self::GUARD)->check()) {
            if ((int) $request->session()->get(self::SESSION_KEY, 0) > 0) {
                return $this->holdTerminalSessionToTheTill($request, $next);
            }

            return $this->openTillForSignedInStaff($request, $next);
        }

        if (! $request->isMethod('GET') || ! ($this->isTillPath($request) || $this->isSignInPath($request))) {
            return $next($request);
        }

        $link = $this->linkFromRequest($request);
        if ($link === null) {
            return $next($request);
        }

        $user = $this->tillAccountFor($link);
        if ($user === null) {
            return $next($request);
        }

        // A blocked address is signed straight back out by auth.ip_block on
        // the till's own route, and this would sign it in again, round and
        // round. Every other way of signing in refuses a blocked address too,
        // so the tablet gets the ordinary sign-in page and its message.
        $clientIp = LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip();
        if (LoginIpBlock::activeForIpAndRole($clientIp, is_string($user->role) ? $user->role : null) !== null) {
            return $next($request);
        }

        Auth::guard(self::GUARD)->login($user);
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, (int) $link->id);

        AuthFlowLogger::log('auth.pos_terminal.signed_in', [
            'kiosk_link_id' => (int) $link->id,
            'gym_id' => (int) $link->gym_id,
            'user_id' => (int) $user->id,
        ], 'info', $request);

        Cookie::queue($this->cookieFor($link, $request));

        // Tenant scope has already run for this request as a guest, so the
        // till is opened on a fresh one rather than rendered here. The secret
        // is dropped from the address on the way: it is in the session now.
        return redirect()->to($this->isTillPath($request) ? $this->urlWithoutSecret($request) : url('/pos'));
    }

    /**
     * Whether this session may open the till: it is a paired terminal, or a
     * staff member opened the till from its terminal link and that link is
     * still good.
     */
    public function tillOpenedBy(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        // A terminal session was checked against its link in handle().
        if ((int) $request->session()->get(self::SESSION_KEY, 0) > 0) {
            return true;
        }

        return $this->openedLinkFor($request) !== null;
    }

    /**
     * The terminal link a signed-in staff member opened the till from, if it
     * is still usable and its secret has not been rotated since.
     */
    private function openedLinkFor(Request $request): ?KioskLink
    {
        $opened = $request->session()->get(self::OPENED_KEY);
        if (! is_array($opened)) {
            return null;
        }

        $link = KioskLink::query()->withoutGlobalScopes()->find((int) ($opened['id'] ?? 0));
        if (! $this->linkIsUsable($link, $request)) {
            return null;
        }

        $expected = (string) ($link->secret_hash ?? '');

        return $expected !== '' && hash_equals($expected, (string) ($opened['secret_hash'] ?? '')) ? $link : null;
    }

    /**
     * A signed-in staff member opening the terminal link. They keep their own
     * account; the session is only marked as having come through the link.
     */
    private function openTillForSignedInStaff(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('GET') || ! $this->isTillPath($request)) {
            return $next($request);
        }

        $secret = $request->query(self::SECRET_QUERY);
        if (! is_string($secret) || trim($secret) === '') {
            return $next($request);
        }

        $link = KioskLink::resolveSecret($secret);
        if (! $this->linkIsUsable($link, $request)) {
            return $next($request);
        }

        // Another gym's licence does not open this gym's till, whoever holds it.
        $user = Auth::guard(self::GUARD)->user();
        if (! $user instanceof User || (! $user->isSoftwareAdmin() && (int) $user->gym_id !== (int) $link->gym_id)) {
            return $next($request);
        }

        $request->session()->put(self::OPENED_KEY, [
            'id' => (int) $link->id,
            'secret_hash' => (string) ($link->secret_hash ?? ''),
        ]);

        AuthFlowLogger::log('auth.pos_terminal.opened_by_staff', [
            'kiosk_link_id' => (int) $link->id,
            'gym_id' => (int) $link->gym_id,
            'user_id' => (int) $user->id,
        ], 'info', $request);

        return redirect()->to($this->urlWithoutSecret($request));
    }

    private function holdTerminalSessionToTheTill(Request $request, Closure $next): Response
    {
        $linkId = (int) $request->session()->get(self::SESSION_KEY, 0);

        $link = KioskLink::query()->withoutGlobalScopes()->find($linkId);
        if (! $this->linkIsUsable($link, $request)) {
            Auth::guard(self::GUARD)->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Cookie::queue(Cookie::forget(self::COOKIE));

            return redirect()->to(url('/pos'));
        }

        if ($this->isTillPath($request) || $request->is('logout')) {
            return $next($request);
        }

        if ($request->isMethod('GET') && ! $request->expectsJson()) {
            return redirect()->to(url('/pos'));
        }

        abort(403, 'This tablet is signed in for the till only.');
    }

    private function linkFromRequest(Request $request): ?KioskLink
    {
        $secret = $request->header(self::SECRET_HEADER);
        if (! (is_string($secret) && trim($secret) !== '') && $this->isTillPath($request)) {
            // The terminal link from the Terminals page carries the secret.
            $secret = $request->query(self::SECRET_QUERY);
        }

        if (is_string($secret) && trim($secret) !== '') {
            $link = KioskLink::resolveSecret($secret);

            return $this->linkIsUsable($link, $request) ? $link : null;
        }

        $cookie = $request->cookie(self::COOKIE);
        if (! is_string($cookie) || $cookie === '') {
            return null;
        }

        $data = json_decode($cookie, true);
        if (! is_array($data)) {
            return null;
        }

        $link = KioskLink::query()->withoutGlobalScopes()->find((int) ($data['id'] ?? 0));
        if (! $this->linkIsUsable($link, $request)) {
            return null;
        }

        $expected = (string) ($link->secret_hash ?? '');

        return $expected !== '' && hash_equals($expected, (string) ($data['secret_hash'] ?? '')) ? $link : null;
    }

    private function linkIsUsable(?KioskLink $link, Request $request): bool
    {
        if ($link === null || $link->type !== KioskLink::TYPE_POS || $link->revoked_at !== null) {
            return false;
        }

        $gym = Gym::query()->find((int) $link->gym_id);
        if (! $gym instanceof Gym || ! $gym->allowsKioskLinkType(KioskLink::TYPE_POS)) {
            return false;
        }

        // A secret opens its own gym's till, on its own gym's address.
        $host = app()->bound(TenantHostContext::class) ? app(TenantHostContext::class) : null;
        if ($host instanceof TenantHostContext && $host->isTenantHost()) {
            return (int) $host->gym->id === (int) $gym->id;
        }

        return true;
    }

    /**
     * The account the tablet works the till as: the one picked for this
     * terminal if there is one, otherwise the gym's first owner.
     *
     * Pick a front desk account for a tablet cashiers use. The till's shift
     * keypad asks for the signed-in account's own till PIN, and an owner's or
     * manager's PIN is also the one that approves discounts and refunds on
     * every till. The till hides "Open shift" on a paired tablet signed in as
     * an owner or manager (PosRegisterPagePayload, data-pos-terminal-session)
     * so cashiers are never asked for it.
     *
     * Only an account the next request can actually work as is picked. The
     * session loads the user through the soft-delete scope, so a deleted
     * owner would be signed in, come back as a guest, and be signed in again
     * forever, with the sign-in page caught in the same loop. An account that
     * has to change its password first is sent to the profile page, which a
     * till session is held away from, so that loops too. With nobody left the
     * tablet gets the sign-in page and a cashier signs in by hand.
     */
    private function tillAccountFor(KioskLink $link): ?User
    {
        $settings = is_array($link->settings ?? null) ? $link->settings : [];
        $pickedId = (int) ($settings['pos_user_id'] ?? 0);

        // Only the tenant scope is lifted (the link names the gym); the
        // soft-delete scope stays, so a deleted owner is never picked.
        $candidates = User::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $link->gym_id)
            ->where(function ($query) use ($pickedId) {
                $query->where('role', User::ROLE_GYM_OWNER);
                if ($pickedId > 0) {
                    $query->orWhere('id', $pickedId);
                }
            })
            ->orderBy('id')
            ->get()
            ->filter(fn (User $user): bool => $user->is_active !== false
                && ! (bool) ($user->must_change_password ?? false)
                && $user->isStaff()
                && $user->hasDashboardCapability('finance.process'));

        return $candidates->firstWhere('id', $pickedId) ?? $candidates->first();
    }

    private function cookieFor(KioskLink $link, Request $request): \Symfony\Component\HttpFoundation\Cookie
    {
        return Cookie::make(
            self::COOKIE,
            json_encode([
                'id' => (int) $link->id,
                'secret_hash' => (string) ($link->secret_hash ?? ''),
            ], JSON_THROW_ON_ERROR),
            60 * 24 * 365,
            '/',
            null,
            (bool) config('session.secure', false) || $request->isSecure(),
            true,
            false,
            'lax'
        );
    }

    /**
     * The address the request came in on, without the secret. The rest of the
     * query survives: a renewal link's membership id has to reach the till.
     */
    private function urlWithoutSecret(Request $request): string
    {
        $query = $request->query();
        unset($query[self::SECRET_QUERY]);

        return $request->url().($query !== [] ? '?'.http_build_query($query) : '');
    }

    private function isTillPath(Request $request): bool
    {
        return $request->is('pos') || $request->is('pos/*');
    }

    private function isSignInPath(Request $request): bool
    {
        return $request->is('gym/login') || $request->is('login');
    }
}
