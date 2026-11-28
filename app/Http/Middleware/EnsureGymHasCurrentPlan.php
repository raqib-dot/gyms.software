<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureGymHasCurrentPlan
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user || $user->isSoftwareAdmin()) {
            return $next($request);
        }

        $gym = $user->gym;
        if (!$gym || !$gym->isNoCurrentPlan()) {
            return $next($request);
        }

        $message = 'No active paid plan. Please select a plan in billing to continue.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
            ], 403);
        }

        // Only staff who can open the billing page are sent there; a coach or
        // front desk would just be refused it, so they go to the dashboard.
        return redirect()
            ->route($user->can('manage-settings-hub') ? 'settings.billing' : 'dashboard')
            ->with('error', $message);
    }
}
