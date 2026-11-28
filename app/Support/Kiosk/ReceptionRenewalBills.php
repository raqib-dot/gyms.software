<?php

namespace App\Support\Kiosk;

use App\Models\Membership;
use App\Models\Transaction;
use App\Services\Pos\PosSaleService;
use Illuminate\Support\Facades\Log;

/**
 * The bills a sign-in kiosk leaves for reception when a member taps
 * "Pay at reception" on the renewal screen.
 *
 * Each one waits on the till's pay-at-counter list until reception rings it
 * up. When the member settles the same debt another way first, the bill has
 * to go, or reception charges them a second time for money already paid.
 * Ringing it up also adds a period, because by then the membership no
 * longer looks like it owes anything.
 *
 * Voided from three places, which between them cover how a debt gets paid
 * here: MembershipBillingStateService::recordSuccess (a missed payment paid,
 * for example by a Direct Debit retry or at the kiosk), clearPastDue, and
 * MembershipService::renewMembership (a renewal sold at the kiosk or rung up
 * at the till). A membership switched back on by hand, without a renewal,
 * keeps its bill: that is staff's call, not a payment.
 */
final class ReceptionRenewalBills
{
    /** The origin checkInRenewalPayAtReception writes on the bill. */
    public const ORIGIN = 'kiosk_checkin_renewal';

    public const VOID_REASON = 'Paid another way before reception took the payment.';

    /**
     * Void the open reception bills for a membership that no longer owes
     * anything. Returns how many were voided.
     *
     * Leaves them alone unless the membership is active and owes nothing:
     * past due, waiting for reception, expired or cancelled all keep the
     * bill. Never throws: a failure here must not undo the payment that was
     * just recorded.
     */
    public static function voidSettled(Membership $membership): int
    {
        try {
            if ((string) $membership->status !== Membership::STATUS_ACTIVE
                || $membership->isPastDue()
                || $membership->isAwaitingReceptionPayment()) {
                return 0;
            }

            $open = Transaction::query()
                ->withoutGlobalScopes()
                ->where('gym_id', (int) $membership->gym_id)
                ->where('membership_id', (int) $membership->id)
                ->where('source', PosSaleService::RECALL_SOURCE)
                ->where('payment_status', 'pending')
                ->whereIn('status', [Transaction::STATUS_PENDING, Transaction::STATUS_AWAITING_RECEPTION_PAYMENT])
                ->get();

            $voided = 0;

            foreach ($open as $bill) {
                // Only the renewal screen's bills. A sign-up or a staff sale
                // handed to the till is for something not yet paid for.
                $payload = json_decode((string) $bill->staff_notes, true);
                if (! is_array($payload) || ($payload['origin'] ?? null) !== self::ORIGIN) {
                    continue;
                }

                $bill->forceFill([
                    'status' => 'voided',
                    'voided_at' => now(),
                    'void_reason' => self::VOID_REASON,
                ])->save();

                $voided++;
            }

            return $voided;
        } catch (\Throwable $e) {
            Log::warning('Could not void a kiosk reception bill that was paid another way.', [
                'membership_id' => (int) $membership->id,
                'error' => $e->getMessage(),
            ]);

            return 0;
        }
    }
}
