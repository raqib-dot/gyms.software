<?php

namespace App\Console\Commands;

use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Notifications\UnpaidContractReminderNotification;
use App\Services\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Chase members on a contract whose payment failed and is still unpaid while
 * the contract is running. One email every few days until it is paid, the
 * contract ends, or the membership is cancelled.
 */
class SendUnpaidMembershipReminders extends Command
{
    public const DEFAULT_INTERVAL_DAYS = 3;

    protected $signature = 'memberships:send-unpaid-reminders
                            {--days=3 : Days between reminders to the same member}
                            {--dry-run : Show who would be emailed without sending}';

    protected $description = 'Email members on a contract whose membership payment is still unpaid';

    public function handle(): int
    {
        $intervalDays = max(1, (int) $this->option('days'));
        $dryRun = (bool) $this->option('dry-run');

        $gyms = \App\Models\Gym::query()->where('is_active', true)->hostedOnThisNode();

        if (! TenantContext::gymsHaveOwnDatabases()) {
            $sent = $this->remindMembersOf($gyms->pluck('id'), $intervalDays, $dryRun);
        } else {
            // Each gym's memberships are in its own database, so the gyms
            // are done one at a time, each from its own.
            $sent = 0;
            foreach ($gyms->get() as $gym) {
                TenantContext::runForGym($gym, 'memberships:send-unpaid-reminders', function () use ($gym, $intervalDays, $dryRun, &$sent) {
                    $sent += $this->remindMembersOf(collect([$gym->id]), $intervalDays, $dryRun);
                });
            }
        }

        if ($dryRun) {
            $this->warn('Dry run: no emails were sent.');
        } else {
            $this->info(sprintf('Queued %d reminder email(s).', $sent));
        }

        return self::SUCCESS;
    }

    /**
     * Remind the members of these gyms who are due a reminder.
     *
     * @param  \Illuminate\Support\Collection<int, int>  $gymIds
     * @return int how many emails were queued
     */
    private function remindMembersOf(Collection $gymIds, int $intervalDays, bool $dryRun): int
    {
        $today = today();

        $memberships = Membership::query()
            ->whereIn('gym_id', $gymIds)
            ->where('status', Membership::STATUS_ACTIVE)
            ->where('billing_state', Membership::BILLING_PAST_DUE)
            ->whereNull('cancelled_at')
            ->where(function ($query) use ($today, $intervalDays): void {
                $query->whereNull('unpaid_reminder_sent_at')
                    ->orWhere('unpaid_reminder_sent_at', '<=', $today->copy()->subDays($intervalDays)->endOfDay());
            })
            ->whereHas('membershipPlan', function ($query): void {
                $query->where('commitment_type', MembershipPlan::COMMITMENT_CONTRACT);
            })
            ->with(['user', 'gym', 'membershipPlan'])
            ->get()
            ->filter(function (Membership $membership) use ($today): bool {
                $contractEnd = $membership->minimumContractEndDate();

                return $contractEnd instanceof \Illuminate\Support\Carbon && $contractEnd->gt($today);
            });

        $this->info(sprintf('%d unpaid contract membership(s) due a reminder.', $memberships->count()));

        $sent = 0;
        foreach ($memberships as $membership) {
            $member = $membership->user;
            $email = is_string($member?->email) ? trim($member->email) : '';
            if ($email === '') {
                continue;
            }

            if ($dryRun) {
                $this->line(sprintf(
                    'Would remind %s (membership #%d, unpaid since %s)',
                    $email,
                    $membership->id,
                    $membership->past_due_since?->toDateString() ?? 'unknown'
                ));
                continue;
            }

            $member->notify(new UnpaidContractReminderNotification($membership));

            $membership->forceFill([
                'unpaid_reminder_sent_at' => now(),
                'unpaid_reminder_count' => (int) $membership->unpaid_reminder_count + 1,
            ])->save();

            $sent++;
        }

        return $sent;
    }
}
