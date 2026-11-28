<?php

namespace App\Services;

use App\Models\Membership;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;

/**
 * Writes down a missed membership payment the member paid from the portal
 * with "Pay now" (a Stripe Checkout on the gym's connected account).
 *
 * Two things call this: the member's browser coming back from Checkout, and
 * Stripe's checkout.session.completed webhook for members who paid and never
 * came back. Whichever arrives first records the payment and clears the
 * past-due state; the other finds it already recorded and does nothing.
 */
class MemberPayNowRecorder
{
    public function __construct(
        protected MembershipBillingStateService $billingState,
    ) {
    }

    /**
     * @param  array{session_id: string, payment_intent_id: string, customer_id: string, amount: float, currency: string}  $paid
     * @return Payment|null the new payment, or null when it was already recorded
     */
    public function record(Membership $membership, array $paid): ?Payment
    {
        $providerIds = array_values(array_filter([$paid['payment_intent_id'], $paid['session_id']]));

        return DB::connection($membership->getConnectionName())->transaction(function () use ($membership, $paid, $providerIds): ?Payment {
            // The webhook and the member's return can land at the same moment.
            // Holding the membership row makes the second one wait, then see
            // the payment the first one wrote, so it is not recorded twice.
            $locked = Membership::query()->whereKey($membership->id)->lockForUpdate()->first() ?? $membership;

            $alreadyRecorded = Payment::query()
                ->where('payment_provider', 'stripe')
                ->whereIn('provider_payment_id', $providerIds)
                ->exists();

            if ($alreadyRecorded) {
                return null;
            }

            $locked->loadMissing('membershipPlan');

            $payment = Payment::query()->create([
                'gym_id' => (int) $locked->gym_id,
                'user_id' => (int) $locked->user_id,
                'membership_id' => (int) $locked->id,
                'payment_method' => 'card',
                'payment_provider' => 'stripe',
                'provider_payment_id' => $paid['payment_intent_id'] !== '' ? $paid['payment_intent_id'] : $paid['session_id'],
                'provider_customer_id' => $paid['customer_id'] !== '' ? $paid['customer_id'] : null,
                'amount' => (float) $paid['amount'],
                'currency' => (string) $paid['currency'],
                'status' => 'succeeded',
                'processed_at' => now(),
                'is_recurring' => true,
                'metadata' => [
                    'source' => 'member_portal_pay_now',
                    'stripe_checkout_session_id' => $paid['session_id'],
                    'plan_name' => (string) ($locked->membershipPlan?->name ?? ''),
                ],
            ]);

            // This withdraws the failed attempt for the same period. The
            // GoCardless or Stripe call for that waits until this commits,
            // so a slow provider does not hold the membership row.
            $this->billingState->settleOutOfBand($locked, $payment);

            return $payment;
        });
    }
}
