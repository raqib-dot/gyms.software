<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\Gym;
use App\Models\LoginAttempt;
use App\Models\ServerNode;
use App\Rules\ValidCloudflareTurnstile;
use App\Services\AuthFlowLogger;
use App\Services\ClusterSessionLogoutService;
use App\Services\ServerConnector;
use App\Services\TwoFactorAuthenticationService;
use App\Support\AuthSurfaceRedirector;
use App\Support\DeactivatedAccount;
use App\Support\TenantHostContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /** Wrong two-factor codes allowed per user and IP before the pending login is dropped. */
    private const TWO_FACTOR_MAX_ATTEMPTS = 5;

    private const TWO_FACTOR_DECAY_SECONDS = 900;

    // Asking the gym servers to check a sign-in happens while the person
    // waits, so one slow or dead server must not hold the request for long.
    private const PROXY_AUTH_NODE_TIMEOUT_SECONDS = 8;

    private const PROXY_AUTH_NODE_CONNECT_TIMEOUT_SECONDS = 4;

    private const PROXY_AUTH_DEADLINE_SECONDS = 20;

    public function __construct(
        protected TwoFactorAuthenticationService $twoFactorService,
        protected ClusterSessionLogoutService $clusterSessionLogoutService,
        protected AuthSurfaceRedirector $authSurfaceRedirector,
    ) {}

    /**
     * Display the login view.
     *
     * If accessed via the cluster auth flow (/auth/cluster/login?redirect_url=...),
     * store the redirect URL in the session so we can issue a cross-server
     * auth token after successful login.
     *
     * On client nodes (not admin, not admin_hosts_tenants), redirect to the
     * admin node's SSO flow instead of showing a local login form — local
     * user records have random passwords and cannot be authenticated directly.
     */
    public function create(Request $request): View|RedirectResponse
    {
        $loginSurface = $this->resolveLoginSurface($request);
        $authGuard = $this->resolveAuthGuardForSurface($loginSurface);
        $isMasterHostGymSurface = $this->isMasterHostGymSurface($request, $loginSurface);

        AuthFlowLogger::log('auth.session.create.start', [
            'has_redirect_url' => $request->has('redirect_url'),
            'node_role' => config('cluster.node_role'),
            'login_surface' => $loginSurface,
        ], 'info', $request);

        // Client nodes must authenticate via admin SSO.
        if ($this->isClientOnlyNode()) {
            AuthFlowLogger::log('auth.session.create.client_node_redirect_to_admin', [], 'info', $request);

            return redirect()->route('cluster.auth.redirect');
        }

        if ($loginSurface === 'admin') {
            if ($request->session()->has('cluster_redirect_url')) {
                $request->session()->forget('cluster_redirect_url');
                AuthFlowLogger::log('auth.session.create.admin_surface.cleared_cluster_redirect_url', [], 'info', $request);
            }
        } elseif ($request->has('redirect_url')) {
            $clusterRedirectUrl = $this->canonicalizeClusterRedirectUrl((string) $request->input('redirect_url'));
            if ($clusterRedirectUrl !== null) {
                $request->session()->put('cluster_redirect_url', $clusterRedirectUrl);
                AuthFlowLogger::log('auth.session.create.cluster_redirect_url.accepted', [
                    'cluster_redirect_url' => $clusterRedirectUrl,
                ], 'info', $request);
            } else {
                $request->session()->forget('cluster_redirect_url');
                AuthFlowLogger::log('auth.session.create.cluster_redirect_url.rejected', [
                    'raw_redirect_url' => (string) $request->input('redirect_url'),
                ], 'warning', $request);
            }
        }

        $authenticatedUser = Auth::guard($authGuard)->user();
        if ($authenticatedUser && $this->allowsParallelPortalSession($authenticatedUser, $loginSurface)) {
            $authenticatedUser = null;
        }

        if ($authenticatedUser && $this->isAllowedLoginRequestForUser($authenticatedUser, $request, $loginSurface, false)) {
            $masterHostGymRedirect = $this->resolveMasterHostGymOwnerRedirect($isMasterHostGymSurface, $authenticatedUser);
            if ($masterHostGymRedirect) {
                return $masterHostGymRedirect;
            }

            return redirect()->route($this->resolveDashboardRouteForUser($authenticatedUser));
        }

        $crossSurfaceUser = $this->resolveCrossSurfaceAuthenticatedUser($request, $authGuard, $loginSurface);

        $loginView = $this->shouldUseTenantAuthView($loginSurface) ? 'auth.tenant-login' : 'auth.login';

        return view($loginView, [
            'loginSurface' => $loginSurface,
            'isAdminLoginSurface' => $loginSurface === 'admin',
            'loginActionRoute' => $request->routeIs('cluster.auth.login', 'cluster.auth.login.store')
                ? 'cluster.auth.login.store'
                : match ($loginSurface) {
                    'admin' => 'admin.login.store',
                    'member' => 'member.login.store',
                    default => 'gym.login.store',
                },
            'brandingGym' => $this->resolveLoginBrandingGym($loginSurface),
            'forceGuestLayout' => $crossSurfaceUser !== null,
            'authNotice' => $crossSurfaceUser ? $this->crossSurfaceNotice($crossSurfaceUser, $loginSurface) : null,
            'surfaceConflictUser' => $crossSurfaceUser,
            'surfaceConflictDashboardRoute' => $crossSurfaceUser
                ? $this->resolveDashboardRouteForUser($crossSurfaceUser)
                : null,
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $loginSurface = $this->resolveLoginSurface($request);
        $authGuard = $this->resolveAuthGuardForSurface($loginSurface);
        $isMasterHostGymSurface = $this->isMasterHostGymSurface($request, $loginSurface);
        $email = AuthFlowLogger::normalizeEmail((string) $request->input('email'));
        AuthFlowLogger::log('auth.session.store.start', [
            'email' => $email,
            'node_role' => config('cluster.node_role'),
            'admin_hosts_tenants' => (bool) config('cluster.admin_hosts_tenants'),
            'login_surface' => $loginSurface,
        ], 'info', $request);

        // Client nodes must authenticate via admin SSO.
        if ($this->isClientOnlyNode()) {
            AuthFlowLogger::log('auth.session.store.client_node_redirect_to_admin', [
                'email' => $email,
            ], 'info', $request);

            return redirect()->route('cluster.auth.redirect');
        }

        // If this login originated from /auth/cluster/login, the requested
        // client callback URL is stored in session by create().
        $clusterRedirectUrl = $this->readClusterRedirectUrlFromSession($request);
        $hasValidClusterRedirectUrl = $clusterRedirectUrl !== null;
        if ($loginSurface === 'admin' && $hasValidClusterRedirectUrl) {
            $request->session()->forget('cluster_redirect_url');
            $clusterRedirectUrl = null;
            $hasValidClusterRedirectUrl = false;
            AuthFlowLogger::log('auth.session.store.admin_surface.ignored_cluster_redirect_url', [
                'email' => $email,
            ], 'info', $request);
        }
        AuthFlowLogger::log('auth.session.store.cluster_redirect_context', [
            'email' => $email,
            'has_valid_cluster_redirect_url' => $hasValidClusterRedirectUrl,
            'cluster_redirect_url' => $clusterRedirectUrl,
        ], 'info', $request);

        $this->prepareSessionForLoginAttempt($request);

        // Attempt local authentication first. If it fails on the admin node,
        // try proxy authentication against remote client nodes (users may have
        // been purged from admin after tenant migration).
        try {
            $request->authenticate();
            AuthFlowLogger::log('auth.session.store.local_auth.success', [
                'email' => $email,
                'auth_user_id' => Auth::guard($authGuard)->id(),
                'auth_guard' => $authGuard,
            ], 'info', $request);
        } catch (ValidationException $e) {
            AuthFlowLogger::log('auth.session.store.local_auth.failed', [
                'email' => $email,
                'node_role' => config('cluster.node_role'),
                'error_message' => mb_substr($e->getMessage(), 0, 220),
            ], 'warning', $request);

            if ($request->attributes->get('auth_ip_blocked') === true) {
                AuthFlowLogger::log('auth.session.store.proxy_auth.skipped_ip_blocked', [
                    'email' => $email,
                    'ip_block_reason' => $request->attributes->get('auth_ip_blocked_reason'),
                    'ip_block_id' => $request->attributes->get('auth_ip_blocked_id'),
                ], 'warning', $request);

                throw $e;
            }

            // A locked-out email and IP must not keep guessing through the
            // gym servers: they check passwords with no lockout of their own,
            // so every guess sent on would be an unlimited free try. And the
            // right password for a deactivated account here is final.
            if (
                $request->attributes->get('auth_rate_limited') === true
                || $request->attributes->get('auth_account_deactivated') === true
            ) {
                AuthFlowLogger::log('auth.session.store.proxy_auth.skipped_local_refusal', [
                    'email' => $email,
                    'rate_limited' => $request->attributes->get('auth_rate_limited') === true,
                    'account_deactivated' => $request->attributes->get('auth_account_deactivated') === true,
                ], 'warning', $request);

                throw $e;
            }

            $askedEveryGymServer = false;
            if (config('cluster.node_role') === 'admin' && $isMasterHostGymSurface) {
                $askedEveryGymServer = true;
                AuthFlowLogger::log('auth.session.store.master_host_gym_proxy_handoff.begin', [
                    'email' => $email,
                ], 'warning', $request);

                $proxyResult = $this->tryProxyAuthentication(
                    $request->input('email'),
                    $request->input('password'),
                    null,
                    LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip(),
                );

                if ($proxyResult) {
                    $this->forgetLocalMissAfterProxyMatch($request);

                    AuthFlowLogger::log('auth.session.store.master_host_gym_proxy_handoff.verified', [
                        'email' => $email,
                        'proxy_node_id' => $proxyResult['node']->id ?? null,
                        'proxy_node_uuid' => $proxyResult['node']->uuid ?? null,
                        'proxy_user_uuid' => $proxyResult['user']['uuid'] ?? null,
                        'proxy_user_role' => $proxyResult['user']['role'] ?? null,
                    ], 'info', $request);

                    return $this->handleMasterHostGymOwnerProxyAuth($request, $proxyResult);
                }

                AuthFlowLogger::log('auth.session.store.master_host_gym_proxy_handoff.no_match', [
                    'email' => $email,
                ], 'warning', $request);
            }

            if (
                config('cluster.node_role') === 'admin'
                && $loginSurface !== 'admin'
                && $this->isLegacySsoAuthStrategy()
            ) {
                AuthFlowLogger::log('auth.session.store.proxy_auth.begin', [
                    'email' => $email,
                    'cluster_redirect_url' => $clusterRedirectUrl,
                ], 'warning', $request);

                // With no cluster redirect this is the walk the main-site
                // gym login has just made and missed on; do not repeat it.
                $proxyResult = $askedEveryGymServer && $clusterRedirectUrl === null
                    ? null
                    : $this->tryProxyAuthentication(
                        $request->input('email'),
                        $request->input('password'),
                        $clusterRedirectUrl,
                        LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip(),
                    );

                if ($proxyResult) {
                    $this->forgetLocalMissAfterProxyMatch($request);
                    $successRecorded = $this->recordProxyMatchOnLocalMiss($request, $proxyResult);

                    AuthFlowLogger::log('auth.session.store.proxy_auth.success', [
                        'email' => $email,
                        'proxy_node_id' => $proxyResult['node']->id ?? null,
                        'proxy_node_uuid' => $proxyResult['node']->uuid ?? null,
                        'proxy_node_url' => $proxyResult['node']->url ?? null,
                        'proxy_user_uuid' => $proxyResult['user']['uuid'] ?? null,
                    ], 'info', $request);

                    // Remote node validated the credentials. Store the result in
                    // the session and redirect to the client node via SSO.
                    return $this->handleProxyAuthSuccess($request, $proxyResult, $clusterRedirectUrl, $successRecorded);
                }

                AuthFlowLogger::log('auth.session.store.proxy_auth.no_match', [
                    'email' => $email,
                ], 'warning', $request);
            } elseif (config('cluster.node_role') === 'admin') {
                AuthFlowLogger::log('auth.session.store.proxy_auth.skipped_admin_surface', [
                    'email' => $email,
                    'login_surface' => $loginSurface,
                    'auth_strategy' => (string) config('cluster.auth_strategy', 'local'),
                ], 'info', $request);
            }

            // No remote node validated either — re-throw the original error.
            AuthFlowLogger::log('auth.session.store.fail_return_validation', [
                'email' => $email,
            ], 'warning', $request);
            throw $e;
        }

        $user = Auth::guard($authGuard)->user();
        AuthFlowLogger::log('auth.session.store.authenticated_user_resolved', [
            'email' => $email,
            'user_id' => $user?->id,
            'user_uuid' => $user?->uuid,
            'user_role' => $user?->role,
            'user_gym_id' => $user?->gym_id,
            'user_is_active' => $user?->is_active,
            'has_two_factor' => (bool) ($user?->two_factor_enabled && $user?->two_factor_confirmed_at),
            'login_surface' => $loginSurface,
            'auth_guard' => $authGuard,
        ], 'info', $request);

        if ($user && ! $this->isAllowedLoginRequestForUser($user, $request, $loginSurface, $hasValidClusterRedirectUrl)) {
            if ($isMasterHostGymSurface) {
                $this->logoutGuardAndRefreshSession($request, $authGuard);

                return back()->withErrors([
                    'email' => 'This sign-in page is only for gym owners. Please use your gym URL to sign in.',
                ]);
            }

            $isSoftwareAdminOnOwnerSurface = $user->isSoftwareAdmin()
                && $loginSurface === 'owner'
                && ! $hasValidClusterRedirectUrl;

            AuthFlowLogger::log('auth.session.store.blocked.login_surface_mismatch', [
                'email' => $email,
                'user_id' => $user->id,
                'user_uuid' => $user->uuid,
                'user_role' => $user->role,
                'login_surface' => $loginSurface,
                'response_mode' => $isSoftwareAdminOnOwnerSurface ? 'standard_failed_login' : 'surface_notice_redirect',
            ], 'warning', $request);

            $this->logoutGuardAndRefreshSession($request, $authGuard);

            if ($isSoftwareAdminOnOwnerSurface) {
                return redirect()->to($this->authSurfaceRedirector->loginUrlForRequest($request, $user))->withErrors([
                    'email' => __('auth.failed'),
                ]);
            }

            return redirect()
                ->to($this->authSurfaceRedirector->loginUrlForRequest($request, $user))
                ->with('auth_notice', 'This account cannot sign in from this page.');
        }

        if (
            $user
            && Schema::hasColumn('users', 'approved_at')
            && $user->approved_at === null
            && ! $user->isSoftwareAdmin()
            && ! $this->canBypassApprovalGate($user)
        ) {
            LoginAttempt::logFailure(
                $user->email,
                LoginAttempt::METHOD_EMAIL,
                'Account awaiting admin approval',
                $user->gym_id,
                LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip(),
                $request->userAgent(),
                [
                    'reason_code' => 'awaiting_admin_approval',
                    'auth_surface' => 'password_login',
                ]
            );

            $this->logoutGuardAndRefreshSession($request, $authGuard);

            AuthFlowLogger::log('auth.session.store.blocked.awaiting_admin_approval', [
                'email' => $email,
                'user_id' => $user->id,
                'user_uuid' => $user->uuid,
            ], 'warning', $request);

            return back()->withErrors([
                'email' => 'Your account is awaiting system admin approval.',
            ]);
        }

        // Multi-node policy: gym users must sign in on their regional server, not the admin node.
        if (
            $user
            && ! ($isMasterHostGymSurface && $this->canUseMasterHostGymLogin($user))
            && $this->shouldBlockAdminNodeLogin($user, $hasValidClusterRedirectUrl)
        ) {
            $regionalUrl = $user->regionalServerUrl();

            LoginAttempt::logFailure(
                $user->email,
                LoginAttempt::METHOD_EMAIL,
                'Login blocked on admin node',
                $user->gym_id,
                LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip(),
                $request->userAgent(),
                [
                    'reason_code' => 'blocked_on_admin_node',
                    'auth_surface' => 'password_login',
                    'regional_url' => $regionalUrl,
                ]
            );

            $this->logoutGuardAndRefreshSession($request, $authGuard);

            AuthFlowLogger::log('auth.session.store.blocked.admin_node_policy', [
                'email' => $email,
                'user_id' => $user->id,
                'user_uuid' => $user->uuid,
                'regional_url' => $regionalUrl,
            ], 'warning', $request);

            $message = 'This account cannot sign in on the admin node. Please sign in on your regional server';
            if ($regionalUrl) {
                $message .= ': '.$regionalUrl;
            }
            $message .= '.';

            return back()->withErrors([
                'email' => $message,
            ]);
        }

        // Log successful login
        LoginAttempt::logSuccess(
            $user,
            LoginAttempt::METHOD_EMAIL,
            LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip(),
            $request->userAgent(),
            [
                'auth_surface' => 'password_login',
            ]
        );

        // Update user's last login
        $user->recordLogin(LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip());

        $request->session()->regenerate();

        AuthFlowLogger::log('auth.session.store.login_successful', [
            'email' => $email,
            'user_id' => $user->id,
            'user_uuid' => $user->uuid,
            'user_role' => $user->role,
            'user_gym_id' => $user->gym_id,
        ], 'info', $request);

        // Check if 2FA is required
        if ($user->two_factor_enabled && $user->two_factor_confirmed_at) {
            $request->session()->put('2fa:user_id', $user->id);
            $request->session()->put('2fa:master_host_gym_surface', $isMasterHostGymSurface);
            $request->session()->put('2fa:login_surface', $loginSurface);
            $request->session()->put('2fa:auth_guard', $authGuard);
            Auth::guard($authGuard)->logout();

            AuthFlowLogger::log('auth.session.store.redirect.two_factor_challenge', [
                'email' => $email,
                'user_id' => $user->id,
            ], 'info', $request);

            return redirect()->route('two-factor.challenge');
        }

        $this->enforceSingleSessionPerUser($request, $user);

        // Invited staff must change their temporary password before continuing.
        if ($user->must_change_password) {
            AuthFlowLogger::log('auth.session.store.redirect.must_change_password', [
                'email' => $email,
                'user_id' => $user->id,
                'target_route' => $this->mustChangePasswordRouteForUser($user),
            ], 'info', $request);

            return $this->redirectToMustChangePasswordScreen($user);
        }

        $masterHostGymRedirect = $this->resolveMasterHostGymOwnerRedirect($isMasterHostGymSurface, $user);
        if ($masterHostGymRedirect) {
            AuthFlowLogger::log('auth.session.store.redirect.master_host_gym_owner', [
                'email' => $email,
                'user_id' => $user->id,
                'user_uuid' => $user->uuid,
                'resume_candidate' => $this->isMasterHostGymLoginResumeCandidate($user),
            ], 'info', $request);

            return $masterHostGymRedirect;
        }

        // Cross-server auth flow: if there's a cluster redirect URL in the session,
        // redirect to the issue-token endpoint to generate a cross-server auth token.
        $clusterRedirectUrl = $this->readClusterRedirectUrlFromSession($request, pull: true);
        if ($clusterRedirectUrl !== null && $this->isLegacySsoAuthStrategy()) {
            AuthFlowLogger::log('auth.session.store.redirect.cluster_issue_token', [
                'email' => $email,
                'user_id' => $user->id,
                'cluster_redirect_url' => $clusterRedirectUrl,
            ], 'info', $request);

            return redirect()->route('cluster.auth.issue-token', ['redirect_url' => $clusterRedirectUrl]);
        }

        // Auto-redirect to client node: if the user's gym is hosted on a remote
        // server node (not the admin node), issue a token and redirect them there.
        if (config('cluster.node_role') === 'admin' && $this->isLegacySsoAuthStrategy()) {
            $redirect = $this->autoRedirectToClientNode($user);
            if ($redirect) {
                AuthFlowLogger::log('auth.session.store.redirect.auto_client_node', [
                    'email' => $email,
                    'user_id' => $user->id,
                ], 'info', $request);

                return $redirect;
            }
        }

        $lifecycleRedirect = $this->resolveLifecycleRedirect($user);
        if ($lifecycleRedirect) {
            AuthFlowLogger::log('auth.session.store.redirect.lifecycle', [
                'email' => $email,
                'user_id' => $user->id,
                'account_status' => $user->account_status ?? null,
            ], 'info', $request);

            return $lifecycleRedirect;
        }

        AuthFlowLogger::log('auth.session.store.redirect.dashboard', [
            'email' => $email,
            'user_id' => $user->id,
            'dashboard_route' => $this->resolveDashboardRouteForUser($user),
        ], 'info', $request);

        return redirect()->intended(route($this->resolveDashboardRouteForUser($user), absolute: false));
    }

    private function prepareSessionForLoginAttempt(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $this->clearTwoFactorSessionState($request);
    }

    public function showGymHostHandoff(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        $handoffPayload = $this->readMasterHostGymHandoffPayload($request);

        if (! $user || ! $this->canUseMasterHostGymLogin($user)) {
            if ($handoffPayload === null) {
                return redirect()->route('gym.login');
            }

            return view('auth.gym-owner-handoff', [
                'owner' => null,
                'gym' => null,
                'gymName' => $handoffPayload['gym_name'],
                'hostUrl' => $handoffPayload['host_url'],
                'hostLabel' => $handoffPayload['host_label'],
                'showSignOut' => false,
            ]);
        }

        $lifecycleRedirect = $this->resolveLifecycleRedirect($user);
        if ($lifecycleRedirect) {
            return $lifecycleRedirect;
        }

        $user->loadMissing('gym');
        $gym = $user->gym;
        if (! $gym instanceof Gym) {
            return redirect()->route($this->resolveDashboardRouteForUser($user));
        }

        $hostUrl = $this->resolveGymOwnerHostUrl($user);
        if ($hostUrl === null) {
            return redirect()->route($this->resolveDashboardRouteForUser($user));
        }

        $hostLabel = parse_url($hostUrl, PHP_URL_HOST);
        $hostLabel = is_string($hostLabel) && $hostLabel !== '' ? $hostLabel : $hostUrl;

        return view('auth.gym-owner-handoff', [
            'owner' => $user,
            'gym' => $gym,
            'gymName' => $gym->name,
            'hostUrl' => $hostUrl,
            'hostLabel' => $hostLabel,
            'showSignOut' => true,
        ]);
    }

    /**
     * Display the 2FA challenge form.
     */
    public function showTwoFactorChallenge(Request $request): View|RedirectResponse
    {
        if (! $request->session()->has('2fa:user_id')) {
            return redirect()->to($this->authSurfaceRedirector->loginUrlForRequest($request));
        }

        return view('auth.two-factor-challenge', [
            'recoveryCodesEnabled' => $this->recoveryCodesEnabled(),
        ]);
    }

    /**
     * Verify the 2FA code.
     */
    public function verifyTwoFactor(Request $request): RedirectResponse
    {
        AuthFlowLogger::log('auth.two_factor.verify.start', [
            'has_code' => $request->filled('code'),
            'has_recovery_code' => $request->filled('recovery_code'),
            'has_pending_2fa_user' => $request->session()->has('2fa:user_id'),
        ], 'info', $request);

        // Same rule as the password step: a Turnstile setup missing a key must
        // not stop everyone finishing their sign-in.
        $turnstileEnabled = LoginRequest::turnstileRequired();

        $validator = Validator::make($request->all(), [
            'code' => ['nullable', 'string'],
            'recovery_code' => ['nullable', 'string'],
            'cf-turnstile-response' => [
                Rule::requiredIf($turnstileEnabled),
                Rule::when($turnstileEnabled, [new ValidCloudflareTurnstile(LoginAttempt::resolveClientIpForRequest($request) ?? (string) $request->ip())]),
            ],
        ], [
            'cf-turnstile-response.required' => 'Please complete the security check.',
        ]);

        $validator->after(function ($v) use ($request) {
            if (! $request->filled('code') && ! $request->filled('recovery_code')) {
                $v->errors()->add('code', 'The code field is required.');
            }

            // Recovery-code sign-in can be turned off from the security settings.
            if ($request->filled('recovery_code') && ! $this->recoveryCodesEnabled()) {
                $v->errors()->add('recovery_code', 'Recovery-code sign-in is disabled. Use your authenticator app code.');
            }
        });

        if ($validator->fails()) {
            AuthFlowLogger::log('auth.two_factor.verify.validation_failed', [
                'errors' => $validator->errors()->toArray(),
            ], 'warning', $request);

            return redirect()->route('two-factor.challenge')
                ->withErrors($validator)
                ->withInput();
        }

        $userId = $request->session()->get('2fa:user_id');
        if (! $userId) {
            AuthFlowLogger::log('auth.two_factor.verify.missing_session_user', [], 'warning', $request);

            return redirect()->to($this->authSurfaceRedirector->loginUrlForRequest($request));
        }

        $user = \App\Models\User::find($userId);
        if (! $user) {
            AuthFlowLogger::log('auth.two_factor.verify.user_not_found', [
                'two_factor_user_id' => $userId,
            ], 'warning', $request);

            return redirect()->to($this->authSurfaceRedirector->loginUrlForRequest($request));
        }

        // The account may have been deactivated after the password step.
        if (DeactivatedAccount::blocksSignIn($user)) {
            LoginAttempt::logFailure(
                $user->email,
                LoginAttempt::METHOD_EMAIL,
                'Account deactivated',
                $user->gym_id,
                LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip(),
                $request->userAgent(),
                [
                    'reason_code' => 'account_deactivated',
                    'auth_surface' => 'two_factor_challenge',
                ]
            );

            $this->clearTwoFactorSessionState($request);

            AuthFlowLogger::log('auth.two_factor.verify.blocked.account_deactivated', [
                'user_id' => $user->id,
                'user_uuid' => $user->uuid,
            ], 'warning', $request);

            return redirect()->to($this->authSurfaceRedirector->loginUrlForRequest($request, $user))->withErrors([
                'email' => DeactivatedAccount::message($user),
            ]);
        }

        // Someone who has the password must not get unlimited guesses at a
        // 6-digit code. The count is per user and IP and outlives the pending
        // login, so entering the password again does not reset it.
        $throttleKey = $this->twoFactorThrottleKey($request, $user);
        if (RateLimiter::tooManyAttempts($throttleKey, self::TWO_FACTOR_MAX_ATTEMPTS)) {
            return $this->endTwoFactorLoginAfterTooManyAttempts($request, $user, $throttleKey);
        }

        $twoFactorGuard = $this->resolveTwoFactorGuard($request);
        $code = $request->input('code') ?: $request->input('recovery_code');

        // The recovery-code setting has to apply to whichever box the code came in.
        if ($code && $this->twoFactorService->verifyLoginCode($user, $code, $this->recoveryCodesEnabled())) {
            RateLimiter::clear($throttleKey);

            $isMasterHostGymSurface = (bool) $request->session()->get('2fa:master_host_gym_surface', false);

            AuthFlowLogger::log('auth.two_factor.verify.code_valid', [
                'user_id' => $user->id,
                'user_uuid' => $user->uuid,
            ], 'info', $request);

            Auth::guard($twoFactorGuard)->login($user);

            if (
                Schema::hasColumn('users', 'approved_at')
                && $user->approved_at === null
                && ! $user->isSoftwareAdmin()
                && ! $this->canBypassApprovalGate($user)
            ) {
                LoginAttempt::logFailure(
                    $user->email,
                    LoginAttempt::METHOD_EMAIL,
                    'Account awaiting admin approval',
                    $user->gym_id,
                    LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip(),
                    $request->userAgent(),
                    [
                        'reason_code' => 'awaiting_admin_approval',
                        'auth_surface' => 'two_factor_challenge',
                    ]
                );

                $this->logoutGuardAndRefreshSession($request, $twoFactorGuard);
                $this->clearTwoFactorSessionState($request);

                AuthFlowLogger::log('auth.two_factor.verify.blocked.awaiting_admin_approval', [
                    'user_id' => $user->id,
                    'user_uuid' => $user->uuid,
                ], 'warning', $request);

                return redirect()->to($this->authSurfaceRedirector->loginUrlForRequest($request, $user))->withErrors([
                    'email' => 'Your account is awaiting system admin approval.',
                ]);
            }

            // Multi-node policy: gym users must sign in on their regional server, not the admin node.
            $clusterRedirectUrl = $this->readClusterRedirectUrlFromSession($request);
            $hasValidClusterRedirectUrl = $clusterRedirectUrl !== null;

            if (
                ! ($isMasterHostGymSurface && $this->canUseMasterHostGymLogin($user))
                && $this->shouldBlockAdminNodeLogin($user, $hasValidClusterRedirectUrl)
            ) {
                $regionalUrl = $user->regionalServerUrl();

                LoginAttempt::logFailure(
                    $user->email,
                    LoginAttempt::METHOD_EMAIL,
                    'Login blocked on admin node',
                    $user->gym_id,
                    LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip(),
                    $request->userAgent(),
                    [
                        'reason_code' => 'blocked_on_admin_node',
                        'auth_surface' => 'two_factor_challenge',
                        'regional_url' => $regionalUrl,
                    ]
                );

                $this->logoutGuardAndRefreshSession($request, $twoFactorGuard);
                $this->clearTwoFactorSessionState($request);

                AuthFlowLogger::log('auth.two_factor.verify.blocked.admin_node_policy', [
                    'user_id' => $user->id,
                    'user_uuid' => $user->uuid,
                    'regional_url' => $regionalUrl,
                ], 'warning', $request);

                $message = 'This account cannot sign in on the admin node. Please sign in on your regional server';
                if ($regionalUrl) {
                    $message .= ': '.$regionalUrl;
                }
                $message .= '.';

                return redirect()->to($this->authSurfaceRedirector->loginUrlForRequest($request, $user))->withErrors([
                    'email' => $message,
                ]);
            }

            $this->clearTwoFactorSessionState($request);
            $request->session()->regenerate();
            $this->enforceSingleSessionPerUser($request, $user);

            AuthFlowLogger::log('auth.two_factor.verify.success', [
                'user_id' => $user->id,
                'user_uuid' => $user->uuid,
                'user_role' => $user->role,
                'user_gym_id' => $user->gym_id,
            ], 'info', $request);

            LoginAttempt::logSuccess(
                $user,
                LoginAttempt::METHOD_EMAIL,
                LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip(),
                $request->userAgent(),
                [
                    'auth_surface' => 'two_factor_challenge',
                ]
            );

            if ($user->must_change_password) {
                AuthFlowLogger::log('auth.two_factor.verify.redirect.must_change_password', [
                    'user_id' => $user->id,
                    'target_route' => $this->mustChangePasswordRouteForUser($user),
                ], 'info', $request);

                return $this->redirectToMustChangePasswordScreen($user);
            }

            $masterHostGymRedirect = $this->resolveMasterHostGymOwnerRedirect($isMasterHostGymSurface, $user);
            if ($masterHostGymRedirect) {
                AuthFlowLogger::log('auth.two_factor.verify.redirect.master_host_gym_owner', [
                    'user_id' => $user->id,
                    'resume_candidate' => $this->isMasterHostGymLoginResumeCandidate($user),
                ], 'info', $request);

                return $masterHostGymRedirect;
            }

            // Cross-server auth flow after 2FA: redirect to issue-token if needed.
            $clusterRedirectUrl = $this->readClusterRedirectUrlFromSession($request, pull: true);
            if ($clusterRedirectUrl !== null && $this->isLegacySsoAuthStrategy()) {
                AuthFlowLogger::log('auth.two_factor.verify.redirect.cluster_issue_token', [
                    'user_id' => $user->id,
                    'cluster_redirect_url' => $clusterRedirectUrl,
                ], 'info', $request);

                return redirect()->route('cluster.auth.issue-token', ['redirect_url' => $clusterRedirectUrl]);
            }

            // Auto-redirect to client node after 2FA.
            if (config('cluster.node_role') === 'admin' && $this->isLegacySsoAuthStrategy()) {
                $redirect = $this->autoRedirectToClientNode($user);
                if ($redirect) {
                    AuthFlowLogger::log('auth.two_factor.verify.redirect.auto_client_node', [
                        'user_id' => $user->id,
                    ], 'info', $request);

                    return $redirect;
                }
            }

            $lifecycleRedirect = $this->resolveLifecycleRedirect($user);
            if ($lifecycleRedirect) {
                AuthFlowLogger::log('auth.two_factor.verify.redirect.lifecycle', [
                    'user_id' => $user->id,
                    'account_status' => $user->account_status ?? null,
                ], 'info', $request);

                return $lifecycleRedirect;
            }

            AuthFlowLogger::log('auth.two_factor.verify.redirect.dashboard', [
                'user_id' => $user->id,
                'dashboard_route' => $this->resolveDashboardRouteForUser($user),
            ], 'info', $request);

            return redirect()->intended(route($this->resolveDashboardRouteForUser($user), absolute: false));
        }

        AuthFlowLogger::log('auth.two_factor.verify.code_invalid', [
            'user_id' => $user->id,
            'user_uuid' => $user->uuid,
        ], 'warning', $request);

        LoginAttempt::logFailure(
            $user->email,
            LoginAttempt::METHOD_EMAIL,
            'Invalid 2FA code',
            $user->gym_id,
            LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip(),
            $request->userAgent(),
            [
                'reason_code' => 'invalid_two_factor_code',
                'auth_surface' => 'two_factor_challenge',
            ]
        );

        RateLimiter::hit($throttleKey, self::TWO_FACTOR_DECAY_SECONDS);
        if (RateLimiter::tooManyAttempts($throttleKey, self::TWO_FACTOR_MAX_ATTEMPTS)) {
            return $this->endTwoFactorLoginAfterTooManyAttempts($request, $user, $throttleKey);
        }

        return redirect()->route('two-factor.challenge')->withErrors([
            'code' => 'The provided two-factor authentication code was invalid.',
        ]);
    }

    private function redirectToMustChangePasswordScreen(object $user): RedirectResponse
    {
        return redirect()
            ->route($this->mustChangePasswordRouteForUser($user))
            ->with('warning', 'Please change your password before continuing.');
    }

    private function mustChangePasswordRouteForUser(object $user): string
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

    private function resolveLoginSurface(Request $request): string
    {
        if ($request->routeIs('admin.login', 'admin.login.store') || $request->is('admin/login')) {
            return 'admin';
        }

        if ($request->routeIs('member.login', 'member.login.store') || $request->is('member/login')) {
            return 'member';
        }

        return 'gym';
    }

    private function resolveAuthGuardForSurface(string $loginSurface): string
    {
        return match ($loginSurface) {
            'admin' => 'admin',
            'member' => 'member',
            default => 'web',
        };
    }

    private function resolveCrossSurfaceAuthenticatedUser(Request $request, string $currentGuard, string $loginSurface): ?object
    {
        foreach (['admin', 'web', 'member'] as $guard) {
            if ($guard === $currentGuard) {
                continue;
            }

            $candidate = Auth::guard($guard)->user();
            if ($candidate !== null && $this->allowsParallelPortalSession($candidate, $loginSurface)) {
                continue;
            }

            if (
                $candidate !== null
                && ! $this->isAllowedLoginRequestForUser($candidate, $request, $loginSurface, false)
            ) {
                return $candidate;
            }
        }

        return null;
    }

    private function allowsParallelPortalSession(object $user, string $loginSurface): bool
    {
        if ($loginSurface === 'admin') {
            return ! (method_exists($user, 'isSoftwareAdmin') && $user->isSoftwareAdmin());
        }

        if ($loginSurface === 'gym') {
            if (method_exists($user, 'isMember') && $user->isMember()) {
                return true;
            }

            return method_exists($user, 'isSoftwareAdmin') && $user->isSoftwareAdmin();
        }

        if ($loginSurface !== 'member') {
            return false;
        }

        if (method_exists($user, 'isSoftwareAdmin') && $user->isSoftwareAdmin()) {
            return true;
        }

        return method_exists($user, 'isStaff') && $user->isStaff();
    }

    /**
     * "Single session per user" (Software Admin → System Settings → Security):
     * completing a sign-in removes the user's other database sessions.
     */
    private function enforceSingleSessionPerUser(Request $request, \App\Models\User $user): void
    {
        try {
            if ((string) config('session.driver') !== 'database') {
                return;
            }

            if (! filter_var(\App\Models\Setting::get('security.session.single_session', false), FILTER_VALIDATE_BOOLEAN)) {
                return;
            }

            \Illuminate\Support\Facades\DB::table((string) config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        } catch (\Throwable) {
            // Session cleanup must never block a successful sign-in.
        }
    }

    /**
     * Recovery-code sign-in toggle (Software Admin → System Settings → Security).
     */
    private function recoveryCodesEnabled(): bool
    {
        try {
            return filter_var(\App\Models\Setting::get('security.two_factor.recovery_codes_enabled', true), FILTER_VALIDATE_BOOLEAN);
        } catch (\Throwable) {
            return true;
        }
    }

    private function twoFactorThrottleKey(Request $request, \App\Models\User $user): string
    {
        return 'two-factor-challenge:'.$user->id.'|'.(LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip());
    }

    /**
     * Drop the pending login so the password has to be entered again.
     */
    private function endTwoFactorLoginAfterTooManyAttempts(Request $request, \App\Models\User $user, string $throttleKey): RedirectResponse
    {
        AuthFlowLogger::log('auth.two_factor.verify.locked_out', [
            'user_id' => $user->id,
            'user_uuid' => $user->uuid,
            'retry_after_seconds' => RateLimiter::availableIn($throttleKey),
        ], 'warning', $request);

        $this->clearTwoFactorSessionState($request);

        $minutes = max(1, (int) ceil(RateLimiter::availableIn($throttleKey) / 60));

        return redirect()->to($this->authSurfaceRedirector->loginUrlForRequest($request, $user))->withErrors([
            'email' => "Too many wrong codes. Wait {$minutes} ".($minutes === 1 ? 'minute' : 'minutes').', then sign in again.',
        ]);
    }

    private function clearTwoFactorSessionState(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $request->session()->forget([
            '2fa:user_id',
            '2fa:master_host_gym_surface',
            '2fa:login_surface',
            '2fa:auth_guard',
        ]);
    }

    private function resolveTwoFactorGuard(Request $request): string
    {
        $sessionGuard = (string) $request->session()->get('2fa:auth_guard', '');
        if (in_array($sessionGuard, ['admin', 'web', 'member'], true)) {
            return $sessionGuard;
        }

        $surface = (string) $request->session()->get('2fa:login_surface', 'gym');

        return $this->resolveAuthGuardForSurface($surface);
    }

    private function logoutGuardAndRefreshSession(Request $request, string $guard): void
    {
        Auth::guard($guard)->logout();

        if ($request->hasSession()) {
            $request->session()->migrate(true);
            $request->session()->regenerateToken();
        }
    }

    private function resolveLogoutGuardForRequest(Request $request): string
    {
        if (
            $request->is('admin')
            || $request->is('admin/*')
            || $request->is('auth/cluster')
            || $request->is('auth/cluster/*')
            || $request->routeIs('admin.*')
        ) {
            return Auth::guard('admin')->check() ? 'admin' : 'web';
        }

        if ($request->is('member') || $request->is('member/*') || $request->routeIs('member.*')) {
            return 'member';
        }

        $referer = trim((string) $request->headers->get('referer', ''));
        if ($referer !== '') {
            $refererPath = parse_url($referer, PHP_URL_PATH);
            $refererPath = is_string($refererPath) ? trim($refererPath, '/') : '';
            if ($refererPath === 'admin' || str_starts_with($refererPath, 'admin/')) {
                return Auth::guard('admin')->check() ? 'admin' : 'web';
            }
            if ($refererPath === 'member' || str_starts_with($refererPath, 'member/')) {
                return 'member';
            }
        }

        $hostContext = $this->resolvedHostContext();
        if ($hostContext?->isMasterHost()) {
            if (Auth::guard('admin')->check()) {
                return 'admin';
            }

            if (Auth::guard('web')->check()) {
                return 'web';
            }

            return Auth::guard('member')->check() ? 'member' : 'web';
        }

        if ($hostContext?->isTenantHost()) {
            if (Auth::guard('member')->check() && ! Auth::guard('web')->check()) {
                return 'member';
            }

            if (Auth::guard('web')->check()) {
                return 'web';
            }

            return Auth::guard('admin')->check() ? 'admin' : 'web';
        }

        if (Auth::guard('member')->check() && ! Auth::guard('web')->check()) {
            return 'member';
        }

        if (Auth::guard('admin')->check() && ! Auth::guard('web')->check()) {
            return 'admin';
        }

        return 'web';
    }

    private function resolveDashboardRouteForUser(object $user): string
    {
        if (method_exists($user, 'isSoftwareAdmin') && $user->isSoftwareAdmin()) {
            return 'dashboard';
        }

        if (method_exists($user, 'isMember') && $user->isMember()) {
            return 'member.dashboard';
        }

        return 'gym.dashboard';
    }

    private function resolveLoginBrandingGym(string $loginSurface): ?Gym
    {
        if ($loginSurface === 'admin') {
            return null;
        }

        $currentGym = app()->bound('current_gym_model') ? app('current_gym_model') : null;
        if ($currentGym instanceof Gym) {
            return $currentGym;
        }

        $surfaceGuard = $this->resolveAuthGuardForSurface($loginSurface);
        $user = Auth::guard($surfaceGuard)->user()
            ?? Auth::guard('web')->user()
            ?? Auth::guard('member')->user();
        if ($user instanceof \App\Models\User) {
            $user->loadMissing('gym');

            return $user->gym instanceof Gym ? $user->gym : null;
        }

        return null;
    }

    private function shouldUseTenantAuthView(string $loginSurface): bool
    {
        if (! in_array($loginSurface, ['gym', 'member'], true)) {
            return false;
        }

        if (! app()->bound(TenantHostContext::class)) {
            return false;
        }

        $hostContext = app(TenantHostContext::class);

        return $hostContext instanceof TenantHostContext && $hostContext->isTenantHost();
    }

    private function crossSurfaceNotice(object $user, string $loginSurface): string
    {
        $currentSurface = match (true) {
            method_exists($user, 'isSoftwareAdmin') && $user->isSoftwareAdmin() => 'admin',
            method_exists($user, 'isMember') && $user->isMember() => 'member',
            default => 'staff',
        };

        $currentPortal = match ($currentSurface) {
            'admin' => 'admin portal',
            'member' => 'member portal',
            default => 'staff portal',
        };

        $targetPortal = match ($loginSurface) {
            'admin' => 'admin portal',
            'member' => 'member portal',
            default => 'staff portal',
        };

        return "You are currently signed in to the {$currentPortal}. Sign out to access the {$targetPortal}.";
    }

    private function isAllowedLoginRequestForUser(
        object $user,
        Request $request,
        string $loginSurface,
        bool $hasClusterRedirect
    ): bool {
        if ($this->isMasterHostGymSurface($request, $loginSurface)) {
            return $this->canUseMasterHostGymLogin($user);
        }

        return $this->isAllowedLoginSurfaceForUser($user, $loginSurface, $hasClusterRedirect);
    }

    private function isAllowedLoginSurfaceForUser(object $user, string $loginSurface, bool $hasClusterRedirect): bool
    {
        if (! method_exists($user, 'isSoftwareAdmin')) {
            return true;
        }

        if ($loginSurface === 'admin') {
            return $user->isSoftwareAdmin();
        }

        if ($loginSurface === 'member') {
            return method_exists($user, 'isMember') ? $user->isMember() : (($user->role ?? null) === 'member');
        }

        // Allow software admins on owner surface only when this is an explicit
        // cluster SSO handoff originating from a client node.
        if ($user->isSoftwareAdmin()) {
            return $hasClusterRedirect;
        }

        return method_exists($user, 'isStaff')
            ? $user->isStaff()
            : (($user->role ?? null) !== 'member');
    }

    /**
     * Determine whether this node is a client-only node (not admin, not
     * hosting tenants on the admin node).  Client-only nodes must
     * authenticate via the admin SSO flow because local user records have
     * random/placeholder passwords.
     */
    private function isClientOnlyNode(): bool
    {
        $role = config('cluster.node_role', 'admin');

        // Legacy SSO mode: explicit client nodes authenticate via admin redirect.
        if ($role === 'client' && $this->isLegacySsoAuthStrategy()) {
            return true;
        }

        // Local auth mode: all nodes authenticate local tenant users.
        return false;
    }

    /**
     * Auto-redirect a user to their gym's client server node.
     *
     * When a user logs in on the admin node and their gym is hosted on a
     * remote client server, we issue a cross-server auth token and redirect
     * them to that server so they land logged in on the correct node.
     *
     * Returns null if the user should stay on the admin node (e.g. software
     * admins, gyms hosted locally, or no server node assigned).
     */
    private function autoRedirectToClientNode($user): ?RedirectResponse
    {
        if (! $this->isLegacySsoAuthStrategy()) {
            return null;
        }

        // Software admins always stay on the admin node.
        if ($user->isSoftwareAdmin()) {
            return null;
        }

        // Load the user's gym and its server node.
        $gym = $user->gym;
        if (! $gym) {
            return null;
        }

        $gym->loadMissing('serverNode');
        $serverNode = $gym->serverNode;

        // No server node or it's the admin node → stay local.
        if (! $serverNode || $serverNode->is_admin_node) {
            return null;
        }

        // The gym is on a remote client node — redirect via issueToken flow.
        // Prefer the gym vanity hostname when available.
        $clientUrl = null;
        if (method_exists($user, 'regionalServerUrl')) {
            $resolved = $user->regionalServerUrl();
            if (is_string($resolved) && trim($resolved) !== '') {
                $clientUrl = rtrim($resolved, '/');
            }
        }

        if ($clientUrl === null || $clientUrl === '') {
            $clientUrl = rtrim((string) $serverNode->url, '/');
        }

        return redirect()->route('cluster.auth.issue-token', [
            'redirect_url' => $clientUrl,
        ]);
    }

    private function isLegacySsoAuthStrategy(): bool
    {
        return (string) config('cluster.auth_strategy', 'local') === 'legacy_sso';
    }

    private function resolvedHostContext(): ?TenantHostContext
    {
        if (! app()->bound(TenantHostContext::class)) {
            return null;
        }

        $hostContext = app(TenantHostContext::class);

        return $hostContext instanceof TenantHostContext ? $hostContext : null;
    }

    private function isMasterHostGymSurface(Request $request, string $loginSurface): bool
    {
        if ($loginSurface !== 'gym') {
            return false;
        }

        if ($request->routeIs('cluster.auth.login', 'cluster.auth.login.store') || $request->is('auth/cluster/login')) {
            return false;
        }

        return $this->resolvedHostContext()?->isMasterHost() === true;
    }

    private function canUseMasterHostGymLogin(object $user): bool
    {
        return method_exists($user, 'isGymOwner') && $user->isGymOwner();
    }

    private function shouldBlockAdminNodeLogin(object $user, bool $hasValidClusterRedirectUrl): bool
    {
        if (config('cluster.node_role') !== 'admin') {
            return false;
        }

        if (method_exists($user, 'isSoftwareAdmin') && $user->isSoftwareAdmin()) {
            return false;
        }

        if ($hasValidClusterRedirectUrl) {
            return false;
        }

        if ($this->isLegacySsoAuthStrategy()) {
            return ! ((bool) config('cluster.admin_hosts_tenants', true));
        }

        return method_exists($user, 'regionalServerUrl') && $user->regionalServerUrl() !== null;
    }

    private function isMasterHostGymLoginResumeCandidate(object $user): bool
    {
        if (! $this->canUseMasterHostGymLogin($user)) {
            return false;
        }

        if (! method_exists($user, 'isPreOnboarding') || ! $user->isPreOnboarding()) {
            return false;
        }

        if (! method_exists($user, 'hasVerifiedRegistrationEmail') || ! $user->hasVerifiedRegistrationEmail()) {
            return false;
        }

        if (method_exists($user, 'hasCompletedOnboardingCheckout') && $user->hasCompletedOnboardingCheckout()) {
            return false;
        }

        $user->loadMissing('gym');
        $gym = $user->gym;

        return $gym instanceof Gym && $gym->server_node_id === null;
    }

    private function resolveMasterHostGymOwnerRedirect(bool $isMasterHostGymSurface, object $user): ?RedirectResponse
    {
        if (! $isMasterHostGymSurface || ! $this->canUseMasterHostGymLogin($user)) {
            return null;
        }

        if ($this->isMasterHostGymLoginResumeCandidate($user)) {
            return $this->resolveLifecycleRedirect($user);
        }

        return \Route::has('gym.login.host')
            ? redirect()->route('gym.login.host')
            : null;
    }

    /**
     * A gym server accepted the password, so the local miss that sent it
     * there was not a wrong guess. The local check has already counted it
     * against the email and IP, and a local success clears that count, so a
     * gym server's success must clear it too. Otherwise an owner whose
     * password only lives on their gym's server is locked out after a few
     * good sign-ins, and while locked out the gym server is never asked.
     *
     * The miss was also saved as a failed sign-in, and enough of those from
     * one IP block that IP for everyone behind it. See
     * recordProxyMatchOnLocalMiss for that row.
     */
    private function forgetLocalMissAfterProxyMatch(LoginRequest $request): void
    {
        RateLimiter::clear($request->throttleKey());
    }

    /**
     * Turns this request's failed sign-in row (the local miss) into the
     * successful sign-in it really was. Called only once the page lets the
     * person through: a sign-in it still refuses keeps its failed row.
     *
     * @return bool whether this request's failed row now records the success
     */
    private function recordProxyMatchOnLocalMiss(Request $request, array $proxyResult): bool
    {
        $attemptId = $request->attributes->get('auth_failed_attempt_id');
        if (! is_numeric($attemptId)) {
            return false;
        }

        try {
            $attempt = LoginAttempt::query()->withoutGymScope()->find((int) $attemptId);
            if (! $attempt instanceof LoginAttempt || $attempt->status !== LoginAttempt::STATUS_FAILED) {
                return false;
            }

            $node = $proxyResult['node'] ?? null;
            $attempt->forceFill([
                'type' => LoginAttempt::TYPE_LOGIN,
                'status' => LoginAttempt::STATUS_SUCCESS,
                'failure_reason' => null,
                'failed_attempts' => 0,
                'context' => array_merge(is_array($attempt->context) ? $attempt->context : [], [
                    'reason_code' => 'proxy_auth_verified',
                    'auth_surface' => 'proxy_auth',
                    'proxy_node' => $node instanceof ServerNode ? $node->url : null,
                ]),
            ])->save();

            return true;
        } catch (\Throwable $e) {
            // The sign-in itself must not fail over its log row.
            Log::warning('Proxy auth: could not update the local failed-attempt row', [
                'attempt_id' => $attemptId,
                'error' => mb_substr($e->getMessage(), 0, 200),
            ]);

            return false;
        }
    }

    private function handleMasterHostGymOwnerProxyAuth(Request $request, array $proxyResult): RedirectResponse
    {
        $proxyUser = is_array($proxyResult['user'] ?? null) ? $proxyResult['user'] : [];
        $proxyRole = (string) ($proxyUser['role'] ?? '');

        if ($proxyRole !== 'gym_owner') {
            return back()->withErrors([
                'email' => 'This sign-in page is only for gym owners. Please use your gym URL to sign in.',
            ]);
        }

        $handoffPayload = $this->buildMasterHostGymHandoffPayload($proxyResult);
        if ($handoffPayload === null) {
            return back()->withErrors([
                'email' => __('auth.failed'),
            ]);
        }

        $this->recordProxyMatchOnLocalMiss($request, $proxyResult);
        $request->session()->put('auth.master_host_gym_handoff', $handoffPayload);

        return redirect()->route('gym.login.host');
    }

    private function buildMasterHostGymHandoffPayload(array $proxyResult): ?array
    {
        $proxyUser = is_array($proxyResult['user'] ?? null) ? $proxyResult['user'] : [];
        $hostUrl = trim((string) ($proxyUser['host_url'] ?? ''));

        if ($hostUrl === '') {
            $gymUuid = trim((string) ($proxyUser['gym_uuid'] ?? ''));
            if ($gymUuid !== '') {
                $gym = Gym::query()->where('uuid', $gymUuid)->first();
                $hostUrl = trim((string) ($this->resolveGymHostUrlFromGym($gym) ?? ''));
            }
        }

        if ($hostUrl === '' && isset($proxyResult['node']) && $proxyResult['node'] instanceof ServerNode) {
            $hostUrl = rtrim(trim((string) $proxyResult['node']->url), '/');
        }

        if ($hostUrl === '') {
            return null;
        }

        $hostLabel = parse_url($hostUrl, PHP_URL_HOST);
        $hostLabel = is_string($hostLabel) && $hostLabel !== '' ? $hostLabel : $hostUrl;

        return [
            'gym_name' => trim((string) ($proxyUser['gym_name'] ?? 'Your gym')) ?: 'Your gym',
            'host_url' => $hostUrl,
            'host_label' => $hostLabel,
        ];
    }

    private function readMasterHostGymHandoffPayload(Request $request): ?array
    {
        $payload = $request->session()->get('auth.master_host_gym_handoff');
        if (! is_array($payload)) {
            return null;
        }

        $gymName = trim((string) ($payload['gym_name'] ?? ''));
        $hostUrl = trim((string) ($payload['host_url'] ?? ''));
        $hostLabel = trim((string) ($payload['host_label'] ?? ''));

        if ($hostUrl === '') {
            return null;
        }

        if ($hostLabel === '') {
            $parsedHost = parse_url($hostUrl, PHP_URL_HOST);
            $hostLabel = is_string($parsedHost) && $parsedHost !== '' ? $parsedHost : $hostUrl;
        }

        return [
            'gym_name' => $gymName !== '' ? $gymName : 'Your gym',
            'host_url' => $hostUrl,
            'host_label' => $hostLabel,
        ];
    }

    private function resolveGymOwnerHostUrl(object $user): ?string
    {
        if (! $this->canUseMasterHostGymLogin($user)) {
            return null;
        }

        $user->loadMissing('gym.serverNode');
        $gym = $user->gym;

        return $gym instanceof Gym ? $this->resolveGymHostUrlFromGym($gym) : null;
    }

    private function resolveGymHostUrlFromGym(?Gym $gym): ?string
    {
        if (! $gym instanceof Gym) {
            return null;
        }

        $customDomain = strtolower(trim($this->normalizeGymHostValue((string) ($gym->custom_domain ?? '')), '.'));
        if ($customDomain !== '') {
            return 'https://'.$customDomain;
        }

        $subdomain = strtolower(trim((string) ($gym->subdomain ?? ''), '.'));
        $baseDomain = strtolower(trim((string) config('cluster.cloudflare.base_domain', 'gyms.software'), '.'));
        if ($subdomain !== '' && $baseDomain !== '') {
            return 'https://'.$subdomain.'.'.$baseDomain;
        }

        $gym->loadMissing('serverNode');
        $nodeUrl = trim((string) ($gym->serverNode?->url ?? ''));
        if ($nodeUrl !== '') {
            return rtrim($nodeUrl, '/');
        }

        if ((bool) config('cluster.admin_hosts_tenants', true)) {
            $appUrl = trim((string) config('app.url', ''));
            if ($appUrl !== '') {
                return rtrim($appUrl, '/');
            }
        }

        return null;
    }

    private function normalizeGymHostValue(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (str_contains($value, '://')) {
            $parts = parse_url($value);

            return is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        }

        $value = preg_replace('#^https?://#i', '', $value) ?? $value;

        return explode('/', $value, 2)[0];
    }

    private function canBypassApprovalGate(object $user): bool
    {
        return method_exists($user, 'isPreOnboarding')
            && $user->isPreOnboarding()
            && method_exists($user, 'hasVerifiedRegistrationEmail')
            && $user->hasVerifiedRegistrationEmail();
    }

    private function resolveLifecycleRedirect(object $user): ?RedirectResponse
    {
        if (method_exists($user, 'isOnboarding') && $user->isOnboarding() && \Route::has('owner.onboarding.show')) {
            return redirect()->route('owner.onboarding.show');
        }

        if (method_exists($user, 'isPreOnboarding') && $user->isPreOnboarding()) {
            if (method_exists($user, 'hasCompletedOnboardingCheckout') && $user->hasCompletedOnboardingCheckout()) {
                if (\Route::has('register.awaiting-approval')) {
                    return redirect()->route('register.awaiting-approval');
                }

                return redirect()->to($this->authSurfaceRedirector->loginUrlForRequest(request(), $user))->withErrors([
                    'email' => 'Your account is awaiting admin approval.',
                ]);
            }

            // The package step only admits owners who came through the
            // signup wizard. One an admin made by hand gets a 403 there, so
            // they carry on to the portal as EnsureStaffPortalUser lets them.
            if (
                \Route::has('register.packages.show')
                && method_exists($user, 'hasVerifiedRegistrationEmail')
                && $user->hasVerifiedRegistrationEmail()
            ) {
                return redirect()->route('register.packages.show');
            }
        }

        return null;
    }

    /**
     * Attempt proxy authentication against all active client nodes.
     *
     * When a user's record has been purged from the admin node after tenant
     * migration, the admin cannot authenticate them locally. This method
     * iterates all active, non-admin server nodes and asks each one to
     * verify the credentials via the internal API.
     *
     * Each node is asked once with a short timeout: its "no" is an answer,
     * not a failure to retry. The walk stops once it has used up
     * PROXY_AUTH_DEADLINE_SECONDS, so nodes late in the order may go unasked.
     *
     * @return array{user: array, node: ServerNode}|null
     */
    private function tryProxyAuthentication(
        string $email,
        string $password,
        ?string $preferredRedirectUrl = null,
        ?string $clientIp = null
    ): ?array {
        $nodes = $this->resolveProxyCandidateNodes($preferredRedirectUrl, $email);

        if ($nodes->isEmpty()) {
            AuthFlowLogger::log('auth.proxy_auth.no_nodes', [
                'email' => AuthFlowLogger::normalizeEmail($email),
            ], 'warning');

            return null;
        }

        AuthFlowLogger::log('auth.proxy_auth.begin', [
            'email' => AuthFlowLogger::normalizeEmail($email),
            'candidate_node_count' => $nodes->count(),
            'preferred_redirect_url' => $preferredRedirectUrl,
        ], 'warning');

        $connector = app(ServerConnector::class);
        $deadline = now()->addSeconds(self::PROXY_AUTH_DEADLINE_SECONDS);

        foreach ($nodes as $position => $node) {
            if (now()->greaterThanOrEqualTo($deadline)) {
                AuthFlowLogger::log('auth.proxy_auth.deadline_reached', [
                    'email' => AuthFlowLogger::normalizeEmail($email),
                    'nodes_asked' => $position,
                    'nodes_not_asked' => $nodes->count() - $position,
                ], 'warning');

                break;
            }

            try {
                AuthFlowLogger::log('auth.proxy_auth.node_attempt', [
                    'email' => AuthFlowLogger::normalizeEmail($email),
                    'node_id' => $node->id,
                    'node_uuid' => $node->uuid,
                    'node_name' => $node->name,
                    'node_url' => $node->url,
                    'node_status' => $node->status,
                ], 'warning');

                $response = $connector->postToNode(
                    $node,
                    '/api/internal/auth/verify-credentials',
                    [
                        'email' => $email,
                        'password' => $password,
                        'client_ip' => $clientIp,
                    ],
                    min($node->requestTimeoutSeconds(), self::PROXY_AUTH_NODE_TIMEOUT_SECONDS),
                    0,
                    self::PROXY_AUTH_NODE_CONNECT_TIMEOUT_SECONDS,
                );

                AuthFlowLogger::log('auth.proxy_auth.node_response', [
                    'email' => AuthFlowLogger::normalizeEmail($email),
                    'node_id' => $node->id,
                    'node_uuid' => $node->uuid,
                    'success' => $response->json('success'),
                    'message' => $response->json('message'),
                ], $response->successful() ? 'info' : 'warning');

                if ($response->successful() && $response->json('success')) {
                    $userData = $response->json('user');
                    if ($userData) {
                        AuthFlowLogger::log('auth.proxy_auth.node_match', [
                            'email' => AuthFlowLogger::normalizeEmail($email),
                            'node_id' => $node->id,
                            'node_uuid' => $node->uuid,
                            'node_url' => $node->url,
                            'user_uuid' => $userData['uuid'] ?? null,
                            'user_role' => $userData['role'] ?? null,
                            'user_gym_uuid' => $userData['gym_uuid'] ?? null,
                        ], 'info');

                        return ['user' => $userData, 'node' => $node];
                    }
                }
            } catch (\Throwable $e) {
                AuthFlowLogger::log('auth.proxy_auth.node_exception', [
                    'email' => AuthFlowLogger::normalizeEmail($email),
                    'node_id' => $node->id,
                    'node_uuid' => $node->uuid,
                    'node_url' => $node->url,
                    'error' => mb_substr($e->getMessage(), 0, 220),
                ], 'warning');

                Log::warning('Proxy auth: failed to reach node', [
                    'node' => $node->name,
                    'url' => $node->url,
                    'error' => mb_substr($e->getMessage(), 0, 200),
                ]);
            }
        }

        AuthFlowLogger::log('auth.proxy_auth.no_match', [
            'email' => AuthFlowLogger::normalizeEmail($email),
        ], 'warning');

        return null;
    }

    /**
     * Resolve which client nodes should be queried for proxy auth.
     *
     * If this request came from cluster SSO (/auth/cluster/login), prioritize
     * the exact redirect target node and authenticate against that node only.
     * No fallback to other nodes is allowed when a preferred redirect exists.
     *
     * Otherwise every active node is a candidate, most likely first: the
     * node of a gym registered with this email, then the rest, and last the
     * nodes the heartbeat monitor has marked unreachable (they may be back
     * up, so they are still asked).
     */
    private function resolveProxyCandidateNodes(?string $preferredRedirectUrl = null, ?string $email = null): \Illuminate\Support\Collection
    {
        $allClientNodes = ServerNode::where('is_admin_node', false)->get();

        if ($allClientNodes->isEmpty()) {
            return collect();
        }

        if (is_string($preferredRedirectUrl) && trim($preferredRedirectUrl) !== '') {
            $preferredNode = $this->resolveNodeForRedirectUrl($preferredRedirectUrl, $allClientNodes);
            if ($preferredNode) {
                return collect([$preferredNode]);
            }

            return collect();
        }

        $email = mb_strtolower(trim((string) $email));
        $likelyNodeIds = $email === ''
            ? []
            : Gym::query()
                ->where('email', $email)
                ->whereNotNull('server_node_id')
                ->pluck('server_node_id')
                ->map(fn ($id): int => (int) $id)
                ->all();

        return $allClientNodes
            ->filter(fn (ServerNode $node): bool => (string) $node->status === 'active')
            ->sortBy(fn (ServerNode $node): int => match (true) {
                in_array((int) $node->id, $likelyNodeIds, true) => 0,
                (string) $node->health_status === 'unreachable' => 2,
                default => 1,
            })
            ->values();
    }

    /**
     * Find a client server node record that matches a cluster redirect URL.
     */
    private function resolveNodeForRedirectUrl(string $redirectUrl, \Illuminate\Support\Collection $clientNodes): ?ServerNode
    {
        $normalizedRedirect = $this->canonicalizeClusterRedirectUrl($redirectUrl);
        $redirectHost = $this->extractCanonicalHost($redirectUrl);

        return $clientNodes->first(function (ServerNode $node) use ($normalizedRedirect, $redirectHost) {
            $nodeUrl = $this->canonicalizeClusterRedirectUrl((string) $node->url);
            if ($nodeUrl !== null && $normalizedRedirect !== null && $nodeUrl === $normalizedRedirect) {
                return true;
            }

            $nodeHost = $this->extractCanonicalHost((string) $node->url);
            if ($nodeHost === null || $redirectHost === null) {
                return false;
            }

            return $nodeHost === $redirectHost;
        });
    }

    /**
     * Handle a successful proxy authentication result.
     *
     * The user was validated on a remote client node. We issue a cross-server
     * SSO token and redirect them to that node so they land logged in.
     */
    private function handleProxyAuthSuccess(
        LoginRequest $request,
        array $proxyResult,
        ?string $clusterRedirectUrl = null,
        bool $successAlreadyRecorded = false,
    ): RedirectResponse {
        $userData = $proxyResult['user'];
        /** @var ServerNode $node */
        $node = $proxyResult['node'];

        // Log the successful proxy auth, unless the local miss's row was
        // already turned into this success.
        if (! $successAlreadyRecorded) {
            LoginAttempt::logSuccess(
                null,
                LoginAttempt::METHOD_EMAIL,
                LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip(),
                $request->userAgent(),
                [
                    'auth_surface' => 'proxy_auth',
                    'proxy_node' => $node->url,
                ]
            );
        }

        Log::info('Proxy auth: credentials validated by remote node', [
            'email' => $userData['email'] ?? '?',
            'node' => $node->name,
        ]);

        // Build a cross-server auth token for the remote user.
        // We don't have a local user ID, so we embed the user's UUID and
        // the target node URL. The client node's callback already handles
        // user lookup by UUID.
        $token = encrypt([
            'proxy_auth' => true,
            'trace_id' => AuthFlowLogger::traceId($request),
            'token_id' => (string) \Illuminate\Support\Str::uuid(),
            'user_uuid' => $userData['uuid'],
            'user_email' => $userData['email'],
            'user_name' => $userData['name'] ?? '',
            'user_first_name' => $userData['first_name'] ?? '',
            'user_last_name' => $userData['last_name'] ?? '',
            'user_role' => $userData['role'] ?? 'member',
            'user_gym_uuid' => $userData['gym_uuid'] ?? null,
            'user_is_active' => $userData['is_active'] ?? true,
            'issued_at' => now()->timestamp,
            'expires_at' => now()->addMinutes(5)->timestamp,
            'nonce' => \Illuminate\Support\Str::random(16),
        ]);

        $clientUrl = rtrim($node->url, '/');

        // If this login came from cluster SSO, prefer the original callback URL
        // (tenant hostname) as long as it's an allowed redirect target.
        if (is_string($clusterRedirectUrl) && $clusterRedirectUrl !== '') {
            $canonicalRedirectUrl = $this->canonicalizeClusterRedirectUrl($clusterRedirectUrl);
            if ($canonicalRedirectUrl !== null) {
                $clientUrl = $canonicalRedirectUrl;
            }
        }

        $callbackUrl = $clientUrl.'/auth/cluster/callback?'.http_build_query([
            'token' => $token,
        ]);

        AuthFlowLogger::log('auth.proxy_auth.redirect_callback', [
            'email' => AuthFlowLogger::normalizeEmail((string) ($userData['email'] ?? null)),
            'node_id' => $node->id,
            'node_uuid' => $node->uuid,
            'client_url' => $clientUrl,
            'cluster_redirect_url' => $clusterRedirectUrl,
            'token_fingerprint' => AuthFlowLogger::fingerprintToken($token),
        ], 'info', $request);

        return redirect()->away($callbackUrl);
    }

    /**
     * Validate that an external redirect URL is safe for cluster SSO.
     */
    private function isAllowedClusterRedirectUrl(string $url): bool
    {
        $host = $this->extractCanonicalHost($url);
        if ($host === null) {
            return false;
        }

        $baseDomain = config('cluster.cloudflare.base_domain', 'gyms.software');

        if (str_ends_with($host, '.'.$baseDomain)) {
            return true;
        }

        $adminHost = $this->resolveAdminNodeHost();
        if ($adminHost !== '' && $host === $adminHost) {
            return true;
        }

        if ($this->isKnownCustomDomainHost($host)) {
            return true;
        }

        if (app()->environment('local', 'testing') && str_contains($host, 'localhost')) {
            return true;
        }

        return false;
    }

    private function readClusterRedirectUrlFromSession(Request $request, bool $pull = false): ?string
    {
        $raw = $pull
            ? $request->session()->pull('cluster_redirect_url')
            : $request->session()->get('cluster_redirect_url');

        if (! is_string($raw) || trim($raw) === '') {
            AuthFlowLogger::log('auth.cluster_redirect.session.empty', [
                'pull' => $pull,
            ], 'debug', $request);

            return null;
        }

        $canonical = $this->canonicalizeClusterRedirectUrl($raw);
        if ($canonical === null) {
            if (! $pull) {
                $request->session()->forget('cluster_redirect_url');
            }

            AuthFlowLogger::log('auth.cluster_redirect.session.invalid', [
                'pull' => $pull,
                'raw' => $raw,
            ], 'warning', $request);

            return null;
        }

        if (! $pull && $canonical !== $raw) {
            $request->session()->put('cluster_redirect_url', $canonical);
            AuthFlowLogger::log('auth.cluster_redirect.session.normalized', [
                'pull' => $pull,
                'raw' => $raw,
                'canonical' => $canonical,
            ], 'info', $request);
        }

        AuthFlowLogger::log('auth.cluster_redirect.session.resolved', [
            'pull' => $pull,
            'canonical' => $canonical,
        ], 'debug', $request);

        return $canonical;
    }

    private function canonicalizeClusterRedirectUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        $parsed = parse_url($url);
        if (! is_array($parsed)) {
            return null;
        }

        $host = $this->extractCanonicalHost($url);
        if ($host === null || ! $this->isAllowedClusterRedirectUrl($url)) {
            return null;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? 'https'));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $matchedNode = ServerNode::query()
            ->whereNotNull('url')
            ->get(['url'])
            ->first(function (ServerNode $node) use ($host): bool {
                $nodeHost = $this->extractCanonicalHost((string) $node->url);

                return $nodeHost !== null && $nodeHost === $host;
            });

        if ($matchedNode && is_string($matchedNode->url) && trim($matchedNode->url) !== '') {
            return rtrim(trim((string) $matchedNode->url), '/');
        }

        $port = isset($parsed['port']) ? ':'.(int) $parsed['port'] : '';

        return "{$scheme}://{$host}{$port}";
    }

    private function extractCanonicalHost(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || trim($host) === '') {
            return null;
        }

        $normalized = $this->normalizeHost($host);

        return $normalized === '' ? null : $normalized;
    }

    private function normalizeHost(string $host): string
    {
        $normalized = strtolower(trim($host));
        if (str_starts_with($normalized, 'www.')) {
            $normalized = substr($normalized, 4);
        }

        return $normalized;
    }

    private function resolveAdminNodeHost(): string
    {
        $adminNode = $this->resolveAdminNodeFromRegistry();
        if (! $adminNode instanceof ServerNode) {
            return '';
        }

        $url = trim((string) ($adminNode->url ?? ''));
        if ($url === '') {
            return '';
        }

        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? $this->normalizeHost($host) : '';
    }

    private function resolveAdminNodeFromRegistry(): ?ServerNode
    {
        $adminUuid = trim((string) config('cluster.admin_node_uuid', ''));
        if ($adminUuid === '') {
            return null;
        }

        return ServerNode::query()
            ->where('uuid', $adminUuid)
            ->where('is_admin_node', true)
            ->first();
    }

    private function isKnownCustomDomainHost(string $host): bool
    {
        if (! Schema::hasColumn('gyms', 'custom_domain')) {
            return false;
        }

        $normalizedHost = $this->normalizeHost($host);
        if ($normalizedHost === '') {
            return false;
        }

        return Gym::query()
            ->whereRaw('LOWER(custom_domain) = ?', [$normalizedHost])
            ->exists();
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $logoutGuard = $this->resolveLogoutGuardForRequest($request);
        $user = Auth::guard($logoutGuard)->user();
        $clusterLogoutReport = null;

        AuthFlowLogger::log('auth.session.destroy.start', [
            'auth_guard' => $logoutGuard,
            'user_id' => $user?->id,
            'user_uuid' => $user?->uuid,
            'user_role' => $user?->role,
            'user_gym_id' => $user?->gym_id,
        ], 'info', $request);

        // Log logout
        if ($user) {
            LoginAttempt::logLogout(
                $user,
                LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip(),
                $request->userAgent(),
                [
                    'auth_surface' => 'logout',
                ]
            );

            try {
                $clusterLogoutReport = $this->clusterSessionLogoutService->propagateFor($user);
            } catch (\Throwable $e) {
                Log::warning('Cluster logout propagation failed', [
                    'user_id' => $user->id,
                    'user_uuid' => $user->uuid,
                    'message' => mb_substr($e->getMessage(), 0, 300),
                ]);
            }
        }

        Auth::guard($logoutGuard)->logout();

        if ($request->hasSession()) {
            $request->session()->migrate(true);
            $request->session()->regenerateToken();
        }

        AuthFlowLogger::log('auth.session.destroy.complete', [], 'info', $request);

        if (is_array($clusterLogoutReport)) {
            AuthFlowLogger::log('auth.session.destroy.cluster_logout_report', $clusterLogoutReport, 'info', $request);
        }

        return redirect('/');
    }
}
