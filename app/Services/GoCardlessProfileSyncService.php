<?php

namespace App\Services;

use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class GoCardlessProfileSyncService
{
    public function __construct(
        private readonly GoCardlessClientFactory $clientFactory
    ) {}

    /**
     * @param iterable<int, MemberBillingProfile> $profiles
     */
    public function syncProfiles(iterable $profiles): void
    {
        foreach ($profiles as $profile) {
            if ($profile instanceof MemberBillingProfile) {
                $this->syncProfile($profile);
            }
        }
    }

    public function syncProfile(MemberBillingProfile $profile): void
    {
        if ($profile->provider !== 'gocardless') {
            return;
        }

        $mandateId = trim((string) $profile->provider_mandate_id);
        $subscriptionId = trim((string) $profile->provider_subscription_id);

        if ($mandateId === '' && $subscriptionId === '') {
            return;
        }

        $connection = GymPaymentConnection::findForGym($profile->gym_id, 'gocardless', 'connected', latest: true);
        if (!$connection) {
            return;
        }

        try {
            $client = $this->clientFactory->makeForConnection($connection);
        } catch (\Throwable $exception) {
            Log::warning('GoCardless profile sync could not create client', [
                'profile_id' => $profile->id,
                'gym_id' => $profile->gym_id,
                'error' => $exception->getMessage(),
            ]);

            return;
        }

        $updates = [];

        if ($subscriptionId !== '') {
            $subscription = $this->safeGetResource($client, 'subscriptions', $subscriptionId);

            $subscriptionStatus = $this->normalizeStatus($this->readProviderValue($subscription, ['status']));
            if ($subscriptionStatus !== '' && $subscriptionStatus !== (string) $profile->subscription_status) {
                $updates['subscription_status'] = $subscriptionStatus;
            }

            $nextPaymentDate = $this->normalizeDate($this->readProviderValue($subscription, ['next_payment_date']));
            if ($nextPaymentDate !== null && $profile->next_billing_date?->toDateString() !== $nextPaymentDate->toDateString()) {
                $updates['next_billing_date'] = $nextPaymentDate->toDateString();
            }
        }

        if ($mandateId !== '') {
            $mandate = $this->safeGetResource($client, 'mandates', $mandateId);
            $mandateStatus = $this->normalizeStatus($this->readProviderValue($mandate, ['status']));

            if ($mandateStatus !== '' && $mandateStatus !== (string) $profile->mandate_status) {
                $updates['mandate_status'] = $mandateStatus;
            }
        }

        if ($updates !== []) {
            $profile->forceFill($updates)->save();
        }
    }

    private function safeGetResource(object $client, string $resource, string $resourceId): object|array|null
    {
        if (!method_exists($client, $resource)) {
            return null;
        }

        try {
            $resourceClient = $client->{$resource}();
            if (!is_object($resourceClient) || !method_exists($resourceClient, 'get')) {
                return null;
            }

            return $resourceClient->get($resourceId);
        } catch (\Throwable $exception) {
            Log::warning('GoCardless profile sync could not fetch provider resource', [
                'resource' => $resource,
                'resource_id' => $resourceId,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function readProviderValue(object|array|null $resource, array $path): mixed
    {
        $value = $resource;

        foreach ($path as $segment) {
            if (is_array($value)) {
                $value = $value[$segment] ?? null;
                continue;
            }

            if (is_object($value)) {
                $value = $value->{$segment} ?? null;
                continue;
            }

            return null;
        }

        return $value;
    }

    private function normalizeStatus(mixed $status): string
    {
        return strtolower(trim((string) $status));
    }

    private function normalizeDate(mixed $value): ?Carbon
    {
        $normalized = trim((string) $value);
        if ($normalized === '') {
            return null;
        }

        try {
            return Carbon::parse($normalized)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
