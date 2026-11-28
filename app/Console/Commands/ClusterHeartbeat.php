<?php

namespace App\Console\Commands;

use App\Services\ServerConnector;
use App\Services\StripeBillingConfigService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Sends a heartbeat from this client node to the admin node.
 *
 * Should be scheduled to run every minute on client nodes:
 *   $schedule->command('cluster:heartbeat')->everyMinute();
 */
class ClusterHeartbeat extends Command
{
    protected $signature = 'cluster:heartbeat';
    protected $description = 'Send a heartbeat to the admin server with this node\'s stats';

    /**
     * Stats schema version. Increment when the stats payload structure changes.
     */
    private const STATS_VERSION = 3;

    public function handle(ServerConnector $connector, StripeBillingConfigService $stripeBillingConfig): int
    {
        if (config('cluster.node_role') === 'admin') {
            $this->info('This is the admin node. Heartbeat is not needed.');
            return self::SUCCESS;
        }

        // Keep Stripe billing config in sync with admin on each heartbeat cycle.
        // This lets client nodes self-heal if config cache/env drift occurs.
        $stripeConfig = $stripeBillingConfig->resolveConfig();
        if (($stripeConfig['secret'] ?? '') === '') {
            $this->warn('Stripe config is still missing on this client node after sync attempt.');
        }

        $stats = $this->gatherStats($stripeConfig);
        $payload = ['stats' => $stats];

        // Gyms this node holds but does not bill, because the admin node does
        // not list them for it. A copy left by a move belongs here; a gym whose
        // host record on the admin is wrong also lands here, and then its
        // members silently stop being charged. The admin node sorts one from
        // the other and warns about the second. Sent only once this node has
        // a list to check against.
        $notBilled = $this->gymsNotBilledHere();
        if ($notBilled !== null) {
            $payload['gyms_not_billed_here'] = array_map(fn (array $gym): array => [
                'uuid' => $gym['uuid'],
                'name' => $gym['name'],
                'reason' => $gym['reason'],
            ], $notBilled);
        }

        try {
            $response = $connector->postToAdmin('/api/internal/heartbeat', $payload);

            if ($response->successful() && $response->json('success')) {
                $this->rememberHostedGyms($response->json('hosted_gym_uuids'));
                $this->logGymsNotBilledHere();
                $this->info('Heartbeat sent successfully.');
                return self::SUCCESS;
            }

            $this->error('Heartbeat failed: ' . ($response->json('message') ?? $response->status()));
            return self::FAILURE;
        } catch (\Throwable $e) {
            $this->error('Could not reach admin server: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    /**
     * Keep the admin node's list of the gyms this node hosts. Nightly billing
     * and reminders only run for those, so a gym that moved to another node
     * is not charged here as well. An admin node that sent no list leaves
     * the last one in place.
     */
    private function rememberHostedGyms(mixed $hostedGymUuids): void
    {
        if (! is_array($hostedGymUuids)) {
            return;
        }

        try {
            \App\Models\Gym::rememberHostedGymUuidsFromAdmin($hostedGymUuids);
        } catch (\Throwable $e) {
            $this->warn('Could not save the list of gyms this node hosts: ' . $e->getMessage());
        }
    }

    /**
     * @return list<array{id: int, uuid: string, name: string, reason: string}>|null
     */
    private function gymsNotBilledHere(): ?array
    {
        try {
            return \App\Models\Gym::activeGymsNotBilledHere();
        } catch (\Throwable $e) {
            $this->warn('Could not check which gyms this node does not bill: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * An error in this node's own log for each gym it holds and does not
     * bill, checked against the list the admin node just sent. The heartbeat
     * runs every minute, so each gym is logged once an hour.
     */
    private function logGymsNotBilledHere(): void
    {
        foreach ($this->gymsNotBilledHere() ?? [] as $gym) {
            $this->warn("Gym {$gym['name']} ({$gym['uuid']}) is on this node but is not billed here.");

            $logNow = true;
            try {
                $logNow = Cache::add('cluster:gym-not-billed-here-logged:' . $gym['uuid'], true, now()->addHour());
            } catch (\Throwable) {
                // Without the cache, log every time rather than never.
            }

            if (! $logNow) {
                continue;
            }

            Log::error($gym['reason'] === 'not_marked_here'
                ? 'Heartbeat: the admin node lists this gym for this node, but the gym row here points at another node, so nightly billing, pause resumes and reminders skip it.'
                : 'Heartbeat: this gym is on this node, but the admin node does not list it for this node, so nightly billing, pause resumes and reminders skip it. If its members use this node, fix its host record on the admin node (cluster:audit-gym-hosting shows it).', [
                    'gym_id' => $gym['id'],
                    'gym_uuid' => $gym['uuid'],
                    'gym_name' => $gym['name'],
                    'reason' => $gym['reason'],
                ]);
        }
    }

    /**
     * @param  array{billing_enabled?: bool|string, key?: string, secret?: string, webhook_secret?: string}  $stripeConfig
     */
    private function gatherStats(array $stripeConfig = []): array
    {
        $stats = [
            'version' => self::STATS_VERSION,
            'tenant_count' => \App\Models\Gym::count(),
            'php_version' => PHP_VERSION,
            'laravel_version' => app()->version(),
            'app_env' => (string) config('app.env'),
            'timestamp' => now()->toIso8601String(),
        ];

        $stripeBillingEnabledRaw = $stripeConfig['billing_enabled'] ?? config('services.stripe.billing_enabled', false);
        $stripeKey = trim((string) ($stripeConfig['key'] ?? config('services.stripe.key', '')));
        $stripeSecret = trim((string) ($stripeConfig['secret'] ?? config('services.stripe.secret', '')));
        $stripeWebhookSecret = trim((string) ($stripeConfig['webhook_secret'] ?? config('services.stripe.webhook_secret', '')));

        $stripeBillingEnabled = is_bool($stripeBillingEnabledRaw)
            ? $stripeBillingEnabledRaw
            : filter_var((string) $stripeBillingEnabledRaw, FILTER_VALIDATE_BOOLEAN);

        $stats['stripe_billing_enabled'] = (bool) $stripeBillingEnabled;
        $stats['stripe_keys_present'] = $stripeKey !== '' && $stripeSecret !== '';
        $stats['stripe_webhook_present'] = $stripeWebhookSecret !== '';
        $stats['stripe_keys_pushed'] = $stats['stripe_keys_present'];
        $stats['stripe_sync_ok'] = $stats['stripe_keys_pushed'];

        // Per-gym breakdown: user count, member count + active membership count.
        $gyms = \App\Models\Gym::query()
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

        // Load average.
        if (PHP_OS_FAMILY === 'Linux') {
            $loadAvg = sys_getloadavg();
            $stats['load_1m'] = $loadAvg[0] ?? null;
        }

        // CPU percent (best-effort, Linux only).
        $stats['cpu_percent'] = $this->getCpuPercent();

        // Memory.
        $memInfo = $this->getMemoryInfo();
        $stats['mem_used_mb'] = $memInfo['used_mb'];
        $stats['mem_total_mb'] = $memInfo['total_mb'];

        // Disk.
        $stats['disk_free_gb'] = round(disk_free_space(base_path()) / 1073741824, 2);

        // Active connections (best-effort).
        $stats['active_connections'] = $this->getActiveConnections();

        // MySQL version (for migration compat checks).
        $stats['mysql_version'] = $this->getMysqlVersion();

        return $stats;
    }

    private function getCpuPercent(): ?float
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            return null;
        }

        // Read from /proc/stat — snapshot approach.
        $loadAvg = sys_getloadavg();
        if (!$loadAvg) {
            return null;
        }

        // Approximate: load_1m / number of CPUs × 100.
        $cpuCount = 1;
        if (is_readable('/proc/cpuinfo')) {
            $cpuinfo = @file_get_contents('/proc/cpuinfo');
            if ($cpuinfo) {
                $cpuCount = max(1, substr_count($cpuinfo, 'processor'));
            }
        }

        return round(($loadAvg[0] / $cpuCount) * 100, 1);
    }

    private function getMemoryInfo(): array
    {
        $result = ['used_mb' => null, 'total_mb' => null];

        if (PHP_OS_FAMILY === 'Linux') {
            $memInfo = @file_get_contents('/proc/meminfo');
            if ($memInfo) {
                preg_match('/MemTotal:\s+(\d+)/', $memInfo, $total);
                preg_match('/MemAvailable:\s+(\d+)/', $memInfo, $available);
                if (isset($total[1], $available[1])) {
                    $totalMb = round((int) $total[1] / 1024);
                    $availableMb = round((int) $available[1] / 1024);
                    $result['total_mb'] = $totalMb;
                    $result['used_mb'] = $totalMb - $availableMb;
                }
            }
        }

        return $result;
    }

    private function getActiveConnections(): ?int
    {
        try {
            $result = \Illuminate\Support\Facades\DB::selectOne(
                "SELECT COUNT(*) as cnt FROM information_schema.PROCESSLIST WHERE DB IS NOT NULL"
            );
            return $result->cnt ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function getMysqlVersion(): ?string
    {
        try {
            $result = \Illuminate\Support\Facades\DB::selectOne('SELECT VERSION() as version');
            return $result->version ?? null;
        } catch (\Throwable) {
            return null;
        }
    }
}
