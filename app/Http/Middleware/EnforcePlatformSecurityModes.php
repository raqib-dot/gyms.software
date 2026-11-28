<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces the two platform-wide emergency modes managed from
 * Software Admin → System Settings → Security:
 *
 * - Emergency lockdown: only software admins and the auth entrypoints they
 *   need to sign in stay reachable. Everything else (including kiosks and
 *   payment webhooks) returns 503.
 * - Read-only mode: signed-in users who are not software admins can browse,
 *   but every state-changing request is refused.
 *
 * Runs after StartSession so auth()->check() works (same placement as
 * MaintenanceMode).
 */
class EnforcePlatformSecurityModes
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->lockdownEnabled()) {
            $response = $this->enforceLockdown($request, $next);
            if ($response !== null) {
                return $response;
            }
        }

        if ($this->readOnlyEnabled() && ! $this->isAllowedDuringReadOnly($request)) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'The platform is in read-only mode. Changes are temporarily disabled.',
                ], 503);
            }

            return redirect()
                ->back()
                ->with('error', 'The platform is in read-only mode. Changes are temporarily disabled.');
        }

        return $next($request);
    }

    private function enforceLockdown(Request $request, Closure $next): ?Response
    {
        if ($this->isSoftwareAdmin()) {
            return null;
        }

        if ($this->isLockdownAuthEntrypoint($request)) {
            return null;
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'success' => false,
                'message' => 'Service temporarily unavailable.',
            ], 503);
        }

        return response()
            ->view('maintenance', [], 503)
            ->header('Retry-After', '600');
    }

    private function isLockdownAuthEntrypoint(Request $request): bool
    {
        // Uptime probe.
        if ($request->is('up')) {
            return true;
        }

        // Software admins must still be able to sign in during a lockdown.
        // This is the authorised recovery path.
        foreach ([
            'login',
            'admin/login',
            'logout',
            'two-factor-challenge',
            'webauthn/login',
            'webauthn/login/options',
            'forgot-password',
            'reset-password',
            'reset-password/*',
            'auth/cluster/*',
        ] as $pattern) {
            if ($request->is($pattern)) {
                return true;
            }
        }

        return false;
    }

    private function isAllowedDuringReadOnly(Request $request): bool
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return true;
        }

        if ($this->isSoftwareAdmin()) {
            return true;
        }

        // Users must still be able to authenticate and leave.
        foreach ([
            'gym/login',
            'member/login',
            'admin/login',
            'logout',
            'two-factor-challenge',
            'webauthn/login',
            'webauthn/login/options',
            'forgot-password',
            'reset-password',
            'reset-password/*',
            'auth/cluster/*',
        ] as $pattern) {
            if ($request->is($pattern)) {
                return true;
            }
        }

        return false;
    }

    private function isSoftwareAdmin(): bool
    {
        foreach (['admin', 'web'] as $guard) {
            $user = auth()->guard($guard)->user();
            if ($user === null) {
                continue;
            }

            if (method_exists($user, 'isSoftwareAdmin') && $user->isSoftwareAdmin()) {
                return true;
            }
        }

        return false;
    }

    private function lockdownEnabled(): bool
    {
        return $this->settingBool('security.emergency.lockdown');
    }

    private function readOnlyEnabled(): bool
    {
        return $this->settingBool('security.emergency.read_only');
    }

    private function settingBool(string $key): bool
    {
        try {
            return filter_var(Setting::get($key, false), FILTER_VALIDATE_BOOLEAN);
        } catch (\Throwable) {
            // Settings table unavailable (e.g. during migration) — fail open.
            return false;
        }
    }
}
