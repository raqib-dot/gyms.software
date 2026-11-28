<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPackageAddon;
use App\Support\Billing\PlatformTrialUsage;
use Illuminate\Support\Facades\Log;
use Stripe\Customer as StripeCustomer;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\Stripe;
use Stripe\Subscription as StripeSubscription;

/**
 * Clears a gym's platform Stripe link when the stored subscription can no longer bill.
 *
 * This happens when the platform Stripe secret key (and the package price IDs with it)
 * is swapped for a different Stripe account: every stored customer/subscription ID then
 * points at an object the new key cannot see, so the gym is stuck with a plan it cannot
 * change, cancel or manage. Resetting the link puts the gym back on the plan picker.
 */
class StripeSubscriptionLinkResetService
{
    public const REASON_SUBSCRIPTION_MISSING = 'subscription_missing';

    public const REASON_SUBSCRIPTION_ENDED = 'subscription_ended';

    public const REASON_CUSTOMER_MISSING = 'customer_missing';

    /** Stripe subscription statuses that can never bill again. */
    private const ENDED_STATUSES = ['canceled', 'cancelled', 'incomplete_expired'];

    public function __construct(
        private readonly StripeBillingConfigService $stripeBillingConfig,
        private readonly GymBillingSyncService $billingSync,
    ) {
    }

    /**
     * Check the gym's Stripe link and clear it when it cannot be used.
     *
     * @param  array{billing_enabled?: bool, secret?: string}|null  $stripeConfig  Already resolved config, when the caller has one.
     * @return array{checked: bool, reset: bool, reason: string|null, gym: Gym}
     */
    public function resetIfUnusable(Gym $gym, ?array $stripeConfig = null): array
    {
        $diagnosis = $this->diagnose($gym, $stripeConfig);
        $reason = $diagnosis['reason'];

        if ($reason === null) {
            return [
                'checked' => $diagnosis['checked'],
                'reset' => false,
                'reason' => null,
                'gym' => $gym,
            ];
        }

        return [
            'checked' => true,
            'reset' => true,
            'reason' => $reason,
            'gym' => $this->applyReset($gym, $reason, $diagnosis['clear_customer']),
        ];
    }

    /**
     * Inspect the gym's Stripe link without changing anything.
     *
     * A null reason means "leave it alone": either the link works, or Stripe could not
     * be reached to prove otherwise. Only a definite answer from Stripe resets a gym.
     *
     * @param  array{billing_enabled?: bool, secret?: string}|null  $stripeConfig
     * @return array{checked: bool, reason: string|null, clear_customer: bool}
     */
    public function diagnose(Gym $gym, ?array $stripeConfig = null): array
    {
        $subscriptionId = trim((string) ($gym->stripe_subscription_id ?? ''));
        $customerId = trim((string) ($gym->stripe_customer_id ?? ''));

        if ($subscriptionId === '' && $customerId === '') {
            return $this->unchecked();
        }

        // Network plans are billed at the network level, not against this gym's own link.
        if ($gym->gymNetwork?->gym_package_id) {
            return $this->unchecked();
        }

        $stripeConfig ??= $this->stripeBillingConfig->resolveConfig();
        $secret = trim((string) ($stripeConfig['secret'] ?? ''));

        if ($secret === '') {
            return $this->unchecked();
        }

        Stripe::setApiKey($secret);

        $reason = null;

        if ($subscriptionId !== '') {
            $reason = $this->subscriptionFailure($gym, $subscriptionId);

            if ($reason === null) {
                return ['checked' => true, 'reason' => null, 'clear_customer' => false];
            }
        }

        $customerUsable = $customerId === '' ? null : $this->customerIsUsable($gym, $customerId);

        if ($reason === null) {
            if ($customerUsable !== false) {
                return ['checked' => true, 'reason' => null, 'clear_customer' => false];
            }

            $reason = self::REASON_CUSTOMER_MISSING;
        }

        return [
            'checked' => true,
            'reason' => $reason,
            'clear_customer' => $customerUsable === false,
        ];
    }

    public function describeReason(?string $reason): string
    {
        return match ($reason) {
            self::REASON_SUBSCRIPTION_MISSING => 'the subscription no longer exists in Stripe',
            self::REASON_SUBSCRIPTION_ENDED => 'the subscription has ended in Stripe',
            self::REASON_CUSTOMER_MISSING => 'the Stripe customer no longer exists',
            default => 'the Stripe link could not be used',
        };
    }

    /**
     * @return string|null  A reset reason, or null to keep the subscription.
     */
    private function subscriptionFailure(Gym $gym, string $subscriptionId): ?string
    {
        try {
            $subscription = $this->fetchSubscription($subscriptionId);
        } catch (InvalidRequestException|PermissionException $e) {
            if (! $this->indicatesMissingResource($e)) {
                $this->logUnverifiable($gym, 'subscription', $subscriptionId, $e);

                return null;
            }

            return self::REASON_SUBSCRIPTION_MISSING;
        } catch (\Throwable $e) {
            $this->logUnverifiable($gym, 'subscription', $subscriptionId, $e);

            return null;
        }

        $status = strtolower(trim((string) ($subscription->status ?? '')));

        return in_array($status, self::ENDED_STATUSES, true)
            ? self::REASON_SUBSCRIPTION_ENDED
            : null;
    }

    /**
     * @return bool|null  Null when Stripe could not confirm either way.
     */
    private function customerIsUsable(Gym $gym, string $customerId): ?bool
    {
        try {
            $customer = $this->fetchCustomer($customerId);
        } catch (InvalidRequestException|PermissionException $e) {
            if (! $this->indicatesMissingResource($e)) {
                $this->logUnverifiable($gym, 'customer', $customerId, $e);

                return null;
            }

            return false;
        } catch (\Throwable $e) {
            $this->logUnverifiable($gym, 'customer', $customerId, $e);

            return null;
        }

        return ! (bool) ($customer->deleted ?? false);
    }

    private function indicatesMissingResource(ApiErrorException $e): bool
    {
        // A 403 means the object belongs to a different Stripe account than the current key.
        if ($e instanceof PermissionException) {
            return true;
        }

        if (strtolower(trim((string) $e->getStripeCode())) === 'resource_missing') {
            return true;
        }

        return (int) $e->getHttpStatus() === 404;
    }

    private function applyReset(Gym $gym, string $reason, bool $clearCustomer): Gym
    {
        $subscriptionId = trim((string) ($gym->stripe_subscription_id ?? ''));
        $customerId = trim((string) ($gym->stripe_customer_id ?? ''));

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'package_assignment.gym_package_id', null);
        data_set($settings, 'package_assignment.effective_package_id', null);
        data_set($settings, 'billing.stripe_link_reset', [
            'reason' => $reason,
            'reset_at' => now()->toIso8601String(),
            'subscription_id' => $subscriptionId ?: null,
            'customer_id' => $clearCustomer ? ($customerId ?: null) : null,
        ]);

        $updates = [
            'stripe_subscription_id' => null,
            'gym_package_id' => null,
            'subscription_status' => 'none',
            'subscription_ends_at' => null,
            'trial_ends_at' => null,
            'settings' => $settings,
        ];

        if ($clearCustomer) {
            $updates['stripe_customer_id'] = null;
        }

        // This clears the trial end date and status that checkout also reads
        // to sell the £0.99 trial once, so keep a note when the gym had a trial.
        PlatformTrialUsage::rememberIfWasOnTrial($gym, [], $updates);

        $gym->update($updates);
        $gym = $gym->fresh() ?? $gym;

        $this->detachPackageAddons($gym);

        Log::warning('Reset unusable Stripe billing link for gym', [
            'gym_id' => $gym->id,
            'reason' => $reason,
            'subscription_id' => $subscriptionId ?: null,
            'customer_id' => $customerId ?: null,
            'customer_cleared' => $clearCustomer,
        ]);

        try {
            $this->billingSync->syncToAdmin($gym);
        } catch (\Throwable $e) {
            Log::warning('Billing sync to admin failed after Stripe link reset', [
                'gym_id' => $gym->id,
                'message' => $e->getMessage(),
            ]);
        }

        return $gym;
    }

    /**
     * Add-on rows point at subscription items on the dead subscription, so release them
     * locally. There is nothing to cancel in Stripe: the subscription they belonged to
     * is already gone.
     */
    private function detachPackageAddons(Gym $gym): void
    {
        try {
            if (! GymPackageAddon::storageReady()) {
                return;
            }

            GymPackageAddon::query()
                ->where('gym_id', $gym->id)
                ->where(function ($query): void {
                    $query->whereNotNull('stripe_subscription_item_id')
                        ->orWhere('status', 'active');
                })
                ->get()
                ->each(function (GymPackageAddon $addon): void {
                    $addon->forceFill([
                        'status' => 'inactive',
                        'quantity' => 0,
                        'stripe_subscription_item_id' => null,
                        'last_error' => null,
                        'cancelled_at' => now(),
                    ])->save();
                });
        } catch (\Throwable $e) {
            Log::warning('Unable to release package add-ons after Stripe link reset', [
                'gym_id' => $gym->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function logUnverifiable(Gym $gym, string $objectType, string $objectId, \Throwable $e): void
    {
        Log::warning('Unable to verify gym Stripe link, leaving it in place', [
            'gym_id' => $gym->id,
            'object_type' => $objectType,
            'object_id' => $objectId,
            'exception' => get_class($e),
            'message' => $e->getMessage(),
        ]);
    }

    /**
     * @return array{checked: bool, reason: string|null, clear_customer: bool}
     */
    private function unchecked(): array
    {
        return ['checked' => false, 'reason' => null, 'clear_customer' => false];
    }

    protected function fetchSubscription(string $subscriptionId): object
    {
        return StripeSubscription::retrieve($subscriptionId);
    }

    protected function fetchCustomer(string $customerId): object
    {
        return StripeCustomer::retrieve($customerId);
    }
}
