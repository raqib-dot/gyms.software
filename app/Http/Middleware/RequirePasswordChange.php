<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user || !((bool) ($user->must_change_password ?? false))) {
            return $next($request);
        }

        if ($this->isAllowedRoute($request)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            abort(403, 'Password change required.');
        }

        return redirect()
            ->route($this->resolveTargetRoute($user))
            ->with('warning', 'Please change your password before continuing.');
    }

    private function isAllowedRoute(Request $request): bool
    {
        return $request->routeIs(
            'logout',
            'password.update',
            'password.confirm',
            'verification.notice',
            'verification.verify',
            'verification.send',
            'profile.index',
            'profile.password',
            'member.profile',
            'member.profile.*',
            'two-factor.*',
            'webauthn.*',
            'cluster.auth.*'
        );
    }

    private function resolveTargetRoute(object $user): string
    {
        if (
            method_exists($user, 'isMember')
            && $user->isMember()
            && \Route::has('member.profile')
        ) {
            return 'member.profile';
        }

        return 'profile.index';
    }
}

