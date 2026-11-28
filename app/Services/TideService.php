<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\Payment;
use App\Exceptions\PaymentException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;

class TideService
{
    protected string $baseUrl;
    protected ?string $apiKey;
    protected ?string $accountId;
    protected bool $configured = false;

    public function __construct()
    {
        $this->baseUrl = config('services.tide.url', 'https://api.tide.co/v1');
        $this->apiKey = config('services.tide.api_key');
        $this->accountId = config('services.tide.account_id');
        
        // Service is considered configured if API key is available
        $this->configured = !empty($this->apiKey);
    }

    /**
     * Check if the service is properly configured
     */
    public function isAvailable(): bool
    {
        return $this->configured;
    }

    /**
     * Ensure service is configured before making API calls
     */
    protected function ensureConfigured(): void
    {
        if (!$this->configured) {
            throw new \RuntimeException('Tide service is not configured. Please set TIDE_API_KEY in your environment.');
        }
    }

    /**
     * Get account balance
     */
    public function getBalance(?string $accountId = null): array
    {
        $accountId = $accountId ?? $this->accountId;

        try {
            $response = $this->makeRequest('GET', "/accounts/{$accountId}/balance");

            return [
                'available' => $response['available_balance'] / 100,
                'current' => $response['current_balance'] / 100,
                'currency' => $response['currency'] ?? 'GBP',
                'updated_at' => now()->toIso8601String(),
            ];

        } catch (\Exception $e) {
            Log::error('Failed to get Tide balance', [
                'account_id' => $accountId,
                'error' => $e->getMessage(),
            ]);

            throw PaymentException::balanceCheckFailed($e->getMessage());
        }
    }

    /**
     * Get recent transactions
     */
    public function getTransactions(
        ?Carbon $from = null,
        ?Carbon $to = null,
        int $limit = 100,
        ?string $accountId = null
    ): array {
        $accountId = $accountId ?? $this->accountId;
        $from = $from ?? now()->subDays(30);
        $to = $to ?? now();

        try {
            $response = $this->makeRequest('GET', "/accounts/{$accountId}/transactions", [
                'from_date' => $from->format('Y-m-d'),
                'to_date' => $to->format('Y-m-d'),
                'limit' => $limit,
            ]);

            return array_map(function ($tx) {
                return [
                    'id' => $tx['id'],
                    'amount' => $tx['amount'] / 100,
                    'currency' => $tx['currency'] ?? 'GBP',
                    'type' => $tx['type'],
                    'description' => $tx['description'] ?? '',
                    'reference' => $tx['reference'] ?? '',
                    'counterparty' => $tx['counterparty_name'] ?? null,
                    'date' => $tx['transaction_date'],
                    'status' => $tx['status'],
                ];
            }, $response['transactions'] ?? []);

        } catch (\Exception $e) {
            Log::error('Failed to get Tide transactions', [
                'account_id' => $accountId,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Create a payment request (invoice link)
     */
    public function createPaymentRequest(
        string $recipientEmail,
        float $amount,
        string $description,
        ?array $metadata = null
    ): string {
        try {
            $response = $this->makeRequest('POST', '/payment-requests', [
                'amount' => (int) ($amount * 100),
                'currency' => 'GBP',
                'description' => $description,
                'recipient_email' => $recipientEmail,
                'account_id' => $this->accountId,
                'metadata' => $metadata ?? [],
                'expires_at' => now()->addDays(7)->toIso8601String(),
            ]);

            Log::info('Tide payment request created', [
                'request_id' => $response['id'],
                'amount' => $amount,
                'recipient' => $recipientEmail,
            ]);

            return $response['id'];

        } catch (\Exception $e) {
            Log::error('Failed to create Tide payment request', [
                'recipient' => $recipientEmail,
                'amount' => $amount,
                'error' => $e->getMessage(),
            ]);

            throw PaymentException::paymentRequestFailed($e->getMessage());
        }
    }

    /**
     * Check payment request status
     */
    public function getPaymentRequestStatus(string $requestId): array
    {
        try {
            $response = $this->makeRequest('GET', "/payment-requests/{$requestId}");

            return [
                'id' => $response['id'],
                'status' => $response['status'],
                'amount' => $response['amount'] / 100,
                'paid_at' => $response['paid_at'] ?? null,
                'expires_at' => $response['expires_at'],
            ];

        } catch (\Exception $e) {
            Log::error('Failed to get Tide payment request status', [
                'request_id' => $requestId,
                'error' => $e->getMessage(),
            ]);

            return [
                'id' => $requestId,
                'status' => 'unknown',
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Initiate a bank transfer (payout)
     */
    public function createPayout(
        string $recipientName,
        string $sortCode,
        string $accountNumber,
        float $amount,
        string $reference,
        ?string $accountId = null
    ): array {
        $accountId = $accountId ?? $this->accountId;

        try {
            $response = $this->makeRequest('POST', '/payouts', [
                'source_account_id' => $accountId,
                'destination' => [
                    'name' => $recipientName,
                    'sort_code' => $sortCode,
                    'account_number' => $accountNumber,
                ],
                'amount' => (int) ($amount * 100),
                'currency' => 'GBP',
                'reference' => substr($reference, 0, 18), // UK reference max length
            ]);

            Log::info('Tide payout created', [
                'payout_id' => $response['id'],
                'amount' => $amount,
                'recipient' => $recipientName,
            ]);

            return [
                'success' => true,
                'payout_id' => $response['id'],
                'status' => $response['status'],
            ];

        } catch (\Exception $e) {
            Log::error('Failed to create Tide payout', [
                'recipient' => $recipientName,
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
     * Get payout status
     */
    public function getPayoutStatus(string $payoutId): array
    {
        try {
            $response = $this->makeRequest('GET', "/payouts/{$payoutId}");

            return [
                'id' => $response['id'],
                'status' => $response['status'],
                'amount' => $response['amount'] / 100,
                'completed_at' => $response['completed_at'] ?? null,
            ];

        } catch (\Exception $e) {
            return [
                'id' => $payoutId,
                'status' => 'unknown',
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Match incoming payment to member
     */
    public function matchIncomingPayment(array $transaction): ?array
    {
        // Extract reference to match against memberships/users
        $reference = $transaction['reference'] ?? '';
        $amount = $transaction['amount'];

        // Try to match by membership number in reference
        if (preg_match('/MEM-?(\d+)/i', $reference, $matches)) {
            return [
                'type' => 'membership',
                'membership_number' => $matches[1],
                'amount' => $amount,
                'transaction_id' => $transaction['id'],
            ];
        }

        // Try to match by invoice number
        if (preg_match('/INV-?(\d+)/i', $reference, $matches)) {
            return [
                'type' => 'invoice',
                'invoice_number' => $matches[1],
                'amount' => $amount,
                'transaction_id' => $transaction['id'],
            ];
        }

        return null;
    }

    /**
     * Reconcile pending bank transfer payments
     */
    public function reconcilePayments(int $gymId): array
    {
        $pendingPayments = Payment::forGym($gymId)
            ->where('payment_method', 'bank_transfer')
            ->where('status', 'pending')
            ->get();

        if ($pendingPayments->isEmpty()) {
            return ['matched' => 0, 'unmatched' => 0];
        }

        // Get recent transactions
        $transactions = $this->getTransactions(now()->subDays(7));
        $incomingPayments = array_filter($transactions, fn($tx) => 
            $tx['type'] === 'credit' && $tx['status'] === 'completed'
        );

        $matched = 0;
        $unmatched = 0;

        foreach ($pendingPayments as $payment) {
            $found = false;

            foreach ($incomingPayments as $tx) {
                // Match by amount and reference
                if (abs($tx['amount'] - $payment->amount) < 0.01) {
                    $reference = strtolower($tx['reference'] ?? '');
                    $paymentRef = strtolower($payment->idempotency_key ?? '');

                    if (str_contains($reference, $paymentRef) || 
                        str_contains($reference, (string) $payment->id)) {
                        $payment->markAsSuccessful($tx['id']);
                        $matched++;
                        $found = true;
                        break;
                    }
                }
            }

            if (!$found) {
                $unmatched++;
            }
        }

        Log::info('Tide payment reconciliation completed', [
            'gym_id' => $gymId,
            'matched' => $matched,
            'unmatched' => $unmatched,
        ]);

        return [
            'matched' => $matched,
            'unmatched' => $unmatched,
        ];
    }

    /**
     * Get account details
     */
    public function getAccountDetails(?string $accountId = null): array
    {
        $accountId = $accountId ?? $this->accountId;

        $cacheKey = "tide_account_{$accountId}";

        return Cache::remember($cacheKey, now()->addHours(24), function () use ($accountId) {
            try {
                $response = $this->makeRequest('GET', "/accounts/{$accountId}");

                return [
                    'id' => $response['id'],
                    'name' => $response['name'],
                    'sort_code' => $response['sort_code'],
                    'account_number' => $response['account_number'],
                    'currency' => $response['currency'] ?? 'GBP',
                    'type' => $response['type'],
                ];

            } catch (\Exception $e) {
                Log::error('Failed to get Tide account details', [
                    'account_id' => $accountId,
                    'error' => $e->getMessage(),
                ]);

                return [];
            }
        });
    }

    /**
     * Get daily summary for reporting
     */
    public function getDailySummary(Carbon $date, ?string $accountId = null): array
    {
        $accountId = $accountId ?? $this->accountId;

        $transactions = $this->getTransactions($date->startOfDay(), $date->endOfDay(), 500, $accountId);

        $credits = array_filter($transactions, fn($tx) => $tx['type'] === 'credit');
        $debits = array_filter($transactions, fn($tx) => $tx['type'] === 'debit');

        return [
            'date' => $date->toDateString(),
            'total_credits' => array_sum(array_column($credits, 'amount')),
            'total_debits' => array_sum(array_column($debits, 'amount')),
            'credit_count' => count($credits),
            'debit_count' => count($debits),
            'net' => array_sum(array_column($credits, 'amount')) - array_sum(array_column($debits, 'amount')),
        ];
    }

    /**
     * Verify webhook signature
     */
    public function verifyWebhookSignature(string $payload, ?string $signature): bool
    {
        $secret = trim((string) config('services.tide.webhook_secret'));
        if ($secret === '' || ! is_string($signature) || trim($signature) === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $payload, $secret), trim($signature));
    }

    // HTTP client

    protected function makeRequest(string $method, string $endpoint, array $data = []): array
    {
        $this->ensureConfigured();
        
        $http = Http::baseUrl($this->baseUrl)
            ->timeout(30)
            ->withHeaders([
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ]);

        $response = match(strtoupper($method)) {
            'GET' => $http->get($endpoint, $data),
            'POST' => $http->post($endpoint, $data),
            'PUT' => $http->put($endpoint, $data),
            'DELETE' => $http->delete($endpoint),
            default => throw new \InvalidArgumentException("Unsupported method: {$method}"),
        };

        if (!$response->successful()) {
            throw new \Exception($response->json('error') ?? "HTTP {$response->status()}");
        }

        return $response->json();
    }
}
