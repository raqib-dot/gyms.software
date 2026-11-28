<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Models\LoginAttempt;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\AuthFlowLogger;
use App\Services\ServerConnector;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

/**
 * ClusterAuthController
 *
 * Handles the cross-server authentication flow:
 *
 * 1. Client server detects unauthenticated user → redirects to admin's
 *    /auth/cluster/login?redirect_url=<client-origin>
 * 2. Admin authenticates the user (normal login) → issues a time-limited encrypted token
 * 3. Admin redirects back to client server's /auth/cluster/callback?token=...
 * 4. Client server validates the token with admin → creates local session
 *
 * Failover: When admin is unreachable, client nodes use cached auth responses
 * for recently-validated users (configurable TTL via cluster.auth_cache_ttl).
 */
class ClusterAuthController extends Controller
{
    /**
     * [Admin Node] Generate a cross-server auth token and redirect back.
     *
     * This is called after the user has successfully logged in on the admin
     * server and needs to be redirected to their tenant's client server.
     */
    public function issueToken(Request $request): RedirectResponse
    {
        if (!$this->isLegacySsoEnabled()) {
            return redirect()->route('cluster.auth.login', [
                'redirect_url' => (string) $request->input('redirect_url', ''),
            ])->withErrors([
                'email' => 'Cross-server SSO is disabled on this node.',
            ]);
        }

        AuthFlowLogger::log('auth.cluster.issue_token.start', [
            'redirect_url_raw' => (string) $request->input('redirect_url'),
        ], 'info', $request);

        $user = Auth::user();

        if (!$user) {
            AuthFlowLogger::log('auth.cluster.issue_token.no_authenticated_user', [], 'warning', $request);
            return redirect()->route('cluster.auth.login', [
                'redirect_url' => (string) $request->input('redirect_url', ''),
            ]);
        }

        $redirectUrl = $this->canonicalizeRedirectUrl($request->input('redirect_url'));

        if (!$redirectUrl || !$this->isAllowedRedirectUrl($redirectUrl)) {
            AuthFlowLogger::log('auth.cluster.issue_token.invalid_redirect', [
                'user_id' => $user->id,
                'user_uuid' => $user->uuid,
                'redirect_url' => $redirectUrl,
            ], 'warning', $request);
            return redirect()->route('dashboard');
        }

        // Create a short-lived encrypted token.
        $token = encrypt([
            'user_id' => $user->id,
            'gym_id' => $user->gym_id,
            'role' => $user->role,
            'trace_id' => AuthFlowLogger::traceId($request),
            'token_id' => (string) \Illuminate\Support\Str::uuid(),
            'issued_at' => now()->timestamp,
            'expires_at' => now()->addMinutes(5)->timestamp,
            'nonce' => \Illuminate\Support\Str::random(16),
        ]);

        $callbackUrl = rtrim($redirectUrl, '/') . '/auth/cluster/callback?' . http_build_query([
            'token' => $token,
        ]);

        AuthFlowLogger::log('auth.cluster.issue_token.generated', [
            'user_id' => $user->id,
            'user_uuid' => $user->uuid,
            'user_role' => $user->role,
            'user_gym_id' => $user->gym_id,
            'redirect_url' => $redirectUrl,
            'callback_url' => $callbackUrl,
            'token_fingerprint' => AuthFlowLogger::fingerprintToken($token),
        ], 'info', $request);

        // Gym users should not remain logged in on the admin node after SSO.
        // This prevents tenant routes from being accessible on the admin domain
        // when a user hits the wrong hostname and is redirected back to their
        // regional server.
        if (!$user->isSoftwareAdmin()) {
            Auth::guard('web')->logout();

            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            AuthFlowLogger::log('auth.cluster.issue_token.admin_session_terminated', [
                'user_id' => $user->id,
                'user_uuid' => $user->uuid,
            ], 'info', $request);
        }

        return redirect()->away($callbackUrl);
    }

    /**
     * [Client Node] Receive the auth token callback and create a local session.
     *
     * When the admin server is unreachable, falls back to a cached validation
     * response for recently-validated users.
     */
    public function callback(Request $request): RedirectResponse
    {
        $token = $request->input('token');

        AuthFlowLogger::log('auth.cluster.callback.start', [
            'has_token' => is_string($token) && $token !== '',
            'token_fingerprint' => AuthFlowLogger::fingerprintToken(is_string($token) ? $token : null),
        ], 'info', $request);

        if (!$token) {
            AuthFlowLogger::log('auth.cluster.callback.missing_token', [], 'warning', $request);
            return redirect()->route('gym.login')->withErrors([
                'email' => 'Authentication token missing.',
            ]);
        }

        $tokenHash = hash('sha256', (string) $token);
        $localConsumedKey = 'cluster_auth_token_client_consumed:' . $tokenHash;
        if (Cache::has($localConsumedKey)) {
            AuthFlowLogger::log('auth.cluster.callback.replay_blocked_local_cache', [
                'token_hash' => $tokenHash,
            ], 'warning', $request);

            return redirect()->route('gym.login')->withErrors([
                'email' => 'Authentication token has already been used.',
            ]);
        }

        // Validate the token with the admin server.
        $connector = app(ServerConnector::class);
        $userData = null;
        $cacheKey = 'cluster_auth:' . $tokenHash;
        $cacheTtl = (int) config('cluster.auth_cache_ttl', 300);
        $validationRejectedByAdmin = false;
        AuthFlowLogger::log('auth.cluster.callback.validate_token.begin', [
            'cache_key' => $cacheKey,
            'cache_ttl_seconds' => $cacheTtl,
        ], 'info', $request);

        $debugInfo = [];

        try {
            $clientIp = LoginAttempt::resolveClientIpForRequest($request);

            $response = $connector->postToAdmin('/api/internal/auth/validate-token', [
                'token' => $token,
                'client_ip' => $clientIp,
            ]);

            if ($response->successful() && $response->json('success')) {
                $userData = $response->json('user');
                AuthFlowLogger::log('auth.cluster.callback.validate_token.success', [
                    'user_id' => $userData['id'] ?? null,
                    'user_uuid' => $userData['uuid'] ?? null,
                    'user_email' => AuthFlowLogger::normalizeEmail($userData['email'] ?? null),
                    'user_role' => $userData['role'] ?? null,
                    'user_gym_uuid' => $userData['gym_uuid'] ?? null,
                ], 'info', $request);

                // Cache the successful validation for failover.
                if ($userData && $cacheTtl > 0) {
                    Cache::put($cacheKey, $userData, $cacheTtl);
                    AuthFlowLogger::log('auth.cluster.callback.cache_put', [
                        'cache_key' => $cacheKey,
                        'cache_ttl_seconds' => $cacheTtl,
                    ], 'debug', $request);
                }
            } else {
                // Token validation rejected by admin node — log the response.
                $validationRejectedByAdmin = true;
                $debugInfo = [
                    'status' => $response->status(),
                    'message' => $response->json('message'),
                    'debug' => $response->json('debug'),
                ];

                Log::warning('Cluster SSO: token validation failed', [
                    'admin_url' => $this->resolveAdminNodeBaseUrl(),
                    'response_status' => $response->status(),
                    'response_message' => $response->json('message'),
                    'response_debug' => $response->json('debug'),
                ]);

                AuthFlowLogger::log('auth.cluster.callback.validate_token.rejected', [
                    'http_status' => $response->status(),
                    'message' => $response->json('message'),
                    'debug' => $response->json('debug'),
                ], 'warning', $request);
            }
        } catch (\Throwable $e) {
            // Admin unreachable — try the cache.
            $userData = Cache::get($cacheKey);

            $debugInfo = [
                'exception' => $e->getMessage(),
                'admin_url' => $this->resolveAdminNodeBaseUrl(),
            ];

            Log::error('Cluster SSO: admin server unreachable', [
                'admin_url' => $this->resolveAdminNodeBaseUrl(),
                'error' => $e->getMessage(),
            ]);

            AuthFlowLogger::log('auth.cluster.callback.validate_token.exception', [
                'error' => mb_substr($e->getMessage(), 0, 220),
                'cache_hit' => $userData !== null,
            ], 'warning', $request);
        }

        // If the request failed but didn't throw, also check cache.
        if ($userData === null && $cacheTtl > 0 && !$validationRejectedByAdmin) {
            $userData = Cache::get($cacheKey);
            AuthFlowLogger::log('auth.cluster.callback.cache_fallback', [
                'cache_hit' => $userData !== null,
                'cache_key' => $cacheKey,
            ], $userData !== null ? 'info' : 'warning', $request);
        }

        if (!$userData || (!isset($userData['id']) && !isset($userData['uuid']))) {
            $errorMessage = 'Authentication failed.';

            // In local/testing, show detailed debug info.
            if (app()->environment('local', 'testing') && !empty($debugInfo)) {
                $errorMessage .= ' Debug: ' . json_encode($debugInfo, JSON_UNESCAPED_SLASHES);
            } else {
                // In production, still surface the admin's error message (without debug payload)
                // to make cluster misconfiguration easier to diagnose.
                if (!empty($debugInfo['status']) && !empty($debugInfo['message'])) {
                    $errorMessage .= ' Admin validation error: ' . $debugInfo['message'] . ' (HTTP ' . $debugInfo['status'] . ').';
                    $errorMessage .= ' (Check NODE_ID and CLUSTER_API_TOKEN on this node.)';
                } else {
                    $errorMessage .= ' The admin server may be unreachable.';
                }
            }

            AuthFlowLogger::log('auth.cluster.callback.userdata_invalid', [
                'debug_info' => $debugInfo,
            ], 'warning', $request);

            return redirect()->route('gym.login')->withErrors([
                'email' => $errorMessage,
            ]);
        }

        $localConsumeTtl = max(1, $cacheTtl > 0 ? $cacheTtl : 300);
        if (!Cache::add($localConsumedKey, true, $localConsumeTtl)) {
            AuthFlowLogger::log('auth.cluster.callback.replay_blocked_local_consume', [
                'token_hash' => $tokenHash,
            ], 'warning', $request);

            return redirect()->route('gym.login')->withErrors([
                'email' => 'Authentication token has already been used.',
            ]);
        }

        // Resolve the local gym_id by UUID (IDs differ between nodes).
        $localGymId = null;
        if (!empty($userData['gym_uuid'])) {
            $localGym = Gym::withoutGlobalScopes()->where('uuid', $userData['gym_uuid'])->first();
            $localGymId = $localGym?->id;
        }

        AuthFlowLogger::log('auth.cluster.callback.local_gym_resolution', [
            'user_uuid' => $userData['uuid'] ?? null,
            'user_email' => AuthFlowLogger::normalizeEmail($userData['email'] ?? null),
            'incoming_gym_uuid' => $userData['gym_uuid'] ?? null,
            'local_gym_id' => $localGymId,
        ], $localGymId !== null ? 'info' : 'warning', $request);

        $isSoftwareAdmin = ($userData['role'] ?? null) === 'software_admin';
        if (!$isSoftwareAdmin && $localGymId === null) {
            Log::warning('Cluster SSO callback: unable to resolve local gym for non-admin user', [
                'email' => $userData['email'] ?? null,
                'uuid' => $userData['uuid'] ?? null,
                'gym_uuid' => $userData['gym_uuid'] ?? null,
                'node_role' => config('cluster.node_role'),
            ]);

            AuthFlowLogger::log('auth.cluster.callback.blocked.missing_local_gym', [
                'user_uuid' => $userData['uuid'] ?? null,
                'user_email' => AuthFlowLogger::normalizeEmail($userData['email'] ?? null),
                'gym_uuid' => $userData['gym_uuid'] ?? null,
            ], 'warning', $request);

            return redirect()->route('gym.login')->withErrors([
                'email' => 'Your account could not be mapped to a gym on this server. Please contact support.',
            ]);
        }

        // Find local user by UUID first, then fallback to email in case UUIDs changed.
        // Include soft-deleted users so we restore instead of creating duplicates.
        $userQuery = User::withoutGlobalScopes()->withTrashed();
        $user = null;

        if (!empty($userData['uuid'])) {
            $user = (clone $userQuery)->where('uuid', $userData['uuid'])->first();
        }

        if (!$user && !empty($userData['email'])) {
            $user = (clone $userQuery)->where('email', $userData['email'])->first();
        }

        AuthFlowLogger::log('auth.cluster.callback.local_user_lookup', [
            'lookup_uuid' => $userData['uuid'] ?? null,
            'lookup_email' => AuthFlowLogger::normalizeEmail($userData['email'] ?? null),
            'matched_user_id' => $user?->id,
            'matched_user_uuid' => $user?->uuid,
            'matched_user_role' => $user?->role,
            'matched_user_gym_id' => $user?->gym_id,
        ], $user ? 'info' : 'warning', $request);

        $syncPayload = [
            'uuid' => $userData['uuid'] ?? null,
            'name' => $userData['name'] ?? ($userData['email'] ?? 'User'),
            'first_name' => $userData['first_name'] ?? null,
            'last_name' => $userData['last_name'] ?? null,
            'email' => $userData['email'] ?? null,
            'role' => $userData['role'] ?? 'member',
            'is_active' => $userData['is_active'] ?? true,
            'approved_at' => now(),
        ];

        if ($localGymId !== null) {
            $syncPayload['gym_id'] = $localGymId;
        }

        if (!$user) {
            // The user exists on the admin server but not locally.
            // Create a local record for session purposes.
            $user = User::withoutGlobalScopes()->create(array_merge($syncPayload, [
                'password' => bcrypt(\Illuminate\Support\Str::random(32)),
            ]));

            AuthFlowLogger::log('auth.cluster.callback.local_user_created', [
                'user_id' => $user->id,
                'user_uuid' => $user->uuid,
                'user_role' => $user->role,
                'user_gym_id' => $user->gym_id,
            ], 'info', $request);
        } else {
            if (method_exists($user, 'trashed') && $user->trashed()) {
                $user->restore();
                AuthFlowLogger::log('auth.cluster.callback.local_user_restored', [
                    'user_id' => $user->id,
                    'user_uuid' => $user->uuid,
                ], 'info', $request);
            }

            $user->fill($syncPayload);
            $user->save();

            AuthFlowLogger::log('auth.cluster.callback.local_user_synced', [
                'user_id' => $user->id,
                'user_uuid' => $user->uuid,
                'user_role' => $user->role,
                'user_gym_id' => $user->gym_id,
            ], 'info', $request);
        }

        // Log the user in locally.
        Auth::login($user);
        $request->session()->regenerate();

        AuthFlowLogger::log('auth.cluster.callback.login_success', [
            'user_id' => $user->id,
            'user_uuid' => $user->uuid,
            'redirect' => route('dashboard', absolute: false),
        ], 'info', $request);

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * [Client Node] Redirect unauthenticated users to the admin for login.
     */
    public function redirectToAdmin(Request $request): RedirectResponse
    {
        if (!$this->isLegacySsoEnabled()) {
            return redirect()->route('gym.login');
        }

        $adminUrl = $this->resolveAdminNodeBaseUrl();
        if ($adminUrl === null) {
            AuthFlowLogger::log('auth.cluster.redirect_to_admin.admin_node_unresolved', [
                'current_url' => $request->fullUrl(),
            ], 'warning', $request);

            return redirect()->route('gym.login')->withErrors([
                'email' => 'Cluster routing error: admin node URL is missing from the server registry.',
            ]);
        }

        $tenantOrigin = $request->getSchemeAndHttpHost();
        $canonicalTenantOrigin = $this->canonicalizeRedirectUrl($tenantOrigin) ?? $tenantOrigin;
        $loginUrl = $adminUrl . '/auth/cluster/login?' . http_build_query([
            'redirect_url' => $canonicalTenantOrigin,
        ]);

        AuthFlowLogger::log('auth.cluster.redirect_to_admin', [
            'admin_url' => $adminUrl,
            'current_url' => $request->fullUrl(),
            'tenant_origin' => $tenantOrigin,
            'canonical_tenant_origin' => $canonicalTenantOrigin,
            'login_url' => $loginUrl,
        ], 'info', $request);

        return redirect()->away($loginUrl);
    }

    /**
     * Validate that the redirect URL belongs to a known gym subdomain.
     */
    private function isAllowedRedirectUrl(string $url): bool
    {
        $host = $this->extractCanonicalHost($url);
        if ($host === null) {
            return false;
        }

        $baseDomain = config('cluster.cloudflare.base_domain', 'gyms.software');

        // Allow any subdomain of the base domain.
        if (str_ends_with($host, '.' . $baseDomain)) {
            return true;
        }

        // Allow the admin URL itself.
        $adminHost = $this->resolveAdminNodeHost();
        if ($adminHost !== '' && $host === $adminHost) {
            return true;
        }

        if ($this->isKnownCustomDomainHost($host)) {
            return true;
        }

        // In development, allow localhost.
        if (app()->environment('local', 'testing') && str_contains($host, 'localhost')) {
            return true;
        }

        return false;
    }

    private function canonicalizeRedirectUrl(mixed $url): ?string
    {
        if (!is_string($url)) {
            return null;
        }

        $url = trim($url);
        if ($url === '') {
            return null;
        }

        $parsed = parse_url($url);
        if (!is_array($parsed)) {
            return null;
        }

        $host = $this->extractCanonicalHost($url);
        if ($host === null) {
            return null;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? 'https'));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $matchedNodeUrl = ServerNode::query()
            ->whereNotNull('url')
            ->get(['url'])
            ->first(function (ServerNode $node) use ($host): bool {
                $nodeHost = $this->extractCanonicalHost((string) $node->url);
                return $nodeHost !== null && $nodeHost === $host;
            });

        if ($matchedNodeUrl && is_string($matchedNodeUrl->url) && trim($matchedNodeUrl->url) !== '') {
            return rtrim(trim((string) $matchedNodeUrl->url), '/');
        }

        $port = isset($parsed['port']) ? ':' . (int) $parsed['port'] : '';

        return "{$scheme}://{$host}{$port}";
    }

    private function extractCanonicalHost(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || trim($host) === '') {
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

    private function resolveAdminNodeBaseUrl(): ?string
    {
        $adminNode = $this->resolveAdminNodeFromRegistry();
        if (!$adminNode instanceof ServerNode) {
            return null;
        }

        $url = trim((string) ($adminNode->url ?? ''));

        return $url !== '' ? rtrim($url, '/') : null;
    }

    private function resolveAdminNodeHost(): string
    {
        $adminUrl = $this->resolveAdminNodeBaseUrl();
        if ($adminUrl === null) {
            return '';
        }

        $host = parse_url($adminUrl, PHP_URL_HOST);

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
        if (!Schema::hasColumn('gyms', 'custom_domain')) {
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

    private function isLegacySsoEnabled(): bool
    {
        return (string) config('cluster.auth_strategy', 'local') === 'legacy_sso';
    }
}
