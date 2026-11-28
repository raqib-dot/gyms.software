<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * When "Enforce Two-Factor Authentication" is enabled in the security
 * settings, software admins who have not finished 2FA enrolment are
 * redirected to the 2FA setup screen before they can use admin pages.
 */
class EnforceTwoFactorEnrollment
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null
            || ! method_exists($user, 'isSoftwareAdmin')
            || ! $user->isSoftwareAdmin()
        ) {
            return $next($request);
        }

        if (! $this->enforcementEnabled()) {
            return $next($request);
        }

        if ($user->two_factor_enabled && $user->two_factor_confirmed_at !== null) {
            return $next($request);
        }

        // Let the enrolment flow itself (and sign-out) through.
        if ($request->routeIs('two-factor.*', 'logout', 'profile.*')) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => false,
                'message' => 'Two-factor authentication is required for software admin accounts. Finish 2FA setup to continue.',
            ], 403);
        }

        return redirect()
            ->route('two-factor.show')
            ->with('warning', 'Two-factor authentication is now required for software admin accounts. Finish setup to continue.');
    }

    private function enforcementEnabled(): bool
    {
        try {
            return filter_var(
                Setting::get('security.two_factor.enforce_software_admins', false),
                FILTER_VALIDATE_BOOLEAN
            );
        } catch (\Throwable) {
            return false;
        }
    }
}
