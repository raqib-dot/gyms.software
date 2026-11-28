<?php

namespace App\Console\Commands;

use App\Events\MembershipExpiring;
use App\Models\Membership;
use App\Notifications\MembershipExpiringSoon;
use App\Services\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class SendMembershipExpiryReminders extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'memberships:send-expiry-reminders 
                            {--days=7 : Days before expiry to send reminder}
                            {--dry-run : Show what would be sent without actually sending}';

    /**
     * The console command description.
     */
    protected $description = 'Send email reminders to members whose memberships are expiring soon';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $days = (int) $this->option('days');
        $dryRun = $this->option('dry-run');

        $this->info("Looking for memberships expiring in {$days} days...");

        // Every node runs this at 08:30. A gym moved to a dedicated node keeps a
        // frozen copy of its rows on the admin node, so only remind members of
        // gyms this node hosts, or they get a second reminder from stale data.
        // A gym an admin has switched off is skipped, as billing and the
        // unpaid reminders skip it.
        $gyms = \App\Models\Gym::query()->active()->hostedOnThisNode();

        if (! TenantContext::gymsHaveOwnDatabases()) {
            $count = $this->remindMembersOf($gyms->pluck('id'), $days, $dryRun);
        } else {
            // Each gym's memberships are in its own database, so the gyms
            // are done one at a time, each from its own.
            $count = 0;
            foreach ($gyms->get() as $gym) {
                TenantContext::runForGym($gym, 'memberships:send-expiry-reminders', function () use ($gym, $days, $dryRun, &$count) {
                    $count += $this->remindMembersOf(collect([$gym->id]), $days, $dryRun);
                });
            }
        }

        if ($count === 0) {
            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->warn("Dry run complete. No emails were actually sent.");
        } else {
            $this->info("Successfully queued {$count} expiry reminder emails.");
        }

        return self::SUCCESS;
    }

    /**
     * Remind the members of these gyms whose memberships are about to end.
     *
     * @param  \Illuminate\Support\Collection<int, int>  $gymIds
     * @return int how many memberships were found
     */
    private function remindMembersOf(Collection $gymIds, int $days, bool $dryRun): int
    {
        $expiringMemberships = Membership::query()
            ->whereIn('gym_id', $gymIds)
            ->where('status', 'active')
            // Cancelled at the end of the period: still active until its end
            // date, but the member is leaving. The reminder asks them to pay
            // so it carries on. Someone who gave notice and has paid again
            // since is staying, and is reminded like anyone else.
            ->notLeaving()
            ->whereBetween('end_date', [
                now()->startOfDay(),
                now()->addDays($days)->endOfDay(),
            ])
            // One reminder per end date, not one per membership for ever: a
            // reminder sent before this end date's window was for an earlier
            // term, so a renewed member is reminded again next time.
            ->where(function ($query) use ($days) {
                $query->whereNull('expiry_reminder_sent_at')
                    ->orWhereRaw('expiry_reminder_sent_at < DATE_SUB(end_date, INTERVAL ? DAY)', [$days + 1]);
            })
            ->with(['user', 'gym', 'membershipPlan'])
            ->get();

        $count = $expiringMemberships->count();
        $this->info("Found {$count} memberships expiring soon.");

        if ($count === 0) {
            return 0;
        }

        $bar = $this->output->createProgressBar($count);
        $bar->start();

        foreach ($expiringMemberships as $membership) {
            $user = $membership->user;

            if ($dryRun) {
                if ($user && $user->email) {
                    $this->line("\nWould send reminder to: {$user->email} (expires: {$membership->end_date->format('Y-m-d')})");
                }
                $bar->advance();
                continue;
            }

            if ($user && $user->email) {
                $user->notify(new MembershipExpiringSoon($membership));
            }

            // The staff "Membership Expiring Soon" alert (Settings >
            // Notifications) listens for this event, and nothing fired it,
            // so owners who left it on never heard. It goes out once per end
            // date with the member's reminder, and also for members with no
            // email, who are the ones reception most needs to chase.
            try {
                event(new MembershipExpiring($membership));
            } catch (\Throwable $e) {
                Log::warning('Membership expiring staff alert failed', [
                    'membership_id' => $membership->id,
                    'error' => $e->getMessage(),
                ]);
            }

            // Update the membership to mark reminder sent
            $membership->update(['expiry_reminder_sent_at' => now()]);

            $bar->advance();
        }

        $bar->finish();
        $this->newLine();

        return $count;
    }
}