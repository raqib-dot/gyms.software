<?php

namespace App\Services;

use App\Models\GymPaymentConnection;
use App\Models\User;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\Gym;
use App\Exceptions\PaymentException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class GoCardlessService
{
    protected $client = null;
    protected string $webhookSecret;
    protected bool $isConfigured = false;
    protected GoCardlessAdvancedFeaturesService $advancedFeatures;

    public function __construct(?GoCardlessAdvancedFeaturesService $advancedFeatures = null)
    {
        // config() returns null when the key exists but the env var is unset.
        // Keep this strictly typed as string.
        $this->webhookSecret = (string) config('services.gocardless.webhook_secret', '');
        $this->advancedFeatures = $advancedFeatures ?? app(GoCardlessAdvancedFeaturesService::class);
        // Client is initialized on-demand (per gym) so each gym can use its own
        // integration settings stored in Gym.settings.
    }

    public function isConfiguredForGym(Gym $gym): bool
    {
        $connection = $this->resolveGymConnection($gym);
        $token = $connection
            ? trim((string) $connection->access_token)
            : '';

        return $token !== '';
    }

    protected function initializeClientForGym(Gym $gym): void
    {
        $connection = $this->resolveGymConnection($gym);
        $token = $connection
            ? trim((string) $connection->access_token)
            : '';
        $this->webhookSecret = (string) config('services.gocardless.webhook_secret', '');

        if (!$connection || $token === '') {
            $this->client = null;
            $this->isConfigured = false;
            return;
        }

        try {
            // The factory hands back the Pro SDK, or the HTTP client when the
            // SDK is missing, using the gym's own OAuth token.
            $this->client = app(GoCardlessClientFactory::class)->makeForConnection($connection);
            $this->isConfigured = true;
        } catch (\Throwable $e) {
            Log::warning('GoCardless client initialization failed', ['error' => $e->getMessage()]);
            $this->client = null;
            $this->isConfigured = false;
        }
    }

    /**
     * Point the service at a gym's GoCardless account. Returns false when
     * the gym has no working connection.
     */
    public function useGym(Gym $gym): bool
    {
        $this->initializeClientForGym($gym);

        return $this->isAvailable();
    }

    protected function resolveGymConnection(Gym $gym): ?GymPaymentConnection
    {
        return GymPaymentConnection::findForGym($gym->id, 'gocardless', 'connected', latest: true);
    }

    /**
     * Check if GoCardless is configured and available
     */
    public function isAvailable(): bool
    {
        return $this->isConfigured && $this->client !== null;
    }

    /**
     * Ensure the client is available before making API calls
     */
    protected function ensureClientAvailable(): void
    {
        if (!$this->isAvailable()) {
            throw new \RuntimeException('GoCardless is not configured. Please install the gocardless/gocardless-pro package and configure your API credentials.');
        }
    }

    /**
     * Create a redirect flow for mandate setup
     */
    public function createRedirectFlow(User $user, Membership $membership, string $successUrl): object
    {
        $gym = $membership->gym ?? Gym::find($user->gym_id);
        if ($gym) {
            $this->initializeClientForGym($gym);
        }

        $this->ensureClientAvailable();
        
        try {
            $redirectFlow = $this->client->redirectFlows()->create([
                'params' => [
                    'description' => "Membership payment for {$membership->membershipPlan->name}",
                    'session_token' => $this->generateSessionToken($user),
                    'success_redirect_url' => $successUrl,
                    'scheme' => 'bacs', // UK Direct Debit
                    'metadata' => [
                        'user_id' => (string) $user->id,
                        'membership_id' => (string) $membership->id,
                        'gym_id' => (string) $user->gym_id,
                    ],
                    'prefilled_customer' => [
                        'given_name' => $user->first_name ?? explode(' ', $user->name)[0],
                        'family_name' => $user->last_name ?? explode(' ', $user->name)[1] ?? '',
                        'email' => $user->email,
                        'address_line1' => $user->address_line1,
                        'city' => $user->city,
                        'postal_code' => $user->postal_code,
                        'country_code' => 'GB',
                    ],
                ],
            ]);

            Log::info('GoCardless redirect flow created', [
                'flow_id' => $redirectFlow->id,
                'user_id' => $user->id,
            ]);

            return $redirectFlow;

        } catch (\Exception $e) {
            Log::error('Failed to create GoCardless redirect flow', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            throw PaymentException::mandateSetupFailed($e->getMessage());
        }
    }

    /**
     * Complete redirect flow and save mandate
     */
    public function completeRedirectFlow(string $redirectFlowId, string $sessionToken): array
    {
        $this->ensureClientAvailable();
        
        try {
            $completedFlow = $this->client->redirectFlows()->complete($redirectFlowId, [
                'params' => [
                    'session_token' => $sessionToken,
                ],
            ]);

            $customerId = $completedFlow->links->customer;
            $mandateId = $completedFlow->links->mandate;

            Log::info('GoCardless redirect flow completed', [
                'flow_id' => $redirectFlowId,
                'customer_id' => $customerId,
                'mandate_id' => $mandateId,
            ]);

            return [
                'customer_id' => $customerId,
                'mandate_id' => $mandateId,
                'confirmation_url' => $completedFlow->confirmation_url,
            ];

        } catch (\Exception $e) {
            Log::error('Failed to complete GoCardless redirect flow', [
                'flow_id' => $redirectFlowId,
                'error' => $e->getMessage(),
            ]);

            throw PaymentException::mandateSetupFailed($e->getMessage());
        }
    }

    /**
     * Create a payment using an existing mandate
     */
    public function createPayment(User $user, float $amount, string $description, ?int $referenceId = null): object
    {
        $gym = Gym::find($user->gym_id);
        if ($gym) {
            $this->initializeClientForGym($gym);
        }

        $this->ensureClientAvailable();
        
        if (!$user->gocardless_mandate_id) {
            throw PaymentException::noMandate();
        }

        try {
            $params = [
                'amount' => $this->toMinorUnit($amount),
                'currency' => $this->currencyForGym($gym),
                'description' => $description,
                'links' => [
                    'mandate' => $user->gocardless_mandate_id,
                ],
                'metadata' => [
                    'user_id' => (string) $user->id,
                    'gym_id' => (string) $user->gym_id,
                    'reference_id' => (string) $referenceId,
                ],
            ];

            $appFeeMinor = $this->advancedFeatures->appFeeMinorForAmount($amount);
            if ($appFeeMinor !== null) {
                $params['app_fee'] = $appFeeMinor;
                $params['metadata']['app_fee_minor'] = (string) $appFeeMinor;
            }

            if ($this->advancedFeatures->isSuccessPlusEnabled()) {
                $params['retry_if_possible'] = true;
                $params['metadata']['success_plus_retry_if_possible'] = '1';
            }

            $payment = $this->client->payments()->create([
                'params' => $params,
                'headers' => [
                    'Idempotency-Key' => $this->generateIdempotencyKey($user->id, $amount, $referenceId, $description),
                ],
            ]);

            Log::info('GoCardless payment created', [
                'payment_id' => $payment->id,
                'amount' => $amount,
                'user_id' => $user->id,
            ]);

            return $payment;

        } catch (\Exception $e) {
            Log::error('GoCardless payment creation failed', [
                'user_id' => $user->id,
                'amount' => $amount,
                'error' => $e->getMessage(),
            ]);

            throw PaymentException::paymentCreationFailed($e->getMessage());
        }
    }

    public function createPaymentForMandate(
        Gym $gym,
        string $mandateId,
        float $amount,
        string $description,
        int $userId,
        ?int $referenceId = null,
        array $metadata = [],
        ?string $currency = null,
        ?string $idempotencyKey = null,
    ): object {
        $this->initializeClientForGym($gym);
        $this->ensureClientAvailable();

        if (trim($mandateId) === '') {
            throw PaymentException::noMandate();
        }

        try {
            $params = [
                'amount' => $this->toMinorUnit($amount),
                'currency' => strtoupper(trim((string) $currency)) !== '' ? strtoupper(trim((string) $currency)) : $this->currencyForGym($gym),
                'description' => $description,
                'links' => [
                    'mandate' => $mandateId,
                ],
                'metadata' => array_filter(array_merge($metadata, [
                    'user_id' => (string) $userId,
                    'gym_id' => (string) $gym->id,
                    'reference_id' => (string) $referenceId,
                ]), static fn ($value): bool => $value !== null && $value !== ''),
            ];

            $appFeeMinor = $this->advancedFeatures->appFeeMinorForAmount($amount);
            if ($appFeeMinor !== null) {
                $params['app_fee'] = $appFeeMinor;
                $params['metadata']['app_fee_minor'] = (string) $appFeeMinor;
            }

            if ($this->advancedFeatures->isSuccessPlusEnabled()) {
                $params['retry_if_possible'] = true;
                $params['metadata']['success_plus_retry_if_possible'] = '1';
            }

            $payment = $this->client->payments()->create([
                'params' => $params,
                'headers' => [
                    'Idempotency-Key' => $idempotencyKey !== null && trim($idempotencyKey) !== ''
                        ? trim($idempotencyKey)
                        : $this->generateIdempotencyKey($userId, $amount, $referenceId, $description),
                ],
            ]);

            Log::info('GoCardless payment created for mandate', [
                'payment_id' => $payment->id,
                'amount' => $amount,
                'user_id' => $userId,
                'gym_id' => $gym->id,
            ]);

            return $payment;
        } catch (\Exception $e) {
            Log::error('GoCardless payment creation failed for mandate', [
                'gym_id' => $gym->id,
                'user_id' => $userId,
                'amount' => $amount,
                'error' => $e->getMessage(),
            ]);

            throw PaymentException::paymentCreationFailed($e->getMessage());
        }
    }

    /**
     * Cancel a pending payment
     */
    public function cancelPayment(string $paymentId, ?Gym $gym = null): bool
    {
        if ($gym) {
            $this->initializeClientForGym($gym);
        }

        if (!$this->isAvailable()) {
            return false;
        }
        
        try {
            $this->client->payments()->cancel($paymentId);

            Log::info('GoCardless payment cancelled', [
                'payment_id' => $paymentId,
            ]);

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to cancel GoCardless payment', [
                'payment_id' => $paymentId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Retry a failed payment
     */
    public function retryPayment(string $paymentId, ?Gym $gym = null): object
    {
        if ($gym) {
            $this->initializeClientForGym($gym);
        }

        $this->ensureClientAvailable();

        try {
            $payment = $this->client->payments()->retry($paymentId, [
                'params' => [
                    'metadata' => [
                        'retried_at' => now()->toIso8601String(),
                    ],
                ],
            ]);

            Log::info('GoCardless payment retry initiated', [
                'payment_id' => $paymentId,
            ]);

            return $payment;

        } catch (\Exception $e) {
            Log::error('Failed to retry GoCardless payment', [
                'payment_id' => $paymentId,
                'error' => $e->getMessage(),
            ]);

            throw PaymentException::retryFailed($e->getMessage());
        }
    }

    /**
     * Refund a payment. GoCardless asks for the total refunded on the payment
     * so far, including this refund, as a guard against refunding twice.
     *
     * @param array<string, string> $metadata
     */
    public function refundPayment(
        string $paymentId,
        float $amount,
        ?float $totalRefundedIncludingThis = null,
        ?string $idempotencyKey = null,
        array $metadata = [],
    ): array {
        if (!$this->isAvailable()) {
            return [
                'success' => false,
                'error' => 'GoCardless is not connected for this gym.',
            ];
        }

        $amountMinor = $this->toMinorUnit($amount);
        $totalMinor = $totalRefundedIncludingThis !== null
            ? $this->toMinorUnit($totalRefundedIncludingThis)
            : $amountMinor;

        try {
            $refund = $this->client->refunds()->create([
                'params' => [
                    'amount' => $amountMinor,
                    'total_amount_confirmation' => max($amountMinor, $totalMinor),
                    'links' => [
                        'payment' => $paymentId,
                    ],
                    'metadata' => array_slice(array_filter(array_merge([
                        'refunded_at' => now()->toIso8601String(),
                    ], $metadata), static fn ($value): bool => $value !== null && $value !== ''), 0, 3, true),
                ],
                'headers' => [
                    'Idempotency-Key' => $idempotencyKey !== null && trim($idempotencyKey) !== ''
                        ? trim($idempotencyKey)
                        : 'refund:' . hash('sha256', $paymentId . '|' . $amountMinor . '|' . $totalMinor),
                ],
            ]);

            Log::info('GoCardless refund created', [
                'payment_id' => $paymentId,
                'refund_id' => $refund->id,
                'amount' => $amount,
            ]);

            return [
                'success' => true,
                'refund_id' => $refund->id,
                'status' => $refund->status ?? 'created',
            ];

        } catch (\Exception $e) {
            Log::error('GoCardless refund failed', [
                'payment_id' => $paymentId,
                'amount' => $amount,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * @param array<string, string> $metadata
     */
    public function refundGymPayment(
        Gym $gym,
        string $paymentId,
        float $amount,
        ?float $totalRefundedIncludingThis = null,
        ?string $idempotencyKey = null,
        array $metadata = [],
    ): array {
        $this->initializeClientForGym($gym);

        return $this->refundPayment($paymentId, $amount, $totalRefundedIncludingThis, $idempotencyKey, $metadata);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function createOutboundPayment(
        Gym $gym,
        int $amountMinor,
        string $description,
        string $recipientBankAccountId,
        array $options = [],
    ): array {
        if (!$this->advancedFeatures->isOutboundPaymentsEnabled()) {
            throw new \RuntimeException('Outbound Payments are disabled in platform settings.');
        }

        $this->initializeClientForGym($gym);
        $this->ensureClientAvailable();

        $connection = $this->resolveGymConnection($gym);
        if (!$connection || trim((string) $connection->provider_creditor_id) === '') {
            throw new \RuntimeException('Cannot create outbound payment: gym GoCardless connection is missing creditor id.');
        }

        $params = [
            'amount' => max(1, $amountMinor),
            'scheme' => 'faster_payments',
            'description' => trim($description),
            'links' => [
                'creditor' => (string) $connection->provider_creditor_id,
                'recipient_bank_account' => trim($recipientBankAccountId),
            ],
        ];

        $reference = trim((string) ($options['reference'] ?? ''));
        if ($reference !== '') {
            $params['reference'] = $reference;
        }

        $executionDate = trim((string) ($options['execution_date'] ?? ''));
        if ($executionDate !== '') {
            $params['execution_date'] = $executionDate;
        }

        $metadata = $options['metadata'] ?? [];
        if (is_array($metadata) && $metadata !== []) {
            $params['metadata'] = $metadata;
        }

        $request = ['params' => $params];
        $idempotencyKey = trim((string) ($options['idempotency_key'] ?? ''));
        if ($idempotencyKey !== '') {
            $request['headers'] = ['Idempotency-Key' => $idempotencyKey];
        }

        $resource = $this->outboundPaymentsResource()->create($request);

        return $this->resourceToArray($resource);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function createWithdrawalOutboundPayment(
        Gym $gym,
        int $amountMinor,
        string $description,
        array $options = [],
    ): array {
        if (!$this->advancedFeatures->isOutboundPaymentsEnabled()) {
            throw new \RuntimeException('Outbound Payments are disabled in platform settings.');
        }

        $this->initializeClientForGym($gym);
        $this->ensureClientAvailable();

        $connection = $this->resolveGymConnection($gym);

        $params = [
            'amount' => max(1, $amountMinor),
            'scheme' => 'faster_payments',
            'description' => trim($description),
        ];

        if ($connection && trim((string) $connection->provider_creditor_id) !== '') {
            $params['links'] = [
                'creditor' => trim((string) $connection->provider_creditor_id),
            ];
        }

        $reference = trim((string) ($options['reference'] ?? ''));
        if ($reference !== '') {
            $params['reference'] = $reference;
        }

        $executionDate = trim((string) ($options['execution_date'] ?? ''));
        if ($executionDate !== '') {
            $params['execution_date'] = $executionDate;
        }

        $metadata = $options['metadata'] ?? [];
        if (is_array($metadata) && $metadata !== []) {
            $params['metadata'] = $metadata;
        }

        // withdraw() is the name on the SDK's OutboundPaymentsService and on
        // GoCardlessHttpResource. The SDK has no createWithdrawal().
        $resource = $this->outboundPaymentsResource()->withdraw([
            'params' => $params,
        ]);

        return $this->resourceToArray($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function approveOutboundPayment(Gym $gym, string $outboundPaymentId): array
    {
        $this->initializeClientForGym($gym);
        $this->ensureClientAvailable();

        $resource = $this->outboundPaymentsResource()->approve(trim($outboundPaymentId), [
            'params' => [],
        ]);

        return $this->resourceToArray($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelOutboundPayment(Gym $gym, string $outboundPaymentId): array
    {
        $this->initializeClientForGym($gym);
        $this->ensureClientAvailable();

        $resource = $this->outboundPaymentsResource()->cancel(trim($outboundPaymentId), [
            'params' => [],
        ]);

        return $this->resourceToArray($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function getOutboundPayment(Gym $gym, string $outboundPaymentId): array
    {
        $this->initializeClientForGym($gym);
        $this->ensureClientAvailable();

        $resource = $this->outboundPaymentsResource()->get(trim($outboundPaymentId));

        return $this->resourceToArray($resource);
    }

    /**
     * Get payment status
     */
    public function getPaymentStatus(string $paymentId): array
    {
        $this->ensureClientAvailable();
        
        try {
            $payment = $this->client->payments()->get($paymentId);

            return [
                'id' => $payment->id,
                'status' => $payment->status,
                'amount' => $payment->amount / 100,
                'charge_date' => $payment->charge_date,
                'created_at' => $payment->created_at,
            ];

        } catch (\Exception $e) {
            Log::error('Failed to get GoCardless payment status', [
                'payment_id' => $paymentId,
                'error' => $e->getMessage(),
            ]);

            throw PaymentException::statusCheckFailed($e->getMessage());
        }
    }

    /**
     * Get mandate status
     */
    public function getMandateStatus(string $mandateId): array
    {
        $this->ensureClientAvailable();
        
        try {
            $mandate = $this->client->mandates()->get($mandateId);

            return [
                'id' => $mandate->id,
                'status' => $mandate->status,
                'scheme' => $mandate->scheme,
                'reference' => $mandate->reference,
                'next_possible_charge_date' => $mandate->next_possible_charge_date,
            ];

        } catch (\Exception $e) {
            Log::error('Failed to get GoCardless mandate status', [
                'mandate_id' => $mandateId,
                'error' => $e->getMessage(),
            ]);

            return [
                'id' => $mandateId,
                'status' => 'unknown',
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Cancel a mandate
     */
    public function cancelMandate(string $mandateId): bool
    {
        $this->ensureClientAvailable();
        
        try {
            $this->client->mandates()->cancel($mandateId);

            Log::info('GoCardless mandate cancelled', [
                'mandate_id' => $mandateId,
            ]);

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to cancel GoCardless mandate', [
                'mandate_id' => $mandateId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Get customer details
     */
    public function getCustomer(string $customerId): ?object
    {
        $this->ensureClientAvailable();
        
        try {
            return $this->client->customers()->get($customerId);
        } catch (\Exception $e) {
            Log::error('Failed to get GoCardless customer', [
                'customer_id' => $customerId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Update customer details
     */
    public function updateCustomer(string $customerId, array $data): bool
    {
        $this->ensureClientAvailable();
        
        try {
            $this->client->customers()->update($customerId, [
                'params' => $data,
            ]);

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to update GoCardless customer', [
                'customer_id' => $customerId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Verify webhook signature
     */
    public function verifyWebhookSignature(string $payload, string $signature): bool
    {
        $computedSignature = hash_hmac('sha256', $payload, $this->webhookSecret);
        return hash_equals($computedSignature, $signature);
    }

    /**
     * Process webhook event
     */
    public function processWebhook(array $events): void
    {
        foreach ($events as $event) {
            $resourceType = $event['resource_type'] ?? null;
            $action = $event['action'] ?? null;

            Log::info('Processing GoCardless webhook', [
                'resource_type' => $resourceType,
                'action' => $action,
                'event_id' => $event['id'] ?? null,
            ]);

            match($resourceType) {
                'payments' => $this->handlePaymentEvent($event),
                'mandates' => $this->handleMandateEvent($event),
                'refunds' => $this->handleRefundEvent($event),
                default => Log::warning('Unknown GoCardless webhook resource type', ['type' => $resourceType]),
            };
        }
    }

    // Event handlers

    protected function handlePaymentEvent(array $event): void
    {
        $paymentId = $event['links']['payment'] ?? null;
        $action = $event['action'] ?? null;

        if (!$paymentId) {
            return;
        }

        $payment = Payment::where('provider_payment_id', $paymentId)->first();

        if (!$payment) {
            Log::warning('Payment not found for GoCardless event', [
                'payment_id' => $paymentId,
            ]);
            return;
        }

        match($action) {
            'confirmed', 'paid_out' => $payment->markAsSuccessful($paymentId),
            'failed' => $this->markPaymentFailed($payment, $event),
            'cancelled' => $payment->markAsCancelled(),
            'charged_back' => $this->handleChargeback($payment, $event),
            default => null,
        };
    }

    /**
     * A direct debit failed after collection was submitted — GoCardless only
     * tells us via webhook, so this is where staff get notified.
     */
    protected function markPaymentFailed(Payment $payment, array $event): void
    {
        $payment->markAsFailed(
            $event['details']['description'] ?? 'Payment failed',
            $event['details']['cause'] ?? null
        );

        try {
            event(new \App\Events\PaymentFailed($payment));
        } catch (\Exception $e) {
            Log::warning('PaymentFailed event dispatch failed', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function handleMandateEvent(array $event): void
    {
        $mandateId = $event['links']['mandate'] ?? null;
        $action = $event['action'] ?? null;

        if (!$mandateId) {
            return;
        }

        $user = User::where('gocardless_mandate_id', $mandateId)->first();

        if (!$user) {
            return;
        }

        if (in_array($action, ['cancelled', 'failed', 'expired'])) {
            $user->update([
                'gocardless_mandate_id' => null,
                'gocardless_mandate_status' => $action,
            ]);

            Log::info('User mandate invalidated', [
                'user_id' => $user->id,
                'mandate_id' => $mandateId,
                'action' => $action,
            ]);
        }
    }

    protected function handleRefundEvent(array $event): void
    {
        $refundId = $event['links']['refund'] ?? null;
        $action = $event['action'] ?? null;

        Log::info('GoCardless refund event', [
            'refund_id' => $refundId,
            'action' => $action,
        ]);
    }

    protected function handleChargeback(Payment $payment, array $event): void
    {
        $payment->processRefund(
            $payment->amount,
            'Chargeback: ' . ($event['details']['description'] ?? 'Customer disputed')
        );

        Log::warning('Payment charged back', [
            'payment_id' => $payment->id,
            'gocardless_payment_id' => $payment->provider_payment_id,
        ]);
    }

    // Helpers

    protected function generateSessionToken(User $user): string
    {
        return hash('sha256', $user->id . $user->email . now()->timestamp . config('app.key'));
    }

    protected function generateIdempotencyKey(int $userId, float $amount, ?int $referenceId, string $description = ''): string
    {
        return hash('sha256', implode('|', [
            $userId,
            $this->toMinorUnit($amount),
            $referenceId ?? 'null',
            $description,
            now()->format('Y-m-d'),
        ]));
    }

    protected function toMinorUnit(float $amount): int
    {
        return (int) round($amount * 100);
    }

    protected function currencyForGym(?Gym $gym): string
    {
        $currency = strtoupper(trim((string) ($gym?->currency ?? '')));

        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : 'GBP';
    }

    /**
     * @return array<string, mixed>
     */
    protected function resourceToArray(mixed $resource): array
    {
        if (is_array($resource)) {
            return $resource;
        }

        // The Pro SDK keeps a resource's fields protected, so json_encode()
        // of it only shows api_response. The decoded body holds the fields.
        if (is_object($resource) && isset($resource->api_response) && is_object($resource->api_response->body ?? null)) {
            $body = json_decode(json_encode($resource->api_response->body) ?: '{}', true);
            if (is_array($body)) {
                foreach ($body as $value) {
                    if (is_array($value) && !array_is_list($value)) {
                        return $value;
                    }
                }
            }
        }

        if (is_object($resource)) {
            $encoded = json_encode($resource);
            if (is_string($encoded)) {
                $decoded = json_decode($encoded, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        return [];
    }

    protected function outboundPaymentsResource(): object
    {
        if (!is_object($this->client) || !method_exists($this->client, 'outboundPayments')) {
            throw new \RuntimeException('Outbound Payments are not supported by the active GoCardless client runtime.');
        }

        return $this->client->outboundPayments();
    }
}
