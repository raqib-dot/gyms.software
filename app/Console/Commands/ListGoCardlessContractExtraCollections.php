<?php

namespace App\Console\Commands;

use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Services\GoCardlessClientFactory;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Direct Debit contracts that GoCardless will charge once more than they
 * should.
 *
 * A member who joined on the 29th, 30th or 31st is collected on the 28th.
 * Subscriptions set up before the fix counted each 28th up to the contract
 * end, so a 12-month contract got a 13th collection a few days before it
 * ended. GoCardless cannot change a subscription's count. The app cancels
 * the subscription once the last payment the contract owes is confirmed,
 * which also cancels the 13th payment if it has not gone to the bank. One
 * that already has is still taken: the app lets the member use the month
 * it buys, and the contract ends when it runs out. This lists them, so the
 * gym can decide: let it be collected, cancel the payment in GoCardless
 * while it is still pending submission, or refund it.
 *
 * Read-only: it changes nothing here or in GoCardless.
 */
class ListGoCardlessContractExtraCollections extends Command
{
    protected $signature = 'gocardless:contract-extra-collections
        {--gym= : only this gym id}';

    protected $description = 'List Direct Debit contracts whose GoCardless subscription collects after the contract ends';

    public function handle(GoCardlessClientFactory $clients): int
    {
        $gymId = $this->option('gym') !== null ? (int) $this->option('gym') : null;

        $planIds = MembershipPlan::query()
            ->withoutGlobalScopes()
            ->where('commitment_type', MembershipPlan::COMMITMENT_CONTRACT)
            ->where('contract_end_behaviour', MembershipPlan::CONTRACT_END_END)
            ->when($gymId !== null, fn ($query) => $query->where('gym_id', $gymId))
            ->pluck('id');

        if ($planIds->isEmpty()) {
            $this->components->info('No contract plans end at their term. Nothing to check.');

            return self::SUCCESS;
        }

        // Still running, or ended recently enough that the extra payment
        // may still be refunded.
        $memberships = Membership::query()
            ->withoutGlobalScopes()
            ->with(['membershipPlan' => fn ($query) => $query->withoutGlobalScopes(), 'user' => fn ($query) => $query->withoutGlobalScopes()])
            ->whereIn('membership_plan_id', $planIds)
            ->whereIn('status', [Membership::STATUS_ACTIVE, Membership::STATUS_EXPIRED])
            ->where(function ($query): void {
                $query->whereNull('contract_ends_at')
                    ->orWhere('contract_ends_at', '>=', today()->subDays(60)->toDateString());
            })
            ->orderBy('gym_id')
            ->orderBy('id')
            ->get();

        $rows = [];
        $unreadable = 0;

        foreach ($memberships as $membership) {
            $plan = $membership->membershipPlan;
            $contractEnd = $membership->minimumContractEndDate();
            $billingDay = MembershipPlan::billingDayFor($membership);

            // Only a billing day a short month can cut, on a plan billed by
            // the month or longer.
            if (! $plan instanceof MembershipPlan || ! $contractEnd instanceof Carbon || $billingDay === null || $billingDay < 29
                || in_array(MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period), ['daily', 'weekly', 'per_session'], true)) {
                continue;
            }

            $afterEnd = static fn (Carbon $chargeDate): bool => $plan->dueDateOnBillingDay($chargeDate, $billingDay)->gte($contractEnd);

            // Already written down by the payments.created webhook.
            $recordedDates = [];
            $recorded = Payment::query()
                ->withoutGlobalScopes()
                ->where('membership_id', (int) $membership->id)
                ->where('payment_provider', 'gocardless')
                ->where('metadata->source', 'gocardless_webhook')
                ->whereNotIn('status', ['cancelled', 'failed'])
                ->whereNotNull('scheduled_date')
                ->get();

            foreach ($recorded as $payment) {
                $chargeDate = Carbon::parse($payment->scheduled_date)->startOfDay();
                if (! $afterEnd($chargeDate)) {
                    continue;
                }

                $recordedDates[] = $chargeDate->toDateString();
                $rows[] = $this->row($membership, $contractEnd, (string) data_get($payment->metadata, 'provider_subscription_id', ''), $chargeDate,
                    (float) $payment->amount, (string) $payment->currency,
                    $payment->status === 'succeeded'
                        ? 'Paid. Refund it in GoCardless if the gym agrees.'
                        : 'Not paid yet. Cancel it in GoCardless before it is submitted.');
            }

            // Still to come: read from the subscription itself.
            $profile = MemberBillingProfile::query()
                ->withoutGlobalScopes()
                ->where('gym_id', (int) $membership->gym_id)
                ->where('user_id', (int) $membership->user_id)
                ->where('provider', 'gocardless')
                ->first();
            $subscriptionId = trim((string) ($profile?->provider_subscription_id ?: $membership->gocardless_subscription_id));
            $subscriptionStatus = strtolower(trim((string) $profile?->subscription_status));
            if ($subscriptionId === '' || in_array($subscriptionStatus, ['cancelled', 'finished', 'expired'], true)) {
                continue;
            }

            try {
                $upcoming = $this->upcomingPayments($clients, (int) $membership->gym_id, $subscriptionId);
            } catch (\Throwable $e) {
                $unreadable++;
                $this->components->warn("Could not read subscription {$subscriptionId} (membership {$membership->id}) from GoCardless: {$e->getMessage()}");

                continue;
            }

            foreach ($upcoming as [$chargeDate, $amountMinor]) {
                if (! $afterEnd($chargeDate) || in_array($chargeDate->toDateString(), $recordedDates, true)) {
                    continue;
                }

                $rows[] = $this->row($membership, $contractEnd, $subscriptionId, $chargeDate, $amountMinor / 100,
                    (string) ($plan->currency ?: 'GBP'), 'Not made yet. Cancel it in GoCardless once it appears.');
            }
        }

        if ($rows === []) {
            $this->components->info($unreadable > 0
                ? 'Nothing found, but some subscriptions could not be read from GoCardless (see above).'
                : 'No Direct Debit payments are due after a contract ends.');

            return self::SUCCESS;
        }

        $this->components->warn(count($rows).' Direct Debit payment(s) are for a month after the contract ends. A member who pays can use that month, and their membership ends when it is over.');
        $this->table(['Gym', 'Membership', 'Member', 'Contract ends', 'Subscription', 'Charge date', 'Amount', 'State'], $rows);

        return self::SUCCESS;
    }

    /**
     * @return array<int, string|int>
     */
    private function row(Membership $membership, Carbon $contractEnd, string $subscriptionId, Carbon $chargeDate, float $amount, string $currency, string $state): array
    {
        $member = $membership->user;

        return [
            (int) $membership->gym_id,
            (int) $membership->id,
            trim((string) ($member?->name ?? '')).($member?->email ? ' <'.$member->email.'>' : ''),
            $contractEnd->toDateString(),
            $subscriptionId,
            $chargeDate->toDateString(),
            number_format($amount, 2).' '.strtoupper($currency),
            $state,
        ];
    }

    /**
     * The subscription's next collections, as GoCardless lists them.
     *
     * @return array<int, array{0: Carbon, 1: int}>
     */
    private function upcomingPayments(GoCardlessClientFactory $clients, int $gymId, string $subscriptionId): array
    {
        $connection = GymPaymentConnection::findForGym($gymId, 'gocardless', 'connected', latest: true);
        if (! $connection instanceof GymPaymentConnection) {
            throw new \RuntimeException('the gym has no GoCardless connection');
        }

        $subscription = $clients->makeForConnection($connection)->subscriptions()->get($subscriptionId);
        $status = strtolower(trim((string) $this->read($subscription, 'status')));
        if (in_array($status, ['cancelled', 'finished'], true)) {
            return [];
        }

        $upcoming = [];
        foreach ((array) ($this->read($subscription, 'upcoming_payments') ?? []) as $payment) {
            $date = trim((string) $this->read($payment, 'charge_date'));
            if ($date === '') {
                continue;
            }

            $upcoming[] = [Carbon::parse($date)->startOfDay(), (int) $this->read($payment, 'amount')];
        }

        return $upcoming;
    }

    private function read(mixed $resource, string $key): mixed
    {
        if (is_array($resource)) {
            return $resource[$key] ?? null;
        }

        if (is_object($resource)) {
            try {
                return $resource->{$key} ?? null;
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }
}
