<?php

namespace App\Services;

use App\Models\Gym;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\Stripe;
use Stripe\Subscription as StripeSubscription;

/**
 * Ends a gym's platform Stripe subscription when the admin deletes the gym.
 *
 * Deleting only removed our rows. Stripe kept renewing the subscription on the
 * former owner's card every month, and with the gym row gone it no longer
 * showed in Platform Billing or MRR, so nobody could see it was still charging.
 *
 * The delete runs check() before it changes anything, and cancel() only once
 * the steps that cannot be undone have worked. Everything that can be known in
 * advance (Stripe set up here, the subscription readable) is known before the
 * gym's data is touched, so the cancel call itself is the only Stripe step
 * left that can fail afterwards.
 */
class GymPlatformSubscriptionCanceller
{
    /** Stripe subscription statuses that can never bill again. */
    private const ENDED_STATUSES = ['canceled', 'cancelled', 'incomplete_expired'];

    public function __construct(
        private readonly StripeBillingConfigService $stripeBillingConfig,
    ) {}

    /**
     * Read-only. success is false, with a message for the admin, when the
     * delete must not start because the subscription may keep charging.
     * Otherwise the result is handed to cancel() later.
     *
     * notice, when set, is a line for the admin after the delete.
     *
     * @return array{success: bool, message?: string, notice?: string, subscription?: StripeSubscription, subscription_id?: string}
     */
    public function check(Gym $gym): array
    {
        $subscriptionId = trim((string) ($gym->stripe_subscription_id ?? ''));
        if ($subscriptionId === '') {
            return ['success' => true];
        }

        // Linked gyms can be billed on one subscription. The others still
        // pay for it, so it stays.
        $sharedWithAnotherGym = Gym::query()
            ->where('stripe_subscription_id', $subscriptionId)
            ->whereKeyNot($gym->getKey())
            ->exists();
        if ($sharedWithAnotherGym) {
            return ['success' => true];
        }

        $secret = trim((string) ($this->stripeBillingConfig->resolveConfig()['secret'] ?? ''));
        if ($secret === '') {
            return [
                'success' => false,
                'message' => "Stripe is not set up on this server, so the gym's subscription {$subscriptionId} could not be cancelled and may still be charging.",
            ];
        }

        Stripe::setApiKey($secret);

        try {
            $subscription = StripeSubscription::retrieve($subscriptionId);
        } catch (PermissionException $e) {
            // The key cannot see this subscription. It may belong to another
            // Stripe account, where it would keep charging after the delete,
            // or the key may lack the permission. Either way nobody here can
            // tell, so the delete stops.
            Log::warning('Deleting a gym whose Stripe subscription this server cannot read', [
                'gym_id' => $gym->id,
                'subscription_id' => $subscriptionId,
                'message' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => "Stripe would not show this server the gym's subscription {$subscriptionId}, so it may belong to another Stripe account and still be charging. "
                    ."Cancel it in that account, clear the link with php artisan billing:reset-stale-stripe-links --gym={$gym->id}, then delete the gym.",
            ];
        } catch (InvalidRequestException $e) {
            if ($this->indicatesMissingSubscription($e)) {
                // This Stripe account has no such subscription, so there is
                // nothing here to cancel. It may still be on an earlier
                // account, which the admin is told about after the delete.
                Log::warning('Deleted gym had a Stripe subscription the current account does not have', [
                    'gym_id' => $gym->id,
                    'subscription_id' => $subscriptionId,
                    'message' => $e->getMessage(),
                ]);

                return [
                    'success' => true,
                    'notice' => "Stripe has no subscription {$subscriptionId} on this account. If the gym was billed on an earlier Stripe account, check that account and cancel it there.",
                ];
            }

            return $this->failure($subscriptionId, $e);
        } catch (\Throwable $e) {
            return $this->failure($subscriptionId, $e);
        }

        $status = strtolower(trim((string) ($subscription->status ?? '')));
        if (in_array($status, self::ENDED_STATUSES, true)) {
            return ['success' => true];
        }

        return [
            'success' => true,
            'subscription' => $subscription,
            'subscription_id' => $subscriptionId,
        ];
    }

    /**
     * Cancel what check() found. Cancelled now rather than at period end:
     * the gym is gone, so there is nothing left to use for the rest of the
     * period. Nothing is refunded.
     *
     * @param  array{success: bool, subscription?: StripeSubscription, subscription_id?: string}  $checked
     * @return array{success: bool, cancelled: bool, subscription_id?: string, message?: string}
     */
    public function cancel(Gym $gym, array $checked): array
    {
        $subscription = $checked['subscription'] ?? null;
        if (! $subscription instanceof StripeSubscription) {
            return ['success' => true, 'cancelled' => false];
        }

        $subscriptionId = (string) ($checked['subscription_id'] ?? $subscription->id);

        try {
            $subscription->cancel();
        } catch (\Throwable $e) {
            return $this->failure($subscriptionId, $e) + ['cancelled' => false];
        }

        Log::info('Cancelled the platform Stripe subscription of a deleted gym', [
            'gym_id' => $gym->id,
            'gym_uuid' => $gym->uuid,
            'subscription_id' => $subscriptionId,
        ]);

        return ['success' => true, 'cancelled' => true, 'subscription_id' => $subscriptionId];
    }

    /**
     * check() then cancel(), for a caller with nothing to do in between.
     *
     * @return array{success: bool, cancelled: bool, subscription_id?: string, message?: string, notice?: string}
     */
    public function cancelForDeletedGym(Gym $gym): array
    {
        $checked = $this->check($gym);
        if (! ($checked['success'] ?? false)) {
            return ['success' => false, 'cancelled' => false, 'message' => (string) ($checked['message'] ?? '')];
        }

        $result = $this->cancel($gym, $checked);
        if (isset($checked['notice'])) {
            $result['notice'] = $checked['notice'];
        }

        return $result;
    }

    private function indicatesMissingSubscription(ApiErrorException $e): bool
    {
        if (strtolower(trim((string) $e->getStripeCode())) === 'resource_missing') {
            return true;
        }

        return (int) $e->getHttpStatus() === 404;
    }

    /**
     * @return array{success: false, message: string}
     */
    private function failure(string $subscriptionId, \Throwable $e): array
    {
        Log::warning('Could not cancel the platform Stripe subscription of a gym being deleted', [
            'subscription_id' => $subscriptionId,
            'message' => $e->getMessage(),
        ]);

        return [
            'success' => false,
            'message' => "Stripe did not cancel the gym's subscription {$subscriptionId}, so it may still be charging: ".mb_substr($e->getMessage(), 0, 300),
        ];
    }
}
