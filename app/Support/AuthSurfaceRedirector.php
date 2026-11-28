<?php

namespace App\Support;

use Illuminate\Http\Request;

class AuthSurfaceRedirector
{
    public function loginUrlForRequest(Request $request, ?object $user = null): string
    {
        return match ($this->resolveSurface($request, $user)) {
            'admin' => route('admin.login'),
            'member' => $this->memberLoginUrl(),
            default => route('gym.login'),
        };
    }

    private function resolveSurface(Request $request, ?object $user = null): string
    {
        if ($user !== null) {
            if (method_exists($user, 'isSoftwareAdmin') && $user->isSoftwareAdmin()) {
                return 'admin';
            }

            if (method_exists($user, 'isMember') && $user->isMember()) {
                return 'member';
            }

            return 'gym';
        }

        $sessionSurface = $this->sessionSurface($request);
        if ($sessionSurface !== null) {
            return $sessionSurface;
        }

        $currentRouteName = $request->route()?->getName();
        $currentPath = $this->normalizePath($request->path());

        if ($this->isAdminSurface($currentRouteName, $currentPath)) {
            return 'admin';
        }

        if ($this->isMemberSurface($currentRouteName, $currentPath)) {
            return 'member';
        }

        if ($this->isGymSurface($currentRouteName, $currentPath)) {
            return 'gym';
        }

        $previousPath = $this->previousPath($request);

        if ($this->isAdminSurface(null, $previousPath)) {
            return 'admin';
        }

        if ($this->isMemberSurface(null, $previousPath)) {
            return 'member';
        }

        if ($this->isExplicitGymPath($previousPath)) {
            return 'gym';
        }

        if ($this->isTenantHost() && $this->isSharedAppSurface($currentRouteName, $currentPath, $previousPath)) {
            return 'gym';
        }

        return $this->isTenantHost() ? 'gym' : 'admin';
    }

    private function memberLoginUrl(): string
    {
        if (!$this->isTenantHost()) {
            abort(404);
        }

        return route('member.login');
    }

    private function sessionSurface(Request $request): ?string
    {
        if (!$request->hasSession()) {
            return null;
        }

        $surface = $request->session()->get('2fa:login_surface');

        return in_array($surface, ['admin', 'gym', 'member'], true) ? $surface : null;
    }

    private function previousPath(Request $request): ?string
    {
        $previousUrl = $request->headers->get('referer');
        if (!is_string($previousUrl) || trim($previousUrl) === '') {
            return null;
        }

        $path = parse_url($previousUrl, PHP_URL_PATH);

        return is_string($path) ? $this->normalizePath($path) : null;
    }

    private function normalizePath(?string $path): string
    {
        return trim(trim((string) $path), '/');
    }

    private function isAdminSurface(?string $routeName, ?string $path): bool
    {
        if (is_string($routeName) && (str_starts_with($routeName, 'admin.') || str_starts_with($routeName, 'cluster.auth.'))) {
            return true;
        }

        return $this->pathMatches($path, ['admin', 'auth/cluster']);
    }

    private function isMemberSurface(?string $routeName, ?string $path): bool
    {
        if (is_string($routeName) && str_starts_with($routeName, 'member.')) {
            return true;
        }

        return $this->pathMatches($path, ['member']);
    }

    private function isGymSurface(?string $routeName, ?string $path): bool
    {
        if ($routeName === 'settings.integrations.gocardless.connect.callback') {
            return true;
        }

        if (is_string($routeName) && (str_starts_with($routeName, 'gym.') || str_starts_with($routeName, 'register.') || str_starts_with($routeName, 'owner.onboarding.'))) {
            return true;
        }

        return $this->isExplicitGymPath($path)
            || $this->pathMatches($path, ['settings/integrations/gocardless/connect/callback']);
    }

    private function isSharedAppSurface(?string $currentRouteName, ?string $currentPath, ?string $previousPath): bool
    {
        if (is_string($currentRouteName) && (
            str_starts_with($currentRouteName, 'dashboard')
            || str_starts_with($currentRouteName, 'profile.')
            || str_starts_with($currentRouteName, 'settings.')
            || str_starts_with($currentRouteName, 'members.')
            || str_starts_with($currentRouteName, 'memberships.')
            || str_starts_with($currentRouteName, 'classes.')
            || str_starts_with($currentRouteName, 'payments.')
            || str_starts_with($currentRouteName, 'support-tickets.')
            || str_starts_with($currentRouteName, 'reports.')
            || str_starts_with($currentRouteName, 'feedback.')
        )) {
            return true;
        }

        return $this->pathMatches($currentPath, [
            'dashboard',
            'profile',
            'settings',
            'members',
            'memberships',
            'classes',
            'payments',
            'support-tickets',
            'reports',
            'feedback',
        ]) || $this->pathMatches($previousPath, [
            'dashboard',
            'profile',
            'settings',
            'members',
            'memberships',
            'classes',
            'payments',
            'support-tickets',
            'reports',
            'feedback',
        ]);
    }

    private function isExplicitGymPath(?string $path): bool
    {
        return $this->pathMatches($path, ['gym', 'register', 'onboarding']);
    }

    private function pathMatches(?string $path, array $prefixes): bool
    {
        $normalizedPath = $this->normalizePath($path);
        if ($normalizedPath === '') {
            return false;
        }

        foreach ($prefixes as $prefix) {
            $normalizedPrefix = $this->normalizePath($prefix);
            if ($normalizedPath === $normalizedPrefix || str_starts_with($normalizedPath, $normalizedPrefix . '/')) {
                return true;
            }
        }

        return false;
    }

    private function isTenantHost(): bool
    {
        if (!app()->bound(TenantHostContext::class)) {
            return false;
        }

        $hostContext = app(TenantHostContext::class);

        return $hostContext instanceof TenantHostContext && $hostContext->isTenantHost();
    }
}
