<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Models\Gym;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Money the tills handed back between two moments, and what they sold.
 *
 * The today chip, the Z-report, the shift close and the Order Hub all take
 * refunds off what was sold. They read them here so they all take off the same
 * figure: before this lived in one controller, the Order Hub never took refunds
 * off at all and showed a different "today" from the chip beside it.
 */
class PosRefundTotals
{
    /**
     * Sales the till counts as sold. A refund moves a sale to refunded or
     * partially_refunded, but it was still sold: gross keeps it and the refund
     * is reported, and taken off, once on its own line.
     */
    public const SOLD_STATUSES = ['completed', 'partially_refunded', 'refunded'];

    /**
     * Every sale a gym has sold, refunded ones included, with parked bills,
     * voided sales and orders not yet completed left out.
     *
     * The today chip and the Order Hub both read the sold side from here. The
     * hub used to count every sale marked paid, voided and parked ones too,
     * while the chip counted by status, so the two only agreed while those
     * happened to be the same sales.
     *
     * It goes by the sale's status, not its payment_status, as the chip and
     * the Z-report always have. A sale marked completed that is still waiting
     * to be paid (the Order Hub's unsettled tab) is counted. Counting only
     * paid sales would change all three figures, so it is left for the owner
     * to decide.
     *
     * Named explicitly rather than left to the tenant scope: a software admin
     * has no tenant bound, so the scope applies nothing.
     */
    public static function soldSales(Gym $gym): EloquentBuilder
    {
        return Transaction::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->whereNull('deleted_at')
            ->where('type', 'sale')
            ->where('is_held', false)
            ->whereIn('status', self::SOLD_STATUSES);
    }

    /**
     * The window is when the money was handed back, not when the sale was rung
     * up: cash refunded today for last week's sale still comes out of today's
     * drawer.
     *
     * Each refund is counted from its own ledger row (the negative refund_entry
     * payment PaymentService::refundPaymentRecord writes per refund). The
     * original payment only keeps a running refund_amount and the moment of the
     * latest refund, so reading that would count a part refunded yesterday
     * again when the rest is refunded today.
     *
     * Refunds written some other way (Payment::processRefund on its own) leave
     * no ledger row and no refund_events history. For those the running total
     * and refunded_at are all there is, so they are counted that way.
     *
     * A null register means every sale in the gym.
     *
     * @return array{count: int, total: float}
     */
    public function between(Gym $gym, ?int $registerId, Carbon $from, Carbon $to, ?string $method = null): array
    {
        $base = fn (): QueryBuilder => DB::table('payments')
            ->join('transactions', 'transactions.id', '=', 'payments.transaction_id')
            ->whereNull('payments.deleted_at')
            ->whereNull('transactions.deleted_at')
            ->where('payments.gym_id', $gym->id)
            ->when(
                $registerId !== null,
                static fn ($query) => $query->where('transactions.pos_register_id', $registerId),
                static fn ($query) => $query->where('transactions.type', 'sale')->where('transactions.is_held', false)
            )
            ->when($method !== null, static fn ($query) => $query->where('payments.payment_method', $method))
            ->whereBetween('payments.refunded_at', [$from, $to]);

        // A GoCardless refund the bank fails or sends back is undone by
        // GoCardlessWebhookService::handleRefundEvent: its ledger row is kept
        // for the record but marked failed and refund_reversed. The gym has
        // that money again, so it must not come off the till.
        $logged = $base()
            ->where('payments.metadata->refund_entry', true)
            ->where(static fn ($query) => $query
                ->whereNull('payments.status')
                ->orWhere('payments.status', '<>', 'failed'))
            ->whereNull('payments.metadata->refund_reversed')
            ->selectRaw('COUNT(*) as refund_count')
            ->selectRaw('COALESCE(SUM(ABS(payments.amount)), 0) as refund_total')
            ->first();

        $unlogged = $base()
            ->where(static fn ($query) => self::withoutRefundEntries($query))
            ->whereNull('payments.metadata->refund_events')
            ->where('payments.refund_amount', '>', 0)
            ->selectRaw('COUNT(*) as refund_count')
            ->selectRaw('COALESCE(SUM(payments.refund_amount), 0) as refund_total')
            ->first();

        return [
            'count' => (int) ($logged->refund_count ?? 0) + (int) ($unlogged->refund_count ?? 0),
            'total' => round((float) ($logged->refund_total ?? 0) + (float) ($unlogged->refund_total ?? 0), 2),
        ];
    }

    /**
     * Every refund through PaymentService::refundPaymentRecord writes a
     * negative payments row flagged refund_entry. It records money going back,
     * not money taken.
     */
    public static function withoutRefundEntries(QueryBuilder $query): QueryBuilder
    {
        return $query
            ->whereNull('payments.metadata->refund_entry')
            ->orWhere('payments.metadata->refund_entry', false);
    }
}
