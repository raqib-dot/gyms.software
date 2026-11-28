<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Services\MembershipRenewalChargeService;
use App\Services\MembershipRenewalPreferenceService;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Stops a Direct Debit or card subscription still collecting from a member
 * whose contract the nightly run has ended.
 *
 * Before 27 Sep 2026 the nightly run ended a contract at its term even when
 * GoCardless or Stripe would not cancel the member's subscription (a
 * timeout, a disconnected account, a subscription in the gym's old
 * account). The membership was expired, so nothing tried again, and the
 * member went on paying every month while being turned away at the door.
 * The run now keeps such a contract going until the subscription stops;
 * this finds the ones it ended before that and tries the stop again.
 *
 * Left alone: a member with another membership at the gym that is running,
 * paused or waiting to start, whose payments the subscription may be for.
 *
 * Our records can also show a subscription as collecting when GoCardless or
 * Stripe cancelled it long ago and the webhook saying so was missed. Those
 * are told apart: the provider says so when asked to cancel it. Only the
 * ones really stopped here are reported as stopped.
 *
 * Each membership gets one entry in its history saying what happened, so
 * staff can see it, with the payments recorded since the contract ended
 * (the ones staff may need to refund). A subscription stopped here is
 * marked stopped, so running this again does nothing more for it.
 *
 * It calls GoCardless and Stripe, so it is run by hand, not on deploy. After
 * deploying, on the admin node and then on each client node:
 *
 *     php artisan memberships:stop-collection-after-ended-contracts --dry-run
 *     php artisan memberships:stop-collection-after-ended-contracts
 */
class StopCollectionAfterEndedContracts extends Command
{
    protected $signature = 'memberships:stop-collection-after-ended-contracts
        {--gym= : Only this gym id}
        {--dry-run : List what would be stopped without calling GoCardless or Stripe}';

    protected $description = 'Stop Direct Debit and card subscriptions still collecting from members whose contract has ended';

    /** Marks this command's history entries, one per membership and outcome. */
    private const HISTORY_KEY = 'ended_contract_collection';

    private const OUTCOME_STOPPED = 'stopped';

    private const OUTCOME_ALREADY_STOPPED = 'already_stopped';

    private const OUTCOME_STILL_COLLECTING = 'still_collecting';

    public function handle(MembershipRenewalChargeService $charges, MembershipRenewalPreferenceService $preferences): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $gymOption = $this->option('gym');
        $found = 0;
        $stopped = 0;
        $alreadyStopped = 0;
        $stillRunning = 0;

        if (! MemberBillingProfile::storageReady()) {
            $this->warn('Billing profile storage is not ready, so nothing can be checked.');

            return self::SUCCESS;
        }

        $planIds = MembershipPlan::query()
            ->withoutGlobalScopes()
            ->where('commitment_type', MembershipPlan::COMMITMENT_CONTRACT)
            ->where('contract_end_behaviour', MembershipPlan::CONTRACT_END_END)
            ->pluck('id');

        // Only gyms billed from this node: a copy of a gym hosted elsewhere
        // must not reach into its GoCardless or Stripe account.
        $gymIds = Gym::query()
            ->withoutGlobalScopes()
            ->hostedOnThisNode()
            ->when(filled($gymOption), fn ($query) => $query->whereKey((int) $gymOption))
            ->pluck('id');

        if ($planIds->isEmpty() || $gymIds->isEmpty()) {
            $this->info('No ended contracts to check.');

            return self::SUCCESS;
        }

        Membership::query()
            ->withoutGlobalScopes()
            ->whereIn('gym_id', $gymIds->all())
            ->whereIn('membership_plan_id', $planIds->all())
            ->where('status', Membership::STATUS_EXPIRED)
            ->where('auto_renew', false)
            ->whereNotNull('expired_at')
            ->whereNull('deleted_at')
            ->with(['gym', 'membershipPlan'])
            ->chunkById(100, function ($memberships) use ($charges, $preferences, $dryRun, &$found, &$stopped, &$alreadyStopped, &$stillRunning): void {
                foreach ($memberships as $membership) {
                    try {
                        $live = $this->stillCollecting($membership, $preferences);
                        if ($live === []) {
                            continue;
                        }

                        $found++;
                        $taken = $this->paymentsSinceContractEnded($membership);
                        $this->line(sprintf(
                            'Membership %d (gym %d): %s still collecting after the contract ended%s',
                            $membership->id,
                            $membership->gym_id,
                            implode(' and ', $live),
                            $taken['count'] > 0
                                ? sprintf('; %s since %s', $this->paymentsSummary($taken), $taken['since'])
                                : '',
                        ));

                        if ($dryRun) {
                            continue;
                        }

                        $result = $charges->stopProviderSubscriptions($membership);
                        $after = $this->stillCollecting($membership, $preferences);

                        if ($after !== []) {
                            $stillRunning++;
                            $this->putSubscriptionIdBack($membership, $after);
                            $this->record($membership, $after[0], self::OUTCOME_STILL_COLLECTING, $taken);
                            $this->warn("Membership {$membership->id}: could not be stopped.");

                            continue;
                        }

                        $stoppedNow = array_values(array_diff($live, $result['already_stopped']));
                        if ($stoppedNow === []) {
                            // GoCardless or Stripe had cancelled it already;
                            // only our records were behind.
                            $alreadyStopped++;
                            $this->record($membership, $live[0], self::OUTCOME_ALREADY_STOPPED, $taken);
                            $this->line("Membership {$membership->id}: already cancelled at the provider; records updated.");

                            continue;
                        }

                        $stopped++;
                        $this->record($membership, $stoppedNow[0], self::OUTCOME_STOPPED, $taken);
                        $this->line("Membership {$membership->id}: stopped.");
                    } catch (\Throwable $e) {
                        Log::warning('Could not stop a subscription left running after a contract ended', [
                            'membership_id' => $membership->id,
                            'error' => $e->getMessage(),
                        ]);
                        $this->warn("Membership {$membership->id}: {$e->getMessage()}");
                    }
                }
            });

        $this->info($dryRun
            ? "{$found} ended contracts still have a subscription collecting. Nothing was changed."
            : "{$found} ended contracts had a subscription collecting: {$stopped} stopped, {$alreadyStopped} already cancelled at GoCardless or Stripe, {$stillRunning} could not be stopped.");

        return self::SUCCESS;
    }

    /**
     * The providers still collecting from this member, when no other
     * membership of theirs at the gym could be what they pay for.
     *
     * @return list<string>
     */
    private function stillCollecting(Membership $membership, MembershipRenewalPreferenceService $preferences): array
    {
        $otherMembership = Membership::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $membership->gym_id)
            ->where('user_id', $membership->user_id)
            ->whereKeyNot($membership->getKey())
            ->whereNull('deleted_at')
            ->whereIn('status', [
                Membership::STATUS_ACTIVE,
                Membership::STATUS_PAUSED,
                Membership::STATUS_PENDING,
                Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
            ])
            ->exists();

        if ($otherMembership) {
            return [];
        }

        // Stripe was told to stop at the contract's end already and raises
        // no further invoice.
        return array_values(array_filter(
            $preferences->providersStillCollecting($membership),
            function (string $provider) use ($membership): bool {
                if ($provider !== 'stripe') {
                    return true;
                }

                $profile = MemberBillingProfile::findForGymMember((int) $membership->gym_id, (int) $membership->user_id, 'stripe');
                $subscriptionId = trim((string) $profile?->provider_subscription_id);

                return (string) data_get($profile?->metadata, MembershipRenewalChargeService::PROFILE_STOPS_AT_CONTRACT_END.'.subscription_id') !== $subscriptionId;
            },
        ));
    }

    /**
     * GoCardless and Stripe payments recorded as taken from the member on or
     * after the day the membership ended: money for time they were no
     * longer let in for. Payments on another of their memberships are left
     * out.
     *
     * @return array{count: int, totals: array<string, float>, since: string}
     */
    private function paymentsSinceContractEnded(Membership $membership): array
    {
        $none = ['count' => 0, 'totals' => [], 'since' => ''];

        $endedOn = $membership->end_date ?? $membership->contract_ends_at;
        if (! $endedOn instanceof Carbon) {
            return $none;
        }
        $endedOn = $endedOn->copy()->startOfDay();

        $payments = Payment::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $membership->gym_id)
            ->where('user_id', $membership->user_id)
            ->where(function ($query) use ($membership): void {
                $query->where('membership_id', $membership->id)->orWhereNull('membership_id');
            })
            ->whereIn('payment_provider', ['gocardless', 'stripe'])
            ->where('status', 'succeeded')
            ->get()
            ->filter(function (Payment $payment) use ($endedOn): bool {
                $takenOn = $payment->scheduled_date ?? $payment->processed_at ?? $payment->created_at;

                return $takenOn instanceof \DateTimeInterface
                    && Carbon::instance($takenOn)->startOfDay()->gte($endedOn);
            });

        $totals = [];
        foreach ($payments as $payment) {
            $currency = strtoupper(trim((string) ($payment->currency ?: $membership->currency ?: 'GBP')));
            $totals[$currency] = ($totals[$currency] ?? 0.0) + (float) $payment->amount;
        }

        return ['count' => $payments->count(), 'totals' => $totals, 'since' => $endedOn->format('j M Y')];
    }

    /**
     * "2 payments totalling £60.00", or "1 payment of £30.00".
     *
     * @param  array{count: int, totals: array<string, float>, since: string}  $taken
     */
    private function paymentsSummary(array $taken): string
    {
        $amounts = [];
        foreach ($taken['totals'] as $currency => $total) {
            $amounts[] = PlatformCurrency::format($total, $currency);
        }

        return $taken['count'] === 1
            ? '1 payment of '.implode(' and ', $amounts)
            : sprintf('%d payments totalling %s', $taken['count'], implode(' and ', $amounts));
    }

    /**
     * cancelProviderSubscriptions() clears the id even when the cancel
     * failed. Put back while the Direct Debit is still collecting, staff
     * can see which one it is. Not when only Stripe is left.
     *
     * @param  list<string>  $stillCollecting
     */
    private function putSubscriptionIdBack(Membership $membership, array $stillCollecting): void
    {
        if (filled($membership->gocardless_subscription_id) || ! in_array('gocardless', $stillCollecting, true)) {
            return;
        }

        $profile = MemberBillingProfile::findForGymMember((int) $membership->gym_id, (int) $membership->user_id, 'gocardless');
        $subscriptionId = trim((string) $profile?->provider_subscription_id);
        if ($subscriptionId !== '') {
            $membership->forceFill(['gocardless_subscription_id' => $subscriptionId])->save();
        }
    }

    /**
     * @param  array{count: int, totals: array<string, float>, since: string}  $taken
     */
    private function record(Membership $membership, string $provider, string $outcome, array $taken): void
    {
        try {
            $alreadyRecorded = AuditLog::query()
                ->withoutGlobalScopes()
                ->where('auditable_type', Membership::class)
                ->where('auditable_id', $membership->id)
                ->where('event', AuditLog::EVENT_MEMBERSHIP_CHANGE)
                ->where('new_values->'.self::HISTORY_KEY, $outcome)
                ->exists();

            if ($alreadyRecorded) {
                return;
            }

            $service = $provider === 'stripe' ? 'Stripe' : 'GoCardless';
            $payments = $provider === 'stripe' ? 'card subscription' : 'Direct Debit';
            $endedOn = ($membership->end_date ?? $membership->contract_ends_at)?->format('j M Y');
            $contract = $endedOn !== null ? 'the contract ended on '.$endedOn : 'the contract ended';

            $notes = match ($outcome) {
                self::OUTCOME_STOPPED => "The member's {$payments} was still collecting after {$contract}. It has now been stopped with {$service}.",
                self::OUTCOME_ALREADY_STOPPED => "Our records showed the member's {$payments} as still collecting after {$contract}. {$service} had already cancelled it, so nothing needed stopping. Our records now show it as stopped.",
                default => "The member's {$payments} is still collecting although {$contract}, and we could not stop it. "
                    ."Cancel it in your {$service} account, then ask our support team to mark it as stopped.",
            };

            if ($taken['count'] > 0) {
                $notes .= ' '.ucfirst($this->paymentsSummary($taken))." {$this->wereOrWas($taken['count'])} taken on or after {$taken['since']}. Check whether they should be refunded.";
            }

            AuditLog::query()->create([
                'gym_id' => $membership->gym_id,
                'user_id' => null,
                'auditable_type' => Membership::class,
                'auditable_id' => $membership->id,
                'event' => AuditLog::EVENT_MEMBERSHIP_CHANGE,
                'old_values' => ['status' => $membership->status],
                'new_values' => [
                    'status' => $membership->status,
                    self::HISTORY_KEY => $outcome,
                    'provider' => $provider,
                    'payments_since_contract_ended' => $taken['count'],
                    'amount_since_contract_ended' => $taken['totals'],
                ],
                'user_agent' => 'System: '.$this->getName(),
                'notes' => $notes,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Could not record a subscription left running after a contract ended', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function wereOrWas(int $count): string
    {
        return $count === 1 ? 'was' : 'were';
    }
}
