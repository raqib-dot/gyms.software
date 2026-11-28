<?php

namespace App\Http\Middleware;

use App\Services\MaintenanceModeService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

class MaintenanceMode
{
    private const BYPASS_QUERY_PARAM = 'maintenance_token';

    private const BYPASS_COOKIE = 'maintenance_bypass';

    private const BYPASS_COOKIE_MINUTES = 120;

    public function __construct(private readonly MaintenanceModeService $maintenance)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $enabled = (bool) config('app.soft_maintenance_mode', false);
        if (! $enabled) {
            return $next($request);
        }

        // Software admins signed in through /admin/login can browse normally.
        if ($this->hasAuthenticatedAdminSession()) {
            return $next($request);
        }

        // Allow auth entrypoints so customers/admins can still sign in.
        if ($this->isAllowedGuestRequest($request)) {
            return $next($request);
        }

        // An owner part-way through onboarding has a half-provisioned gym, so
        // let them finish. This widens nothing on its own: the wizard is still
        // behind auth + owner.onboarding, which turns away anyone who is not an
        // owner mid-onboarding and sends them to the dashboard — where
        // maintenance applies as normal.
        if ($this->isOwnerOnboardingRequest($request)) {
            return $next($request);
        }

        // Signing up is the front half of that same journey, and it strands
        // people the same way: an owner who created an account but has not
        // picked a package yet is left with a gym that cannot be used and
        // cannot be finished. Allowing onboarding without this only rescues
        // the last leg.
        if ($this->isOwnerRegistrationRequest($request)) {
            return $next($request);
        }

        // IPs on the maintenance allowlist can browse normally (when enabled).
        if ($this->isAllowedIp($request)) {
            return $next($request);
        }

        // A valid bypass token (query param once, then cookie) skips the page.
        if ($this->maintenance->bypassCookieValid($request->cookie(self::BYPASS_COOKIE))) {
            return $next($request);
        }

        if ($this->maintenance->bypassTokenValid($request->query(self::BYPASS_QUERY_PARAM))) {
            Cookie::queue(self::BYPASS_COOKIE, (string) $this->maintenance->bypassCookieValue(), self::BYPASS_COOKIE_MINUTES);

            return $next($request);
        }

        $retryAfter = $this->maintenance->retryAfterSeconds();

        // JSON/API-like callers get a JSON 503.
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'success' => false,
                'message' => 'Service temporarily unavailable (maintenance).',
            ], 503)->header('Retry-After', (string) $retryAfter);
        }

        return response()
            ->view('maintenance', ['page' => $this->maintenance->pagePayload()], 503)
            ->header('Retry-After', (string) $retryAfter);
    }

    private function isAllowedIp(Request $request): bool
    {
        try {
            if (! $this->maintenance->allowedIpAccessEnabled()) {
                return false;
            }

            $entries = $this->maintenance->allowedIps();
            $ip = (string) ($request->ip() ?? '');

            return $ip !== '' && $entries !== [] && IpUtils::checkIp($ip, $entries);
        } catch (\Throwable) {
            return false;
        }
    }

    private function hasAuthenticatedAdminSession(): bool
    {
        $user = auth()->guard('admin')->user();
        if ($user === null) {
            return false;
        }

        if (method_exists($user, 'isSoftwareAdmin')) {
            return $user->isSoftwareAdmin();
        }

        return ($user->role ?? null) === 'software_admin';
    }

    private function isOwnerOnboardingRequest(Request $request): bool
    {
        // The wizard bounces an unauthenticated owner to gym.login, so the owner
        // sign-in page has to come with it or onboarding is unreachable. Note
        // this is not covered by the 'login' entry below: that path 404s, owners
        // sign in at /gym/login.
        if ($request->is('gym/login')) {
            return true;
        }

        return $request->is('onboarding') || $request->is('onboarding/*');
    }

    private function isOwnerRegistrationRequest(Request $request): bool
    {
        // Covers the whole owner sign-up wizard: the form, the email OTP calls
        // its JS makes, package selection and Stripe's return leg, and the
        // awaiting-approval page. The kiosk, WebAuthn and admin routes that
        // also contain 'register' sit under their own prefixes, so they are
        // not matched here.
        return $request->is('register') || $request->is('register/*');
    }

    private function isAllowedGuestRequest(Request $request): bool
    {
        // Platform / uptime checks.
        if ($request->is('up')) {
            return true;
        }

        // Auth entrypoints (these must work while maintenance mode is enabled).
        // Note: we intentionally use path-based checks instead of route names so
        // POST /login (which is not named) is still allowed.
        if ($request->is('login')) {
            return true;
        }

        if ($request->is('admin/login')) {
            return true;
        }

        if ($request->is('forgot-password')) {
            return true;
        }

        if ($request->is('reset-password') || $request->is('reset-password/*')) {
            return true;
        }

        if ($request->is('two-factor-challenge')) {
            return true;
        }

        // WebAuthn / Windows Hello guest login endpoints.
        if ($request->is('webauthn/login') || $request->is('webauthn/login/options')) {
            return true;
        }

        // Cluster cross-server auth flow (admin/client nodes).
        if ($request->is('auth/cluster/*')) {
            return true;
        }

        // Kiosk routes are protected by the kiosk.secret route middleware.
        // Allow them through so in-gym kiosks keep working during maintenance.
        if ($request->is('kiosk/*')) {
            return true;
        }

        // Kiosk API endpoints (used by kiosk front-end JS running on kiosk pages).
        // These should remain protected by kiosk secrets / internal validation.
        if ($request->is('api/kiosk/*') || $request->is('api/feedback/kiosk/*')) {
            return true;
        }

        // Keep billing/payment providers working.
        if ($request->is('webhooks/stripe') || $request->is('webhooks/stripe/*') || $request->is('webhooks/twilio/*')) {
            return true;
        }

        return false;
    }
}
