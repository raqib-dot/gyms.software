<?php

namespace App\Http\Middleware;

use App\Services\AuthFlowLogger;
use App\Support\AuthSurfaceRedirector;
use App\Support\DeactivatedAccount;
use App\Support\TenantHostContext;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Auth\Middleware\Authenticate as Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class Authenticate extends Middleware
{
    /**
     * Resolve authentication guards dynamically so member and gym/admin sessions
     * can coexist in the same browser session.
     *
     * @param  array<int, string>  $guards
     *
     * @throws AuthenticationException
     */
    protected function authenticate($request, array $guards): void
    {
        if (!$request instanceof Request) {
            parent::authenticate($request, $guards);
            return;
        }

        $guards = $this->normalizeGuards($request, $guards);

        foreach ($guards as $guard) {
            if ($this->auth->guard($guard)->check()) {
                // Deactivating an account must end the sessions it already
                // has, and a remember-me cookie must not bring it back.
                // Signing out here also changes the remember-me token.
                if (DeactivatedAccount::blocksSignIn($this->auth->guard($guard)->user())) {
                    $this->signOutDeactivatedAccount($request, $guard);
                    continue;
                }

                $this->auth->shouldUse($guard);
                return;
            }
        }

        $this->unauthenticated($request, $guards);
    }

    /**
     * Handle unauthenticated users by logging detailed context before redirect.
     *
     * @param  array<int, string>  $guards
     *
     * @throws AuthenticationException
     */
    protected function unauthenticated($request, array $guards): void
    {
        if ($request instanceof Request) {
            AuthFlowLogger::log('auth.middleware.unauthenticated', [
                'guards' => $guards,
                'expects_json' => $request->expectsJson(),
                'current_route' => $request->route()?->getName(),
                'current_path' => '/' . ltrim($request->path(), '/'),
                'auth_check' => Auth::check(),
                'session_id' => $request->hasSession() ? $request->session()->getId() : null,
                'session_has_2fa_user' => $request->hasSession() ? $request->session()->has('2fa:user_id') : null,
                'session_active_gym_id' => $request->hasSession() ? $request->session()->get('active_gym_id') : null,
            ], 'warning', $request);
        }

        throw new AuthenticationException(
            'Unauthenticated.',
            $guards,
            $request instanceof Request && $request->expectsJson() ? null : $this->redirectTo($request),
        );
    }

    private function signOutDeactivatedAccount(Request $request, string $guard): void
    {
        $authGuard = $this->auth->guard($guard);
        $user = $authGuard->user();

        AuthFlowLogger::log('auth.middleware.deactivated_account_signed_out', [
            'guard' => $guard,
            'user_id' => $user?->id,
            'user_uuid' => $user?->uuid,
            'user_role' => $user?->role,
            'current_path' => '/' . ltrim($request->path(), '/'),
        ], 'warning', $request);

        if ($authGuard instanceof StatefulGuard) {
            $authGuard->logout();
        }
    }

    protected function redirectTo($request): ?string
    {
        if (!$request instanceof Request || $request->expectsJson()) {
            return null;
        }

        return app(AuthSurfaceRedirector::class)->loginUrlForRequest($request);
    }

    /**
     * @param  array<int, string>  $guards
     * @return array<int, string>
     */
    private function normalizeGuards(Request $request, array $guards): array
    {
        if ($guards !== []) {
            return $guards;
        }

        return $this->guardOrderForRequest($request);
    }

    /**
     * @return array<int, string>
     */
    private function guardOrderForRequest(Request $request): array
    {
        return match ($this->resolveSurfaceFromRequest($request)) {
            'member' => ['member', 'web', 'admin'],
            'cluster' => ['web', 'admin', 'member'],
            'admin' => ['admin', 'web', 'member'],
            'gym' => ['web', 'member', 'admin'],
            default => $this->isMasterHostRequest() ? ['admin', 'web', 'member'] : ['web', 'member', 'admin'],
        };
    }

    private function resolveSurfaceFromRequest(Request $request): string
    {
        if ($request->routeIs('member.*') || $request->is('member') || $request->is('member/*')) {
            return 'member';
        }

        if ($request->routeIs('cluster.auth.*') || $request->is('auth/cluster') || $request->is('auth/cluster/*')) {
            return 'cluster';
        }

        if ($request->routeIs('admin.*') || $request->is('admin') || $request->is('admin/*')) {
            return 'admin';
        }

        if (
            $request->routeIs('gym.*', 'register.*', 'owner.onboarding.*')
            || $request->is('gym')
            || $request->is('gym/*')
            || $request->is('register')
            || $request->is('register/*')
            || $request->is('onboarding')
            || $request->is('onboarding/*')
        ) {
            return 'gym';
        }

        $referer = trim((string) $request->headers->get('referer', ''));
        if ($referer !== '') {
            $refererPath = parse_url($referer, PHP_URL_PATH);
            $refererPath = is_string($refererPath) ? trim($refererPath, '/') : '';

            if ($refererPath === 'auth/cluster' || str_starts_with($refererPath, 'auth/cluster/')) {
                return 'cluster';
            }

            if ($refererPath === 'admin' || str_starts_with($refererPath, 'admin/')) {
                return 'admin';
            }

            if ($refererPath === 'member' || str_starts_with($refererPath, 'member/')) {
                return 'member';
            }

            if (
                $refererPath === 'gym'
                || str_starts_with($refererPath, 'gym/')
                || $refererPath === 'register'
                || str_starts_with($refererPath, 'register/')
                || $refererPath === 'onboarding'
                || str_starts_with($refererPath, 'onboarding/')
            ) {
                return 'gym';
            }
        }

        return 'shared';
    }

    private function isMasterHostRequest(): bool
    {
        if (!app()->bound(TenantHostContext::class)) {
            return false;
        }

        $hostContext = app(TenantHostContext::class);

        return $hostContext instanceof TenantHostContext && $hostContext->isMasterHost();
    }
}
