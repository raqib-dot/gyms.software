<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\Transaction;
use App\Services\StripeChargeRefundRecorder;
use App\Services\StripeRefundService;
use Illuminate\Console\Command;

/**
 * Card refunds a gym made in its Stripe dashboard before the app recorded
 * them.
 *
 * The till could not refund a card payment and sent staff to the Stripe
 * dashboard, and charge.refunded was not handled, so none of those refunds
 * reached the app. Their sales still count at full value in the takings and
 * reports. Stripe does not send an answered event again, so this reads each
 * gym's refunds back from Stripe.
 *
 * Without --apply it only lists them. With --apply each one is booked once
 * (a refund already booked is skipped, so it is safe to run again) and its
 * sale is marked refunded. Stock and memberships are not changed: staff may
 * have put them right by hand since, so the sales to check are listed.
 */
class BookStripeDashboardRefunds extends Command
{
    protected $signature = 'stripe:book-dashboard-refunds
        {--gym= : only this gym id}
        {--days=180 : how far back to look}
        {--apply : book them; without this the command only lists them}';

    protected $description = 'Book card refunds gyms made in their Stripe dashboard that the app never recorded';

    public function handle(StripeRefundService $stripeRefunds, StripeChargeRefundRecorder $recorder): int
    {
        $apply = (bool) $this->option('apply');
        $since = now()->subDays(max(1, (int) $this->option('days')))->getTimestamp();
        $gymId = $this->option('gym') !== null ? (int) $this->option('gym') : null;

        $connections = GymPaymentConnection::query()
            ->where('provider', 'stripe')
            ->where('status', 'connected')
            ->whereNotNull('provider_account_id')
            ->when($gymId !== null, fn ($query) => $query->where('gym_id', $gymId))
            ->orderBy('gym_id')
            ->get();

        $rows = [];
        $toCheck = [];

        foreach ($connections as $connection) {
            $gym = Gym::query()->withoutGlobalScopes()->find((int) $connection->gym_id);
            $account = trim((string) $connection->provider_account_id);

            if (! $gym instanceof Gym || $account === '') {
                continue;
            }

            // One gym's problem (a revoked key, Stripe down) must not stop
            // the others, or a run on deploy.
            try {
                foreach ($this->chargesWithRefunds($stripeRefunds->refundsCreatedSince($gym, $account, $since)) as $charge) {
                    $found = $recorder->unbooked($gym, $account, $charge);
                    if ($found['payment'] === null || $found['refunds'] === []) {
                        continue;
                    }

                    $outcome = $apply ? $recorder->record($gym, $account, $charge, afterTheFact: true) : 'listed';
                    $payment = $found['payment'];

                    foreach ($found['refunds'] as $refund) {
                        $rows[] = [(int) $gym->id, (int) $payment->id, $refund['id'], number_format($refund['amount'], 2), $outcome];
                    }

                    if ($payment->transaction_id && $this->soldStockOrMembership((int) $payment->transaction_id)) {
                        $toCheck[] = sprintf('Gym %d, sale %d: check the stock and any membership it sold.', (int) $gym->id, (int) $payment->transaction_id);
                    }
                }
            } catch (\Throwable $e) {
                $this->warn(sprintf('Gym %d: refunds could not be read from Stripe (%s).', (int) $gym->id, $e->getMessage()));
            }
        }

        if ($rows === []) {
            $this->info('No card refunds made in Stripe are missing.');

            return self::SUCCESS;
        }

        $this->table(['Gym', 'Payment', 'Stripe refund', 'Amount', $apply ? 'Result' : 'Status'], $rows);

        foreach (array_unique($toCheck) as $line) {
            $this->line($line);
        }

        if (! $apply) {
            $this->line('Nothing was booked. Run again with --apply to book them.');
        }

        return self::SUCCESS;
    }

    /**
     * The refunds grouped by the charge they gave back, shaped like the
     * charge in a charge.refunded event.
     *
     * @param  array<int, object>  $refunds
     * @return array<int, object>
     */
    private function chargesWithRefunds(array $refunds): array
    {
        $charges = [];

        foreach ($refunds as $refund) {
            $chargeId = trim((string) data_get($refund, 'charge', ''));
            if ($chargeId === '') {
                continue;
            }

            $charges[$chargeId] ??= (object) [
                'id' => $chargeId,
                'payment_intent' => (string) data_get($refund, 'payment_intent', ''),
                'currency' => (string) data_get($refund, 'currency', ''),
                'refunds' => (object) ['data' => [], 'has_more' => false],
            ];
            $charges[$chargeId]->refunds->data[] = $refund;
        }

        return array_values($charges);
    }

    private function soldStockOrMembership(int $transactionId): bool
    {
        $sale = Transaction::query()->withoutGlobalScopes()->with('items')->find($transactionId);

        return $sale instanceof Transaction && $sale->items->contains(
            fn ($item): bool => ! empty($item->product_id) || ! empty($item->membership_plan_id)
        );
    }
}
