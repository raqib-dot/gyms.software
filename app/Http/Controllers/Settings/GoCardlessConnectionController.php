<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ConnectGoCardlessRequest;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\ServerNode;
use App\Services\GoCardlessPartnerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

class GoCardlessConnectionController extends Controller
{
    public const CALLBACK_RESULT_QUERY_KEY = 'gocardless_connect_result';

    public const CALLBACK_MESSAGE_QUERY_KEY = 'gocardless_connect_message';

    public function start(ConnectGoCardlessRequest $request, GoCardlessPartnerService $partnerService): RedirectResponse
    {
        if (!$request->user()?->canManageGym()) {
            abort(403);
        }

        if (!GymPaymentConnection::storageReady()) {
            return $this->storageUnavailableRedirect();
        }

        $gym = Gym::findOrFail($request->user()->gym_id);
        $environment = (string) $request->validated('environment', 'sandbox');
        $state = Str::random(40);

        try {
            $redirectUri = $this->oauthRedirectUriForGym($gym);
        } catch (RuntimeException $e) {
            return redirect()
                ->route('settings.integrations')
                ->with('error', $e->getMessage());
        }

        if (!$partnerService->isConnectReady()) {
            return redirect()
                ->route('settings.integrations')
                ->with('error', 'GoCardless is not ready yet. The platform partner credentials still need to be configured on the admin node.');
        }

        $request->session()->put('gocardless_connect_state', $state);
        $request->session()->put('gocardless_connect_context', [
            'gym_id' => $gym->id,
            'environment' => $environment,
            'started_by_user_id' => (int) $request->user()->id,
        ]);
        Cache::put($this->stateCacheKey($state), [
            'gym_id' => $gym->id,
            'environment' => $environment,
            'started_by_user_id' => (int) $request->user()->id,
        ], now()->addMinutes(30));

        try {
            $authorizationUrl = $partnerService->buildAuthorizationUrl(
                $redirectUri,
                $state,
                $environment,
                (string) $request->validated('initial_view', 'login'),
                $partnerService->authorizationPrefillFor($gym, $request->user()),
            );
            $this->recordGoCardlessOauthAudit($gym, 'started', '', $environment);

            return redirect()->away($authorizationUrl);
        } catch (RuntimeException) {
            return redirect()
                ->route('settings.integrations')
                ->with('error', 'GoCardless is not ready yet. The platform partner credentials still need to be configured on the admin node.');
        }
    }

    public function callback(Request $request, GoCardlessPartnerService $partnerService): RedirectResponse
    {
        $currentUser = $request->user();
        if ($currentUser !== null && !$currentUser->canManageGym()) {
            abort(403);
        }

        if (!GymPaymentConnection::storageReady()) {
            $request->session()->forget([
                'gocardless_connect_state',
                'gocardless_connect_context',
            ]);
            $providedState = trim((string) $request->query('state', ''));
            if ($providedState !== '') {
                Cache::forget($this->stateCacheKey($providedState));
            }

            return $this->storageUnavailableRedirect();
        }

        $expectedState = (string) $request->session()->get('gocardless_connect_state', '');
        $providedState = trim((string) $request->query('state', ''));
        $code = trim((string) $request->query('code', ''));
        $sessionContext = $request->session()->get('gocardless_connect_context', []);
        $context = [];

        if ($providedState === '' || $code === '') {
            return $this->callbackErrorRedirect($request, 'GoCardless connection could not be verified.');
        }

        $usedCachedState = false;
        if ($expectedState !== '' && hash_equals($expectedState, $providedState)) {
            $context = is_array($sessionContext) ? $sessionContext : [];
        } elseif ($expectedState !== '') {
            // This browser started a different connection. Refuse rather
            // than finish one it did not start, and spend the stray state.
            Cache::forget($this->stateCacheKey($providedState));

            return $this->callbackErrorRedirect($request, 'GoCardless connection could not be verified. Please start the connection again from this window.');
        } else {
            // GoCardless can send the gym back to a different host (the node
            // callback), where this session is not visible. The state is then
            // checked against the single-use copy saved when the flow started.
            $cachedContext = Cache::pull($this->stateCacheKey($providedState));
            if (is_array($cachedContext)) {
                $context = $cachedContext;
                $usedCachedState = true;
            }
        }

        if (!is_array($context) || !array_key_exists('gym_id', $context)) {
            return $this->callbackErrorRedirect($request, 'GoCardless connection could not be verified.');
        }

        // Signed in here, the person finishing must be the one who started.
        $startedByUserId = (int) ($context['started_by_user_id'] ?? 0);
        if ($usedCachedState && $currentUser !== null && $startedByUserId > 0 && (int) $currentUser->id !== $startedByUserId) {
            return $this->callbackErrorRedirect($request, 'GoCardless connection could not be verified. Please start the connection again.');
        }

        $gymId = (int) ($context['gym_id'] ?? 0);
        $gym = Gym::query()->find($gymId);
        if (!$gym) {
            return $this->callbackErrorRedirect($request, 'GoCardless connection could not be completed because the gym context is missing.');
        }

        if ($currentUser !== null && (int) $currentUser->gym_id !== (int) $gym->id) {
            return $this->callbackErrorRedirect($request, 'GoCardless connection could not be completed for this gym user session.', $gym);
        }

        $environment = (string) ($context['environment'] ?? 'sandbox');
        try {
            $redirectUri = $this->oauthRedirectUriForGym($gym);
        } catch (RuntimeException $e) {
            return $this->callbackErrorRedirect($request, $e->getMessage(), $gym);
        }

        $connection = null;
        try {
            $payload = $partnerService->exchangeCodeForToken($code, $redirectUri, $environment);
            $connection = $partnerService->persistConnection($gym, $environment, $payload);
        } catch (RuntimeException $exception) {
            $this->recordGoCardlessOauthAudit($gym, 'failed', $exception->getMessage(), $environment);

            return $this->callbackErrorRedirect($request, 'GoCardless connection could not be completed. Please retry after the platform partner settings have been checked.', $gym);
        }

        $this->recordGoCardlessOauthAudit($gym, 'succeeded', '', $environment);

        $request->session()->forget([
            'gocardless_connect_state',
            'gocardless_connect_context',
        ]);
        Cache::forget($this->stateCacheKey($providedState));

        $verification = $partnerService->connectionVerificationSummary($connection);
        if (!(bool) ($verification['is_ready_for_payments'] ?? false)) {
            $message = trim((string) ($verification['message'] ?? ''));
            $onboardingUrl = trim((string) ($verification['onboarding_url'] ?? ''));

            if ($message === '') {
                $message = 'GoCardless connected, but account verification is still pending before payments can start.';
            }

            if ($onboardingUrl !== '') {
                $message .= ' Complete setup in GoCardless: ' . $onboardingUrl;
            }

            return $this->callbackErrorRedirect(
                $request,
                $message,
                $gym
            );
        }

        if ($currentUser !== null && $currentUser->canManageGym()) {
            return redirect()->to($this->gymSettingsUrlForGym($gym))
                ->with('success', 'GoCardless connected successfully.');
        }

        return redirect()
            ->to($this->gymSettingsUrlWithCallbackResult(
                $gym,
                'success',
                'GoCardless connected successfully.'
            ));
    }

    public function disconnect(Request $request, GoCardlessPartnerService $partnerService): RedirectResponse
    {
        if (!$request->user()?->canManageGym()) {
            abort(403);
        }

        if (!GymPaymentConnection::storageReady()) {
            return $this->storageUnavailableRedirect();
        }

        $gym = Gym::findOrFail($request->user()->gym_id);

        try {
            $partnerService->disconnect($gym);
        } catch (RuntimeException $e) {
            return redirect()->route('settings.integrations')->with('error', $e->getMessage());
        }

        return redirect()->route('settings.integrations')->with('success', 'GoCardless disconnected.');
    }

    /**
     * Record an OAuth connect phase for the admin partner activity feed.
     */
    protected function recordGoCardlessOauthAudit(Gym $gym, string $phase, string $message = '', string $environment = ''): void
    {
        try {
            AuditLog::query()->create([
                'gym_id' => $gym->exists ? $gym->id : null,
                'user_id' => auth()->id(),
                'auditable_type' => 'App\\Models\\System',
                'auditable_id' => 0,
                'event' => 'gocardless_connect_oauth',
                'old_values' => null,
                'new_values' => array_filter([
                    'phase' => $phase,
                    'gym_uuid' => (string) $gym->uuid,
                    'gym_name' => (string) $gym->name,
                    'environment' => $environment,
                    'message' => $message,
                ], static fn (string $value): bool => $value !== ''),
                'ip_address' => request()->ip(),
                'user_agent' => (string) request()->userAgent(),
                'url' => request()->fullUrl(),
                'notes' => 'GoCardless connect OAuth '.$phase,
            ]);
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::warning('Failed to persist GoCardless OAuth audit record', [
                'error' => $exception->getMessage(),
            ]);
        }
    }

    protected function storageUnavailableRedirect(): RedirectResponse
    {
        return redirect()
            ->route('settings.integrations')
            ->with('error', 'GoCardless connection storage is not available on this node yet. Run the latest migrations on this node, then retry.');
    }

    protected function oauthRedirectUriForGym(Gym $gym): string
    {
        $relativeCallbackPath = route('settings.integrations.gocardless.connect.callback', [], false);

        [$currentNode, $isAdminNode] = $this->resolveCurrentNodeFromRegistry();
        $this->assertGymHostedOnCurrentNode($gym, $currentNode, $isAdminNode);

        $origin = $this->originFromUrl((string) ($currentNode->url ?? ''));
        if ($origin === null) {
            throw new RuntimeException(
                'GoCardless connect is blocked: the current node URL is not configured correctly in the server registry.'
            );
        }

        return rtrim($origin, '/') . $relativeCallbackPath;
    }

    /**
     * @return array{0: ServerNode, 1: bool}
     */
    protected function resolveCurrentNodeFromRegistry(): array
    {
        $nodeRole = (string) config('cluster.node_role', 'admin');
        $isAdminNode = $nodeRole === 'admin';

        if ($isAdminNode) {
            $adminNode = $this->resolveAdminNodeFromRegistry();

            if (!$adminNode) {
                throw new RuntimeException(
                    'GoCardless connect is blocked: admin node registry entry is missing.'
                );
            }

            return [$adminNode, true];
        }

        $currentNodeUuid = trim((string) config('cluster.node_id', ''));
        if ($currentNodeUuid === '') {
            throw new RuntimeException(
                'GoCardless connect is blocked: CLUSTER_NODE_ID is missing on this node.'
            );
        }

        $currentNode = ServerNode::query()
            ->where('uuid', $currentNodeUuid)
            ->first();

        if (!$currentNode) {
            throw new RuntimeException(
                'GoCardless connect is blocked: this node is missing from the server registry.'
            );
        }

        return [$currentNode, false];
    }

    protected function resolveAdminNodeFromRegistry(): ?ServerNode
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

    protected function assertGymHostedOnCurrentNode(Gym $gym, ServerNode $currentNode, bool $isAdminNode): void
    {
        if ($isAdminNode) {
            if ($gym->server_node_id !== null) {
                throw new RuntimeException(
                    'GoCardless connect is blocked: this gym is assigned to a client node. Open integrations on that gym node URL.'
                );
            }

            return;
        }

        if ($gym->server_node_id === null) {
            throw new RuntimeException(
                'GoCardless connect is blocked: this gym is not assigned to a hosting node.'
            );
        }

        if ((int) $gym->server_node_id !== (int) $currentNode->id) {
            throw new RuntimeException(
                'GoCardless connect is blocked: this gym is assigned to a different node than the current server.'
            );
        }
    }

    protected function originFromUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }

        $scheme = strtolower(trim((string) ($parts['scheme'] ?? '')));
        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if ($scheme === '' || $host === '') {
            return null;
        }

        $origin = $scheme . '://' . $host;

        if (isset($parts['port']) && is_numeric($parts['port'])) {
            $origin .= ':' . (int) $parts['port'];
        }

        return $origin;
    }

    protected function stateCacheKey(string $state): string
    {
        return 'gocardless:connect:state:' . trim($state);
    }

    protected function callbackErrorRedirect(Request $request, string $message, ?Gym $gym = null): RedirectResponse
    {
        $currentUser = $request->user();
        if ($currentUser !== null && $currentUser->canManageGym()) {
            if ($gym instanceof Gym) {
                return redirect()->to($this->gymSettingsUrlForGym($gym))->with('error', $message);
            }

            return redirect()->route('settings.integrations')->with('error', $message);
        }

        if ($gym instanceof Gym) {
            return redirect()->to($this->gymSettingsUrlWithCallbackResult($gym, 'error', $message));
        }

        return redirect()->to($this->defaultGymLoginUrl())->with('error', $message);
    }

    protected function gymSettingsUrlForGym(Gym $gym): string
    {
        return rtrim($this->gymBaseUrlForGym($gym), '/') . route('settings.integrations', [], false);
    }

    protected function gymSettingsUrlWithCallbackResult(Gym $gym, string $result, string $message): string
    {
        return $this->appendQueryToUrl(
            $this->gymSettingsUrlForGym($gym),
            [
                self::CALLBACK_RESULT_QUERY_KEY => $result,
                self::CALLBACK_MESSAGE_QUERY_KEY => $message,
            ]
        );
    }

    protected function gymLoginUrlForGym(Gym $gym): string
    {
        return rtrim($this->gymBaseUrlForGym($gym), '/') . route('gym.login', [], false);
    }

    protected function gymBaseUrlForGym(Gym $gym): string
    {
        $customDomain = $this->normalizeHost((string) ($gym->custom_domain ?? ''));
        if ($customDomain !== '') {
            return 'https://' . $customDomain;
        }

        $subdomain = strtolower(trim((string) ($gym->subdomain ?? ''), '.'));
        $baseDomain = strtolower(trim((string) config('cluster.cloudflare.base_domain', 'gyms.software'), '.'));
        if ($subdomain !== '' && $baseDomain !== '') {
            return 'https://' . $subdomain . '.' . $baseDomain;
        }

        return $this->defaultGymBaseUrl();
    }

    protected function defaultGymBaseUrl(): string
    {
        $adminUrl = trim((string) config('cluster.admin_url', ''));
        if ($adminUrl !== '') {
            return rtrim($adminUrl, '/');
        }

        return rtrim((string) config('app.url', ''), '/');
    }

    protected function defaultGymLoginUrl(): string
    {
        return rtrim($this->defaultGymBaseUrl(), '/') . route('gym.login', [], false);
    }

    protected function normalizeHost(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (str_contains($value, '://')) {
            $parts = parse_url($value);
            $value = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        } else {
            $value = preg_replace('#^https?://#i', '', $value) ?? $value;
            $value = explode('/', $value, 2)[0];
        }

        return strtolower(trim($value, '.'));
    }

    /**
     * @param  array<string, string>  $query
     */
    protected function appendQueryToUrl(string $url, array $query): string
    {
        $separator = str_contains($url, '?') ? '&' : '?';

        return $url . $separator . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
