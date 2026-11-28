<?php

namespace App\Console\Commands;

use App\Models\EmailPackageAssignment;
use App\Models\Gym;
use App\Services\EmailPackageAllowanceSyncService;
use App\Support\Billing\EmailPackageAllowance;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Sends every email-package assignment to the node of a gym hosted elsewhere.
 *
 * Email packages are assigned on the admin node, but a gym on a client node
 * sends its mail from that node, which never heard of the assignment. Those
 * gyms stayed on their SaaS package's email limit although they had been
 * given, and may be paying for, a bigger allowance. New assignments now reach
 * the node when they are made; this sends the ones made before that.
 *
 * Read-only without --apply. Safe to run again: the node keeps the newest
 * allowance it has been sent.
 */
class PushEmailPackageAllowances extends Command
{
    protected $signature = 'email-packages:push-allowances
        {--apply : send the allowances listed (without it, only lists them)}';

    protected $description = 'Send email-package assignments to the nodes that host the gyms';

    public function handle(EmailPackageAllowanceSyncService $allowances): int
    {
        // Assignments are only kept on the admin node.
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            $this->error('Run this on the admin node. Email package assignments are kept there.');

            return self::FAILURE;
        }

        if (! Schema::hasTable('email_package_assignments')) {
            $this->info('No email package assignments on this server.');

            return self::SUCCESS;
        }

        $gymIds = EmailPackageAssignment::query()->distinct()->pluck('gym_id')->filter()->all();

        $gyms = Gym::query()
            ->with('serverNode')
            ->whereKey($gymIds)
            ->orderBy('id')
            ->get()
            ->filter(fn (Gym $gym): bool => $allowances->hostingClientNode($gym) !== null)
            ->values();

        if ($gyms->isEmpty()) {
            $this->info('No gym with an email package assignment is hosted on another server.');

            return self::SUCCESS;
        }

        $apply = (bool) $this->option('apply');
        $rows = [];
        $missed = [];
        $failed = 0;

        foreach ($gyms as $gym) {
            $outcome = 'would send';

            if ($apply) {
                $result = $allowances->pushForGym($gym);

                $outcome = match ($result['status']) {
                    EmailPackageAllowanceSyncService::STATUS_SENT => 'sent',
                    EmailPackageAllowanceSyncService::STATUS_QUEUED => 'not reached yet, queued to retry',
                    default => 'failed: '.mb_substr((string) ($result['message'] ?? 'unknown error'), 0, 120),
                };

                if ($result['status'] !== EmailPackageAllowanceSyncService::STATUS_SENT) {
                    $missed[] = "{$gym->name} (#{$gym->id}, {$gym->serverNode?->name})";
                }

                if ($result['status'] === EmailPackageAllowanceSyncService::STATUS_FAILED) {
                    $failed++;
                }
            }

            $rows[] = [
                (string) $gym->id,
                (string) $gym->name,
                (string) ($gym->serverNode?->name ?? ''),
                $this->describeAllowance($gym),
                $outcome,
            ];
        }

        $this->table(['Gym id', 'Gym', 'Server', 'Allowance', 'Outcome'], $rows);

        if (! $apply) {
            $this->line('Nothing was sent. Run again with --apply to send these allowances.');

            return self::SUCCESS;
        }

        if ($missed === []) {
            $this->info('Sent the allowance of '.count($rows).' gym(s).');

            return self::SUCCESS;
        }

        $this->warn('These gyms did not get their allowance: '.implode(', ', $missed).'.');
        $this->line('Queued ones are sent again automatically. Run this again for the failed ones once their server answers.');

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function describeAllowance(Gym $gym): string
    {
        $snapshot = EmailPackageAllowance::snapshotForGym($gym);
        if ($snapshot === null) {
            return 'could not be read';
        }

        if (($snapshot['assigned'] ?? false) !== true) {
            return 'none (SaaS package limit)';
        }

        $limit = $snapshot['monthly_email_limit'] ?? null;

        return trim((string) ($snapshot['package_name'] ?? ''))
            .' ('.($limit === null ? 'unlimited' : number_format((int) $limit).' a month').')';
    }
}
