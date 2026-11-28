<?php

namespace App\Services;

use App\Models\Gym;
use Stripe\StripeClient;

/**
 * Refunds on a gym's own Stripe account.
 *
 * A card taken at the till or the kiosk is charged on the gym's connected
 * account, so its refund has to be made on that account too: the platform
 * account never held the money. PaymentService asks for a refund through
 * here, and StripeChargeRefundRecorder reads back the refunds a gym made in
 * its Stripe dashboard.
 */
class StripeRefundService
{
    public function __construct(
        private readonly StripeMemberBillingService $billing,
    ) {}

    /**
     * Ask Stripe to give money back on one payment.
     *
     * $reference is the payment intent (pi_) or charge (ch_, py_) the gym's
     * account took the money with. The idempotency key makes a repeat of the
     * same request (a timeout, a second tap) return the first refund instead
     * of making another one.
     *
     * Throws Stripe's own exceptions, so the caller can tell a refusal (no
     * money moved) from no answer at all (it may have gone through).
     *
     * @param  array<string, string>  $metadata
     */
    public function refund(
        Gym $gym,
        string $reference,
        int $amountMinor,
        string $idempotencyKey,
        ?string $reason = null,
        array $metadata = [],
    ): object {
        $credentials = $this->billing->credentialsForGym($gym);

        $params = [
            str_starts_with($reference, 'pi_') ? 'payment_intent' : 'charge' => $reference,
            'amount' => $amountMinor,
        ];

        if ($reason !== null && $reason !== '') {
            $params['reason'] = $reason;
        }

        if ($metadata !== []) {
            $params['metadata'] = $metadata;
        }

        return $this->client($credentials['secret'])->refunds->create($params, [
            'stripe_account' => $credentials['connected_account_id'],
            'idempotency_key' => $idempotencyKey,
        ]);
    }

    /**
     * Every refund Stripe holds for one charge, read from the account that
     * sent the event. Nothing is changed.
     *
     * @return array<int, object>
     */
    public function refundsForCharge(Gym $gym, string $accountId, string $chargeId): array
    {
        $credentials = $this->billing->credentialsForGym($gym);

        $page = $this->client($credentials['secret'])->refunds->all(
            ['charge' => $chargeId, 'limit' => 100],
            ['stripe_account' => $accountId !== '' ? $accountId : $credentials['connected_account_id']],
        );

        $refunds = [];
        foreach ($page->autoPagingIterator() as $refund) {
            $refunds[] = $refund;
        }

        return $refunds;
    }

    /**
     * Refunds made on the gym's account since $since (a Unix time), newest
     * first, for booking the ones made before the app recorded them. Nothing
     * is changed.
     *
     * @return array<int, object>
     */
    public function refundsCreatedSince(Gym $gym, string $accountId, int $since, int $max = 5000): array
    {
        $credentials = $this->billing->credentialsForGym($gym);

        $page = $this->client($credentials['secret'])->refunds->all(
            ['created' => ['gte' => $since], 'limit' => 100],
            ['stripe_account' => $accountId !== '' ? $accountId : $credentials['connected_account_id']],
        );

        $refunds = [];
        foreach ($page->autoPagingIterator() as $refund) {
            $refunds[] = $refund;
            if (count($refunds) >= $max) {
                break;
            }
        }

        return $refunds;
    }

    protected function client(string $secret): StripeClient
    {
        return new StripeClient($secret);
    }
}
