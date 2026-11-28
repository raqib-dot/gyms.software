<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Models\LoginAttempt;
use App\Models\LoginIpBlock;
use App\Models\LoginIpWhitelist;
use App\Services\LoginSecurityClusterSyncService;
use App\Support\CsvCell;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminLoginAttemptController extends Controller
{
    use ReadsScalarQueryInput;

    private const PER_PAGE_OPTIONS = [25, 50, 100, 200];

    private const TREND_DAY_OPTIONS = [7, 14, 30];

    private const EXPORT_ROW_LIMIT = 10000;

    /**
     * Ensure user is a software admin.
     */
    protected function authorizeAdmin(Request $request): void
    {
        if (!$request->user()->isSoftwareAdmin()) {
            abort(403, 'Unauthorized access.');
        }
    }

    /**
     * Display login attempts with filtering.
     */
    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        return view('admin.login-attempts.index', [
            'loginAttemptsPayload' => $this->buildPayload($request),
        ]);
    }

    /**
     * JSON payload the React page fetches when filters change or on refresh.
     */
    public function data(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json($this->buildPayload($request));
    }

    /**
     * Stream the filtered attempts as CSV.
     */
    public function export(Request $request): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $query = LoginAttempt::query()->withoutGymScope();
        $this->applyFilters($query, $request);

        $rows = $query
            ->with(['gym:id,name', 'user:id,name,email,role,gym_id'])
            ->orderByDesc('created_at')
            ->limit(self::EXPORT_ROW_LIMIT)
            ->get();

        $filename = 'login-attempts-' . now()->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($rows) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, [
                'When', 'Status', 'Type', 'Method', 'Email', 'User', 'Role', 'Gym',
                'IP Address', 'IP Source', 'Proxy', 'Device', 'Location', 'Failure Reason', 'Failed Attempts',
            ]);

            foreach ($rows as $attempt) {
                $context = is_array($attempt->context) ? $attempt->context : [];
                // The email is whatever anyone typed into a login form.
                fputcsv($handle, CsvCell::row([
                    $attempt->created_at?->format('Y-m-d H:i:s'),
                    $attempt->status,
                    $attempt->type,
                    $attempt->method,
                    $attempt->email ?? $attempt->user?->email,
                    $attempt->user?->name,
                    $attempt->user?->role,
                    $attempt->gym?->name,
                    is_string($context['resolved_client_ip'] ?? null) ? $context['resolved_client_ip'] : $attempt->ip_address,
                    $context['ip_source'] ?? null,
                    $context['proxy_type'] ?? null,
                    $attempt->device_type,
                    $attempt->location ?? ($context['cf_ipcountry'] ?? null),
                    $attempt->failure_reason,
                    $attempt->failed_attempts,
                ]));
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * Display one login attempt with full context.
     */
    public function show(Request $request, int $attempt): View
    {
        $this->authorizeAdmin($request);

        $loginAttempt = LoginAttempt::query()
            ->withoutGymScope()
            ->with([
                'gym:id,name',
                'user:id,name,email,role,gym_id',
            ])
            ->findOrFail($attempt);

        $context = is_array($loginAttempt->context) ? $loginAttempt->context : [];
        ksort($context);
        $activeIpBlock = $loginAttempt->ip_address
            ? LoginIpBlock::activeForIp((string) $loginAttempt->ip_address)
            : null;

        return view('admin.login-attempts.show', [
            'attempt' => $loginAttempt,
            'context' => $context,
            'activeIpBlock' => $activeIpBlock,
        ]);
    }

    public function blockIp(Request $request): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'ip_address' => ['required', 'ip'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:43200'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $ipAddress = (string) $data['ip_address'];
        $durationMinutes = isset($data['duration_minutes']) ? (int) $data['duration_minutes'] : null;
        $reason = isset($data['reason']) ? trim((string) $data['reason']) : null;
        $currentClientIp = LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip();

        if (is_string($currentClientIp) && filter_var($currentClientIp, FILTER_VALIDATE_IP) && $ipAddress === $currentClientIp) {
            $selfBlockMessage = 'Refused: this is your current admin IP. Ask another software admin to manage this rule if required.';

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $selfBlockMessage,
                ], 422);
            }

            return redirect()
                ->route('admin.login-attempts.index', $request->query())
                ->withErrors(['ip_address' => $selfBlockMessage]);
        }

        $block = LoginIpBlock::block(
            $ipAddress,
            $request->user()?->id,
            $durationMinutes,
            $reason,
            [
                'source' => 'admin_login_attempts_page',
                'admin_user_id' => $request->user()?->id,
            ]
        );

        $adminBypassActive = LoginIpBlock::isAdminBypassWhitelisted($ipAddress, 'software_admin');
        $actingAdminUserId = is_numeric($request->user()?->id) ? (int) $request->user()->id : null;
        $actingSessionId = $request->hasSession() ? (string) $request->session()->getId() : null;
        $actingSessionId = is_string($actingSessionId) && trim($actingSessionId) !== '' ? trim($actingSessionId) : null;
        $terminatedAdminSessions = $adminBypassActive
            ? 0
            : LoginIpBlock::terminateActiveSessionsForIp(
                $ipAddress,
                'software_admin',
                $actingAdminUserId,
                $actingSessionId
            );

        LoginAttempt::logBlocked(
            null,
            LoginAttempt::METHOD_EMAIL,
            'IP manually disabled from admin security controls',
            null,
            $ipAddress,
            null,
            $block->blocked_until,
            [
                'reason_code' => 'manual_ip_block',
                'auth_surface' => 'admin_login_attempts_page',
                'ip_block_id' => $block->id,
                'admin_user_id' => $request->user()?->id,
                'terminated_admin_sessions' => $terminatedAdminSessions,
                'admin_bypass_active' => $adminBypassActive,
            ]
        );

        $message = "IP {$ipAddress} has been disabled for login attempts.";
        if ($terminatedAdminSessions > 0) {
            $message .= " {$terminatedAdminSessions} active admin session(s) were terminated.";
        }
        if ($adminBypassActive) {
            $message .= ' Admin bypass whitelist is active for this IP, so software-admin sessions were preserved.';
        }

        $syncResult = app(LoginSecurityClusterSyncService::class)->syncIpBlockUpsert(
            $block,
            terminateSessions: !$adminBypassActive,
            sessionRole: null
        );

        $warning = ($syncResult['failed'] ?? 0) > 0 && is_string($syncResult['message'] ?? null)
            ? $syncResult['message']
            : null;

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'warning' => $warning,
            ]);
        }

        $redirect = redirect()
            ->route('admin.login-attempts.index', $request->query())
            ->with('success', $message);

        if ($warning !== null) {
            $redirect->with('warning', $warning);
        }

        return $redirect;
    }

    public function unblockIp(Request $request, LoginIpBlock $blockedIp): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $ipAddress = (string) $blockedIp->ip_address;
        $blockedIp->unblock();

        $syncResult = app(LoginSecurityClusterSyncService::class)->syncIpBlockRemoval($ipAddress);

        $message = "IP {$ipAddress} has been re-enabled.";
        $warning = ($syncResult['failed'] ?? 0) > 0 && is_string($syncResult['message'] ?? null)
            ? $syncResult['message']
            : null;

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'warning' => $warning,
            ]);
        }

        $redirect = redirect()
            ->route('admin.login-attempts.index', $request->query())
            ->with('success', $message);

        if ($warning !== null) {
            $redirect->with('warning', $warning);
        }

        return $redirect;
    }

    public function whitelistIp(Request $request): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'cidr' => ['required', 'string', 'max:64'],
            'label' => ['nullable', 'string', 'max:255'],
            'expires_minutes' => ['nullable', 'integer', 'min:1', 'max:525600'],
        ]);

        $normalizedRange = LoginIpWhitelist::normalizeRange((string) $data['cidr']);
        if ($normalizedRange === null) {
            $invalidMessage = 'Whitelist entry must be a valid IP or CIDR range.';

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $invalidMessage,
                ], 422);
            }

            return redirect()
                ->route('admin.login-attempts.index', $request->query())
                ->withErrors(['cidr' => $invalidMessage]);
        }

        $expiresMinutes = isset($data['expires_minutes']) ? (int) $data['expires_minutes'] : null;

        $whitelistEntry = LoginIpWhitelist::query()->updateOrCreate(
            ['cidr' => $normalizedRange],
            [
                'label' => isset($data['label']) ? trim((string) $data['label']) : null,
                'created_by_user_id' => $request->user()?->id,
                'is_active' => true,
                'expires_at' => $expiresMinutes ? now()->addMinutes($expiresMinutes) : null,
                'context' => [
                    'source' => 'admin_login_attempts_page',
                    'admin_user_id' => $request->user()?->id,
                ],
            ]
        );

        $syncResult = app(LoginSecurityClusterSyncService::class)->syncWhitelistUpsert($whitelistEntry);

        $message = "Admin whitelist added for {$normalizedRange}.";
        $warning = ($syncResult['failed'] ?? 0) > 0 && is_string($syncResult['message'] ?? null)
            ? $syncResult['message']
            : null;

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'warning' => $warning,
            ]);
        }

        $redirect = redirect()
            ->route('admin.login-attempts.index', $request->query())
            ->with('success', $message);

        if ($warning !== null) {
            $redirect->with('warning', $warning);
        }

        return $redirect;
    }

    public function removeWhitelistIp(Request $request, LoginIpWhitelist $whitelistedIp): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $range = (string) $whitelistedIp->cidr;
        $whitelistedIp->is_active = false;
        $whitelistedIp->expires_at = now();
        $whitelistedIp->save();

        $syncResult = app(LoginSecurityClusterSyncService::class)->syncWhitelistRemoval($range);

        $message = "Admin whitelist removed for {$range}.";
        $warning = ($syncResult['failed'] ?? 0) > 0 && is_string($syncResult['message'] ?? null)
            ? $syncResult['message']
            : null;

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'warning' => $warning,
            ]);
        }

        $redirect = redirect()
            ->route('admin.login-attempts.index', $request->query())
            ->with('success', $message);

        if ($warning !== null) {
            $redirect->with('warning', $warning);
        }

        return $redirect;
    }

    /**
     * Everything the React login attempts page needs, in one payload.
     *
     * @return array<string, mixed>
     */
    private function buildPayload(Request $request): array
    {
        $perPage = (int) $request->integer('per_page', self::PER_PAGE_OPTIONS[0]);
        if (!in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = self::PER_PAGE_OPTIONS[0];
        }

        $trendDays = (int) $request->integer('days', self::TREND_DAY_OPTIONS[0]);
        if (!in_array($trendDays, self::TREND_DAY_OPTIONS, true)) {
            $trendDays = self::TREND_DAY_OPTIONS[0];
        }

        $baseQuery = LoginAttempt::query()->withoutGymScope();
        $this->applyFilters($baseQuery, $request);

        $statusCounts = (clone $baseQuery)
            ->selectRaw('status, COUNT(*) as aggregate_count')
            ->groupBy('status')
            ->pluck('aggregate_count', 'status')
            ->mapWithKeys(fn ($count, $status): array => [(string) $status => (int) $count]);

        $stats = [
            'total' => (int) $statusCounts->sum(),
            'success' => (int) ($statusCounts[LoginAttempt::STATUS_SUCCESS] ?? 0),
            'failed' => (int) ($statusCounts[LoginAttempt::STATUS_FAILED] ?? 0),
            'blocked' => (int) ($statusCounts[LoginAttempt::STATUS_BLOCKED] ?? 0),
            'uniqueIps' => (clone $baseQuery)->whereNotNull('ip_address')->distinct('ip_address')->count('ip_address'),
        ];

        $activeIpBlocks = LoginIpBlock::query()
            ->active()
            ->with('blockedBy:id,name,email')
            ->orderByDesc('updated_at')
            ->get();
        $activeIpWhitelists = LoginIpWhitelist::query()
            ->active()
            ->with('createdBy:id,name,email')
            ->orderByDesc('updated_at')
            ->get();
        $activeIpBlocksByAddress = $activeIpBlocks->keyBy('ip_address');

        $currentClientIp = LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip();
        $currentClientIp = is_string($currentClientIp) ? $currentClientIp : null;

        $paginator = (clone $baseQuery)
            ->with([
                'gym:id,name',
                'user:id,name,email,role,gym_id',
            ])
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->withQueryString();

        $attempts = collect($paginator->items())
            ->map(fn (LoginAttempt $attempt): array => $this->presentAttempt(
                $attempt,
                $activeIpBlocksByAddress,
                $currentClientIp,
                $request
            ))
            ->values()
            ->all();

        return [
            'generatedAt' => now()->toIso8601String(),
            'timezone' => (string) config('app.timezone', 'UTC'),
            'stats' => $stats,
            'deltas' => $this->buildDayOverDayDeltas(),
            'security' => [
                'blockedIpCount' => $activeIpBlocks->count(),
                'whitelistCount' => $activeIpWhitelists->count(),
                'whitelistExpiringSoon' => $activeIpWhitelists
                    ->filter(fn (LoginIpWhitelist $entry): bool => $entry->expires_at !== null && $entry->expires_at->lte(now()->addDays(7)))
                    ->count(),
                'repeatFailureIps24h' => $this->countRepeatFailureIps(),
            ],
            'trend' => $this->buildTrend($trendDays),
            'methods' => $this->buildMethodBreakdown($trendDays),
            'blocks' => $activeIpBlocks
                ->map(fn (LoginIpBlock $block): array => [
                    'id' => $block->id,
                    'ipAddress' => (string) $block->ip_address,
                    'reason' => $block->reason,
                    'blockedUntil' => $block->blocked_until?->toIso8601String(),
                    'blockedUntilDisplay' => $block->blocked_until?->format('M j, Y H:i'),
                    'blockedBy' => $block->blockedBy?->name,
                    'unblockUrl' => route('admin.login-attempts.unblock-ip', ['blockedIp' => $block->id]),
                ])
                ->values()
                ->all(),
            'whitelists' => $activeIpWhitelists
                ->map(fn (LoginIpWhitelist $entry): array => [
                    'id' => $entry->id,
                    'cidr' => (string) $entry->cidr,
                    'label' => $entry->label,
                    'expiresAt' => $entry->expires_at?->toIso8601String(),
                    'expiresAtDisplay' => $entry->expires_at?->format('M j, Y H:i'),
                    'createdBy' => $entry->createdBy?->name,
                    'removeUrl' => route('admin.login-attempts.unwhitelist-ip', ['whitelistedIp' => $entry->id]),
                ])
                ->values()
                ->all(),
            'attempts' => $attempts,
            'pagination' => [
                'page' => $paginator->currentPage(),
                'perPage' => $paginator->perPage(),
                'total' => $paginator->total(),
                'lastPage' => $paginator->lastPage(),
                'from' => (int) ($paginator->firstItem() ?? 0),
                'to' => (int) ($paginator->lastItem() ?? 0),
            ],
            'filters' => [
                'search' => trim($this->scalarInput($request, 'search', '')),
                'status' => trim($this->scalarInput($request, 'status', '')),
                'type' => trim($this->scalarInput($request, 'type', '')),
                'method' => trim($this->scalarInput($request, 'method', '')),
                'gym_id' => is_numeric($request->input('gym_id')) ? (string) (int) $request->input('gym_id') : '',
                'email' => trim($this->scalarInput($request, 'email', '')),
                'ip' => trim($this->scalarInput($request, 'ip', '')),
                'date_from' => trim($this->scalarInput($request, 'date_from', '')),
                'date_to' => trim($this->scalarInput($request, 'date_to', '')),
            ],
            'trendDays' => $trendDays,
            'options' => [
                'statuses' => [
                    ['value' => LoginAttempt::STATUS_SUCCESS, 'label' => 'Success'],
                    ['value' => LoginAttempt::STATUS_FAILED, 'label' => 'Failed'],
                    ['value' => LoginAttempt::STATUS_BLOCKED, 'label' => 'Blocked'],
                ],
                'types' => [
                    ['value' => LoginAttempt::TYPE_LOGIN, 'label' => 'Login'],
                    ['value' => LoginAttempt::TYPE_LOGOUT, 'label' => 'Logout'],
                    ['value' => LoginAttempt::TYPE_FAILED, 'label' => 'Failed Login'],
                    ['value' => LoginAttempt::TYPE_PIN, 'label' => 'PIN'],
                    ['value' => LoginAttempt::TYPE_BIOMETRIC, 'label' => 'Biometric'],
                ],
                'methods' => [
                    ['value' => LoginAttempt::METHOD_EMAIL, 'label' => 'Email/Password'],
                    ['value' => LoginAttempt::METHOD_PIN, 'label' => 'PIN'],
                    ['value' => LoginAttempt::METHOD_BIOMETRIC, 'label' => 'Biometric'],
                    ['value' => LoginAttempt::METHOD_QR_CODE, 'label' => 'QR Code'],
                ],
                'gyms' => Gym::query()
                    ->orderBy('name')
                    ->get(['id', 'name'])
                    ->map(fn (Gym $gym): array => ['value' => (string) $gym->id, 'label' => (string) $gym->name])
                    ->values()
                    ->all(),
                'perPage' => self::PER_PAGE_OPTIONS,
                'trendDays' => self::TREND_DAY_OPTIONS,
            ],
            'currentClientIp' => $currentClientIp,
            'defaultBlockMinutes' => (int) config('security.auth.ip_blocking.default_manual_block_minutes', 60),
            'urls' => [
                'data' => route('admin.login-attempts.data'),
                'export' => route('admin.login-attempts.export'),
                'blockIp' => route('admin.login-attempts.block-ip'),
                'whitelistIp' => route('admin.login-attempts.whitelist-ip'),
            ],
            'csrf' => csrf_token(),
        ];
    }

    /**
     * @param Collection<string, LoginIpBlock> $activeIpBlocksByAddress
     *
     * @return array<string, mixed>
     */
    private function presentAttempt(
        LoginAttempt $attempt,
        Collection $activeIpBlocksByAddress,
        ?string $currentClientIp,
        Request $request
    ): array {
        $context = is_array($attempt->context) ? $attempt->context : [];
        $resolvedClientIp = is_string($context['resolved_client_ip'] ?? null)
            ? $context['resolved_client_ip']
            : $attempt->ip_address;
        $resolvedClientIp = is_string($resolvedClientIp) ? $resolvedClientIp : null;

        $activeBlock = $resolvedClientIp !== null ? $activeIpBlocksByAddress->get($resolvedClientIp) : null;
        $isCurrentAdminIp = $currentClientIp !== null && $resolvedClientIp === $currentClientIp;

        $risk = match (true) {
            $attempt->status === LoginAttempt::STATUS_BLOCKED => 'high',
            $attempt->status === LoginAttempt::STATUS_FAILED && (int) $attempt->failed_attempts >= 3 => 'high',
            $attempt->status === LoginAttempt::STATUS_FAILED => 'medium',
            default => 'low',
        };

        $role = is_string($attempt->user?->role) && $attempt->user->role !== ''
            ? ucwords(str_replace('_', ' ', $attempt->user->role))
            : null;

        $location = is_string($attempt->location) && $attempt->location !== ''
            ? $attempt->location
            : (is_string($context['cf_ipcountry'] ?? null) ? $context['cf_ipcountry'] : null);

        return [
            'id' => $attempt->id,
            'when' => [
                'iso' => $attempt->created_at?->toIso8601String(),
                'display' => $attempt->created_at?->format('M j, Y H:i:s'),
                'human' => $attempt->created_at?->diffForHumans(),
            ],
            'status' => $attempt->status,
            'type' => $attempt->type,
            'method' => $attempt->method,
            'account' => [
                'name' => $attempt->user?->name,
                'email' => $attempt->email ?? $attempt->user?->email,
            ],
            'role' => $role,
            'gym' => $attempt->gym?->name,
            'ip' => $resolvedClientIp,
            'ipSource' => is_string($context['ip_source'] ?? null) ? $context['ip_source'] : null,
            'proxyType' => is_string($context['proxy_type'] ?? null) ? $context['proxy_type'] : 'direct',
            'device' => $attempt->device_type,
            'location' => $location,
            'risk' => $risk,
            'failureReason' => $attempt->failure_reason,
            'failedAttempts' => (int) $attempt->failed_attempts,
            'isCurrentAdminIp' => $isCurrentAdminIp,
            'activeBlock' => $activeBlock !== null ? [
                'id' => $activeBlock->id,
                'unblockUrl' => route('admin.login-attempts.unblock-ip', ['blockedIp' => $activeBlock->id]),
            ] : null,
            'showUrl' => route('admin.login-attempts.show', array_merge(['attempt' => $attempt->id], $request->query())),
        ];
    }

    /**
     * Last 24h vs the 24h before, platform-wide (not filtered).
     *
     * @return array<string, array{current: int, previous: int}>
     */
    private function buildDayOverDayDeltas(): array
    {
        $windowCounts = function (Carbon $from, Carbon $to): array {
            $byStatus = LoginAttempt::query()
                ->withoutGymScope()
                ->where('created_at', '>=', $from)
                ->where('created_at', '<', $to)
                ->selectRaw('status, COUNT(*) as aggregate_count')
                ->groupBy('status')
                ->pluck('aggregate_count', 'status')
                ->mapWithKeys(fn ($count, $status): array => [(string) $status => (int) $count]);

            $uniqueIps = LoginAttempt::query()
                ->withoutGymScope()
                ->where('created_at', '>=', $from)
                ->where('created_at', '<', $to)
                ->whereNotNull('ip_address')
                ->distinct('ip_address')
                ->count('ip_address');

            return [
                'total' => (int) $byStatus->sum(),
                'success' => (int) ($byStatus[LoginAttempt::STATUS_SUCCESS] ?? 0),
                'failed' => (int) ($byStatus[LoginAttempt::STATUS_FAILED] ?? 0),
                'blocked' => (int) ($byStatus[LoginAttempt::STATUS_BLOCKED] ?? 0),
                'uniqueIps' => (int) $uniqueIps,
            ];
        };

        $now = now();
        $current = $windowCounts($now->copy()->subDay(), $now);
        $previous = $windowCounts($now->copy()->subDays(2), $now->copy()->subDay());

        $deltas = [];
        foreach ($current as $key => $value) {
            $deltas[$key] = ['current' => $value, 'previous' => (int) ($previous[$key] ?? 0)];
        }

        return $deltas;
    }

    /**
     * Distinct IPs with 3+ failed attempts in the last 24 hours.
     */
    private function countRepeatFailureIps(): int
    {
        return LoginAttempt::query()
            ->withoutGymScope()
            ->where('status', LoginAttempt::STATUS_FAILED)
            ->where('created_at', '>=', now()->subDay())
            ->whereNotNull('ip_address')
            ->select('ip_address')
            ->groupBy('ip_address')
            ->havingRaw('COUNT(*) >= 3')
            ->get()
            ->count();
    }

    /**
     * Daily attempt counts per status over the trend window, platform-wide.
     *
     * @return array<string, mixed>
     */
    private function buildTrend(int $days): array
    {
        $start = now()->subDays($days - 1)->startOfDay();

        $rows = LoginAttempt::query()
            ->withoutGymScope()
            ->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) as day, status, COUNT(*) as aggregate_count')
            ->groupBy('day', 'status')
            ->get();

        $byDay = [];
        foreach ($rows as $row) {
            $byDay[(string) $row->day][(string) $row->status] = (int) $row->aggregate_count;
        }

        $labels = [];
        $series = ['success' => [], 'failed' => [], 'blocked' => []];
        $totals = ['success' => 0, 'failed' => 0, 'blocked' => 0];

        for ($offset = 0; $offset < $days; $offset++) {
            $day = $start->copy()->addDays($offset);
            $key = $day->format('Y-m-d');
            $labels[] = $day->format('M j');

            foreach ($series as $status => $_) {
                $value = (int) ($byDay[$key][$status] ?? 0);
                $series[$status][] = $value;
                $totals[$status] += $value;
            }
        }

        return [
            'days' => $days,
            'labels' => $labels,
            'series' => $series,
            'totals' => $totals,
            'total' => array_sum($totals),
        ];
    }

    /**
     * Sign-in method mix over the trend window, platform-wide.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildMethodBreakdown(int $days): array
    {
        $labels = [
            LoginAttempt::METHOD_EMAIL => 'Email/Password',
            LoginAttempt::METHOD_PIN => 'PIN',
            LoginAttempt::METHOD_BIOMETRIC => 'Biometric',
            LoginAttempt::METHOD_QR_CODE => 'QR Code',
        ];

        $counts = LoginAttempt::query()
            ->withoutGymScope()
            ->where('created_at', '>=', now()->subDays($days - 1)->startOfDay())
            ->selectRaw('method, COUNT(*) as aggregate_count')
            ->groupBy('method')
            ->orderByDesc('aggregate_count')
            ->pluck('aggregate_count', 'method');

        $total = max(1, (int) $counts->sum());

        return $counts
            ->map(fn ($count, $method): array => [
                'method' => (string) $method,
                'label' => $labels[$method] ?? ucfirst(str_replace('_', ' ', (string) $method)),
                'count' => (int) $count,
                'share' => round(((int) $count / $total) * 100, 1),
            ])
            ->values()
            ->all();
    }

    private function applyFilters(Builder $query, Request $request): void
    {
        $search = trim($this->scalarInput($request, 'search', ''));
        if ($search !== '') {
            $query->where(function (Builder $searchQuery) use ($search) {
                $searchQuery->where('email', 'like', "%{$search}%")
                    ->orWhere('ip_address', 'like', "%{$search}%")
                    ->orWhere('failure_reason', 'like', "%{$search}%")
                    ->orWhereHas('user', function (Builder $userQuery) use ($search) {
                        $userQuery->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        $status = trim($this->scalarInput($request, 'status', ''));
        if ($status !== '') {
            $query->where('status', $status);
        }

        $type = trim($this->scalarInput($request, 'type', ''));
        if ($type !== '') {
            $query->where('type', $type);
        }

        $method = trim($this->scalarInput($request, 'method', ''));
        if ($method !== '') {
            $query->where('method', $method);
        }

        $gymId = $request->input('gym_id');
        if (is_numeric($gymId)) {
            $query->where('gym_id', (int) $gymId);
        }

        $email = trim($this->scalarInput($request, 'email', ''));
        if ($email !== '') {
            $query->where('email', 'like', "%{$email}%");
        }

        $ip = trim($this->scalarInput($request, 'ip', ''));
        if ($ip !== '') {
            $query->where('ip_address', 'like', "%{$ip}%");
        }

        $dateFrom = trim($this->scalarInput($request, 'date_from', ''));
        if ($dateFrom !== '') {
            try {
                $query->where('created_at', '>=', Carbon::parse($dateFrom)->startOfDay());
            } catch (\Throwable) {
                // Ignore invalid date filters.
            }
        }

        $dateTo = trim($this->scalarInput($request, 'date_to', ''));
        if ($dateTo !== '') {
            try {
                $query->where('created_at', '<=', Carbon::parse($dateTo)->endOfDay());
            } catch (\Throwable) {
                // Ignore invalid date filters.
            }
        }
    }
}
