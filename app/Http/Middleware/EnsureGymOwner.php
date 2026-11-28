<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureGymOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user) {
            return $next($request);
        }

        // Software admins are allowed through for support/debugging.
        if ($user->isSoftwareAdmin()) {
            return $next($request);
        }

        if ($user->isGymOwner()) {
            return $next($request);
        }

        abort(403, 'Gym owner access required.');
    }
}
