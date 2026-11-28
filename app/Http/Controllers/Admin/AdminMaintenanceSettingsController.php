<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\MaintenanceModeService;
use App\Services\MaintenanceNotificationService;
use App\Services\SignupAvailabilityService;
use App\Services\SystemHealthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * JSON endpoints and page payload for the Maintenance tab of the React
 * System Settings page (Software Admin → Settings → System Settings).
 *
 * Follows the Security tab convention: every editable control maps to a
 * real runtime capability; states that are environment-managed or not
 * supported by the backend are reported honestly in `managed` instead of
 * being rendered as fake toggles.
 */
class AdminMaintenanceSettingsController extends AdminSettingsController
{
    use ReadsScalarQueryInput;

    public const CONFIRM_PHRASE = 'MAINTENANCE';

    public const SECTIONS = ['controls', 'signups', 'schedule', 'visitor', 'operations', 'notifications', 'access'];

    public const RECURRENCES = ['one_time', 'daily', 'weekly'];

    /**
     * Audit event names shown in the Recent Maintenance Events rail.
     */
    public const MAINTENANCE_EVENT_KEYS = [
        'system.maintenance_enabled',
        'system.maintenance_disabled',
        'system.maintenance_settings_updated',
        'system.signups_closed',
        'system.signups_opened',
        'system.maintenance_schedule_updated',
        'system.maintenance_window_started',
        'system.maintenance_window_completed',
        'system.maintenance_notice_sent',
        'system.maintenance_backup_created',
        'system.maintenance_preflight_completed',
        'system.maintenance_queue_paused',
        'system.maintenance_queue_resumed',
        'system.maintenance_bypass_rotated',
        'system.maintenance_bypass_revoked',
        'system.cache_cleared',
        'system.read_only_enabled',
        'system.read_only_disabled',
    ];

    public function __construct(
        private readonly MaintenanceModeService $maintenance,
        private readonly MaintenanceNotificationService $notifier,
        private readonly SystemHealthService $healthService,
        private readonly SignupAvailabilityService $signups,
    ) {
    }

    /**
     * Full payload for the Maintenance tab.
     *
     * @return array<string, mixed>
     */
    public function payload(Request $request): array
    {
        return [
            'settings' => $this->maintenanceSettings(),
            'managed' => $this->managedStates(),
            'overview' => $this->overview(),
            'health' => $this->storedPreflight(),
            'checklist' => $this->checklist(),
            'events' => $this->recentMaintenanceEvents(6),
            'confirmPhrase' => self::CONFIRM_PHRASE,
            'timezones' => $this->timezoneOptions(),
            'routes' => [
                'update' => route('admin.settings.system.maintenance-settings.update'),
                'toggle' => route('admin.settings.system.maintenance'),
                'readOnly' => route('admin.settings.security.read-only'),
                'preflight' => route('admin.settings.system.maintenance.preflight'),
                'backup' => route('admin.settings.system.maintenance.backup'),
                'queuePause' => route('admin.settings.system.maintenance.queue-pause'),
                'testNotice' => route('admin.settings.system.maintenance.test-notice'),
                'rotateBypassToken' => route('admin.settings.system.maintenance.bypass-token.rotate'),
                'revokeBypassToken' => route('admin.settings.system.maintenance.bypass-token.revoke'),
                'forceEnter' => route('admin.settings.system.maintenance.force'),
                'preview' => route('admin.settings.system.maintenance.preview'),
                'clearCache' => route('admin.settings.system.cache.clear'),
                'healthCheck' => route('admin.settings.system.health-check'),
                'eventsIndex' => url('/super-admin/activity'),
            ],
        ];
    }

    /**
     * Save one section of the maintenance settings (JSON).
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $section = $this->scalarInput($request, 'section');
        if (! in_array($section, self::SECTIONS, true)) {
            return response()->json(['message' => 'Unknown settings section.'], 422);
        }

        $error = match ($section) {
            'controls' => $this->saveControls($request),
            'signups' => $this->saveSignups($request),
            'schedule' => $this->saveSchedule($request),
            'visitor' => $this->saveVisitor($request),
            'operations' => $this->saveOperations($request),
            'notifications' => $this->saveNotifications($request),
            'access' => $this->saveAccess($request),
        };

        if ($error !== null) {
            return $error;
        }

        $this->recordMaintenanceEvent(
            match ($section) {
                'schedule' => 'system.maintenance_schedule_updated',
                'signups' => $this->signups->isOpen() ? 'system.signups_opened' : 'system.signups_closed',
                default => 'system.maintenance_settings_updated',
            },
            $request,
            ['section' => $section]
        );

        return response()->json([
            'message' => match ($section) {
                'controls' => 'Maintenance controls saved.',
                'signups' => 'Signup settings saved.',
                'schedule' => 'Maintenance schedule saved.',
                'visitor' => 'Visitor page saved.',
                'operations' => 'Preparation steps saved.',
                'notifications' => 'Notification settings saved.',
                'access' => 'Access and safety settings saved.',
            },
            'maintenanceTab' => $this->freshState(),
        ]);
    }

    /**
     * Run the preflight readiness checks and store the result (JSON).
     */
    public function runPreflight(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $result = $this->computePreflight();
        Setting::set('maintenance.preflight.result', $result, 'json');
        $this->recordMaintenanceEvent('system.maintenance_preflight_completed', $request, [
            'score' => $result['score'],
        ]);

        return response()->json([
            'message' => 'Preflight finished — '.$result['score'].'% ready.',
            'health' => $result,
            'maintenanceTab' => $this->freshState(),
        ]);
    }

    /**
     * Create a control-plane registry backup now (JSON).
     */
    public function createBackup(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        try {
            $exitCode = Artisan::call('cluster:backup-registry', ['--encrypt' => true]);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Backup failed: '.$e->getMessage()], 500);
        }

        if ($exitCode !== 0) {
            return response()->json([
                'message' => 'Backup failed: '.Str::limit(trim(Artisan::output()), 300),
            ], 500);
        }

        $this->recordMaintenanceEvent('system.maintenance_backup_created', $request);

        return response()->json([
            'message' => 'Backup created (settings, server nodes and gym assignments).',
            'maintenanceTab' => $this->freshState(),
        ]);
    }

    /**
     * Pause or resume the scheduler-run queue workers (JSON).
     */
    public function updateQueuePause(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate(['paused' => 'required|boolean']);
        $paused = (bool) $validated['paused'];

        Setting::set('maintenance.queue.paused', $paused, 'boolean');
        $this->recordMaintenanceEvent(
            $paused ? 'system.maintenance_queue_paused' : 'system.maintenance_queue_resumed',
            $request
        );

        return response()->json([
            'message' => $paused
                ? 'Queue workers paused. Queued jobs wait until you resume.'
                : 'Queue workers resumed. Queued jobs are processing again.',
            'maintenanceTab' => $this->freshState(),
        ]);
    }

    /**
     * Send the rendered maintenance notice to the current admin (JSON).
     */
    public function sendTestNotice(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $email = trim((string) ($request->user()?->email ?? ''));
        if ($email === '') {
            return response()->json(['message' => 'Your account has no email address to send to.'], 422);
        }

        if (! $this->notifier->sendTestNotice($email)) {
            return response()->json(['message' => 'The test notice could not be sent — check the mail settings.'], 500);
        }

        return response()->json([
            'message' => 'Test notice sent to '.$email.'.',
        ]);
    }

    /**
     * Generate a new bypass token; the previous one stops working (JSON).
     */
    public function rotateBypassToken(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $token = 'mnt_'.Str::random(40);
        Setting::set('maintenance.bypass.token', $token, 'encrypted');
        $this->recordMaintenanceEvent('system.maintenance_bypass_rotated', $request);

        return response()->json([
            'message' => 'Bypass token generated. Copy it now — it will not be shown again.',
            'token' => $token,
            'maintenanceTab' => $this->freshState(),
        ]);
    }

    /**
     * Revoke the bypass token so no one can skip the maintenance page (JSON).
     */
    public function revokeBypassToken(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        Setting::forget('maintenance.bypass.token');
        $this->recordMaintenanceEvent('system.maintenance_bypass_revoked', $request);

        return response()->json([
            'message' => 'Bypass token revoked. Only software admins and allowed IPs can reach the site during maintenance.',
            'maintenanceTab' => $this->freshState(),
        ]);
    }

    /**
     * Force maintenance mode on immediately, requiring the typed phrase
     * when "require confirmation phrase" is enabled (JSON).
     */
    public function forceEnter(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate(['confirm_phrase' => 'nullable|string|max:40']);

        $phraseRequired = filter_var(
            Setting::get('maintenance.safety.require_confirm_phrase', true),
            FILTER_VALIDATE_BOOLEAN
        );

        if ($phraseRequired
            && strtoupper(trim((string) ($validated['confirm_phrase'] ?? ''))) !== self::CONFIRM_PHRASE) {
            return response()->json([
                'message' => 'Confirmation phrase did not match. Type '.self::CONFIRM_PHRASE.' to continue.',
                'errors' => ['confirm_phrase' => ['Type '.self::CONFIRM_PHRASE.' exactly to confirm.']],
            ], 422);
        }

        $this->maintenance->setEnabled(true);
        $this->recordMaintenanceEvent('system.maintenance_enabled', $request, ['forced' => true]);

        return response()->json([
            'message' => 'Maintenance mode is on. The public platform now shows the maintenance page.',
            'maintenanceTab' => $this->freshState(),
        ]);
    }

    /**
     * Render the public maintenance page for the signed-in admin (200, not 503).
     */
    public function preview(Request $request): Response
    {
        $this->authorizeAdmin($request);

        return response()->view('maintenance', [
            'page' => $this->maintenance->pagePayload(),
        ]);
    }

    // ------------------------------------------------------------------
    // Section savers — each returns a 422 response or null on success
    // ------------------------------------------------------------------

    private function saveControls(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'retry_after_seconds' => 'required|integer|min:30|max:86400',
            'allow_ips' => 'required|boolean',
        ]);

        Setting::set('maintenance.retry_after_seconds', (int) $validated['retry_after_seconds'], 'integer');
        Setting::set('maintenance.access.allow_ips', (bool) $validated['allow_ips'], 'boolean');

        return null;
    }

    /**
     * Open or close public gym signups, and set what visitors are told while
     * they are closed.
     */
    private function saveSignups(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'signups_enabled' => 'required|boolean',
            'signups_closed_message' => 'required|string|max:160',
        ]);

        $this->signups->setOpen((bool) $validated['signups_enabled']);
        $this->signups->setClosedMessage((string) $validated['signups_closed_message']);

        return null;
    }

    private function saveSchedule(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'schedule_enabled' => 'required|boolean',
            'schedule_start_date' => 'nullable|date_format:Y-m-d',
            'schedule_start_time' => 'nullable|date_format:H:i',
            'schedule_end_date' => 'nullable|date_format:Y-m-d',
            'schedule_end_time' => 'nullable|date_format:H:i',
            'schedule_timezone' => 'nullable|string|timezone:all',
            'schedule_recurrence' => 'nullable|string|in:'.implode(',', self::RECURRENCES),
            'schedule_auto_disable' => 'required|boolean',
            'schedule_note' => 'nullable|string|max:200',
        ]);

        $enabled = (bool) $validated['schedule_enabled'];
        $timezone = (string) ($validated['schedule_timezone'] ?? 'UTC');

        if ($enabled) {
            foreach (['schedule_start_date', 'schedule_start_time', 'schedule_end_date', 'schedule_end_time'] as $field) {
                if (trim((string) ($validated[$field] ?? '')) === '') {
                    return response()->json([
                        'message' => 'Fill in the start and end date and time to enable the schedule.',
                        'errors' => [$field => ['This field is required when the schedule is enabled.']],
                    ], 422);
                }
            }

            $start = \Carbon\CarbonImmutable::createFromFormat(
                'Y-m-d H:i',
                $validated['schedule_start_date'].' '.$validated['schedule_start_time'],
                $timezone
            );
            $end = \Carbon\CarbonImmutable::createFromFormat(
                'Y-m-d H:i',
                $validated['schedule_end_date'].' '.$validated['schedule_end_time'],
                $timezone
            );

            if ($end->lessThanOrEqualTo($start)) {
                return response()->json([
                    'message' => 'The window must end after it starts.',
                    'errors' => ['schedule_end_time' => ['The end must be after the start.']],
                ], 422);
            }

            if ($end->isPast()) {
                return response()->json([
                    'message' => 'The scheduled window is entirely in the past.',
                    'errors' => ['schedule_end_date' => ['Pick a window that ends in the future.']],
                ], 422);
            }
        }

        Setting::set('maintenance.schedule.enabled', $enabled, 'boolean');
        Setting::set('maintenance.schedule.start_date', trim((string) ($validated['schedule_start_date'] ?? '')));
        Setting::set('maintenance.schedule.start_time', trim((string) ($validated['schedule_start_time'] ?? '')));
        Setting::set('maintenance.schedule.end_date', trim((string) ($validated['schedule_end_date'] ?? '')));
        Setting::set('maintenance.schedule.end_time', trim((string) ($validated['schedule_end_time'] ?? '')));
        Setting::set('maintenance.schedule.timezone', $timezone);
        Setting::set('maintenance.schedule.recurrence', (string) ($validated['schedule_recurrence'] ?? 'one_time'));
        Setting::set('maintenance.schedule.auto_disable', (bool) $validated['schedule_auto_disable'], 'boolean');
        Setting::set('maintenance.schedule.note', trim((string) ($validated['schedule_note'] ?? '')));

        // A changed window should notify and start fresh.
        Setting::forget('maintenance.schedule.notified_for');
        Setting::forget('maintenance.schedule.started_for');

        return null;
    }

    private function saveVisitor(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'page_title' => 'required|string|max:120',
            'page_headline' => 'required|string|max:160',
            'page_message' => 'required|string|max:1000',
            'page_support_email' => 'nullable|email|max:255',
            'page_status_url' => 'nullable|url|starts_with:https://|max:255',
            'page_show_eta' => 'required|boolean',
            'page_show_branding' => 'required|boolean',
        ]);

        Setting::set('maintenance.page.title', trim((string) $validated['page_title']));
        Setting::set('maintenance.page.headline', trim((string) $validated['page_headline']));
        Setting::set('maintenance.page.message', trim((string) $validated['page_message']));
        Setting::set('maintenance.page.support_email', trim((string) ($validated['page_support_email'] ?? '')));
        Setting::set('maintenance.page.status_url', trim((string) ($validated['page_status_url'] ?? '')));
        Setting::set('maintenance.page.show_eta', (bool) $validated['page_show_eta'], 'boolean');
        Setting::set('maintenance.page.show_branding', (bool) $validated['page_show_branding'], 'boolean');

        return null;
    }

    private function saveOperations(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'ops_backup_before' => 'required|boolean',
            'ops_drain_queue' => 'required|boolean',
            'ops_pause_queue' => 'required|boolean',
            'ops_run_migrations' => 'required|boolean',
            'ops_clear_app_cache' => 'required|boolean',
            'ops_clear_config_cache' => 'required|boolean',
            'ops_health_check_after' => 'required|boolean',
        ]);

        foreach ([
            'ops_backup_before' => 'maintenance.ops.backup_before',
            'ops_drain_queue' => 'maintenance.ops.drain_queue',
            'ops_pause_queue' => 'maintenance.ops.pause_queue',
            'ops_run_migrations' => 'maintenance.ops.run_migrations',
            'ops_clear_app_cache' => 'maintenance.ops.clear_app_cache',
            'ops_clear_config_cache' => 'maintenance.ops.clear_config_cache',
            'ops_health_check_after' => 'maintenance.ops.health_check_after',
        ] as $field => $key) {
            Setting::set($key, (bool) $validated[$field], 'boolean');
        }

        return null;
    }

    private function saveNotifications(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'notify_email_admins' => 'required|boolean',
            'notify_email_gym_owners' => 'required|boolean',
            'notify_lead_minutes' => 'required|integer|min:0|max:10080',
            'notify_subject' => 'required|string|max:150',
            'notify_message' => 'required|string|max:2000',
        ]);

        Setting::set('maintenance.notify.email_admins', (bool) $validated['notify_email_admins'], 'boolean');
        Setting::set('maintenance.notify.email_gym_owners', (bool) $validated['notify_email_gym_owners'], 'boolean');
        Setting::set('maintenance.notify.lead_minutes', (int) $validated['notify_lead_minutes'], 'integer');
        Setting::set('maintenance.notify.subject', trim((string) $validated['notify_subject']));
        Setting::set('maintenance.notify.message', trim((string) $validated['notify_message']));

        // Lead-time changes should re-arm the advance notice for the current window.
        Setting::forget('maintenance.schedule.notified_for');

        return null;
    }

    private function saveAccess(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'allowed_ips' => 'nullable|string|max:5000',
            'require_confirm_phrase' => 'required|boolean',
            'auto_logout_users' => 'required|boolean',
        ]);

        $entries = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) ($validated['allowed_ips'] ?? '')) ?: [] as $index => $line) {
            $candidate = trim($line);
            if ($candidate === '') {
                continue;
            }

            if (! $this->isValidIpOrCidrEntry($candidate)) {
                return response()->json([
                    'message' => 'Line '.($index + 1).' is not a valid IP address or CIDR range.',
                    'errors' => ['allowed_ips' => ['Line '.($index + 1).' is not a valid IP address or CIDR range: "'.Str::limit($candidate, 60).'"']],
                ], 422);
            }

            if (in_array($candidate, $entries, true)) {
                return response()->json([
                    'message' => 'Duplicate entry: '.Str::limit($candidate, 60),
                    'errors' => ['allowed_ips' => ['Duplicate entry: "'.Str::limit($candidate, 60).'"']],
                ], 422);
            }

            $entries[] = $candidate;
        }

        Setting::set('maintenance.access.allowed_ips', $entries, 'json');
        Setting::set('maintenance.safety.require_confirm_phrase', (bool) $validated['require_confirm_phrase'], 'boolean');
        Setting::set('maintenance.safety.auto_logout_users', (bool) $validated['auto_logout_users'], 'boolean');

        return null;
    }

    private function isValidIpOrCidrEntry(string $candidate): bool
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

    // ------------------------------------------------------------------
    // Payload builders
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function freshState(): array
    {
        return [
            'settings' => $this->maintenanceSettings(),
            'overview' => $this->overview(),
            'checklist' => $this->checklist(),
            'events' => $this->recentMaintenanceEvents(6),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function maintenanceSettings(): array
    {
        $page = $this->maintenance->pageSettings();

        return [
            'maintenance' => $this->maintenance->isEnabled(),
            'read_only' => $this->boolSetting('security.emergency.read_only', false),
            'signups_enabled' => $this->signups->isOpen(),
            'signups_closed_message' => $this->signups->closedMessage(),
            'retry_after_seconds' => $this->maintenance->retryAfterSeconds(),
            'bypass_token_set' => $this->maintenance->bypassTokenSet(),
            'allow_ips' => $this->maintenance->allowedIpAccessEnabled(),
            'allowed_ips' => implode("\n", $this->maintenance->allowedIps()),
            'require_confirm_phrase' => $this->boolSetting('maintenance.safety.require_confirm_phrase', true),
            'auto_logout_users' => $this->boolSetting('maintenance.safety.auto_logout_users', false),

            'schedule_enabled' => $this->boolSetting('maintenance.schedule.enabled', false),
            'schedule_start_date' => (string) Setting::get('maintenance.schedule.start_date', ''),
            'schedule_start_time' => (string) Setting::get('maintenance.schedule.start_time', ''),
            'schedule_end_date' => (string) Setting::get('maintenance.schedule.end_date', ''),
            'schedule_end_time' => (string) Setting::get('maintenance.schedule.end_time', ''),
            'schedule_timezone' => (string) Setting::get('maintenance.schedule.timezone', 'UTC'),
            'schedule_recurrence' => (string) Setting::get('maintenance.schedule.recurrence', 'one_time'),
            'schedule_auto_disable' => $this->boolSetting('maintenance.schedule.auto_disable', true),
            'schedule_note' => (string) Setting::get('maintenance.schedule.note', ''),

            'page_title' => $page['title'],
            'page_headline' => $page['headline'],
            'page_message' => $page['message'],
            'page_support_email' => $page['support_email'],
            'page_status_url' => $page['status_url'],
            'page_show_eta' => $page['show_eta'],
            'page_show_branding' => $page['show_branding'],

            'ops_backup_before' => $this->boolSetting('maintenance.ops.backup_before', true),
            'ops_drain_queue' => $this->boolSetting('maintenance.ops.drain_queue', true),
            'ops_pause_queue' => $this->boolSetting('maintenance.ops.pause_queue', true),
            'ops_run_migrations' => $this->boolSetting('maintenance.ops.run_migrations', false),
            'ops_clear_app_cache' => $this->boolSetting('maintenance.ops.clear_app_cache', true),
            'ops_clear_config_cache' => $this->boolSetting('maintenance.ops.clear_config_cache', true),
            'ops_health_check_after' => $this->boolSetting('maintenance.ops.health_check_after', true),

            'notify_email_admins' => $this->boolSetting('maintenance.notify.email_admins', true),
            'notify_email_gym_owners' => $this->boolSetting('maintenance.notify.email_gym_owners', false),
            'notify_lead_minutes' => (int) Setting::get('maintenance.notify.lead_minutes', 30),
            'notify_subject' => (string) Setting::get('maintenance.notify.subject', 'Scheduled maintenance upcoming'),
            'notify_message' => (string) Setting::get(
                'maintenance.notify.message',
                'We have scheduled maintenance on {date} from {start_time} to {end_time} ({timezone}).'
            ),

            'queue_paused' => $this->boolSetting('maintenance.queue.paused', false),
        ];
    }

    /**
     * Controls from the reference design that are locked or not supported
     * by this backend — reported honestly instead of faked.
     *
     * @return array<string, mixed>
     */
    private function managedStates(): array
    {
        return [
            'admin_access' => [
                'state' => true,
                'reason' => 'Always on. Software admins signed in through /admin/login keep full access while maintenance mode is on — otherwise you could lock yourself out.',
            ],
            'audit_actions' => [
                'state' => true,
                'reason' => 'Always on. Every action on this page is written to the audit log and cannot be switched off.',
            ],
            'trusted_roles' => [
                'values' => ['Software Admin'],
                'reason' => 'Software Admin is the only role that bypasses maintenance mode. Gym staff roles are tenant roles and are blocked like their members.',
            ],
            'disable_scheduler' => [
                'reason' => 'Scheduled tasks keep cluster heartbeats, monitoring and this maintenance schedule running, so they cannot be switched off from here.',
            ],
            'rebuild_assets' => [
                'reason' => 'Frontend assets are built at deploy time (npm run build), not from the running server.',
            ],
            'block_tenant_jobs' => [
                'reason' => 'There is no per-tenant job filter. Use "Pause queue workers" to hold all queued jobs during the window.',
            ],
            'notify_sms' => [
                'reason' => 'Twilio on this platform sends member SMS for gyms. There is no critical-contact phone list for platform notices.',
            ],
            'notify_in_app' => [
                'reason' => 'There is no in-app broadcast system for platform notices. Admins and gym owners are notified by email.',
            ],
            'notify_status_page' => [
                'reason' => 'The status page is hosted outside this platform, so notices there must be posted from its own dashboard.',
            ],
            'rollback' => [
                'reason' => 'Restoring the registry backup replaces live cluster metadata and must be run from the server console: php artisan cluster:restore-registry.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function overview(): array
    {
        $window = $this->maintenance->scheduleWindow();

        $pending = null;
        try {
            $connection = (string) config('queue.default', 'sync');
            $pending = Queue::connection($connection)->size((string) config("queue.connections.{$connection}.queue", 'default'));
        } catch (\Throwable) {
            $pending = null;
        }

        $failed = null;
        try {
            if (Schema::hasTable('failed_jobs')) {
                $failed = (int) DB::table('failed_jobs')->count();
            }
        } catch (\Throwable) {
            $failed = null;
        }

        return [
            'mode' => [
                'enabled' => $this->maintenance->isEnabled(),
                'readOnly' => $this->boolSetting('security.emergency.read_only', false),
            ],
            'signups' => [
                'open' => $this->signups->isOpen(),
                'closedMessage' => $this->signups->closedMessage(),
            ],
            'schedule' => $window === null ? null : [
                'startAt' => $window['start']->toIso8601String(),
                'endAt' => $window['end']->toIso8601String(),
                'timezone' => $window['timezone'],
                'recurrence' => $window['recurrence'],
                'note' => (string) Setting::get('maintenance.schedule.note', ''),
            ],
            'queue' => [
                'paused' => $this->boolSetting('maintenance.queue.paused', false),
                'pending' => $pending,
                'failed' => $failed,
            ],
            'lastBackupAt' => $this->lastBackupAt(),
            'lastWindowCompletedAt' => $this->lastWindowCompletedAt(),
        ];
    }

    private function lastBackupAt(): ?string
    {
        try {
            $files = glob(storage_path('app/cluster/registry-backups/cluster-registry-*')) ?: [];
            $latest = 0;
            foreach ($files as $file) {
                $latest = max($latest, (int) @filemtime($file));
            }

            return $latest > 0 ? date(DATE_ATOM, $latest) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function lastWindowCompletedAt(): ?string
    {
        $stored = trim((string) (Setting::get('maintenance.last_window_completed_at', '') ?? ''));
        if ($stored !== '') {
            return $stored;
        }

        try {
            $log = AuditLog::withoutGymScope()
                ->where('event', 'system.maintenance_disabled')
                ->latest('created_at')
                ->first();

            return $log?->created_at?->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function storedPreflight(): ?array
    {
        $result = Setting::get('maintenance.preflight.result');

        return is_array($result) ? $result : null;
    }

    /**
     * Readiness checks for the health gauge. Every check inspects live
     * configuration or data — nothing is hard-coded.
     *
     * @return array<string, mixed>
     */
    private function computePreflight(): array
    {
        $settings = $this->maintenanceSettings();
        $checks = [];
        $add = function (string $key, string $label, string $status, string $detail) use (&$checks): void {
            $checks[] = compact('key', 'label', 'status', 'detail');
        };

        $lastBackup = $this->lastBackupAt();
        if ($lastBackup === null) {
            $add('backup', 'Backup system available', 'fail', 'No registry backup exists yet — create one below.');
        } else {
            $ageHours = (int) floor((time() - strtotime($lastBackup)) / 3600);
            $add('backup', 'Backup system available', $ageHours <= 48 ? 'pass' : 'recommendation',
                'Last backup '.($ageHours < 1 ? 'under an hour' : $ageHours.' hour(s)').' ago.');
        }

        try {
            $connection = (string) config('queue.default', 'sync');
            $size = Queue::connection($connection)->size();
            if ($settings['queue_paused']) {
                $add('queue', 'Queue workers responsive', 'recommendation', 'Workers are paused with '.$size.' job(s) waiting.');
            } else {
                $add('queue', 'Queue workers responsive', 'pass', 'Queue reachable on '.$connection.' ('.$size.' pending).');
            }
        } catch (\Throwable $e) {
            $add('queue', 'Queue workers responsive', 'fail', 'Queue connection failed: '.Str::limit($e->getMessage(), 120));
        }

        $pageReady = $settings['page_title'] !== '' && $settings['page_headline'] !== '' && $settings['page_message'] !== '';
        $add('status_page', 'Status page configured', $pageReady ? 'pass' : 'fail',
            $pageReady ? 'The maintenance page has a title, headline and message.' : 'Fill in the visitor page copy.');

        $notifying = $settings['notify_email_admins'] || $settings['notify_email_gym_owners'];
        $add('notifications', 'Notifications enabled', $notifying ? 'pass' : 'recommendation',
            $notifying ? 'Email notices are on for the selected audiences.' : 'No audience is selected for email notices.');

        $add('bypass', 'Bypass token', $settings['bypass_token_set'] ? 'pass' : 'recommendation',
            $settings['bypass_token_set']
                ? 'A bypass token exists for testing the site during downtime.'
                : 'Generate a bypass token so testers can reach the site during downtime.');

        if ($settings['allow_ips'] && $settings['allowed_ips'] === '') {
            $add('allowed_ips', 'Allowed IP list', 'fail', 'Whitelisted IP access is on but the list is empty.');
        } elseif ($settings['allow_ips']) {
            $add('allowed_ips', 'Allowed IP list', 'pass', count(explode("\n", $settings['allowed_ips'])).' entr(ies) can browse during maintenance.');
        }

        $window = $this->maintenance->scheduleWindow();
        if ($settings['schedule_enabled']) {
            if ($window === null) {
                $add('schedule', 'Maintenance window', 'fail', 'The schedule is enabled but the window dates are incomplete or invalid.');
            } elseif ($window['end']->isPast()) {
                $add('schedule', 'Maintenance window', 'fail', 'The scheduled window is entirely in the past.');
            } else {
                $add('schedule', 'Maintenance window', 'pass', 'Window is set and in the future.');
            }
        }

        $health = $this->healthService->run();
        $labels = [
            'app_url' => 'Uptime endpoint reachable',
            'database' => 'Database connection',
            'cache' => 'Cache connection',
            'storage' => 'Storage connection',
        ];
        foreach ($labels as $key => $label) {
            $check = $health['checks'][$key] ?? null;
            if ($check === null) {
                continue;
            }

            $add('health_'.$key, $label, $check['status'] === 'healthy' ? 'pass' : 'fail', (string) $check['message']);
        }

        $applicable = count($checks);
        $passed = count(array_filter($checks, fn ($c) => $c['status'] === 'pass'));
        $failed = count(array_filter($checks, fn ($c) => $c['status'] === 'fail'));
        $recommendations = $applicable - $passed - $failed;

        $score = (int) round(($passed / max(1, $applicable)) * 100);
        $level = match (true) {
            $failed === 0 && $score >= 90 => 'Ready',
            $score >= 70 => 'Nearly ready',
            $score >= 50 => 'Needs attention',
            default => 'Not ready',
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

    /**
     * @return array<int, array<string, mixed>>
     */
    private function checklist(): array
    {
        $settings = $this->maintenanceSettings();
        $preflight = $this->storedPreflight();

        $lastBackup = $this->lastBackupAt();
        $backupFresh = $lastBackup !== null && (time() - strtotime($lastBackup)) <= 86400;

        $lastNoticeAt = trim((string) (Setting::get('maintenance.notify.last_sent_at', '') ?? ''));
        $noticeFresh = $lastNoticeAt !== '' && (time() - strtotime($lastNoticeAt)) <= 7 * 86400;

        $pending = null;
        try {
            $connection = (string) config('queue.default', 'sync');
            $pending = Queue::connection($connection)->size();
        } catch (\Throwable) {
            $pending = null;
        }

        // Setting::get() caches defaults, so probe the table directly for
        // "has the visitor page ever been saved".
        try {
            $pageSaved = Setting::query()->where('key', 'maintenance.page.title')->exists();
        } catch (\Throwable) {
            $pageSaved = false;
        }

        $monitoringOk = false;
        if (is_array($preflight)) {
            foreach ($preflight['checks'] ?? [] as $check) {
                if (($check['key'] ?? '') === 'health_app_url' && ($check['status'] ?? '') === 'pass') {
                    $monitoringOk = true;
                }
            }
        }

        $item = fn (string $key, string $label, bool $complete, string $detail): array => [
            'key' => $key,
            'label' => $label,
            'status' => $complete ? 'complete' : 'pending',
            'detail' => $detail,
        ];

        return [
            $item('backup', 'Backup verified', $backupFresh,
                $backupFresh ? 'A registry backup ran in the last 24 hours.' : 'Create a backup before the window.'),
            $item('notified', 'Admins notified', $noticeFresh,
                $noticeFresh ? 'A maintenance notice went out in the last 7 days.' : 'No notice has been sent yet.'),
            $item('drained', 'Queue drained', $pending === 0,
                $pending === null ? 'Queue size could not be read.' : $pending.' job(s) waiting.'),
            $item('cache_plan', 'Cache plan ready', $settings['ops_clear_app_cache'] || $settings['ops_clear_config_cache'],
                'Cache clearing runs automatically when a scheduled window starts.'),
            $item('rollback', 'Rollback point created', $lastBackup !== null,
                $lastBackup !== null ? 'A registry backup exists for console restore.' : 'No backup file exists yet.'),
            $item('status_page', 'Status page prepared', $pageSaved,
                $pageSaved ? 'The visitor page copy has been reviewed and saved.' : 'Review and save the visitor page.'),
            $item('monitoring', 'Monitoring enabled', $monitoringOk,
                $monitoringOk ? 'The /up uptime endpoint answered on the last preflight.' : 'Run a preflight to confirm the uptime endpoint.'),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recentMaintenanceEvents(int $limit): array
    {
        try {
            if (! Schema::hasTable('audit_logs')) {
                return [];
            }

            return AuditLog::withoutGymScope()
                ->whereIn('event', self::MAINTENANCE_EVENT_KEYS)
                ->latest('created_at')
                ->limit($limit)
                ->get()
                ->map(function (AuditLog $log): array {
                    $meta = AdminSystemSettingsController::SYSTEM_EVENTS[$log->event]
                        ?? ['title' => Str::headline(str_replace('system.', '', (string) $log->event)), 'tone' => 'blue'];

                    return [
                        'id' => (int) $log->id,
                        'title' => $meta['title'],
                        'detail' => (string) ($log->user?->email ?? ''),
                        'severity' => match ($meta['tone']) {
                            'red' => 'danger',
                            'amber' => 'warning',
                            default => 'ok',
                        },
                        'createdAt' => $log->created_at?->toIso8601String(),
                    ];
                })
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Common timezones plus whatever is currently stored, validated
     * server-side against the full identifier list on save.
     *
     * @return array<int, string>
     */
    private function timezoneOptions(): array
    {
        $options = [
            'UTC',
            'Europe/London',
            'Europe/Paris',
            'Europe/Berlin',
            'Europe/Madrid',
            'America/New_York',
            'America/Chicago',
            'America/Denver',
            'America/Los_Angeles',
            'Asia/Dubai',
            'Asia/Karachi',
            'Asia/Kolkata',
            'Asia/Singapore',
            'Asia/Tokyo',
            'Australia/Sydney',
        ];

        $stored = (string) Setting::get('maintenance.schedule.timezone', 'UTC');
        if ($stored !== '' && ! in_array($stored, $options, true) && in_array($stored, timezone_identifiers_list(), true)) {
            array_unshift($options, $stored);
        }

        return $options;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $context
     */
    private function recordMaintenanceEvent(string $event, Request $request, array $context = []): void
    {
        try {
            AuditLog::logCustomEvent($event, null, null, array_merge($context, [
                'actor' => (string) ($request->user()?->email ?? ''),
            ]));
        } catch (\Throwable) {
            // Event recording must never block the underlying admin action.
        }
    }

    private function boolSetting(string $key, bool $default): bool
    {
        return filter_var(Setting::get($key, $default), FILTER_VALIDATE_BOOLEAN);
    }
}
