<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOwnerOnboardingStatus
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user || !$user->isGymOwner()) {
            abort(403);
        }

        if (!$user->isOnboarding()) {
            return redirect()->route('dashboard');
        }

        return $next($request);
    }
}

