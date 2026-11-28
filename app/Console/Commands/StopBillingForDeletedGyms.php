<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Services\StripeBillingConfigService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Stripe\Stripe;
use Stripe\Subscription as StripeSubscription;

/**
 * Platform subscriptions still charging for gyms that were deleted.
 *
 * Deleting a gym used to remove our rows and nothing at Stripe, so the gym's
 * platform subscription kept renewing on the former owner's card. With the gym
 * row gone it no longer showed in Platform Billing or MRR. This lists every
 * live platform subscription whose gym (metadata gym_uuid) no longer exists on
 * this admin node, and with --apply cancels them the way a delete now does.
 *
 * Read-only without --apply. Safe to run again: a cancelled subscription is
 * no longer live, so it is not picked up a second time. Subscriptions that do
 * not name a gym are never touched.
 */
class StopBillingForDeletedGyms extends Command
{
    protected $signature = 'billing:stop-deleted-gym-subscriptions
        {--apply : cancel the subscriptions listed (without it, only lists them)}';

    protected $description = 'Find and cancel platform Stripe subscriptions still charging for deleted gyms';

    /** Stripe subscription statuses that can never bill again. */
    private const ENDED_STATUSES = ['canceled', 'cancelled', 'incomplete_expired'];

    public function handle(StripeBillingConfigService $stripeBillingConfig): int
    {
        // Only the admin node knows every gym. A client node would see the
        // other nodes' gyms as deleted.
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            $this->error('Run this on the admin node. It is the only node that knows every gym.');

            return self::FAILURE;
        }

        $secret = trim((string) ($stripeBillingConfig->resolveConfig()['secret'] ?? ''));
        if ($secret === '') {
            $this->error('Stripe is not set up on this server.');

            return self::FAILURE;
        }

        Stripe::setApiKey($secret);
        $apply = (bool) $this->option('apply');

        try {
            $orphans = $this->findSubscriptionsOfDeletedGyms();
        } catch (\Throwable $e) {
            $this->error('Could not list subscriptions from Stripe: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($orphans === []) {
            $this->info('No live platform subscription belongs to a deleted gym.');

            return self::SUCCESS;
        }

        $rows = [];
        $cancelled = 0;
        foreach ($orphans as $subscription) {
            $outcome = 'would cancel';

            if ($apply) {
                try {
                    $subscription->cancel();
                    $cancelled++;
                    $outcome = 'cancelled';

                    Log::info('Cancelled a platform subscription of a deleted gym', [
                        'subscription_id' => (string) $subscription->id,
                        'gym_uuid' => $this->gymUuid($subscription),
                    ]);
                } catch (\Throwable $e) {
                    $outcome = 'failed: '.mb_substr($e->getMessage(), 0, 120);
                }
            }

            $rows[] = [
                (string) $subscription->id,
                (string) ($subscription->status ?? ''),
                $this->gymUuid($subscription),
                (string) ($subscription->customer ?? ''),
                $outcome,
            ];
        }

        $this->table(['Subscription', 'Status', 'Gym uuid', 'Customer', 'Outcome'], $rows);

        if (! $apply) {
            $this->line('Nothing was changed. Check the list in Stripe, then run again with --apply to cancel them.');

            return self::SUCCESS;
        }

        $this->info("Cancelled {$cancelled} of ".count($orphans).' subscription(s).');

        return $cancelled === count($orphans) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array<int, StripeSubscription>
     */
    private function findSubscriptionsOfDeletedGyms(): array
    {
        $orphans = [];

        foreach (StripeSubscription::all(['status' => 'all', 'limit' => 100])->autoPagingIterator() as $subscription) {
            $status = strtolower(trim((string) ($subscription->status ?? '')));
            if (in_array($status, self::ENDED_STATUSES, true)) {
                continue;
            }

            $gymUuid = $this->gymUuid($subscription);
            if ($gymUuid === '') {
                continue;
            }

            // A gym in the bin can still be restored, so it counts as present.
            $gymStillHere = Gym::withTrashed()->where('uuid', $gymUuid)->exists()
                || Gym::withTrashed()->where('stripe_subscription_id', (string) $subscription->id)->exists();

            if (! $gymStillHere) {
                $orphans[] = $subscription;
            }
        }

        return $orphans;
    }

    private function gymUuid(StripeSubscription $subscription): string
    {
        return trim((string) data_get($subscription, 'metadata.gym_uuid', ''));
    }
}
