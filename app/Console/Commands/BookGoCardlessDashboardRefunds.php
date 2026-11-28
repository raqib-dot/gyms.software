<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\GoCardlessWebhookService;
use Illuminate\Console\Command;

/**
 * Book Direct Debit refunds a gym made from its GoCardless dashboard before
 * the webhook learned to book them.
 *
 * Those refunds only left a status on the payment, so the ledger, reports
 * and the member's receipt still show the money as collected in full, and
 * the app still offers to refund it. This asks GoCardless for each refund's
 * amount and books it like a refund made in the app, with its negative
 * ledger row. It needs GoCardless to answer, so it is a command to run by
 * hand, not a migration. Safe to run any number of times.
 *
 * Each refund is dated on the day GoCardless made it, which is correct for
 * the books but changes the refund totals of report periods that may already
 * be closed. Run it with --dry-run first to see every amount and date.
 *
 * Every refund it looks at is printed, including the ones it did not book
 * and why, so a run that left some behind never reads as complete.
 */
class BookGoCardlessDashboardRefunds extends Command
{
    protected $signature = 'payments:book-gocardless-refunds
        {--gym= : Only this gym id}
        {--dry-run : List the refunds, with their amounts and dates, without booking them}';

    protected $description = 'Book Direct Debit refunds made from the GoCardless dashboard that the payments do not show yet.';

    /**
     * Why a refund was not booked, as printed.
     */
    private const REASONS = [
        'amount_unknown' => 'GoCardless did not give its amount. Run again later.',
        'other_payment' => 'GoCardless says it belongs to a different payment. Check it in the GoCardless dashboard.',
        'nothing_left' => 'the payment has nothing left to refund. Check it in the GoCardless dashboard.',
        'already_booked' => 'it was booked a moment ago, when its webhook arrived.',
    ];

    public function handle(GoCardlessWebhookService $webhooks): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $gymId = (int) $this->option('gym');
        $prefix = $dryRun ? '[dry run] ' : '';
        $booked = 0;
        $notBooked = 0;
        $retryLater = 0;
        $failed = 0;

        $this->warn('Each refund is dated on the day GoCardless made it, so refund totals in past report periods can change.');

        Payment::query()
            ->withoutGlobalScopes()
            ->where('payment_provider', 'gocardless')
            ->where('amount', '>=', 0)
            ->whereNotNull('metadata->provider_refund_statuses')
            ->when($gymId > 0, fn ($query) => $query->where('gym_id', $gymId))
            ->orderBy('id')
            ->chunkById(200, function ($payments) use ($webhooks, $dryRun, $prefix, &$booked, &$notBooked, &$retryLater, &$failed): void {
                foreach ($payments as $payment) {
                    try {
                        $refunds = $webhooks->bookUnbookedRefunds($payment, $dryRun);
                    } catch (\Throwable $e) {
                        $failed++;
                        $this->warn(sprintf('Payment %d: %s', $payment->id, $e->getMessage()));

                        continue;
                    }

                    foreach ($refunds as $refund) {
                        if (! $refund['booked']) {
                            $notBooked++;
                            if ($refund['reason'] === 'amount_unknown') {
                                $retryLater++;
                            }

                            $this->line(sprintf(
                                '%sPayment %d (gym %d): refund %s %s, %s',
                                $prefix,
                                $payment->id,
                                $payment->gym_id,
                                $refund['refund_id'],
                                $dryRun ? 'would not be booked' : 'not booked',
                                self::REASONS[$refund['reason']] ?? 'reason unknown.',
                            ));

                            continue;
                        }

                        $booked++;
                        $this->line(sprintf(
                            '%sPayment %d (gym %d): refund %s, %s on %s, %s.',
                            $prefix,
                            $payment->id,
                            $payment->gym_id,
                            $refund['refund_id'],
                            $refund['amount'] !== null ? $payment->formatMoney($refund['amount']) : 'amount unknown',
                            $refund['refunded_at']?->format('Y-m-d') ?? 'an unknown date',
                            $dryRun ? 'would be booked' : 'booked',
                        ));
                    }
                }
            });

        $this->info($prefix.$booked.($dryRun ? ' refund(s) would be booked.' : ' refund(s) booked.'));
        if ($notBooked > 0) {
            $this->warn($prefix.$notBooked.($dryRun ? ' refund(s) would not be booked.' : ' refund(s) not booked.').' Each one is listed above with the reason.');
        }
        if ($retryLater > 0) {
            $this->warn($retryLater.' of them could not be read from GoCardless. Run again later.');
        }
        if ($failed > 0) {
            $this->warn($failed.' payment(s) could not be checked. Run again later.');
        }

        return self::SUCCESS;
    }
}
