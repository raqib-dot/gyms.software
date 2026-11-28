<?php

use App\Http\Middleware\RequireKioskSecret;
use App\Http\Middleware\AuthenticateOfflineHub;
use App\Http\Middleware\CanonicalHostRedirect;
use App\Http\Middleware\EnforceBlockedIpSession;
use App\Http\Middleware\SetRequestLocale;
use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Http\Middleware\EnsureMemberPortalUser;
use App\Http\Middleware\EnsureStaffPortalUser;
use App\Http\Middleware\EnsureRouteSurface;
use App\Http\Middleware\EnsureSignupsOpen;
use App\Http\Middleware\EnsureOwnerOnboardingStatus;
use App\Http\Middleware\EnsurePreOnboardingRegistration;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\EnforcePlatformSecurityModes;
use App\Http\Middleware\EnforceTwoFactorEnrollment;
use App\Http\Middleware\MaintenanceMode;
use App\Http\Middleware\ResolveTenantHost;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\RequireClusterRole;
use App\Http\Middleware\SetSecurityHeaders;
use App\Http\Middleware\SignInPosTerminal;
use App\Http\Middleware\TrustProxies;
use App\Support\AuthSurfaceRedirector;
use App\Http\Middleware\TenantScope;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Session\Middleware\StartSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Register internal cluster API routes (HMAC-protected, no CSRF).
            require __DIR__.'/../routes/internal.php';
        },
    )
    // All listeners are mapped explicitly in EventServiceProvider::$listen.
    // Leaving Laravel's default event discovery on registers each of them a
    // second time (e.g. LogOutgoingEmail firing twice per email).
    ->withEvents(discover: false)
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'auth' => Authenticate::class,
            'auth.ip_block' => EnforceBlockedIpSession::class,
            'kiosk.secret' => RequireKioskSecret::class,
            'offline.hub' => AuthenticateOfflineHub::class,
            'registration.pre_onboarding' => EnsurePreOnboardingRegistration::class,
            'owner.onboarding' => EnsureOwnerOnboardingStatus::class,
            'cluster.role' => RequireClusterRole::class,
            'signups.open' => EnsureSignupsOpen::class,
            'member.portal' => EnsureMemberPortalUser::class,
            'staff.portal' => EnsureStaffPortalUser::class,
            'route.surface' => EnsureRouteSurface::class,
            'password.change.required' => RequirePasswordChange::class,
            '2fa.enroll' => EnforceTwoFactorEnrollment::class,
        ]);

        // Tenant selection may be stored in the web session, but tenant scope
        // must still run before route model binding to prevent cross-tenant binds.
        $middleware->appendToPriorityList(StartSession::class, TenantScope::class);

        // The sorter pulls `auth` up ahead of anything unlisted in the web
        // group, so the POS tablet sign-in has to be listed just before it.
        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            SignInPosTerminal::class,
        );

        // Every node is behind Cloudflare. Laravel's TrustProxies, with no proxy
        // list, left $request->ip() returning the edge; this one takes the
        // visitor from CF-Connecting-IP when the connection is from Cloudflare.
        $middleware->replace(\Illuminate\Http\Middleware\TrustProxies::class, TrustProxies::class);

        $middleware->append([
            SetSecurityHeaders::class,
        ]);

        // Apply tenant scoping before route bindings execute to avoid cross-tenant binding leaks.
        // Maintenance mode must run after StartSession so auth()->check() can detect logged-in users.
        $middleware->web(
            prepend: [
                ResolveTenantHost::class,
                CanonicalHostRedirect::class,
                TenantScope::class,
            ],
            append: [
                // A paired POS tablet is signed into the till here, before the
                // route's own auth check would send it to the sign-in page.
                SignInPosTerminal::class,
                SetRequestLocale::class,
                TenantLocalePrefixRedirect::class,
                MaintenanceMode::class,
                // Emergency lockdown / read-only mode, managed from the
                // Security settings page. Must run after StartSession too.
                EnforcePlatformSecurityModes::class,
            ],
        );
        
        $middleware->api(prepend: [
            TenantScope::class,
        ]);

        // Exclude webhooks and internal cluster API from CSRF verification
        $middleware->validateCsrfTokens(except: [
            'webhooks/stripe',
            'webhooks/stripe/*',
            'webhooks/twilio/*',
            'api/internal/*',
            'email/unsubscribe',
        ]);

        // Preserve intentional whitespace-only marketing copy overrides in website settings.
        $middleware->trimStrings(except: [
            'content',
            'content.*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (TokenMismatchException $exception, \Illuminate\Http\Request $request) {
            if ($request->expectsJson()) {
                return null;
            }

            $isAuthFlowPost = $request->isMethod('POST')
                && (
                    $request->is('login')
                    || $request->is('admin/login')
                    || $request->is('auth/cluster/login')
                    || $request->is('two-factor-challenge')
                    || $request->is('logout')
                );

            if (!$isAuthFlowPost) {
                return null;
            }

            if ($request->hasSession()) {
                $request->session()->regenerateToken();
            }

            if ($request->is('logout')) {
                return redirect()->to(app(AuthSurfaceRedirector::class)->loginUrlForRequest($request));
            }

            return back()
                ->withErrors([
                    'email' => 'Your session expired. Please try signing in again.',
                ])
                ->withInput($request->except(['password', 'cf-turnstile-response', '_token']));
        });
    })->create();
