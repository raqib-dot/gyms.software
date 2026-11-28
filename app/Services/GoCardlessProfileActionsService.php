<?php

namespace App\Services;

use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Subscription and mandate actions for a single GoCardless member billing
 * profile, run against the gym's own GoCardless connection.
 */
class GoCardlessProfileActionsService
{
    public function __construct(
        private readonly GoCardlessClientFactory $clientFactory,
    ) {}

    public function pauseSubscription(MemberBillingProfile $profile): void
    {
        $subscriptionId = trim((string) $profile->provider_subscription_id);
        if ($subscriptionId === '') {
            throw new RuntimeException('This member does not have a GoCardless subscription.');
        }

        $this->callProvider($profile, 'subscriptions', 'pause', $subscriptionId);
        $profile->forceFill(['subscription_status' => 'paused'])->save();
    }

    public function resumeSubscription(MemberBillingProfile $profile): void
    {
        $subscriptionId = trim((string) $profile->provider_subscription_id);
        if ($subscriptionId === '') {
            throw new RuntimeException('This member does not have a GoCardless subscription.');
        }

        $this->callProvider($profile, 'subscriptions', 'resume', $subscriptionId);
        $profile->forceFill(['subscription_status' => 'active'])->save();
    }

    public function cancelMandate(MemberBillingProfile $profile): void
    {
        $mandateId = trim((string) $profile->provider_mandate_id);
        if ($mandateId === '') {
            throw new RuntimeException('This member does not have a GoCardless mandate.');
        }

        $this->callProvider($profile, 'mandates', 'cancel', $mandateId);
        $profile->forceFill([
            'mandate_status' => 'cancelled',
            'subscription_status' => trim((string) $profile->provider_subscription_id) !== ''
                ? 'cancelled'
                : $profile->subscription_status,
        ])->save();
    }

    private function callProvider(MemberBillingProfile $profile, string $resource, string $action, string $resourceId): void
    {
        $connection = GymPaymentConnection::findForGym((int) $profile->gym_id, 'gocardless', 'connected', latest: true);
        if ($connection === null) {
            throw new RuntimeException('This gym does not have a connected GoCardless account.');
        }

        try {
            $client = $this->clientFactory->makeForConnection($connection);
            $resourceClient = $client->{$resource}();

            if (! is_object($resourceClient) || ! method_exists($resourceClient, $action)) {
                throw new RuntimeException('The GoCardless client does not support this action.');
            }

            $resourceClient->{$action}($resourceId);
        } catch (RuntimeException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            Log::warning('GoCardless profile action failed', [
                'profile_id' => $profile->id,
                'gym_id' => $profile->gym_id,
                'resource' => $resource,
                'action' => $action,
                'error' => $exception->getMessage(),
            ]);

            throw new RuntimeException('GoCardless rejected the request: '.$exception->getMessage());
        }
    }
}
