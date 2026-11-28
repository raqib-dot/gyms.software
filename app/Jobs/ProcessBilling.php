<?php

namespace App\Jobs;

use App\Models\Gym;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Services\ClusterContext;
use App\Services\GoCardlessService;
use App\Services\MembershipRenewalChargeService;
use App\Services\MembershipService;
use App\Services\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Nightly billing job.
 *
 * Runs via the scheduler at 2 AM:
 * - Takes the payment for every automatic membership whose due date has
 *   arrived (GoCardless mandate or saved Stripe card), ends contracts whose
 *   term is up, and marks memberships with nothing to charge as unpaid.
 * - Tries again for failed payments whose retry clock has run down.
 * - Expires passes that have exceeded their validity period.
 * - Marks members dormant after 36 days without a check-in.
 */
class ProcessBilling implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Number of times the job may be attempted.
     */
    public int $tries = 3;

    /**
     * The number of seconds to wait before retrying.
     */
    public int $backoff = 300; // 5 minutes

    /**
     * One provider call per due membership across every gym: give it room.
     */
    public int $timeout = 3600;

    /**
     * Execute the job.
     *
     * The GoCardless service parameter is kept for callers that pass one
     * explicitly (tests); the charge service is resolved from the container.
     */
    public function handle(?GoCardlessService $goCardlessService = null, ?MembershipRenewalChargeService $charges = null): void
    {
        $startTime = now();
        Log::info('ProcessBilling: Starting nightly billing run', [
            'started_at' => $startTime->toIso8601String(),
        ]);

        $charges ??= app(MembershipRenewalChargeService::class);

        // A client node only charges the gyms the admin node says it hosts
        // (Gym::hostedOnThisNode), so a gym that moved away is not charged
        // twice. Say so when it has not heard yet, or a night with no
        // charges looks like a quiet night.
        if (app(ClusterContext::class)->isClient() && Gym::hostedGymUuidsFromAdmin() === null) {
            Log::error('ProcessBilling: the admin node has not said which gyms this node hosts yet, so nobody is charged tonight. Check that cluster:heartbeat reaches the admin node.');
        }

        // The same for one gym at a time: a gym on this node that the admin
        // node does not list for it is skipped below. That is right for a copy
        // a move left behind, and wrong when the admin's host record is wrong,
        // so name each one rather than let its members quietly go unbilled.
        $this->logGymsNotChargedHere();

        // Before anything is charged: a membership paused until today comes
        // back today, and its next charge has been pushed back by the pause.
        $resumedCount = $this->resumeDuePauses();

        $tally = [
            MembershipRenewalChargeService::OUTCOME_CHARGED => 0,
            MembershipRenewalChargeService::OUTCOME_FAILED => 0,
            MembershipRenewalChargeService::OUTCOME_NO_METHOD => 0,
            MembershipRenewalChargeService::OUTCOME_DEFERRED => 0,
            MembershipRenewalChargeService::OUTCOME_ENDED => 0,
            MembershipRenewalChargeService::OUTCOME_SKIPPED => 0,
            'retried' => 0,
            'errors' => 0,
        ];

        // Billing-profile storage lives on its own connection; if it is not
        // there, "no card or Direct Debit" cannot be told from "cannot look",
        // so nothing is charged or marked unpaid tonight.
        if (! MemberBillingProfile::storageReady()) {
            Log::warning('ProcessBilling: billing profile storage is not ready; skipping collection tonight');
        } else {
            Gym::where('is_active', true)->hostedOnThisNode()->chunk(10, function ($gyms) use ($charges, &$tally) {
                foreach ($gyms as $gym) {
                    // A gym with a database of its own is billed from it.
                    $billed = TenantContext::runForGym($gym, 'ProcessBilling', function () use ($gym, $charges, &$tally) {
                        // "Due today" is the gym's today, not the server's.
                        TenantContext::applyGymTimezone($gym->timezone ?? null);

                        // Plan changes staff scheduled "from the next billing
                        // period" were saved and never made. Make the ones due
                        // today first, so tonight's charge is the new price.
                        $this->applyDuePendingPlanChanges($gym);

                        $this->restartPendingSubscriptions($gym);
                        $this->processGymBilling($gym, $charges, $tally);
                        $this->retryFailedRecurringPayments($gym, $charges, $tally);
                    });

                    if (! $billed) {
                        $tally['errors']++;
                    }
                }
            });
        }

        [$expiredPassCount, $dormantCount] = $this->expirePassesAndMarkDormant();

        Log::info('ProcessBilling: Completed nightly billing run', array_merge($tally, [
            'duration_seconds' => now()->diffInSeconds($startTime),
            'resumed_pauses' => $resumedCount,
            'expired_passes' => $expiredPassCount,
            'dormant_members' => $dormantCount,
        ]));
    }

    /**
     * Charge every automatic membership in this gym whose due date has come.
     *
     * @param  array<string, int>  $tally
     */
    protected function processGymBilling(Gym $gym, MembershipRenewalChargeService $charges, array &$tally): void
    {
        // Dormancy is a churn flag, not a billing state: a contract member
        // who stops turning up still owes the contract.
        $memberships = Membership::where('gym_id', $gym->id)
            ->where('status', Membership::STATUS_ACTIVE)
            ->where('auto_renew', true)
            ->where('billing_state', '!=', Membership::BILLING_PAST_DUE)
            ->whereNull('cancelled_at')
            ->where(function ($query) {
                $query->whereNull('next_billing_date')
                    ->orWhere('next_billing_date', '<=', now());
            })
            ->with(['user', 'membershipPlan', 'gym'])
            ->get();

        $memberships = $memberships->concat($this->contractsEndingBeforeTheirDueDate($gym, $memberships->modelKeys()));

        foreach ($memberships as $membership) {
            try {
                // A membership with no due date yet gets one from today.
                if ($membership->next_billing_date === null) {
                    $membership->forceFill(['next_billing_date' => today()->toDateString()])->save();
                }

                $outcome = $charges->chargeDueMembership($membership);
                $tally[$outcome] = ($tally[$outcome] ?? 0) + 1;

                if ($outcome !== MembershipRenewalChargeService::OUTCOME_SKIPPED) {
                    Log::info('ProcessBilling: Membership processed', [
                        'membership_id' => $membership->id,
                        'outcome' => $outcome,
                    ]);
                }
            } catch (\Throwable $e) {
                $tally['errors']++;

                Log::error('ProcessBilling: Failed to process membership', [
                    'membership_id' => $membership->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Contracts that end at their term and reach their end today (or have
     * passed it) while their next due date is still to come. They are ended
     * tonight like any other: the member's card or Direct Debit subscription
     * is cancelled, and the membership expires once nothing is collecting
     * any more. While GoCardless or Stripe will not stop, the membership
     * stays active, and the stop is tried again on later runs while it is
     * due and after each payment (see
     * MembershipRenewalChargeService::endContractIfFinished).
     *
     * Only the due date used to bring a contract here. For a website card
     * sign-up made before 27 Sep 2026 those two dates can sit a day apart:
     * its contract end was dated in UTC, and each renewal on the gym's own
     * calendar. East of UTC the last due date is the day after the contract
     * end, and Stripe renews that morning, before the run that day. The
     * contract was never ended, and the member paid every month after it.
     * A sign-up made since is dated on the gym's calendar
     * (Membership::nowAtGym), so its contract end and last due date match.
     *
     * A member who has paid more than a day past the contract end keeps
     * that time: a Direct Debit subscription set up before collections were
     * counted on the billing day took one more payment. Their membership
     * ends when the paid time runs out, on its due date.
     *
     * @param  array<int, int|string>  $alreadyDue
     * @return \Illuminate\Support\Collection<int, Membership>
     */
    protected function contractsEndingBeforeTheirDueDate(Gym $gym, array $alreadyDue): \Illuminate\Support\Collection
    {
        try {
            $planIds = MembershipPlan::query()
                ->withoutGlobalScopes()
                ->where('gym_id', $gym->id)
                ->where('commitment_type', MembershipPlan::COMMITMENT_CONTRACT)
                ->pluck('id');

            if ($planIds->isEmpty()) {
                return collect();
            }

            $today = today();

            return Membership::where('gym_id', $gym->id)
                ->whereIn('membership_plan_id', $planIds->all())
                ->whereNotIn('id', $alreadyDue)
                ->where('status', Membership::STATUS_ACTIVE)
                ->where('auto_renew', true)
                ->where('billing_state', '!=', Membership::BILLING_PAST_DUE)
                ->whereNull('cancelled_at')
                ->where(function ($query) use ($today) {
                    $query->whereNull('contract_ends_at')
                        ->orWhereDate('contract_ends_at', '<=', $today->toDateString());
                })
                ->with(['user', 'membershipPlan', 'gym'])
                ->get()
                ->filter(function (Membership $membership) use ($today): bool {
                    $contractEnd = $membership->minimumContractEndDate();
                    if (! $membership->membershipPlan?->endsAfterContract() || ! $contractEnd instanceof Carbon || $contractEnd->gt($today)) {
                        return false;
                    }

                    $nextDue = $membership->next_billing_date?->copy()->startOfDay();

                    return ! $nextDue instanceof Carbon || $nextDue->lte($contractEnd->copy()->addDay());
                })
                ->values();
        } catch (\Throwable $e) {
            // The usual due-date run above still goes ahead.
            Log::error('ProcessBilling: could not look for contracts ending before their due date', [
                'gym_id' => $gym->id,
                'error' => $e->getMessage(),
            ]);

            return collect();
        }
    }

    protected function applyDuePendingPlanChanges(Gym $gym): void
    {
        try {
            $applied = app(MembershipService::class)->applyDuePendingPlanChanges((int) $gym->id);

            if ($applied > 0) {
                Log::info('ProcessBilling: Scheduled plan changes applied', [
                    'gym_id' => $gym->id,
                    'applied' => $applied,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('ProcessBilling: Scheduled plan changes failed', [
                'gym_id' => $gym->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Start the Direct Debit subscriptions that members back from a pause are
     * still waiting for: GoCardless did not answer on the day, or the member
     * owed a period and has paid it since. Done every night, not only on the
     * due date, so the subscription is in place in time for GoCardless to
     * collect on that date. This is the only place the nightly run asks
     * GoCardless for them; the charge step after it only reads whether the
     * mandate must be left alone.
     */
    protected function restartPendingSubscriptions(Gym $gym): void
    {
        try {
            $profiles = MemberBillingProfile::query()
                ->withoutGlobalScopes()
                ->where('gym_id', $gym->id)
                ->where('provider', 'gocardless')
                ->where('metadata', 'like', '%' . MembershipService::SUBSCRIPTION_RESTART_PENDING . '%')
                ->get();
        } catch (\Throwable $e) {
            // The charge step checks each membership again before charging.
            Log::error('ProcessBilling: could not look for Direct Debit subscriptions waiting to restart', [
                'gym_id' => $gym->id,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        $service = app(MembershipService::class);

        foreach ($profiles as $profile) {
            $membershipId = (int) data_get($profile->metadata, MembershipService::SUBSCRIPTION_RESTART_PENDING . '.membership_id');
            // Deleted memberships are read too: the restart step drops
            // theirs, and stops a subscription an earlier request may have
            // made for it.
            $membership = $membershipId > 0
                ? Membership::query()->withoutGlobalScopes()->where('gym_id', $gym->id)->find($membershipId)
                : null;

            if (! $membership) {
                continue;
            }

            try {
                $service->restartPendingGoCardlessSubscription($membership);
            } catch (\Throwable $e) {
                Log::error('ProcessBilling: could not restart a Direct Debit subscription after a pause', [
                    'membership_id' => $membership->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Try again for memberships stuck on a failed payment whose retry clock
     * (Settings > Billing) has run down, or which failed for want of a
     * payment method that has since been added.
     *
     * @param  array<string, int>  $tally
     */
    protected function retryFailedRecurringPayments(Gym $gym, MembershipRenewalChargeService $charges, array &$tally): void
    {
        $memberships = Membership::where('gym_id', $gym->id)
            ->where('status', Membership::STATUS_ACTIVE)
            ->where('auto_renew', true)
            ->where('billing_state', Membership::BILLING_PAST_DUE)
            ->whereNull('cancelled_at')
            ->with(['user', 'membershipPlan', 'gym'])
            ->get();

        foreach ($memberships as $membership) {
            try {
                $outcome = $charges->retryOutstanding($membership);
                if ($outcome === null) {
                    continue;
                }

                $tally['retried']++;
                Log::info('ProcessBilling: Failed payment retried', [
                    'membership_id' => $membership->id,
                    'outcome' => $outcome,
                ]);
            } catch (\Throwable $e) {
                $tally['errors']++;

                Log::error('ProcessBilling: Retry failed', [
                    'membership_id' => $membership->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * One error per active gym on this client node that tonight's run skips
     * because the admin node does not list it for this node. Nothing here
     * starts charging it: if the gym moved away, the node it moved to bills
     * it, and billing this copy as well charged members twice.
     */
    protected function logGymsNotChargedHere(): void
    {
        try {
            $notBilled = Gym::activeGymsNotBilledHere() ?? [];
        } catch (\Throwable $e) {
            Log::warning('ProcessBilling: could not check which gyms on this node are skipped tonight', [
                'error' => $e->getMessage(),
            ]);

            return;
        }

        foreach ($notBilled as $gym) {
            Log::error('ProcessBilling: a gym on this node is not charged tonight, because it is not recorded as hosted on this node. If its members use this node, fix its host record on the admin node (cluster:audit-gym-hosting shows it).', [
                'gym_id' => $gym['id'],
                'gym_uuid' => $gym['uuid'],
                'gym_name' => $gym['name'],
                'reason' => $gym['reason'],
            ]);
        }
    }

    /**
     * Resume memberships whose pause has reached the date staff set for it.
     *
     * Staff pick a resume date when they pause a membership, but nothing ever
     * acted on it: the member stayed paused, was turned away at the door and
     * was not billed until someone remembered to press Resume. The hourly
     * run (ResumeDuePausedMemberships) does most of them soon after each
     * gym's midnight; this catches any left before tonight's charges. If the
     * hourly run is busy, wait for it rather than charge ahead of it.
     */
    protected function resumeDuePauses(): int
    {
        return (new ResumeDuePausedMemberships)->resumeDue(waitSeconds: 300);
    }

    /**
     * Expire old passes and mark dormant members. Both sweeps take every
     * gym in one query, which only reaches the central database: where gyms
     * have databases of their own, they are run once in each gym's.
     *
     * @return array{0: int, 1: int} passes expired, members marked dormant
     */
    protected function expirePassesAndMarkDormant(): array
    {
        if (! TenantContext::gymsHaveOwnDatabases()) {
            return [$this->expirePasses(), $this->identifyDormantMembers()];
        }

        $expired = 0;
        $dormant = 0;

        Gym::query()->hostedOnThisNode()->chunk(10, function ($gyms) use (&$expired, &$dormant) {
            foreach ($gyms as $gym) {
                TenantContext::runForGym($gym, 'ProcessBilling', function () use (&$expired, &$dormant) {
                    $expired += $this->expirePasses();
                    $dormant += $this->identifyDormantMembers();
                });
            }
        });

        return [$expired, $dormant];
    }

    /**
     * Expire passes that have exceeded their validity period.
     */
    protected function expirePasses(): int
    {
        $count = \App\Models\Pass::where('is_active', true)
            ->where('expires_at', '<=', now())
            ->update([
                'is_active' => false,
                'updated_at' => now(),
            ]);

        if ($count > 0) {
            Log::info('ProcessBilling: Expired passes', ['count' => $count]);
        }

        return $count;
    }

    /**
     * Identify members who haven't checked in for 36+ days and mark as dormant.
     */
    protected function identifyDormantMembers(): int
    {
        $threshold = now()->subDays(36);
        $count = 0;

        Membership::where('status', 'active')
            ->whereNull('dormant_at')
            ->whereNull('cancelled_at')
            ->with('user')
            // By id, not by offset: each marked row drops out of this
            // whereNull(dormant_at) set, so offset pages would skip rows.
            ->chunkById(100, function ($memberships) use ($threshold, &$count) {
                foreach ($memberships as $membership) {
                    // Get last check-in
                    $lastCheckIn = \App\Models\CheckIn::where('user_id', $membership->user_id)
                        ->where('gym_id', $membership->gym_id)
                        ->latest('checked_in_at')
                        ->first();

                    // If no check-in ever or last was before threshold
                    $shouldMarkDormant = !$lastCheckIn ||
                        $lastCheckIn->checked_in_at->lt($threshold);

                    // Also check if membership started at least 36 days ago
                    if ($shouldMarkDormant && $membership->start_date->lt($threshold)) {
                        $membership->update([
                            'dormant_at' => now(),
                            'dormant_reason' => 'No check-in for 36+ days',
                        ]);

                        Log::info('ProcessBilling: Member marked as dormant', [
                            'membership_id' => $membership->id,
                            'user_id' => $membership->user_id,
                            'last_check_in' => $lastCheckIn?->checked_in_at?->toDateString(),
                        ]);

                        $count++;
                    }
                }
            });

        return $count;
    }

    /**
     * The job failed to process.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('ProcessBilling: Job failed completely', [
            'error' => $exception->getMessage(),
            'trace' => $exception->getTraceAsString(),
        ]);
    }
}
