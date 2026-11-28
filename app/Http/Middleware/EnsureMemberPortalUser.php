<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMemberPortalUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->isMember()) {
            return $next($request);
        }

        if ($user?->isSoftwareAdmin()) {
            return redirect()->route('dashboard');
        }

        return redirect()->route('gym.dashboard');
    }
}
