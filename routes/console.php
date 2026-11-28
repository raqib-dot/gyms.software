<?php

use App\Jobs\CheckStockLevels;
use App\Jobs\MarkDormantMembers;
use App\Jobs\ProcessBilling;
use App\Jobs\ProcessReachAutomationsJob;
use App\Jobs\ProcessWaitlistPromotions;
use App\Jobs\ResumeDuePausedMemberships;
use App\Models\Gym;
use App\Services\ClusterContext;
use App\Services\Offline\OfflineMode;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('member-photos:migrate-to-private {--dry-run : Show what would change without moving files}', function () {
    $dryRun = (bool) $this->option('dry-run');

    $public = Storage::disk('public');
    $private = Storage::disk('local');

    $migrated = 0;
    $skipped = 0;

    $paths = $public->allFiles('member-photos');
    sort($paths);

    foreach ($paths as $path) {
        $path = ltrim((string) $path, '/');

        if ($path === '') {
            $skipped++;

            continue;
        }

        // If it's already on the private disk, skip.
        if ($private->exists($path)) {
            $skipped++;

            continue;
        }

        $this->line(sprintf('[%s] %s -> private:%s', $dryRun ? 'dry-run' : 'move', $path, $path));

        if ($dryRun) {
            $migrated++;

            continue;
        }

        $stream = $public->readStream($path);
        if ($stream === false) {
            throw new RuntimeException("Failed to read public member photo: {$path}");
        }

        $private->put($path, $stream);
        if (is_resource($stream)) {
            fclose($stream);
        }

        $public->delete($path);

        $migrated++;
    }

    $this->info("Done. migrated={$migrated} skipped={$skipped}");
})->purpose('Move existing member-photos from the public disk to private storage and delete the public copies.');

Artisan::command('gym-media:migrate-to-private {--dry-run : Show what would change without moving files}', function () {
    $dryRun = (bool) $this->option('dry-run');

    $public = Storage::disk('public');
    $private = Storage::disk('local');

    $migrated = 0;
    $skipped = 0;

    $paths = $public->allFiles('gyms');
    sort($paths);

    foreach ($paths as $path) {
        $path = ltrim((string) $path, '/');

        if ($path === '') {
            $skipped++;

            continue;
        }

        // If it's already on the private disk, skip.
        if ($private->exists($path)) {
            $skipped++;

            continue;
        }

        $this->line(sprintf('[%s] %s -> private:%s', $dryRun ? 'dry-run' : 'move', $path, $path));

        if ($dryRun) {
            $migrated++;

            continue;
        }

        $stream = $public->readStream($path);
        if ($stream === false) {
            throw new RuntimeException("Failed to read public gym media: {$path}");
        }

        $private->put($path, $stream);
        if (is_resource($stream)) {
            fclose($stream);
        }

        $public->delete($path);

        $migrated++;
    }

    $this->info("Done. migrated={$migrated} skipped={$skipped}");
})->purpose('Move existing gyms/* media from the public disk to private storage and delete the public copies.');

/*
|--------------------------------------------------------------------------
| Tenant schema provisioning (MySQL multi-db)
|--------------------------------------------------------------------------
|
| These commands create a per-gym (or per-network) MySQL schema and run
| tenant migrations located under database/migrations/tenant.
|
*/

/**
 * Resolve tenant schema name for a gym.
 */
$resolveTenantSchemaName = function (Gym $gym): string {
    $network = $gym->gymNetwork;
    if ($network && $network->share_dataset) {
        return $network->tenant_database ?: ('net_'.str_replace('-', '', (string) $network->uuid));
    }

    return (string) $gym->tenant_database;
};

/**
 * Provision a tenant schema and run tenant migrations.
 */
$provisionTenantSchema = function (string $connectionName, string $schemaName, bool $fresh, $command): void {
    if (! preg_match('/^[A-Za-z0-9_]+$/', $schemaName)) {
        throw new RuntimeException("Invalid tenant schema name: {$schemaName}");
    }

    $charset = config('database.connections.mysql.charset', 'utf8mb4');
    $collation = config('database.connections.mysql.collation', 'utf8mb4_unicode_ci');

    DB::statement("CREATE DATABASE IF NOT EXISTS `{$schemaName}` CHARACTER SET {$charset} COLLATE {$collation}");

    Config::set("database.connections.{$connectionName}.database", $schemaName);
    DB::purge($connectionName);
    DB::reconnect($connectionName);

    $args = [
        '--database' => $connectionName,
        '--path' => 'database/migrations/tenant',
        '--force' => true,
    ];

    if ($fresh) {
        $command->call('migrate:fresh', $args);
    } else {
        $command->call('migrate', $args);
    }
};

Artisan::command('tenant:backfill-tenant-databases {gymId? : Optional Gym ID to backfill} {--dry-run : Show what would change without writing to DB}', function () {
    $dryRun = (bool) $this->option('dry-run');
    $gymId = $this->argument('gymId');

    $query = Gym::query()->with('gymNetwork');
    if ($gymId !== null) {
        $query->where('id', (int) $gymId);
    }

    $gyms = $query->get();
    if ($gyms->isEmpty()) {
        $this->info('[tenant] no gyms found');

        return;
    }

    $gymUpdates = 0;
    $networkUpdates = 0;
    $warnings = 0;

    foreach ($gyms as $gym) {
        $network = $gym->gymNetwork;

        if ($network && $network->share_dataset) {
            $canonicalDb = $network->tenant_database;

            if (empty($canonicalDb)) {
                $canonicalDb = $network->gyms()
                    ->whereNotNull('tenant_database')
                    ->where('tenant_database', '!=', '')
                    ->value('tenant_database');

                $canonicalDb = $canonicalDb ?: ('net_'.str_replace('-', '', (string) $network->uuid));

                $this->line("[network] id={$network->id} share_dataset=1 tenant_database -> {$canonicalDb}".($dryRun ? ' (dry-run)' : ''));
                if (! $dryRun) {
                    $network->update(['tenant_database' => $canonicalDb]);
                }
                $networkUpdates++;
            }

            if (empty($gym->tenant_database)) {
                $this->line("[gym] id={$gym->id} tenant_database -> {$canonicalDb}".($dryRun ? ' (dry-run)' : ''));
                if (! $dryRun) {
                    $gym->update(['tenant_database' => $canonicalDb]);
                }
                $gymUpdates++;
            } elseif ($gym->tenant_database !== $canonicalDb) {
                $this->warn("[warn] gym_id={$gym->id} has tenant_database={$gym->tenant_database} but network expects {$canonicalDb} (not changing)");
                $warnings++;
            }

            continue;
        }

        if (empty($gym->tenant_database)) {
            $schemaName = 'gym_'.str_replace('-', '', (string) $gym->uuid);
            $this->line("[gym] id={$gym->id} tenant_database -> {$schemaName}".($dryRun ? ' (dry-run)' : ''));

            if (! $dryRun) {
                $gym->update(['tenant_database' => $schemaName]);
            }

            $gymUpdates++;
        }
    }

    $this->info("[tenant] done. gyms_updated={$gymUpdates} networks_updated={$networkUpdates} warnings={$warnings}");
})->purpose('Backfill missing gyms.tenant_database (and share-dataset network tenant_database) for multi-db tenancy/cluster migration.');

Artisan::command('tenant:provision {gymId : Gym ID to provision} {--fresh : Drop all tenant tables and recreate}', function () use ($resolveTenantSchemaName, $provisionTenantSchema) {
    $gymId = (int) $this->argument('gymId');
    $fresh = (bool) $this->option('fresh');

    $gym = Gym::query()->with('gymNetwork')->findOrFail($gymId);
    $schemaName = $resolveTenantSchemaName($gym);
    $connectionName = (string) config('tenancy.tenant_connection', 'tenant');

    $this->info("[tenant] provisioning schema={$schemaName} for gym_id={$gymId} (fresh=".($fresh ? 'yes' : 'no').')');
    $provisionTenantSchema($connectionName, $schemaName, $fresh, $this);
    $this->info('[tenant] done');
})->purpose('Create a tenant MySQL schema for a gym/network and run tenant migrations.');

Artisan::command('tenant:provision-all {--fresh : Drop all tenant tables and recreate}', function () use ($resolveTenantSchemaName, $provisionTenantSchema) {
    $fresh = (bool) $this->option('fresh');
    $connectionName = (string) config('tenancy.tenant_connection', 'tenant');

    $gyms = Gym::query()->with('gymNetwork')->get();
    $schemas = [];
    foreach ($gyms as $gym) {
        $schemas[$resolveTenantSchemaName($gym)] = true;
    }

    $schemaNames = array_keys($schemas);
    sort($schemaNames);

    $this->info('[tenant] schemas to provision: '.count($schemaNames));
    foreach ($schemaNames as $schemaName) {
        $this->info("[tenant] provisioning schema={$schemaName}");
        $provisionTenantSchema($connectionName, $schemaName, $fresh, $this);
    }

    $this->info('[tenant] done');
})->purpose('Provision all tenant schemas (deduplicated by schema name).');

/**
 * The deploy's tenant half.
 *
 * `artisan migrate` only ever touches the node's own database. A gym running
 * its own database migrates from database/migrations/tenant, and nothing on
 * the deploy path was running those — so a column added to the shared schema
 * reached the code but never the gym, and the kiosk fell over writing it.
 * This runs on every deploy, immediately after the central migration.
 *
 * It is deliberately quiet where it does not apply and loud where it fails:
 * a node that is not multi-db exits straight away, a gym with no database
 * name is skipped with a warning, and a migration that genuinely fails stops
 * the deploy rather than letting new code meet an old schema.
 */
Artisan::command('tenant:migrate', function () use ($resolveTenantSchemaName) {
    if ((string) config('tenancy.mode') !== 'multi_db') {
        $this->info('[tenant] tenancy is not multi_db on this node; nothing to migrate.');

        return 0;
    }

    $connectionName = (string) config('tenancy.tenant_connection', 'tenant');

    $schemas = [];
    foreach (Gym::query()->with('gymNetwork')->get() as $gym) {
        $schemaName = trim((string) $resolveTenantSchemaName($gym));

        if ($schemaName === '' || ! preg_match('/^[A-Za-z0-9_]+$/', $schemaName)) {
            $this->warn("[tenant] gym_id={$gym->id} has no usable tenant database; skipping.");

            continue;
        }

        $schemas[$schemaName] = true;
    }

    $schemaNames = array_keys($schemas);
    sort($schemaNames);

    // Deliberately migrates only databases that already exist. Creating one
    // here would run the whole tenant history against it mid-deploy, and a
    // single old migration that no longer applies cleanly would then take the
    // deploy down with it. Standing a new gym up stays tenant:provision's job.
    $existing = [];
    foreach ($schemaNames as $schemaName) {
        $found = DB::selectOne(
            'SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?',
            [$schemaName]
        );

        if ($found === null) {
            $this->warn("[tenant] {$schemaName} does not exist yet; skipping (run tenant:provision for it).");

            continue;
        }

        $existing[] = $schemaName;
    }

    $this->info('[tenant] migrating '.count($existing).' tenant database(s)');

    foreach ($existing as $schemaName) {
        $this->info("[tenant] migrating {$schemaName}");

        Config::set("database.connections.{$connectionName}.database", $schemaName);
        DB::purge($connectionName);
        DB::reconnect($connectionName);

        $this->call('migrate', [
            '--database' => $connectionName,
            '--path' => 'database/migrations/tenant',
            '--force' => true,
        ]);
    }

    $this->info('[tenant] done');

    return 0;
})->purpose('Run tenant migrations against every existing gym database. Safe on every deploy.');

/*
|--------------------------------------------------------------------------
| Scheduled Tasks
|--------------------------------------------------------------------------
|
| Here you can define all scheduled tasks for the application.
| Run: php artisan schedule:work (for development)
| Cron: * * * * * cd /path-to-project && php artisan schedule:run >> /dev/null 2>&1
|
*/

// Read a Software Admin setting without letting a cold database break the
// scheduler. Used by System Settings → Advanced to control what runs.
$advancedSetting = function (string $key, mixed $default): mixed {
    try {
        return \App\Models\Setting::get($key, $default);
    } catch (\Throwable) {
        return $default;
    }
};

// Emergency Safe Mode (System Settings → Advanced → Danger Zone): pauses
// non-essential automation while billing, queues, backups and health
// monitoring keep running.
$safeModeActive = fn (): bool => filter_var($advancedSetting('advanced.safe_mode.enabled', false), FILTER_VALIDATE_BOOLEAN);

// Reach email automations (expiring/ended) - runs daily at 1:30 AM
Schedule::job(new ProcessReachAutomationsJob)
    ->dailyAt('01:30')
    ->withoutOverlapping()
    ->onOneServer()
    ->skip($safeModeActive)
    ->name('process-reach-automations');

// Nightly billing processing - runs at 2 AM
Schedule::job(new ProcessBilling)
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->name('process-billing');

// Bring paused members back on their resume date, soon after midnight in the
// gym's own timezone. The 2 AM run alone reached a New York gym at 10 PM on
// that date and a Sydney gym at noon, and the member was turned away until
// then. Not skipped in safe mode: it lets members in and moves their charges.
Schedule::job(new ResumeDuePausedMemberships)
    ->hourlyAt(5)
    ->withoutOverlapping()
    ->onOneServer()
    ->name('resume-due-paused-memberships');

// Tell members whose membership is up in a week - daily at 8:30 AM
Schedule::command('memberships:send-expiry-reminders --days=7')
    ->dailyAt('08:30')
    ->withoutOverlapping()
    ->onOneServer()
    ->skip($safeModeActive)
    ->name('send-membership-expiry-reminders');

// Chase contract members whose payment is still unpaid - daily at 9 AM
Schedule::command('memberships:send-unpaid-reminders')
    ->dailyAt('09:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->skip($safeModeActive)
    ->name('send-unpaid-membership-reminders');

// Put each gym's logo on card readers that do not show it yet - daily at 4 AM
Schedule::command('card-readers:apply-logo')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->skip($safeModeActive)
    ->name('apply-gym-logo-to-card-readers');

// Mark dormant members - runs daily at 3 AM
Schedule::job(new MarkDormantMembers)
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->skip($safeModeActive)
    ->name('mark-dormant-members');

// Stock level checks - runs hourly
Schedule::job(new CheckStockLevels)
    ->hourly()
    ->withoutOverlapping()
    ->skip($safeModeActive)
    ->name('check-stock-levels');

// Waitlist promotion for classes with cancellations - every 15 minutes
Schedule::job(new ProcessWaitlistPromotions)
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->skip($safeModeActive)
    ->name('process-waitlist-promotions');

// Expire email-package trial assignments whose trial window has ended.
// Expired gyms fall back to the email limit on their SaaS package; the
// change is recorded in the audit log for the Email Packages activity feed.
Schedule::call(function () {
    try {
        if (! \Illuminate\Support\Facades\Schema::hasTable('email_package_assignments')) {
            return;
        }

        \App\Models\EmailPackageAssignment::query()
            ->with(['gym:id,name', 'emailPackage:id,name'])
            ->where('status', \App\Models\EmailPackageAssignment::STATUS_TRIAL)
            ->where('trial_ends_at', '<=', now())
            ->get()
            ->each(function (\App\Models\EmailPackageAssignment $assignment): void {
                $assignment->forceFill([
                    'status' => \App\Models\EmailPackageAssignment::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                ])->save();

                try {
                    \App\Models\AuditLog::logCustomEvent(
                        'system.email_package_trial_expired',
                        null,
                        $assignment->gym_id,
                        [
                            'package' => $assignment->emailPackage?->name,
                            'gym' => $assignment->gym?->name,
                        ],
                    );
                } catch (\Throwable) {
                    // Auditing must never break the schedule.
                }
            });
    } catch (\Throwable) {
        // A cold database must never break the rest of the schedule.
    }
})
    ->name('email-packages-expire-trials')
    ->dailyAt('01:10')
    ->onOneServer();

// Scheduler heartbeat for System Settings → Advanced. Recorded every run so
// the Advanced tab can show real scheduler status instead of guessing.
Schedule::call(function () {
    try {
        \App\Models\Setting::set('advanced.scheduler.heartbeat_at', now()->toIso8601String());
    } catch (\Throwable) {
        // A cold database must never break the rest of the schedule.
    }
})
    ->everyMinute()
    ->name('advanced-scheduler-heartbeat');

// Cluster scheduling is role-specific at runtime:
// - client nodes push heartbeat every minute
// - admin node monitors heartbeats/outages every minute
Schedule::command('cluster:monitor-heartbeats')
    ->everyMinute()
    ->withoutOverlapping()
    ->when(fn (): bool => app(ClusterContext::class)->isAdmin())
    ->name('cluster-monitor-heartbeats');

Schedule::command('cluster:heartbeat')
    ->everyMinute()
    ->withoutOverlapping()
    ->when(fn (): bool => app(ClusterContext::class)->isClient())
    ->name('cluster-heartbeat');

// Process queued cluster sync jobs (admin<->client user sync outbox).
Schedule::command('cluster:process-sync-jobs --limit=200')
    ->everyMinute()
    ->withoutOverlapping()
    ->name('cluster-process-sync-jobs');

/*
 * Offline mode: the PC in a gym keeping its kiosks running.
 *
 * Only ever does anything on a hub — on a cloud node the command returns
 * straight away — so these two lines are inert on every install that has no
 * PC, which is all of them until a gym sets one up.
 *
 * Sending goes more often than fetching. A day's takings sitting on a machine
 * in a back office is worth more than the member list being a minute stale,
 * and after an outage it is the backlog going up that the gym is waiting on.
 */
Schedule::command('offline:sync --push')
    ->everyThirtySeconds()
    ->withoutOverlapping()
    ->when(fn (): bool => app(OfflineMode::class)->isActivated())
    ->name('offline-sync-push');

Schedule::command('offline:sync --pull')
    ->everyMinute()
    ->withoutOverlapping()
    ->when(fn (): bool => app(OfflineMode::class)->isActivated())
    ->name('offline-sync-pull');

// Nightly control-plane metadata backup for admin recovery workflows.
// Schedule, encryption and retention are managed from System Settings →
// Advanced → Backups & Retention.
$backupTime = (function () use ($advancedSetting): string {
    $time = trim((string) $advancedSetting('advanced.backup.time', '02:10'));

    return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) ? $time : '02:10';
})();

Schedule::command(
    'cluster:backup-registry'.(filter_var($advancedSetting('advanced.backup.encrypt', true), FILTER_VALIDATE_BOOLEAN) ? ' --encrypt' : '')
)
    ->dailyAt($backupTime)
    ->withoutOverlapping()
    ->when(fn (): bool => app(ClusterContext::class)->isAdmin())
    ->skip(fn (): bool => ! filter_var($advancedSetting('advanced.backup.daily_enabled', true), FILTER_VALIDATE_BOOLEAN))
    ->name('cluster-backup-registry');

// Prune registry backups older than the retention window configured on
// System Settings → Advanced → Backups & Retention.
Schedule::call(function () use ($advancedSetting) {
    $days = max(7, min(365, (int) $advancedSetting('advanced.backup.retention_days', 30)));
    $directory = storage_path('app'.DIRECTORY_SEPARATOR.'cluster'.DIRECTORY_SEPARATOR.'registry-backups');
    if (! is_dir($directory)) {
        return;
    }

    $cutoff = now()->subDays($days)->timestamp;
    $files = array_merge(
        glob($directory.DIRECTORY_SEPARATOR.'cluster-registry-*.enc') ?: [],
        glob($directory.DIRECTORY_SEPARATOR.'cluster-registry-*.json') ?: []
    );
    foreach ($files as $file) {
        if ((int) filemtime($file) < $cutoff) {
            @unlink($file);
        }
    }
})
    ->dailyAt('02:40')
    ->when(fn (): bool => app(ClusterContext::class)->isAdmin())
    ->name('prune-registry-backups');

// Work the non-GBP plan and add-on prices out from GBP at today's exchange
// rate, so a new subscription in any platform currency charges the GBP rate.
// A price only changes when the rate moves it 2% or more.
Schedule::command('platform:reprice-from-gbp --no-interaction')
    ->dailyAt('05:20')
    ->withoutOverlapping()
    ->onOneServer()
    ->when(fn (): bool => app(ClusterContext::class)->isAdmin())
    ->name('platform-reprice-from-gbp');

// Pull each gym's completed fingerprint service log shortly after local midnight.
Schedule::command('fingerprint:sync-logs')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->when(fn (): bool => app(ClusterContext::class)->isAdmin())
    ->name('fingerprint-sync-logs');

// Keep today's fingerprint service log visible in Error Reports as entries are written.
Schedule::command('fingerprint:sync-logs --incremental')
    ->everyMinute()
    ->withoutOverlapping()
    ->when(fn (): bool => app(ClusterContext::class)->isAdmin())
    ->name('fingerprint-sync-log-entries');

// A gym's subdomain only sends visitors to its custom domain once that domain
// has served the gym over HTTPS on this node. Open the ones not known to be
// live yet, so a freshly deployed or moved node, or a domain that has just
// gone live, is picked up within minutes instead of at the first visit.
Schedule::command('custom-domains:confirm-live')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn (): bool => app(OfflineMode::class)->isCloud())
    ->name('custom-domains-confirm-live');

// A kiosk records a card reader renewal with one call after the card is
// charged. When the tablet never makes it, record the renewal from here so
// the member is not left paid and locked out, and flag anything that needs
// staff. Uses the kiosk's own lock, so the two never record it twice.
Schedule::command('kiosk:record-reader-renewals')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->onOneServer()
    ->runInBackground()
    ->when(fn (): bool => app(OfflineMode::class)->isCloud())
    ->name('kiosk-record-reader-renewals');

// Terminal heartbeat check - every 5 minutes
Schedule::call(function () {
    \App\Models\Terminal::where('last_heartbeat_at', '<', now()->subMinutes(5))
        ->where('status', 'online')
        ->update(['status' => 'offline']);
})
    ->everyFiveMinutes()
    ->name('check-terminal-heartbeats');

// Clear expired password reset tokens - daily at 3 AM
Schedule::command('auth:clear-resets')
    ->dailyAt('03:00')
    ->name('clear-password-resets');

// Queue work check - hourly (in case queue worker died). Can be switched
// off from System Settings → Advanced → Scheduler, Jobs & Automation.
Schedule::command('queue:restart')
    ->hourly()
    ->skip(fn (): bool => ! filter_var($advancedSetting('advanced.queue.auto_restart', true), FILTER_VALIDATE_BOOLEAN))
    ->name('queue-restart');

// Self-heal queue processing for environments without Supervisor/systemd.
// Two workers start each minute: one for bulk email and node launches, one
// for the default queue. A worker takes its queues in strict order, so on a
// single worker a large campaign or an hour-long launch held back password
// resets, receipts and the nightly billing run.
// Skipped while queue workers are paused from System Settings → Maintenance.
// Timeout, retries and backoff are managed from System Settings → Advanced.
$queueWorkCommand = (function () use ($advancedSetting): \Closure {
    $tries = max(1, min(10, (int) $advancedSetting('advanced.queue.retry_attempts', 5)));
    $timeout = max(30, min(900, (int) $advancedSetting('advanced.queue.job_timeout', 60)));
    // Never 0: with no wait a job uses every try within seconds, so a short
    // mail outage sends password resets and receipts to failed_jobs.
    // AdminMailQueueController::queueBackoff() uses the same waits.
    $backoff = match ((string) $advancedSetting('advanced.queue.backoff_strategy', 'fixed')) {
        'linear' => '10,20,30,40,50,60,90,120,180,240',
        'exponential' => '10,30,60,120,300,600,900,1200,1800,3600',
        default => '60',
    };

    return fn (string $queues): string => "queue:work --queue={$queues} --tries={$tries} --timeout={$timeout} --backoff={$backoff} --stop-when-empty";
})();

$queueWorkersPaused = function (): bool {
    try {
        return filter_var(\App\Models\Setting::get('maintenance.queue.paused', false), FILTER_VALIDATE_BOOLEAN);
    } catch (\Throwable) {
        return false;
    }
};

// Pull inbound Mailcow reply-mailbox mail into Reach conversations. The
// reply mailboxes only accumulate mail — nothing on the Mailcow host
// pushes to the inbound webhook, so the platform polls over POP3S.
Schedule::command('reach:pull-mailcow-inbound')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping(10)
    ->name('reach-pull-mailcow-inbound');

// Mail History records "Sent" when Mailcow takes a message. The receiving
// server can still reject it afterwards, so read the Mailcow Postfix log
// and mark those rows as failed with the reason.
Schedule::command('mail:sync-mailcow-delivery')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping(10)
    ->when(fn (): bool => app(ClusterContext::class)->isAdmin())
    ->name('mail-sync-mailcow-delivery');

Schedule::command($queueWorkCommand('gym-emails,launches'))
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping(75)
    ->skip($queueWorkersPaused)
    ->name('queue-work-emails-launches');

Schedule::command($queueWorkCommand('default'))
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping(75)
    ->skip($queueWorkersPaused)
    ->name('queue-work-default');

// Scheduled maintenance windows (System Settings → Maintenance): advance
// notice, enter maintenance at the window start, leave at the window end.
Schedule::command('maintenance:run-schedule')
    ->everyMinute()
    ->withoutOverlapping()
    ->when(fn (): bool => app(ClusterContext::class)->isAdmin())
    ->name('maintenance-run-schedule');

// Email admin report schedules that have come due (Reports → Gym reports →
// Schedule report). Runs on the admin node only, where the schedules live.
Schedule::command('reports:send-scheduled')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->when(fn (): bool => app(ClusterContext::class)->isAdmin())
    ->name('reports-send-scheduled');

// Email gym-side report schedules (Reports → Schedule Report) that have come
// due. These live per gym, so every node runs it for the gyms it hosts.
Schedule::command('reports:send-gym-scheduled')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->name('reports-send-gym-scheduled');

// Prune old audit logs - weekly. Retention window is managed from
// Software Admin → System Settings → Security (default 90 days).
Schedule::call(function () {
    try {
        $days = max(30, min(3650, (int) \App\Models\Setting::get('security.audit.retention_days', 90)));
    } catch (\Throwable) {
        $days = 90;
    }

    \App\Models\AuditLog::where('created_at', '<', now()->subDays($days))->delete();
})
    ->weekly()
    ->name('prune-audit-logs');

// Prune mail history - daily (keep 30 days)
Schedule::call(function () {
    app(\App\Services\MailHistoryService::class)->pruneOldLogsIfDue(force: true);
})
    ->dailyAt('02:45')
    ->name('prune-mail-history');
