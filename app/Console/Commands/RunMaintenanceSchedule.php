<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\MaintenanceModeService;
use App\Services\MaintenanceNotificationService;
use App\Services\SystemHealthService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Drives scheduled maintenance windows (System Settings → Maintenance).
 *
 * Runs every minute on the admin node. Sends the advance notice, enters
 * maintenance at the window start (running the enabled preparation steps),
 * and leaves maintenance at the window end.
 */
class RunMaintenanceSchedule extends Command
{
    protected $signature = 'maintenance:run-schedule';

    protected $description = 'Apply the scheduled maintenance window: notify, enter and leave maintenance mode.';

    public function __construct(
        private readonly MaintenanceModeService $maintenance,
        private readonly MaintenanceNotificationService $notifier,
        private readonly SystemHealthService $health,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $window = $this->maintenance->scheduleWindow();
        if ($window === null) {
            return self::SUCCESS;
        }

        $now = now()->toImmutable();
        $windowKey = $window['start']->toIso8601String();

        $this->maybeNotify($window, $windowKey, $now);
        $this->maybeStart($window, $windowKey, $now);
        $this->maybeFinish($window, $windowKey, $now);

        return self::SUCCESS;
    }

    /**
     * @param  array{start: \Carbon\CarbonImmutable, end: \Carbon\CarbonImmutable, timezone: string, recurrence: string}  $window
     */
    private function maybeNotify(array $window, string $windowKey, \Carbon\CarbonImmutable $now): void
    {
        $leadMinutes = max(0, min(10080, (int) Setting::get('maintenance.notify.lead_minutes', 30)));
        if ($leadMinutes === 0) {
            return;
        }

        $notifyFrom = $window['start']->subMinutes($leadMinutes);
        if ($now->lessThan($notifyFrom) || $now->greaterThanOrEqualTo($window['start'])) {
            return;
        }

        if ((string) Setting::get('maintenance.schedule.notified_for', '') === $windowKey) {
            return;
        }

        Setting::set('maintenance.schedule.notified_for', $windowKey);

        $result = $this->notifier->sendWindowNotice();
        if ($result['sent'] > 0) {
            $this->recordEvent('system.maintenance_notice_sent', [
                'recipients' => $result['sent'],
                'window_start' => $windowKey,
            ]);
        }

        $this->info("Advance notice sent to {$result['sent']} recipient(s).");
    }

    /**
     * @param  array{start: \Carbon\CarbonImmutable, end: \Carbon\CarbonImmutable, timezone: string, recurrence: string}  $window
     */
    private function maybeStart(array $window, string $windowKey, \Carbon\CarbonImmutable $now): void
    {
        if ($now->lessThan($window['start']) || $now->greaterThanOrEqualTo($window['end'])) {
            return;
        }

        if ((string) Setting::get('maintenance.schedule.started_for', '') === $windowKey) {
            return;
        }

        Setting::set('maintenance.schedule.started_for', $windowKey);

        $steps = $this->runPreparationSteps();

        $this->maintenance->setEnabled(true);
        Setting::set('maintenance.last_window_started_at', $now->toIso8601String());

        $this->recordEvent('system.maintenance_window_started', [
            'window_start' => $windowKey,
            'window_end' => $window['end']->toIso8601String(),
            'steps' => $steps,
        ]);

        $this->info('Maintenance window started; maintenance mode is on.');
    }

    /**
     * @param  array{start: \Carbon\CarbonImmutable, end: \Carbon\CarbonImmutable, timezone: string, recurrence: string}  $window
     */
    private function maybeFinish(array $window, string $windowKey, \Carbon\CarbonImmutable $now): void
    {
        if ($now->lessThan($window['end'])) {
            return;
        }

        // Only finalize windows this command actually started, so a manually
        // toggled maintenance mode is never switched off behind the admin's back.
        $started = (string) Setting::get('maintenance.schedule.started_for', '') === $windowKey;

        $autoDisable = filter_var(Setting::get('maintenance.schedule.auto_disable', true), FILTER_VALIDATE_BOOLEAN);

        if ($started && $autoDisable && $this->maintenance->isEnabled()) {
            $this->maintenance->setEnabled(false);
        }

        if ($this->boolSetting('maintenance.ops.pause_queue')) {
            Setting::set('maintenance.queue.paused', false, 'boolean');
        }

        $healthSummary = null;
        if ($started && $this->boolSetting('maintenance.ops.health_check_after')) {
            try {
                $result = $this->health->run();
                $failed = collect($result['checks'])->where('status', 'failed')->keys()->implode(', ');
                $healthSummary = $failed === '' ? 'all checks healthy' : 'failed: '.$failed;
            } catch (\Throwable $e) {
                $healthSummary = 'health check errored: '.$e->getMessage();
            }
        }

        if ($started) {
            Setting::set('maintenance.last_window_completed_at', $now->toIso8601String());
            $this->recordEvent('system.maintenance_window_completed', array_filter([
                'window_start' => $windowKey,
                'health' => $healthSummary,
            ]));
        }

        $this->advanceOrDisableSchedule($window);
        $this->info('Maintenance window finished.');
    }

    /**
     * Run the enabled preparation steps. Each is best effort: a failed step
     * is recorded but never blocks the window from starting.
     *
     * @return array<string, string>
     */
    private function runPreparationSteps(): array
    {
        $steps = [];

        if ($this->boolSetting('maintenance.ops.backup_before')) {
            $steps['backup'] = $this->attempt(function (): void {
                Artisan::call('cluster:backup-registry', ['--encrypt' => true]);
            });
        }

        if ($this->boolSetting('maintenance.ops.drain_queue')) {
            $steps['drain_queue'] = $this->attempt(function (): void {
                Artisan::call('queue:work', [
                    '--stop-when-empty' => true,
                    '--max-time' => 240,
                    '--tries' => 1,
                ]);
            });
        }

        if ($this->boolSetting('maintenance.ops.pause_queue')) {
            $steps['pause_queue'] = $this->attempt(function (): void {
                Setting::set('maintenance.queue.paused', true, 'boolean');
            });
        }

        if ($this->boolSetting('maintenance.ops.run_migrations')) {
            $steps['migrations'] = $this->attempt(function (): void {
                Artisan::call('migrate', ['--force' => true]);
            });
        }

        if ($this->boolSetting('maintenance.ops.clear_app_cache')) {
            $steps['clear_app_cache'] = $this->attempt(function (): void {
                Cache::flush();
            });
        }

        if ($this->boolSetting('maintenance.ops.clear_config_cache')) {
            $steps['clear_config_cache'] = $this->attempt(function (): void {
                Artisan::call('config:clear');
                Artisan::call('view:clear');
            });
        }

        return $steps;
    }

    private function attempt(callable $step): string
    {
        try {
            $step();

            return 'ok';
        } catch (\Throwable $e) {
            Log::warning('Maintenance preparation step failed', ['error' => $e->getMessage()]);

            return 'failed: '.$e->getMessage();
        }
    }

    /**
     * @param  array{start: \Carbon\CarbonImmutable, end: \Carbon\CarbonImmutable, timezone: string, recurrence: string}  $window
     */
    private function advanceOrDisableSchedule(array $window): void
    {
        $interval = match ($window['recurrence']) {
            'daily' => '1 day',
            'weekly' => '1 week',
            default => null,
        };

        if ($interval === null) {
            Setting::set('maintenance.schedule.enabled', false, 'boolean');

            return;
        }

        $start = $window['start']->setTimezone($window['timezone'])->add($interval);
        $end = $window['end']->setTimezone($window['timezone'])->add($interval);

        Setting::set('maintenance.schedule.start_date', $start->format('Y-m-d'));
        Setting::set('maintenance.schedule.start_time', $start->format('H:i'));
        Setting::set('maintenance.schedule.end_date', $end->format('Y-m-d'));
        Setting::set('maintenance.schedule.end_time', $end->format('H:i'));
    }

    private function boolSetting(string $key): bool
    {
        return filter_var(Setting::get($key, false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function recordEvent(string $event, array $data = []): void
    {
        try {
            AuditLog::logCustomEvent($event, null, null, $data);
        } catch (\Throwable) {
            // Event recording must never block the maintenance workflow.
        }
    }
}
