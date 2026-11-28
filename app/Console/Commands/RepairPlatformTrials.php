<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Services\GymBillingSyncService;
use App\Services\StripeBillingConfigService;
use App\Support\Billing\PlatformTrialUsage;
use App\Support\Payments\StripeSubscriptionPeriod;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Stripe\Stripe;
use Stripe\Subscription as StripeSubscription;

/**
 * Puts right gyms whose £0.99 trial was set up before the webhook handled it.
 *
 * Until now only the billing success page set a trial to end after its month
 * and recorded that the gym had used it. An owner who paid and closed the tab,
 * or who pressed "Resume subscription", was left on a trial that renews at
 * the trial price every month, and a gym whose trial had ended could buy it
 * again. For each gym this command:
 *
 *  - records settings.billing.trial_used_at for a gym that is or was on a trial;
 *  - tells Stripe to end a trial subscription that is still set to renew, and
 *    shows the gym as on its trial until the end of the month it has paid for.
 *    Only when Stripe itself shows the trial: the subscription's package
 *    metadata, or its price. Gyms created by an admin start on the trial
 *    package, so the gym's own package is not enough. Unclear cases are
 *    listed for a manual check and left alone.
 *
 * Safe to run more than once: a gym that is already right is left alone.
 *
 * The webhook does not end a trial that has already renewed for months: it
 * logs it and leaves it running, so a paying owner is not locked out without
 * warning. Run --dry-run first, tell each listed owner the date their plan
 * ends, then run this to end those trials.
 */
class RepairPlatformTrials extends Command
{
    protected $signature = 'billing:repair-platform-trials
        {--gym= : Limit the run to a single gym id}
        {--dry-run : Report what would change without changing anything}';

    protected $description = 'Record used £0.99 trials and stop trial subscriptions that are still set to renew.';

    private const ENDED = ['canceled', 'cancelled', 'incomplete_expired'];

    private const TRIAL = PlatformTrialUsage::EVIDENCE_TRIAL;

    private const NOT_TRIAL = PlatformTrialUsage::EVIDENCE_NOT_TRIAL;

    private const UNKNOWN = PlatformTrialUsage::EVIDENCE_UNKNOWN;

    /** @var array<int, array{0: int, 1: string, 2: string}> */
    private array $manualChecks = [];

    /**
     * Gyms whose trial this run sets to end (or would), with the last day of
     * their plan, so support can tell each owner before they lose access.
     *
     * @var array<int, array{0: int, 1: string, 2: string, 3: string}>
     */
    private array $endingTrials = [];

    public function handle(StripeBillingConfigService $stripeBillingConfig, GymBillingSyncService $billingSync): int
    {
        $secret = trim((string) ($stripeBillingConfig->resolveConfig()['secret'] ?? ''));
        if ($secret === '') {
            $this->error('Stripe is not configured on this node, so trial subscriptions cannot be checked.');

            return self::FAILURE;
        }

        Stripe::setApiKey($secret);
        $dryRun = (bool) $this->option('dry-run');

        $query = Gym::query()->hostedOnThisNode()->orderBy('id');
        $gymId = trim((string) ($this->option('gym') ?? ''));
        if ($gymId !== '') {
            $query->whereKey((int) $gymId);
        }

        $rows = [];
        $failures = 0;
        $this->manualChecks = [];
        $this->endingTrials = [];

        foreach ($query->cursor() as $gym) {
            try {
                $changes = $this->repair($gym, $dryRun, $billingSync);
            } catch (\Throwable $e) {
                $failures++;
                Log::warning('Could not repair a gym trial', [
                    'gym_id' => $gym->id,
                    'error' => $e->getMessage(),
                ]);
                $this->warn("Gym {$gym->id}: could not check its trial ({$e->getMessage()}).");

                continue;
            }

            if ($changes === []) {
                continue;
            }

            $rows[] = [$gym->id, (string) $gym->name, implode('; ', $changes)];

            if (! $dryRun) {
                Log::info('Repaired gym trial', [
                    'gym_id' => $gym->id,
                    'changes' => $changes,
                ]);
            }
        }

        if ($rows !== []) {
            $this->table(['Gym', 'Name', $dryRun ? 'Would change' : 'Changed'], $rows);
        }

        $count = count($rows);
        $this->info($dryRun ? "{$count} gym(s) would change." : "{$count} gym(s) changed.");

        if ($this->endingTrials !== []) {
            // These owners have been paying the trial price, some for months.
            // Their plan stops on the date shown, so tell them first.
            $this->warn($dryRun
                ? 'These gyms would lose their plan on the date shown. Tell each owner before you run this without --dry-run.'
                : 'These gyms lose their plan on the date shown unless they choose a paid plan. Make sure each owner knows.');
            $this->table(['Gym', 'Name', 'Subscription', 'Plan ends'], $this->endingTrials);
            Log::warning($dryRun ? 'Gym trials that would be set to end' : 'Gym trials set to end', [
                'gyms' => array_map(static fn (array $row): array => [
                    'gym_id' => $row[0],
                    'gym_name' => $row[1],
                    'subscription_id' => $row[2],
                    'plan_ends' => $row[3],
                ], $this->endingTrials),
            ]);
        }

        if ($this->manualChecks !== []) {
            $this->warn('These gyms are on the trial package here, but Stripe does not show their subscription as the trial. Their subscription was not changed. Check them by hand.');
            $this->table(['Gym', 'Name', 'Subscription'], $this->manualChecks);
            Log::warning('Gym trials that need a manual check', [
                'gyms' => array_map(static fn (array $row): array => [
                    'gym_id' => $row[0],
                    'subscription_id' => $row[2],
                ], $this->manualChecks),
            ]);
        }

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<int, string> what changed (or would change)
     */
    private function repair(Gym $gym, bool $dryRun, GymBillingSyncService $billingSync): array
    {
        $changes = [];
        $updates = [];

        $subscriptionId = trim((string) $gym->stripe_subscription_id);
        if ($subscriptionId !== '' && PlatformTrialUsage::isTrialPackageId($gym->gym_package_id)) {
            $subscription = StripeSubscription::retrieve($subscriptionId);
            $status = strtolower((string) ($subscription->status ?? ''));
            $evidence = in_array($status, self::ENDED, true)
                ? self::NOT_TRIAL
                : PlatformTrialUsage::trialEvidence($subscription);

            if ($evidence === self::UNKNOWN) {
                // Admin-created gyms start on the trial package, so the local
                // package alone does not show that Stripe bills the trial.
                // Ending a paid subscription by mistake would lock the gym out.
                $this->manualChecks[] = [$gym->id, (string) $gym->name, $subscriptionId];
            }

            if ($evidence === self::TRIAL) {
                if (! (bool) ($subscription->cancel_at_period_end ?? false)) {
                    $planEnds = StripeSubscriptionPeriod::currentPeriodEndsAt($subscription)?->toDateString() ?? 'unknown';
                    if (! $dryRun) {
                        $subscription = StripeSubscription::update($subscriptionId, ['cancel_at_period_end' => true]);
                    }
                    $changes[] = "set {$subscriptionId} to end after this month (plan ends {$planEnds})";
                    $this->endingTrials[] = [$gym->id, (string) $gym->name, $subscriptionId, $planEnds];
                }

                // Only a trial Stripe shows as paid runs as a trial here. One
                // that is past due or unpaid keeps the status it has.
                if (in_array((string) $gym->subscription_status, ['active', 'cancelling'], true)
                    && in_array($status, ['active', 'trialing'], true)) {
                    $updates['subscription_status'] = 'trial';
                    $changes[] = "status {$gym->subscription_status} to trial";
                }

                // The trial ends with the month Stripe has been paid for. A
                // stored end date can be older than that: the success page set
                // it for month one, and a trial that was resumed has since
                // renewed. Keeping the old date would lock the gym out of a
                // month it has paid for as soon as its status turns to trial.
                $trialEndsAt = $this->trialEndsAt($gym, $subscription);
                if ($trialEndsAt !== null
                    && ($gym->trial_ends_at === null || $gym->trial_ends_at->timestamp !== $trialEndsAt->timestamp)) {
                    $updates['trial_ends_at'] = $trialEndsAt;
                    $changes[] = $gym->trial_ends_at === null
                        ? 'trial end date set to ' . $trialEndsAt->toDateString()
                        : 'trial end date moved to ' . $trialEndsAt->toDateString();
                }
            }
        }

        if (! PlatformTrialUsage::hasUsed($gym) && PlatformTrialUsage::wasOnTrial($gym)) {
            PlatformTrialUsage::markUsed($gym, $updates);
            $changes[] = 'trial recorded as used';
        }

        if (! $dryRun && $updates !== []) {
            $gym->update($updates);
            // The admin node keeps its own copy of each gym's plan status.
            $billingSync->syncToAdmin($gym->fresh() ?? $gym);
        }

        return $changes;
    }

    /**
     * When a trial Stripe still bills should end: the end of the period
     * Stripe has been paid for. Without that, a stored date that has not
     * passed is kept, and a missing or past one falls back to the local
     * period end or a month from now, so a live subscription is never shown
     * as a trial that has already ended.
     */
    private function trialEndsAt(Gym $gym, object $subscription): ?\Illuminate\Support\Carbon
    {
        $periodEnd = StripeSubscriptionPeriod::currentPeriodEndsAt($subscription);
        if ($periodEnd !== null) {
            return \Illuminate\Support\Carbon::instance($periodEnd);
        }

        if ($gym->trial_ends_at !== null && $gym->trial_ends_at->isFuture()) {
            return null;
        }

        if ($gym->subscription_ends_at !== null && $gym->subscription_ends_at->isFuture()) {
            return \Illuminate\Support\Carbon::instance($gym->subscription_ends_at);
        }

        return now()->addMonthNoOverflow();
    }
}
