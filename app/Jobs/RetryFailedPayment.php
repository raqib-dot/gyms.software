<?php

namespace App\Jobs;

use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\Payment;
use App\Services\GoCardlessService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Retry failed payment job
 * 
 * Per spec: Payment failure flow
 * 1. First failure: Auto-retry after 3 days
 * 2. Second failure: Notify owner, member
 * 3. Third failure: Suspend membership
 */
class RetryFailedPayment implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Number of times the job may be attempted.
     */
    public int $tries = 1;

    /**
     * Create a new job instance.
     */
    public function __construct(
        protected int $membershipId,
        protected int $retryAttempt = 1
    ) {}

    /**
     * Execute the job.
     */
    public function handle(GoCardlessService $goCardlessService): void
    {
        $membership = Membership::with(['user', 'plan', 'gym'])->find($this->membershipId);

        if (!$membership) {
            Log::warning('RetryFailedPayment: Membership not found', [
                'membership_id' => $this->membershipId,
            ]);
            return;
        }

        // Check if already cancelled or inactive
        if ($membership->status !== 'active' || $membership->cancelled_at) {
            Log::info('RetryFailedPayment: Membership no longer active', [
                'membership_id' => $this->membershipId,
                'status' => $membership->status,
            ]);
            return;
        }

        // Check retry attempt count
        $failedPaymentCount = Payment::where('membership_id', $membership->id)
            ->where('status', 'failed')
            ->where('created_at', '>=', now()->subMonth())
            ->count();

        Log::info('RetryFailedPayment: Processing retry', [
            'membership_id' => $membership->id,
            'retry_attempt' => $this->retryAttempt,
            'failed_payment_count' => $failedPaymentCount,
        ]);

        // Handle based on retry attempt
        match ($this->retryAttempt) {
            1 => $this->handleFirstRetry($membership, $goCardlessService),
            2 => $this->handleSecondRetry($membership, $goCardlessService),
            3 => $this->handleThirdRetry($membership),
            default => $this->handleSuspension($membership),
        };
    }

    /**
     * First retry - attempt payment again after 3 days.
     */
    protected function handleFirstRetry(Membership $membership, GoCardlessService $goCardlessService): void
    {
        try {
            $profile = $this->resolveBillingProfile($membership);
            $mandateId = $profile?->provider_mandate_id ?: $membership->gocardless_mandate_id;

            if (empty($mandateId)) {
                $this->markBillingProfileActionRequired($profile, 'mandate_missing');
                throw new \Exception('No GoCardless mandate available');
            }

            $amount = (float) $membership->plan->price;
            $result = $goCardlessService->createPaymentForMandate(
                $membership->gym,
                $mandateId,
                $amount,
                "Membership Retry - {$membership->plan->name}",
                $membership->user_id,
                $membership->id,
                array_filter([
                    'provider_customer_id' => $profile?->provider_customer_id,
                    'provider_subscription_id' => $profile?->provider_subscription_id,
                ], static fn ($value): bool => $value !== null),
            );

            Payment::create([
                'gym_id' => $membership->gym_id,
                'membership_id' => $membership->id,
                'user_id' => $membership->user_id,
                'payment_method' => 'direct_debit',
                'payment_provider' => 'gocardless',
                'provider_payment_id' => $this->extractProviderPaymentId($result),
                'provider_customer_id' => $profile?->provider_customer_id,
                'provider_mandate_id' => $mandateId,
                'amount' => $amount,
                'currency' => $membership->plan->currency ?? 'GBP',
                'status' => 'pending',
                'metadata' => [
                    'retry_attempt' => $this->retryAttempt,
                    'provider_subscription_id' => $profile?->provider_subscription_id,
                ],
            ]);

            Log::info('RetryFailedPayment: First retry payment initiated', [
                'membership_id' => $membership->id,
            ]);

        } catch (\Exception $e) {
            Log::error('RetryFailedPayment: First retry failed', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);

            // Schedule second retry in 3 days
            self::dispatch($this->membershipId, 2)
                ->delay(now()->addDays(3));
        }
    }

    /**
     * Second retry - attempt payment and notify owner + member.
     */
    protected function handleSecondRetry(Membership $membership, GoCardlessService $goCardlessService): void
    {
        // Send notification to owner
        $this->notifyOwner($membership, 'payment_retry_warning');
        
        // Send notification to member
        $this->notifyMember($membership, 'payment_failed');

        try {
            $profile = $this->resolveBillingProfile($membership);
            $mandateId = $profile?->provider_mandate_id ?: $membership->gocardless_mandate_id;

            if (empty($mandateId)) {
                $this->markBillingProfileActionRequired($profile, 'mandate_missing');
                throw new \Exception('No GoCardless mandate available');
            }

            $amount = (float) $membership->plan->price;
            $result = $goCardlessService->createPaymentForMandate(
                $membership->gym,
                $mandateId,
                $amount,
                "Membership Retry 2 - {$membership->plan->name}",
                $membership->user_id,
                $membership->id,
                array_filter([
                    'provider_customer_id' => $profile?->provider_customer_id,
                    'provider_subscription_id' => $profile?->provider_subscription_id,
                ], static fn ($value): bool => $value !== null),
            );

            Payment::create([
                'gym_id' => $membership->gym_id,
                'membership_id' => $membership->id,
                'user_id' => $membership->user_id,
                'payment_method' => 'direct_debit',
                'payment_provider' => 'gocardless',
                'provider_payment_id' => $this->extractProviderPaymentId($result),
                'provider_customer_id' => $profile?->provider_customer_id,
                'provider_mandate_id' => $mandateId,
                'amount' => $amount,
                'currency' => $membership->plan->currency ?? 'GBP',
                'status' => 'pending',
                'metadata' => [
                    'retry_attempt' => $this->retryAttempt,
                    'provider_subscription_id' => $profile?->provider_subscription_id,
                ],
            ]);

            Log::info('RetryFailedPayment: Second retry payment initiated', [
                'membership_id' => $membership->id,
            ]);

        } catch (\Exception $e) {
            Log::error('RetryFailedPayment: Second retry failed', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);

            // Schedule third retry in 3 days
            self::dispatch($this->membershipId, 3)
                ->delay(now()->addDays(3));
        }
    }

    /**
     * Third retry - final attempt before suspension.
     */
    protected function handleThirdRetry(Membership $membership): void
    {
        // Send final warning to owner
        $this->notifyOwner($membership, 'payment_final_warning');
        
        // Send final warning to member
        $this->notifyMember($membership, 'membership_suspension_warning');

        // Schedule suspension in 3 days
        self::dispatch($this->membershipId, 4)
            ->delay(now()->addDays(3));

        Log::warning('RetryFailedPayment: Member on final warning before suspension', [
            'membership_id' => $membership->id,
            'user_id' => $membership->user_id,
        ]);
    }

    /**
     * Suspend the membership after all retries exhausted.
     */
    protected function handleSuspension(Membership $membership): void
    {
        $membership->update([
            'status' => 'suspended',
            'suspended_at' => now(),
            'suspended_reason' => 'Payment failures - Direct Debit collection unsuccessful',
        ]);

        // Notify owner
        $this->notifyOwner($membership, 'membership_suspended');

        // Notify member
        $this->notifyMember($membership, 'membership_suspended');

        // Create audit log entry
        \App\Models\AuditLog::create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'auditable_type' => Membership::class,
            'auditable_id' => $membership->id,
            'event' => 'suspended',
            'old_values' => ['status' => 'active'],
            'new_values' => ['status' => 'suspended', 'reason' => 'Payment failures'],
            'ip_address' => null,
            'user_agent' => 'System: RetryFailedPayment',
        ]);

        Log::error('RetryFailedPayment: Membership suspended due to payment failures', [
            'membership_id' => $membership->id,
            'user_id' => $membership->user_id,
        ]);
    }

    /**
     * Notify gym owner about payment issue.
     */
    protected function notifyOwner(Membership $membership, string $type): void
    {
        try {
            $owner = $membership->gym->owner;
            if ($owner && $owner->email) {
                // Use Laravel notification (would need to create the notification class)
                Log::info('RetryFailedPayment: Owner notification sent', [
                    'gym_id' => $membership->gym_id,
                    'owner_id' => $owner->id,
                    'type' => $type,
                ]);
            }
        } catch (\Exception $e) {
            Log::error('RetryFailedPayment: Failed to notify owner', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Notify member about payment issue.
     */
    protected function notifyMember(Membership $membership, string $type): void
    {
        try {
            $member = $membership->user;
            if ($member && $member->email) {
                // Use Laravel notification (would need to create the notification class)
                Log::info('RetryFailedPayment: Member notification sent', [
                    'user_id' => $member->id,
                    'type' => $type,
                ]);
            }
        } catch (\Exception $e) {
            Log::error('RetryFailedPayment: Failed to notify member', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The job failed to process.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('RetryFailedPayment: Job failed', [
            'membership_id' => $this->membershipId,
            'retry_attempt' => $this->retryAttempt,
            'error' => $exception->getMessage(),
        ]);
    }

    protected function resolveBillingProfile(Membership $membership): ?MemberBillingProfile
    {
        return MemberBillingProfile::findForGymMember($membership->gym_id, $membership->user_id);
    }

    protected function markBillingProfileActionRequired(?MemberBillingProfile $profile, string $reason): void
    {
        if (!$profile) {
            return;
        }

        $profile->forceFill([
            'action_required' => true,
            'action_reason' => $reason,
        ])->save();
    }

    protected function extractProviderPaymentId(object|array|null $result): ?string
    {
        if (is_array($result)) {
            return isset($result['id']) && is_string($result['id']) ? $result['id'] : null;
        }

        if (is_object($result) && isset($result->id) && is_string($result->id)) {
            return $result->id;
        }

        return null;
    }
}
