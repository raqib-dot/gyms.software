<?php

namespace App\Services;

use App\Models\Gym;
use Illuminate\Support\Facades\Log;

class GymBillingSyncService
{
    public function __construct(
        private readonly ClusterSyncJobService $syncJobs,
    ) {
    }

    public function syncToAdmin(Gym $gym): void
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return;
        }

        if (!is_string($gym->uuid) || $gym->uuid === '') {
            Log::warning('Skipping billing sync to admin because gym UUID is missing', [
                'gym_id' => $gym->id,
            ]);

            return;
        }

        $subscriptionEndsAt = $gym->subscription_ends_at;
        if ($subscriptionEndsAt instanceof \DateTimeInterface) {
            $subscriptionEndsAt = $subscriptionEndsAt->format(DATE_ATOM);
        } elseif ($subscriptionEndsAt !== null) {
            $subscriptionEndsAt = (string) $subscriptionEndsAt;
        }

        // The admin node works out MRR from its own copy of the gym, so it
        // needs the period too. Same rule as
        // PackageAddonBillingService::gymBillingPeriod(), except a gym that
        // never chose one sends null and the admin keeps what it has.
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $billingPeriod = strtolower(trim((string) data_get($settings, 'billing.billing_period', '')));
        if ($billingPeriod === '') {
            $billingPeriod = strtolower(trim((string) data_get($settings, 'onboarding.initial_payment.billing_period', '')));
        }

        $payload = [
            'gym_uuid' => (string) $gym->uuid,
            'stripe_customer_id' => $gym->stripe_customer_id ?: null,
            'stripe_subscription_id' => $gym->stripe_subscription_id ?: null,
            'gym_package_id' => $gym->gym_package_id ? (int) $gym->gym_package_id : null,
            'subscription_status' => $gym->subscription_status ?: null,
            'subscription_ends_at' => $subscriptionEndsAt,
            'billing_currency' => $gym->billing_currency ?: null,
            'billing_period' => in_array($billingPeriod, ['monthly', 'yearly'], true) ? $billingPeriod : null,
        ];

        $dispatch = $this->syncJobs->dispatchToAdminOrQueue(
            eventType: 'gym_billing_sync',
            endpoint: '/api/internal/billing/sync',
            payload: $payload,
            direction: 'client_to_admin',
            timeoutSeconds: 15,
        );

        if (($dispatch['success'] ?? false) && !(bool) ($dispatch['queued'] ?? false)) {
            return;
        }

        if ((bool) ($dispatch['queued'] ?? false)) {
            Log::warning('Billing sync to admin queued for retry', [
                'gym_uuid' => $gym->uuid,
                'job_id' => $dispatch['job_id'] ?? null,
                'message' => $dispatch['message'] ?? null,
            ]);

            return;
        }

        Log::warning('Billing sync to admin failed without queue', [
            'gym_uuid' => $gym->uuid,
            'message' => $dispatch['message'] ?? null,
        ]);
    }
}
