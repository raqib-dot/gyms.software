<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Support's way through a refused member delete.
 *
 * Deleting a member first stops their GoCardless or Stripe subscription and
 * refuses when it cannot. When the gym has disconnected GoCardless or Stripe,
 * or the subscription is in an account other than the one connected now, we
 * can neither cancel it nor hear back when the gym cancels it themselves, so
 * the delete would be refused for good. Once the gym has cancelled it in the
 * right provider account, this marks it stopped here and staff can delete
 * the member as normal.
 *
 * It changes our records only. It never cancels anything at the provider,
 * so check the provider account before running it with --apply. A gym that
 * is still connected should use the normal delete, which cancels at the
 * provider, so those need --force, and --force needs --subscription to name
 * the one subscription support checked. With --apply the member's
 * subscriptions must all be at one gym, or --gym must name it.
 */
class MarkMemberBillingStopped extends Command
{
    protected $signature = 'members:mark-billing-stopped
        {user : the member\'s user id}
        {--gym= : only their subscription at this gym id}
        {--subscription= : only this GoCardless or Stripe subscription id (needed with --force)}
        {--apply : mark the subscriptions stopped (without it, only lists them)}
        {--force : also mark a subscription at a gym still connected to that provider}';

    protected $description = 'Mark a member\'s GoCardless or Stripe subscription stopped after the gym cancelled it in their own account';

    private const STOPPED_STATUSES = ['cancelled', 'canceled', 'finished', 'expired', 'incomplete_expired'];

    public function handle(): int
    {
        $userId = (int) $this->argument('user');
        $onlySubscription = trim((string) $this->option('subscription'));

        if (! MemberBillingProfile::storageReady()) {
            $this->error('Billing profiles are not available on this node.');

            return self::FAILURE;
        }

        $profiles = MemberBillingProfile::query()
            ->withoutGlobalScopes()
            ->where('user_id', $userId)
            ->when($this->option('gym') !== null, fn ($query) => $query->where('gym_id', (int) $this->option('gym')))
            ->when($onlySubscription !== '', fn ($query) => $query->where('provider_subscription_id', $onlySubscription))
            ->whereIn('provider', ['gocardless', 'stripe'])
            ->whereNotNull('provider_subscription_id')
            ->where('provider_subscription_id', '!=', '')
            ->where(fn ($query) => $query->whereNull('subscription_status')
                ->orWhereNotIn('subscription_status', self::STOPPED_STATUSES))
            ->get();

        if ($profiles->isEmpty()) {
            $this->info($onlySubscription !== ''
                ? 'This member has no live subscription '.$onlySubscription.'. Nothing to do.'
                : 'This member has no subscription that still looks live. Nothing to do.');

            return self::SUCCESS;
        }

        $connected = $profiles->mapWithKeys(fn (MemberBillingProfile $profile) => [
            $profile->id => $this->stillConnected((int) $profile->gym_id, (string) $profile->provider),
        ]);

        $this->table(
            ['Gym', 'Provider', 'Subscription', 'Status here', 'Gym still connected'],
            $profiles->map(fn (MemberBillingProfile $profile) => [
                $profile->gym_id,
                $profile->provider,
                $profile->provider_subscription_id,
                $profile->subscription_status ?: '-',
                $connected[$profile->id] ? 'yes' : 'no',
            ])->all()
        );

        if (! $this->option('apply')) {
            $this->line('Nothing was changed. This does not cancel anything at GoCardless or Stripe.');
            $this->line('Check in the gym\'s GoCardless or Stripe account that each subscription above is cancelled, then run again with --apply.');

            return self::SUCCESS;
        }

        // --force marks a subscription the connected account could still be
        // collecting, so it must name the one support checked. Marking every
        // live subscription also marked a card subscription still charging
        // in the connected Stripe account next to a Direct Debit held in an
        // old GoCardless account, and the retried delete then skipped Stripe
        // and removed the member while Stripe kept charging them.
        if ($this->option('force') && $onlySubscription === '') {
            $this->error('--force needs --subscription= set to the id of the subscription you checked is cancelled. Nothing was changed.');

            return self::FAILURE;
        }

        if ($this->option('gym') === null && $profiles->pluck('gym_id')->unique()->count() > 1) {
            $this->error('This member has subscriptions at more than one gym. Run again with --gym= for one gym at a time. Nothing was changed.');

            return self::FAILURE;
        }

        if (! $this->option('force') && $connected->contains(true)) {
            $this->error('The gym is still connected to GoCardless or Stripe for a subscription above. Nothing was changed.');
            $this->line('Ask staff to delete the member again first. That cancels the subscription at the provider.');
            $this->line('If the delete says the subscription is not in the account connected now, check it is cancelled in the other account, then run again with --force and --subscription= set to its id.');

            return self::FAILURE;
        }

        foreach ($profiles as $profile) {
            $subscriptionId = trim((string) $profile->provider_subscription_id);
            $previousStatus = $profile->subscription_status;

            $profile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();

            if ($profile->provider === 'gocardless') {
                Membership::query()
                    ->withoutGlobalScopes()
                    ->where('gym_id', $profile->gym_id)
                    ->where('user_id', $userId)
                    ->where('gocardless_subscription_id', $subscriptionId)
                    ->update(['gocardless_subscription_id' => null]);
            }

            $details = [
                'gym_id' => (int) $profile->gym_id,
                'user_id' => $userId,
                'provider' => $profile->provider,
                'subscription_id' => $subscriptionId,
                'previous_status' => $previousStatus,
                'gym_still_connected' => (bool) $connected[$profile->id],
            ];

            Log::warning('Support marked a member subscription stopped without cancelling it at the provider', $details);

            try {
                AuditLog::logCustomEvent(
                    'member_billing_marked_stopped',
                    $profile,
                    (int) $profile->gym_id,
                    $details,
                    'Marked stopped by support after the gym cancelled it in their own account.'
                );
            } catch (\Throwable $e) {
                Log::warning('Could not write the audit log for a subscription marked stopped', $details + ['error' => $e->getMessage()]);
            }
        }

        $this->info('Marked '.$profiles->count().' subscription(s) stopped. Staff can now delete the member.');

        return self::SUCCESS;
    }

    private function stillConnected(int $gymId, string $provider): bool
    {
        if (! GymPaymentConnection::storageReady()) {
            return false;
        }

        return GymPaymentConnection::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gymId)
            ->where('provider', $provider)
            ->where('status', 'connected')
            ->exists();
    }
}
