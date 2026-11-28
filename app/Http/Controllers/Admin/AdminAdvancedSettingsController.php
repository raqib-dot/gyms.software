<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditLog;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Services\ClusterContext;
use App\Services\SystemHealthService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * JSON endpoints and page payload for the Advanced tab of the React
 * System Settings page (Software Admin → Settings → System Settings).
 *
 * Every control on this tab maps to real backend behaviour:
 *  - Runtime toggles persist to the settings table (or the .env file for
 *    environment-managed keys) and are enforced by existing middleware
 *    (EnforcePlatformSecurityModes) or the scheduler (routes/console.php).
 *  - Queue and backup settings are read by the scheduled queue:work /
 *    cluster:backup-registry tasks, so saving here changes what actually runs.
 *  - Controls the platform cannot honour (Horizon, webhook replay, query
 *    cache, …) are reported in the `managed` block instead of being faked.
 */
class AdminAdvancedSettingsController extends AdminSettingsController
{
    public const RESET_PHRASE = 'RESET ADVANCED SETTINGS';

    public const DISABLE_FLAGS_PHRASE = 'DISABLE ALL FEATURE FLAGS';

    public const PURGE_FAILED_PHRASE = 'PURGE FAILED JOBS';

    public const SAFE_MODE_PHRASE = 'ENABLE SAFE MODE';

    public const SETTINGS_SCHEMA_VERSION = 1;

    public const LOG_LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];

    public const BACKOFF_STRATEGIES = ['fixed', 'linear', 'exponential'];

    /**
     * Named rate limiter modes for the browser-api limiter
     * (see AppServiceProvider::bootBrowserApiRateLimiter).
     *
     * @var array<string, int>
     */
    public const RATE_LIMITER_MODES = [
        'strict' => 60,
        'balanced' => 120,
        'relaxed' => 300,
    ];

    /**
     * Platform feature flags. Every entry is backed by an existing,
     * server-side enforced toggle — no flag here is cosmetic:
     *  - localization.* keys are read by LocaleResolver on every request.
     *  - queue_processing inverts maintenance.queue.paused, which the
     *    scheduled queue:work task honours (routes/console.php).
     *  - turnstile / stripe_billing surface environment-managed toggles
     *    owned by their own settings pages and are read-only here.
     *
     * @var array<string, array<string, mixed>>
     */
    public const FEATURE_FLAGS = [
        'ip_country_localization' => [
            'label' => 'IP Country Detection',
            'description' => 'Pick a language for new visitors from their IP country. Enforced by the locale resolver on every request.',
            'settingKey' => 'localization.ip_country.enabled',
            'configKey' => 'localization.ip_country.enabled',
            'configDefault' => true,
            'category' => 'Localization',
            'experimental' => false,
            'core' => false,
            'canToggle' => true,
            'managedBy' => null,
        ],
        'accept_language_localization' => [
            'label' => 'Browser Language Detection',
            'description' => 'Use the browser Accept-Language header to pick a language for new visitors.',
            'settingKey' => 'localization.accept_language.enabled',
            'configKey' => 'localization.accept_language.enabled',
            'configDefault' => true,
            'category' => 'Localization',
            'experimental' => false,
            'core' => false,
            'canToggle' => true,
            'managedBy' => null,
        ],
        'queue_processing' => [
            'label' => 'Background Queue Processing',
            'description' => 'The self-healing queue worker that runs every minute. Turning this off pauses email, launch and default queues.',
            'settingKey' => 'maintenance.queue.paused',
            'configKey' => null,
            'configDefault' => false,
            'category' => 'Automation',
            'experimental' => false,
            'core' => true,
            'canToggle' => true,
            'inverted' => true,
            'managedBy' => null,
        ],
        'turnstile_bot_protection' => [
            'label' => 'Turnstile Bot Protection',
            'description' => 'Cloudflare Turnstile on public forms. Managed from the Integrations page because it needs site keys.',
            'settingKey' => null,
            'configKey' => 'services.cloudflare_turnstile.enabled',
            'configDefault' => false,
            'category' => 'Security',
            'experimental' => false,
            'core' => false,
            'canToggle' => false,
            'managedBy' => 'Integrations page',
        ],
        'stripe_platform_billing' => [
            'label' => 'Stripe Platform Billing',
            'description' => 'Platform subscription billing through Stripe. Managed from the Billing tab because it needs API keys.',
            'settingKey' => null,
            'configKey' => 'services.stripe.billing_enabled',
            'configDefault' => false,
            'category' => 'Billing',
            'experimental' => false,
            'core' => false,
            'canToggle' => false,
            'managedBy' => 'Billing tab',
        ],
    ];

    /**
     * Settings this page owns, with the cast type used when writing and
     * the validation applied on import. Secrets are never part of this
     * list, so exports can never leak credentials.
     *
     * @var array<string, array{type: string, label: string}>
     */
    public const EXPORTABLE_SETTINGS = [
        'advanced.queue.job_timeout' => ['type' => 'integer', 'label' => 'Default job timeout'],
        'advanced.queue.retry_attempts' => ['type' => 'integer', 'label' => 'Retry attempts'],
        'advanced.queue.backoff_strategy' => ['type' => 'string', 'label' => 'Job backoff strategy'],
        'advanced.queue.auto_restart' => ['type' => 'boolean', 'label' => 'Auto-restart workers'],
        'advanced.backup.daily_enabled' => ['type' => 'boolean', 'label' => 'Daily backup'],
        'advanced.backup.time' => ['type' => 'string', 'label' => 'Backup time'],
        'advanced.backup.retention_days' => ['type' => 'integer', 'label' => 'Backup retention days'],
        'advanced.backup.encrypt' => ['type' => 'boolean', 'label' => 'Encrypt backups'],
        'security.api.rate_limit_enabled' => ['type' => 'boolean', 'label' => 'API rate limiter'],
        'security.api.rate_limit_per_minute' => ['type' => 'integer', 'label' => 'API requests per minute'],
        'security.audit.retention_days' => ['type' => 'integer', 'label' => 'Audit log retention days'],
        'localization.ip_country.enabled' => ['type' => 'boolean', 'label' => 'IP country detection'],
        'localization.accept_language.enabled' => ['type' => 'boolean', 'label' => 'Browser language detection'],
    ];

    /**
     * Keys removed by the Danger Zone reset. Environment-managed values
     * (APP_DEBUG, drivers) and other pages' settings are deliberately
     * excluded.
     *
     * @var array<int, string>
     */
    public const RESETTABLE_SETTING_KEYS = [
        'advanced.queue.job_timeout',
        'advanced.queue.retry_attempts',
        'advanced.queue.backoff_strategy',
        'advanced.queue.auto_restart',
        'advanced.backup.daily_enabled',
        'advanced.backup.time',
        'advanced.backup.retention_days',
        'advanced.backup.encrypt',
        'advanced.scheduler.heartbeat_at',
        'advanced.safe_mode.enabled',
        'advanced.safe_mode.reason',
        'advanced.safe_mode.enabled_at',
    ];

    // ------------------------------------------------------------------
    // Page payload
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public function payload(Request $request): array
    {
        return array_merge($this->freshState(), [
            'confirmPhrases' => [
                'reset' => self::RESET_PHRASE,
                'disableFlags' => self::DISABLE_FLAGS_PHRASE,
                'purgeFailed' => self::PURGE_FAILED_PHRASE,
                'safeMode' => self::SAFE_MODE_PHRASE,
            ],
            'routes' => [
                'state' => route('admin.settings.advanced.state'),
                'runtime' => route('admin.settings.advanced.runtime'),
                'flagToggle' => route('admin.settings.advanced.flags.toggle', ['flag' => '__KEY__']),
                'cacheClear' => route('admin.settings.advanced.cache.clear'),
                'cacheWarm' => route('admin.settings.advanced.cache.warm'),
                'jobs' => route('admin.settings.advanced.jobs'),
                'schedulerRun' => route('admin.settings.advanced.scheduler.run'),
                'workersRestart' => route('admin.settings.advanced.workers.restart'),
                'failedJobs' => route('admin.settings.advanced.failed-jobs'),
                'failedJobsRetry' => route('admin.settings.advanced.failed-jobs.retry'),
                'failedJobsDelete' => route('admin.settings.advanced.failed-jobs.delete'),
                'backups' => route('admin.settings.advanced.backups'),
                'backupsList' => route('admin.settings.advanced.backups.list'),
                'backupsRun' => route('admin.settings.advanced.backups.run'),
                'backupsDelete' => route('admin.settings.advanced.backups.delete'),
                'developer' => route('admin.settings.advanced.developer'),
                'governance' => route('admin.settings.advanced.governance'),
                'settingsExport' => route('admin.settings.advanced.settings-export'),
                'importPreview' => route('admin.settings.advanced.import.preview'),
                'importApply' => route('admin.settings.advanced.import.apply'),
                'diagnostics' => route('admin.settings.advanced.diagnostics'),
                'snapshot' => route('admin.settings.advanced.snapshot'),
                'environmentReport' => route('admin.settings.advanced.environment-report'),
                'dangerReset' => route('admin.settings.advanced.danger.reset'),
                'dangerDisableFlags' => route('admin.settings.advanced.danger.disable-flags'),
                'dangerPurgeFailed' => route('admin.settings.advanced.danger.purge-failed'),
                'dangerSafeMode' => route('admin.settings.advanced.danger.safe-mode'),
                'queueStatus' => route('admin.settings.system.queue-status'),
                'errorReports' => route('admin.reports.errors'),
                'complianceExport' => route('admin.settings.security.audit-export'),
                'serverNodes' => route('admin.servers.index'),
                'purgeSoftDeletes' => route('admin.settings.index'),
                'eventsIndex' => url('/super-admin/activity'),
            ],
        ]);
    }

    /**
     * Fresh tab state (JSON) — used to refresh without a page reload.
     */
    public function state(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json(['advancedTab' => $this->freshState()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function freshState(): array
    {
        return [
            'environment' => [
                'mode' => app()->environment(),
                'isProduction' => app()->environment('production'),
            ],
            'runtime' => $this->runtimeSettings(),
            'flags' => $this->flagsPayload(),
            'performance' => $this->performancePayload(),
            'jobs' => $this->jobsPayload(),
            'backups' => $this->backupsPayload(),
            'developer' => $this->developerPayload(),
            'governance' => [
                'auditRetentionDays' => max(30, min(3650, (int) Setting::get('security.audit.retention_days', 90))),
            ],
            'safeMode' => $this->safeModePayload(),
            'overview' => $this->overviewPayload(),
            'health' => $this->healthPayload(),
            'activity' => $this->recentAdvancedEvents(5),
            'resources' => $this->resourcesPayload(),
            'managed' => $this->managedStates(),
        ];
    }

    // ------------------------------------------------------------------
    // Runtime & environment
    // ------------------------------------------------------------------

    /**
     * Save the Platform Runtime & Environment card (JSON).
     */
    public function updateRuntime(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'debug_mode' => 'required|boolean',
            'read_only' => 'required|boolean',
            'log_level' => 'required|string|in:'.implode(',', self::LOG_LEVELS),
        ]);

        $debugMode = (bool) $validated['debug_mode'];
        $readOnly = (bool) $validated['read_only'];
        $logLevel = (string) $validated['log_level'];

        $previous = [
            'debug_mode' => filter_var(Setting::get('debug_mode', config('app.debug')), FILTER_VALIDATE_BOOLEAN),
            'read_only' => filter_var(Setting::get('security.emergency.read_only', false), FILTER_VALIDATE_BOOLEAN),
            'log_level' => $this->currentLogLevel(),
        ];

        Setting::set('debug_mode', $debugMode, 'boolean');
        $this->updateEnvFile('APP_DEBUG', $debugMode ? 'true' : 'false');

        Setting::set('security.emergency.read_only', $readOnly, 'boolean');

        $this->updateEnvFile('LOG_LEVEL', $logLevel);
        $channel = (string) config('logging.default', 'stack');
        config(["logging.channels.{$channel}.level" => $logLevel]);

        $this->finalizeSettingsWrite();

        $gymServers = '';
        if ($previous['read_only'] !== $readOnly) {
            // Gyms on other servers are only read-only once their server is
            // told. Debug mode and the log level stay on this server.
            $sync = $this->sendToGymServers('read_only', ['enabled' => $readOnly]);
            $note = $this->gymServersNote([$sync]);
            if ($note !== '') {
                $gymServers = ' Read-only mode is '.($readOnly ? 'on' : 'off').'.'.$note;
            }

            $this->recordAdvancedEvent($readOnly ? 'system.read_only_enabled' : 'system.read_only_disabled', [
                'gym_servers_failed' => $sync['failed_nodes'] ?? [],
            ]);
        }

        $this->recordAdvancedEvent('system.advanced_runtime_updated', [
            'previous' => $previous,
            'applied' => ['debug_mode' => $debugMode, 'read_only' => $readOnly, 'log_level' => $logLevel],
        ]);

        return response()->json([
            'message' => 'Runtime settings saved. Changes take effect immediately.'.$gymServers,
            'advancedTab' => $this->freshState(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function runtimeSettings(): array
    {
        return [
            'debugMode' => filter_var(Setting::get('debug_mode', config('app.debug')), FILTER_VALIDATE_BOOLEAN),
            'readOnly' => filter_var(Setting::get('security.emergency.read_only', false), FILTER_VALIDATE_BOOLEAN),
            'logLevel' => $this->currentLogLevel(),
            'logLevels' => self::LOG_LEVELS,
            'queueDriver' => (string) config('queue.default', ''),
            'cacheDriver' => (string) config('cache.default', ''),
            'sessionDriver' => (string) config('session.driver', ''),
        ];
    }

    private function currentLogLevel(): string
    {
        $channel = (string) config('logging.default', 'stack');
        $level = (string) config("logging.channels.{$channel}.level", 'debug');

        return in_array($level, self::LOG_LEVELS, true) ? $level : 'debug';
    }

    // ------------------------------------------------------------------
    // Feature flags
    // ------------------------------------------------------------------

    /**
     * Toggle one feature flag (JSON).
     */
    public function toggleFlag(Request $request, string $flag): JsonResponse
    {
        $this->authorizeAdmin($request);

        $definition = self::FEATURE_FLAGS[$flag] ?? null;
        if ($definition === null) {
            abort(404);
        }

        if (! $definition['canToggle']) {
            return response()->json([
                'message' => "This flag is managed from the {$definition['managedBy']}.",
            ], 422);
        }

        $validated = $request->validate(['enabled' => 'required|boolean']);
        $enabled = (bool) $validated['enabled'];

        $stored = ($definition['inverted'] ?? false) ? ! $enabled : $enabled;
        Setting::set($definition['settingKey'], $stored, 'boolean');

        $this->recordAdvancedEvent('system.advanced_flag_updated', [
            'flag' => $flag,
            'label' => $definition['label'],
            'enabled' => $enabled,
        ]);

        return response()->json([
            'message' => "{$definition['label']} ".($enabled ? 'enabled.' : 'disabled.'),
            'advancedTab' => $this->freshState(),
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function flagsPayload(): array
    {
        $rows = [];
        foreach (self::FEATURE_FLAGS as $key => $definition) {
            $rows[] = [
                'key' => $key,
                'label' => $definition['label'],
                'description' => $definition['description'],
                'category' => $definition['category'],
                'experimental' => $definition['experimental'],
                'core' => $definition['core'],
                'canToggle' => $definition['canToggle'],
                'managedBy' => $definition['managedBy'],
                'enabled' => $this->flagEnabled($definition),
                'lastChangedAt' => $definition['settingKey'] ? $this->settingUpdatedAtIso($definition['settingKey']) : null,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function flagEnabled(array $definition): bool
    {
        if ($definition['settingKey'] !== null) {
            $default = $definition['configKey'] !== null
                ? config($definition['configKey'], $definition['configDefault'])
                : $definition['configDefault'];
            $stored = filter_var(Setting::get($definition['settingKey'], $default), FILTER_VALIDATE_BOOLEAN);

            return ($definition['inverted'] ?? false) ? ! $stored : $stored;
        }

        return filter_var(config($definition['configKey'], $definition['configDefault']), FILTER_VALIDATE_BOOLEAN);
    }

    private function settingUpdatedAtIso(string $key): ?string
    {
        try {
            $row = Setting::query()->where('key', $key)->first(['updated_at']);

            return $row?->updated_at?->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    // ------------------------------------------------------------------
    // Performance & caching
    // ------------------------------------------------------------------

    /**
     * Clear selected caches (JSON).
     */
    public function clearCaches(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'scopes' => 'required|array|min:1',
            'scopes.*' => 'string|in:application,config,routes,views',
        ]);

        $scopes = array_values(array_unique($validated['scopes']));
        $cleared = [];

        foreach ($scopes as $scope) {
            switch ($scope) {
                case 'application':
                    Cache::flush();
                    $cleared[] = 'application cache';
                    break;
                case 'config':
                    $this->clearConfigCacheFile();
                    $cleared[] = 'configuration cache';
                    break;
                case 'routes':
                    $routesPath = app()->getCachedRoutesPath();
                    if (is_file($routesPath)) {
                        @unlink($routesPath);
                    }
                    $cleared[] = 'route cache';
                    break;
                case 'views':
                    $this->clearCompiledViews();
                    $cleared[] = 'compiled views';
                    break;
            }
        }

        $this->recordAdvancedEvent('system.advanced_cache_cleared', ['scopes' => $scopes]);

        return response()->json([
            'message' => 'Cleared: '.implode(', ', $cleared).'.',
            'advancedTab' => $this->freshState(),
        ]);
    }

    /**
     * Warm allowlisted caches (JSON): the settings cache and compiled views.
     * Route and config caching are not warmed from the web — routes use
     * closures (route:cache would fail) and config:cache belongs to deploys.
     */
    public function warmCaches(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $warmedSettings = 0;
        try {
            foreach (Setting::query()->pluck('key') as $key) {
                Setting::get((string) $key);
                $warmedSettings++;
            }
        } catch (\Throwable) {
            // A cold settings table is not fatal for warming views.
        }

        $viewsOk = true;
        try {
            Artisan::call('view:cache');
        } catch (\Throwable) {
            $viewsOk = false;
        }

        $this->recordAdvancedEvent('system.advanced_cache_warmed', [
            'settings_primed' => $warmedSettings,
            'views_compiled' => $viewsOk,
        ]);

        return response()->json([
            'message' => "Warmed the settings cache ({$warmedSettings} keys)".($viewsOk ? ' and precompiled Blade views.' : '. View compilation failed — check the logs.'),
            'advancedTab' => $this->freshState(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function performancePayload(): array
    {
        $manifestPath = public_path('build/manifest.json');
        $assetVersion = null;
        if (is_file($manifestPath)) {
            $assetVersion = [
                'hash' => substr((string) md5_file($manifestPath), 0, 12),
                'builtAt' => date(DATE_ATOM, (int) filemtime($manifestPath)),
            ];
        }

        $compiledViews = 0;
        try {
            $compiledPath = (string) config('view.compiled');
            if ($compiledPath !== '' && is_dir($compiledPath)) {
                $compiledViews = count(glob($compiledPath.'/*.php') ?: []);
            }
        } catch (\Throwable) {
            $compiledViews = 0;
        }

        return [
            'routeCacheEnabled' => app()->routesAreCached(),
            'configCacheEnabled' => app()->configurationIsCached(),
            'compiledViews' => $compiledViews,
            'assetVersion' => $assetVersion,
            'apiOrigins' => array_values(array_filter(array_map('strval', (array) config('csp.connect_origins', [])))),
        ];
    }

    // ------------------------------------------------------------------
    // Scheduler, jobs & automation
    // ------------------------------------------------------------------

    /**
     * Save the Scheduler, Jobs & Automation card (JSON). These settings
     * are read by the scheduled queue:work / queue:restart tasks in
     * routes/console.php, so they change what actually runs.
     */
    public function updateJobs(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'job_timeout' => 'required|integer|min:30|max:900',
            'retry_attempts' => 'required|integer|min:1|max:10',
            'backoff_strategy' => 'required|string|in:'.implode(',', self::BACKOFF_STRATEGIES),
            'auto_restart' => 'required|boolean',
        ]);

        Setting::set('advanced.queue.job_timeout', (int) $validated['job_timeout'], 'integer');
        Setting::set('advanced.queue.retry_attempts', (int) $validated['retry_attempts'], 'integer');
        Setting::set('advanced.queue.backoff_strategy', (string) $validated['backoff_strategy']);
        Setting::set('advanced.queue.auto_restart', (bool) $validated['auto_restart'], 'boolean');

        $this->recordAdvancedEvent('system.advanced_jobs_updated', $validated);

        return response()->json([
            'message' => 'Job settings saved. The scheduled worker picks them up within a minute.',
            'advancedTab' => $this->freshState(),
        ]);
    }

    /**
     * Run every due scheduled task now through the real scheduler (JSON).
     */
    public function runScheduler(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $startedAt = now();
        try {
            Artisan::call('schedule:run');
            $output = trim(Artisan::output());
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Scheduler run failed: '.$e->getMessage()], 500);
        }

        $ranTasks = preg_match_all('/(RUNNING|DONE|Running scheduled command|Running scheduled job)/i', $output);

        $this->recordAdvancedEvent('system.advanced_scheduler_ran', [
            'output' => Str::limit($output, 2000),
        ]);

        return response()->json([
            'message' => $output === '' || str_contains($output, 'No scheduled commands are ready to run')
                ? 'Scheduler ran — no tasks were due at this minute.'
                : 'Scheduler ran the tasks that were due.',
            'startedAt' => $startedAt->toIso8601String(),
            'completedAt' => now()->toIso8601String(),
            'tasksRan' => (int) $ranTasks,
            'output' => Str::limit($output, 6000),
            'advancedTab' => $this->freshState(),
        ]);
    }

    /**
     * Signal queue workers to restart after their current job (JSON).
     */
    public function restartWorkers(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        try {
            Artisan::call('queue:restart');
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Worker restart failed: '.$e->getMessage()], 500);
        }

        $this->recordAdvancedEvent('system.advanced_workers_restarted');

        return response()->json([
            'message' => 'Restart signal sent. Every worker finishes its current job, exits, and is restarted by the scheduler within a minute.',
            'advancedTab' => $this->freshState(),
        ]);
    }

    /**
     * Unresolved failed jobs with redacted payloads (JSON).
     */
    public function failedJobs(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        if (! Schema::hasTable('failed_jobs')) {
            return response()->json(['jobs' => [], 'total' => 0]);
        }

        $rows = DB::table('failed_jobs')
            ->orderByDesc('failed_at')
            ->limit(50)
            ->get(['id', 'uuid', 'connection', 'queue', 'payload', 'exception', 'failed_at']);

        $jobs = $rows->map(function ($row): array {
            $displayName = 'Unknown job';
            $attempts = null;
            try {
                $payload = json_decode((string) $row->payload, true);
                $displayName = (string) ($payload['displayName'] ?? $payload['job'] ?? 'Unknown job');
                $attempts = isset($payload['attempts']) ? (int) $payload['attempts'] : null;
            } catch (\Throwable) {
                // Keep the redacted default — payloads may contain personal data.
            }

            $exception = (string) $row->exception;
            $firstLine = trim(strtok($exception, "\n") ?: '');

            return [
                'id' => (int) $row->id,
                'uuid' => (string) $row->uuid,
                'connection' => (string) $row->connection,
                'queue' => (string) $row->queue,
                'name' => $displayName,
                'attempts' => $attempts,
                'error' => Str::limit($firstLine, 260),
                'failedAt' => $row->failed_at ? date(DATE_ATOM, strtotime((string) $row->failed_at)) : null,
            ];
        })->values()->all();

        return response()->json([
            'jobs' => $jobs,
            'total' => (int) DB::table('failed_jobs')->count(),
        ]);
    }

    /**
     * Retry one or every failed job (JSON).
     */
    public function retryFailedJobs(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'uuid' => 'nullable|string|uuid',
            'all' => 'nullable|boolean',
        ]);

        $retryAll = (bool) ($validated['all'] ?? false);
        $uuid = (string) ($validated['uuid'] ?? '');

        if (! $retryAll && $uuid === '') {
            return response()->json(['message' => 'Choose a failed job to retry.'], 422);
        }

        try {
            Artisan::call('queue:retry', $retryAll ? ['id' => ['all']] : ['id' => [$uuid]]);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Retry failed: '.$e->getMessage()], 500);
        }

        $this->recordAdvancedEvent('system.advanced_failed_jobs_retried', [
            'scope' => $retryAll ? 'all' : $uuid,
        ]);

        return response()->json([
            'message' => $retryAll
                ? 'Every failed job was pushed back onto its queue.'
                : 'The job was pushed back onto its queue.',
            'advancedTab' => $this->freshState(),
        ]);
    }

    /**
     * Delete a single failed job (JSON).
     */
    public function deleteFailedJob(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate(['uuid' => 'required|string|uuid']);

        try {
            Artisan::call('queue:forget', ['id' => $validated['uuid']]);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Delete failed: '.$e->getMessage()], 500);
        }

        $this->recordAdvancedEvent('system.advanced_failed_jobs_deleted', ['uuid' => $validated['uuid']]);

        return response()->json([
            'message' => 'The failed job was deleted.',
            'advancedTab' => $this->freshState(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function jobsPayload(): array
    {
        $heartbeatAt = null;
        $heartbeatAgeSeconds = null;
        try {
            $raw = (string) Setting::get('advanced.scheduler.heartbeat_at', '');
            if ($raw !== '') {
                $heartbeatAt = $raw;
                $heartbeatAgeSeconds = max(0, now()->timestamp - strtotime($raw));
            }
        } catch (\Throwable) {
            $heartbeatAt = null;
        }

        $schedulerStatus = 'not_configured';
        if ($heartbeatAgeSeconds !== null) {
            $schedulerStatus = $heartbeatAgeSeconds <= 180 ? 'running' : ($heartbeatAgeSeconds <= 900 ? 'delayed' : 'failed');
        }

        $paused = filter_var(Setting::get('maintenance.queue.paused', false), FILTER_VALIDATE_BOOLEAN);

        $failed = null;
        try {
            if (Schema::hasTable('failed_jobs')) {
                $failed = (int) DB::table('failed_jobs')->count();
            }
        } catch (\Throwable) {
            $failed = null;
        }

        $pending = null;
        try {
            $connection = (string) config('queue.default', 'sync');
            $pending = Queue::connection($connection)->size((string) config("queue.connections.{$connection}.queue", 'default'));
        } catch (\Throwable) {
            $pending = null;
        }

        return [
            'schedulerStatus' => $schedulerStatus,
            'heartbeatAt' => $heartbeatAt,
            'workers' => [
                'active' => $paused ? 0 : 1,
                'paused' => $paused,
                'mode' => 'Scheduled worker (every minute)',
            ],
            'failedJobs' => $failed,
            'pendingJobs' => $pending,
            'scheduledTasks' => $this->scheduledTaskSummary(),
            'settings' => [
                'job_timeout' => (int) Setting::get('advanced.queue.job_timeout', 60),
                'retry_attempts' => (int) Setting::get('advanced.queue.retry_attempts', 5),
                'backoff_strategy' => (string) Setting::get('advanced.queue.backoff_strategy', 'fixed'),
                'auto_restart' => filter_var(Setting::get('advanced.queue.auto_restart', true), FILTER_VALIDATE_BOOLEAN),
            ],
        ];
    }

    /**
     * Introspect the real scheduler (routes/console.php) for the task list.
     *
     * @return array{count: int, tasks: array<int, array{name: string, expression: string}>}|null
     */
    private function scheduledTaskSummary(): ?array
    {
        static $summary = false;
        if ($summary !== false) {
            return $summary;
        }

        try {
            app(ConsoleKernel::class)->bootstrap();
            $events = app(Schedule::class)->events();

            $tasks = [];
            foreach ($events as $event) {
                $name = trim((string) ($event->description ?: $event->getSummaryForDisplay()));
                $tasks[] = [
                    'name' => $name !== '' ? $name : 'Scheduled task',
                    'expression' => (string) $event->expression,
                ];
            }

            return $summary = ['count' => count($tasks), 'tasks' => $tasks];
        } catch (\Throwable) {
            return $summary = null;
        }
    }

    // ------------------------------------------------------------------
    // Backups & retention
    // ------------------------------------------------------------------

    /**
     * Save the Backups & Retention card (JSON). Read by the scheduled
     * cluster:backup-registry task and the retention prune task.
     */
    public function updateBackups(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'daily_enabled' => 'required|boolean',
            'time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'retention_days' => 'required|integer|min:7|max:365',
            'encrypt' => 'required|boolean',
        ]);

        Setting::set('advanced.backup.daily_enabled', (bool) $validated['daily_enabled'], 'boolean');
        Setting::set('advanced.backup.time', (string) $validated['time']);
        Setting::set('advanced.backup.retention_days', (int) $validated['retention_days'], 'integer');
        Setting::set('advanced.backup.encrypt', (bool) $validated['encrypt'], 'boolean');

        $this->recordAdvancedEvent('system.advanced_backup_settings_updated', $validated);

        return response()->json([
            'message' => 'Backup settings saved. The nightly schedule uses them from tonight.',
            'advancedTab' => $this->freshState(),
        ]);
    }

    /**
     * Run a registry backup now (JSON).
     */
    public function runBackup(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $encrypt = filter_var(Setting::get('advanced.backup.encrypt', true), FILTER_VALIDATE_BOOLEAN);

        try {
            $exit = Artisan::call('cluster:backup-registry', $encrypt ? ['--encrypt' => true] : []);
            $output = trim(Artisan::output());
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Backup failed: '.$e->getMessage()], 500);
        }

        if ($exit !== 0) {
            return response()->json(['message' => 'Backup failed: '.Str::limit($output, 500)], 500);
        }

        $last = $this->lastBackup();
        $this->recordAdvancedEvent('system.advanced_backup_created', [
            'encrypted' => $encrypt,
            'size_bytes' => $last['sizeBytes'] ?? null,
        ]);

        return response()->json([
            'message' => 'Backup completed'.(isset($last['sizeBytes']) ? ' ('.$this->formatBytes((int) $last['sizeBytes']).').' : '.'),
            'advancedTab' => $this->freshState(),
        ]);
    }

    /**
     * List backup files on disk (JSON).
     */
    public function listBackups(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json(['backups' => $this->backupFiles()]);
    }

    /**
     * Delete one backup file (JSON).
     */
    public function deleteBackup(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'file' => ['required', 'string', 'regex:/^cluster-registry-\d{8}-\d{6}\.(enc|json)$/'],
        ]);

        $path = $this->backupDirectory().DIRECTORY_SEPARATOR.$validated['file'];
        if (! is_file($path)) {
            return response()->json(['message' => 'That backup no longer exists.'], 404);
        }

        @unlink($path);
        $this->recordAdvancedEvent('system.advanced_backup_deleted', ['file' => $validated['file']]);

        return response()->json([
            'message' => 'Backup deleted.',
            'backups' => $this->backupFiles(),
            'advancedTab' => $this->freshState(),
        ]);
    }

    private function backupDirectory(): string
    {
        return storage_path('app'.DIRECTORY_SEPARATOR.'cluster'.DIRECTORY_SEPARATOR.'registry-backups');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function backupFiles(): array
    {
        $directory = $this->backupDirectory();
        if (! is_dir($directory)) {
            return [];
        }

        $files = array_merge(
            glob($directory.DIRECTORY_SEPARATOR.'cluster-registry-*.enc') ?: [],
            glob($directory.DIRECTORY_SEPARATOR.'cluster-registry-*.json') ?: []
        );
        $rows = [];
        foreach ($files as $file) {
            $rows[] = [
                'file' => basename($file),
                'sizeBytes' => (int) filesize($file),
                'size' => $this->formatBytes((int) filesize($file)),
                'encrypted' => str_ends_with($file, '.enc'),
                'createdAt' => date(DATE_ATOM, (int) filemtime($file)),
            ];
        }

        usort($rows, fn (array $a, array $b): int => strcmp($b['createdAt'], $a['createdAt']));

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lastBackup(): ?array
    {
        $files = $this->backupFiles();

        return $files[0] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private function backupsPayload(): array
    {
        return [
            'settings' => [
                'daily_enabled' => filter_var(Setting::get('advanced.backup.daily_enabled', true), FILTER_VALIDATE_BOOLEAN),
                'time' => (string) Setting::get('advanced.backup.time', '02:10'),
                'retention_days' => (int) Setting::get('advanced.backup.retention_days', 30),
                'encrypt' => filter_var(Setting::get('advanced.backup.encrypt', true), FILTER_VALIDATE_BOOLEAN),
            ],
            'storage' => 'Local server storage',
            'timezone' => (string) config('app.timezone', 'UTC'),
            'last' => $this->lastBackup(),
            'count' => count($this->backupFiles()),
        ];
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 1).' GB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1).' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 1).' KB';
        }

        return $bytes.' B';
    }

    // ------------------------------------------------------------------
    // Developer & API tools
    // ------------------------------------------------------------------

    /**
     * Save the Developer & API Tools card (JSON). The rate limiter values
     * are enforced by the browser-api limiter (AppServiceProvider).
     */
    public function updateDeveloper(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'rate_limiter_enabled' => 'required|boolean',
            'rate_limiter_mode' => 'required|string|in:strict,balanced,relaxed,custom',
            'rate_limit_per_minute' => 'required_if:rate_limiter_mode,custom|nullable|integer|min:10|max:1000',
        ]);

        $mode = (string) $validated['rate_limiter_mode'];
        $perMinute = $mode === 'custom'
            ? (int) $validated['rate_limit_per_minute']
            : self::RATE_LIMITER_MODES[$mode];

        Setting::set('security.api.rate_limit_enabled', (bool) $validated['rate_limiter_enabled'], 'boolean');
        Setting::set('security.api.rate_limit_per_minute', $perMinute, 'integer');

        $this->recordAdvancedEvent('system.advanced_developer_updated', [
            'rate_limiter_enabled' => (bool) $validated['rate_limiter_enabled'],
            'mode' => $mode,
            'per_minute' => $perMinute,
        ]);

        return response()->json([
            'message' => 'Developer settings saved. The API rate limiter uses the new limit immediately.',
            'advancedTab' => $this->freshState(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function developerPayload(): array
    {
        $perMinute = max(10, min(1000, (int) Setting::get('security.api.rate_limit_per_minute', 120)));
        $mode = array_search($perMinute, self::RATE_LIMITER_MODES, true) ?: 'custom';

        return [
            'rateLimiter' => [
                'enabled' => filter_var(Setting::get('security.api.rate_limit_enabled', true), FILTER_VALIDATE_BOOLEAN),
                'mode' => $mode,
                'perMinute' => $perMinute,
                'modes' => self::RATE_LIMITER_MODES,
            ],
            'apiOrigins' => array_values(array_filter(array_map('strval', (array) config('csp.connect_origins', [])))),
        ];
    }

    /**
     * Safe environment report (JSON) — approved metadata only, no secrets.
     */
    public function environmentReport(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json(['report' => $this->safeEnvironmentReport()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function safeEnvironmentReport(): array
    {
        $manifestPath = public_path('build/manifest.json');

        return [
            'environment' => app()->environment(),
            'phpVersion' => PHP_VERSION,
            'laravelVersion' => app()->version(),
            'queueDriver' => (string) config('queue.default', ''),
            'cacheDriver' => (string) config('cache.default', ''),
            'sessionDriver' => (string) config('session.driver', ''),
            'storageDriver' => (string) config('filesystems.default', ''),
            'logChannel' => (string) config('logging.default', ''),
            'logLevel' => $this->currentLogLevel(),
            'clusterRole' => app(ClusterContext::class)->isAdmin() ? 'admin' : 'client',
            'buildVersion' => is_file($manifestPath) ? substr((string) md5_file($manifestPath), 0, 12) : null,
            'buildAt' => is_file($manifestPath) ? date(DATE_ATOM, (int) filemtime($manifestPath)) : null,
            'configCached' => app()->configurationIsCached(),
            'routesCached' => app()->routesAreCached(),
            'debug' => filter_var(Setting::get('debug_mode', config('app.debug')), FILTER_VALIDATE_BOOLEAN),
            'timezone' => (string) config('app.timezone', 'UTC'),
            'extensions' => array_values(array_intersect(
                ['pdo_mysql', 'redis', 'gd', 'intl', 'zip', 'curl', 'openssl', 'mbstring', 'bcmath'],
                get_loaded_extensions()
            )),
        ];
    }

    // ------------------------------------------------------------------
    // Data governance
    // ------------------------------------------------------------------

    /**
     * Save the Data Governance card (JSON). The retention value is read
     * by the weekly audit-log prune task in routes/console.php.
     */
    public function updateGovernance(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'audit_retention_days' => 'required|integer|min:30|max:3650',
        ]);

        Setting::set('security.audit.retention_days', (int) $validated['audit_retention_days'], 'integer');

        $this->recordAdvancedEvent('system.advanced_governance_updated', $validated);

        return response()->json([
            'message' => 'Governance settings saved. The weekly prune keeps audit logs for '.$validated['audit_retention_days'].' days.',
            'advancedTab' => $this->freshState(),
        ]);
    }

    // ------------------------------------------------------------------
    // Import / export & utilities
    // ------------------------------------------------------------------

    /**
     * Download the advanced settings as JSON (no secrets).
     */
    public function exportSettings(Request $request)
    {
        $this->authorizeAdmin($request);

        $settings = [];
        foreach (self::EXPORTABLE_SETTINGS as $key => $definition) {
            $settings[$key] = [
                'value' => $this->exportValue($key, $definition['type']),
                'type' => $definition['type'],
            ];
        }

        $document = [
            'schema_version' => self::SETTINGS_SCHEMA_VERSION,
            'application' => (string) config('app.name'),
            'laravel_version' => app()->version(),
            'exported_at' => now()->toIso8601String(),
            'settings' => $settings,
        ];

        $this->recordAdvancedEvent('system.advanced_settings_exported', ['keys' => count($settings)]);

        return response()->json($document)
            ->header('Content-Disposition', 'attachment; filename="advanced-settings-'.now()->format('Ymd-His').'.json"');
    }

    private function exportValue(string $key, string $type): mixed
    {
        $value = Setting::get($key, $this->settingDefault($key));

        return match ($type) {
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'integer' => (int) $value,
            default => (string) $value,
        };
    }

    private function settingDefault(string $key): mixed
    {
        return match ($key) {
            'advanced.queue.job_timeout' => 60,
            'advanced.queue.retry_attempts' => 5,
            'advanced.queue.backoff_strategy' => 'fixed',
            'advanced.queue.auto_restart' => true,
            'advanced.backup.daily_enabled' => true,
            'advanced.backup.time' => '02:10',
            'advanced.backup.retention_days' => 30,
            'advanced.backup.encrypt' => true,
            'security.api.rate_limit_enabled' => true,
            'security.api.rate_limit_per_minute' => 120,
            'security.audit.retention_days' => 90,
            'localization.ip_country.enabled' => config('localization.ip_country.enabled', true),
            'localization.accept_language.enabled' => config('localization.accept_language.enabled', true),
            default => null,
        };
    }

    /**
     * Dry-run preview of a settings import (JSON).
     */
    public function importPreview(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        [$error, $incoming] = $this->parseImportDocument($request);
        if ($error !== null) {
            return $error;
        }

        return response()->json(['preview' => $this->classifyImport($incoming)]);
    }

    /**
     * Apply a previously previewed settings import (JSON).
     */
    public function importApply(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        [$error, $incoming] = $this->parseImportDocument($request);
        if ($error !== null) {
            return $error;
        }

        $classified = $this->classifyImport($incoming);
        if (count($classified['invalid']) > 0) {
            return response()->json([
                'message' => 'The import contains invalid values. Fix them and preview again.',
                'preview' => $classified,
            ], 422);
        }

        $toApply = array_merge($classified['added'], $classified['changed']);

        $previous = [];
        DB::transaction(function () use ($toApply, &$previous): void {
            foreach ($toApply as $row) {
                $key = $row['key'];
                $type = self::EXPORTABLE_SETTINGS[$key]['type'];
                $previous[$key] = $this->exportValue($key, $type);
                Setting::set($key, $row['incoming'], $type);
            }
        });

        $this->recordAdvancedEvent('system.advanced_settings_imported', [
            'previous' => $previous,
            'applied' => array_column($toApply, 'incoming', 'key'),
        ]);

        return response()->json([
            'message' => count($toApply).' setting(s) imported. Unchanged and unknown keys were skipped.',
            'advancedTab' => $this->freshState(),
        ]);
    }

    /**
     * @return array{0: JsonResponse|null, 1: array<string, mixed>}
     */
    private function parseImportDocument(Request $request): array
    {
        $validated = $request->validate([
            'document' => 'required|string|max:65000',
        ]);

        try {
            $decoded = json_decode($validated['document'], true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return [response()->json([
                'message' => 'The file is not valid JSON.',
                'errors' => ['document' => ['The file is not valid JSON.']],
            ], 422), []];
        }

        if (! is_array($decoded) || (int) ($decoded['schema_version'] ?? 0) !== self::SETTINGS_SCHEMA_VERSION) {
            return [response()->json([
                'message' => 'Unsupported settings file — expected schema version '.self::SETTINGS_SCHEMA_VERSION.'.',
                'errors' => ['document' => ['Unsupported schema version.']],
            ], 422), []];
        }

        $settings = is_array($decoded['settings'] ?? null) ? $decoded['settings'] : [];

        return [null, $settings];
    }

    /**
     * @param  array<string, mixed>  $incoming
     * @return array{added: array<int, mixed>, changed: array<int, mixed>, unchanged: array<int, mixed>, invalid: array<int, mixed>, unknown: array<int, string>}
     */
    private function classifyImport(array $incoming): array
    {
        $result = ['added' => [], 'changed' => [], 'unchanged' => [], 'invalid' => [], 'unknown' => []];

        foreach ($incoming as $key => $entry) {
            if (! array_key_exists($key, self::EXPORTABLE_SETTINGS)) {
                $result['unknown'][] = (string) $key;

                continue;
            }

            $definition = self::EXPORTABLE_SETTINGS[$key];
            $value = is_array($entry) && array_key_exists('value', $entry) ? $entry['value'] : $entry;

            $validationError = $this->validateImportValue($key, $definition['type'], $value);
            if ($validationError !== null) {
                $result['invalid'][] = ['key' => $key, 'label' => $definition['label'], 'error' => $validationError];

                continue;
            }

            $normalised = match ($definition['type']) {
                'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                'integer' => (int) $value,
                default => (string) $value,
            };

            $current = $this->exportValue($key, $definition['type']);
            $row = ['key' => $key, 'label' => $definition['label'], 'current' => $current, 'incoming' => $normalised];

            if ($current === $normalised) {
                $result['unchanged'][] = $row;
            } else {
                $exists = true;
                try {
                    $exists = Setting::query()->where('key', $key)->exists();
                } catch (\Throwable) {
                    $exists = true;
                }
                $result[$exists ? 'changed' : 'added'][] = $row;
            }
        }

        return $result;
    }

    private function validateImportValue(string $key, string $type, mixed $value): ?string
    {
        if ($type === 'boolean') {
            return is_bool($value) || in_array($value, [0, 1, '0', '1', 'true', 'false'], true)
                ? null
                : 'Expected true or false.';
        }

        if ($type === 'integer') {
            if (! is_numeric($value)) {
                return 'Expected a number.';
            }
            $int = (int) $value;

            return match ($key) {
                'advanced.queue.job_timeout' => ($int >= 30 && $int <= 900) ? null : 'Must be 30–900 seconds.',
                'advanced.queue.retry_attempts' => ($int >= 1 && $int <= 10) ? null : 'Must be 1–10.',
                'advanced.backup.retention_days' => ($int >= 7 && $int <= 365) ? null : 'Must be 7–365 days.',
                'security.api.rate_limit_per_minute' => ($int >= 10 && $int <= 1000) ? null : 'Must be 10–1000.',
                'security.audit.retention_days' => ($int >= 30 && $int <= 3650) ? null : 'Must be 30–3650 days.',
                default => null,
            };
        }

        $string = is_scalar($value) ? (string) $value : null;
        if ($string === null) {
            return 'Expected a text value.';
        }

        return match ($key) {
            'advanced.queue.backoff_strategy' => in_array($string, self::BACKOFF_STRATEGIES, true) ? null : 'Unknown backoff strategy.',
            'advanced.backup.time' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $string) ? null : 'Expected a HH:MM time.',
            default => strlen($string) <= 255 ? null : 'Value is too long.',
        };
    }

    /**
     * Run the allowlisted diagnostics suite (JSON).
     */
    public function runDiagnostics(Request $request, SystemHealthService $healthService): JsonResponse
    {
        $this->authorizeAdmin($request);

        $checks = [];

        $core = $healthService->run();
        $labels = [
            'app_url' => 'Application URL',
            'database' => 'Database',
            'cache' => 'Cache',
            'queue' => 'Queue',
            'storage' => 'Storage',
        ];
        foreach ($core['checks'] ?? [] as $key => $check) {
            $checks[] = [
                'key' => $key,
                'label' => $labels[$key] ?? ucfirst((string) $key),
                'status' => ($check['status'] ?? '') === 'healthy' ? 'pass' : 'fail',
                'message' => (string) ($check['message'] ?? ''),
            ];
        }

        foreach ($this->advancedChecks() as $check) {
            $checks[] = $check;
        }

        $this->recordAdvancedEvent('system.advanced_diagnostics_ran', [
            'passed' => count(array_filter($checks, fn (array $c): bool => $c['status'] === 'pass')),
            'total' => count($checks),
        ]);

        return response()->json([
            'checks' => $checks,
            'ranAt' => now()->toIso8601String(),
            'advancedTab' => $this->freshState(),
        ]);
    }

    /**
     * Download a redacted troubleshooting snapshot (JSON, no secrets).
     */
    public function downloadSnapshot(Request $request, SystemHealthService $healthService): mixed
    {
        $this->authorizeAdmin($request);

        $health = [];
        try {
            foreach ($healthService->run()['checks'] ?? [] as $key => $check) {
                $health[$key] = (string) ($check['status'] ?? 'unknown');
            }
        } catch (\Throwable) {
            $health = [];
        }

        $snapshot = [
            'generated_at' => now()->toIso8601String(),
            'environment' => $this->safeEnvironmentReport(),
            'scheduler' => [
                'status' => $this->jobsPayload()['schedulerStatus'],
                'heartbeat_at' => $this->jobsPayload()['heartbeatAt'],
            ],
            'queue' => [
                'pending' => $this->jobsPayload()['pendingJobs'],
                'failed' => $this->jobsPayload()['failedJobs'],
                'paused' => filter_var(Setting::get('maintenance.queue.paused', false), FILTER_VALIDATE_BOOLEAN),
            ],
            'backups' => [
                'last' => $this->lastBackup(),
                'count' => count($this->backupFiles()),
            ],
            'resources' => $this->resourcesPayload()['local'],
            'health_checks' => $health,
            'safe_mode' => $this->safeModePayload(),
        ];

        $this->recordAdvancedEvent('system.advanced_snapshot_downloaded');

        return response()->json($snapshot)
            ->header('Content-Disposition', 'attachment; filename="system-snapshot-'.now()->format('Ymd-His').'.json"');
    }

    // ------------------------------------------------------------------
    // Danger zone
    // ------------------------------------------------------------------

    /**
     * Reset every advanced setting to its default (JSON).
     */
    public function dangerReset(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        if ($error = $this->requireConfirmPhrase($request, self::RESET_PHRASE)) {
            return $error;
        }

        $previous = [];
        foreach (self::RESETTABLE_SETTING_KEYS as $key) {
            try {
                if (Setting::query()->where('key', $key)->exists()) {
                    $previous[$key] = Setting::get($key);
                }
            } catch (\Throwable) {
                // Snapshot best effort — the reset still proceeds.
            }
            Setting::forget($key);
        }

        $this->finalizeSettingsWrite();
        $this->recordAdvancedEvent('system.advanced_settings_reset', ['previous' => $previous]);

        $state = $this->freshState();
        $this->forgetAdvancedSettingCache();

        return response()->json([
            'message' => count($previous).' advanced setting(s) were reset to defaults. Environment-managed values were not touched.',
            'advancedTab' => $state,
        ]);
    }

    /**
     * Disable every non-core, toggleable feature flag (JSON).
     */
    public function dangerDisableFlags(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        if ($error = $this->requireConfirmPhrase($request, self::DISABLE_FLAGS_PHRASE)) {
            return $error;
        }

        $snapshot = [];
        $disabled = [];
        foreach (self::FEATURE_FLAGS as $key => $definition) {
            if (! $definition['canToggle'] || $definition['core'] || $definition['settingKey'] === null) {
                continue;
            }

            $snapshot[$key] = $this->flagEnabled($definition);
            $stored = ($definition['inverted'] ?? false) ? true : false;
            Setting::set($definition['settingKey'], $stored, 'boolean');
            $disabled[] = $key;
        }

        $this->recordAdvancedEvent('system.advanced_flags_disabled_all', [
            'previous' => $snapshot,
            'disabled' => $disabled,
        ]);

        return response()->json([
            'message' => count($disabled).' feature flag(s) disabled. Core flags (queue processing) and flags managed on other pages were left alone.',
            'advancedTab' => $this->freshState(),
        ]);
    }

    /**
     * Permanently delete failed jobs (JSON).
     */
    public function dangerPurgeFailed(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        if ($error = $this->requireConfirmPhrase($request, self::PURGE_FAILED_PHRASE)) {
            return $error;
        }

        $validated = $request->validate([
            'older_than_days' => 'nullable|integer|min:0|max:365',
        ]);

        if (! Schema::hasTable('failed_jobs')) {
            return response()->json(['message' => 'There is no failed-jobs table on this installation.'], 422);
        }

        $query = DB::table('failed_jobs');
        $olderThan = (int) ($validated['older_than_days'] ?? 0);
        if ($olderThan > 0) {
            $query->where('failed_at', '<', now()->subDays($olderThan));
        }

        $count = (int) $query->count();
        $query->delete();

        $this->recordAdvancedEvent('system.advanced_failed_jobs_purged', [
            'purged' => $count,
            'older_than_days' => $olderThan,
        ]);

        return response()->json([
            'message' => $count.' failed job(s) permanently deleted. Their audit history is kept.',
            'advancedTab' => $this->freshState(),
        ]);
    }

    /**
     * Enter or exit Emergency Safe Mode (JSON). Safe Mode pauses
     * non-essential scheduled automation (routes/console.php honours the
     * flag) while keeping admin access, health checks and backups running.
     * It is distinct from Maintenance Mode, which hides the public site.
     */
    public function dangerSafeMode(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'enabled' => 'required|boolean',
            'reason' => 'nullable|string|max:500',
        ]);

        $enabled = (bool) $validated['enabled'];

        if ($enabled && ($error = $this->requireConfirmPhrase($request, self::SAFE_MODE_PHRASE))) {
            return $error;
        }

        $lock = Cache::lock('advanced-safe-mode-transition', 15);
        if (! $lock->get()) {
            return response()->json(['message' => 'Another Safe Mode change is already in progress. Try again in a moment.'], 409);
        }

        try {
            $currently = filter_var(Setting::get('advanced.safe_mode.enabled', false), FILTER_VALIDATE_BOOLEAN);
            if ($currently === $enabled) {
                return response()->json([
                    'message' => $enabled ? 'Safe Mode is already on.' : 'Safe Mode is already off.',
                    'advancedTab' => $this->freshState(),
                ]);
            }

            Setting::set('advanced.safe_mode.enabled', $enabled, 'boolean');
            Setting::set('advanced.safe_mode.reason', trim((string) ($validated['reason'] ?? '')));
            Setting::set('advanced.safe_mode.enabled_at', $enabled ? now()->toIso8601String() : '');

            $this->recordAdvancedEvent(
                $enabled ? 'system.advanced_safe_mode_enabled' : 'system.advanced_safe_mode_disabled',
                ['reason' => trim((string) ($validated['reason'] ?? ''))]
            );

            $exitChecks = null;
            if (! $enabled) {
                try {
                    $exitChecks = app(SystemHealthService::class)->run();
                } catch (\Throwable) {
                    $exitChecks = null;
                }
            }

            return response()->json([
                'message' => $enabled
                    ? 'Safe Mode is on. Non-essential automation is paused; admin access, health checks and backups keep running.'
                    : 'Safe Mode is off. All scheduled automation resumes on its normal schedule.',
                'exitChecks' => $exitChecks,
                'advancedTab' => $this->freshState(),
            ]);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function safeModePayload(): array
    {
        return [
            'enabled' => filter_var(Setting::get('advanced.safe_mode.enabled', false), FILTER_VALIDATE_BOOLEAN),
            'reason' => (string) Setting::get('advanced.safe_mode.reason', ''),
            'enabledAt' => (string) Setting::get('advanced.safe_mode.enabled_at', '') ?: null,
            'pausedTasks' => [
                'Reach automations',
                'Stock level checks',
                'Waitlist promotions',
                'Dormant member marking',
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Overview, health, activity, resources
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function overviewPayload(): array
    {
        $flags = $this->flagsPayload();
        $enabled = count(array_filter($flags, fn (array $flag): bool => $flag['enabled']));

        $jobs = $this->jobsPayload();

        return [
            'featureFlags' => [
                'total' => count($flags),
                'enabled' => $enabled,
                'disabled' => count($flags) - $enabled,
            ],
            'scheduledTasks' => $jobs['scheduledTasks'],
            'cacheHitRate' => $this->cacheHitRate(),
            'workers' => $jobs['workers'],
            'failedJobs' => $jobs['failedJobs'],
            'errorAlerts' => $this->recentLogErrorCount(),
        ];
    }

    /**
     * Redis keyspace hit rate when Redis backs the cache; null otherwise.
     *
     * @return array{ratePct: float, hits: int, misses: int}|null
     */
    private function cacheHitRate(): ?array
    {
        try {
            if ((string) config('cache.default') !== 'redis') {
                return null;
            }

            $connection = (string) config('cache.stores.redis.connection', 'cache');
            $info = \Illuminate\Support\Facades\Redis::connection($connection)->command('INFO', ['stats']);
            $hits = (int) ($info['keyspace_hits'] ?? ($info['Stats']['keyspace_hits'] ?? 0));
            $misses = (int) ($info['keyspace_misses'] ?? ($info['Stats']['keyspace_misses'] ?? 0));
            if ($hits + $misses === 0) {
                return null;
            }

            return [
                'ratePct' => round($hits / ($hits + $misses) * 100, 1),
                'hits' => $hits,
                'misses' => $misses,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Count ERROR lines near the end of the newest Laravel log file.
     */
    private function recentLogErrorCount(): ?int
    {
        try {
            $files = glob(storage_path('logs').DIRECTORY_SEPARATOR.'*.log') ?: [];
            if ($files === []) {
                return 0;
            }

            usort($files, fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
            $newest = $files[0];
            $size = (int) filesize($newest);
            $handle = fopen($newest, 'rb');
            if ($handle === false) {
                return null;
            }

            $window = 262144;
            if ($size > $window) {
                fseek($handle, $size - $window);
            }
            $tail = (string) stream_get_contents($handle);
            fclose($handle);

            return (int) preg_match_all('/\.\bERROR\b:/', $tail);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Weighted health score from real checks. Weights favour the checks
     * that indicate real outage risk: scheduler (20), backups (20),
     * database (15), queue (15), cache (15), storage (10), audit logs (5).
     *
     * @return array<string, mixed>
     */
    private function healthPayload(): array
    {
        $checks = [];
        $score = 0.0;
        $totalWeight = 0;

        foreach ($this->advancedChecks() as $check) {
            $weight = $check['weight'];
            $totalWeight += $weight;
            $score += match ($check['status']) {
                'pass' => $weight,
                'warn' => $weight * 0.5,
                default => 0,
            };
            $checks[] = $check;
        }

        $scorePct = $totalWeight > 0 ? (int) round($score / $totalWeight * 100) : 0;
        $level = $scorePct >= 90 ? 'Excellent' : ($scorePct >= 75 ? 'Good' : ($scorePct >= 50 ? 'Fair' : 'Poor'));

        return [
            'score' => $scorePct,
            'level' => $level,
            'checks' => $checks,
        ];
    }

    /**
     * The advanced health checks with weights and human explanations.
     *
     * @return array<int, array{key: string, label: string, status: string, message: string, weight: int}>
     */
    private function advancedChecks(): array
    {
        $checks = [];

        $jobs = $this->jobsPayload();

        $checks[] = [
            'key' => 'scheduler',
            'label' => 'Scheduler',
            'status' => match ($jobs['schedulerStatus']) {
                'running' => 'pass',
                'delayed' => 'warn',
                'not_configured' => 'warn',
                default => 'fail',
            },
            'message' => match ($jobs['schedulerStatus']) {
                'running' => 'Heartbeat within the last 3 minutes.',
                'delayed' => 'Heartbeat is late — the cron may be stalled.',
                'not_configured' => 'No heartbeat recorded yet. Make sure schedule:run is on the server cron.',
                default => 'No heartbeat for over 15 minutes.',
            },
            'weight' => 20,
        ];

        $failed = (int) ($jobs['failedJobs'] ?? 0);
        $checks[] = [
            'key' => 'workers',
            'label' => 'Workers',
            'status' => $jobs['workers']['paused'] ? 'warn' : ($failed > 50 ? 'fail' : ($failed > 0 ? 'warn' : 'pass')),
            'message' => $jobs['workers']['paused']
                ? 'Queue processing is paused from settings.'
                : ($failed > 0 ? "{$failed} unresolved failed job(s)." : 'Scheduled worker active, no failed jobs.'),
            'weight' => 15,
        ];

        $cacheOk = true;
        try {
            $probe = 'advanced-health-'.Str::random(8);
            Cache::put($probe, 'ok', 10);
            $cacheOk = Cache::pull($probe) === 'ok';
        } catch (\Throwable) {
            $cacheOk = false;
        }
        $checks[] = [
            'key' => 'cache',
            'label' => 'Cache',
            'status' => $cacheOk ? 'pass' : 'fail',
            'message' => $cacheOk ? 'Read/write round-trip succeeded on '.config('cache.default').'.' : 'Cache read/write failed.',
            'weight' => 15,
        ];

        $last = $this->lastBackup();
        $backupStatus = 'warn';
        $backupMessage = 'No backups recorded yet.';
        if ($last !== null) {
            $ageHours = (now()->timestamp - strtotime((string) $last['createdAt'])) / 3600;
            if ($ageHours <= 36) {
                $backupStatus = 'pass';
                $backupMessage = 'Last backup '.round($ageHours).'h ago ('.$last['size'].').';
            } elseif ($ageHours <= 96) {
                $backupStatus = 'warn';
                $backupMessage = 'Last backup is '.round($ageHours).'h old.';
            } else {
                $backupStatus = 'fail';
                $backupMessage = 'Last backup is over 4 days old.';
            }
        }
        if (! filter_var(Setting::get('advanced.backup.daily_enabled', true), FILTER_VALIDATE_BOOLEAN)) {
            $backupStatus = $backupStatus === 'fail' ? 'fail' : 'warn';
            $backupMessage .= ' Daily backups are switched off.';
        }
        $checks[] = [
            'key' => 'backups',
            'label' => 'Backups',
            'status' => $backupStatus,
            'message' => trim($backupMessage),
            'weight' => 20,
        ];

        $dbOk = true;
        $dbMessage = 'Connection responding.';
        try {
            DB::select('select 1');
        } catch (\Throwable $e) {
            $dbOk = false;
            $dbMessage = 'Database query failed.';
        }
        $checks[] = [
            'key' => 'database',
            'label' => 'Database',
            'status' => $dbOk ? 'pass' : 'fail',
            'message' => $dbMessage,
            'weight' => 15,
        ];

        $disk = $this->diskUsage();
        $checks[] = [
            'key' => 'storage',
            'label' => 'Storage',
            'status' => $disk === null ? 'warn' : ($disk['usedPct'] >= 95 ? 'fail' : ($disk['usedPct'] >= 85 ? 'warn' : 'pass')),
            'message' => $disk === null
                ? 'Disk usage is not measurable on this server.'
                : $disk['usedPct'].'% of disk used, '.$this->formatBytes($disk['freeBytes']).' free.',
            'weight' => 10,
        ];

        $auditOk = false;
        try {
            $auditOk = Schema::hasTable('audit_logs');
        } catch (\Throwable) {
            $auditOk = false;
        }
        $retention = (int) Setting::get('security.audit.retention_days', 90);
        $checks[] = [
            'key' => 'audit',
            'label' => 'Audit Logs',
            'status' => $auditOk ? 'pass' : 'fail',
            'message' => $auditOk ? "Recording, pruned after {$retention} days." : 'Audit log table is unavailable.',
            'weight' => 5,
        ];

        return $checks;
    }

    /**
     * @return array{usedPct: int, freeBytes: int, totalBytes: int}|null
     */
    private function diskUsage(): ?array
    {
        try {
            $free = disk_free_space(base_path());
            $total = disk_total_space(base_path());
            if ($free === false || $total === false || $total <= 0) {
                return null;
            }

            return [
                'usedPct' => (int) round(($total - $free) / $total * 100),
                'freeBytes' => (int) $free,
                'totalBytes' => (int) $total,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function resourcesPayload(): array
    {
        $disk = $this->diskUsage();
        $memory = $this->memoryUsage();
        $cpu = $this->cpuLoad();

        $manifestPath = public_path('build/manifest.json');

        $jobs = $this->jobsPayload();

        $nodes = [];
        try {
            if (Schema::hasTable('server_nodes')) {
                $nodes = ServerNode::query()
                    ->orderByDesc('is_admin_node')
                    ->get()
                    ->map(function (ServerNode $node): array {
                        $stats = (array) ($node->stats ?? []);

                        return [
                            'id' => (int) $node->id,
                            'name' => (string) $node->name,
                            'isAdmin' => (bool) $node->is_admin_node,
                            'online' => (bool) $node->is_online,
                            'cpuPct' => isset($stats['cpu_percent']) ? (float) $stats['cpu_percent'] : null,
                            'memUsedMb' => isset($stats['mem_used_mb']) ? (float) $stats['mem_used_mb'] : null,
                            'memTotalMb' => isset($stats['mem_total_mb']) ? (float) $stats['mem_total_mb'] : null,
                            'diskFreeGb' => isset($stats['disk_free_gb']) ? (float) $stats['disk_free_gb'] : null,
                            'lastHeartbeatAt' => $node->last_heartbeat_at?->toIso8601String(),
                        ];
                    })
                    ->values()
                    ->all();
            }
        } catch (\Throwable) {
            $nodes = [];
        }

        return [
            'local' => [
                'cpuPct' => $cpu,
                'memoryPct' => $memory,
                'diskPct' => $disk['usedPct'] ?? null,
                'diskFree' => $disk !== null ? $this->formatBytes($disk['freeBytes']) : null,
                'queuePending' => $jobs['pendingJobs'],
                'queueFailed' => $jobs['failedJobs'],
                'lastDeployAt' => is_file($manifestPath) ? date(DATE_ATOM, (int) filemtime($manifestPath)) : null,
            ],
            'nodes' => $nodes,
        ];
    }

    private function memoryUsage(): ?float
    {
        try {
            if (! is_readable('/proc/meminfo')) {
                return null;
            }

            $raw = (string) file_get_contents('/proc/meminfo');
            if (! preg_match('/MemTotal:\s+(\d+)/', $raw, $total) || ! preg_match('/MemAvailable:\s+(\d+)/', $raw, $available)) {
                return null;
            }

            $totalKb = (float) $total[1];
            if ($totalKb <= 0) {
                return null;
            }

            return round((1 - ((float) $available[1] / $totalKb)) * 100, 1);
        } catch (\Throwable) {
            return null;
        }
    }

    private function cpuLoad(): ?float
    {
        try {
            if (! function_exists('sys_getloadavg')) {
                return null;
            }

            $load = sys_getloadavg();
            if (! is_array($load) || ! isset($load[0])) {
                return null;
            }

            $cores = 1;
            if (is_readable('/proc/cpuinfo')) {
                $cores = max(1, (int) preg_match_all('/^processor/m', (string) file_get_contents('/proc/cpuinfo')));
            }

            return round(min(100, $load[0] / $cores * 100), 1);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Controls the platform cannot honour, stated instead of faked.
     *
     * @return array<string, string>
     */
    private function managedStates(): array
    {
        return [
            'environmentMode' => 'Managed by server environment (.env APP_ENV). Changing it needs a deployment.',
            'drivers' => 'Queue, cache and session drivers are managed by the server environment and need a deployment plus worker restart.',
            'compression' => 'Response compression is handled by the web server / CDN in front of the application.',
            'queryCache' => 'There is no query-result cache layer on this installation.',
            'assetRebuild' => 'Frontend assets are rebuilt by the deployment pipeline (npm run build). They cannot be rebuilt from the browser.',
            'backupStorage' => 'Backups are written to local server storage. Off-site providers are not configured.',
            'backupUploads' => 'Backups cover the platform registry (settings, nodes, gyms). Tenant uploads are not included.',
            'backupRestore' => 'Restores run from the server console (cluster:restore-registry) to protect against accidental overwrites.',
            'webhookReplay' => 'There is no stored webhook event log to replay. Provider webhooks are verified and processed once.',
            'sandboxMode' => 'Provider sandboxes are controlled per integration with test credentials, not by a global switch.',
            'apiRequestLogging' => 'Full API request logging is not configured. Errors are captured in the application log.',
            'devTokens' => 'There is no personal developer-token system. Cluster node API tokens are rotated from the Server Nodes page.',
            'horizon' => 'Laravel Horizon is not installed.',
            'personalDataExport' => 'A dedicated GDPR export workflow is not configured on this installation.',
            'anonymisation' => 'Automatic anonymisation of former members is not configured. Deletion requests are handled manually.',
            'softDeleteRetention' => 'Soft-deleted rows are kept until purged manually from the General tab.',
            'corsOrigins' => 'Allowed browser origins are managed by the server security configuration (CSP), not editable at runtime.',
        ];
    }

    // ------------------------------------------------------------------
    // Shared helpers
    // ------------------------------------------------------------------

    private function requireConfirmPhrase(Request $request, string $expected): ?JsonResponse
    {
        $validated = $request->validate([
            'confirm_phrase' => 'required|string|max:60',
        ]);

        if (strtoupper(trim((string) $validated['confirm_phrase'])) !== $expected) {
            return response()->json([
                'message' => "Type {$expected} exactly to confirm this action.",
                'errors' => ['confirm_phrase' => ["Type {$expected} exactly to confirm."]],
            ], 422);
        }

        return null;
    }

    /**
     * Purge cached defaults for the keys this page manages so the next
     * request re-reads them (Setting::get caches misses for an hour).
     */
    private function forgetAdvancedSettingCache(): void
    {
        foreach (self::RESETTABLE_SETTING_KEYS as $key) {
            Cache::forget('setting.'.$key);
        }
    }

    /**
     * @param  array<string, mixed>|null  $data
     */
    private function recordAdvancedEvent(string $event, ?array $data = null): void
    {
        try {
            AuditLog::logCustomEvent($event, null, null, $data);
        } catch (\Throwable) {
            // Event recording must never block the underlying admin action.
        }
    }

    /**
     * Recent audit events recorded from this tab.
     *
     * @return array<int, array<string, mixed>>
     */
    private function recentAdvancedEvents(int $limit): array
    {
        try {
            if (! Schema::hasTable('audit_logs')) {
                return [];
            }

            $eventKeys = array_keys(array_filter(
                AdminSystemSettingsController::SYSTEM_EVENTS,
                fn (string $key): bool => str_starts_with($key, 'system.advanced_')
                    || in_array($key, ['system.read_only_enabled', 'system.read_only_disabled'], true),
                ARRAY_FILTER_USE_KEY
            ));

            return AuditLog::withoutGymScope()
                ->whereIn('event', $eventKeys)
                ->latest('created_at')
                ->limit($limit)
                ->get()
                ->map(function (AuditLog $log): array {
                    $meta = AdminSystemSettingsController::SYSTEM_EVENTS[$log->event]
                        ?? ['title' => ucfirst((string) $log->event), 'tone' => 'blue'];
                    $values = (array) ($log->new_values ?? []);

                    $detail = '';
                    if (isset($values['label'])) {
                        $detail = (string) $values['label'].(isset($values['enabled']) ? ($values['enabled'] ? ' enabled' : ' disabled') : '');
                    } elseif (isset($values['scopes']) && is_array($values['scopes'])) {
                        $detail = implode(', ', array_map('strval', $values['scopes']));
                    } elseif (isset($values['purged'])) {
                        $detail = $values['purged'].' job(s)';
                    } elseif (isset($values['reason']) && $values['reason'] !== '') {
                        $detail = Str::limit((string) $values['reason'], 60);
                    }

                    return [
                        'id' => (int) $log->id,
                        'event' => (string) $log->event,
                        'title' => $meta['title'],
                        'tone' => $meta['tone'],
                        'detail' => $detail,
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
