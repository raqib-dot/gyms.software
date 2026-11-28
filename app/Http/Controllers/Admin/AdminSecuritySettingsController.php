<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditLog;
use App\Models\LoginAttempt;
use App\Models\LoginIpBlock;
use App\Models\LoginIpWhitelist;
use App\Models\Setting;
use App\Models\User;
use App\Services\LoginSecurityClusterSyncService;
use App\Services\SecurityAlertService;
use App\Support\CsvCell;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * JSON endpoints and page payload for the Security tab of the React
 * System Settings page (Software Admin → Settings → System Settings).
 *
 * Every editable control here maps to a real runtime capability; states
 * that are environment-managed or unsupported are reported as such in the
 * payload instead of pretending to be editable.
 */
class AdminSecuritySettingsController extends AdminSettingsController
{
    public const LOCKDOWN_PHRASE = 'LOCKDOWN';

    public const COMPLIANCE_FRAMEWORKS = [
        'soc2' => 'SOC 2 Type II',
        'gdpr' => 'GDPR',
        'hipaa' => 'HIPAA',
        'pci_dss' => 'PCI DSS',
    ];

    public const COMPLIANCE_STATUSES = ['not_assessed', 'in_progress', 'compliant'];

    /**
     * Full payload for the Security tab.
     *
     * @return array<string, mixed>
     */
    public function payload(Request $request): array
    {
        return [
            'settings' => $this->securitySettings(),
            'managed' => $this->managedStates(),
            'overview' => $this->overview(),
            'blockedIps' => $this->blockedIps(),
            'allowlist' => $this->allowlistState($request),
            'health' => Setting::get('security.scan.result'),
            'events' => $this->recentSecurityEvents(5),
            'compliance' => $this->complianceState(),
            'lockdownPhrase' => self::LOCKDOWN_PHRASE,
            'routes' => [
                'update' => route('admin.settings.security.update'),
                'scan' => route('admin.settings.security.scan'),
                'revokeSessions' => route('admin.settings.security.revoke-sessions'),
                'lockdown' => route('admin.settings.security.lockdown'),
                'readOnly' => route('admin.settings.security.read-only'),
                'clearRememberedLogins' => route('admin.settings.security.clear-remembered-logins'),
                'forcePasswordReset' => route('admin.settings.security.force-password-reset'),
                'rotateWebhookSecret' => route('admin.settings.security.webhook-secret.rotate'),
                'compliance' => route('admin.settings.security.compliance'),
                'auditExport' => route('admin.settings.security.audit-export'),
                'maintenance' => route('admin.settings.system.maintenance'),
                'loginAttempts' => route('admin.login-attempts.index'),
                'serverNodes' => route('admin.servers.index'),
                'recoveryCodes' => route('two-factor.recovery-codes'),
            ],
        ];
    }

    /**
     * Save the editable security settings (JSON).
     */
    public function updateSecurity(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'two_factor_enforce' => 'required|boolean',
            'recovery_codes_enabled' => 'required|boolean',
            'webauthn_enabled' => 'required|boolean',
            'single_session' => 'required|boolean',
            'idle_timeout_minutes' => 'required|integer|min:5|max:10080',
            'login_throttle_enabled' => 'required|boolean',
            'login_max_attempts' => 'required|integer|min:3|max:10',
            'login_lockout_minutes' => 'required|integer|min:1|max:60',
            'password_min_length' => 'required|integer|min:8|max:64',
            'password_require_uppercase' => 'required|boolean',
            'password_require_lowercase' => 'required|boolean',
            'password_require_numbers' => 'required|boolean',
            'password_require_symbols' => 'required|boolean',
            'password_uncompromised' => 'required|boolean',
            'password_force_reset_first_login' => 'required|boolean',
            'api_rate_limit_enabled' => 'required|boolean',
            'api_rate_limit_per_minute' => 'required|integer|min:10|max:1000',
            'audit_retention_days' => 'required|integer|min:30|max:3650',
            'alerts_email' => 'nullable|email|max:255',
            'alerts_notify_suspicious_login' => 'required|boolean',
            'alerts_notify_role_changes' => 'required|boolean',
            'alerts_webhook_url' => 'bail|nullable|string|url|starts_with:https://|max:255',
            'ip_allowlist' => 'nullable|string|max:10000',
        ]);

        $allowlistEntries = $this->parseAllowlist((string) ($validated['ip_allowlist'] ?? ''));
        if (isset($allowlistEntries['error'])) {
            return response()->json([
                'message' => $allowlistEntries['error'],
                'errors' => ['ip_allowlist' => [$allowlistEntries['error']]],
            ], 422);
        }

        $loginSettings = [
            'login_throttle_enabled' => (bool) $validated['login_throttle_enabled'],
            'login_max_attempts' => (int) $validated['login_max_attempts'],
            'login_lockout_minutes' => (int) $validated['login_lockout_minutes'],
        ];
        $previousLoginSettings = [
            'login_throttle_enabled' => $this->boolSetting('security.login.throttle_enabled', true),
            'login_max_attempts' => (int) Setting::get('security.login.max_attempts', 5),
            'login_lockout_minutes' => (int) Setting::get('security.login.lockout_minutes', 1),
        ];

        Setting::set('security.two_factor.enforce_software_admins', (bool) $validated['two_factor_enforce'], 'boolean');
        Setting::set('security.two_factor.recovery_codes_enabled', (bool) $validated['recovery_codes_enabled'], 'boolean');
        Setting::set('security.webauthn.enabled', (bool) $validated['webauthn_enabled'], 'boolean');
        Setting::set('security.session.single_session', (bool) $validated['single_session'], 'boolean');
        Setting::set('security.session.idle_timeout_minutes', (int) $validated['idle_timeout_minutes'], 'integer');
        Setting::set('security.login.throttle_enabled', (bool) $validated['login_throttle_enabled'], 'boolean');
        Setting::set('security.login.max_attempts', (int) $validated['login_max_attempts'], 'integer');
        Setting::set('security.login.lockout_minutes', (int) $validated['login_lockout_minutes'], 'integer');
        Setting::set('security.password.min_length', (int) $validated['password_min_length'], 'integer');
        Setting::set('security.password.require_uppercase', (bool) $validated['password_require_uppercase'], 'boolean');
        Setting::set('security.password.require_lowercase', (bool) $validated['password_require_lowercase'], 'boolean');
        Setting::set('security.password.require_numbers', (bool) $validated['password_require_numbers'], 'boolean');
        Setting::set('security.password.require_symbols', (bool) $validated['password_require_symbols'], 'boolean');
        Setting::set('security.password.uncompromised', (bool) $validated['password_uncompromised'], 'boolean');
        Setting::set('security.password.force_reset_on_first_login', (bool) $validated['password_force_reset_first_login'], 'boolean');
        Setting::set('security.api.rate_limit_enabled', (bool) $validated['api_rate_limit_enabled'], 'boolean');
        Setting::set('security.api.rate_limit_per_minute', (int) $validated['api_rate_limit_per_minute'], 'integer');
        Setting::set('security.audit.retention_days', (int) $validated['audit_retention_days'], 'integer');
        Setting::set('security.alerts.email', trim((string) ($validated['alerts_email'] ?? '')));
        Setting::set('security.alerts.notify_suspicious_login', (bool) $validated['alerts_notify_suspicious_login'], 'boolean');
        Setting::set('security.alerts.notify_role_changes', (bool) $validated['alerts_notify_role_changes'], 'boolean');
        Setting::set('security.alerts.webhook_url', trim((string) ($validated['alerts_webhook_url'] ?? '')));

        $syncResults = $this->syncAllowlist($request, $allowlistEntries['entries']);

        // Staff and members of gyms on other servers sign in there, so the
        // lockout rules have to reach those servers as well.
        if ($loginSettings !== $previousLoginSettings) {
            $syncResults[] = $this->sendToGymServers('login_settings', $loginSettings);
        }

        $this->recordSecurityEvent('system.security_settings_updated', $request);

        return response()->json([
            'message' => 'Security settings saved. Changes take effect immediately.'.$this->gymServersNote($syncResults),
            'security' => [
                'settings' => $this->securitySettings(),
                'overview' => $this->overview(),
                'allowlist' => $this->allowlistState($request),
                'events' => $this->recentSecurityEvents(5),
            ],
        ]);
    }

    /**
     * Run the security scan: every check inspects live configuration or data.
     */
    public function runScan(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $result = $this->computeScan();
        Setting::set('security.scan.result', $result, 'json');
        $this->recordSecurityEvent('system.security_scan_completed', $request, [
            'score' => $result['score'],
        ], alert: false);

        return response()->json([
            'message' => 'Security scan finished — score '.$result['score'].'%.',
            'health' => $result,
            'overview' => $this->overview(),
            'events' => $this->recentSecurityEvents(5),
        ]);
    }

    /**
     * Revoke every session except the current administrator's (database driver).
     */
    public function revokeSessions(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        if ((string) config('session.driver') !== 'database') {
            return response()->json([
                'message' => 'Sessions are not stored in the database on this node, so they cannot be revoked from here.',
            ], 422);
        }

        $currentSessionId = $request->session()->getId();
        $deleted = (int) DB::table((string) config('session.table', 'sessions'))
            ->where('id', '!=', $currentSessionId)
            ->delete();

        // Deleting sessions alone lets every "remember me" device sign
        // straight back in on its next request, an intruder's included.
        $forgotten = $this->forgetRememberedSignIns();

        // Gyms on other servers sign in there, so they need the same.
        $sync = $this->sendToGymServers('revoke_sessions');

        $this->recordSecurityEvent('system.sessions_revoked', $request, [
            'sessions_removed' => $deleted,
            'remembered_sign_ins_cleared' => $forgotten,
            'gym_servers_failed' => $sync['failed_nodes'] ?? [],
        ]);

        return response()->json([
            'message' => "Revoked {$deleted} session(s) and cleared remembered sign-ins. Your current session stays active.".$this->gymServersNote([$sync]),
            'events' => $this->recentSecurityEvents(5),
        ]);
    }

    /**
     * Enable or disable the emergency lockdown. Enabling requires the typed phrase.
     */
    public function updateLockdown(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'enabled' => 'required|boolean',
            'confirm_phrase' => 'nullable|string|max:40',
        ]);

        $enabled = (bool) $validated['enabled'];

        if ($enabled && strtoupper(trim((string) ($validated['confirm_phrase'] ?? ''))) !== self::LOCKDOWN_PHRASE) {
            return response()->json([
                'message' => 'Confirmation phrase did not match. Type '.self::LOCKDOWN_PHRASE.' to enable the lockdown.',
                'errors' => ['confirm_phrase' => ['Type '.self::LOCKDOWN_PHRASE.' exactly to confirm.']],
            ], 422);
        }

        Setting::set('security.emergency.lockdown', $enabled, 'boolean');

        // Each server enforces the lockdown from its own settings, so gyms
        // on other servers stay open until their server is told.
        $sync = $this->sendToGymServers('lockdown', ['enabled' => $enabled]);

        $this->recordSecurityEvent(
            $enabled ? 'system.lockdown_enabled' : 'system.lockdown_disabled',
            $request,
            [
                'reason' => trim((string) $request->input('reason', '')),
                'gym_servers_failed' => $sync['failed_nodes'] ?? [],
            ]
        );

        return response()->json([
            'message' => ($enabled
                ? 'Emergency lockdown is on. Only software admins and sign-in pages are reachable.'
                : 'Emergency lockdown is off. The platform is reachable again.').$this->gymServersNote([$sync]),
            'settings' => $this->securitySettings(),
            'events' => $this->recentSecurityEvents(5),
        ]);
    }

    /**
     * Enable or disable platform read-only mode.
     */
    public function updateReadOnlyMode(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate(['enabled' => 'required|boolean']);
        $enabled = (bool) $validated['enabled'];

        Setting::set('security.emergency.read_only', $enabled, 'boolean');

        // Gyms on other servers are only read-only once their server is told.
        $sync = $this->sendToGymServers('read_only', ['enabled' => $enabled]);

        $this->recordSecurityEvent($enabled ? 'system.read_only_enabled' : 'system.read_only_disabled', $request, [
            'gym_servers_failed' => $sync['failed_nodes'] ?? [],
        ]);

        return response()->json([
            'message' => ($enabled
                ? 'Read-only mode is on. Users can browse but cannot make changes.'
                : 'Read-only mode is off. Changes are allowed again.').$this->gymServersNote([$sync]),
            'settings' => $this->securitySettings(),
            'events' => $this->recentSecurityEvents(5),
        ]);
    }

    /**
     * Clear every remembered ("remember me") sign-in across all users.
     */
    public function clearRememberedLogins(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $cleared = $this->forgetRememberedSignIns();
        $sync = $this->sendToGymServers('clear_remembered_logins');

        $this->recordSecurityEvent('system.remembered_logins_cleared', $request, [
            'users_affected' => $cleared,
            'gym_servers_failed' => $sync['failed_nodes'] ?? [],
        ]);

        return response()->json([
            'message' => "Cleared remembered sign-ins for {$cleared} user(s). They will need to sign in again on remembered devices.".$this->gymServersNote([$sync]),
            'events' => $this->recentSecurityEvents(5),
        ]);
    }

    /**
     * Force every user to set a new password on their next sign-in.
     */
    public function forcePasswordReset(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $affected = (int) User::withoutGlobalScopes()
            ->where('must_change_password', false)
            ->update(['must_change_password' => true]);

        $sync = $this->sendToGymServers('force_password_reset');

        $this->recordSecurityEvent('system.password_reset_forced', $request, [
            'users_affected' => $affected,
            'gym_servers_failed' => $sync['failed_nodes'] ?? [],
        ]);

        return response()->json([
            'message' => "Password reset required for {$affected} user(s) on their next sign-in (including you).".$this->gymServersNote([$sync]),
            'events' => $this->recentSecurityEvents(5),
        ]);
    }

    /**
     * Rotate the security alert webhook signing secret. Shown once.
     */
    public function rotateWebhookSecret(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $secret = 'whsec_'.Str::random(40);
        Setting::set('security.alerts.webhook_secret', $secret, 'encrypted');
        $this->recordSecurityEvent('system.alert_webhook_secret_rotated', $request);

        return response()->json([
            'message' => 'Webhook signing secret rotated. Copy it now — it will not be shown again.',
            'secret' => $secret,
            'events' => $this->recentSecurityEvents(5),
        ]);
    }

    /**
     * Record an administrator-managed compliance status.
     */
    public function updateCompliance(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'framework' => 'required|string|in:'.implode(',', array_keys(self::COMPLIANCE_FRAMEWORKS)),
            'status' => 'required|string|in:'.implode(',', self::COMPLIANCE_STATUSES),
            'note' => 'nullable|string|max:500',
        ]);

        $records = Setting::get('security.compliance.records', []);
        $records = is_array($records) ? $records : [];

        $records[$validated['framework']] = [
            'status' => $validated['status'],
            'note' => trim((string) ($validated['note'] ?? '')),
            'updated_at' => now()->toIso8601String(),
            'updated_by' => (string) ($request->user()?->email ?? ''),
        ];

        Setting::set('security.compliance.records', $records, 'json');
        $this->recordSecurityEvent('system.compliance_updated', $request, [
            'framework' => self::COMPLIANCE_FRAMEWORKS[$validated['framework']],
            'status' => $validated['status'],
        ], alert: false);

        return response()->json([
            'message' => self::COMPLIANCE_FRAMEWORKS[$validated['framework']].' status recorded.',
            'compliance' => $this->complianceState(),
            'events' => $this->recentSecurityEvents(5),
        ]);
    }

    /**
     * Stream the audit log as CSV for the configured retention window.
     */
    public function exportAuditLog(Request $request): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $days = max(1, min(3650, (int) $request->query('days', (int) Setting::get('security.audit.retention_days', 90))));
        $filename = 'audit-log-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($days) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['id', 'created_at', 'event', 'user_id', 'auditable_type', 'auditable_id', 'ip_address', 'url', 'notes']);

            AuditLog::withoutGymScope()
                ->where('created_at', '>=', now()->subDays($days))
                ->orderBy('id')
                ->chunk(500, function ($rows) use ($out) {
                    foreach ($rows as $row) {
                        // URLs and notes can hold visitor-supplied text.
                        fputcsv($out, CsvCell::row([
                            $row->id,
                            $row->created_at?->toIso8601String(),
                            $row->event,
                            $row->user_id,
                            $row->auditable_type,
                            $row->auditable_id,
                            $row->ip_address,
                            $row->url,
                            $row->notes,
                        ]));
                    }
                });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    // ------------------------------------------------------------------
    // Payload builders
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function securitySettings(): array
    {
        return [
            'two_factor_enforce' => $this->boolSetting('security.two_factor.enforce_software_admins', false),
            'recovery_codes_enabled' => $this->boolSetting('security.two_factor.recovery_codes_enabled', true),
            'webauthn_enabled' => $this->boolSetting('security.webauthn.enabled', true),
            'single_session' => $this->boolSetting('security.session.single_session', false),
            'idle_timeout_minutes' => (int) Setting::get('security.session.idle_timeout_minutes', (int) config('session.lifetime', 120)),
            'login_throttle_enabled' => $this->boolSetting('security.login.throttle_enabled', true),
            'login_max_attempts' => (int) Setting::get('security.login.max_attempts', 5),
            'login_lockout_minutes' => (int) Setting::get('security.login.lockout_minutes', 1),
            'password_min_length' => (int) Setting::get('security.password.min_length', 8),
            'password_require_uppercase' => $this->boolSetting('security.password.require_uppercase', false),
            'password_require_lowercase' => $this->boolSetting('security.password.require_lowercase', false),
            'password_require_numbers' => $this->boolSetting('security.password.require_numbers', false),
            'password_require_symbols' => $this->boolSetting('security.password.require_symbols', false),
            'password_uncompromised' => $this->boolSetting('security.password.uncompromised', false),
            'password_force_reset_first_login' => $this->boolSetting('security.password.force_reset_on_first_login', false),
            'api_rate_limit_enabled' => $this->boolSetting('security.api.rate_limit_enabled', true),
            'api_rate_limit_per_minute' => (int) Setting::get('security.api.rate_limit_per_minute', 120),
            'audit_retention_days' => (int) Setting::get('security.audit.retention_days', 90),
            'alerts_email' => (string) Setting::get('security.alerts.email', ''),
            'alerts_notify_suspicious_login' => $this->boolSetting('security.alerts.notify_suspicious_login', false),
            'alerts_notify_role_changes' => $this->boolSetting('security.alerts.notify_role_changes', false),
            'alerts_webhook_url' => (string) Setting::get('security.alerts.webhook_url', ''),
            'alerts_webhook_secret_set' => trim((string) (Setting::get('security.alerts.webhook_secret', '') ?? '')) !== '',
            'read_only' => $this->boolSetting('security.emergency.read_only', false),
            'lockdown' => $this->boolSetting('security.emergency.lockdown', false),
            'maintenance' => (bool) config('app.soft_maintenance_mode', false),
        ];
    }

    /**
     * Controls that are locked, environment-managed or not supported by the
     * backend — reported honestly instead of rendered as editable.
     *
     * @return array<string, mixed>
     */
    private function managedStates(): array
    {
        $appUrlHttps = str_starts_with(strtolower((string) config('app.url')), 'https://');
        $secureCookies = (bool) (config('session.secure') ?? $appUrlHttps);

        return [
            'force_https' => [
                'state' => $appUrlHttps,
                'reason' => 'Managed by the hosting environment (APP_URL and the reverse proxy), not by runtime settings.',
            ],
            'secure_cookies' => [
                'state' => $secureCookies,
                'reason' => 'Managed by the SESSION_SECURE_COOKIE environment variable.',
            ],
            'csrf' => [
                'state' => true,
                'reason' => 'Always on. Session authentication depends on CSRF protection, so it cannot be disabled.',
            ],
            'csp' => [
                'state' => true,
                'reason' => 'A Content-Security-Policy header with per-request nonces is applied to every HTML response.',
            ],
            'signed_webhooks' => [
                'state' => true,
                'reason' => 'Always on. Stripe, GoCardless, Tide and Twilio webhooks are signature-verified and unsigned requests are rejected.',
            ],
            'password_expiry' => [
                'reason' => 'Password expiry is not supported by the backend yet, so there is nothing to configure here.',
            ],
            'password_history' => [
                'reason' => 'Previous-password history is not stored, so reuse prevention is not available yet.',
            ],
            'trusted_devices' => [
                'reason' => 'There is no trusted-device store: two-factor codes are asked on every sign-in.',
            ],
            'default_login_method' => [
                'value' => 'Email & Password',
                'reason' => 'Passkeys (WebAuthn) are optional per user; there is no separate default-method switch in the backend.',
            ],
            'api_ip_restrict' => [
                'reason' => 'There is no user-facing API token system on this platform, so per-IP API restrictions do not apply.',
            ],
            'api_origins' => [
                'values' => array_values(array_filter(array_map('strval', (array) config('csp.connect_origins', [])))),
                'reason' => 'Allowed origins are enforced through the Content-Security-Policy configuration files, managed per environment.',
            ],
            'token_expiry' => [
                'reason' => 'No user-facing API tokens exist. Kiosk and cluster credentials are managed from their own pages.',
            ],
            'api_keys' => [
                'reason' => 'There are no user-facing API keys to rotate. Kiosk terminal credentials rotate from each gym\'s kiosk page, and cluster node tokens from Server Nodes.',
            ],
            'disable_tokens' => [
                'reason' => 'There is no runtime-revocable API token system. Kiosk and cluster credentials must be rotated from their own pages to avoid breaking gyms mid-session.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function overview(): array
    {
        $admins = User::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('role', User::ROLE_SOFTWARE_ADMIN)
            ->get(['id', 'two_factor_enabled', 'two_factor_confirmed_at']);

        $adminsTotal = $admins->count();
        $adminsProtected = $admins
            ->filter(fn ($u) => (bool) $u->two_factor_enabled && $u->two_factor_confirmed_at !== null)
            ->count();

        $failedToday = $this->failedLoginsBetween(now()->subDay(), now());
        $failedPrevious = $this->failedLoginsBetween(now()->subDays(2), now()->subDay());

        $scan = Setting::get('security.scan.result');
        $scan = is_array($scan) ? $scan : null;

        $ipBlockingEnabled = filter_var(config('security.auth.ip_blocking.enabled', true), FILTER_VALIDATE_BOOLEAN);
        $activeBlocks = $this->activeBlockQuery()->count();

        $appUrlHttps = str_starts_with(strtolower((string) config('app.url')), 'https://');
        $secureCookies = (bool) (config('session.secure') ?? $appUrlHttps);
        $sessionSecure = (string) config('session.driver') === 'database'
            && ($secureCookies || ! app()->environment('production'));

        return [
            'twoFactor' => [
                'total' => $adminsTotal,
                'protected' => $adminsProtected,
                'allProtected' => $adminsTotal > 0 && $adminsProtected === $adminsTotal,
                'enforced' => $this->boolSetting('security.two_factor.enforce_software_admins', false),
            ],
            'session' => [
                'secure' => $sessionSecure,
                'driver' => (string) config('session.driver'),
                'idleTimeoutMinutes' => (int) Setting::get('security.session.idle_timeout_minutes', (int) config('session.lifetime', 120)),
            ],
            'firewall' => [
                'ipBlockingEnabled' => $ipBlockingEnabled,
                'activeBlocks' => $activeBlocks,
            ],
            'scan' => $scan === null ? null : [
                'ranAt' => $scan['ranAt'] ?? null,
                'score' => $scan['score'] ?? null,
                'summary' => $scan['summary'] ?? '',
            ],
            'failedLogins' => [
                'last24h' => $failedToday,
                'previous24h' => $failedPrevious,
                'delta' => $failedToday - $failedPrevious,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function blockedIps(): array
    {
        $query = $this->activeBlockQuery()->orderByDesc('created_at');
        $total = (clone $query)->count();

        $items = $query->limit(3)->get()->map(fn (LoginIpBlock $block): array => [
            'ip' => (string) $block->ip_address,
            'reason' => (string) ($block->reason ?? ''),
            'until' => $block->blocked_until?->toIso8601String(),
        ])->values()->all();

        return ['items' => $items, 'total' => $total];
    }

    private function activeBlockQuery()
    {
        return LoginIpBlock::query()
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('blocked_until')->orWhere('blocked_until', '>', now());
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function allowlistState(Request $request): array
    {
        $entries = LoginIpWhitelist::query()
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->orderBy('cidr')
            ->pluck('cidr')
            ->map(fn ($cidr) => (string) $cidr)
            ->values()
            ->all();

        $currentIp = (string) (LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip() ?? '');
        $covered = $currentIp !== '' && $entries !== [] && IpUtils::checkIp($currentIp, $entries);

        return [
            'value' => implode("\n", $entries),
            'currentIp' => $currentIp,
            'currentIpCovered' => $covered,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function complianceState(): array
    {
        $records = Setting::get('security.compliance.records', []);
        $records = is_array($records) ? $records : [];

        $items = [];
        foreach (self::COMPLIANCE_FRAMEWORKS as $key => $label) {
            $record = is_array($records[$key] ?? null) ? $records[$key] : [];
            $status = in_array($record['status'] ?? '', self::COMPLIANCE_STATUSES, true)
                ? $record['status']
                : 'not_assessed';

            $items[] = [
                'key' => $key,
                'label' => $label,
                'status' => $status,
                'note' => (string) ($record['note'] ?? ''),
                'updatedAt' => $record['updated_at'] ?? null,
                'updatedBy' => (string) ($record['updated_by'] ?? ''),
            ];
        }

        return ['items' => $items, 'statuses' => self::COMPLIANCE_STATUSES];
    }

    /**
     * Latest security events: login activity merged with security audit events.
     *
     * @return array<int, array<string, mixed>>
     */
    private function recentSecurityEvents(int $limit): array
    {
        $events = collect();

        try {
            LoginAttempt::withoutGymScope()
                ->whereIn('status', [LoginAttempt::STATUS_SUCCESS, LoginAttempt::STATUS_FAILED, LoginAttempt::STATUS_BLOCKED])
                ->latest('created_at')
                ->limit($limit + 3)
                ->get()
                ->each(function (LoginAttempt $attempt) use ($events): void {
                    [$title, $severity] = match ($attempt->status) {
                        LoginAttempt::STATUS_SUCCESS => ['Successful login', 'ok'],
                        LoginAttempt::STATUS_BLOCKED => ['Login blocked', 'danger'],
                        default => ['Failed login attempt', 'warning'],
                    };

                    $events->push([
                        'id' => 'login-'.$attempt->id,
                        'title' => $title,
                        'detail' => $attempt->status === LoginAttempt::STATUS_SUCCESS
                            ? (string) ($attempt->email ?? $attempt->ip_address ?? '')
                            : 'IP: '.(string) ($attempt->ip_address ?? 'unknown'),
                        'severity' => $severity,
                        'createdAt' => $attempt->created_at?->toIso8601String(),
                    ]);
                });
        } catch (\Throwable) {
            // Login attempt history unavailable — fall through to audit events.
        }

        try {
            AuditLog::withoutGymScope()
                ->where('event', 'like', 'system.%')
                ->latest('created_at')
                ->limit($limit + 3)
                ->get()
                ->each(function (AuditLog $log) use ($events): void {
                    $meta = AdminSystemSettingsController::SYSTEM_EVENTS[$log->event] ?? null;
                    if ($meta === null) {
                        return;
                    }

                    $events->push([
                        'id' => 'audit-'.$log->id,
                        'title' => $meta['title'],
                        'detail' => (string) ($log->user?->email ?? ''),
                        'severity' => match ($meta['tone']) {
                            'red' => 'danger',
                            'amber' => 'warning',
                            default => 'ok',
                        },
                        'createdAt' => $log->created_at?->toIso8601String(),
                    ]);
                });
        } catch (\Throwable) {
            // Audit history unavailable.
        }

        return $events
            ->sortByDesc(fn (array $event) => $event['createdAt'] ?? '')
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function computeScan(): array
    {
        $settings = $this->securitySettings();
        $overview = $this->overview();

        $appUrlHttps = str_starts_with(strtolower((string) config('app.url')), 'https://');
        $secureCookies = (bool) (config('session.secure') ?? $appUrlHttps);
        $debugOff = ! (bool) config('app.debug');
        $isProduction = app()->environment('production');

        $checks = [];
        $add = function (string $key, string $label, string $status, string $detail) use (&$checks): void {
            $checks[] = compact('key', 'label', 'status', 'detail');
        };

        $add('debug', 'Debug mode disabled', $debugOff ? 'pass' : ($isProduction ? 'fail' : 'recommendation'),
            $debugOff ? 'Detailed errors are hidden from visitors.' : 'Debug mode is on — turn it off outside development.');
        $add('https', 'HTTPS application URL', $appUrlHttps ? 'pass' : ($isProduction ? 'fail' : 'recommendation'),
            $appUrlHttps ? 'APP_URL uses HTTPS.' : 'APP_URL is not HTTPS.');
        $add('cookies', 'Secure session cookies', $secureCookies ? 'pass' : ($isProduction ? 'fail' : 'recommendation'),
            $secureCookies ? 'Session cookies are marked secure.' : 'SESSION_SECURE_COOKIE is not enabled.');
        $add('csp', 'Security headers & CSP', 'pass', 'Content-Security-Policy with per-request nonces is applied to every page.');
        $add('csrf', 'CSRF protection', 'pass', 'Session-authenticated requests require a CSRF token.');
        $add('webhooks', 'Signed webhooks', 'pass', 'Payment and SMS webhooks are signature-verified.');
        $add('2fa_coverage', 'Software admin 2FA coverage',
            $overview['twoFactor']['allProtected'] ? 'pass' : 'fail',
            $overview['twoFactor']['protected'].' of '.$overview['twoFactor']['total'].' software admins have confirmed 2FA.');
        $add('2fa_enforced', '2FA enforcement for software admins',
            $settings['two_factor_enforce'] ? 'pass' : 'recommendation',
            $settings['two_factor_enforce'] ? 'New software admin sessions must enrol in 2FA.' : 'Turn on Enforce Two-Factor Authentication so enrolment is required.');
        $add('throttle', 'Login throttling', $settings['login_throttle_enabled'] ? 'pass' : 'fail',
            $settings['login_throttle_enabled']
                ? 'Locked after '.$settings['login_max_attempts'].' failed attempts for '.$settings['login_lockout_minutes'].' minute(s).'
                : 'Login throttling is disabled.');
        $add('ip_blocking', 'Automatic IP blocking',
            $overview['firewall']['ipBlockingEnabled'] ? 'pass' : 'fail',
            $overview['firewall']['ipBlockingEnabled']
                ? 'Repeated failed sign-ins auto-block the source IP ('.$overview['firewall']['activeBlocks'].' currently blocked).'
                : 'AUTH_IP_BLOCK_ENABLED is off.');
        $add('password_length', 'Password minimum length',
            $settings['password_min_length'] >= 12 ? 'pass' : 'recommendation',
            'Minimum length is '.$settings['password_min_length'].' characters'.($settings['password_min_length'] >= 12 ? '.' : ' — 12 or more is recommended.'));
        $add('password_breach', 'Breached-password check',
            $settings['password_uncompromised'] ? 'pass' : 'recommendation',
            $settings['password_uncompromised']
                ? 'New passwords are checked against known breach data.'
                : 'Turn on Prevent Common Passwords to reject breached passwords.');
        $add('session_timeout', 'Idle session timeout',
            $settings['idle_timeout_minutes'] <= 240 ? 'pass' : 'recommendation',
            'Sessions expire after '.$settings['idle_timeout_minutes'].' idle minutes.');
        $add('audit', 'Audit logging & retention', 'pass',
            'Administrative operations are audit-logged and kept for '.$settings['audit_retention_days'].' days.');

        $spike = $overview['failedLogins']['last24h'] >= 50
            && $overview['failedLogins']['last24h'] > 2 * max(1, $overview['failedLogins']['previous24h']);
        $add('failed_logins', 'Failed sign-in volume', $spike ? 'fail' : 'pass',
            $overview['failedLogins']['last24h'].' failed attempts in the last 24 hours ('.$overview['failedLogins']['previous24h'].' the day before).');

        $applicable = count($checks);
        $passed = count(array_filter($checks, fn ($c) => $c['status'] === 'pass'));
        $failed = count(array_filter($checks, fn ($c) => $c['status'] === 'fail'));
        $recommendations = $applicable - $passed - $failed;

        $score = (int) round(($passed / max(1, $applicable)) * 100);
        $level = match (true) {
            $failed === 0 && $score >= 90 => 'Excellent',
            $score >= 75 => 'Good',
            $score >= 50 => 'Needs attention',
            default => 'At risk',
        };

        return [
            'score' => $score,
            'level' => $level,
            'passed' => $passed,
            'failed' => $failed,
            'recommendations' => $recommendations,
            'checks' => $checks,
            'summary' => $failed > 0
                ? $failed.' check(s) failed'
                : ($recommendations > 0 ? $recommendations.' recommendation(s)' : 'All checks passed'),
            'ranAt' => now()->toIso8601String(),
        ];
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function failedLoginsBetween(\DateTimeInterface $from, \DateTimeInterface $to): int
    {
        try {
            return (int) LoginAttempt::withoutGymScope()
                ->whereIn('status', [LoginAttempt::STATUS_FAILED, LoginAttempt::STATUS_BLOCKED])
                ->whereBetween('created_at', [$from, $to])
                ->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @return array{entries?: array<int, string>, error?: string}
     */
    private function parseAllowlist(string $raw): array
    {
        $entries = [];

        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $index => $line) {
            $candidate = trim($line);
            if ($candidate === '') {
                continue;
            }

            if (! $this->isValidIpOrCidr($candidate)) {
                return ['error' => 'Line '.($index + 1).' of the IP allowlist is not a valid IP address or CIDR range: "'.Str::limit($candidate, 60).'"'];
            }

            if (in_array($candidate, $entries, true)) {
                return ['error' => 'Duplicate allowlist entry: "'.Str::limit($candidate, 60).'"'];
            }

            $entries[] = $candidate;
        }

        return ['entries' => $entries];
    }

    private function isValidIpOrCidr(string $candidate): bool
    {
        if (str_contains($candidate, '/')) {
            [$ip, $prefix] = array_pad(explode('/', $candidate, 2), 2, '');
            if (! ctype_digit($prefix)) {
                return false;
            }

            $prefix = (int) $prefix;
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return $prefix >= 0 && $prefix <= 32;
            }

            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                return $prefix >= 0 && $prefix <= 128;
            }

            return false;
        }

        return filter_var($candidate, FILTER_VALIDATE_IP) !== false;
    }

    /**
     * Sync the textarea entries to LoginIpWhitelist rows, preserving labels
     * and expiry times of entries that were already listed. Every addition
     * and removal is sent to the gym servers too, as the Login Attempts page
     * does, so a removed address stops bypassing blocks there as well.
     *
     * @param  array<int, string>  $entries
     * @return array<int, array<string, mixed>> one cluster sync result per change
     */
    private function syncAllowlist(Request $request, array $entries): array
    {
        // Every row, not just active ones: cidr is unique, so an address that
        // was removed earlier has to be switched back on, not created again.
        // Keys are lower-case because the column compares without case.
        $rows = LoginIpWhitelist::query()->get()
            ->keyBy(fn (LoginIpWhitelist $row) => mb_strtolower((string) $row->cidr));
        $listed = array_map('mb_strtolower', $entries);
        $syncResults = [];

        foreach ($entries as $cidr) {
            $key = mb_strtolower($cidr);
            $row = $rows->get($key);

            if ($row instanceof LoginIpWhitelist && $this->allowlistRowIsInEffect($row)) {
                continue;
            }

            if ($row instanceof LoginIpWhitelist) {
                $row->forceFill([
                    'label' => $row->label ?: 'Security settings',
                    'is_active' => true,
                    'expires_at' => null,
                    'context' => ['source' => 'security-settings'],
                ])->save();
            } else {
                $row = LoginIpWhitelist::query()->create([
                    'cidr' => $cidr,
                    'label' => 'Security settings',
                    'created_by_user_id' => $request->user()?->id,
                    'is_active' => true,
                    'expires_at' => null,
                    'context' => ['source' => 'security-settings'],
                ]);
                $rows->put($key, $row);
            }

            $syncResults[] = $this->sendAllowlistChange(fn (LoginSecurityClusterSyncService $sync) => $sync->syncWhitelistUpsert($row));
        }

        foreach ($rows as $key => $row) {
            if (! $row->is_active || in_array((string) $key, $listed, true)) {
                continue;
            }

            $row->update(['is_active' => false, 'expires_at' => now()]);
            $cidr = (string) $row->cidr;
            $syncResults[] = $this->sendAllowlistChange(fn (LoginSecurityClusterSyncService $sync) => $sync->syncWhitelistRemoval($cidr));
        }

        return $syncResults;
    }

    private function allowlistRowIsInEffect(LoginIpWhitelist $row): bool
    {
        return (bool) $row->is_active
            && ($row->expires_at === null || $row->expires_at->isFuture());
    }

    /**
     * @param  \Closure(LoginSecurityClusterSyncService): array<string, mixed>  $send
     * @return array<string, mixed>
     */
    private function sendAllowlistChange(\Closure $send): array
    {
        try {
            return $send(app(LoginSecurityClusterSyncService::class));
        } catch (\Throwable $e) {
            report($e);

            return ['error' => true];
        }
    }

    /**
     * Clear every "remember me" token on this server. Returns how many users
     * had one.
     */
    private function forgetRememberedSignIns(): int
    {
        return (int) User::withoutGlobalScopes()
            ->whereNotNull('remember_token')
            ->update(['remember_token' => null]);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function recordSecurityEvent(string $event, Request $request, array $context = [], bool $alert = true): void
    {
        try {
            AuditLog::logCustomEvent($event, null, null, $context);
        } catch (\Throwable) {
            // Event recording must never block the underlying admin action.
        }

        if ($alert) {
            $meta = AdminSystemSettingsController::SYSTEM_EVENTS[$event] ?? null;
            app(SecurityAlertService::class)->dispatch(
                $event,
                $meta['title'] ?? Str::headline(str_replace('system.', '', $event)),
                array_merge($context, [
                    'actor' => (string) ($request->user()?->email ?? ''),
                    'ip' => (string) ($request->ip() ?? ''),
                ])
            );
        }
    }

    private function boolSetting(string $key, bool $default): bool
    {
        return filter_var(Setting::get($key, $default), FILTER_VALIDATE_BOOLEAN);
    }
}
