<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\LocaleResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * JSON endpoints and page payload for the React System Settings page
 * (Software Admin → Settings → System Settings).
 *
 * Extends AdminSettingsController to reuse its settings persistence helpers
 * (env writes, cache clearing, country/locale map parsing).
 */
class AdminSystemSettingsController extends AdminSettingsController
{
    use ReadsScalarQueryInput;

    public const TABS = [
        'general',
        'security',
        'localization',
        'email',
        'sms',
        'billing',
        'integrations',
        'maintenance',
        'advanced',
    ];

    /**
     * Events recorded from this page, keyed by audit event name.
     *
     * @var array<string, array{title: string, tone: string}>
     */
    public const SYSTEM_EVENTS = [
        'system.settings_updated' => ['title' => 'Settings updated', 'tone' => 'blue'],
        'system.maintenance_enabled' => ['title' => 'Maintenance mode enabled', 'tone' => 'amber'],
        'system.maintenance_disabled' => ['title' => 'Maintenance mode disabled', 'tone' => 'green'],
        'system.cache_cleared' => ['title' => 'Cache cleared', 'tone' => 'green'],
        'system.migrations_executed' => ['title' => 'Migrations executed', 'tone' => 'blue'],
        'system.soft_deletes_purged' => ['title' => 'Soft-deleted rows purged', 'tone' => 'red'],
        'system.security_settings_updated' => ['title' => 'Security settings updated', 'tone' => 'blue'],
        'system.security_scan_completed' => ['title' => 'Security scan completed', 'tone' => 'blue'],
        'system.lockdown_enabled' => ['title' => 'Emergency lockdown enabled', 'tone' => 'red'],
        'system.lockdown_disabled' => ['title' => 'Emergency lockdown disabled', 'tone' => 'green'],
        'system.read_only_enabled' => ['title' => 'Read-only mode enabled', 'tone' => 'amber'],
        'system.read_only_disabled' => ['title' => 'Read-only mode disabled', 'tone' => 'green'],
        'system.sessions_revoked' => ['title' => 'All sessions revoked', 'tone' => 'red'],
        'system.remembered_logins_cleared' => ['title' => 'Remembered sign-ins cleared', 'tone' => 'amber'],
        'system.password_reset_forced' => ['title' => 'Password reset forced for all users', 'tone' => 'red'],
        'system.compliance_updated' => ['title' => 'Compliance record updated', 'tone' => 'blue'],
        'system.alert_webhook_secret_rotated' => ['title' => 'Alert webhook secret rotated', 'tone' => 'amber'],
        'system.maintenance_settings_updated' => ['title' => 'Maintenance settings updated', 'tone' => 'blue'],
        'system.maintenance_schedule_updated' => ['title' => 'Maintenance schedule updated', 'tone' => 'blue'],
        'system.maintenance_window_started' => ['title' => 'Maintenance window started', 'tone' => 'amber'],
        'system.maintenance_window_completed' => ['title' => 'Maintenance window completed', 'tone' => 'green'],
        'system.maintenance_notice_sent' => ['title' => 'Maintenance notice sent', 'tone' => 'blue'],
        'system.maintenance_backup_created' => ['title' => 'Backup created', 'tone' => 'green'],
        'system.maintenance_preflight_completed' => ['title' => 'Preflight check completed', 'tone' => 'blue'],
        'system.maintenance_queue_paused' => ['title' => 'Queue workers paused', 'tone' => 'amber'],
        'system.maintenance_queue_resumed' => ['title' => 'Queue workers resumed', 'tone' => 'green'],
        'system.maintenance_bypass_rotated' => ['title' => 'Bypass token rotated', 'tone' => 'amber'],
        'system.maintenance_bypass_revoked' => ['title' => 'Bypass tokens revoked', 'tone' => 'red'],
        'system.localization_settings_updated' => ['title' => 'Localization settings updated', 'tone' => 'blue'],
        'system.language_added' => ['title' => 'New language added', 'tone' => 'green'],
        'system.language_updated' => ['title' => 'Language updated', 'tone' => 'blue'],
        'system.language_removed' => ['title' => 'Language deleted', 'tone' => 'red'],
        'system.translations_updated' => ['title' => 'Translations updated', 'tone' => 'blue'],
        'system.translations_imported' => ['title' => 'Translations imported', 'tone' => 'blue'],
        'system.translations_exported' => ['title' => 'Translation keys exported', 'tone' => 'blue'],
        'system.translations_synced' => ['title' => 'Translation sync completed', 'tone' => 'green'],
        'system.translation_cache_cleared' => ['title' => 'Translation cache cleared', 'tone' => 'amber'],
        'system.translation_keys_purged' => ['title' => 'Unused translation keys purged', 'tone' => 'red'],
        'system.email_settings_updated' => ['title' => 'Email settings updated', 'tone' => 'blue'],
        'system.email_smtp_tested' => ['title' => 'SMTP connection tested', 'tone' => 'blue'],
        'system.email_auth_checked' => ['title' => 'Email authentication checked', 'tone' => 'blue'],
        'system.email_service_disabled' => ['title' => 'Outgoing email disabled', 'tone' => 'red'],
        'system.email_service_enabled' => ['title' => 'Outgoing email enabled', 'tone' => 'green'],
        'system.email_logs_cleared' => ['title' => 'Email logs cleared', 'tone' => 'red'],
        'system.email_settings_reset' => ['title' => 'Email settings reset', 'tone' => 'amber'],
        'system.sms_settings_updated' => ['title' => 'SMS settings updated', 'tone' => 'blue'],
        'system.sms_connection_tested' => ['title' => 'Twilio connection tested', 'tone' => 'blue'],
        'system.sms_service_disabled' => ['title' => 'Outgoing SMS disabled', 'tone' => 'red'],
        'system.sms_service_enabled' => ['title' => 'Outgoing SMS enabled', 'tone' => 'green'],
        'system.sms_logs_cleared' => ['title' => 'SMS logs cleared', 'tone' => 'red'],
        'system.sms_templates_deleted' => ['title' => 'SMS templates deleted', 'tone' => 'red'],
        'system.sms_settings_reset' => ['title' => 'SMS settings reset', 'tone' => 'amber'],
        'system.billing_settings_updated' => ['title' => 'Billing settings updated', 'tone' => 'blue'],
        'system.billing_connection_tested' => ['title' => 'Stripe connection tested', 'tone' => 'blue'],
        'system.billing_service_disabled' => ['title' => 'Platform billing disabled', 'tone' => 'red'],
        'system.billing_service_enabled' => ['title' => 'Platform billing enabled', 'tone' => 'green'],
        'system.billing_failures_cleared' => ['title' => 'Payment failure log cleared', 'tone' => 'red'],
        'system.billing_settings_reset' => ['title' => 'Billing settings reset', 'tone' => 'amber'],
        'system.integration_settings_updated' => ['title' => 'Integration settings updated', 'tone' => 'blue'],
        'system.integration_tested' => ['title' => 'Integration connection tested', 'tone' => 'blue'],
        'system.integration_enabled' => ['title' => 'Integration enabled', 'tone' => 'green'],
        'system.integration_disabled' => ['title' => 'Integration disabled', 'tone' => 'amber'],
        'system.integrations_disabled_all' => ['title' => 'All integrations disabled', 'tone' => 'red'],
        'system.integration_cache_cleared' => ['title' => 'Integration cache cleared', 'tone' => 'amber'],
        'system.integration_tokens_revoked' => ['title' => 'All integration tokens revoked', 'tone' => 'red'],
        'system.integrations_reset' => ['title' => 'Integration settings reset', 'tone' => 'red'],
        'system.advanced_runtime_updated' => ['title' => 'Runtime settings updated', 'tone' => 'blue'],
        'system.advanced_flag_updated' => ['title' => 'Feature flag updated', 'tone' => 'blue'],
        'system.advanced_flags_disabled_all' => ['title' => 'All feature flags disabled', 'tone' => 'red'],
        'system.advanced_cache_cleared' => ['title' => 'Cache cleared', 'tone' => 'amber'],
        'system.advanced_cache_warmed' => ['title' => 'Cache warmed', 'tone' => 'green'],
        'system.advanced_jobs_updated' => ['title' => 'Job settings updated', 'tone' => 'blue'],
        'system.advanced_scheduler_ran' => ['title' => 'Scheduler run manually', 'tone' => 'blue'],
        'system.advanced_workers_restarted' => ['title' => 'Workers restarted', 'tone' => 'amber'],
        'system.advanced_failed_jobs_retried' => ['title' => 'Failed jobs retried', 'tone' => 'blue'],
        'system.advanced_failed_jobs_deleted' => ['title' => 'Failed job deleted', 'tone' => 'red'],
        'system.advanced_failed_jobs_purged' => ['title' => 'Failed jobs purged', 'tone' => 'red'],
        'system.advanced_backup_settings_updated' => ['title' => 'Backup settings updated', 'tone' => 'blue'],
        'system.advanced_backup_created' => ['title' => 'Backup completed', 'tone' => 'green'],
        'system.advanced_backup_deleted' => ['title' => 'Backup deleted', 'tone' => 'red'],
        'system.advanced_developer_updated' => ['title' => 'Developer settings updated', 'tone' => 'blue'],
        'system.advanced_governance_updated' => ['title' => 'Governance settings updated', 'tone' => 'blue'],
        'system.advanced_settings_exported' => ['title' => 'Settings exported', 'tone' => 'blue'],
        'system.advanced_settings_imported' => ['title' => 'Settings imported', 'tone' => 'amber'],
        'system.advanced_diagnostics_ran' => ['title' => 'Diagnostics run', 'tone' => 'blue'],
        'system.advanced_snapshot_downloaded' => ['title' => 'System snapshot downloaded', 'tone' => 'blue'],
        'system.advanced_settings_reset' => ['title' => 'Advanced settings reset', 'tone' => 'red'],
        'system.advanced_safe_mode_enabled' => ['title' => 'Safe Mode enabled', 'tone' => 'red'],
        'system.advanced_safe_mode_disabled' => ['title' => 'Safe Mode disabled', 'tone' => 'green'],
    ];

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        $tab = strtolower(trim($this->scalarInput($request, 'tab', 'general')));
        if (! in_array($tab, self::TABS, true)) {
            $tab = 'general';
        }

        $systemSettingsPayload = [
            'activeTab' => $tab,
            'environment' => app()->environment(),
            'isProduction' => app()->environment('production'),
            'settings' => $this->systemSettings(),
            'maintenance' => [
                'enabled' => (bool) config('app.soft_maintenance_mode', false),
            ],
            'overview' => $this->systemOverview(),
            'events' => $this->recentSystemEvents(4),
            'routes' => [
                'settingsIndex' => route('admin.settings.index'),
                'integrations' => route('admin.settings.integrations'),
                'updateSystem' => route('admin.settings.system.update'),
                'maintenance' => route('admin.settings.system.maintenance'),
                'clearCache' => route('admin.settings.system.cache.clear'),
                'runMigrations' => route('admin.settings.system.migrations.run'),
                'queueStatus' => route('admin.settings.system.queue-status'),
                'healthCheck' => route('admin.settings.system.health-check'),
                'events' => route('admin.settings.system.events'),
                'purgeSoftDeletes' => route('admin.settings.purge-soft-deletes'),
                'eventsIndex' => url('/super-admin/activity'),
                'loginAttempts' => route('admin.login-attempts.index'),
                'billing' => route('admin.billing.payments'),
                'syncQueue' => route('admin.cluster-sync-jobs.index'),
                'mailQueue' => route('admin.mail-queue.index'),
            ],
        ];

        if ($tab === 'security') {
            $systemSettingsPayload['security'] = app(AdminSecuritySettingsController::class)->payload($request);
        }

        if ($tab === 'maintenance') {
            $systemSettingsPayload['maintenanceTab'] = app(AdminMaintenanceSettingsController::class)->payload($request);
        }

        if ($tab === 'localization') {
            $systemSettingsPayload['localizationTab'] = app(AdminLocalizationSettingsController::class)->payload($request);
        }

        if ($tab === 'email') {
            $systemSettingsPayload['emailTab'] = app(AdminEmailSettingsController::class)->payload($request);
        }

        if ($tab === 'sms') {
            $systemSettingsPayload['smsTab'] = app(AdminSmsSettingsController::class)->payload($request);
        }

        if ($tab === 'billing') {
            $systemSettingsPayload['billingTab'] = app(AdminBillingSettingsController::class)->payload($request);
        }

        if ($tab === 'integrations') {
            $systemSettingsPayload['integrationsTab'] = app(AdminIntegrationSettingsController::class)->payload($request);
        }

        if ($tab === 'advanced') {
            $systemSettingsPayload['advancedTab'] = app(AdminAdvancedSettingsController::class)->payload($request);
        }

        return view('admin.settings.index', compact('systemSettingsPayload'));
    }

    /**
     * Save the General tab settings (JSON).
     */
    public function updateSystem(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'app_name' => 'required|string|max:255',
            'debug_mode' => 'required|boolean',
            'localization_ip_country_enabled' => 'required|boolean',
            'localization_accept_language_enabled' => 'required|boolean',
            'localization_country_locale_map_json' => 'nullable|string|max:65000',
        ]);

        try {
            $countryLocaleMap = $this->parseCountryLocaleMapJson(
                (string) ($validated['localization_country_locale_map_json'] ?? ''),
                app(LocaleResolver::class)
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => [
                    'localization_country_locale_map_json' => [$e->getMessage()],
                ],
            ], 422);
        }

        $debugMode = (bool) $validated['debug_mode'];

        Setting::set('app_name', trim((string) $validated['app_name']));
        Setting::set('debug_mode', $debugMode, 'boolean');
        $this->updateEnvFile('APP_DEBUG', $debugMode ? 'true' : 'false');

        Setting::set('localization.ip_country.enabled', (bool) $validated['localization_ip_country_enabled'], 'boolean');
        Setting::set('localization.accept_language.enabled', (bool) $validated['localization_accept_language_enabled'], 'boolean');
        Setting::set('localization.country_locale_map', $countryLocaleMap, 'json');

        $this->finalizeSettingsWrite();
        $this->recordSystemEvent('system.settings_updated', [
            'app_name' => trim((string) $validated['app_name']),
            'debug_mode' => $debugMode,
            'localization_ip_country_enabled' => (bool) $validated['localization_ip_country_enabled'],
            'localization_accept_language_enabled' => (bool) $validated['localization_accept_language_enabled'],
        ]);

        return response()->json([
            'message' => 'Settings saved. Changes take effect immediately.',
            'settings' => $this->systemSettings(),
            'overview' => $this->systemOverview(),
            'events' => $this->recentSystemEvents(4),
        ]);
    }

    /**
     * Enable or disable soft maintenance mode (JSON).
     */
    public function updateMaintenanceMode(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'enabled' => 'required|boolean',
        ]);

        $enabled = (bool) $validated['enabled'];

        app(\App\Services\MaintenanceModeService::class)->setEnabled($enabled);
        $this->clearCompiledViews();

        $this->recordSystemEvent($enabled ? 'system.maintenance_enabled' : 'system.maintenance_disabled');

        return response()->json([
            'message' => $enabled
                ? 'Maintenance mode is on. The public platform now shows the maintenance page.'
                : 'Maintenance mode is off. The public platform is available again.',
            'maintenance' => ['enabled' => $enabled],
            'events' => $this->recentSystemEvents(4),
        ]);
    }

    /**
     * Clear application and configuration caches (JSON).
     */
    public function clearSystemCache(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        Cache::flush();
        $this->clearConfigCacheFile();
        $this->clearCompiledViews();

        $this->recordSystemEvent('system.cache_cleared');

        return response()->json([
            'message' => 'Application and configuration caches cleared.',
            'events' => $this->recentSystemEvents(4),
        ]);
    }

    /**
     * Run outstanding database migrations (JSON).
     */
    public function runMigrations(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        try {
            Artisan::call('migrate', ['--force' => true]);
            $output = trim(Artisan::output());
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Migrations failed: '.$e->getMessage(),
            ], 500);
        }

        $this->recordSystemEvent('system.migrations_executed', [
            'output' => Str::limit($output, 2000),
        ]);

        return response()->json([
            'message' => 'Migrations finished.',
            'output' => Str::limit($output, 6000),
            'events' => $this->recentSystemEvents(4),
        ]);
    }

    /**
     * Queue worker/connection status (JSON).
     */
    public function queueStatus(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $connection = (string) config('queue.default', 'sync');
        $driver = (string) config("queue.connections.{$connection}.driver", $connection);
        $queueName = (string) config("queue.connections.{$connection}.queue", 'default');

        $pending = null;
        $pendingError = null;
        try {
            $pending = Queue::connection($connection)->size($queueName);
        } catch (\Throwable $e) {
            $pendingError = $e->getMessage();
        }

        $failed = null;
        try {
            if (Schema::hasTable('failed_jobs')) {
                $failed = (int) DB::table('failed_jobs')->count();
            }
        } catch (\Throwable) {
            $failed = null;
        }

        return response()->json([
            'connection' => $connection,
            'driver' => $driver,
            'queue' => $queueName,
            'pending' => $pending,
            'pendingError' => $pendingError,
            'failed' => $failed,
            'checkedAt' => now()->toIso8601String(),
        ]);
    }

    /**
     * Run live health checks against the app's own services (JSON).
     */
    public function healthCheck(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json(app(\App\Services\SystemHealthService::class)->run());
    }

    /**
     * Recent system events recorded from this page (JSON).
     */
    public function events(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $limit = max(1, min(20, (int) $request->query('limit', 4)));

        return response()->json([
            'events' => $this->recentSystemEvents($limit),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function systemSettings(): array
    {
        $localeResolver = app(LocaleResolver::class);

        return [
            'app_name' => (string) Setting::get('app_name', config('app.name')),
            'app_url' => (string) config('app.url'),
            'debug_mode' => filter_var(Setting::get('debug_mode', config('app.debug')), FILTER_VALIDATE_BOOLEAN),
            'localization_ip_country_enabled' => filter_var(
                Setting::get('localization.ip_country.enabled', config('localization.ip_country.enabled', true)),
                FILTER_VALIDATE_BOOLEAN
            ),
            'localization_accept_language_enabled' => filter_var(
                Setting::get('localization.accept_language.enabled', config('localization.accept_language.enabled', true)),
                FILTER_VALIDATE_BOOLEAN
            ),
            'localization_country_locale_map_json' => json_encode(
                $this->normalizeCountryLocaleMap(
                    Setting::get('localization.country_locale_map', config('localization.country_locale_map', [])),
                    $localeResolver
                ),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            ) ?: '{}',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function systemOverview(): array
    {
        return [
            'phpVersion' => PHP_VERSION,
            'laravelVersion' => app()->version(),
            'environment' => app()->environment(),
            'debugMode' => filter_var(Setting::get('debug_mode', config('app.debug')), FILTER_VALIDATE_BOOLEAN),
            'cacheDriver' => (string) config('cache.default', ''),
            'queueConnection' => (string) config('queue.default', ''),
            'storageDriver' => (string) config('filesystems.default', ''),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $data
     */
    private function recordSystemEvent(string $event, ?array $data = null): void
    {
        try {
            AuditLog::logCustomEvent($event, null, null, $data);
        } catch (\Throwable) {
            // Event recording must never block the underlying admin action.
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recentSystemEvents(int $limit): array
    {
        try {
            if (! Schema::hasTable('audit_logs')) {
                return [];
            }

            return AuditLog::withoutGymScope()
                ->whereIn('event', array_keys(self::SYSTEM_EVENTS))
                ->latest('created_at')
                ->limit($limit)
                ->get()
                ->map(function (AuditLog $log): array {
                    $meta = self::SYSTEM_EVENTS[$log->event] ?? ['title' => ucfirst((string) $log->event), 'tone' => 'blue'];

                    return [
                        'id' => (int) $log->id,
                        'event' => (string) $log->event,
                        'title' => $meta['title'],
                        'tone' => $meta['tone'],
                        'createdAt' => $log->created_at?->toIso8601String(),
                    ];
                })
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }
}
