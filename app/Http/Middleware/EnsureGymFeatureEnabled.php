<?php

namespace App\Http\Middleware;

use App\Models\Gym;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureGymFeatureEnabled
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        $user = $request->user();
        if (!$user) {
            return $next($request);
        }

        // Software admins bypass all tenant/package restrictions.
        if ($user->isSoftwareAdmin()) {
            return $next($request);
        }

        if (!isset($user->gym_id)) {
            return $next($request);
        }

        $gym = Gym::query()->findOrFail((int) $user->gym_id);

        if ($gym->hasFeature($feature)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => "Your current package does not include: {$feature}.",
            ], 403);
        }

        // Only staff who can open the billing page are sent there; a coach or
        // front desk would just be refused it, so they go to the dashboard.
        return redirect()
            ->route($user->can('manage-settings-hub') ? 'settings.billing' : 'dashboard')
            ->with('error', "Your current package does not include: {$feature}. Please upgrade your plan.");
    }
}
