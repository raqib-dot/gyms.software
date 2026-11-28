<?php

namespace App\Services\Reports;

use App\Models\Payment;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Money given back to customers in a date window, each refund dated by when
 * it was given. Every gym report that takes refunds off revenue reads them
 * from here, so the dashboard, the reports overview, the membership report,
 * the revenue report and its CSV all agree on one figure for one period.
 *
 * A payment only keeps a running refund_amount and, in refunded_at, the time
 * of its latest refund. Reading those put every refund on a payment on the
 * day of the last one: 5 given back on Monday and 10 on Wednesday showed as
 * 15 on Wednesday, and Monday's revenue quietly went back up. So each refund
 * is read from its own ledger row, the negative refund_entry payment that
 * PaymentService::refundPaymentRecord writes per refund, dated by that row's
 * refunded_at. The till's Z-report counts refunds the same way
 * (PosOperationsController::refundTotals).
 *
 * Refunds written without a ledger row (a till sale refunded through
 * TransactionService, a GoCardless chargeback) leave no refund_events entry
 * either. For those the running total and refunded_at are all there is, so
 * they are read that way. A refund with no refunded_at at all falls back to
 * the payment's own date rather than dropping out of every report.
 *
 * One payment can carry both kinds: part refunded through the ledger, then
 * more through the till's refund-a-sale path or a chargeback, or the other
 * way round. Skipping every payment with refund_events dropped that other
 * part from every report. So the part of the running total that the payment's
 * refund_events do not explain is counted as a refund without a ledger row,
 * on the payment's refunded_at.
 *
 * Every method takes $originals: a Payment query for the payments whose
 * refunds count, already narrowed to the gym and to any report filters.
 */
final class RefundsGivenBack
{
    /** When a refund with no ledger row is counted. */
    public const UNTRACKED_REFUND_DATE = 'COALESCE(payments.refunded_at, payments.processed_at, payments.created_at)';

    /**
     * One ledger row per refund given back in the window. The money given
     * back is ABS(payments.amount) and the moment is payments.refunded_at.
     */
    public static function tracked(int $gymId, Builder $originals, Carbon $from, Carbon $to): Builder
    {
        $ledgerRows = static fn (): Builder => Payment::forGym($gymId)
            ->where('payments.metadata->refund_entry', true)
            // A GoCardless refund the bank fails or sends back is undone by
            // GoCardlessWebhookService::handleRefundEvent: its ledger row is
            // kept for the record but marked failed and refund_reversed. The
            // gym has that money again, so it is not a refund any more.
            ->where(static fn ($query) => $query
                ->whereNull('payments.status')
                ->orWhere('payments.status', '<>', 'failed'))
            ->whereNull('payments.metadata->refund_reversed')
            ->whereBetween('payments.refunded_at', [$from, $to]);

        // Find the few refunds given in the window first, then ask which of
        // the payments they came back from pass the report's filters, by id.
        // Matching them against a subquery over every filtered payment made
        // each call read all of a gym's payments, and the revenue report's
        // category filter ran its own lookup for each of those payments.
        $originalByLedgerRow = $ledgerRows()
            ->toBase()
            ->selectRaw("payments.id as ledger_id, JSON_UNQUOTE(JSON_EXTRACT(payments.metadata, '$.refund_for_payment_id')) as original_id")
            ->get()
            ->mapWithKeys(static fn ($row): array => [(int) $row->ledger_id => (int) $row->original_id])
            ->filter()
            ->all();

        $keptOriginals = $originalByLedgerRow === []
            ? []
            : array_flip((clone $originals)
                ->whereIn('payments.id', array_values(array_unique($originalByLedgerRow)))
                ->pluck('payments.id')
                ->map(static fn ($id): int => (int) $id)
                ->all());

        $ledgerIds = array_keys(array_filter(
            $originalByLedgerRow,
            static fn (int $originalId): bool => isset($keptOriginals[$originalId]),
        ));

        return $ledgerRows()->whereIn('payments.id', $ledgerIds);
    }

    /**
     * Payments that may hold a refund without a ledger row, dated in the
     * window by UNTRACKED_REFUND_DATE. How much of each one's refund_amount
     * that is comes from withoutLedgerRow(); untrackedRefunds() does both.
     */
    public static function untracked(Builder $originals, Carbon $from, Carbon $to): Builder
    {
        return (clone $originals)
            ->where('payments.refund_amount', '>', 0)
            ->where(static fn ($query) => $query
                ->whereNull('payments.metadata->refund_entry')
                ->orWhere('payments.metadata->refund_entry', false))
            ->whereRaw(self::UNTRACKED_REFUND_DATE.' BETWEEN ? AND ?', [$from, $to]);
    }

    /**
     * The part of a payment's running refund total with no ledger row behind
     * it. refundPaymentRecord writes a refund_events entry and a ledger row
     * together, in one database transaction, so the live refund_events add up
     * to what tracked() counts. A refund the bank failed or sent back is taken
     * off refund_amount and its entry is marked failed or funds_returned, so
     * it is left out on both sides.
     */
    public static function withoutLedgerRow(Payment $payment): float
    {
        $metadata = is_array($payment->metadata) ? $payment->metadata : [];
        $events = is_array($metadata['refund_events'] ?? null) ? $metadata['refund_events'] : [];

        $loggedPence = 0;
        foreach ($events as $event) {
            if (! is_array($event)) {
                continue;
            }
            if (in_array((string) ($event['provider_status'] ?? ''), ['failed', 'funds_returned'], true)) {
                continue;
            }
            $loggedPence += (int) round((float) ($event['amount'] ?? 0) * 100);
        }

        // In pence, so refunds of 0.10 and 0.20 against 0.30 leave nothing
        // behind rather than a float crumb.
        $leftPence = (int) round((float) $payment->refund_amount * 100) - $loggedPence;

        return $leftPence > 0 ? $leftPence / 100 : 0.0;
    }

    /**
     * Every refund without a ledger row in the window, oldest payment first.
     *
     * @return list<array{at: mixed, day: string, reference: string, method: string, amount: float, currency: string}>
     */
    private static function untrackedRefunds(Builder $originals, Carbon $from, Carbon $to): array
    {
        $refunds = [];

        foreach (self::untracked($originals, $from, $to)->orderBy('payments.id')->cursor() as $row) {
            $amount = self::withoutLedgerRow($row);
            if ($amount <= 0) {
                continue;
            }

            // The stored value, so the day is the one DATE() gives for the
            // same column in the tracked query and the rest of each report.
            $stored = $row->getRawOriginal('refunded_at')
                ?? $row->getRawOriginal('processed_at')
                ?? $row->getRawOriginal('created_at');

            $refunds[] = [
                'at' => $row->refunded_at ?? $row->processed_at ?? $row->created_at,
                'day' => substr((string) $stored, 0, 10),
                'reference' => (string) ($row->payment_reference ?: $row->id),
                'method' => (string) $row->payment_method,
                'amount' => round($amount, 2),
                'currency' => strtoupper(trim((string) $row->currency)),
            ];
        }

        return $refunds;
    }

    public static function total(int $gymId, Builder $originals, Carbon $from, Carbon $to): float
    {
        $tracked = (float) self::tracked($gymId, $originals, $from, $to)
            ->selectRaw('COALESCE(SUM(ABS(payments.amount)), 0) as agg_total')
            ->value('agg_total');

        $untracked = array_sum(array_column(self::untrackedRefunds($originals, $from, $to), 'amount'));

        return round($tracked + $untracked, 2);
    }

    /**
     * Refund totals and counts per day, keyed by Y-m-d.
     *
     * @return array<string, array{total: float, count: int}>
     */
    public static function byDay(int $gymId, Builder $originals, Carbon $from, Carbon $to): array
    {
        $tracked = self::tracked($gymId, $originals, $from, $to)
            ->selectRaw('DATE(payments.refunded_at) as agg_day, SUM(ABS(payments.amount)) as agg_total, COUNT(*) as agg_count')
            ->groupBy('agg_day')
            ->toBase()
            ->get();

        $days = [];
        foreach ($tracked as $row) {
            $day = substr((string) $row->agg_day, 0, 10);
            $days[$day] ??= ['total' => 0.0, 'count' => 0];
            $days[$day]['total'] += (float) $row->agg_total;
            $days[$day]['count'] += (int) $row->agg_count;
        }

        foreach (self::untrackedRefunds($originals, $from, $to) as $refund) {
            $days[$refund['day']] ??= ['total' => 0.0, 'count' => 0];
            $days[$refund['day']]['total'] += $refund['amount'];
            $days[$refund['day']]['count']++;
        }

        return $days;
    }

    /**
     * Every refund in the window as its own line, oldest first, for exports.
     * Each line names the payment the money came back from.
     *
     * @return list<array{at: Carbon, reference: string, method: string, amount: float, currency: string}>
     */
    public static function lines(int $gymId, Builder $originals, Carbon $from, Carbon $to): array
    {
        $lines = [];

        foreach (self::tracked($gymId, $originals, $from, $to)->orderBy('payments.id')->cursor() as $row) {
            $metadata = is_array($row->metadata) ? $row->metadata : [];
            $reference = (string) ($metadata['refund_for_payment_reference'] ?? '');

            $lines[] = [
                'at' => $row->refunded_at,
                'reference' => $reference !== ''
                    ? $reference
                    : (string) ($metadata['refund_for_payment_id'] ?? $row->payment_reference ?: $row->id),
                'method' => (string) $row->payment_method,
                'amount' => round(abs((float) $row->amount), 2),
                'currency' => strtoupper(trim((string) $row->currency)),
            ];
        }

        foreach (self::untrackedRefunds($originals, $from, $to) as $refund) {
            unset($refund['day']);
            $lines[] = $refund;
        }

        usort($lines, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $lines;
    }
}
