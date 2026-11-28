<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePreOnboardingRegistration
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user || !$user->isGymOwner()) {
            abort(403);
        }

        if ($user->isOnboarding()) {
            return redirect()->route('owner.onboarding.show');
        }

        if ($user->isPreOnboarding() && $user->hasCompletedOnboardingCheckout()) {
            if ($request->routeIs('register.awaiting-approval')) {
                return $next($request);
            }

            return redirect()->route('register.awaiting-approval');
        }

        if (!$user->isPreOnboarding()) {
            return redirect()->route('dashboard');
        }

        if (!$user->hasVerifiedRegistrationEmail()) {
            abort(403, 'Registration onboarding access is restricted.');
        }

        return $next($request);
    }
}
