<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Services\StripeBillingConfigService;
use App\Services\StripeSubscriptionLinkResetService;
use Illuminate\Console\Command;

class ResetStaleStripeSubscriptionLinks extends Command
{
    protected $signature = 'billing:reset-stale-stripe-links
        {--gym= : Limit the sweep to a single gym id}
        {--dry-run : Report what would be reset without changing anything}';

    protected $description = 'Clear gym Stripe subscription links that the current Stripe keys can no longer bill.';

    public function handle(
        StripeBillingConfigService $stripeBillingConfig,
        StripeSubscriptionLinkResetService $stripeLinkReset,
    ): int {
        $stripeConfig = $stripeBillingConfig->resolveConfig();

        if (trim((string) ($stripeConfig['secret'] ?? '')) === '') {
            $this->error('Stripe is not configured on this node, so links cannot be verified.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $query = Gym::query()
            ->where(function ($query): void {
                $query->whereNotNull('stripe_subscription_id')
                    ->orWhereNotNull('stripe_customer_id');
            })
            ->orderBy('id');

        $gymId = trim((string) ($this->option('gym') ?? ''));
        if ($gymId !== '') {
            $query->whereKey((int) $gymId);
        }

        $gyms = $query->get();

        if ($gyms->isEmpty()) {
            $this->info('No gyms with a stored Stripe link.');

            return self::SUCCESS;
        }

        $rows = [];
        $affected = 0;

        foreach ($gyms as $gym) {
            $subscriptionId = trim((string) $gym->stripe_subscription_id);

            $reason = $dryRun
                ? $stripeLinkReset->diagnose($gym, $stripeConfig)['reason']
                : $stripeLinkReset->resetIfUnusable($gym, $stripeConfig)['reason'];

            if ($reason === null) {
                continue;
            }

            $affected++;
            $rows[] = [
                $gym->id,
                (string) $gym->name,
                $subscriptionId !== '' ? $subscriptionId : '—',
                $stripeLinkReset->describeReason($reason),
            ];
        }

        if ($rows !== []) {
            $this->table(['Gym', 'Name', 'Subscription', 'Reason'], $rows);
        }

        $this->info($dryRun
            ? "{$affected} of {$gyms->count()} gym(s) would have their Stripe link reset."
            : "{$affected} of {$gyms->count()} gym(s) had their Stripe link reset.");

        return self::SUCCESS;
    }
}
