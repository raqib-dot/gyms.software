<?php

namespace App\Http\Middleware;

use App\Exceptions\TenantException;
use App\Http\Controllers\TenantWebsite\PublicContactEnquiryController;
use App\Http\Controllers\TenantWebsite\WebsiteMembershipCheckoutController;
use App\Http\Controllers\TenantWebsiteController;
use App\Models\Gym;
use App\Services\AuthFlowLogger;
use App\Services\TenantContext;
use App\Support\TenantHostContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * TenantScope Middleware
 *
 * Sets the current gym context in the container for the duration of the request.
 * All models using the BelongsToGym trait will automatically be scoped to this gym.
 *
 * Tenant resolution order:
 * 1. Explicit header 'X-Gym-ID' (for API or testing)
 * 2. User-based with session switching for linked gyms
 * 3. Bypass for software admins
 *
 * The middleware should be applied to web and API routes where tenant isolation is required.
 * Software admins (role=software_admin) bypass tenant scoping as they can access all gyms.
 *
 * Throws an exception if the resolved tenant gym does not exist.
 */
class TenantScope
{
    /**
     * Handle an incoming request.
     *
     * @throws TenantException If the tenant gym is invalid
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Cluster cross-server auth routes are identity handoff endpoints, not
        // tenant-scoped application pages. Applying tenant checks here can
        // invalidate a valid login before /auth/cluster/issue-token runs.
        if ($request->is('auth/cluster/*')) {
            app()->instance('tenant_scope_bypassed', true);
            return $next($request);
        }

        // Signing in looks an account up by email, and that account can belong
        // to a different gym from the one already signed in on another guard
        // (on the admin node one session cookie covers every gym subdomain).
        // Under that person's gym the lookup finds nobody and a correct
        // password is refused, so a sign-in (and its two-factor step) runs as
        // it does for a signed-out visitor: with no gym set. A password reset
        // looks its account up the same way, so it would otherwise email, or
        // refuse, the reset for the wrong gym's account.
        if ($request->routeIs(
            'gym.login.store',
            'member.login.store',
            'admin.login.store',
            'two-factor.verify',
            'password.email',
            'password.reset',
            'password.store',
        )) {
            app()->instance('tenant_scope_bypassed', true);
            return $next($request);
        }

        if ($this->shouldTraceAuthPath($request)) {
            $authUser = $this->resolveAuthenticatedUser($request);
            AuthFlowLogger::log('auth.tenant_scope.start', [
                'route' => $request->route()?->getName(),
                'path' => '/' . ltrim($request->path(), '/'),
                'auth_check' => $authUser !== null,
                'auth_user_id' => $authUser?->id,
                'auth_user_uuid' => $authUser?->uuid,
                'auth_user_role' => $authUser?->role,
                'auth_user_gym_id' => $authUser?->gym_id,
                'session_active_gym_id' => $request->hasSession() ? $request->session()->get('active_gym_id') : null,
            ], 'debug', $request);
        }

        $tenantId = $this->resolveTenantId($request);

        if ($tenantId !== null) {
            // Validate that the gym exists
            if (!Gym::where('id', $tenantId)->exists()) {
                // If the user's gym_id points at a deleted/nonexistent gym, don't crash the whole app.
                // This commonly manifests as a generic 500 in production when no stack trace is shown.
                // Instead, log the user out (web) and redirect them back to login with a clear error.
                if ($request->expectsJson()) {
                    AuthFlowLogger::log('auth.tenant_scope.invalid_tenant_json', [
                        'tenant_id' => $tenantId,
                    ], 'warning', $request);

                    return response()->json([
                        'success' => false,
                        'message' => 'Invalid tenant gym. Your account is not associated with a valid gym.',
                    ], 403);
                }

                $this->logoutKnownGuards();

                if ($request->hasSession()) {
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();
                }

                AuthFlowLogger::log('auth.tenant_scope.invalid_tenant_redirect_login', [
                    'tenant_id' => $tenantId,
                ], 'warning', $request);

                $loginRoute = 'gym.login';
                if ($request->is('admin') || $request->is('admin/*')) {
                    $loginRoute = 'admin.login';
                } elseif ($request->is('member') || $request->is('member/*')) {
                    $loginRoute = 'member.login';
                }

                return redirect()
                    ->route($loginRoute)
                    ->withErrors([
                        'email' => 'Your account is not assigned to a valid gym. Please contact support.',
                    ]);
            }

            // Set tenant context
            TenantContext::setCurrentGym($tenantId);

            // On the admin node one session cookie covers every gym subdomain,
            // so someone signed in to gym A still carries A's context when they
            // open gym B's public website. B's plans, classes and staff would
            // then be scoped away: pages 404 and B's team never hears about an
            // enquiry. Public website pages always belong to the host's gym.
            // Compare with the current gym, not the shared dataset: in a
            // network that shares its data, gym B is in A's dataset, yet
            // staff, payment connections and new rows still follow the
            // current gym, so B's checkout and B's team would be A's.
            $hostGymId = $this->publicWebsiteHostGymId($request);
            $currentGymId = app()->has('current_gym') ? (int) app('current_gym') : null;
            if ($hostGymId !== null && $currentGymId !== $hostGymId) {
                TenantContext::setCurrentGym($hostGymId);
            }

            if ($this->shouldTraceAuthPath($request)) {
                AuthFlowLogger::log('auth.tenant_scope.context_set', [
                    'tenant_id' => $tenantId,
                ], 'debug', $request);
            }
        } else {
            // Bypass tenant scoping (e.g., software admin or no tenant)
            app()->instance('tenant_scope_bypassed', true);

            if ($this->shouldTraceAuthPath($request)) {
                AuthFlowLogger::log('auth.tenant_scope.bypassed', [], 'debug', $request);
            }
        }

        return $next($request);
    }

    private function shouldTraceAuthPath(Request $request): bool
    {
        return $request->is('login')
            || $request->is('dashboard')
            || $request->is('dashboard/*')
            || $request->is('two-factor-challenge')
            || $request->is('auth/cluster/*');
    }

    /**
     * Resolve the tenant gym ID from the request.
     *
     * Priority:
     * 1. Explicit X-Gym-ID header
     * 2. Authenticated user's gym with session switching
     * 3. Null for bypass
     */
    private function resolveTenantId(Request $request): ?int
    {
        $user = $this->resolveAuthenticatedUser($request);

        // Check for explicit tenant header (restricted)
        $headerGymId = $request->header('X-Gym-ID');
        if ($headerGymId && is_numeric($headerGymId)) {
            // Allow explicit override in tests.
            if (app()->environment('testing')) {
                return (int) $headerGymId;
            }

            // Allow explicit override only for software admins.
            if ($user && $user->role === 'software_admin') {
                return (int) $headerGymId;
            }
        }

        // Require authenticated user with gym
        if (!$user || !isset($user->gym_id)) {
            return null;
        }

        // Software admins bypass tenant scoping
        if ($user->role === 'software_admin') {
            return null;
        }

        // Default to user's home gym
        $activeGymId = (int) $user->gym_id;

        // Allow switching to linked gyms via session
        $sessionGymId = null;
        if ($request->hasSession()) {
            $sessionGymId = $request->session()->get('active_gym_id');
        }
        if (is_numeric($sessionGymId)) {
            $sessionGymId = (int) $sessionGymId;

            // Temporarily set context to get linked gyms
            TenantContext::setCurrentGym($activeGymId);
            $linkedGymIds = TenantContext::linkedGymIds();

            if (in_array($sessionGymId, $linkedGymIds, true)) {
                $activeGymId = $sessionGymId;
            }
        }

        return $activeGymId;
    }

    private function resolveAuthenticatedUser(Request $request): ?object
    {
        foreach ($this->guardOrderForRequest($request) as $guard) {
            $user = Auth::guard($guard)->user();
            if ($user !== null) {
                return $user;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function guardOrderForRequest(Request $request): array
    {
        // The admin panel has its own sign-in, kept in the same session as any
        // gym or member sign-in made in that browser. Taking the gym user here
        // would set their gym first; the admin's own account (no gym) is then
        // not found under it, and the panel answers 403 until the gym session
        // is signed out. So the admin panel asks for its own guard first.
        if ($this->isAdminPanelRequest($request)) {
            return ['admin', 'web', 'member'];
        }

        return $this->resolveSurfaceFromRequest($request) === 'member'
            ? ['member', 'web']
            : ['web', 'member'];
    }

    private function isAdminPanelRequest(Request $request): bool
    {
        return $request->routeIs('admin.*', 'super-admin.*')
            || $request->is('admin', 'admin/*', 'super-admin', 'super-admin/*', 'api/super-admin/*', 'api/admin/*');
    }

    private function resolveSurfaceFromRequest(Request $request): string
    {
        if ($request->routeIs('member.*') || $request->is('member') || $request->is('member/*')) {
            return 'member';
        }

        if ($request->routeIs('admin.*', 'cluster.auth.*') || $request->is('admin') || $request->is('admin/*') || $request->is('auth/cluster/*')) {
            return 'admin';
        }

        return 'gym';
    }

    /**
     * The gym whose public website this request is for, or null when the
     * request is not a public website page on a gym's host. Staff and member
     * areas are left alone: they keep the signed-in user's own gym.
     */
    private function publicWebsiteHostGymId(Request $request): ?int
    {
        if (!app()->bound(TenantHostContext::class)) {
            return null;
        }

        $hostContext = app(TenantHostContext::class);
        if (!$hostContext instanceof TenantHostContext || !$hostContext->isTenantHost()) {
            return null;
        }

        $controller = $request->route()?->getControllerClass();
        if (!in_array($controller, [
            TenantWebsiteController::class,
            WebsiteMembershipCheckoutController::class,
            PublicContactEnquiryController::class,
        ], true)) {
            return null;
        }

        return (int) $hostContext->gym->id;
    }

    private function logoutKnownGuards(): void
    {
        foreach (['web', 'member'] as $guard) {
            if (Auth::guard($guard)->check()) {
                Auth::guard($guard)->logout();
            }
        }
    }
}
