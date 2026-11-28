<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mark Direct Debits that were refunded in full as refunded again.
     *
     * A payment refunded in full before GoCardless paid it out was set back
     * to succeeded by the paid_out event that followed, so it showed as
     * collected with a refund of the whole amount. Only a full refund sets
     * refunded, so a succeeded GoCardless payment whose refunds add up to
     * the whole amount is one of these. Only the status changes: the refund
     * and its ledger row are already right. Running it twice changes
     * nothing, because a repaired payment is no longer succeeded.
     *
     * A payment with a refund that failed or bounced is left alone. The
     * money came back to the gym, and when the refund's amount could not be
     * read the bounce took nothing off, so the refund can look like the
     * whole amount while none of it was paid out. So is a payment whose
     * refunds are not noted on it: every refund the app books notes itself.
     *
     * This is the copy for a gym on its own database: tenant:migrate runs it
     * against the gym's schema, where its payments live. It does nothing on
     * a schema whose payments table lacks these columns.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way: the rows
        // stay as they were.
        try {
            if (! Schema::hasTable('payments')) {
                return;
            }

            foreach (['payment_provider', 'status', 'amount', 'refund_amount', 'metadata'] as $column) {
                if (! Schema::hasColumn('payments', $column)) {
                    return;
                }
            }

            $candidates = DB::table('payments')
                ->where('payment_provider', 'gocardless')
                ->where('status', 'succeeded')
                ->where('amount', '>', 0)
                // Compared in pence, as Payment::processRefund does.
                ->whereRaw('ROUND(refund_amount * 100) >= ROUND(amount * 100)')
                ->orderBy('id')
                ->get(['id', 'metadata']);

            $ids = [];
            $skipped = [];
            foreach ($candidates as $row) {
                if (! $this->refundsWentOut($row->metadata)) {
                    $skipped[] = (int) $row->id;

                    continue;
                }

                $ids[] = (int) $row->id;
            }

            if ($skipped !== []) {
                Log::warning('Left GoCardless payments refunded in full as succeeded: a refund on each failed or bounced, or its refunds are not noted on it.', [
                    'payment_ids' => $skipped,
                ]);
            }

            if ($ids === []) {
                return;
            }

            $updates = ['status' => 'refunded'];
            if (Schema::hasColumn('payments', 'updated_at')) {
                $updates['updated_at'] = now();
            }

            foreach (array_chunk($ids, 200) as $chunk) {
                DB::table('payments')
                    ->whereIn('id', $chunk)
                    ->where('status', 'succeeded')
                    ->update($updates);
            }

            Log::info('Marked GoCardless payments refunded in full as refunded again.', [
                'payment_ids' => $ids,
            ]);
        } catch (\Throwable $e) {
            Log::error('Could not mark GoCardless payments refunded in full as refunded during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Whether the payment notes its refunds and GoCardless said none of them
     * failed or bounced.
     */
    private function refundsWentOut(mixed $metadata): bool
    {
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }

        if (! is_array($metadata)) {
            return false;
        }

        $refundIds = $metadata['provider_refund_ids'] ?? [];
        $refundEvents = $metadata['refund_events'] ?? [];
        if ((! is_array($refundIds) || $refundIds === []) && (! is_array($refundEvents) || $refundEvents === [])) {
            return false;
        }

        $statuses = $metadata['provider_refund_statuses'] ?? [];
        foreach (is_array($statuses) ? $statuses : [] as $status) {
            if (in_array((string) $status, ['failed', 'funds_returned'], true)) {
                return false;
            }
        }

        foreach (is_array($refundEvents) ? $refundEvents : [] as $event) {
            if (is_array($event) && in_array((string) ($event['provider_status'] ?? ''), ['failed', 'funds_returned'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Nothing to undo: these payments were refunded in full.
     */
    public function down(): void
    {
    }
};
