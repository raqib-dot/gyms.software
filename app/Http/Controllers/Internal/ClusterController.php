<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\ClusterSyncJob;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\GymPaymentConnection;
use App\Models\LoginIpBlock;
use App\Models\LoginIpWhitelist;
use App\Models\Membership;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\ShopCategory;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopProduct;
use App\Models\User;
use App\Models\WebcamCapture;
use App\Services\AuthFlowLogger;
use App\Services\BillingStorageBootstrapper;
use App\Services\ClusterGymHostingReport;
use App\Services\ClusterSessionLogoutService;
use App\Services\ClusterUserDirectorySyncService;
use App\Services\GoCardlessAdvancedFeaturesService;
use App\Services\GoCardlessPartnerService;
use App\Services\GymDataPurgeService;
use App\Services\GymPackageCatalogService;
use App\Services\HardwareCatalogService;
use App\Services\HardwareCheckoutService;
use App\Services\HardwareOrderService;
use App\Services\PackageAddonConfigService;
use App\Services\SmsCatalogueService;
use App\Services\SingleDbDependentRows;
use App\Services\SingleDbTenantPackageImporter;
use App\Services\StripeApplicationFeeService;
use App\Services\StripeBillingConfigService;
use App\Services\StripeConnectStaleResetService;
use App\Services\StripeConnectedAccountService;
use App\Services\StripePartnerService;
use App\Services\TenantFileTransferService;
use App\Services\TenantMoveSecrets;
use App\Services\TenantPhotoPackageImporter;
use App\Services\TwilioConfigService;
use App\Support\Billing\PlatformCurrency;
use App\Support\MemberFilePaths;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Handles internal API requests between cluster nodes.
 *
 * All routes in this controller are protected by the
 * ValidateInternalApiRequest middleware.
 */
class ClusterController extends Controller
{
    /**
     * Stats schema version. Increment when the stats response structure changes.
     */
    private const STATS_VERSION = 4;

    private const USER_DIRECTORY_SHADOW_SYNC_ENABLED = false;

    /**
     * Cache key prefix (plus the gym uuid) for directory syncs the admin
     * ignored because they came from a node that does not host the gym.
     * cluster:audit-gym-hosting reads it.
     */
    public const IGNORED_GYM_DIRECTORY_SYNC_CACHE_PREFIX = 'cluster:gym-directory-sync-ignored:';

    /**
     * The only roles a client node may write through the user directory sync.
     * Platform accounts (software_admin) live on the admin and are never
     * a client node's to create, change or delete.
     */
    private const DIRECTORY_SYNC_GYM_ROLES = [
        User::ROLE_GYM_OWNER,
        User::ROLE_GYM_MANAGER,
        User::ROLE_GYM_FRONT_DESK,
        User::ROLE_GYM_COACH,
        User::ROLE_MEMBER,
    ];

    /**
     * Ping — lightweight connectivity / auth check.
     */
    public function ping(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'node_role' => config('cluster.node_role'),
            'node_id' => config('cluster.node_id'),
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Admin → Node: list .log files in storage/logs.
     */
    public function listLogs(): JsonResponse
    {
        $logDir = storage_path('logs');
        $files = [];
        $meta = [];
        if (is_dir($logDir)) {
            $items = scandir($logDir);
            if ($items !== false) {
                foreach ($items as $item) {
                    $path = $logDir.DIRECTORY_SEPARATOR.$item;
                    if (str_ends_with($item, '.log') && is_file($path)) {
                        $files[] = $item;
                        $meta[] = [
                            'name' => $item,
                            'size' => (int) @filesize($path),
                            'mtime' => date('c', (int) @filemtime($path)),
                        ];
                    }
                }
            }
            rsort($files);
        }

        // files_meta is additive; older admin nodes keep reading bare `files`.
        return response()->json(['success' => true, 'files' => $files, 'files_meta' => $meta]);
    }

    /**
     * Admin → Node: read the tail of a specific log file.
     */
    public function readLog(Request $request): JsonResponse
    {
        $file = (string) ($request->input('file') ?? '');
        if ($file === '' || str_contains($file, '/') || str_contains($file, '\\') || str_contains($file, '..') || ! str_ends_with($file, '.log')) {
            return response()->json(['success' => false, 'message' => 'Invalid filename.'], 400);
        }
        $path = storage_path('logs'.DIRECTORY_SEPARATOR.$file);
        if (! is_file($path)) {
            return response()->json(['success' => false, 'message' => 'File not found.'], 404);
        }
        $content = @file_get_contents($path);
        if ($content === false) {
            return response()->json(['success' => false, 'message' => 'Could not read file.'], 500);
        }
        $maxBytes = 1024 * 1024;
        $truncated = false;
        if (strlen($content) > $maxBytes) {
            $content = substr($content, -$maxBytes);
            $truncated = true;
        }
        $lines = explode("\n", $content);
        if (count($lines) > 4000) {
            $lines = array_slice($lines, -4000);
            $truncated = true;
        }
        $out = implode("\n", $lines);
        if ($truncated) {
            $out = "[... truncated to last portion ...]\n".$out;
        }

        return response()->json(['success' => true, 'content' => $out, 'file' => $file]);
    }

    /**
     * Heartbeat — client nodes report stats to the admin node.
     */
    public function heartbeat(Request $request): JsonResponse
    {
        if (config('cluster.node_role') !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Only admin accepts heartbeats.'], 400);
        }

        $callerNodeId = app()->has('cluster_caller_node_id')
            ? app('cluster_caller_node_id')
            : null;

        if (! $callerNodeId) {
            return response()->json(['success' => false, 'message' => 'Unknown caller.'], 400);
        }

        $node = ServerNode::where('uuid', $callerNodeId)->first();

        if (! $node) {
            return response()->json(['success' => false, 'message' => 'Node not found.'], 404);
        }

        $stats = $request->input('stats', []);
        $stats = is_array($stats) ? $stats : [];

        // Gyms the node holds and does not bill, because our records do not
        // put them on it. Most are copies a move left behind. The rest are
        // gyms whose host record here is wrong, which nothing else notices:
        // the Server Nodes page and cluster:monitor-heartbeats warn about
        // those. Only this code writes the key, never the node's own stats,
        // and a node that sends no report (older code, or no list from us
        // yet) has none, so an old one does not linger.
        $stats[ClusterGymHostingReport::STATS_KEY] = null;
        if (is_array($request->input('gyms_not_billed_here'))) {
            try {
                $stats[ClusterGymHostingReport::STATS_KEY] = app(ClusterGymHostingReport::class)->build(
                    $node,
                    $request->input('gyms_not_billed_here'),
                    data_get(is_array($node->stats) ? $node->stats : [], ClusterGymHostingReport::STATS_KEY)
                );
            } catch (\Throwable $e) {
                // Keep the last report rather than clear a warning.
                unset($stats[ClusterGymHostingReport::STATS_KEY]);
                Log::warning('Heartbeat: could not check the gyms a node does not bill', [
                    'node_id' => $node->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $node->recordHeartbeat($stats);

        $payload = ['success' => true];

        // Tell the node which gyms it hosts by our records. Only these change
        // when a gym moves, so this is how the node it left learns to stop
        // billing and emailing the copy left behind (Gym::hostedOnThisNode).
        // Left out when it cannot be read, so the node keeps its last list.
        try {
            $payload['hosted_gym_uuids'] = Gym::withTrashed()
                ->where('server_node_id', $node->id)
                ->pluck('uuid')
                ->filter()
                ->values()
                ->all();
        } catch (\Throwable $e) {
            Log::warning('Heartbeat: could not list the gyms hosted on a node', [
                'node_id' => $node->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json($payload);
    }

    /**
     * Apply admin-managed IP security rules on a client node.
     *
     * This endpoint keeps login_ip_blocks/login_ip_whitelists in sync across
     * cluster nodes so blocked addresses cannot bypass lockouts by switching nodes.
     */
    public function syncIpSecurityRules(Request $request): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        $validated = $request->validate([
            'action' => 'required|string|in:block_upsert,block_remove,whitelist_upsert,whitelist_remove',
            'ip_address' => 'nullable|ip',
            'reason' => 'nullable|string|max:255',
            'blocked_until' => 'nullable|date',
            'context' => 'nullable|array',
            'terminate_sessions' => 'nullable|boolean',
            'session_role' => 'nullable|string|max:64',
            'cidr' => 'nullable|string|max:64',
            'label' => 'nullable|string|max:255',
            'expires_at' => 'nullable|date',
        ]);

        $action = (string) ($validated['action'] ?? '');

        if (in_array($action, ['block_upsert', 'block_remove'], true) && empty($validated['ip_address'])) {
            return response()->json([
                'success' => false,
                'message' => 'ip_address is required for block actions.',
            ], 422);
        }

        if (in_array($action, ['whitelist_upsert', 'whitelist_remove'], true) && empty($validated['cidr'])) {
            return response()->json([
                'success' => false,
                'message' => 'cidr is required for whitelist actions.',
            ], 422);
        }

        if ($action === 'block_upsert') {
            $ipAddress = (string) $validated['ip_address'];
            $blockedUntil = isset($validated['blocked_until'])
                ? Carbon::parse((string) $validated['blocked_until'])
                : now()->addMinutes((int) config('security.auth.ip_blocking.default_manual_block_minutes', 60));

            $context = is_array($validated['context'] ?? null) ? $validated['context'] : [];
            $block = LoginIpBlock::query()->updateOrCreate(
                ['ip_address' => $ipAddress],
                [
                    'reason' => isset($validated['reason']) ? (string) $validated['reason'] : 'Synced manual IP block from admin node.',
                    'blocked_by_user_id' => null,
                    'blocked_until' => $blockedUntil,
                    'is_active' => true,
                    'context' => $context,
                ]
            );

            $terminatedSessions = 0;
            if ((bool) ($validated['terminate_sessions'] ?? false)) {
                $sessionRole = isset($validated['session_role']) && trim((string) $validated['session_role']) !== ''
                    ? trim((string) $validated['session_role'])
                    : null;
                $terminatedSessions = LoginIpBlock::terminateActiveSessionsForIp($ipAddress, $sessionRole);
            }

            return response()->json([
                'success' => true,
                'action' => $action,
                'ip_address' => $ipAddress,
                'ip_block_id' => $block->id,
                'terminated_sessions' => $terminatedSessions,
            ]);
        }

        if ($action === 'block_remove') {
            $ipAddress = (string) $validated['ip_address'];
            $existing = LoginIpBlock::query()->where('ip_address', $ipAddress)->first();
            $removed = false;

            if ($existing !== null) {
                $existing->unblock();
                $removed = true;
            }

            return response()->json([
                'success' => true,
                'action' => $action,
                'ip_address' => $ipAddress,
                'removed' => $removed,
            ]);
        }

        if ($action === 'whitelist_upsert') {
            $normalizedRange = LoginIpWhitelist::normalizeRange((string) $validated['cidr']);
            if ($normalizedRange === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Whitelist entry must be a valid IP or CIDR range.',
                ], 422);
            }

            $expiresAt = isset($validated['expires_at'])
                ? Carbon::parse((string) $validated['expires_at'])
                : null;
            $context = is_array($validated['context'] ?? null) ? $validated['context'] : [];

            $entry = LoginIpWhitelist::query()->updateOrCreate(
                ['cidr' => $normalizedRange],
                [
                    'label' => isset($validated['label']) ? (string) $validated['label'] : null,
                    'created_by_user_id' => null,
                    'is_active' => true,
                    'expires_at' => $expiresAt,
                    'context' => $context,
                ]
            );

            return response()->json([
                'success' => true,
                'action' => $action,
                'cidr' => $entry->cidr,
                'whitelist_id' => $entry->id,
            ]);
        }

        $normalizedRange = LoginIpWhitelist::normalizeRange((string) $validated['cidr']);
        if ($normalizedRange === null) {
            return response()->json([
                'success' => false,
                'message' => 'Whitelist entry must be a valid IP or CIDR range.',
            ], 422);
        }

        $entry = LoginIpWhitelist::query()->where('cidr', $normalizedRange)->first();
        $removed = false;

        if ($entry !== null) {
            $entry->is_active = false;
            $entry->expires_at = now();
            $entry->save();
            $removed = true;
        }

        return response()->json([
            'success' => true,
            'action' => $action,
            'cidr' => $normalizedRange,
            'removed' => $removed,
        ]);
    }

    /**
     * Apply platform GoCardless partner settings on a client node.
     */
    public function syncGoCardlessPartnerSettings(Request $request): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        if ($refusal = $this->refuseRedactedCopy($request)) {
            return $refusal;
        }

        $validated = $request->validate([
            'settings' => ['required', 'array'],
        ]);

        $input = (array) ($validated['settings'] ?? []);
        $resolvedValues = [
            'partner_client_id' => $this->readGoCardlessSyncValue($input, 'services.gocardless.partner_client_id'),
            'partner_client_secret' => $this->readGoCardlessSyncValue($input, 'services.gocardless.partner_client_secret'),
            'partner_scope' => $this->readGoCardlessSyncValue($input, 'services.gocardless.partner_scope'),
            'webhook_secret' => $this->readGoCardlessSyncValue($input, 'services.gocardless.webhook_secret'),
            'webhook_secret_sandbox' => $this->readGoCardlessSyncValue($input, 'services.gocardless.webhook_secret_sandbox'),
            'webhook_secret_live' => $this->readGoCardlessSyncValue($input, 'services.gocardless.webhook_secret_live'),
            'authorize_base_sandbox' => $this->readGoCardlessSyncValue($input, 'services.gocardless.authorize_base_sandbox'),
            'authorize_base_live' => $this->readGoCardlessSyncValue($input, 'services.gocardless.authorize_base_live'),
            'access_token_url_sandbox' => $this->readGoCardlessSyncValue($input, 'services.gocardless.access_token_url_sandbox'),
            'access_token_url_live' => $this->readGoCardlessSyncValue($input, 'services.gocardless.access_token_url_live'),
            'app_fees_enabled' => $this->readGoCardlessSyncValue($input, 'services.gocardless.app_fees_enabled') ?: '0',
            'app_fee_percent' => $this->readGoCardlessSyncValue($input, 'services.gocardless.app_fee_percent') ?: '0',
            'app_fee_fixed_minor' => $this->readGoCardlessSyncValue($input, 'services.gocardless.app_fee_fixed_minor') ?: '0',
            'app_fee_max_minor' => $this->readGoCardlessSyncValue($input, 'services.gocardless.app_fee_max_minor') ?: '0',
            'success_plus_enabled' => $this->readGoCardlessSyncValue($input, 'services.gocardless.success_plus_enabled') ?: '0',
            'protect_plus_enabled' => $this->readGoCardlessSyncValue($input, 'services.gocardless.protect_plus_enabled') ?: '0',
            'protect_plus_mandate_verify' => $this->readGoCardlessSyncValue($input, 'services.gocardless.protect_plus_mandate_verify') ?: 'recommended',
            'outbound_payments_enabled' => $this->readGoCardlessSyncValue($input, 'services.gocardless.outbound_payments_enabled') ?: '0',
        ];

        validator($resolvedValues, [
            'partner_client_id' => ['nullable', 'string', 'max:255'],
            'partner_client_secret' => ['nullable', 'string', 'max:255'],
            'partner_scope' => ['nullable', 'string', 'max:120'],
            'webhook_secret' => ['nullable', 'string', 'max:1024'],
            'webhook_secret_sandbox' => ['nullable', 'string', 'max:1024'],
            'webhook_secret_live' => ['nullable', 'string', 'max:1024'],
            'authorize_base_sandbox' => ['nullable', 'url', 'max:255'],
            'authorize_base_live' => ['nullable', 'url', 'max:255'],
            'access_token_url_sandbox' => ['nullable', 'url', 'max:255'],
            'access_token_url_live' => ['nullable', 'url', 'max:255'],
            'app_fees_enabled' => ['nullable', 'in:0,1,true,false,yes,no,on,off'],
            'app_fee_percent' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'app_fee_fixed_minor' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'app_fee_max_minor' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'success_plus_enabled' => ['nullable', 'in:0,1,true,false,yes,no,on,off'],
            'protect_plus_enabled' => ['nullable', 'in:0,1,true,false,yes,no,on,off'],
            'protect_plus_mandate_verify' => ['nullable', 'in:minimum,recommended,when_available,always'],
            'outbound_payments_enabled' => ['nullable', 'in:0,1,true,false,yes,no,on,off'],
        ])->validate();

        $settingsUpdates = [
            'services.gocardless.partner_client_id' => trim((string) ($resolvedValues['partner_client_id'] ?? '')),
            'services.gocardless.partner_client_secret' => trim((string) ($resolvedValues['partner_client_secret'] ?? '')),
            'services.gocardless.partner_scope' => trim((string) ($resolvedValues['partner_scope'] ?? 'read_write')),
            'services.gocardless.webhook_secret' => trim((string) ($resolvedValues['webhook_secret'] ?? '')),
            'services.gocardless.webhook_secret_sandbox' => trim((string) ($resolvedValues['webhook_secret_sandbox'] ?? '')),
            'services.gocardless.webhook_secret_live' => trim((string) ($resolvedValues['webhook_secret_live'] ?? '')),
            'services.gocardless.authorize_base_sandbox' => trim((string) ($resolvedValues['authorize_base_sandbox'] ?? '')),
            'services.gocardless.authorize_base_live' => trim((string) ($resolvedValues['authorize_base_live'] ?? '')),
            'services.gocardless.access_token_url_sandbox' => trim((string) ($resolvedValues['access_token_url_sandbox'] ?? '')),
            'services.gocardless.access_token_url_live' => trim((string) ($resolvedValues['access_token_url_live'] ?? '')),
            'services.gocardless.app_fees_enabled' => $this->normalizeBooleanString($resolvedValues['app_fees_enabled'] ?? '0'),
            'services.gocardless.app_fee_percent' => (string) max(0, min(50, (float) ($resolvedValues['app_fee_percent'] ?? 0))),
            'services.gocardless.app_fee_fixed_minor' => (string) max(0, (int) ($resolvedValues['app_fee_fixed_minor'] ?? 0)),
            'services.gocardless.app_fee_max_minor' => (string) max(0, (int) ($resolvedValues['app_fee_max_minor'] ?? 0)),
            'services.gocardless.success_plus_enabled' => $this->normalizeBooleanString($resolvedValues['success_plus_enabled'] ?? '0'),
            'services.gocardless.protect_plus_enabled' => $this->normalizeBooleanString($resolvedValues['protect_plus_enabled'] ?? '0'),
            'services.gocardless.protect_plus_mandate_verify' => in_array(
                strtolower(trim((string) ($resolvedValues['protect_plus_mandate_verify'] ?? 'recommended'))),
                GoCardlessAdvancedFeaturesService::MANDATE_VERIFY_LEVELS,
                true
            ) ? strtolower(trim((string) $resolvedValues['protect_plus_mandate_verify'])) : 'recommended',
            'services.gocardless.outbound_payments_enabled' => $this->normalizeBooleanString($resolvedValues['outbound_payments_enabled'] ?? '0'),
        ];

        foreach ($settingsUpdates as $key => $value) {
            $type = in_array($key, [
                'services.gocardless.partner_client_secret',
                'services.gocardless.webhook_secret',
                'services.gocardless.webhook_secret_sandbox',
                'services.gocardless.webhook_secret_live',
            ], true) ? 'encrypted' : 'string';

            Setting::set($key, $value, $type);
        }

        config($settingsUpdates);
        $storageReady = app(BillingStorageBootstrapper::class)->ensureReady();

        return response()->json([
            'success' => true,
            'storage_ready' => $storageReady,
        ]);
    }

    /**
     * Return platform GoCardless partner settings from the admin node.
     */
    public function goCardlessPartnerConfig(): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'GoCardless partner config is only served by the admin node.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'settings' => $this->currentGoCardlessPartnerSettings(),
        ]);
    }

    /**
     * Apply platform MailCast settings on a client node.
     */
    public function syncMailcastSettings(Request $request): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        if ($refusal = $this->refuseRedactedCopy($request)) {
            return $refusal;
        }

        $validated = $request->validate([
            'settings' => ['required', 'array'],
        ]);

        $input = (array) ($validated['settings'] ?? []);
        $resolvedValues = [
            'enabled' => $this->readMailcastSyncValue($input, 'services.mailcast.enabled') ?: '0',
            'base_url' => $this->readMailcastSyncValue($input, 'services.mailcast.base_url') ?: 'https://mailcast.co',
            'api_token' => $this->readMailcastSyncValue($input, 'services.mailcast.api_token'),
            'timeout' => $this->readMailcastSyncValue($input, 'services.mailcast.timeout') ?: '15',
        ];

        validator($resolvedValues, [
            'enabled' => ['nullable', 'in:0,1,true,false,yes,no,on,off'],
            'base_url' => ['nullable', 'url', 'max:255'],
            'api_token' => ['nullable', 'string', 'max:5000'],
            'timeout' => ['nullable', 'integer', 'min:5', 'max:120'],
        ])->validate();

        $baseUrl = rtrim(trim((string) ($resolvedValues['base_url'] ?? 'https://mailcast.co')), '/');
        if ($baseUrl === '') {
            $baseUrl = 'https://mailcast.co';
        }

        $settingsUpdates = [
            'services.mailcast.enabled' => $this->normalizeBooleanString((string) ($resolvedValues['enabled'] ?? '0')),
            'services.mailcast.base_url' => $baseUrl,
            'services.mailcast.api_token' => trim((string) ($resolvedValues['api_token'] ?? '')),
            'services.mailcast.timeout' => (string) max(5, min(120, (int) ($resolvedValues['timeout'] ?? 15))),
        ];

        Setting::set('services.mailcast.enabled', $settingsUpdates['services.mailcast.enabled'] === '1', 'boolean');
        Setting::set('services.mailcast.base_url', $settingsUpdates['services.mailcast.base_url']);
        Setting::set('services.mailcast.api_token', $settingsUpdates['services.mailcast.api_token'], 'encrypted');
        Setting::set('services.mailcast.timeout', (int) $settingsUpdates['services.mailcast.timeout'], 'integer');

        config([
            'services.mailcast.enabled' => $settingsUpdates['services.mailcast.enabled'] === '1',
            'services.mailcast.base_url' => $settingsUpdates['services.mailcast.base_url'],
            'services.mailcast.api_token' => $settingsUpdates['services.mailcast.api_token'],
            'services.mailcast.timeout' => (int) $settingsUpdates['services.mailcast.timeout'],
        ]);

        return response()->json([
            'success' => true,
        ]);
    }

    /**
     * Return platform MailCast settings from the admin node.
     */
    public function mailcastConfig(): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'MailCast config is only served by the admin node.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'settings' => $this->currentMailcastSettings(),
        ]);
    }

    /**
     * Apply platform Mailcow provisioning settings on a client node.
     */
    public function syncMailcowProvisioningSettings(Request $request): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        $validated = $request->validate([
            'settings' => ['required', 'array'],
        ]);

        $settingsUpdates = $this->normalizeMailcowProvisioningSettingsPayload((array) ($validated['settings'] ?? []));
        $this->persistMailcowProvisioningSettings($settingsUpdates);

        return response()->json([
            'success' => true,
        ]);
    }

    /**
     * Return platform Mailcow provisioning settings from the admin node.
     */
    public function mailcowProvisioningConfig(): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Mailcow provisioning config is only served by the admin node.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'settings' => $this->currentMailcowProvisioningSettings(),
        ]);
    }

    /**
     * Apply platform Stripe Connect partner settings on a client node.
     */
    public function syncStripePartnerSettings(Request $request): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        if ($refusal = $this->refuseRedactedCopy($request)) {
            return $refusal;
        }

        $validated = $request->validate([
            'settings' => ['required', 'array'],
        ]);

        $input = (array) ($validated['settings'] ?? []);
        $resolvedValues = [
            'enabled' => $this->readStripeSyncValue($input, 'services.stripe_connect.enabled') ?: '0',
            'partner_client_id' => $this->readStripeSyncValue($input, 'services.stripe_connect.partner_client_id'),
            'partner_client_secret' => $this->readStripeSyncValue($input, 'services.stripe_connect.partner_client_secret'),
            'partner_scope' => $this->readStripeSyncValue($input, 'services.stripe_connect.partner_scope') ?: 'read_write',
            'authorize_base_sandbox' => $this->readStripeSyncValue($input, 'services.stripe_connect.authorize_base_sandbox'),
            'authorize_base_live' => $this->readStripeSyncValue($input, 'services.stripe_connect.authorize_base_live'),
            'token_url_sandbox' => $this->readStripeSyncValue($input, 'services.stripe_connect.token_url_sandbox'),
            'token_url_live' => $this->readStripeSyncValue($input, 'services.stripe_connect.token_url_live'),
            'webhook_secret_sandbox' => $this->readStripeSyncValue($input, 'services.stripe_connect.webhook_secret_sandbox'),
            'webhook_secret_live' => $this->readStripeSyncValue($input, 'services.stripe_connect.webhook_secret_live'),
        ];

        validator($resolvedValues, [
            'enabled' => ['nullable', 'in:0,1,true,false,yes,no,on,off'],
            'partner_client_id' => ['nullable', 'string', 'max:255'],
            'partner_client_secret' => ['nullable', 'string', 'max:255'],
            'partner_scope' => ['nullable', 'string', 'max:120'],
            'authorize_base_sandbox' => ['nullable', 'url', 'max:255'],
            'authorize_base_live' => ['nullable', 'url', 'max:255'],
            'token_url_sandbox' => ['nullable', 'url', 'max:255'],
            'token_url_live' => ['nullable', 'url', 'max:255'],
            'webhook_secret_sandbox' => ['nullable', 'string', 'max:1024'],
            'webhook_secret_live' => ['nullable', 'string', 'max:1024'],
        ])->validate();

        $settingsUpdates = [
            'services.stripe_connect.enabled' => $this->normalizeBooleanString((string) ($resolvedValues['enabled'] ?? '0')),
            'services.stripe_connect.partner_client_id' => trim((string) ($resolvedValues['partner_client_id'] ?? '')),
            'services.stripe_connect.partner_client_secret' => trim((string) ($resolvedValues['partner_client_secret'] ?? '')),
            'services.stripe_connect.partner_scope' => trim((string) ($resolvedValues['partner_scope'] ?? 'read_write')),
            'services.stripe_connect.authorize_base_sandbox' => trim((string) ($resolvedValues['authorize_base_sandbox'] ?? '')),
            'services.stripe_connect.authorize_base_live' => trim((string) ($resolvedValues['authorize_base_live'] ?? '')),
            'services.stripe_connect.token_url_sandbox' => trim((string) ($resolvedValues['token_url_sandbox'] ?? '')),
            'services.stripe_connect.token_url_live' => trim((string) ($resolvedValues['token_url_live'] ?? '')),
            'services.stripe_connect.webhook_secret_sandbox' => trim((string) ($resolvedValues['webhook_secret_sandbox'] ?? '')),
            'services.stripe_connect.webhook_secret_live' => trim((string) ($resolvedValues['webhook_secret_live'] ?? '')),
        ];

        foreach ($settingsUpdates as $key => $value) {
            $type = in_array($key, StripePartnerService::ENCRYPTED_PARTNER_SETTING_KEYS, true)
                ? 'encrypted'
                : 'string';
            Setting::set($key, $value, $type);
        }

        config($settingsUpdates);

        // The platform fee rides along when the admin node sends it. An
        // admin node that does not know about the fee leaves this node's
        // fee as it is.
        $feeUpdates = StripeApplicationFeeService::settingsFromPayload($input);
        foreach ($feeUpdates as $key => $value) {
            Setting::set($key, $value, 'string');
        }

        config($feeUpdates);

        return response()->json([
            'success' => true,
        ]);
    }

    /**
     * Return platform Stripe Connect partner settings from the admin node.
     */
    public function stripePartnerConfig(): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Stripe Connect partner config is only served by the admin node.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'settings' => $this->currentStripePartnerSettings(),
        ]);
    }

    public function stripeConnectionsSummary(Request $request, StripePartnerService $partnerService): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        if (! GymPaymentConnection::storageReady()) {
            return response()->json([
                'success' => true,
                'rows' => [],
                'node' => $this->clusterNodeSummary(),
            ]);
        }

        $connections = GymPaymentConnection::query()
            ->where('provider', 'stripe')
            ->get()
            ->keyBy('gym_id');

        $rows = Gym::query()
            ->with(['owners' => fn ($query) => $query->select('id', 'gym_id', 'name', 'email')])
            ->orderBy('name')
            ->get(['id', 'uuid', 'name', 'slug', 'settings'])
            ->map(function (Gym $gym) use ($connections, $partnerService): ?array {
                $connection = $connections->get($gym->id);
                if (! $connection) {
                    return null;
                }

                if ($connection->status === 'connected') {
                    $connection = $partnerService->refreshConnectionVerificationStatus($connection);
                }

                $verification = $partnerService->connectionVerificationSummary($connection);
                $issues = [];

                if ($connection->status !== 'connected') {
                    $issues[] = 'Connection not active';
                }

                // An account the platform created is charged with the platform
                // key, so it has no token and is not missing one.
                if (
                    ! StripeConnectedAccountService::isPlatformManaged($connection)
                    && trim((string) $connection->access_token) === ''
                ) {
                    $issues[] = 'Missing access token';
                }

                if (trim((string) $connection->provider_account_id) === '') {
                    $issues[] = 'Missing connected account ID';
                }

                if (! $connection->last_verified_at) {
                    $issues[] = 'Never verified';
                }

                $verificationMessage = trim((string) ($verification['message'] ?? ''));
                if ($verificationMessage !== '' && ! (bool) ($verification['is_ready_for_payments'] ?? false)) {
                    $issues[] = $verificationMessage;
                }

                $status = $issues === []
                    && $connection->status === 'connected'
                    && (bool) ($verification['is_ready_for_payments'] ?? false)
                    ? 'healthy'
                    : 'attention';

                $owner = $gym->owners->first();

                return [
                    'gym_uuid' => (string) $gym->uuid,
                    'gym_name' => (string) $gym->name,
                    'gym_slug' => (string) $gym->slug,
                    'owner' => [
                        'name' => $owner?->name,
                        'email' => $owner?->email,
                    ],
                    'connection' => $connection ? [
                        'provider' => (string) $connection->provider,
                        'environment' => (string) $connection->environment,
                        'status' => (string) $connection->status,
                        'provider_account_id' => (string) ($connection->provider_account_id ?? ''),
                        'provider_organisation_id' => (string) ($connection->provider_organisation_id ?? ''),
                        'provider_creditor_id' => (string) ($connection->provider_creditor_id ?? ''),
                        'token_expires_at' => $connection->token_expires_at?->toIso8601String(),
                        'connected_at' => $connection->connected_at?->toIso8601String(),
                        'last_verified_at' => $connection->last_verified_at?->toIso8601String(),
                        'metadata' => is_array($connection->metadata) ? $connection->metadata : [],
                        'connection_type' => (string) ($connection->connection_type ?: StripeConnectedAccountService::CONNECTION_TYPE_OAUTH),
                    ] : null,
                    'issues' => $issues,
                    'status' => $status,
                    'verification' => [
                        'status' => (string) ($verification['status'] ?? ''),
                        'badge_label' => (string) ($verification['badge_label'] ?? ''),
                        'is_ready_for_payments' => (bool) ($verification['is_ready_for_payments'] ?? false),
                        'message' => $verification['message'] ?? null,
                        'onboarding_url' => $verification['onboarding_url'] ?? null,
                    ],
                ];
            })
            ->filter()
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'rows' => $rows,
            'node' => $this->clusterNodeSummary(),
        ]);
    }

    public function gocardlessConnectionsSummary(Request $request, GoCardlessPartnerService $partnerService): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        $refreshPartnerTokenState = $request->boolean('refresh_partner_token_state');

        if (! GymPaymentConnection::storageReady()) {
            return response()->json([
                'success' => true,
                'rows' => [],
                'node' => $this->clusterNodeSummary(),
            ]);
        }

        $connections = GymPaymentConnection::query()
            ->where('provider', 'gocardless')
            ->get()
            ->keyBy('gym_id');

        $rows = Gym::query()
            ->with(['owners' => fn ($query) => $query->select('id', 'gym_id', 'name', 'email')])
            ->orderBy('name')
            ->get(['id', 'uuid', 'name', 'slug', 'settings'])
            ->map(function (Gym $gym) use ($connections, $partnerService, $refreshPartnerTokenState): ?array {
                $connection = $connections->get($gym->id);

                if (! $connection) {
                    return null;
                }

                $issues = [];

                $partnerToken = [
                    'status' => 'not_available',
                    'label' => 'N/A',
                    'details' => 'No local OAuth connection record.',
                    'organisation_id' => null,
                ];

                if ($connection->status !== 'connected') {
                    $issues[] = 'Connection not active';
                }

                if (trim((string) $connection->access_token) === '') {
                    $issues[] = 'Missing access token';
                }

                if (! $connection->provider_creditor_id) {
                    $issues[] = 'Missing creditor ID';
                }

                if (! $connection->provider_organisation_id) {
                    $issues[] = 'Missing organisation ID';
                }

                if ($connection->token_expires_at && $connection->token_expires_at->isPast()) {
                    $issues[] = 'Token expired';
                }

                if (! $connection->last_verified_at) {
                    $issues[] = 'Never verified';
                }

                if (trim((string) $connection->access_token) === '') {
                    $partnerToken = [
                        'status' => 'not_stored',
                        'label' => 'Not stored',
                        'details' => 'Access token is not stored locally for this row.',
                        'organisation_id' => null,
                    ];
                } elseif (! $refreshPartnerTokenState) {
                    $partnerToken = [
                        'status' => 'not_checked',
                        'label' => 'Not checked',
                        'details' => 'Refresh requested from admin is disabled for this response.',
                        'organisation_id' => null,
                    ];
                } else {
                    $inspection = $partnerService->inspectConnectionAccessToken($connection);
                    $inspectionError = trim((string) ($inspection['error'] ?? ''));
                    $inspectionOrganisationId = trim((string) ($inspection['organisation_id'] ?? ''));
                    $inspectionActive = $inspection['active'] ?? null;

                    if ($inspectionError !== '') {
                        $partnerToken = [
                            'status' => 'error',
                            'label' => 'Check failed',
                            'details' => $inspectionError,
                            'organisation_id' => null,
                        ];
                        $issues[] = 'Partner token check failed';
                    } elseif ($inspectionActive === true) {
                        $partnerToken = [
                            'status' => 'active',
                            'label' => 'Active',
                            'details' => $inspectionOrganisationId !== '' ? ('Organisation: '.$inspectionOrganisationId) : 'Token is active in GoCardless.',
                            'organisation_id' => $inspectionOrganisationId !== '' ? $inspectionOrganisationId : null,
                        ];
                    } elseif ($inspectionActive === false) {
                        $partnerToken = [
                            'status' => 'inactive',
                            'label' => 'Inactive',
                            'details' => 'Token is no longer active in GoCardless.',
                            'organisation_id' => $inspectionOrganisationId !== '' ? $inspectionOrganisationId : null,
                        ];
                        if ($connection->status === 'connected') {
                            $issues[] = 'Partner token inactive';
                        }
                    } else {
                        $partnerToken = [
                            'status' => 'unknown',
                            'label' => 'Unknown',
                            'details' => 'GoCardless did not return a definitive token state.',
                            'organisation_id' => $inspectionOrganisationId !== '' ? $inspectionOrganisationId : null,
                        ];
                    }
                }

                $status = $issues === [] && $connection->status === 'connected'
                    ? 'healthy'
                    : 'attention';

                $owner = $gym->owners->first();

                return [
                    'gym_uuid' => (string) $gym->uuid,
                    'gym_name' => (string) $gym->name,
                    'gym_slug' => (string) $gym->slug,
                    'owner' => [
                        'name' => $owner?->name,
                        'email' => $owner?->email,
                    ],
                    'connection' => $connection ? [
                        'provider' => (string) $connection->provider,
                        'environment' => (string) $connection->environment,
                        'status' => (string) $connection->status,
                        'provider_account_id' => (string) ($connection->provider_account_id ?? ''),
                        'provider_organisation_id' => (string) ($connection->provider_organisation_id ?? ''),
                        'provider_creditor_id' => (string) ($connection->provider_creditor_id ?? ''),
                        'token_expires_at' => $connection->token_expires_at?->toIso8601String(),
                        'connected_at' => $connection->connected_at?->toIso8601String(),
                        'last_verified_at' => $connection->last_verified_at?->toIso8601String(),
                        'metadata' => is_array($connection->metadata) ? $connection->metadata : [],
                    ] : null,
                    'legacy_token_present' => false,
                    'issues' => $issues,
                    'status' => $status,
                    'partner_token' => $partnerToken,
                ];
            })
            ->filter()
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'rows' => $rows,
            'node' => $this->clusterNodeSummary(),
        ]);
    }

    public function disconnectGymGoCardlessConnection(Request $request, GoCardlessPartnerService $partnerService): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        $validated = $request->validate([
            'gym_uuid' => ['required', 'uuid'],
        ]);

        $gym = Gym::query()->where('uuid', (string) $validated['gym_uuid'])->first();
        if (! $gym) {
            return response()->json([
                'success' => false,
                'message' => 'Gym not found on this node.',
            ], 404);
        }

        try {
            $partnerService->disconnect($gym);
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'gym_uuid' => (string) $gym->uuid,
        ]);
    }

    public function disconnectGymStripeConnection(Request $request, StripePartnerService $partnerService): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        $validated = $request->validate([
            'gym_uuid' => ['required', 'uuid'],
        ]);

        $gym = Gym::query()->where('uuid', (string) $validated['gym_uuid'])->first();
        if (! $gym) {
            return response()->json([
                'success' => false,
                'message' => 'Gym not found on this node.',
            ], 404);
        }

        try {
            $partnerService->disconnect($gym);
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'gym_uuid' => (string) $gym->uuid,
        ]);
    }

    /**
     * Reset stale Stripe Connect connections on this node.
     *
     * Called by the admin node after the platform Stripe keys or partner sandbox
     * change; each connected gym is checked against the current keys and reset
     * only when Stripe gives a definite "gone" answer.
     */
    public function resetStaleStripeConnections(Request $request, StripeConnectStaleResetService $staleReset): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        $dryRun = $request->boolean('dry_run');
        $result = $staleReset->sweep(null, $dryRun);

        return response()->json([
            'success' => true,
            'dry_run' => $dryRun,
            'checked' => $result['checked'],
            'stale' => $result['stale'],
            'rows' => $result['rows'],
            'node' => $this->clusterNodeSummary(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function readGoCardlessSyncValue(array $input, string $key): string
    {
        if (array_key_exists($key, $input)) {
            return trim((string) $input[$key]);
        }

        $value = data_get($input, $key);
        if (is_scalar($value)) {
            return trim((string) $value);
        }

        return '';
    }

    /**
     * @return array<string, string>
     */
    private function currentGoCardlessPartnerSettings(): array
    {
        return [
            'services.gocardless.partner_client_id' => $this->readGoCardlessPartnerSetting('services.gocardless.partner_client_id', ''),
            'services.gocardless.partner_client_secret' => $this->readGoCardlessPartnerSetting('services.gocardless.partner_client_secret', ''),
            'services.gocardless.partner_scope' => $this->readGoCardlessPartnerSetting('services.gocardless.partner_scope', 'read_write'),
            'services.gocardless.webhook_secret' => $this->readGoCardlessPartnerSetting('services.gocardless.webhook_secret', ''),
            'services.gocardless.webhook_secret_sandbox' => $this->readGoCardlessPartnerSetting('services.gocardless.webhook_secret_sandbox', ''),
            'services.gocardless.webhook_secret_live' => $this->readGoCardlessPartnerSetting('services.gocardless.webhook_secret_live', ''),
            'services.gocardless.authorize_base_sandbox' => $this->readGoCardlessPartnerSetting('services.gocardless.authorize_base_sandbox', 'https://connect-sandbox.gocardless.com/oauth/authorize'),
            'services.gocardless.authorize_base_live' => $this->readGoCardlessPartnerSetting('services.gocardless.authorize_base_live', 'https://connect.gocardless.com/oauth/authorize'),
            'services.gocardless.access_token_url_sandbox' => $this->readGoCardlessPartnerSetting('services.gocardless.access_token_url_sandbox', 'https://connect-sandbox.gocardless.com/oauth/access_token'),
            'services.gocardless.access_token_url_live' => $this->readGoCardlessPartnerSetting('services.gocardless.access_token_url_live', 'https://connect.gocardless.com/oauth/access_token'),
            'services.gocardless.app_fees_enabled' => $this->readGoCardlessPartnerSetting('services.gocardless.app_fees_enabled', '0'),
            'services.gocardless.app_fee_percent' => $this->readGoCardlessPartnerSetting('services.gocardless.app_fee_percent', '0'),
            'services.gocardless.app_fee_fixed_minor' => $this->readGoCardlessPartnerSetting('services.gocardless.app_fee_fixed_minor', '0'),
            'services.gocardless.app_fee_max_minor' => $this->readGoCardlessPartnerSetting('services.gocardless.app_fee_max_minor', '0'),
            'services.gocardless.success_plus_enabled' => $this->readGoCardlessPartnerSetting('services.gocardless.success_plus_enabled', '0'),
            'services.gocardless.protect_plus_enabled' => $this->readGoCardlessPartnerSetting('services.gocardless.protect_plus_enabled', '0'),
            'services.gocardless.protect_plus_mandate_verify' => $this->readGoCardlessPartnerSetting('services.gocardless.protect_plus_mandate_verify', 'recommended'),
            'services.gocardless.outbound_payments_enabled' => $this->readGoCardlessPartnerSetting('services.gocardless.outbound_payments_enabled', '0'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function currentMailcowProvisioningSettings(): array
    {
        $baseUrl = rtrim(trim((string) Setting::get(
            'services.mailcow.provisioning.base_url',
            config('services.mailcow.provisioning.base_url', '')
        )), '/');

        $mxHost = strtolower(trim((string) Setting::get(
            'services.mailcow.provisioning.mx_host',
            config('services.mailcow.provisioning.mx_host', '')
        ), '.'));

        $localParts = Setting::get(
            'services.mailcow.provisioning.local_parts',
            config('services.mailcow.provisioning.local_parts', ['reply'])
        );
        $localParts = is_array($localParts)
            ? $localParts
            : preg_split('/[\s,]+/', (string) $localParts, -1, PREG_SPLIT_NO_EMPTY);
        $localParts = array_values(array_unique(array_filter(array_map(
            static fn (mixed $part): string => trim((string) $part),
            $localParts ?: []
        ))));
        if ($localParts === []) {
            $localParts = ['reply'];
        }

        return [
            'services.mailcow.provisioning.enabled' => filter_var(
                Setting::get('services.mailcow.provisioning.enabled', config('services.mailcow.provisioning.enabled', false)),
                FILTER_VALIDATE_BOOLEAN
            ) ? '1' : '0',
            'services.mailcow.provisioning.base_url' => $baseUrl,
            'services.mailcow.provisioning.api_key' => trim((string) (
                Setting::get('services.mailcow.provisioning.api_key', config('services.mailcow.provisioning.api_key', '')) ?? ''
            )),
            'services.mailcow.provisioning.mx_host' => $mxHost,
            'services.mailcow.provisioning.server_ipv4' => trim((string) (
                Setting::get('services.mailcow.provisioning.server_ipv4', config('services.mailcow.provisioning.server_ipv4', '')) ?? ''
            )),
            'services.mailcow.provisioning.server_ipv6' => trim((string) (
                Setting::get('services.mailcow.provisioning.server_ipv6', config('services.mailcow.provisioning.server_ipv6', '')) ?? ''
            )),
            'services.mailcow.provisioning.smtp_tlsa_value' => preg_replace('/\s+/', ' ', strtolower(trim((string) (
                Setting::get('services.mailcow.provisioning.smtp_tlsa_value', config('services.mailcow.provisioning.smtp_tlsa_value', '')) ?? ''
            )))) ?? '',
            'services.mailcow.provisioning.reply_local_part' => trim((string) (
                Setting::get('services.mailcow.provisioning.reply_local_part', config('services.mailcow.provisioning.reply_local_part', 'reply')) ?? 'reply'
            )),
            'services.mailcow.provisioning.catch_all_enabled' => filter_var(
                Setting::get('services.mailcow.provisioning.catch_all_enabled', config('services.mailcow.provisioning.catch_all_enabled', true)),
                FILTER_VALIDATE_BOOLEAN
            ) ? '1' : '0',
            'services.mailcow.provisioning.local_parts' => $localParts,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeMailcowProvisioningSettingsPayload(array $payload): array
    {
        $value = fn (string $key, mixed $default = ''): mixed => array_key_exists($key, $payload)
            ? $payload[$key]
            : data_get($payload, $key, $default);

        $baseUrl = rtrim(trim(is_scalar($value('services.mailcow.provisioning.base_url'))
            ? (string) $value('services.mailcow.provisioning.base_url')
            : ''), '/');

        $mxHost = strtolower(trim(is_scalar($value('services.mailcow.provisioning.mx_host'))
            ? (string) $value('services.mailcow.provisioning.mx_host')
            : '', '.'));

        $localPartsInput = $value('services.mailcow.provisioning.local_parts', ['reply']);
        $localParts = is_array($localPartsInput)
            ? $localPartsInput
            : preg_split('/[\s,]+/', (string) (is_scalar($localPartsInput) ? $localPartsInput : 'reply'), -1, PREG_SPLIT_NO_EMPTY);
        $localParts = array_values(array_unique(array_filter(array_map(
            static fn (mixed $part): string => trim((string) $part),
            $localParts ?: []
        ))));
        if ($localParts === []) {
            $localParts = ['reply'];
        }

        $enabled = strtolower(trim(is_scalar($value('services.mailcow.provisioning.enabled', '0'))
            ? (string) $value('services.mailcow.provisioning.enabled', '0')
            : '0'));
        $catchAllEnabled = strtolower(trim(is_scalar($value('services.mailcow.provisioning.catch_all_enabled', '1'))
            ? (string) $value('services.mailcow.provisioning.catch_all_enabled', '1')
            : '1'));

        return [
            'services.mailcow.provisioning.enabled' => in_array($enabled, ['1', 'true', 'yes', 'on'], true) ? '1' : '0',
            'services.mailcow.provisioning.base_url' => $baseUrl,
            'services.mailcow.provisioning.api_key' => trim(is_scalar($value('services.mailcow.provisioning.api_key')) ? (string) $value('services.mailcow.provisioning.api_key') : ''),
            'services.mailcow.provisioning.mx_host' => $mxHost,
            'services.mailcow.provisioning.server_ipv4' => trim(is_scalar($value('services.mailcow.provisioning.server_ipv4')) ? (string) $value('services.mailcow.provisioning.server_ipv4') : ''),
            'services.mailcow.provisioning.server_ipv6' => trim(is_scalar($value('services.mailcow.provisioning.server_ipv6')) ? (string) $value('services.mailcow.provisioning.server_ipv6') : ''),
            'services.mailcow.provisioning.smtp_tlsa_value' => preg_replace('/\s+/', ' ', strtolower(trim(is_scalar($value('services.mailcow.provisioning.smtp_tlsa_value')) ? (string) $value('services.mailcow.provisioning.smtp_tlsa_value') : ''))) ?? '',
            'services.mailcow.provisioning.reply_local_part' => trim(is_scalar($value('services.mailcow.provisioning.reply_local_part', 'reply')) ? (string) $value('services.mailcow.provisioning.reply_local_part', 'reply') : 'reply'),
            'services.mailcow.provisioning.catch_all_enabled' => in_array($catchAllEnabled, ['1', 'true', 'yes', 'on'], true) ? '1' : '0',
            'services.mailcow.provisioning.local_parts' => $localParts,
        ];
    }

    /**
     * @param  array<string, mixed>  $settingsUpdates
     */
    private function persistMailcowProvisioningSettings(array $settingsUpdates): void
    {
        Setting::set('services.mailcow.provisioning.enabled', ($settingsUpdates['services.mailcow.provisioning.enabled'] ?? '0') === '1', 'boolean');
        Setting::set('services.mailcow.provisioning.base_url', (string) ($settingsUpdates['services.mailcow.provisioning.base_url'] ?? ''));
        Setting::set('services.mailcow.provisioning.api_key', (string) ($settingsUpdates['services.mailcow.provisioning.api_key'] ?? ''), 'encrypted');
        Setting::set('services.mailcow.provisioning.mx_host', (string) ($settingsUpdates['services.mailcow.provisioning.mx_host'] ?? ''));
        Setting::set('services.mailcow.provisioning.server_ipv4', (string) ($settingsUpdates['services.mailcow.provisioning.server_ipv4'] ?? ''));
        Setting::set('services.mailcow.provisioning.server_ipv6', (string) ($settingsUpdates['services.mailcow.provisioning.server_ipv6'] ?? ''));
        Setting::set('services.mailcow.provisioning.smtp_tlsa_value', (string) ($settingsUpdates['services.mailcow.provisioning.smtp_tlsa_value'] ?? ''));
        Setting::set('services.mailcow.provisioning.reply_local_part', (string) ($settingsUpdates['services.mailcow.provisioning.reply_local_part'] ?? 'reply'));
        Setting::set('services.mailcow.provisioning.catch_all_enabled', ($settingsUpdates['services.mailcow.provisioning.catch_all_enabled'] ?? '1') === '1', 'boolean');
        Setting::set('services.mailcow.provisioning.local_parts', (array) ($settingsUpdates['services.mailcow.provisioning.local_parts'] ?? ['reply']), 'json');

        config($settingsUpdates);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function readMailcastSyncValue(array $input, string $key): string
    {
        if (array_key_exists($key, $input)) {
            return trim((string) $input[$key]);
        }

        $value = data_get($input, $key);
        if (is_scalar($value)) {
            return trim((string) $value);
        }

        return '';
    }

    /**
     * @return array<string, string>
     */
    private function currentMailcastSettings(): array
    {
        $baseUrl = rtrim(trim((string) Setting::get(
            'services.mailcast.base_url',
            config('services.mailcast.base_url', 'https://mailcast.co')
        )), '/');

        if ($baseUrl === '') {
            $baseUrl = 'https://mailcast.co';
        }

        return [
            'services.mailcast.enabled' => filter_var(
                Setting::get('services.mailcast.enabled', config('services.mailcast.enabled', false)),
                FILTER_VALIDATE_BOOLEAN
            ) ? '1' : '0',
            'services.mailcast.base_url' => $baseUrl,
            'services.mailcast.api_token' => trim((string) (
                Setting::get('services.mailcast.api_token', config('services.mailcast.api_token', '')) ?? ''
            )),
            'services.mailcast.timeout' => (string) max(5, (int) Setting::get(
                'services.mailcast.timeout',
                config('services.mailcast.timeout', 15)
            )),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function readStripeSyncValue(array $input, string $key): string
    {
        if (array_key_exists($key, $input)) {
            return trim((string) $input[$key]);
        }

        $value = data_get($input, $key);
        if (is_scalar($value)) {
            return trim((string) $value);
        }

        return '';
    }

    /**
     * @return array<string, string>
     */
    private function currentStripePartnerSettings(): array
    {
        return [
            'services.stripe_connect.enabled' => $this->readStripePartnerSetting('services.stripe_connect.enabled', '0'),
            'services.stripe_connect.partner_client_id' => $this->readStripePartnerSetting('services.stripe_connect.partner_client_id', ''),
            'services.stripe_connect.partner_client_secret' => $this->readStripePartnerSetting('services.stripe_connect.partner_client_secret', ''),
            'services.stripe_connect.partner_scope' => $this->readStripePartnerSetting('services.stripe_connect.partner_scope', 'read_write'),
            'services.stripe_connect.authorize_base_sandbox' => $this->readStripePartnerSetting('services.stripe_connect.authorize_base_sandbox', 'https://connect.stripe.com/oauth/authorize'),
            'services.stripe_connect.authorize_base_live' => $this->readStripePartnerSetting('services.stripe_connect.authorize_base_live', 'https://connect.stripe.com/oauth/authorize'),
            'services.stripe_connect.token_url_sandbox' => $this->readStripePartnerSetting('services.stripe_connect.token_url_sandbox', 'https://connect.stripe.com/oauth/token'),
            'services.stripe_connect.token_url_live' => $this->readStripePartnerSetting('services.stripe_connect.token_url_live', 'https://connect.stripe.com/oauth/token'),
            'services.stripe_connect.webhook_secret_sandbox' => $this->readStripePartnerSetting('services.stripe_connect.webhook_secret_sandbox', ''),
            'services.stripe_connect.webhook_secret_live' => $this->readStripePartnerSetting('services.stripe_connect.webhook_secret_live', ''),
        ] + $this->currentStripeApplicationFeeSettings();
    }

    /**
     * The platform fee as this node holds it, for a client node that asks.
     *
     * @return array<string, string>
     */
    private function currentStripeApplicationFeeSettings(): array
    {
        $settings = [];

        foreach (StripeApplicationFeeService::SETTING_DEFAULTS as $key => $default) {
            $settings[$key] = $this->readStripePartnerSetting($key, $default);
        }

        return $settings;
    }

    private function normalizeBooleanString(string $value): string
    {
        $normalized = strtolower(trim($value));

        return in_array($normalized, ['1', 'true', 'yes', 'on'], true) ? '1' : '0';
    }

    /**
     * @return array{uuid: string, name: string, url: string}
     */
    private function clusterNodeSummary(): array
    {
        $nodeUuid = trim((string) config('cluster.node_id', ''));
        $node = $nodeUuid !== ''
            ? ServerNode::query()->where('uuid', $nodeUuid)->first()
            : null;

        return [
            'uuid' => $nodeUuid,
            'name' => (string) ($node?->name ?? ''),
            'url' => (string) ($node?->url ?? ''),
        ];
    }

    private function readGoCardlessPartnerSetting(string $key, string $default = ''): string
    {
        try {
            $hasSetting = Setting::query()
                ->where('key', $key)
                ->exists();

            if ($hasSetting) {
                return trim((string) Setting::get($key, ''));
            }
        } catch (\Throwable) {
            // Return explicit default when the setting store is unavailable.
        }

        return trim($default);
    }

    private function readStripePartnerSetting(string $key, string $default = ''): string
    {
        try {
            $hasSetting = Setting::query()
                ->where('key', $key)
                ->exists();

            if ($hasSetting) {
                return trim((string) Setting::get($key, ''));
            }
        } catch (\Throwable) {
            // Return explicit default when the setting store is unavailable.
        }

        return trim($default);
    }

    /**
     * A copy of a request saved with its passwords and secrets taken out has
     * the text "[REDACTED]" in their place. Applying it would set the gym
     * owner's password, or this node's partner secrets, to that known text.
     * The admin node no longer sends such copies; this also refuses one from
     * an admin node that still runs older code.
     */
    private function refuseRedactedCopy(Request $request): ?JsonResponse
    {
        if (! \App\Services\ClusterSyncJobService::holdsRedactedCopy($request->all())) {
            return null;
        }

        Log::warning('Cluster request refused: it holds "[REDACTED]" in place of a password or secret.', [
            'path' => $request->path(),
        ]);

        return response()->json([
            'success' => false,
            'message' => 'Refused: this request has "[REDACTED]" in place of a password or secret. Make the change again on the admin node.',
        ], 422);
    }

    /**
     * Fetch the gym-owner profile for one hosted gym on a client node.
     */
    public function adminGymOwnerProfile(Request $request): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        $validated = $request->validate([
            'gym_uuid' => ['required', 'uuid'],
            'owner_uuid' => ['nullable', 'uuid'],
            'owner_email' => ['nullable', 'email'],
        ]);

        $gym = Gym::query()->where('uuid', (string) $validated['gym_uuid'])->first();
        if (! $gym) {
            return response()->json([
                'success' => false,
                'message' => 'Gym not found on this node.',
            ], 404);
        }

        $owner = $this->resolveGymOwnerForClusterAdminAction(
            $gym,
            isset($validated['owner_uuid']) ? (string) $validated['owner_uuid'] : null,
            isset($validated['owner_email']) ? (string) $validated['owner_email'] : null,
        );

        if (! $owner) {
            return response()->json([
                'success' => false,
                'message' => 'Gym owner not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'owner' => $this->serializeGymOwnerForAdminControlPlane($owner, $gym),
        ]);
    }

    /**
     * List users for a hosted gym so the admin control-plane can inspect remote tenants.
     */
    public function adminGymUsersList(Request $request): JsonResponse
    {
        if (! self::USER_DIRECTORY_SHADOW_SYNC_ENABLED) {
            return response()->json([
                'success' => false,
                'message' => 'Remote tenant user directory listing is disabled on control-plane hardened mode.',
            ], 410);
        }

        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        $validated = $request->validate([
            'gym_uuid' => ['required', 'uuid'],
            'search' => ['nullable', 'string', 'max:255'],
            'role' => ['nullable', 'string', Rule::in(['software_admin', 'gym_owner', 'gym_trainer', 'member'])],
            'status' => ['nullable', 'string', Rule::in(['active', 'inactive', 'deleted'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $gym = Gym::query()->where('uuid', (string) $validated['gym_uuid'])->first();
        if (! $gym) {
            return response()->json([
                'success' => false,
                'message' => 'Gym not found on this node.',
            ], 404);
        }

        $query = User::query()
            ->withTrashed()
            ->where('gym_id', (int) $gym->id);

        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                $builder->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%");
            });
        }

        if (! empty($validated['role'])) {
            $query->where('role', (string) $validated['role']);
        }

        $status = isset($validated['status']) ? trim((string) $validated['status']) : '';
        if ($status === 'active') {
            $query->where('is_active', true)->whereNull('deleted_at');
        } elseif ($status === 'inactive') {
            $query->where('is_active', false)->whereNull('deleted_at');
        } elseif ($status === 'deleted') {
            $query->onlyTrashed();
        }

        $perPage = isset($validated['per_page']) ? (int) $validated['per_page'] : 20;
        $page = isset($validated['page']) ? (int) $validated['page'] : 1;

        $paginator = $query
            ->orderBy('created_at', 'desc')
            ->paginate($perPage, ['*'], 'page', $page);

        $items = $paginator->getCollection()->map(function (User $user): array {
            return [
                'id' => (int) $user->id,
                'uuid' => (string) $user->uuid,
                'name' => (string) ($user->name ?? ''),
                'first_name' => (string) ($user->first_name ?? ''),
                'last_name' => (string) ($user->last_name ?? ''),
                'email' => (string) ($user->email ?? ''),
                'role' => (string) ($user->role ?? ''),
                'role_display' => (string) $user->role_display,
                'gym_id' => (int) $user->gym_id,
                'is_active' => (bool) $user->is_active,
                'created_at' => $user->created_at?->toIso8601String(),
                'deleted_at' => $user->deleted_at?->toIso8601String(),
            ];
        })->values()->all();

        $totalAll = User::query()
            ->withTrashed()
            ->where('gym_id', (int) $gym->id)
            ->count();

        $softDeletedTotal = User::query()
            ->onlyTrashed()
            ->where('gym_id', (int) $gym->id)
            ->count();

        return response()->json([
            'success' => true,
            'items' => $items,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'total_all' => $totalAll,
            'soft_deleted_total' => $softDeletedTotal,
        ]);
    }

    /**
     * Upsert any gym user on a client node from the admin control-plane.
     */
    public function adminUserUpsert(
        Request $request,
        ClusterUserDirectorySyncService $directorySync,
        ClusterSessionLogoutService $logoutService,
    ): JsonResponse {
        if (! self::USER_DIRECTORY_SHADOW_SYNC_ENABLED) {
            return response()->json([
                'success' => false,
                'message' => 'Remote tenant user upsert is disabled on control-plane hardened mode.',
            ], 410);
        }

        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        $validated = $request->validate([
            'gym_uuid' => ['required', 'uuid'],
            'user_uuid' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::in([
                User::ROLE_GYM_OWNER,
                User::ROLE_GYM_MANAGER,
                User::ROLE_GYM_FRONT_DESK,
                User::ROLE_GYM_COACH,
                User::ROLE_MEMBER,
            ])],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'is_active' => ['nullable', 'boolean'],
            'approved_at' => ['nullable', 'date'],
            'approved_by' => ['nullable', 'integer'],
            'account_status' => ['nullable', 'string', 'max:64'],
            'email_verified_at' => ['nullable', 'date'],
            'must_change_password' => ['nullable', 'boolean'],
            'marketing_opt_in' => ['nullable', 'boolean'],
            'email_consent_collected_at' => ['nullable', 'date'],
            'email_consent_source' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'min:8'],
            'deleted_at' => ['nullable', 'date'],
            'revoke_sessions' => ['nullable', 'boolean'],
        ]);

        $gym = Gym::query()->where('uuid', (string) $validated['gym_uuid'])->first();
        if (! $gym) {
            return response()->json([
                'success' => false,
                'message' => 'Gym not found on this node.',
            ], 404);
        }

        $existing = User::withTrashed()->where('uuid', (string) $validated['user_uuid'])->first();
        $previouslyActive = $existing?->is_active === true;

        try {
            $user = $directorySync->upsertUserFromPayload($gym, $validated);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'User upsert failed: '.mb_substr($e->getMessage(), 0, 300),
            ], 422);
        }

        $shouldRevokeSessions = (bool) ($validated['revoke_sessions'] ?? false)
            || ! empty($validated['password'])
            || ($previouslyActive && ! $user->is_active);

        $revoked = 0;
        if ($shouldRevokeSessions) {
            $revoked = $logoutService->revokeLocalSessionsByIdentity(
                is_string($user->uuid) ? $user->uuid : null,
                is_string($user->email) ? $user->email : null,
            );
        }

        return response()->json([
            'success' => true,
            'user' => [
                'id' => (int) $user->id,
                'uuid' => (string) $user->uuid,
                'email' => (string) $user->email,
                'role' => (string) $user->role,
                'gym_id' => (int) $user->gym_id,
                'deleted_at' => $user->deleted_at?->toIso8601String(),
            ],
            'revoked_sessions' => $revoked,
        ]);
    }

    /**
     * Soft-delete a gym user on a client node from the admin control-plane.
     */
    public function adminUserDelete(
        Request $request,
        ClusterUserDirectorySyncService $directorySync,
        ClusterSessionLogoutService $logoutService,
    ): JsonResponse {
        if (! self::USER_DIRECTORY_SHADOW_SYNC_ENABLED) {
            return response()->json([
                'success' => false,
                'message' => 'Remote tenant user deletion is disabled on control-plane hardened mode.',
            ], 410);
        }

        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        $validated = $request->validate([
            'gym_uuid' => ['required', 'uuid'],
            'user_uuid' => ['required', 'uuid'],
        ]);

        $gym = Gym::query()->where('uuid', (string) $validated['gym_uuid'])->first();
        if (! $gym) {
            return response()->json([
                'success' => false,
                'message' => 'Gym not found on this node.',
            ], 404);
        }

        try {
            $deletedUser = $directorySync->softDeleteUserFromPayload($gym, $validated);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'User delete failed: '.mb_substr($e->getMessage(), 0, 300),
            ], 422);
        }

        if (! $deletedUser) {
            return response()->json([
                'success' => true,
                'deleted' => false,
                'message' => 'User was not present on this node.',
            ]);
        }

        $revoked = $logoutService->revokeLocalSessionsByIdentity(
            is_string($deletedUser->uuid) ? $deletedUser->uuid : null,
            is_string($deletedUser->email) ? $deletedUser->email : null,
        );

        return response()->json([
            'success' => true,
            'deleted' => true,
            'revoked_sessions' => $revoked,
        ]);
    }

    /**
     * Client -> Admin: upsert remote user shadow row on control-plane.
     */
    public function syncUserDirectoryUpsert(
        Request $request,
        ClusterUserDirectorySyncService $directorySync,
        ClusterSessionLogoutService $logoutService,
    ): JsonResponse {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Only admin accepts user directory sync.',
            ], 400);
        }

        $validated = $request->validate([
            'gym_uuid' => ['required', 'uuid'],
            'user_uuid' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::in(self::DIRECTORY_SYNC_GYM_ROLES)],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'is_active' => ['nullable', 'boolean'],
            'approved_at' => ['nullable', 'date'],
            'approved_by' => ['nullable', 'integer'],
            'account_status' => ['nullable', 'string', 'max:64'],
            'email_verified_at' => ['nullable', 'date'],
            'must_change_password' => ['nullable', 'boolean'],
            // The owner's marketing email choice, so platform campaigns see
            // an opt-out made on the gym's own node.
            'marketing_opt_in' => ['nullable', 'boolean'],
            'email_consent_collected_at' => ['nullable', 'date'],
            'email_consent_source' => ['nullable', 'string', 'max:255'],
            // An owner's password as stored on the gym's node, and whether
            // this sync is the owner changing it there.
            'password_hash' => ['nullable', 'string', 'max:255'],
            'password_changed' => ['nullable', 'boolean'],
            'deleted_at' => ['nullable', 'date'],
        ]);

        $gym = Gym::withTrashed()->where('uuid', (string) $validated['gym_uuid'])->first();
        if (! $gym) {
            return response()->json([
                'success' => false,
                'message' => 'Gym not found on admin node.',
            ], 404);
        }

        if ($refusal = $this->refuseDirectorySyncFromNonHost($gym)) {
            return $refusal;
        }

        $existing = $directorySync->findExistingUser(
            $gym,
            (string) $validated['user_uuid'],
            (string) $validated['email'],
        );
        if ($refusal = $this->refuseDirectorySyncOfForeignUser($gym, $existing)) {
            return $refusal;
        }

        // Who approved the account is this node's own record. The gym's
        // node can name an account that only it has, and users.approved_by
        // must point at an account here, so taking its value could fail
        // every sync of the account, marketing opt-outs included.
        $validated['approved_by'] = $existing?->approved_by;

        try {
            $user = $directorySync->upsertUserFromPayload($gym, $validated);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Directory upsert failed: '.mb_substr($e->getMessage(), 0, 300),
            ], 422);
        }

        // The main site's gym sign-in checks this copy of the owner's
        // password first. Left as it was, it kept accepting a password the
        // owner had since changed or reset on their gym's node.
        $passwordHash = $validated['password_hash'] ?? null;
        if (
            (string) $user->role === User::ROLE_GYM_OWNER
            && is_string($passwordHash)
            && Hash::isHashed($passwordHash)
            && ! hash_equals((string) ($user->getAttributes()['password'] ?? ''), $passwordHash)
        ) {
            // Written straight to the table: it is already a hash, and the
            // model would refuse one made with another node's hash settings.
            DB::table('users')->where('id', $user->id)->update(['password' => $passwordHash]);

            // A change of password is meant to shut out whoever knows the
            // old one, so their sessions and remembered devices here end too.
            if ((bool) ($validated['password_changed'] ?? false)) {
                $logoutService->signOutEverywhere($user);
            }
        }

        return response()->json([
            'success' => true,
            'user_uuid' => (string) $user->uuid,
        ]);
    }

    /**
     * Client -> Admin: soft-delete remote user shadow row on control-plane.
     */
    public function syncUserDirectoryDelete(
        Request $request,
        ClusterUserDirectorySyncService $directorySync,
    ): JsonResponse {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Only admin accepts user directory sync.',
            ], 400);
        }

        $validated = $request->validate([
            'gym_uuid' => ['required', 'uuid'],
            'user_uuid' => ['required', 'uuid'],
            'deleted_at' => ['nullable', 'date'],
        ]);

        $gym = Gym::withTrashed()->where('uuid', (string) $validated['gym_uuid'])->first();
        if (! $gym) {
            return response()->json([
                'success' => false,
                'message' => 'Gym not found on admin node.',
            ], 404);
        }

        if ($refusal = $this->refuseDirectorySyncFromNonHost($gym)) {
            return $refusal;
        }

        $existing = User::withTrashed()->where('uuid', (string) $validated['user_uuid'])->first();
        if ($refusal = $this->refuseDirectorySyncOfForeignUser($gym, $existing)) {
            return $refusal;
        }

        try {
            $directorySync->softDeleteUserFromPayload($gym, $validated);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Directory delete failed: '.mb_substr($e->getMessage(), 0, 300),
            ], 422);
        }

        return response()->json([
            'success' => true,
        ]);
    }

    /**
     * Count directory syncs the admin ignored, per gym. A gym whose recorded
     * host is wrong (an old failed move, or a node registered again under a
     * new id) gets every sync from its real host ignored, and a log line alone
     * is easy to miss. cluster:audit-gym-hosting lists these counts.
     */
    private function recordIgnoredGymDirectorySync(Gym $gym, ServerNode $callerNode): void
    {
        try {
            $key = self::IGNORED_GYM_DIRECTORY_SYNC_CACHE_PREFIX.$gym->uuid;
            $seen = Cache::get($key);
            $seen = is_array($seen) ? $seen : [];

            Cache::put($key, [
                'count' => (int) ($seen['count'] ?? 0) + 1,
                'caller_node_id' => (int) $callerNode->id,
                'caller_node_name' => (string) $callerNode->name,
                'first_at' => $seen['first_at'] ?? now()->toIso8601String(),
                'last_at' => now()->toIso8601String(),
            ], now()->addDays(30));
        } catch (\Throwable) {
            // Diagnostics only; the sync reply must not depend on the cache.
        }
    }

    /**
     * Only the node that hosts a gym may write its accounts on the admin.
     * Without this, any client node's token could add an owner to a gym on
     * the admin or on another node, change an owner's email and take the
     * gym over through a password reset, or delete its accounts.
     */
    private function refuseDirectorySyncFromNonHost(Gym $gym): ?JsonResponse
    {
        $callerNode = app()->has('cluster_caller') ? app('cluster_caller') : null;
        if (
            ! $callerNode instanceof ServerNode
            || $gym->server_node_id === null
            || (int) $gym->server_node_id !== (int) $callerNode->id
        ) {
            // A gym whose host record is wrong has every account sync from its
            // real host refused here. Log and count it like an ignored gym
            // sync, so cluster:audit-gym-hosting shows the gym. Such a gym
            // syncs often, so log once an hour per gym and caller; the counter
            // keeps the full number.
            $callerNodeId = $callerNode instanceof ServerNode ? $callerNode->id : null;
            $logNow = true;
            try {
                $logNow = Cache::add(
                    'cluster:refused-user-directory-sync-logged:'.$gym->uuid.':'.($callerNodeId ?? 'none'),
                    true,
                    now()->addHour()
                );
            } catch (\Throwable) {
                // Without the cache, log every refusal.
            }
            if ($logNow) {
                Log::warning('User directory sync refused: the gym is not hosted on the calling node.', [
                    'gym_uuid' => $gym->uuid,
                    'caller_node_id' => $callerNodeId,
                    'server_node_id' => $gym->server_node_id,
                ]);
            }
            if ($callerNode instanceof ServerNode) {
                $this->recordIgnoredGymDirectorySync($gym, $callerNode);
            }

            return response()->json([
                'success' => false,
                'message' => 'User directory sync refused: this gym is not hosted on the calling node.',
            ], 403);
        }

        return null;
    }

    /**
     * The sync looks accounts up by uuid across every gym, then rewrites the
     * gym, email and role. An account that belongs to another gym, or a
     * platform account, must never be pulled into the caller's gym that way.
     */
    private function refuseDirectorySyncOfForeignUser(Gym $gym, ?User $existing): ?JsonResponse
    {
        if ($existing === null) {
            return null;
        }

        if (
            $existing->gym_id === null
            || (int) $existing->gym_id !== (int) $gym->id
            || ! in_array((string) $existing->role, self::DIRECTORY_SYNC_GYM_ROLES, true)
        ) {
            Log::warning('User directory sync refused: the account does not belong to the gym.', [
                'gym_uuid' => $gym->uuid,
                'user_id' => $existing->id,
                'user_gym_id' => $existing->gym_id,
                'caller_node_id' => app()->has('cluster_caller') ? app('cluster_caller')?->id : null,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'User directory sync refused: this account does not belong to the gym.',
            ], 403);
        }

        return null;
    }

    /**
     * Return local cluster sync queue summary for admin observability.
     */
    public function syncJobsSummary(Request $request): JsonResponse
    {
        $counts = [
            ClusterSyncJob::STATUS_PENDING => 0,
            ClusterSyncJob::STATUS_RETRYING => 0,
            ClusterSyncJob::STATUS_FAILED => 0,
            ClusterSyncJob::STATUS_DELIVERED => 0,
        ];

        if (Schema::hasTable('cluster_sync_jobs')) {
            $grouped = ClusterSyncJob::query()
                ->selectRaw('status, COUNT(*) as aggregate_count')
                ->groupBy('status')
                ->pluck('aggregate_count', 'status');

            foreach ($grouped as $status => $count) {
                if (array_key_exists((string) $status, $counts)) {
                    $counts[(string) $status] = (int) $count;
                }
            }
        }

        $recent = [];
        if (Schema::hasTable('cluster_sync_jobs')) {
            $recent = ClusterSyncJob::query()
                ->orderByDesc('id')
                ->limit(10)
                ->get()
                ->map(fn (ClusterSyncJob $job): array => [
                    'id' => (int) $job->id,
                    'uuid' => (string) $job->uuid,
                    'direction' => (string) $job->direction,
                    'event_type' => (string) $job->event_type,
                    'idempotency_key' => is_string($job->idempotency_key) ? $job->idempotency_key : null,
                    'status' => (string) $job->status,
                    'attempts' => (int) $job->attempts,
                    'max_attempts' => (int) $job->max_attempts,
                    'endpoint' => (string) $job->endpoint,
                    'target_kind' => (string) $job->target_kind,
                    'target_node_uuid' => is_string($job->target_node_uuid) ? $job->target_node_uuid : null,
                    'next_attempt_at' => $job->next_attempt_at?->toIso8601String(),
                    'last_error' => is_string($job->last_error) ? mb_substr($job->last_error, 0, 220) : null,
                    'updated_at' => $job->updated_at?->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        return response()->json([
            'success' => true,
            'node_role' => (string) config('cluster.node_role', 'admin'),
            'node_id' => (string) config('cluster.node_id', ''),
            'counts' => $counts,
            'recent' => $recent,
        ]);
    }

    /**
     * Apply admin-initiated gym-owner account actions on a client node.
     */
    public function adminGymOwnerAction(Request $request, ClusterSessionLogoutService $logoutService): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        if ($refusal = $this->refuseRedactedCopy($request)) {
            return $refusal;
        }

        $validated = $request->validate([
            'gym_uuid' => ['required', 'uuid'],
            'action' => ['required', 'string', Rule::in(['approve', 'admin_update', 'delete', 'activate_onboarding', 'skip_billing'])],
            'idempotency_key' => ['nullable', 'uuid'],
            'owner_uuid' => ['nullable', 'uuid'],
            'owner_email' => ['nullable', 'email'],
            'name' => ['nullable', 'string', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'is_active' => ['nullable', 'boolean'],
            'email_verified' => ['nullable', 'boolean'],
            'password' => ['nullable', 'string', 'min:8'],
            'approved_by' => ['nullable', 'integer'],
            'revoke_sessions' => ['nullable', 'boolean'],
        ]);

        $gym = Gym::query()->where('uuid', (string) $validated['gym_uuid'])->first();
        if (! $gym) {
            return response()->json([
                'success' => false,
                'message' => 'Gym not found on this node.',
            ], 404);
        }

        $owner = $this->resolveGymOwnerForClusterAdminAction(
            $gym,
            isset($validated['owner_uuid']) ? (string) $validated['owner_uuid'] : null,
            isset($validated['owner_email']) ? (string) $validated['owner_email'] : null,
        );

        if (! $owner) {
            return response()->json([
                'success' => false,
                'message' => 'Gym owner not found.',
            ], 404);
        }

        $action = (string) $validated['action'];
        $idempotencyKey = is_string($validated['idempotency_key'] ?? null)
            ? trim((string) $validated['idempotency_key'])
            : '';
        $idempotencyCacheKey = $idempotencyKey !== ''
            ? $this->buildOwnerActionIdempotencyCacheKey((string) $gym->uuid, $action, $idempotencyKey)
            : null;

        if ($idempotencyCacheKey !== null) {
            $cachedPayload = Cache::get($idempotencyCacheKey);
            if (is_array($cachedPayload)) {
                return response()->json($cachedPayload);
            }
        }

        $revokeSessions = false;

        if ($action === 'approve') {
            if ($owner->approved_at === null) {
                $owner->approved_at = now();
            }
            if (array_key_exists('approved_by', $validated)) {
                $owner->approved_by = $validated['approved_by'];
            }
            $owner->is_active = true;
            $owner->save();
        } elseif ($action === 'activate_onboarding') {
            if ($owner->approved_at === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gym owner must be approved before onboarding activation.',
                ], 422);
            }

            $owner->account_status = User::ACCOUNT_STATUS_ONBOARDING;
            $owner->is_active = true;
            $owner->save();
        } elseif ($action === 'skip_billing') {
            // The admin skipped this gym's billing. Its owners sign in here,
            // so they are marked past checkout here as well, or sign-in keeps
            // sending them to pay for a package. Only while the skip this node
            // was sent is still on: a retry delivered after the admin stopped
            // the skip must not let the owners in.
            if (! $gym->isBillingSkipped()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Billing is not skipped for this gym on this server, so its owners were not changed.',
                ], 409);
            }

            app(\App\Services\SkipBillingService::class)->markOwnersLive($gym);
            $owner = $owner->fresh() ?? $owner;
        } elseif ($action === 'delete') {
            $ownerUuid = $owner->uuid;
            $ownerEmail = $owner->email;
            $owner->delete();
            $revoked = $logoutService->revokeLocalSessionsByIdentity(
                is_string($ownerUuid) && trim($ownerUuid) !== '' ? trim($ownerUuid) : null,
                is_string($ownerEmail) && trim($ownerEmail) !== '' ? mb_strtolower(trim($ownerEmail)) : null,
            );

            $payload = [
                'success' => true,
                'deleted' => true,
                'revoked_sessions' => $revoked,
                'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
            ];

            $this->cacheOwnerActionResponse($idempotencyCacheKey, $payload);

            return response()->json($payload);
        } else {
            // admin_update mirrors key parts of AdminUserController::update for gym-owner accounts.
            $updateData = [];

            if (array_key_exists('name', $validated)) {
                $updateData['name'] = $validated['name'];
            }
            if (array_key_exists('first_name', $validated)) {
                $updateData['first_name'] = $validated['first_name'];
            }
            if (array_key_exists('last_name', $validated)) {
                $updateData['last_name'] = $validated['last_name'];
            }
            if (array_key_exists('phone', $validated)) {
                $updateData['phone'] = $validated['phone'];
            }
            if (array_key_exists('email', $validated)) {
                $newEmail = mb_strtolower(trim((string) $validated['email']));
                $currentEmail = mb_strtolower(trim((string) ($owner->email ?? '')));
                if ($newEmail === '') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Email cannot be empty.',
                    ], 422);
                }

                if ($newEmail !== $currentEmail) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Gym owner email cannot be changed from this screen.',
                    ], 422);
                }
            }

            if (array_key_exists('is_active', $validated)) {
                $newIsActive = (bool) $validated['is_active'];
                $updateData['is_active'] = $newIsActive;
                if ($newIsActive) {
                    $gym->activate();
                } else {
                    $gym->deactivate();
                }

                if ($newIsActive && $owner->approved_at === null) {
                    $updateData['approved_at'] = now();
                    if (array_key_exists('approved_by', $validated)) {
                        $updateData['approved_by'] = $validated['approved_by'];
                    }
                }
                if (! $newIsActive) {
                    $revokeSessions = true;
                }
            }

            if (! empty($validated['email_verified'])) {
                $updateData['email_verified_at'] = now();
            }

            // Saved before the other fields, so every copy of the account
            // this request sends back to the admin node has the new password.
            if (! empty($validated['password'])) {
                \App\Services\ClusterUserSyncContext::savingPasswordFromAdmin(fn () => $owner->forceFill([
                    'password' => Hash::make((string) $validated['password']),
                    'must_change_password' => false,
                ])->save());
                $revokeSessions = true;
            }

            if ($updateData !== []) {
                $owner->update($updateData);
            }
        }

        if ((bool) ($validated['revoke_sessions'] ?? false)) {
            $revokeSessions = true;
        }

        $revoked = 0;
        if ($revokeSessions) {
            $revoked = $logoutService->revokeLocalSessionsByIdentity(
                is_string($owner->uuid) ? $owner->uuid : null,
                is_string($owner->email) ? $owner->email : null,
            );
        }

        $owner = $owner->fresh();
        $payload = [
            'success' => true,
            'owner' => $this->serializeGymOwnerForAdminControlPlane($owner, $gym),
            'revoked_sessions' => $revoked,
            'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
        ];

        $this->cacheOwnerActionResponse($idempotencyCacheKey, $payload);

        return response()->json($payload);
    }

    private function buildOwnerActionIdempotencyCacheKey(string $gymUuid, string $action, string $idempotencyKey): string
    {
        return 'cluster:owner-action:'.$gymUuid.':'.$action.':'.$idempotencyKey;
    }

    /**
     * @param  array<string,mixed>  $payload
     */
    private function cacheOwnerActionResponse(?string $cacheKey, array $payload): void
    {
        if (! is_string($cacheKey) || trim($cacheKey) === '') {
            return;
        }

        Cache::put($cacheKey, $payload, now()->addDay());
    }

    /**
     * Provision a tenant on this (client) node.
     *
     * Called by the admin node when assigning a new gym to this server.
     * Accepts gym + owner data and upserts them into the local database.
     */
    public function provisionTenant(Request $request): JsonResponse
    {
        $request->validate([
            'gym' => 'required|array',
            'gym.uuid' => 'required|string',
            'gym.name' => 'required|string|max:255',
            'owner' => 'nullable|array',
            'owner.uuid' => 'required_with:owner|string',
            'owner.email' => 'required_with:owner|email',
            'owner.approved_at' => 'nullable|date',
            'owner.approved_by' => 'nullable|integer',
            'cleared_gym_fields' => 'nullable|array',
            'cleared_gym_fields.*' => 'string|max:64',
        ]);

        $gymData = $request->input('gym');
        $ownerData = $request->input('owner');
        $clearedGymFields = (array) $request->input('cleared_gym_fields', []);

        try {
            // Upsert the gym record keyed on UUID.
            // Filter out null values so MySQL uses column defaults (e.g. timezone, currency, locale).
            $existingGym = Gym::withTrashed()->where('uuid', (string) $gymData['uuid'])->first();
            $gymAttributes = collect($gymData)
                ->except(['uuid', 'mailcast_workspace_api_token', 'package_snapshots'])
                ->filter(fn ($v) => $v !== null)
                ->toArray();
            $gymAttributes = $this->mergeExplicitNullGymHostAttributes($gymData, $gymAttributes, $clearedGymFields);
            $gymAttributes = $this->mergeIncomingGymJsonAttributes($existingGym, $gymData, $gymAttributes);
            $gymAttributes = $this->normalizeIncomingGymPackageAssignment($gymData, $gymAttributes);
            $gymAttributes = $this->enforceLocalClientNodeGymAssignment($gymAttributes);

            if (array_key_exists('mailcast_workspace_id', $gymData) && $gymData['mailcast_workspace_id'] === null) {
                $gymAttributes['mailcast_workspace_id'] = null;
            }

            if (array_key_exists('mailcast_workspace_slug', $gymData) && $gymData['mailcast_workspace_slug'] === null) {
                $gymAttributes['mailcast_workspace_slug'] = null;
            }

            if (array_key_exists('mailcast_workspace_api_token', $gymData)) {
                $workspaceToken = is_string($gymData['mailcast_workspace_api_token'])
                    ? trim((string) $gymData['mailcast_workspace_api_token'])
                    : '';

                $gymAttributes['mailcast_workspace_api_token_encrypted'] = $workspaceToken !== ''
                    ? encrypt($workspaceToken)
                    : null;
            }

            $gym = Gym::withTrashed()->updateOrCreate(
                ['uuid' => $gymData['uuid']],
                $gymAttributes
            );

            if ($gym->trashed()) {
                $gym->restore();
            }

            // Upsert the owner user if provided.
            if ($ownerData) {
                $userAttributes = collect($ownerData)
                    ->except(['uuid', 'password_hash', 'email_verified_at'])
                    ->toArray();

                $userAttributes['gym_id'] = $gym->id;

                // Set a temporary password for the INSERT (required NOT NULL column).
                // It will be overwritten with the real hash below.
                $userAttributes['password'] = 'temporary-'.\Illuminate\Support\Str::random(32);

                if (! empty($ownerData['email_verified_at'])) {
                    $userAttributes['email_verified_at'] = $ownerData['email_verified_at'];
                }

                // Filter out null values so MySQL uses column defaults.
                $userAttributes = collect($userAttributes)->filter(fn ($v) => $v !== null)->toArray();

                // Preserve explicit approval state from the admin node when provided.
                if (array_key_exists('approved_at', $ownerData)) {
                    $userAttributes['approved_at'] = $ownerData['approved_at'];
                }

                if (array_key_exists('approved_by', $ownerData)) {
                    $userAttributes['approved_by'] = $ownerData['approved_by'];
                }

                // The admin node sent this owner, so it is not sent back
                // there. The copy made here from this partial payload works
                // out its own account status and password-change flag, and
                // sent back it would overwrite the admin's copy.
                $user = \App\Services\ClusterUserSyncContext::withoutDispatch(function () use ($ownerData, $userAttributes): \App\Models\User {
                    $user = \App\Models\User::withTrashed()->updateOrCreate(
                        ['uuid' => $ownerData['uuid']],
                        $userAttributes
                    );

                    if ($user->trashed()) {
                        $user->restore();
                    }

                    return $user;
                });

                // Set the real password hash directly via DB (already hashed on admin side).
                // This bypasses the Eloquent 'hashed' cast which would double-hash it.
                if (! empty($ownerData['password_hash'])) {
                    \Illuminate\Support\Facades\DB::table('users')
                        ->where('id', $user->id)
                        ->update(['password' => $ownerData['password_hash']]);
                }
            }
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Tenant provisioning failed: '.$e->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Gym and owner replicated successfully.',
        ]);
    }

    /**
     * Gym fields that decide where the gym is reached. The admin owns them, so
     * a null in any push empties them on the node.
     */
    private const HOST_ROUTING_GYM_FIELDS = [
        'subdomain',
        'cloudflare_hostname_id',
        'custom_domain',
        'custom_domain_hostname_id',
    ];

    /**
     * Gym fields an admin edit can empty for a gym on another node, and that
     * the node must empty too. Nulls are otherwise dropped so a new row gets
     * the column defaults (time zone, currency, locale), but then a cleared
     * field kept its old value on the node. Worse, the node's next directory
     * sync wrote that old value back onto the admin. For trial_ends_at that
     * left a gym locked out after the admin removed its trial end date.
     *
     * A null here only empties the node's value when the push names the field
     * in cleared_gym_fields, which the admin sends for the fields its edit
     * emptied. Every push carries the admin's whole gym row, including the
     * ones for skipping billing or the tunnel, and a blank in that row can
     * also mean the node's own value never reached the admin. Emptying on
     * that would wipe the owner's contact details, and a trial gym with no
     * end date counts as subscribed.
     *
     * Only fields both sides keep in step belong here: the contact, address
     * and trial fields the node's directory sync sends back. Description and
     * website are not synced back to the admin, so its copy of them may be
     * blank and must not wipe the node's.
     */
    private const EDIT_CLEARABLE_GYM_FIELDS = [
        'email',
        'phone',
        'address_line_1',
        'address_line_2',
        'city',
        'county',
        'postcode',
        'trial_ends_at',
    ];

    /**
     * Keep explicit nulls for the host-routing fields, and for the fields in
     * EDIT_CLEARABLE_GYM_FIELDS the admin says its edit emptied, so an
     * admin-side clear reaches an already-provisioned child node.
     *
     * @param  array<string, mixed>  $incomingGymData
     * @param  array<string, mixed>  $gymAttributes
     * @param  array<int, mixed>  $clearedGymFields
     * @return array<string, mixed>
     */
    private function mergeExplicitNullGymHostAttributes(array $incomingGymData, array $gymAttributes, array $clearedGymFields = []): array
    {
        $namedClears = array_values(array_intersect(
            self::EDIT_CLEARABLE_GYM_FIELDS,
            array_filter($clearedGymFields, 'is_string'),
        ));

        foreach ([...self::HOST_ROUTING_GYM_FIELDS, ...$namedClears] as $key) {
            if (! array_key_exists($key, $incomingGymData) || $incomingGymData[$key] !== null) {
                continue;
            }

            $gymAttributes[$key] = null;
        }

        return $gymAttributes;
    }

    /**
     * Merge incoming partial JSON blobs into existing gym JSON columns.
     *
     * Internal sync payloads may only include a subset (for example, admin-owned
     * feature flags), so replacing the full JSON column would drop tenant-managed
     * keys such as integrations/kiosk configuration.
     *
     * @param  array<string, mixed>  $incomingGymData
     * @param  array<string, mixed>  $gymAttributes
     * @return array<string, mixed>
     */
    private function mergeIncomingGymJsonAttributes(?Gym $existingGym, array $incomingGymData, array $gymAttributes): array
    {
        foreach (['settings', 'kiosk_settings', 'notification_settings'] as $jsonKey) {
            if (! array_key_exists($jsonKey, $incomingGymData) || ! is_array($incomingGymData[$jsonKey])) {
                continue;
            }

            $incomingValue = $incomingGymData[$jsonKey];
            if ($incomingValue === []) {
                continue;
            }

            $existingValue = [];
            if ($existingGym) {
                $rawExisting = $existingGym->{$jsonKey};
                $existingValue = is_array($rawExisting) ? $rawExisting : [];
            }

            $gymAttributes[$jsonKey] = $this->mergeAssociativeJson($existingValue, $incomingValue);
        }

        return $gymAttributes;
    }

    /**
     * On client nodes, gym writes must always bind to the current node row.
     *
     * @param  array<string, mixed>  $gymAttributes
     * @return array<string, mixed>
     */
    private function enforceLocalClientNodeGymAssignment(array $gymAttributes): array
    {
        if ((string) config('cluster.node_role', 'admin') !== 'client') {
            return $gymAttributes;
        }

        $localNode = $this->requireCurrentClientNodeFromRegistry();

        $gymAttributes['server_node_id'] = (int) $localNode->id;
        $gymAttributes['pending_server_node_id'] = null;

        return $gymAttributes;
    }

    private function requireCurrentClientNodeFromRegistry(): ServerNode
    {
        $nodeUuid = trim((string) config('cluster.node_id', ''));
        if ($nodeUuid === '') {
            throw new \RuntimeException('Tenant sync blocked: CLUSTER_NODE_ID is missing on this client node.');
        }

        $node = ServerNode::query()
            ->where('uuid', $nodeUuid)
            ->where('is_admin_node', false)
            ->first();

        if (! $node) {
            throw new \RuntimeException('Tenant sync blocked: this client node is missing from the server registry.');
        }

        return $node;
    }

    /**
     * Keep package-assignment metadata synced while avoiding FK failures on nodes
     * that do not have the referenced package rows locally.
     *
     * @param  array<string, mixed>  $incomingGymData
     * @param  array<string, mixed>  $gymAttributes
     * @return array<string, mixed>
     */
    private function normalizeIncomingGymPackageAssignment(array $incomingGymData, array $gymAttributes): array
    {
        $hasGymPackageField = array_key_exists('gym_package_id', $incomingGymData);
        $incomingAssignment = data_get($incomingGymData, 'settings.package_assignment');
        $hasAssignmentPayload = is_array($incomingAssignment);
        $packageIdMap = $this->syncIncomingGymPackageSnapshots($incomingGymData);

        if (! $hasGymPackageField && ! $hasAssignmentPayload && $packageIdMap === []) {
            return $gymAttributes;
        }

        $incomingGymPackageId = $this->mapIncomingPackageId(
            $this->normalizePositiveInt($incomingGymData['gym_package_id'] ?? null),
            $packageIdMap
        );
        $assignedGymPackageId = $incomingGymPackageId
            ?? $this->mapIncomingPackageId(
                $this->normalizePositiveInt(data_get($incomingAssignment, 'gym_package_id')),
                $packageIdMap
            );
        $assignedNetworkPackageId = $this->mapIncomingPackageId(
            $this->normalizePositiveInt(data_get($incomingAssignment, 'gym_network_package_id')),
            $packageIdMap
        );
        $effectivePackageId = $assignedNetworkPackageId
            ?? $assignedGymPackageId
            ?? $this->mapIncomingPackageId(
                $this->normalizePositiveInt(data_get($incomingAssignment, 'effective_package_id')),
                $packageIdMap
            );

        $settings = is_array($gymAttributes['settings'] ?? null) ? $gymAttributes['settings'] : [];
        data_set($settings, 'package_assignment.gym_package_id', $assignedGymPackageId);
        data_set($settings, 'package_assignment.gym_network_package_id', $assignedNetworkPackageId);
        data_set($settings, 'package_assignment.effective_package_id', $effectivePackageId);
        $gymAttributes['settings'] = $settings;

        if (! $hasGymPackageField) {
            return $gymAttributes;
        }

        $rawGymPackage = $incomingGymData['gym_package_id'];
        if ($rawGymPackage === null || $rawGymPackage === '' || (is_numeric($rawGymPackage) && (int) $rawGymPackage <= 0)) {
            $gymAttributes['gym_package_id'] = null;

            return $gymAttributes;
        }

        if ($incomingGymPackageId === null) {
            unset($gymAttributes['gym_package_id']);

            return $gymAttributes;
        }

        $localPackageExists = GymPackage::query()->whereKey($incomingGymPackageId)->exists();
        if ($localPackageExists) {
            $gymAttributes['gym_package_id'] = $incomingGymPackageId;

            return $gymAttributes;
        }

        // Keep package assignment in settings, but avoid writing an invalid FK value.
        unset($gymAttributes['gym_package_id']);

        return $gymAttributes;
    }

    /**
     * @return array<int, int>
     */
    private function syncIncomingGymPackageSnapshots(array $incomingGymData): array
    {
        $snapshots = $incomingGymData['package_snapshots'] ?? null;
        if (! is_array($snapshots)) {
            return [];
        }

        $map = [];
        foreach ($snapshots as $snapshot) {
            if (! is_array($snapshot)) {
                continue;
            }

            $incomingPackageId = $this->normalizePositiveInt($snapshot['id'] ?? null);
            if ($incomingPackageId === null) {
                continue;
            }

            $package = $this->upsertIncomingGymPackageSnapshot($snapshot, $incomingPackageId);
            if ($package instanceof GymPackage) {
                $map[$incomingPackageId] = (int) $package->id;
            }
        }

        return $map;
    }

    /**
     * Mirror one of the admin's packages on this node, under the admin's id.
     *
     * Every package id a client node stores is an admin id: the gym's package
     * is looked up on the admin by that id (GymPackageCatalogService), and the
     * node's billing sync sends gym_package_id back to the admin. The local
     * row is only the copy used while the admin cannot be reached. So the copy
     * has to sit at the admin's id. Finding it by code instead broke nodes
     * whose own rows have other ids: a node that only ran the catalogue
     * migration holds basic, scale and pro as ids 1 to 3, while the admin's
     * Scale is id 4. A gym put on Scale was stored as package 2, which is
     * Starter on the admin, so it got Starter's features and limits, and the
     * admin was then told the gym is on Starter.
     *
     * @param array<string, mixed> $snapshot
     */
    private function upsertIncomingGymPackageSnapshot(array $snapshot, int $incomingPackageId): ?GymPackage
    {
        $code = trim((string) ($snapshot['code'] ?? ''));
        if ($code === '') {
            return null;
        }

        $this->releasePackageCodeHeldByAnotherRow($code, $incomingPackageId);

        $package = GymPackage::query()->find($incomingPackageId);

        if (! $package instanceof GymPackage) {
            $package = new GymPackage();
            $package->setAttribute('id', $incomingPackageId);
        }

        $package->forceFill([
            'code' => $code,
            'name' => (string) ($snapshot['name'] ?? $code),
            'description' => (string) ($snapshot['description'] ?? ''),
            'display_order' => (int) ($snapshot['display_order'] ?? 0),
            'is_active' => (bool) ($snapshot['is_active'] ?? true),
            'is_public' => (bool) ($snapshot['is_public'] ?? true),
            'currency' => (string) ($snapshot['currency'] ?? PlatformCurrency::DEFAULT),
            'price' => (float) ($snapshot['price'] ?? 0),
            'billing_period' => (string) ($snapshot['billing_period'] ?? 'monthly'),
            'stripe_price_id' => (string) ($snapshot['stripe_price_id'] ?? ''),
            'annual_price' => is_numeric($snapshot['annual_price'] ?? null) ? (float) $snapshot['annual_price'] : null,
            'annual_stripe_price_id' => (string) ($snapshot['annual_stripe_price_id'] ?? '') ?: null,
            'prices' => GymPackage::normalizePrices($snapshot['prices'] ?? [], (string) ($snapshot['currency'] ?? PlatformCurrency::DEFAULT)),
            'features' => is_array($snapshot['features'] ?? null) ? $snapshot['features'] : [],
            'limits' => is_array($snapshot['limits'] ?? null) ? $snapshot['limits'] : [],
        ]);

        if (! $package->exists || $package->isDirty()) {
            $package->save();
            // The admin just told us about this package; don't keep serving
            // the older answer cached by GymPackageCatalogService.
            Cache::forget(GymPackageCatalogService::clientCacheKey($incomingPackageId));
        }

        return $package;
    }

    /**
     * Package codes are unique. A local row that holds the admin package's
     * code under a different id is this node's own copy (made by a catalogue
     * migration or an older sync), not the admin's package with that code.
     * It gives the code up so the admin's copy can take it, and leaves the
     * public list so nobody picks it by its wrong id. It is kept, not deleted,
     * because gyms may still point at it until the admin sends their package
     * again, and deleting it would clear their package.
     *
     * It also gives up its Stripe prices. An older sync copied the admin
     * package's prices onto it, so it carries the same price ids as the copy
     * about to be made at the admin's id. Every renewal sends the node a
     * subscription event, and the node finds the gym's package by price id
     * with no other hint, taking the lowest id that matches. That was this
     * row, so the next renewal put the gym back on the wrong package and told
     * the admin so. With no prices left here, a price can only find the copy
     * at the admin's id.
     */
    private function releasePackageCodeHeldByAnotherRow(string $code, int $packageId): void
    {
        $holder = GymPackage::query()
            ->where('code', $code)
            ->whereKeyNot($packageId)
            ->first();

        if (! $holder instanceof GymPackage) {
            return;
        }

        $releasedCode = mb_substr($code, 0, 200).'-local-'.$holder->id;
        if (GymPackage::query()->where('code', $releasedCode)->whereKeyNot($holder->id)->exists()) {
            $releasedCode .= '-'.Str::lower(Str::random(6));
        }

        $released = [
            'code' => $releasedCode,
            'is_public' => false,
            'stripe_price_id' => null,
            'annual_stripe_price_id' => null,
            'prices' => $this->pricesWithoutStripeIds($holder->prices),
        ];
        if (Schema::hasColumn('gym_packages', 'legacy_stripe_price_ids')) {
            $released['legacy_stripe_price_ids'] = null;
        }

        $holder->forceFill($released)->save();

        Log::warning('A local package row held an admin package code under another id; its code was released.', [
            'code' => $code,
            'admin_package_id' => $packageId,
            'local_package_id' => $holder->id,
            'released_code' => $releasedCode,
        ]);
    }

    /**
     * The same price table with every Stripe price id emptied. The amounts
     * stay, so the row still reads the same for a gym that points at it.
     */
    private function pricesWithoutStripeIds(mixed $prices): mixed
    {
        if (! is_array($prices)) {
            return $prices;
        }

        foreach ($prices as $currency => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $entry['stripe_price_id'] = '';
            $entry['annual_stripe_price_id'] = '';
            $prices[$currency] = $entry;
        }

        return $prices;
    }

    /**
     * Snapshots are mirrored under the admin's own id, so a mapped id is the
     * same number. An id without a snapshot passes through unchanged too.
     *
     * @param array<int, int> $packageIdMap
     */
    private function mapIncomingPackageId(?int $packageId, array $packageIdMap): ?int
    {
        if ($packageId === null) {
            return null;
        }

        return $packageIdMap[$packageId] ?? $packageId;
    }

    /**
     * Recursively merge associative JSON payloads.
     *
     * List arrays are replaced as a whole to avoid index-wise merges.
     *
     * @param  array<string|int, mixed>  $existing
     * @param  array<string|int, mixed>  $incoming
     * @return array<string|int, mixed>
     */
    private function mergeAssociativeJson(array $existing, array $incoming): array
    {
        foreach ($incoming as $key => $value) {
            if (
                is_array($value)
                && array_key_exists($key, $existing)
                && is_array($existing[$key])
                && ! $this->isListArray($value)
                && ! $this->isListArray($existing[$key])
            ) {
                $existing[$key] = $this->mergeAssociativeJson($existing[$key], $value);

                continue;
            }

            $existing[$key] = $value;
        }

        return $existing;
    }

    /**
     * @param  array<int|string, mixed>  $value
     */
    private function isListArray(array $value): bool
    {
        if (function_exists('array_is_list')) {
            return array_is_list($value);
        }

        return array_keys($value) === range(0, count($value) - 1);
    }

    private function normalizePositiveInt(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $normalized = (int) $value;

        return $normalized > 0 ? $normalized : null;
    }

    /**
     * Export dependent rows for a single_db tenant package from tables that do not carry gym_id
     * (see SingleDbDependentRows; the admin node uses the same walk when it is the source).
     *
     * @param  array<string,array<int,array<string,mixed>>>  $exportTables
     * @param  array<int,string>  $excludedTables
     * @return array<string,array<int,array<string,mixed>>>
     */
    private function exportSingleDbDependentTables(string $dbName, array $exportTables, array $excludedTables): array
    {
        return app(SingleDbDependentRows::class)->export($dbName, $exportTables, $excludedTables);
    }

    private function resolveGymOwnerForClusterAdminAction(
        Gym $gym,
        ?string $ownerUuid,
        ?string $ownerEmail,
    ): ?User {
        $query = User::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $gym->id)
            ->where('role', 'gym_owner');

        if (is_string($ownerUuid) && trim($ownerUuid) !== '') {
            return $query->where('uuid', trim($ownerUuid))->first();
        }

        if (is_string($ownerEmail) && trim($ownerEmail) !== '') {
            return $query->where('email', mb_strtolower(trim($ownerEmail)))->first();
        }

        return $query->orderBy('created_at')->first();
    }

    /**
     * @return array<string,mixed>
     */
    private function serializeGymOwnerForAdminControlPlane(User $owner, Gym $gym): array
    {
        return [
            'id' => (int) $owner->id,
            'uuid' => (string) $owner->uuid,
            'gym_id' => (int) $gym->id,
            'gym_uuid' => (string) $gym->uuid,
            'name' => (string) ($owner->name ?? ''),
            'first_name' => (string) ($owner->first_name ?? ''),
            'last_name' => (string) ($owner->last_name ?? ''),
            'email' => (string) ($owner->email ?? ''),
            'phone' => (string) ($owner->phone ?? ''),
            'role' => (string) ($owner->role ?? 'gym_owner'),
            'is_active' => (bool) $owner->is_active,
            'approved_at' => $owner->approved_at?->toIso8601String(),
            'approved_by' => $owner->approved_by,
            'email_verified_at' => $owner->email_verified_at?->toIso8601String(),
            'account_status' => (string) ($owner->account_status ?? ''),
            'deleted_at' => $owner->deleted_at?->toIso8601String(),
        ];
    }

    /**
     * Build a tenant-managed gym snapshot for cross-node migration payloads.
     *
     * This snapshot is sourced from the hosting node so settings owned by
     * gym operators (website/integrations/kiosk/biometric) are preserved even
     * when the admin control-plane copy is stale.
     *
     * @return array<string,mixed>
     */
    private function buildGymMigrationSnapshot(Gym $gym): array
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $kioskSettings = is_array($gym->kiosk_settings) ? $gym->kiosk_settings : null;
        $notificationSettings = is_array($gym->notification_settings) ? $gym->notification_settings : null;

        return [
            'uuid' => (string) $gym->uuid,
            'name' => (string) $gym->name,
            'slug' => (string) $gym->slug,
            'description' => $gym->description,
            'email' => $gym->email,
            'phone' => $gym->phone,
            'website' => $gym->website,
            'address_line_1' => $gym->address_line_1,
            'address_line_2' => $gym->address_line_2,
            'city' => $gym->city,
            'county' => $gym->county,
            'postcode' => $gym->postcode,
            'country' => $gym->country,
            'timezone' => $gym->timezone,
            'currency' => $gym->currency,
            'locale' => $gym->locale,
            'subscription_status' => $gym->subscription_status,
            'trial_ends_at' => $gym->trial_ends_at?->toIso8601String(),
            'subscription_ends_at' => $gym->subscription_ends_at?->toIso8601String(),
            'stripe_customer_id' => $gym->stripe_customer_id,
            'stripe_subscription_id' => $gym->stripe_subscription_id,
            'settings' => $settings,
            'kiosk_settings' => $kioskSettings,
            'notification_settings' => $notificationSettings,
            'is_active' => (bool) $gym->is_active,
        ];
    }

    /**
     * Export a migration bundle for a gym.
     *
     * This is more complete than exportTenant(): it also includes the source gym_id and
     * the list of users (central DB) that belong to the gym so we can remap user IDs on
     * the target node.
     */
    public function exportTenantPackage(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'gym_uuid' => 'required|string',
            ]);

            $gymUuid = (string) $request->input('gym_uuid');

            $gym = Gym::query()->where('uuid', $gymUuid)->first();
            if (! $gym) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gym not found.',
                ], 404);
            }

            if (empty($gym->tenant_database)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gym has no tenant_database configured on this node.',
                ], 400);
            }

            $tenantDb = (string) $gym->tenant_database;
            $dump = $this->dumpTenantDatabase($tenantDb);
            if (! $dump['success']) {
                return response()->json([
                    'success' => false,
                    'message' => $dump['message'] ?? 'Export failed.',
                    'debug' => $dump['debug'] ?? null,
                ], 500);
            }

            $users = User::query()
                ->where('gym_id', $gym->id)
                ->get();

            $userPayload = $users->map(function (User $user) {
                $attrs = $user->getAttributes();
                $payload = [
                    // Source numeric id is required for remapping.
                    'id' => $user->id,
                    'uuid' => $user->uuid,
                ];

                // Only send fillable attributes, to avoid coupling to internal Laravel columns.
                foreach ($user->getFillable() as $key) {
                    if ($key === 'password') {
                        continue;
                    }
                    if (array_key_exists($key, $attrs)) {
                        $payload[$key] = $attrs[$key];
                    }
                }

                // Password is already hashed on the source node.
                $payload['password_hash'] = $attrs['password'] ?? null;

                // Normalize date fields to strings.
                if (! empty($payload['email_verified_at']) && $payload['email_verified_at'] instanceof \DateTimeInterface) {
                    $payload['email_verified_at'] = $payload['email_verified_at']->format(DATE_ATOM);
                }

                return TenantMoveSecrets::openUser($payload);
            })->values()->toArray();

            return response()->json([
                'success' => true,
                'tenant_database' => $tenantDb,
                'source_gym_id' => $gym->id,
                'dump_data' => $dump['dump_data'] ?? '',
                'gym' => $this->buildGymMigrationSnapshot($gym),
                'users' => $userPayload,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Export tenant package failed: '.mb_substr($e->getMessage(), 0, 500),
            ], 500);
        }
    }

    /**
     * Import a migration bundle for a gym.
     *
     * Flow:
     * 1) Import the tenant SQL dump into the tenant database.
     * 2) Upsert the gym + users into the central DB (node-local IDs will differ).
     * 3) Remap gym_id + user_id references inside the tenant database to match the target node.
     */
    public function importTenantPackage(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'gym' => 'required|array',
                'gym.uuid' => 'required|string',
                'gym.name' => 'required|string|max:255',
                'gym.tenant_database' => 'required|string|max:64',
                'dump_data' => 'required|string',
                'source_gym_id' => 'required|integer',
                'users' => 'nullable|array',
                'users.*.id' => 'required_with:users|integer',
                'users.*.uuid' => 'required_with:users|string',
            ]);

            $gymData = $request->input('gym');
            $dumpData = (string) $request->input('dump_data');
            $sourceGymId = (int) $request->input('source_gym_id');
            $usersData = $request->input('users', []);

            $tenantDb = (string) ($gymData['tenant_database'] ?? '');
            if ($tenantDb === '' || preg_match('/^[A-Za-z0-9_]+$/', $tenantDb) !== 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid tenant_database name.',
                ], 400);
            }

            // Step 1: Import dump (creates DB if needed).
            $import = $this->importTenantDatabaseDump($tenantDb, $dumpData);
            if (! $import['success']) {
                return response()->json([
                    'success' => false,
                    'message' => $import['message'] ?? 'Import failed.',
                    'debug' => $import['debug'] ?? null,
                ], 500);
            }

            // Step 2: Upsert gym record keyed on UUID.
            $gymAttributes = collect($gymData)->except(['uuid', 'package_snapshots'])->filter(fn ($v) => $v !== null)->toArray();
            $gymAttributes = $this->normalizeIncomingGymPackageAssignment($gymData, $gymAttributes);
            $gymAttributes = $this->enforceLocalClientNodeGymAssignment($gymAttributes);
            $gym = Gym::withTrashed()->updateOrCreate(
                ['uuid' => $gymData['uuid']],
                $gymAttributes
            );

            if ($gym->trashed()) {
                $gym->restore();
            }

            // Step 3: Upsert users and build an old_id -> new_id map.
            $userIdMap = [];
            $pendingUserRefUpdates = [];
            $fillable = (new User)->getFillable();
            $fillableMap = array_fill_keys($fillable, true);

            foreach ($usersData as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $oldId = isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : null;
                $uuid = isset($row['uuid']) ? (string) $row['uuid'] : '';
                if ($oldId === null || $uuid === '') {
                    continue;
                }

                $passwordHash = isset($row['password_hash']) ? (string) $row['password_hash'] : null;

                $attrs = TenantMoveSecrets::sealUser($row, array_intersect_key($row, $fillableMap));
                unset($attrs['password']);
                unset($attrs['gym_id']);

                // Stash fields that reference other user IDs so we can remap after we know all target IDs.
                $pendingUserRefUpdates[] = [
                    'uuid' => $uuid,
                    'trainer_id' => isset($attrs['trainer_id']) ? $attrs['trainer_id'] : null,
                    'approved_by' => isset($attrs['approved_by']) ? $attrs['approved_by'] : null,
                ];

                // Set foreign keys to null for now; we'll fix them after building the map.
                $attrs['trainer_id'] = null;
                $attrs['approved_by'] = null;

                $attrs['gym_id'] = $gym->id;
                $attrs['password'] = 'temporary-'.Str::random(32);

                // Filter out nulls so MySQL uses defaults.
                $attrs = collect($attrs)->filter(fn ($v) => $v !== null)->toArray();

                // Ensure we explicitly clear these fields on upsert (important for retries).
                $attrs['trainer_id'] = null;
                $attrs['approved_by'] = null;

                // Sent by the admin node, so not sent back there: this copy
                // has no approver yet and would overwrite the admin's copy.
                $user = \App\Services\ClusterUserSyncContext::withoutDispatch(function () use ($uuid, $attrs): User {
                    $user = User::withTrashed()->updateOrCreate(['uuid' => $uuid], $attrs);
                    if ($user->trashed()) {
                        $user->restore();
                    }

                    return $user;
                });

                // Apply hashed password directly (avoid double-hashing).
                if (! empty($passwordHash)) {
                    DB::table('users')->where('id', $user->id)->update(['password' => $passwordHash]);
                }

                $userIdMap[$oldId] = $user->id;
            }

            // Remap intra-user references (trainer_id, approved_by) now that we have the map.
            foreach ($pendingUserRefUpdates as $row) {
                $uuid = (string) ($row['uuid'] ?? '');
                if ($uuid === '') {
                    continue;
                }

                $updates = [];

                $trainerOld = $row['trainer_id'] ?? null;
                if (is_numeric($trainerOld)) {
                    $updates['trainer_id'] = $userIdMap[(int) $trainerOld] ?? null;
                }

                $approvedOld = $row['approved_by'] ?? null;
                if (is_numeric($approvedOld)) {
                    $updates['approved_by'] = $userIdMap[(int) $approvedOld] ?? null;
                }

                if ($updates !== []) {
                    User::query()->where('uuid', $uuid)->update($updates);
                }
            }

            // Step 4: Remap tenant DB references to match this node.
            $remap = $this->remapTenantDatabaseIds(
                tenantDb: $tenantDb,
                sourceGymId: $sourceGymId,
                targetGymId: (int) $gym->id,
                userIdMap: $userIdMap,
            );

            if (! $remap['success']) {
                return response()->json([
                    'success' => false,
                    'message' => $remap['message'] ?? 'Tenant remap failed.',
                ], 500);
            }

            return response()->json([
                'success' => true,
                'target_gym_id' => $gym->id,
                'migrated_users' => count($userIdMap),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Import tenant package failed: '.mb_substr($e->getMessage(), 0, 500),
            ], 500);
        }
    }

    /**
     * Export a single-db migration bundle for a gym.
     *
     * TENANCY_MODE=single_db:
     * - All tenant data lives in the main DB and is scoped by gym_id.
     * - We export all rows from tables that contain gym_id (excluding central tables like gyms/users),
     *   plus a small set of dependent tables that lack gym_id (transaction_items, feedback_internal_notes).
     *
     * Returns a compressed JSON package (gzip+base64) when supported.
     */
    public function exportSingleDbPackage(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'gym_uuid' => 'required|string',
            ]);

            $gymUuid = (string) $request->input('gym_uuid');

            $gym = Gym::query()->where('uuid', $gymUuid)->first();
            if (! $gym) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gym not found.',
                ], 404);
            }

            $dbRow = DB::selectOne('SELECT DATABASE() as db');
            $dbName = (string) (($dbRow->db ?? null) ?: DB::connection()->getDatabaseName());

            $tables = DB::select(
                "SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = ? AND column_name = 'gym_id'",
                [$dbName]
            );

            $excludedTables = [
                'gyms',
                'users',
                'tenant_migrations',
            ];

            $tableNames = [];
            foreach ($tables as $row) {
                $table = (string) ($row->table_name ?? '');
                if ($table === '' || in_array($table, $excludedTables, true)) {
                    continue;
                }
                $tableNames[] = $table;
            }

            // Fallback: some MySQL installations restrict information_schema visibility.
            // If we found no gym_id tables (after exclusions), scan via SHOW TABLES + SHOW COLUMNS.
            if ($tableNames === []) {
                $showTables = DB::select('SHOW TABLES');
                $allTables = [];

                foreach ($showTables as $r) {
                    $vals = array_values((array) $r);
                    $table = isset($vals[0]) ? (string) $vals[0] : '';
                    if ($table === '') {
                        continue;
                    }

                    $allTables[] = $table;

                    if (in_array($table, $excludedTables, true)) {
                        continue;
                    }

                    $safeTable = str_replace('`', '``', $table);
                    $hasGymId = DB::selectOne("SHOW COLUMNS FROM `{$safeTable}` LIKE 'gym_id'");
                    if ($hasGymId !== null) {
                        $tableNames[] = $table;
                    }
                }

                if ($tableNames === []) {
                    return response()->json([
                        'success' => false,
                        'message' => "No gym_id-scoped tables found in database '{$dbName}'. Are you sure this node stores tenant data in the shared DB (TENANCY_MODE=single_db)?",
                        'debug' => [
                            'db_name' => $dbName,
                            'excluded_tables' => $excludedTables,
                            'tables_in_schema_sample' => array_slice($allTables, 0, 30),
                        ],
                    ], 500);
                }
            }

            $exportTables = [];
            $tableCounts = [];

            foreach ($tableNames as $table) {
                $rows = DB::table($table)->where('gym_id', $gym->id)->get();
                $payload = $rows->map(fn ($r) => (array) $r)->values()->toArray();

                $exportTables[$table] = $payload;
                $tableCounts[$table] = count($payload);
            }

            // Include dependent child tables that do not have gym_id but reference
            // already-exported tenant rows (for example support_ticket_messages).
            $dependentTables = $this->exportSingleDbDependentTables(
                dbName: $dbName,
                exportTables: $exportTables,
                excludedTables: $excludedTables,
            );

            foreach ($dependentTables as $table => $rows) {
                $exportTables[$table] = $rows;
                $tableCounts[$table] = count($rows);
            }

            // The admin re-reads the counts just before purging a moved gym's
            // source copy, to see whether anything was written here after the
            // export. It needs the numbers only, not the package.
            if ($request->boolean('counts_only')) {
                return response()->json([
                    'success' => true,
                    'gym_uuid' => $gym->uuid,
                    'source_gym_id' => $gym->id,
                    'user_count' => User::query()->where('gym_id', $gym->id)->count(),
                    'table_counts' => $tableCounts,
                ]);
            }

            // Export users (central table) so the target can remap user references.
            $users = User::query()->where('gym_id', $gym->id)->get();
            $userPayload = $users->map(function (User $user) {
                $attrs = $user->getAttributes();
                $payload = [
                    'id' => $user->id,
                    'uuid' => $user->uuid,
                ];

                foreach ($user->getFillable() as $key) {
                    if ($key === 'password') {
                        continue;
                    }
                    if (array_key_exists($key, $attrs)) {
                        $payload[$key] = $attrs[$key];
                    }
                }

                $payload['password_hash'] = $attrs['password'] ?? null;

                if (! empty($payload['email_verified_at']) && $payload['email_verified_at'] instanceof \DateTimeInterface) {
                    $payload['email_verified_at'] = $payload['email_verified_at']->format(DATE_ATOM);
                }

                return TenantMoveSecrets::openUser($payload);
            })->values()->toArray();

            $package = [
                'version' => 1,
                'gym_uuid' => $gym->uuid,
                'source_gym_id' => $gym->id,
                'exported_at' => now()->toIso8601String(),
                'users' => $userPayload,
                'tables' => TenantMoveSecrets::openTables($exportTables),
            ];

            $packageJson = json_encode($package, JSON_THROW_ON_ERROR);
            $encoding = 'json';
            $data = $packageJson;

            if (function_exists('gzencode')) {
                $gz = gzencode($packageJson, 6);
                if ($gz !== false) {
                    $encoding = 'gzip+base64';
                    $data = base64_encode($gz);
                }
            }

            return response()->json([
                'success' => true,
                'gym_uuid' => $gym->uuid,
                'source_gym_id' => $gym->id,
                'gym' => $this->buildGymMigrationSnapshot($gym),
                'package_encoding' => $encoding,
                'package_data' => $data,
                'user_count' => count($userPayload),
                'table_counts' => $tableCounts,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Export single-db package failed: '.mb_substr($e->getMessage(), 0, 500),
            ], 500);
        }
    }

    /**
     * Import a single-db migration bundle for a gym.
     *
     * This imports gym-scoped rows into the local DB and remaps IDs to avoid collisions.
     * The target gym and users are upserted by UUID, then all other table IDs are offset
     * by the current max(id) on the target node.
     */
    public function importSingleDbPackage(Request $request, SingleDbTenantPackageImporter $importer): JsonResponse
    {
        try {
            $request->validate([
                'gym' => 'required|array',
                'gym.uuid' => 'required|string',
                'gym.name' => 'required|string|max:255',
                'package_encoding' => 'required|string',
                'package_data' => 'required|string',
            ]);

            $gymData = $request->input('gym');

            try {
                $package = $importer->decode(
                    (string) $request->input('package_encoding'),
                    (string) $request->input('package_data')
                );

                $importResult = $importer->import(
                    $gymData,
                    $package,
                    fn (array $gymAttributes, array $incomingGymData): array => $this->enforceLocalClientNodeGymAssignment(
                        $this->normalizeIncomingGymPackageAssignment($incomingGymData, $gymAttributes)
                    ),
                );
            } catch (\InvalidArgumentException $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 400);
            }

            return response()->json([
                'success' => true,
                'target_gym_id' => $importResult['target_gym_id'] ?? null,
                'source_gym_id' => $importResult['source_gym_id'] ?? null,
                'migrated_users' => $importResult['migrated_users'] ?? 0,
                'table_counts' => $importResult['table_counts'] ?? [],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Import single-db package failed: '.mb_substr($e->getMessage(), 0, 500),
            ], 500);
        }
    }

    /**
     * Purge a gym's single-db dataset from this node (deprovision / cleanup after migration).
     *
     * Destructive: hard-deletes the gym row (triggering FK cascades) and then hard-deletes
     * the gym's users.
     */
    public function purgeSingleDbTenant(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'gym_uuid' => 'required|string',
            ]);

            $gymUuid = (string) $request->input('gym_uuid');

            $gym = Gym::withTrashed()->where('uuid', $gymUuid)->first();
            if (! $gym) {
                // A retry after a lost reply lands here. Point the caller at the list of
                // kept files the earlier purge wrote, if there is one.
                $listFile = GymDataPurgeService::keptFilesListPath($gymUuid);
                $hasList = false;
                try {
                    $hasList = Storage::disk('local')->exists($listFile);
                } catch (\Throwable) {
                    // The reply does not depend on the list.
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Gym not found on this node (already purged).',
                    'file_cleanup' => $hasList ? ['source_list_file' => $listFile] : null,
                ]);
            }

            // Optional safety guard: don’t allow purging a gym that is part of a shared dataset.
            if ($gym->gymNetwork && $gym->gymNetwork->share_dataset) {
                return response()->json([
                    'success' => false,
                    'message' => 'Refusing to purge: this gym is in a linked-gym network with share_dataset=true. Purging would orphan shared data; split/disable shared dataset first.',
                ], 400);
            }

            // Two callers use this endpoint: deleting a gym (AdminGymController sends
            // purpose=delete) and removing the old node's copy after a gym moves node
            // (TenantMigrationService, tenants:purge-source-copy). Anything but an explicit
            // delete keeps the files, because the move does not copy all of them and the new
            // node's rows still point at them. A caller that forgets the flag leaves files
            // behind rather than destroying the only copy.
            $afterMigration = $request->input('purpose') !== 'delete';

            $purge = app(GymDataPurgeService::class)->purgeSingleDbGym($gym, $afterMigration);
            if (! ($purge['success'] ?? false)) {
                return response()->json([
                    'success' => false,
                    'message' => (string) ($purge['message'] ?? 'Gym purge failed.'),
                    'file_cleanup' => $purge['file_cleanup'] ?? null,
                ], 500);
            }

            return response()->json([
                'success' => true,
                'purged_gym_id' => $purge['purged_gym_id'] ?? (int) $gym->id,
                'purged_users' => $purge['purged_users'] ?? 0,
                'purged_tables' => $purge['purged_tables'] ?? [],
                'file_cleanup' => $purge['file_cleanup'] ?? null,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Purge single-db tenant failed: '.mb_substr($e->getMessage(), 0, 500),
            ], 500);
        }
    }

    /**
     * Export file-backed tenant media for a gym.
     *
     * Returns a JSON payload with base64-encoded images so they can be
     * transferred to another node during migration. Files are read from
     * configured storage disks.
     */
    public function exportTenantPhotos(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'gym_uuid' => 'required|string',
            ]);

            $gymUuid = (string) $request->input('gym_uuid');

            $gym = Gym::query()->where('uuid', $gymUuid)->first();
            if (! $gym) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gym not found.',
                ], 404);
            }

            $disk = Storage::disk('local');

            // 1) Member photos — users with a non-empty photo_path.
            $memberPhotos = [];
            User::query()
                ->where('gym_id', $gym->id)
                ->whereNotNull('photo_path')
                ->where('photo_path', '!=', '')
                ->where('photo_path', '!=', 'request@on.next.signon')
                ->orderBy('id')
                ->chunk(100, function ($users) use ($disk, &$memberPhotos) {
                    foreach ($users as $user) {
                        // Only a photo in this gym's own folder is copied, never
                        // another gym's file a CSV-imported path points at.
                        $path = (string) MemberFilePaths::memberPhoto($user->photo_path, $user->gym_id);
                        if ($path === '' || ! $disk->exists($path)) {
                            continue;
                        }

                        $memberPhotos[] = [
                            'user_uuid' => $user->uuid,
                            'path' => $path,
                            'data' => base64_encode($disk->get($path)),
                        ];
                    }
                });

            // 2) Webcam captures — images with a local_path.
            $webcamPhotos = [];
            WebcamCapture::query()
                ->where('gym_id', $gym->id)
                ->whereNotNull('local_path')
                ->where('local_path', '!=', '')
                ->orderBy('id')
                ->chunk(100, function ($captures) use ($disk, &$webcamPhotos) {
                    foreach ($captures as $capture) {
                        $path = (string) $capture->local_path;
                        if ($path === '' || ! $disk->exists($path)) {
                            continue;
                        }

                        $webcamPhotos[] = [
                            'capture_id' => $capture->id,
                            'path' => $path,
                            'data' => base64_encode($disk->get($path)),
                        ];
                    }
                });

            // 3) Gym media (logos + banner).
            $gymMedia = [];
            foreach (['logo_path', 'logo_light_path', 'banner_path'] as $field) {
                $path = (string) ($gym->$field ?? '');
                if ($path !== '' && $disk->exists($path)) {
                    $gymMedia[] = [
                        'field' => $field,
                        'path' => $path,
                        'data' => base64_encode($disk->get($path)),
                    ];
                }
            }

            // 4) Support ticket attachment files (stored on the public disk).
            $supportAttachments = [];
            if (Schema::hasTable('support_tickets') && Schema::hasTable('support_ticket_messages')) {
                $seenAttachmentPaths = [];

                $messages = DB::table('support_ticket_messages as stm')
                    ->join('support_tickets as st', 'st.id', '=', 'stm.support_ticket_id')
                    ->where('st.gym_id', $gym->id)
                    ->whereNotNull('stm.attachments')
                    ->select(['stm.attachments'])
                    ->get();

                foreach ($messages as $messageRow) {
                    $attachmentsRaw = $messageRow->attachments ?? null;
                    $attachments = [];

                    if (is_string($attachmentsRaw) && trim($attachmentsRaw) !== '') {
                        try {
                            $decoded = json_decode($attachmentsRaw, true, 512, JSON_THROW_ON_ERROR);
                            if (is_array($decoded)) {
                                $attachments = $decoded;
                            }
                        } catch (\Throwable) {
                            $attachments = [];
                        }
                    } elseif (is_array($attachmentsRaw)) {
                        $attachments = $attachmentsRaw;
                    }

                    foreach ($attachments as $attachment) {
                        if (! is_array($attachment)) {
                            continue;
                        }

                        $diskName = is_string($attachment['disk'] ?? null) && trim((string) $attachment['disk']) !== ''
                            ? trim((string) $attachment['disk'])
                            : 'public';
                        $path = is_string($attachment['path'] ?? null) ? trim((string) $attachment['path']) : '';

                        if ($path === '') {
                            continue;
                        }

                        $dedupeKey = $diskName.':'.$path;
                        if (isset($seenAttachmentPaths[$dedupeKey])) {
                            continue;
                        }
                        $seenAttachmentPaths[$dedupeKey] = true;

                        try {
                            $attachmentDisk = Storage::disk($diskName);
                        } catch (\Throwable) {
                            continue;
                        }

                        if (! $attachmentDisk->exists($path)) {
                            continue;
                        }

                        $supportAttachments[] = [
                            'disk' => $diskName,
                            'path' => $path,
                            'data' => base64_encode($attachmentDisk->get($path)),
                        ];
                    }
                }
            }

            $payload = [
                'member_photos' => $memberPhotos,
                'webcam_photos' => $webcamPhotos,
                'gym_media' => $gymMedia,
                'support_attachments' => $supportAttachments,
            ];

            $encoding = 'json';
            $data = json_encode($payload, JSON_THROW_ON_ERROR);

            if (function_exists('gzencode')) {
                $gz = gzencode($data, 6);
                if ($gz !== false) {
                    $encoding = 'gzip+base64';
                    $data = base64_encode($gz);
                }
            }

            return response()->json([
                'success' => true,
                'encoding' => $encoding,
                'data' => $data,
                'member_photo_count' => count($memberPhotos),
                'webcam_photo_count' => count($webcamPhotos),
                'gym_media_count' => count($gymMedia),
                'support_attachment_count' => count($supportAttachments),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Export tenant photos failed: '.mb_substr($e->getMessage(), 0, 500),
            ], 500);
        }
    }

    /**
     * Import member photos and webcam capture images for a gym.
     *
     * Receives a JSON payload with base64-encoded images and writes them
     * to local disk. Member photos are matched by user UUID and the
     * user's photo_path is updated to the new local path.
     */
    public function importTenantPhotos(Request $request, TenantPhotoPackageImporter $importer): JsonResponse
    {
        try {
            $request->validate([
                'gym_uuid' => 'required|string',
                'encoding' => 'required|string',
                'data' => 'required|string',
            ]);

            $gym = Gym::query()->where('uuid', (string) $request->input('gym_uuid'))->first();
            if (! $gym) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gym not found.',
                ], 404);
            }

            try {
                $imported = $importer->import(
                    $gym,
                    (string) $request->input('encoding'),
                    (string) $request->input('data')
                );
            } catch (\InvalidArgumentException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
            }

            return response()->json(['success' => true] + $imported);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Import tenant photos failed: '.mb_substr($e->getMessage(), 0, 500),
            ], 500);
        }
    }

    /**
     * Admin → source node during a gym move: one page of the gym's documents,
     * email attachments, pictures, support attachments, website files or the
     * files in its own folders (see TenantFileTransferService::KINDS). The admin asks again from next_after_id
     * until it comes back null.
     */
    public function exportTenantFiles(Request $request, TenantFileTransferService $files): JsonResponse
    {
        try {
            $request->validate([
                'gym_uuid' => 'required|string',
                'kind' => ['required', 'string', Rule::in(TenantFileTransferService::KINDS)],
                'after_id' => 'nullable|integer|min:0',
            ]);

            $gym = Gym::query()->where('uuid', (string) $request->input('gym_uuid'))->first();
            if (! $gym) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gym not found.',
                ], 404);
            }

            $kind = (string) $request->input('kind');
            $page = $files->exportPage($gym, $kind, (int) $request->input('after_id', 0));

            return response()->json(['success' => true, 'kind' => $kind] + $page);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Export tenant files failed: '.mb_substr($e->getMessage(), 0, 500),
            ], 500);
        }
    }

    /**
     * Admin → target node during a gym move: save one page of files sent by
     * exportTenantFiles on the source. Says how many are in place, and why
     * any are not, so the admin can stop the move before the switch-over.
     * With dry_run it says where each file would go and writes nothing.
     */
    public function importTenantFiles(Request $request, TenantFileTransferService $files): JsonResponse
    {
        try {
            $request->validate([
                'gym_uuid' => 'required|string',
                'kind' => ['required', 'string', Rule::in(TenantFileTransferService::KINDS)],
                'entries' => 'present|array',
                'dry_run' => 'sometimes|boolean',
            ]);

            $dryRun = $request->boolean('dry_run');

            $gym = Gym::query()->where('uuid', (string) $request->input('gym_uuid'))->first();
            if (! $gym) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gym not found.',
                ], 404);
            }

            $kind = (string) $request->input('kind');
            $result = $files->importPage($gym, $kind, (array) $request->input('entries', []), $dryRun);

            return response()->json(['success' => true, 'kind' => $kind] + $result);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Import tenant files failed: '.mb_substr($e->getMessage(), 0, 500),
            ], 500);
        }
    }

    /**
     * Purge a gym's multi-db dataset from this node (drop tenant database + delete central rows).
     *
     * Destructive: drops the tenant database and hard-deletes the gym's users from the central DB.
     * Called by the admin node after a successful multi_db migration to clean up the source.
     */
    public function purgeMultiDbTenant(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'gym_uuid' => 'required|string',
                'tenant_database' => 'required|string|max:64',
            ]);

            $gymUuid = (string) $request->input('gym_uuid');
            $tenantDb = (string) $request->input('tenant_database');

            $gym = Gym::withTrashed()->where('uuid', $gymUuid)->first();
            if (! $gym) {
                return response()->json([
                    'success' => true,
                    'message' => 'Gym not found on this node (already purged).',
                ]);
            }

            // Safety: validate the tenant_database name.
            if (preg_match('/^[A-Za-z0-9_]+$/', $tenantDb) !== 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid tenant_database name.',
                ], 400);
            }

            // Never drop this node's own central schema or a MySQL system schema:
            // a tenant database is always a separate schema, so a request naming
            // one of these is a mistake and would take every gym on the node down.
            $protectedDatabases = array_map('strtolower', [
                (string) DB::connection()->getDatabaseName(),
                'mysql',
                'information_schema',
                'performance_schema',
                'sys',
            ]);
            if (in_array(strtolower($tenantDb), $protectedDatabases, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Refusing to drop a database that is not a tenant database.',
                ], 422);
            }

            $gymId = (int) $gym->id;
            $usersDeleted = 0;

            DB::beginTransaction();
            try {
                // Drop the tenant database if it exists.
                DB::statement("DROP DATABASE IF EXISTS `{$tenantDb}`");

                // Delete users from the central DB.
                $usersDeleted = DB::table('users')->where('gym_id', $gymId)->delete();

                // Delete the gym record (triggers FK cascades on gym_id-scoped tables).
                DB::table('gyms')->where('id', $gymId)->delete();

                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }

            return response()->json([
                'success' => true,
                'dropped_database' => $tenantDb,
                'purged_users' => $usersDeleted,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Purge multi-db tenant failed: '.mb_substr($e->getMessage(), 0, 500),
            ], 500);
        }
    }

    /**
     * A client node reports that someone signed out there, so the admin and
     * the other nodes sign them out too. Only users of gyms the calling node
     * hosts are signed out; anyone else named in the request is left alone
     * and the reply is still a success, so the sender does not queue retries.
     */
    public function syncLogout(Request $request, ClusterSessionLogoutService $logoutService): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Only admin can orchestrate cluster logout sync.',
            ], 400);
        }

        $validated = $request->validate([
            'user_uuid' => 'nullable|uuid',
            'email' => 'nullable|email',
        ]);

        $userUuid = isset($validated['user_uuid']) ? trim((string) $validated['user_uuid']) : null;
        $email = isset($validated['email']) ? mb_strtolower(trim((string) $validated['email'])) : null;

        if (($userUuid === null || $userUuid === '') && ($email === null || $email === '')) {
            return response()->json([
                'success' => false,
                'message' => 'user_uuid or email is required.',
            ], 422);
        }

        $callerNode = app()->has('cluster_caller') ? app('cluster_caller') : null;
        if (! $callerNode instanceof ServerNode) {
            return response()->json([
                'success' => false,
                'message' => 'Logout sync refused: the calling node could not be identified.',
            ], 403);
        }

        $report = $logoutService->propagateFromClientNode($callerNode, $userUuid, $email);

        return response()->json([
            'success' => true,
            'local_revoked' => $report['local_revoked'],
            'attempted' => $report['attempted'],
            'successful' => $report['successful'],
            'failed' => $report['failed'],
            'failed_nodes' => $report['failed_nodes'],
        ]);
    }

    /**
     * Revoke local sessions for a user identity on the current node.
     */
    public function logoutUser(Request $request, ClusterSessionLogoutService $logoutService): JsonResponse
    {
        $validated = $request->validate([
            'user_uuid' => 'nullable|uuid',
            'email' => 'nullable|email',
        ]);

        $userUuid = isset($validated['user_uuid']) ? trim((string) $validated['user_uuid']) : null;
        $email = isset($validated['email']) ? mb_strtolower(trim((string) $validated['email'])) : null;

        if (($userUuid === null || $userUuid === '') && ($email === null || $email === '')) {
            return response()->json([
                'success' => false,
                'message' => 'user_uuid or email is required.',
            ], 422);
        }

        $revoked = $logoutService->revokeLocalSessionsByIdentity($userUuid, $email);

        return response()->json([
            'success' => true,
            'revoked' => $revoked,
        ]);
    }

    /**
     * Verify user credentials — admin node calls client nodes to authenticate
     * users whose records were purged from admin after migration.
     *
     * Returns the user's profile data if credentials are valid.
     */
    public function verifyCredentials(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|string|email',
            'password' => 'required|string',
            'client_ip' => 'nullable|ip',
        ]);

        $email = mb_strtolower(trim((string) $request->input('email')));
        $password = (string) $request->input('password');
        $clientIp = $request->input('client_ip');
        $clientIp = is_string($clientIp) ? trim($clientIp) : null;
        $clientIp = ($clientIp !== null && filter_var($clientIp, FILTER_VALIDATE_IP)) ? $clientIp : null;
        $candidateCount = User::authCandidatesByEmail($email)->count();

        AuthFlowLogger::log('auth.internal.verify_credentials.start', [
            'email' => AuthFlowLogger::normalizeEmail($email),
            'candidate_count' => $candidateCount,
            'caller_node_id' => app()->has('cluster_caller_node_id') ? app('cluster_caller_node_id') : null,
        ], 'info', $request);

        $user = User::findPasswordMatchByEmail($email, $password);
        if (! $user) {
            AuthFlowLogger::log('auth.internal.verify_credentials.invalid', [
                'email' => AuthFlowLogger::normalizeEmail($email),
                'candidate_count' => $candidateCount,
            ], 'warning', $request);

            return response()->json([
                'success' => false,
                'message' => 'Invalid credentials.',
            ], 401);
        }

        if (! $user->is_active) {
            AuthFlowLogger::log('auth.internal.verify_credentials.inactive', [
                'email' => AuthFlowLogger::normalizeEmail($email),
                'user_id' => $user->id,
                'user_uuid' => $user->uuid,
                'user_role' => $user->role,
                'user_gym_id' => $user->gym_id,
            ], 'warning', $request);

            return response()->json([
                'success' => false,
                'message' => 'Account is inactive.',
            ], 403);
        }

        if ($clientIp !== null) {
            $activeBlock = LoginIpBlock::activeForIpAndRole($clientIp, (string) $user->role);

            if ($activeBlock !== null) {
                AuthFlowLogger::log('auth.internal.verify_credentials.blocked_ip', [
                    'email' => AuthFlowLogger::normalizeEmail($email),
                    'user_id' => $user->id,
                    'user_uuid' => $user->uuid,
                    'user_role' => $user->role,
                    'client_ip' => $clientIp,
                    'ip_block_id' => $activeBlock->id,
                ], 'warning', $request);

                return response()->json([
                    'success' => false,
                    'message' => 'IP blocked by brute-force protection.',
                ], 423);
            }
        }

        $user->loadMissing('gym.serverNode');
        $gymUuid = $user->gym ? $user->gym->uuid : null;
        $gymName = trim((string) ($user->gym?->name ?? ''));
        $hostUrl = method_exists($user, 'regionalServerUrl')
            ? rtrim(trim((string) ($user->regionalServerUrl() ?? '')), '/')
            : '';

        AuthFlowLogger::log('auth.internal.verify_credentials.success', [
            'email' => AuthFlowLogger::normalizeEmail($email),
            'user_id' => $user->id,
            'user_uuid' => $user->uuid,
            'user_role' => $user->role,
            'user_gym_id' => $user->gym_id,
            'user_gym_uuid' => $gymUuid,
            'user_gym_name' => $gymName !== '' ? $gymName : null,
            'user_host_url' => $hostUrl !== '' ? $hostUrl : null,
        ], 'info', $request);

        return response()->json([
            'success' => true,
            'user' => [
                'uuid' => $user->uuid,
                'name' => $user->name,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,
                'role' => $user->role,
                'gym_uuid' => $gymUuid,
                'gym_name' => $gymName !== '' ? $gymName : null,
                'host_url' => $hostUrl !== '' ? $hostUrl : null,
                'is_active' => $user->is_active,
                'two_factor_enabled' => $user->two_factor_enabled,
            ],
        ]);
    }

    /**
     * Validate an auth token — client nodes call admin to verify a user token.
     */
    public function validateAuthToken(Request $request): JsonResponse
    {
        if (config('cluster.node_role') !== 'admin') {
            AuthFlowLogger::log('auth.internal.validate_token.rejected_non_admin', [], 'warning', $request);

            return response()->json(['success' => false, 'message' => 'Only admin validates auth tokens.'], 400);
        }

        $request->validate([
            'token' => 'required|string',
            'client_ip' => 'nullable|ip',
        ]);

        $token = $request->input('token');
        AuthFlowLogger::log('auth.internal.validate_token.start', [
            'token_fingerprint' => AuthFlowLogger::fingerprintToken(is_string($token) ? $token : null),
        ], 'info', $request);

        // Decrypt the token, validate, return user data.
        try {
            $payload = decrypt($token);
        } catch (\Throwable $e) {
            AuthFlowLogger::log('auth.internal.validate_token.decrypt_failed', [
                'error' => mb_substr($e->getMessage(), 0, 220),
                'token_fingerprint' => AuthFlowLogger::fingerprintToken(is_string($token) ? $token : null),
            ], 'warning', $request);

            return response()->json(['success' => false, 'message' => 'Invalid token.'], 401);
        }

        if (! is_array($payload) || ! isset($payload['expires_at'])) {
            AuthFlowLogger::log('auth.internal.validate_token.malformed_payload', [
                'payload_keys' => is_array($payload) ? array_keys($payload) : null,
            ], 'warning', $request);

            return response()->json(['success' => false, 'message' => 'Malformed token.'], 401);
        }

        AuthFlowLogger::log('auth.internal.validate_token.payload_parsed', [
            'payload_trace_id' => $payload['trace_id'] ?? null,
            'payload_proxy_auth' => ! empty($payload['proxy_auth']),
            'payload_admin_magic_login' => ! empty($payload['admin_magic_login']),
            'payload_user_id' => $payload['user_id'] ?? null,
            'payload_user_uuid' => $payload['user_uuid'] ?? null,
            'payload_has_token_id' => isset($payload['token_id']),
            'payload_expires_at' => $payload['expires_at'] ?? null,
        ], 'debug', $request);

        $authStrategy = (string) config('cluster.auth_strategy', 'local');
        $isAdminMagicLoginToken = (bool) ($payload['admin_magic_login'] ?? false);
        if ($authStrategy !== 'legacy_sso' && ! $isAdminMagicLoginToken) {
            AuthFlowLogger::log('auth.internal.validate_token.rejected_auth_strategy', [
                'auth_strategy' => $authStrategy,
                'allow_magic_login' => $isAdminMagicLoginToken,
            ], 'warning', $request);

            return response()->json(['success' => false, 'message' => 'Legacy token validation is disabled.'], 409);
        }

        if (now()->timestamp > $payload['expires_at']) {
            AuthFlowLogger::log('auth.internal.validate_token.expired', [
                'expires_at' => $payload['expires_at'],
                'now' => now()->timestamp,
            ], 'warning', $request);

            return response()->json(['success' => false, 'message' => 'Token expired.'], 401);
        }

        $tokenId = trim((string) ($payload['token_id'] ?? ''));
        if ($tokenId === '') {
            AuthFlowLogger::log('auth.internal.validate_token.missing_token_id', [
                'payload_keys' => array_keys($payload),
            ], 'warning', $request);

            return response()->json(['success' => false, 'message' => 'Malformed token.'], 401);
        }

        $consumeTtl = max(1, (int) $payload['expires_at'] - now()->timestamp);
        $consumedKey = 'cluster_auth_token_admin_consumed:'.hash('sha256', $tokenId);
        if (! Cache::add($consumedKey, true, $consumeTtl)) {
            AuthFlowLogger::log('auth.internal.validate_token.replay_blocked', [
                'token_id_hash' => hash('sha256', $tokenId),
            ], 'warning', $request);

            return response()->json(['success' => false, 'message' => 'Token already used.'], 401);
        }

        $clientIp = $request->input('client_ip');
        $clientIp = is_string($clientIp) ? trim($clientIp) : null;
        $clientIp = ($clientIp !== null && filter_var($clientIp, FILTER_VALIDATE_IP)) ? $clientIp : null;
        $payloadRole = isset($payload['role']) && is_string($payload['role'])
            ? $payload['role']
            : (isset($payload['user_role']) && is_string($payload['user_role']) ? $payload['user_role'] : null);

        if ($clientIp !== null) {
            $activeBlock = LoginIpBlock::activeForIpAndRole($clientIp, $payloadRole);

            if ($activeBlock !== null) {
                AuthFlowLogger::log('auth.internal.validate_token.blocked_ip', [
                    'client_ip' => $clientIp,
                    'payload_role' => $payloadRole,
                    'ip_block_id' => $activeBlock->id,
                    'token_id_hash' => hash('sha256', $tokenId),
                ], 'warning', $request);

                return response()->json([
                    'success' => false,
                    'message' => 'IP blocked by brute-force protection.',
                    'blocked_until' => $activeBlock->blocked_until?->toIso8601String(),
                ], 423);
            }
        }

        // Proxy-auth tokens: credentials were validated by a remote client node.
        // The token embeds the user data directly (no local user record on admin).
        if (! empty($payload['proxy_auth'])) {
            AuthFlowLogger::log('auth.internal.validate_token.proxy_payload', [
                'user_uuid' => $payload['user_uuid'] ?? null,
                'user_email' => AuthFlowLogger::normalizeEmail($payload['user_email'] ?? null),
                'user_role' => $payload['user_role'] ?? null,
                'user_gym_uuid' => $payload['user_gym_uuid'] ?? null,
            ], 'info', $request);

            return response()->json([
                'success' => true,
                'user' => [
                    'uuid' => $payload['user_uuid'] ?? '',
                    'name' => $payload['user_name'] ?? '',
                    'first_name' => $payload['user_first_name'] ?? '',
                    'last_name' => $payload['user_last_name'] ?? '',
                    'email' => $payload['user_email'] ?? '',
                    'role' => $payload['user_role'] ?? 'member',
                    'gym_uuid' => $payload['user_gym_uuid'] ?? null,
                    'is_active' => $payload['user_is_active'] ?? true,
                    'two_factor_enabled' => false,
                ],
            ]);
        }

        // Standard auth token: look up user by ID.
        if (! isset($payload['user_id'])) {
            AuthFlowLogger::log('auth.internal.validate_token.missing_user_id', [
                'payload_keys' => array_keys($payload),
            ], 'warning', $request);

            return response()->json(['success' => false, 'message' => 'Malformed token.'], 401);
        }

        $user = \App\Models\User::find($payload['user_id']);

        if (! $user) {
            AuthFlowLogger::log('auth.internal.validate_token.user_not_found', [
                'payload_user_id' => $payload['user_id'],
            ], 'warning', $request);

            return response()->json(['success' => false, 'message' => 'User not found.'], 401);
        }

        // Include the gym UUID so client nodes can resolve the correct local gym_id.
        $gymUuid = $user->gym ? $user->gym->uuid : null;

        AuthFlowLogger::log('auth.internal.validate_token.success', [
            'user_id' => $user->id,
            'user_uuid' => $user->uuid,
            'user_email' => AuthFlowLogger::normalizeEmail($user->email),
            'user_role' => $user->role,
            'user_gym_id' => $user->gym_id,
            'user_gym_uuid' => $gymUuid,
        ], 'info', $request);

        return response()->json([
            'success' => true,
            'user' => [
                'id' => $user->id,
                'uuid' => $user->uuid,
                'name' => $user->name,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,
                'role' => $user->role,
                'gym_id' => $user->gym_id,
                'gym_uuid' => $gymUuid,
                'is_active' => $user->is_active,
                'two_factor_enabled' => $user->two_factor_enabled,
            ],
        ]);
    }

    /**
     * Get stats from this node (called by admin to collect metrics).
     *
     * Returns a versioned, standardized stats payload.
     */
    public function stats(StripeBillingConfigService $stripeBillingConfig): JsonResponse
    {
        $tenantCount = Gym::count();
        $stripeConfig = $stripeBillingConfig->resolveConfig();

        $stats = [
            'version' => self::STATS_VERSION,
            'tenant_count' => $tenantCount,
            'php_version' => PHP_VERSION,
            'php_sapi' => php_sapi_name(),
            'php_ini' => php_ini_loaded_file() ?: null,
            'disable_functions' => ini_get('disable_functions') ?: null,
            'open_basedir' => ini_get('open_basedir') ?: null,
            'shell_exec_available' => function_exists('shell_exec'),
            'proc_open_available' => function_exists('proc_open'),
            'laravel_version' => app()->version(),
            'app_env' => (string) config('app.env'),
            'node_role' => config('cluster.node_role'),
            'timestamp' => now()->toIso8601String(),
        ];

        $stats = array_merge($stats, $this->stripeStatsFromResolvedConfig($stripeConfig));

        // Load & CPU (Linux).
        // Wrapped in try-catch to handle open_basedir restrictions on /proc/*.
        if (PHP_OS_FAMILY === 'Linux') {
            $loadAvg = @sys_getloadavg() ?: null;
            $stats['load_1m'] = $loadAvg[0] ?? null;

            $cpuCount = 1;
            try {
                $cpuinfo = @file_get_contents('/proc/cpuinfo');
                if ($cpuinfo) {
                    $cpuCount = max(1, substr_count($cpuinfo, 'processor'));
                }
            } catch (\Throwable) {
                // /proc access blocked by open_basedir — use 1 CPU as fallback.
            }
            $stats['cpu_percent'] = $loadAvg ? round(($loadAvg[0] / $cpuCount) * 100, 1) : null;
        } else {
            $stats['load_1m'] = null;
            $stats['cpu_percent'] = null;
        }

        // Memory.
        try {
            $memInfo = @file_get_contents('/proc/meminfo');
            if ($memInfo) {
                preg_match('/MemTotal:\s+(\d+)/', $memInfo, $total);
                preg_match('/MemAvailable:\s+(\d+)/', $memInfo, $available);
                if (isset($total[1], $available[1])) {
                    $totalMb = round((int) $total[1] / 1024);
                    $availableMb = round((int) $available[1] / 1024);
                    $stats['mem_total_mb'] = $totalMb;
                    $stats['mem_used_mb'] = $totalMb - $availableMb;
                }
            }
        } catch (\Throwable) {
            // /proc access blocked by open_basedir.
        }
        $stats['mem_total_mb'] ??= null;
        $stats['mem_used_mb'] ??= null;

        // Disk.
        try {
            $stats['disk_free_gb'] = round(disk_free_space(base_path()) / 1073741824, 2);
        } catch (\Throwable) {
            $stats['disk_free_gb'] = null;
        }
        try {
            $stats['disk_total_gb'] = round(disk_total_space(base_path()) / 1073741824, 2);
        } catch (\Throwable) {
            $stats['disk_total_gb'] = null;
        }

        // Active connections.
        try {
            $result = \Illuminate\Support\Facades\DB::selectOne(
                'SELECT COUNT(*) as cnt FROM information_schema.PROCESSLIST WHERE DB IS NOT NULL'
            );
            $stats['active_connections'] = $result->cnt ?? null;
        } catch (\Throwable) {
            $stats['active_connections'] = null;
        }

        // MySQL version.
        try {
            $result = \Illuminate\Support\Facades\DB::selectOne('SELECT VERSION() as version');
            $stats['mysql_version'] = $result->version ?? null;
        } catch (\Throwable) {
            $stats['mysql_version'] = null;
        }

        // Per-gym breakdown so that recordHeartbeat() also caches gym_stats.
        $gyms = Gym::query()
            ->withCount([
                'users as user_count',
                'users as member_count' => fn ($q) => $q->where('role', 'member'),
                'memberships as active_membership_count' => fn ($q) => $q->where('status', 'active'),
            ])
            ->get(['id', 'uuid', 'name']);

        $stats['gym_stats'] = $gyms->map(fn ($g) => [
            'uuid' => $g->uuid,
            'name' => $g->name,
            'user_count' => $g->user_count,
            'member_count' => $g->member_count,
            'active_membership_count' => $g->active_membership_count,
        ])->keyBy('uuid')->toArray();

        return response()->json([
            'success' => true,
            'stats' => $stats,
        ]);
    }

    /**
     * Get per-gym stats from this node (called by admin to collect tenant metrics).
     *
     * Returns member count, active membership count, staff count, and check-in
     * totals for each gym hosted on this node.
     */
    public function gymStats(Request $request): JsonResponse
    {
        $gymUuids = $request->input('gym_uuids');

        $query = Gym::query()->withCount([
            'users',
            'users as member_count' => fn ($q) => $q->where('role', 'member'),
            'users as staff_count' => fn ($q) => $q->whereIn('role', ['gym_owner', 'gym_trainer']),
            'memberships as active_membership_count' => fn ($q) => $q->where('status', 'active'),
            'checkIns as recent_check_in_count' => fn ($q) => $q->where('created_at', '>=', now()->subDays(30)),
        ]);

        if (is_array($gymUuids) && count($gymUuids) > 0) {
            $query->whereIn('uuid', $gymUuids);
        }

        $gyms = $query->get();

        $gymStats = $gyms->map(fn (Gym $gym) => [
            'uuid' => $gym->uuid,
            'name' => $gym->name,
            'total_users' => $gym->users_count,
            'member_count' => $gym->member_count,
            'staff_count' => $gym->staff_count,
            'active_membership_count' => $gym->active_membership_count,
            'recent_check_in_count' => $gym->recent_check_in_count,
        ])->keyBy('uuid')->toArray();

        return response()->json([
            'success' => true,
            'gym_stats' => $gymStats,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Return gym media bytes for a specific gym UUID.
     *
     * Intended for signed internal calls (admin -> client node) when admin needs
     * to render remote gym logos/banners but files are only available locally
     * on the client node.
     */
    public function gymMedia(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'gym_uuid' => 'required|string',
            'media' => 'required|string|in:logo,logo_light,banner',
        ]);

        $gym = Gym::query()->where('uuid', (string) $validated['gym_uuid'])->first();
        if (! $gym) {
            return response()->json([
                'success' => false,
                'message' => 'Gym not found.',
            ], 404);
        }

        $field = match ($validated['media']) {
            'banner' => 'banner_path',
            'logo_light' => 'logo_light_path',
            default => 'logo_path',
        };
        $path = ltrim((string) ($gym->{$field} ?? ''), '/');
        if ($path === '') {
            return response()->json([
                'success' => false,
                'message' => 'Media path is empty.',
            ], 404);
        }

        $disk = Storage::disk('local');
        if (! $disk->exists($path)) {
            return response()->json([
                'success' => false,
                'message' => 'Media file not found.',
            ], 404);
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $contentType = match ($ext) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        return response()->json([
            'success' => true,
            'content_type' => $contentType,
            'data' => base64_encode($disk->get($path)),
        ]);
    }

    /**
     * Build Stripe status flags for server stats payloads.
     *
     * @param  array{billing_enabled: bool, key: string, secret: string, webhook_secret: string}  $stripeConfig
     * @return array{stripe_billing_enabled: bool, stripe_keys_present: bool, stripe_webhook_present: bool, stripe_keys_pushed: bool, stripe_sync_ok: bool}
     */
    private function stripeStatsFromResolvedConfig(array $stripeConfig): array
    {
        $stripeBillingEnabled = (bool) ($stripeConfig['billing_enabled'] ?? false);
        $stripeKey = trim((string) ($stripeConfig['key'] ?? ''));
        $stripeSecret = trim((string) ($stripeConfig['secret'] ?? ''));
        $stripeWebhookSecret = trim((string) ($stripeConfig['webhook_secret'] ?? ''));

        $stripeKeysPresent = $stripeKey !== '' && $stripeSecret !== '';
        $stripeKeysPushed = $stripeKeysPresent;

        return [
            'stripe_billing_enabled' => (bool) $stripeBillingEnabled,
            'stripe_keys_present' => $stripeKeysPresent,
            'stripe_webhook_present' => $stripeWebhookSecret !== '',
            'stripe_keys_pushed' => $stripeKeysPushed,
            'stripe_sync_ok' => $stripeKeysPushed,
        ];
    }

    /**
     * Return Stripe billing configuration from the admin node.
     */
    public function stripeBillingConfig(StripeBillingConfigService $stripeBillingConfig): JsonResponse
    {
        if (config('cluster.node_role') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Stripe billing config is only served by the admin node.',
            ], 403);
        }

        $resolvedConfig = $stripeBillingConfig->resolveConfig();

        return response()->json([
            'success' => true,
            'stripe' => [
                'billing_enabled' => (bool) ($resolvedConfig['billing_enabled'] ?? false),
                'key' => (string) ($resolvedConfig['key'] ?? ''),
                'secret' => (string) ($resolvedConfig['secret'] ?? ''),
                'webhook_secret' => (string) ($resolvedConfig['webhook_secret'] ?? ''),
            ],
        ]);
    }

    /**
     * Return recurring package add-on configuration from the admin node.
     */
    public function packageAddonConfig(PackageAddonConfigService $packageAddonConfig): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Package add-on config is only served by the admin node.',
            ], 403);
        }

        // Full catalogue rows, so client nodes get labels, eligibility rules and
        // granted features rather than just prices.
        return response()->json([
            'success' => true,
            'package_addons' => $packageAddonConfig->definitions(),
        ]);
    }

    /**
     * How many gyms on this node have each add-on. The admin node asks before
     * it deletes an add-on or changes its key: the rows live here, not there.
     */
    public function packageAddonUsage(): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        $usage = [];

        if (GymPackageAddon::storageReady(false)) {
            $rows = GymPackageAddon::query()
                ->select('key')
                ->selectRaw('count(distinct gym_id) as gyms')
                ->selectRaw("count(distinct case when status = 'active' and quantity > 0 then gym_id end) as active_gyms")
                ->groupBy('key')
                ->get();

            foreach ($rows as $row) {
                $usage[(string) $row->key] = [
                    'gyms' => (int) $row->gyms,
                    'active_gyms' => (int) $row->active_gyms,
                ];
            }
        }

        return response()->json([
            'success' => true,
            'usage' => $usage,
        ]);
    }

    public function twilioConfig(TwilioConfigService $twilioConfig): JsonResponse
    {
        if (config('cluster.node_role') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Twilio config is only served by the admin node.',
            ], 403);
        }

        $resolvedConfig = $twilioConfig->resolveConfig();

        return response()->json([
            'success' => true,
            'twilio' => [
                'account_sid' => (string) ($resolvedConfig['account_sid'] ?? ''),
                'auth_token' => (string) ($resolvedConfig['auth_token'] ?? ''),
                'webhook_base_url' => (string) ($resolvedConfig['webhook_base_url'] ?? ''),
            ],
            // Client nodes send through this Twilio account, so they follow
            // the admin's SMS switches too (Danger Zone, Member Messages,
            // opt-out words, Unicode). They are only ever saved here.
            'sms_settings' => app(\App\Services\SmsNotificationSettingsService::class)->platformSnapshot(),
        ]);
    }

    /**
     * SMS rates, top-up products and number prices. They are only edited on
     * this node, and gyms on client nodes buy and send from their own node,
     * so each client node keeps a copy.
     */
    public function smsCatalogueConfig(SmsCatalogueService $smsCatalogue): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'SMS catalogue is only served by the admin node.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'sms_catalogue' => $smsCatalogue->snapshot(),
        ]);
    }

    /**
     * Persist gym billing state from a client node onto the admin node.
     */
    public function syncGymBillingState(Request $request): JsonResponse
    {
        if (config('cluster.node_role') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Billing sync is only accepted by the admin node.',
            ], 403);
        }

        $validated = $request->validate([
            'gym_uuid' => 'required|string',
            'stripe_customer_id' => 'nullable|string|max:255',
            'stripe_subscription_id' => 'nullable|string|max:255',
            'gym_package_id' => 'nullable|integer|min:1',
            'subscription_status' => 'nullable|string|max:50',
            'subscription_ends_at' => 'nullable|date',
            'billing_currency' => 'nullable|string|size:3',
            'billing_period' => 'nullable|in:monthly,yearly',
        ]);

        $gym = Gym::query()->where('uuid', (string) $validated['gym_uuid'])->first();
        if (! $gym) {
            return response()->json([
                'success' => false,
                'message' => 'Gym not found for billing sync.',
            ], 404);
        }

        // Only the node that hosts the gym may rewrite its Stripe and package
        // state. Any other node (or a stale copy left behind by a move) would
        // otherwise overwrite billing for a gym it does not run.
        $callerNode = app()->has('cluster_caller') ? app('cluster_caller') : null;
        if (! $callerNode instanceof ServerNode || (int) $gym->server_node_id !== (int) $callerNode->id) {
            return response()->json([
                'success' => false,
                'message' => 'Billing sync refused: this gym is not hosted on the calling node.',
            ], 403);
        }

        $updates = [
            'stripe_customer_id' => $validated['stripe_customer_id'] ?? null,
            'stripe_subscription_id' => $validated['stripe_subscription_id'] ?? null,
            'gym_package_id' => $validated['gym_package_id'] ?? null,
            'subscription_status' => $validated['subscription_status'] ?? null,
            'subscription_ends_at' => $validated['subscription_ends_at'] ?? null,
        ];
        // Older client nodes don't send the currency; leave it alone then.
        if (array_key_exists('billing_currency', $validated) && $validated['billing_currency'] !== null) {
            $updates['billing_currency'] = strtoupper((string) $validated['billing_currency']);
        }
        // Monthly or yearly is chosen on the hosting node; MRR here reads it
        // from this copy. Older nodes, and gyms that never chose, send none.
        if (($validated['billing_period'] ?? null) !== null) {
            $settings = is_array($gym->settings) ? $gym->settings : [];
            data_set($settings, 'billing.billing_period', $validated['billing_period']);
            $updates['settings'] = $settings;
        }

        $gym->update($updates);

        return response()->json(['success' => true]);
    }

    /**
     * Persist gym directory data from a client node onto the admin node.
     */
    public function syncGymDirectoryState(Request $request): JsonResponse
    {
        if (config('cluster.node_role') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Gym directory sync is only accepted by the admin node.',
            ], 403);
        }

        $validated = $request->validate([
            'gym_uuid' => 'required|string',
            'name' => 'required|string|max:255',
            'slug' => 'nullable|string|max:255',
            'subdomain' => 'nullable|string|max:63',
            'cloudflare_hostname_id' => 'nullable|string|max:255',
            'custom_domain' => 'nullable|string|max:253',
            'custom_domain_hostname_id' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'website' => 'nullable|string|max:255',
            'address_line_1' => 'nullable|string|max:255',
            'address_line_2' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'county' => 'nullable|string|max:100',
            'postcode' => 'nullable|string|max:20',
            'country' => 'nullable|string|max:2',
            'timezone' => 'nullable|string|max:64',
            'currency' => 'nullable|string|max:3',
            'locale' => 'nullable|string|max:10',
            'subscription_status' => 'nullable|string|max:50',
            'trial_ends_at' => 'nullable|date',
            'subscription_ends_at' => 'nullable|date',
            'is_active' => 'nullable|boolean',
            'tenant_database' => 'nullable|string|max:64',
            'settings' => 'nullable|array',
            'settings.integrations' => 'nullable|array',
        ]);

        $hasSubdomainColumn = Schema::hasColumn('gyms', 'subdomain');
        $hasCloudflareHostnameIdColumn = Schema::hasColumn('gyms', 'cloudflare_hostname_id');
        $hasCustomDomainColumn = Schema::hasColumn('gyms', 'custom_domain');
        $hasCustomDomainHostnameIdColumn = Schema::hasColumn('gyms', 'custom_domain_hostname_id');

        /** @var ServerNode|null $callerNode */
        $callerNode = app()->has('cluster_caller') ? app('cluster_caller') : null;
        if (! $callerNode instanceof ServerNode) {
            return response()->json([
                'success' => false,
                'message' => 'Gym directory sync is blocked: caller node could not be resolved from the registry.',
            ], 422);
        }

        $gym = Gym::query()->withTrashed()->where('uuid', (string) $validated['gym_uuid'])->first();

        if (! $gym) {
            $attrs = [
                'uuid' => (string) $validated['gym_uuid'],
                'name' => (string) $validated['name'],
                'slug' => $validated['slug'] ?? null,
                'email' => $validated['email'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'website' => $validated['website'] ?? null,
                'address_line_1' => $validated['address_line_1'] ?? null,
                'address_line_2' => $validated['address_line_2'] ?? null,
                'city' => $validated['city'] ?? null,
                'county' => $validated['county'] ?? null,
                'postcode' => $validated['postcode'] ?? null,
                'country' => $validated['country'] ?? 'GB',
                'timezone' => $validated['timezone'] ?? config('app.timezone', 'Europe/London'),
                'currency' => $validated['currency'] ?? 'GBP',
                'locale' => $validated['locale'] ?? 'en',
                'subscription_status' => $validated['subscription_status'] ?? 'trial',
                'trial_ends_at' => $validated['trial_ends_at'] ?? null,
                'subscription_ends_at' => $validated['subscription_ends_at'] ?? null,
                'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
                'tenant_database' => $validated['tenant_database'] ?? null,
                'server_node_id' => (int) $callerNode->id,
            ];

            if ($hasSubdomainColumn) {
                $attrs['subdomain'] = $validated['subdomain'] ?? null;
            }

            if ($hasCloudflareHostnameIdColumn) {
                $attrs['cloudflare_hostname_id'] = $validated['cloudflare_hostname_id'] ?? null;
            }

            if ($hasCustomDomainColumn) {
                $attrs['custom_domain'] = $validated['custom_domain'] ?? null;
            }

            if ($hasCustomDomainHostnameIdColumn) {
                $attrs['custom_domain_hostname_id'] = $validated['custom_domain_hostname_id'] ?? null;
            }

            $gym = Gym::query()->create($attrs);
        } else {
            // Which node hosts a gym the admin already knows is decided on the
            // admin (provisioning and the move's cutover), not by whoever sends
            // a directory sync. A move target writes the gym row mid-import,
            // before the import is checked; an old node can still hold a stale
            // copy after a move; and a client node must not claim someone else's
            // gym. In all of these the admin keeps its record as it is. The reply
            // is still a success so the sender does not queue retries of it.
            if ((int) $gym->server_node_id !== (int) $callerNode->id) {
                Log::warning('Gym directory sync ignored: the gym is not hosted on the calling node.', [
                    'gym_uuid' => $gym->uuid,
                    'caller_node_id' => $callerNode->id,
                    'server_node_id' => $gym->server_node_id,
                    'pending_server_node_id' => $gym->pending_server_node_id,
                ]);
                $this->recordIgnoredGymDirectorySync($gym, $callerNode);

                return response()->json([
                    'success' => true,
                    'applied' => false,
                    'gym_id' => $gym->id,
                    'message' => 'Gym is not hosted on the calling node; directory update ignored.',
                ]);
            }

            if ($gym->trashed()) {
                $gym->restore();
            }

            // Temporarily disable model events to avoid sync recursion (admin -> admin).
            Gym::withoutEvents(function () use (
                $gym,
                $validated,
                $callerNode,
                $hasSubdomainColumn,
                $hasCloudflareHostnameIdColumn,
                $hasCustomDomainColumn,
                $hasCustomDomainHostnameIdColumn
            ): void {
                $gym->fill([
                    'name' => (string) $validated['name'],
                    'email' => $validated['email'] ?? null,
                    'phone' => $validated['phone'] ?? null,
                    'address_line_1' => $validated['address_line_1'] ?? null,
                    'address_line_2' => $validated['address_line_2'] ?? null,
                    'city' => $validated['city'] ?? null,
                    'county' => $validated['county'] ?? null,
                    'postcode' => $validated['postcode'] ?? null,
                    'country' => $validated['country'] ?? $gym->country,
                    'timezone' => $validated['timezone'] ?? $gym->timezone,
                    'currency' => $validated['currency'] ?? $gym->currency,
                    'locale' => $validated['locale'] ?? $gym->locale,
                    'subscription_status' => $validated['subscription_status'] ?? $gym->subscription_status,
                    'trial_ends_at' => $validated['trial_ends_at'] ?? $gym->trial_ends_at,
                    'subscription_ends_at' => $validated['subscription_ends_at'] ?? $gym->subscription_ends_at,
                    'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $gym->is_active,
                    'tenant_database' => $validated['tenant_database'] ?? $gym->tenant_database,
                    'server_node_id' => (int) $callerNode->id,
                ]);

                // The owner edits the website on the node, and the admin pushes
                // its own copy back with every gym edit, so the copy here has
                // to follow. A node that predates this sends no key: keep ours.
                if (array_key_exists('website', $validated)) {
                    $gym->website = $validated['website'];
                }

                if ($hasSubdomainColumn && array_key_exists('subdomain', $validated)) {
                    $gym->subdomain = $validated['subdomain'];
                }

                if ($hasCloudflareHostnameIdColumn && array_key_exists('cloudflare_hostname_id', $validated)) {
                    $gym->cloudflare_hostname_id = $validated['cloudflare_hostname_id'];
                }

                if ($hasCustomDomainColumn && array_key_exists('custom_domain', $validated)) {
                    $gym->custom_domain = $validated['custom_domain'];
                }

                if ($hasCustomDomainHostnameIdColumn && array_key_exists('custom_domain_hostname_id', $validated)) {
                    $gym->custom_domain_hostname_id = $validated['custom_domain_hostname_id'];
                }

                // Only update slug when present and not used by another gym.
                if (array_key_exists('slug', $validated) && is_string($validated['slug']) && $validated['slug'] !== '') {
                    $slugTaken = Gym::withTrashed()
                        ->where('slug', $validated['slug'])
                        ->where('id', '!=', $gym->id)
                        ->exists();

                    if (! $slugTaken) {
                        $gym->slug = $validated['slug'];
                    }
                }

                $gym->save();
            });
        }

        return response()->json([
            'success' => true,
            'gym_id' => $gym->id,
        ]);
    }

    /**
     * List public, active subscription packages from the admin node.
     */
    public function listPublicGymPackages(): JsonResponse
    {
        if (config('cluster.node_role') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Package catalog is only served by the admin node.',
            ], 403);
        }

        $packages = GymPackage::query()
            ->active()
            ->where('is_public', true)
            ->orderBy('display_order')
            ->orderBy('name')
            ->get()
            ->map(fn (GymPackage $package) => $this->serializeGymPackage($package))
            ->values();

        return response()->json([
            'success' => true,
            'packages' => $packages,
        ]);
    }

    /**
     * Return one public, active package from the admin node.
     */
    public function showPublicGymPackage(int $packageId): JsonResponse
    {
        if (config('cluster.node_role') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Package catalog is only served by the admin node.',
            ], 403);
        }

        $package = GymPackage::query()
            ->active()
            ->where('is_public', true)
            ->find($packageId);

        if (! $package) {
            return response()->json([
                'success' => false,
                'message' => 'Package not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'package' => $this->serializeGymPackage($package),
        ]);
    }

    /**
     * Return one package (including non-public) from the admin node.
     */
    public function showGymPackage(int $packageId): JsonResponse
    {
        if (config('cluster.node_role') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Package catalog is only served by the admin node.',
            ], 403);
        }

        $package = GymPackage::query()->find($packageId);
        if (! $package) {
            return response()->json([
                'success' => false,
                'message' => 'Package not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'package' => $this->serializeGymPackage($package),
        ]);
    }

    /**
     * List active hardware shop products from the admin node.
     */
    public function hardwareCatalog(HardwareCatalogService $catalogService): JsonResponse
    {
        if (config('cluster.node_role') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Hardware catalog is only served by the admin node.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'catalog' => $this->serializeHardwareCatalog($catalogService->localCatalog()),
        ]);
    }

    /**
     * Store a hardware order on the admin node for a client-hosted gym.
     */
    public function storeHardwareOrder(Request $request, HardwareOrderService $orderService): JsonResponse
    {
        if (config('cluster.node_role') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Hardware orders are only stored by the admin node.',
            ], 403);
        }

        $validated = $request->validate([
            'gym' => ['required', 'array'],
            'gym.uuid' => ['required', 'string', 'max:64'],
            'gym.name' => ['required', 'string', 'max:255'],
            'gym.email' => ['nullable', 'string', 'max:255'],
            'gym.subdomain' => ['nullable', 'string', 'max:255'],
            'owner' => ['required', 'array'],
            'owner.uuid' => ['required', 'string', 'max:64'],
            'owner.name' => ['required', 'string', 'max:255'],
            'owner.email' => ['required', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'customer_note' => ['nullable', 'string', 'max:1000'],
            'source_node_id' => ['nullable', 'string', 'max:255'],
        ]);

        $gym = $this->hardwareOrderGymHostedByCaller((string) $validated['gym']['uuid']);
        if (! $gym) {
            // The gym owner sees this message on the order form.
            return response()->json([
                'success' => false,
                'message' => 'Your order was not placed. Please contact support.',
            ], 403);
        }

        $order = $orderService->createLocalOrder(
            $this->resolveHardwareOrderGymContext((array) $validated['gym']),
            $this->resolveHardwareOrderOwnerContext((array) $validated['owner'], $gym),
            (array) $validated['items'],
            $validated['customer_note'] ?? null,
            $validated['source_node_id'] ?? null
        );

        return response()->json([
            'success' => true,
            'order' => $this->serializeShopOrder($order),
        ]);
    }

    /**
     * A Stripe Checkout link for a hardware order, for a gym hosted on the
     * calling node. The success and cancel URLs point back at that node,
     * where the owner is signed in.
     */
    public function createHardwareOrderCheckout(Request $request, string $orderUuid, HardwareCheckoutService $checkout): JsonResponse
    {
        if (config('cluster.node_role') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Hardware payments are only taken by the admin node.',
            ], 403);
        }

        // The success URL carries Stripe's {CHECKOUT_SESSION_ID} placeholder,
        // which Laravel's url rule rejects, so check the URL with it filled in.
        $returnUrl = function (string $attribute, mixed $value, \Closure $fail): void {
            $probe = str_replace('{CHECKOUT_SESSION_ID}', 'cs_probe', (string) $value);
            if (! Validator::make(['url' => $probe], ['url' => ['url']])->passes()) {
                $fail('The '.str_replace('_', ' ', $attribute).' field must be a valid URL.');
            }
        };

        $validated = $request->validate([
            'gym_uuid' => ['required', 'string', 'max:64'],
            'success_url' => ['required', 'string', 'max:2000', $returnUrl],
            'cancel_url' => ['required', 'string', 'max:2000', $returnUrl],
        ]);

        $order = $this->hardwareOrderForCaller((string) $validated['gym_uuid'], $orderUuid);
        if (! $order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found.',
            ], 404);
        }

        try {
            $url = $checkout->createCheckoutSession($order, (string) $validated['success_url'], (string) $validated['cancel_url']);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'checkout_url' => $url,
            'order' => $this->serializeShopOrder($order->fresh(['items'])),
        ]);
    }

    /**
     * The owner came back from Stripe to the calling node: check the session
     * with Stripe here and record the payment on the order.
     */
    public function confirmHardwareOrderPayment(Request $request, string $orderUuid, HardwareCheckoutService $checkout): JsonResponse
    {
        if (config('cluster.node_role') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Hardware payments are only confirmed by the admin node.',
            ], 403);
        }

        $validated = $request->validate([
            'gym_uuid' => ['required', 'string', 'max:64'],
            'session_id' => ['required', 'string', 'max:255'],
        ]);

        $order = $this->hardwareOrderForCaller((string) $validated['gym_uuid'], $orderUuid);
        if (! $order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found.',
            ], 404);
        }

        try {
            $order = $checkout->confirmPayment($order, (string) $validated['session_id']);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'order' => $this->serializeShopOrder($order),
        ]);
    }

    private function hardwareOrderForCaller(string $gymUuid, string $orderUuid): ?ShopOrder
    {
        $gym = $this->hardwareOrderGymHostedByCaller($gymUuid);
        if (! $gym) {
            return null;
        }

        return ShopOrder::query()
            ->with('items')
            ->where('gym_uuid', $gym->uuid)
            ->where('uuid', $orderUuid)
            ->first();
    }

    /**
     * List hardware orders for one gym from the admin node.
     */
    public function hardwareOrderHistory(Request $request): JsonResponse
    {
        if (config('cluster.node_role') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Hardware order history is only served by the admin node.',
            ], 403);
        }

        $validated = $request->validate([
            'gym_uuid' => ['required', 'string', 'max:64'],
        ]);

        if (! $this->hardwareOrderGymHostedByCaller((string) $validated['gym_uuid'])) {
            return response()->json([
                'success' => false,
                'message' => 'Hardware order history refused: this gym is not hosted on the calling node.',
            ], 403);
        }

        $orders = ShopOrder::query()
            ->with('items')
            ->where('gym_uuid', (string) $validated['gym_uuid'])
            ->latest()
            ->limit(20)
            ->get()
            ->map(fn (ShopOrder $order): array => $this->serializeShopOrder($order))
            ->values();

        return response()->json([
            'success' => true,
            'orders' => $orders,
        ]);
    }

    /**
     * @param  array{categories: mixed, uncategorized: mixed, productCount: int}  $catalog
     * @return array{categories: array<int, array<string, mixed>>, uncategorized: array<int, array<string, mixed>>}
     */
    private function serializeHardwareCatalog(array $catalog): array
    {
        return [
            'categories' => collect($catalog['categories'] ?? [])
                ->map(fn (ShopCategory $category): array => $this->serializeShopCategory($category))
                ->values()
                ->all(),
            'uncategorized' => collect($catalog['uncategorized'] ?? [])
                ->map(fn (ShopProduct $product): array => $this->serializeShopProduct($product))
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeShopCategory(ShopCategory $category): array
    {
        return [
            'id' => (int) $category->id,
            'name' => (string) $category->name,
            'description' => $category->description,
            'color' => $category->color,
            'display_order' => (int) ($category->display_order ?? 0),
            'products' => $category->activeProducts
                ->map(fn (ShopProduct $product): array => $this->serializeShopProduct($product))
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeShopProduct(ShopProduct $product): array
    {
        $imagePath = trim((string) ($product->image_path ?? ''));

        return [
            'id' => (int) $product->id,
            'name' => (string) $product->name,
            'description' => $product->description,
            'description_html' => $product->description_html,
            'short_description' => $product->short_description,
            'price' => (float) $product->price,
            'currency' => (string) ($product->currency ?? 'GBP'),
            'sku' => $product->sku,
            'image_url' => $imagePath !== '' ? asset(Storage::url($imagePath)) : null,
            'is_featured' => (bool) ($product->is_featured ?? false),
            'display_order' => (int) ($product->display_order ?? 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{id: int|null, uuid: string|null, name: string, email: string|null, subdomain: string|null}
     */
    private function resolveHardwareOrderGymContext(array $payload): array
    {
        $gym = Gym::query()->where('uuid', (string) ($payload['uuid'] ?? ''))->first();

        return [
            'id' => $gym?->id,
            'uuid' => $gym?->uuid ?? (string) ($payload['uuid'] ?? ''),
            'name' => $gym?->name ?? (string) ($payload['name'] ?? 'Unknown gym'),
            'email' => $gym?->email ?? ($payload['email'] ?? null),
            'subdomain' => $gym?->subdomain ?? ($payload['subdomain'] ?? null),
        ];
    }

    /**
     * A node may only read or place hardware orders for a gym it hosts: the
     * orders carry the owner's name and email, and a placed order shows in the
     * admin queue under that gym's name. A gym the admin has no record of
     * cannot be shown to be the caller's, so it is refused as well.
     */
    private function hardwareOrderGymHostedByCaller(string $gymUuid): ?Gym
    {
        $callerNode = app()->has('cluster_caller') ? app('cluster_caller') : null;
        $gym = Gym::query()->where('uuid', $gymUuid)->first();

        if (
            $gym
            && $callerNode instanceof ServerNode
            && $gym->server_node_id !== null
            && (int) $gym->server_node_id === (int) $callerNode->id
        ) {
            return $gym;
        }

        Log::warning('Hardware order request refused: the gym is not hosted on the calling node.', [
            'gym_uuid' => $gymUuid,
            'caller_node_id' => $callerNode instanceof ServerNode ? $callerNode->id : null,
            'server_node_id' => $gym?->server_node_id,
        ]);

        return null;
    }

    /**
     * The admin's own record of the owner is used only when that account
     * belongs to the gym, so naming another gym's user or a platform account
     * does not return their name and email.
     *
     * @param  array<string, mixed>  $payload
     * @return array{id: int|null, uuid: string|null, name: string, email: string}
     */
    private function resolveHardwareOrderOwnerContext(array $payload, Gym $gym): array
    {
        $owner = User::query()
            ->where('uuid', (string) ($payload['uuid'] ?? ''))
            ->where('gym_id', $gym->id)
            ->first();

        return [
            'id' => $owner?->id,
            'uuid' => $owner?->uuid ?? (string) ($payload['uuid'] ?? ''),
            'name' => $owner?->name ?? (string) ($payload['name'] ?? 'Unknown owner'),
            'email' => $owner?->email ?? (string) ($payload['email'] ?? ''),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeShopOrder(ShopOrder $order): array
    {
        return [
            'id' => (int) $order->id,
            'uuid' => (string) $order->uuid,
            'order_number' => (string) $order->order_number,
            'gym_id' => $order->gym_id ? (int) $order->gym_id : null,
            'gym_uuid' => $order->gym_uuid,
            'gym_name' => (string) $order->gym_name,
            'owner_user_id' => $order->owner_user_id ? (int) $order->owner_user_id : null,
            'owner_uuid' => $order->owner_uuid,
            'owner_name' => (string) $order->owner_name,
            'owner_email' => (string) $order->owner_email,
            'status' => (string) $order->status,
            'payment_status' => (string) ($order->payment_status ?: ShopOrder::PAYMENT_UNPAID),
            'currency' => (string) ($order->currency ?? 'GBP'),
            'subtotal' => (float) $order->subtotal,
            'total' => (float) $order->total,
            'customer_note' => $order->customer_note,
            'admin_note' => $order->admin_note,
            'shipping_address' => is_array($order->shipping_address) ? $order->shipping_address : null,
            'paid_at' => $order->paid_at?->toIso8601String(),
            'created_at' => $order->created_at?->toIso8601String(),
            'completed_at' => $order->completed_at?->toIso8601String(),
            'cancelled_at' => $order->cancelled_at?->toIso8601String(),
            'items' => $order->items
                ->map(fn (ShopOrderItem $item): array => $this->serializeShopOrderItem($item))
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeShopOrderItem(ShopOrderItem $item): array
    {
        return [
            'id' => $item->id ? (int) $item->id : null,
            'shop_product_id' => $item->shop_product_id ? (int) $item->shop_product_id : null,
            'product_uuid' => $item->product_uuid,
            'product_name' => (string) $item->product_name,
            'sku' => $item->sku,
            'currency' => (string) ($item->currency ?? 'GBP'),
            'unit_price' => (float) $item->unit_price,
            'quantity' => (int) $item->quantity,
            'line_total' => (float) $item->line_total,
            'product_snapshot' => is_array($item->product_snapshot) ? $item->product_snapshot : [],
        ];
    }

    private function serializeGymPackage(GymPackage $package): array
    {
        return [
            'id' => (int) $package->id,
            'code' => (string) $package->code,
            'name' => (string) $package->name,
            'description' => (string) ($package->description ?? ''),
            'display_order' => (int) ($package->display_order ?? 0),
            'is_active' => (bool) $package->is_active,
            'is_public' => (bool) $package->is_public,
            'currency' => (string) ($package->currency ?? PlatformCurrency::DEFAULT),
            'price' => (float) $package->price,
            'billing_period' => (string) ($package->billing_period ?? 'monthly'),
            'stripe_price_id' => (string) ($package->stripe_price_id ?? ''),
            'annual_price' => $package->annual_price !== null ? (float) $package->annual_price : null,
            'annual_stripe_price_id' => (string) ($package->annual_stripe_price_id ?? ''),
            'prices' => $package->additionalPrices(),
            'legacy_stripe_price_ids' => (array) $package->legacy_stripe_price_ids,
            'features' => is_array($package->features) ? $package->features : [],
            'limits' => is_array($package->limits) ? $package->limits : [],
        ];
    }

    /**
     * Export tenant data (called by admin during migration).
     */
    public function exportTenant(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'tenant_database' => 'required|string|max:64',
            ]);

            $tenantDb = $request->input('tenant_database');

            $dump = $this->dumpTenantDatabase((string) $tenantDb);
            if (! $dump['success']) {
                return response()->json([
                    'success' => false,
                    'message' => $dump['message'] ?? 'mysqldump failed.',
                    'debug' => $dump['debug'] ?? null,
                ], 500);
            }

            return response()->json(['success' => true, 'dump_data' => $dump['dump_data']]);
        } catch (\Throwable $e) {
            // Internal API is HMAC-protected; return the concrete error to aid ops.
            return response()->json([
                'success' => false,
                'message' => 'Export tenant failed: '.mb_substr($e->getMessage(), 0, 500),
            ], 500);
        }
    }

    /**
     * Import tenant data (called by admin during migration).
     */
    public function importTenant(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'tenant_database' => 'required|string|max:64',
                'dump_data' => 'required|string',
            ]);

            $tenantDb = $request->input('tenant_database');
            $dumpData = $request->input('dump_data');

            $import = $this->importTenantDatabaseDump((string) $tenantDb, (string) $dumpData);
            if (! $import['success']) {
                return response()->json([
                    'success' => false,
                    'message' => $import['message'] ?? 'Import failed.',
                    'debug' => $import['debug'] ?? null,
                ], 500);
            }

            return response()->json(['success' => true]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Import tenant failed: '.mb_substr($e->getMessage(), 0, 500),
            ], 500);
        }
    }

    /**
     * Run mysqldump for a tenant database and return a clean SQL string.
     *
     * @return array{success: bool, dump_data?: string, message?: string, debug?: array}
     */
    private function dumpTenantDatabase(string $tenantDb): array
    {
        $host = config('database.connections.mysql.host');
        $port = config('database.connections.mysql.port');
        $user = config('database.connections.mysql.username');
        $pass = config('database.connections.mysql.password');

        if (! function_exists('shell_exec')) {
            return [
                'success' => false,
                'message' => 'shell_exec is disabled on this node. Enable it in php.ini (disable_functions) to use tenant export/migration.',
            ];
        }

        $cmd = sprintf(
            'mysqldump -h%s -P%s -u%s -p%s %s --single-transaction --quick --no-tablespaces 2>&1',
            escapeshellarg($host),
            escapeshellarg($port),
            escapeshellarg($user),
            escapeshellarg($pass),
            escapeshellarg($tenantDb)
        );

        $output = \shell_exec($cmd);
        if ($output === null) {
            return ['success' => false, 'message' => 'mysqldump produced no output (null).'];
        }

        $cleanOutput = $this->stripMysqlCliWarnings($output);
        if (trim($cleanOutput) === '') {
            return ['success' => false, 'message' => 'mysqldump produced empty output.'];
        }

        if (preg_match_all('/^mysqldump:\s+.*$/m', $cleanOutput, $matches) && ! empty($matches[0])) {
            $errors = array_values(array_unique($matches[0]));
            $errorSnippet = implode(' | ', array_slice($errors, 0, 3));

            $operatorHint = $this->buildMysqlOperatorHintFromCliText(implode("\n", $errors), (string) $tenantDb);

            $message = 'mysqldump failed: '.mb_substr($errorSnippet, 0, 500);
            if ($operatorHint !== null) {
                $message .= ' | '.$operatorHint;
            }

            return [
                'success' => false,
                'message' => $message,
                'debug' => [
                    'mysqldump_errors' => array_slice($errors, 0, 10),
                    'operator_hint' => $operatorHint,
                ],
            ];
        }

        return ['success' => true, 'dump_data' => $cleanOutput];
    }

    /**
     * Import a SQL dump into a tenant database (creating it first if needed).
     *
     * @return array{success: bool, message?: string, debug?: array}
     */
    private function importTenantDatabaseDump(string $tenantDb, string $dumpData): array
    {
        // Create the database if it doesn't exist.
        try {
            DB::statement(
                "CREATE DATABASE IF NOT EXISTS `{$tenantDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            );
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Failed to create database: '.$e->getMessage()];
        }

        $host = config('database.connections.mysql.host');
        $port = config('database.connections.mysql.port');
        $user = config('database.connections.mysql.username');
        $pass = config('database.connections.mysql.password');

        if (! function_exists('shell_exec')) {
            return [
                'success' => false,
                'message' => 'shell_exec is disabled on this node. Enable it in php.ini (disable_functions) to use tenant import/migration.',
            ];
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'tenant_import_');
        file_put_contents($tmpFile, $dumpData);

        $cmd = sprintf(
            'mysql -h%s -P%s -u%s -p%s %s < %s 2>&1',
            escapeshellarg($host),
            escapeshellarg($port),
            escapeshellarg($user),
            escapeshellarg($pass),
            escapeshellarg($tenantDb),
            escapeshellarg($tmpFile)
        );

        $output = \shell_exec($cmd);
        @unlink($tmpFile);

        $cleanOutput = $output !== null ? $this->stripMysqlCliWarnings($output) : '';
        if ($output !== null && trim($cleanOutput) !== '') {
            $operatorHint = $this->buildMysqlOperatorHintFromCliText($cleanOutput, (string) $tenantDb);
            $message = 'Import failed: '.mb_substr($cleanOutput, 0, 500);
            if ($operatorHint !== null) {
                $message .= ' | '.$operatorHint;
            }

            return [
                'success' => false,
                'message' => $message,
                'debug' => $operatorHint !== null ? ['operator_hint' => $operatorHint] : null,
            ];
        }

        return ['success' => true];
    }

    /**
     * Remap gym_id and user-ID references inside a tenant schema after cross-node import.
     *
     * @param  array<int,int>  $userIdMap  old_user_id => new_user_id
     * @return array{success: bool, message?: string}
     */
    private function remapTenantDatabaseIds(string $tenantDb, int $sourceGymId, int $targetGymId, array $userIdMap): array
    {
        try {
            // 1) Remap gym_id everywhere in the tenant schema.
            $gymTables = DB::select(
                "SELECT table_name FROM information_schema.columns WHERE table_schema = ? AND column_name = 'gym_id'",
                [$tenantDb]
            );

            foreach ($gymTables as $row) {
                $table = (string) ($row->table_name ?? '');
                if ($table === '') {
                    continue;
                }

                $sql = "UPDATE `{$tenantDb}`.`{$table}` SET `gym_id` = ? WHERE `gym_id` = ?";
                DB::statement($sql, [$targetGymId, $sourceGymId]);
            }

            if ($userIdMap === []) {
                return ['success' => true];
            }

            // 2) Build a mapping table in the tenant schema for efficient JOIN updates.
            $mapTable = '_tmp_user_id_map_'.Str::random(8);

            DB::statement("DROP TABLE IF EXISTS `{$tenantDb}`.`{$mapTable}`");
            DB::statement(
                "CREATE TABLE `{$tenantDb}`.`{$mapTable}` (old_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, new_id BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB"
            );

            // Insert mapping rows in chunks to avoid overly large queries.
            $pairs = [];
            foreach ($userIdMap as $old => $new) {
                if (! is_int($old) || ! is_int($new)) {
                    continue;
                }
                $pairs[] = [$old, $new];
            }

            foreach (array_chunk($pairs, 500) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '(?, ?)'));
                $params = [];
                foreach ($chunk as [$old, $new]) {
                    $params[] = $old;
                    $params[] = $new;
                }
                DB::statement(
                    "INSERT INTO `{$tenantDb}`.`{$mapTable}` (old_id, new_id) VALUES {$placeholders}",
                    $params
                );
            }

            // 3) Find all user-id-like columns in the tenant schema and remap them via JOIN.
            $userColumns = DB::select(
                "SELECT table_name, column_name, data_type
                 FROM information_schema.columns
                 WHERE table_schema = ?
                   AND data_type IN ('int', 'bigint')
                   AND (
                        column_name = 'user_id'
                     OR column_name LIKE '%\\_user_id' ESCAPE '\\\\'
                     OR column_name LIKE '%\\_by' ESCAPE '\\\\'
                     OR column_name IN ('trainer_id', 'staff_id', 'substitute_trainer_id', 'related_member_id')
                   )",
                [$tenantDb]
            );

            foreach ($userColumns as $row) {
                $table = (string) ($row->table_name ?? '');
                $column = (string) ($row->column_name ?? '');
                if ($table === '' || $column === '') {
                    continue;
                }

                $sql = "UPDATE `{$tenantDb}`.`{$table}` t JOIN `{$tenantDb}`.`{$mapTable}` m ON t.`{$column}` = m.old_id SET t.`{$column}` = m.new_id";
                DB::statement($sql);
            }

            DB::statement("DROP TABLE IF EXISTS `{$tenantDb}`.`{$mapTable}`");

            return ['success' => true];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Build an operator hint for common MySQL CLI failures.
     *
     * This is meant to turn opaque mysqldump/mysql errors into a concrete next step.
     */
    private function buildMysqlOperatorHintFromCliText(string $text, string $tenantDb): ?string
    {
        // MySQL 1044: Access denied to database (missing DB-level grants).
        if (preg_match("/Access denied for user '([^']+)'@'([^']+)' to database '([^']+)'/i", $text, $m)) {
            $user = $m[1];
            $host = $m[2];
            $db = $m[3] ?: $tenantDb;

            $safeDb = str_replace('`', '``', $db);

            return "Grant DB privileges on this node, e.g.: GRANT SELECT, SHOW VIEW, TRIGGER, LOCK TABLES ON `{$safeDb}`.* TO '{$user}'@'{$host}';";
        }

        // MySQL 8: tablespaces dumping may require PROCESS privilege.
        if (stripos($text, 'PROCESS privilege') !== false || stripos($text, 'tablespaces') !== false) {
            return 'MySQL 8 tablespaces may require PROCESS privilege; either grant PROCESS to the DB user or ensure mysqldump runs with --no-tablespaces (deploy latest code).';
        }

        return null;
    }

    /**
     * Strip MySQL CLI warning lines from stdout/stderr merged output.
     *
     * We use `2>&1` so we can surface real errors. Unfortunately, mysqldump/mysql
     * also emit benign warnings (like the password-on-CLI warning) that would
     * otherwise be misclassified as failures.
     */
    private function stripMysqlCliWarnings(string $output): string
    {
        $lines = preg_split("/\r\n|\n|\r/", $output) ?: [];
        $kept = [];

        foreach ($lines as $line) {
            if (preg_match('/^\s*(mysqldump|mysql): \[Warning\]/', $line)) {
                continue;
            }
            $kept[] = $line;
        }

        return implode("\n", $kept);
    }
}
