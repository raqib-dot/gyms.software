<?php

namespace App\Console\Commands;

use App\Mail\ClusterGymHostingAlertMail;
use App\Mail\ClusterNodeHeartbeatAlertMail;
use App\Models\ServerNode;
use App\Models\ServerNodeOutage;
use App\Services\ClusterAlertRecipientResolver;
use App\Services\ClusterGymHostingReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class ClusterMonitorHeartbeats extends Command
{
    protected $signature = 'cluster:monitor-heartbeats';
    protected $description = 'Monitor node heartbeat freshness, reconcile outage state, and send alert emails';

    public function handle(ClusterAlertRecipientResolver $recipientResolver, ClusterGymHostingReport $gymHostingReport): int
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            $this->info('Skipping: heartbeat monitor runs on admin node only.');
            return self::SUCCESS;
        }

        $staleAfter = max(30, (int) config('cluster.heartbeat_stale_after', 135));
        $alertInterval = max(60, (int) config('cluster.heartbeat_alert_interval', 300));
        $alertsEnabled = (bool) config('cluster.heartbeat_alert_enabled', true);
        $now = now();
        $staleCutoff = $now->copy()->subSeconds($staleAfter);

        $activeNodes = ServerNode::query()
            ->where('is_admin_node', false)
            ->where('status', 'active')
            ->where('health_status', '!=', 'draining')
            ->get();

        $recipients = $alertsEnabled ? $recipientResolver->resolve() : [];
        $alertsSent = 0;
        $recoveriesSent = 0;
        $gymHostingAlertsSent = 0;

        foreach ($activeNodes as $node) {
            $isStale = $node->last_heartbeat_at === null || $node->last_heartbeat_at->lt($staleCutoff);

            if ($isStale) {
                if ($node->health_status !== 'unreachable') {
                    $node->update(['health_status' => 'unreachable']);
                }

                $outage = ServerNodeOutage::query()->firstOrCreate(
                    [
                        'server_node_id' => $node->id,
                        'active' => true,
                    ],
                    [
                        'started_at' => $now,
                    ]
                );

                if ($alertsEnabled && $recipients !== []) {
                    $shouldSend = $outage->last_alert_sent_at === null
                        || $outage->last_alert_sent_at->diffInSeconds($now) >= $alertInterval;

                    if ($shouldSend) {
                        $type = $outage->last_alert_sent_at === null ? 'initial' : 'reminder';

                        $this->sendAlert($recipients, $node, $type, $outage->started_at ?? $now, $now);
                        $outage->update(['last_alert_sent_at' => $now]);
                        $alertsSent++;
                    }
                }

                continue;
            }

            if ($node->health_status === 'unreachable') {
                $node->update(['health_status' => 'healthy']);
            }

            $gymHostingAlertsSent += $this->warnAboutGymsNotBilled(
                $node,
                $gymHostingReport,
                $alertsEnabled ? $recipients : []
            );

            $activeOutage = ServerNodeOutage::query()
                ->where('server_node_id', $node->id)
                ->where('active', true)
                ->orderByDesc('id')
                ->first();

            if (!$activeOutage) {
                continue;
            }

            $activeOutage->update([
                'active' => false,
                'resolved_at' => $now,
            ]);

            if ($alertsEnabled && $recipients !== []) {
                $this->sendAlert($recipients, $node, 'recovery', $activeOutage->started_at ?? $now, $now);
                $recoveriesSent++;
            }
        }

        // Resolve lingering outages for nodes no longer in monitoring scope
        // (deleted, not active, or draining).
        $orphanedOutages = ServerNodeOutage::query()
            ->where('active', true)
            ->where(function ($query) {
                $query->whereDoesntHave('serverNode')
                    ->orWhereHas('serverNode', function ($nodeQuery) {
                        $nodeQuery->where('is_admin_node', true)
                            ->orWhere('status', '!=', 'active')
                            ->orWhere('health_status', 'draining');
                    });
            })
            ->get();

        foreach ($orphanedOutages as $outage) {
            $outage->update([
                'active' => false,
                'resolved_at' => $now,
            ]);
        }

        $this->info(sprintf(
            'Heartbeat monitor complete. nodes=%d alerts_sent=%d recoveries_sent=%d orphaned_closed=%d gym_hosting_alerts_sent=%d',
            $activeNodes->count(),
            $alertsSent,
            $recoveriesSent,
            $orphanedOutages->count(),
            $gymHostingAlertsSent
        ));

        Cache::put('cluster:monitor-heartbeats:last_run_at', $now->toIso8601String(), now()->addDays(2));
        Cache::put('cluster:monitor-heartbeats:last_result', [
            'nodes' => $activeNodes->count(),
            'alerts_sent' => $alertsSent,
            'recoveries_sent' => $recoveriesSent,
            'orphaned_closed' => $orphanedOutages->count(),
            'gym_hosting_alerts_sent' => $gymHostingAlertsSent,
        ], now()->addDays(2));

        return self::SUCCESS;
    }

    /**
     * A node that holds gyms nothing bills, where no move explains it
     * (ClusterGymHostingReport), gets an error in this log and an email to
     * the software admins once a day while it lasts. Once the node's report
     * is clean the daily limit resets, so the next time it happens is sent
     * straight away. Nothing here changes a host record or bills anyone.
     *
     * @param  array<int, string>  $recipients
     */
    private function warnAboutGymsNotBilled(ServerNode $node, ClusterGymHostingReport $report, array $recipients): int
    {
        $sentKey = 'cluster:gym-hosting-alert-sent:' . $node->id;

        try {
            // A copy the admin has no record of stays on the Server Nodes
            // page but is not emailed: nothing clears it except removing the
            // copy by hand, so the email would never stop.
            $gyms = $report->gymsToWarnAbout($node, includeUnknownToAdmin: false);
        } catch (\Throwable) {
            return 0;
        }

        if ($gyms === []) {
            try {
                Cache::forget($sentKey);
            } catch (\Throwable) {
                // Nothing to warn about either way.
            }

            return 0;
        }

        try {
            if (! Cache::add($sentKey, now()->toIso8601String(), now()->addDay())) {
                return 0;
            }
        } catch (\Throwable) {
            // Without the cache it cannot be kept to once a day, and an email
            // every minute is worse than none. The Server Nodes page still
            // shows it.
            return 0;
        }

        Log::error('Cluster: a node holds gyms it does not bill, and no move explains it. Members of these gyms are not charged renewals on that node.', [
            'node_id' => $node->id,
            'node_name' => $node->name,
            'gyms' => array_map(fn (array $gym): string => $report->describe($gym), $gyms),
        ]);

        if ($recipients === []) {
            return 0;
        }

        try {
            Mail::to($recipients)->send(new ClusterGymHostingAlertMail($node, $gyms));
        } catch (\Throwable $e) {
            Log::warning('Cluster gym hosting alert email send failed', [
                'node_id' => $node->id,
                'message' => $e->getMessage(),
            ]);

            return 0;
        }

        return 1;
    }

    /**
     * @param array<int, string> $recipients
     */
    private function sendAlert(
        array $recipients,
        ServerNode $node,
        string $type,
        \Illuminate\Support\Carbon $startedAt,
        \Illuminate\Support\Carbon $detectedAt
    ): void {
        try {
            Mail::to($recipients)->send(new ClusterNodeHeartbeatAlertMail(
                node: $node,
                alertType: $type,
                startedAt: $startedAt,
                detectedAt: $detectedAt,
            ));
        } catch (\Throwable $e) {
            Log::warning('Cluster heartbeat alert email send failed', [
                'node_id' => $node->id,
                'node_uuid' => $node->uuid,
                'alert_type' => $type,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
