<?php

namespace App\Http\Middleware;

use App\Models\Gym;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureGymBillingCurrency
{
    public function handle(Request $request, Closure $next, string $currency): Response
    {
        $user = $request->user();
        if (!$user) {
            return $next($request);
        }

        if ($user->isSoftwareAdmin()) {
            return $next($request);
        }

        if (!isset($user->gym_id)) {
            return $next($request);
        }

        $gym = Gym::query()->findOrFail((int) $user->gym_id);
        $requiredCurrency = strtoupper(trim($currency));

        if ($gym->resolvedBillingCurrency() === $requiredCurrency) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => "This addon is only available for {$requiredCurrency}-billed gyms.",
            ], 403);
        }

        // Staff without settings.view would only be refused Billing, so, as in
        // EnsureGymHasCurrentPlan, they go to the dashboard instead.
        return redirect()
            ->route($user->can('manage-settings-hub') ? 'settings.billing' : 'dashboard')
            ->with('error', "SMS is currently available only for {$requiredCurrency}-billed gyms.");
    }
}
