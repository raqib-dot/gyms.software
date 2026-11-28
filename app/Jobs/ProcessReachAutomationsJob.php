<?php

namespace App\Jobs;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\ReachAutomationSetting;
use App\Services\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessReachAutomationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * How far back the "membership ended" automation looks. The job runs
     * nightly, so a few days covers a missed run; without a limit, switching
     * the automation on emailed every member whose membership had ever ended.
     */
    private const ENDED_LOOKBACK_DAYS = 7;

    public function handle(): void
    {
        // Only gyms this node hosts. A gym moved to a dedicated node leaves a
        // stale copy of its members here; emailing from that copy sent every
        // automation twice, built from out-of-date memberships.
        Gym::query()->active()->hostedOnThisNode()->chunk(20, function ($gyms) {
            foreach ($gyms as $gym) {
                if (!$gym->hasFeature('reach')) {
                    continue;
                }

                TenantContext::setCurrentGym($gym->id);

                $this->queueRenewedMemberships($gym->id);
                $this->queueExpiringMemberships($gym->id);
                $this->queueEndedMemberships($gym->id);
            }
        });
    }

    private function queueRenewedMemberships(int $gymId): void
    {
        $setting = ReachAutomationSetting::query()
            ->where('automation_key', 'membership_renewal')
            ->first();

        if (!$setting || !$setting->enabled || !$setting->reach_email_template_id) {
            return;
        }

        $since = now()->subDay();

        Membership::query()
            ->active()
            ->where(function ($query) use ($since): void {
                // Renewed by hand: at the desk, the kiosk, the till, or Pay
                // & Renew. Or renewed by itself: a card or Direct Debit
                // payment for a later period came in. renewed_at is not
                // stamped for those, so they were never emailed.
                $query->where('renewed_at', '>=', $since)
                    ->orWhereHas('payments', function ($payments) use ($since): void {
                        $payments->automaticRenewals()->where('payments.processed_at', '>=', $since);
                    });
            })
            ->select('id')
            ->chunkById(200, function ($memberships) use ($gymId) {
                foreach ($memberships as $membership) {
                    SendReachAutomationEmailJob::dispatch($gymId, 'membership_renewal', $membership->id);
                }
            });
    }

    private function queueExpiringMemberships(int $gymId): void
    {
        $setting = ReachAutomationSetting::query()
            ->where('automation_key', 'membership_expiring')
            ->first();

        if (!$setting || !$setting->enabled || !$setting->reach_email_template_id) {
            return;
        }

        $daysAhead = 7;
        $targetDate = now()->addDays($daysAhead)->toDateString();

        Membership::query()
            ->active()
            ->where('auto_renew', false)
            // Cancelled at the end of the period: the member is leaving, and
            // gets the "membership ended" email, not a reminder to renew.
            // Someone who gave notice and has paid again since is staying.
            ->notLeaving()
            ->whereDate('end_date', $targetDate)
            ->select('id')
            ->chunkById(200, function ($memberships) use ($gymId) {
                foreach ($memberships as $membership) {
                    SendReachAutomationEmailJob::dispatch($gymId, 'membership_expiring', $membership->id);
                }
            });
    }

    private function queueEndedMemberships(int $gymId): void
    {
        $setting = ReachAutomationSetting::query()
            ->where('automation_key', 'membership_ended')
            ->first();

        if (!$setting || !$setting->enabled || !$setting->reach_email_template_id) {
            return;
        }

        $today = today()->toDateString();
        $earliest = today()->subDays(self::ENDED_LOOKBACK_DAYS)->toDateString();

        Membership::query()
            ->where('auto_renew', false)
            ->whereNotNull('end_date')
            ->whereDate('end_date', '<', $today)
            ->whereDate('end_date', '>=', $earliest)
            ->whereIn('status', ['active', 'expired'])
            // Someone who has already bought a new membership has not left;
            // telling them their membership ended would be wrong. That
            // includes a new membership that is paused, still being set up,
            // or bought at the desk and waiting for reception to take the
            // money, not only an active one.
            ->whereNotExists(function ($query) use ($today): void {
                $query->selectRaw('1')
                    ->from('memberships as current_memberships')
                    ->whereColumn('current_memberships.user_id', 'memberships.user_id')
                    ->whereColumn('current_memberships.id', '!=', 'memberships.id')
                    ->whereNull('current_memberships.deleted_at')
                    ->whereIn('current_memberships.status', [
                        Membership::STATUS_ACTIVE,
                        Membership::STATUS_PAUSED,
                        Membership::STATUS_PENDING,
                        Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
                    ])
                    ->where(function ($current) use ($today): void {
                        $current->whereNull('current_memberships.end_date')
                            ->orWhereDate('current_memberships.end_date', '>=', $today);
                    });
            })
            ->select('id')
            ->chunkById(200, function ($memberships) use ($gymId) {
                foreach ($memberships as $membership) {
                    SendReachAutomationEmailJob::dispatch($gymId, 'membership_ended', $membership->id);
                }
            });
    }
}
