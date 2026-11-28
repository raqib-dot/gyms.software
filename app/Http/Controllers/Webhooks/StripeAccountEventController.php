<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\GymPaymentConnection;
use App\Services\StripeConnectedAccountService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\SignatureVerificationException;
use Throwable;

/**
 * Where Stripe tells us an account it holds for a gym has changed.
 *
 * These are v2 events, which arrive at their own endpoint with their own
 * signing secret and carry only a pointer to what changed rather than the
 * object itself — so the handler reads the account back from Stripe. That is
 * why this is a separate endpoint from /webhooks/stripe, which handles the
 * older events that carry a full copy of the object.
 *
 * The one that matters is the merchant capability going active: until it
 * does, the gym has an account but cannot take a payment with it.
 */
class StripeAccountEventController extends Controller
{
    public const MERCHANT_CAPABILITY_UPDATED = 'v2.core.account[configuration.merchant].capability_status_updated';

    /**
     * Stripe's own default. Spelled out here rather than left to default,
     * because reading the SDK constant loads Stripe\Webhook, and the tests
     * that alias-mock that class fail once anything else has loaded it.
     */
    public const SIGNATURE_TOLERANCE_SECONDS = 300;

    public function handle(Request $request, StripeConnectedAccountService $accounts): Response
    {
        $startedAt = microtime(true);
        $diagnostics = [
            'verification_status' => 'error',
            'event_type' => null,
            'event_id' => null,
            'livemode' => null,
            'connected_account_id' => null,
            'gym_id' => null,
        ];

        $response = $this->processEvent($request, $accounts, $diagnostics);

        $this->recordAttempt($request, $diagnostics, $response, $startedAt);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $diagnostics
     */
    protected function processEvent(Request $request, StripeConnectedAccountService $accounts, array &$diagnostics): Response
    {
        $secret = trim((string) config('services.stripe_accounts.event_secret', ''));
        if ($secret === '') {
            Log::warning('Stripe account event received but no event secret configured');
            $diagnostics['verification_status'] = 'missing_secret';

            return response('Event secret not configured', 500);
        }

        $payload = $request->getContent();

        try {
            $notification = $accounts->client()->parseEventNotification(
                $payload,
                (string) $request->header('Stripe-Signature'),
                $secret,
                self::SIGNATURE_TOLERANCE_SECONDS
            );
        } catch (SignatureVerificationException $e) {
            Log::warning('Stripe account event signature verification failed', [
                'error' => $e->getMessage(),
            ]);
            $diagnostics['verification_status'] = 'invalid_signature';

            return response('Invalid signature', 400);
        } catch (Throwable $e) {
            Log::error('Stripe account event could not be read', [
                'error' => $e->getMessage(),
            ]);

            return response('Event error', 400);
        }

        $eventType = (string) ($notification->type ?? '');
        $diagnostics['verification_status'] = 'verified';
        $diagnostics['event_type'] = $eventType;
        $diagnostics['event_id'] = (string) ($notification->id ?? '');
        $diagnostics['livemode'] = (bool) ($notification->livemode ?? false);

        if ($eventType !== self::MERCHANT_CAPABILITY_UPDATED) {
            return response('Unhandled event type', 200);
        }

        // The notification names the account rather than carrying it. Read the
        // id off the decoded payload: the SDK only exposes related_object on
        // the event classes it generates, and this endpoint should not fall
        // over on an event shape it has not been taught.
        $accountId = $this->accountIdFromPayload($payload);
        $diagnostics['connected_account_id'] = $accountId;

        if ($accountId === null) {
            Log::warning('Stripe account event arrived without an account id', [
                'event_id' => $diagnostics['event_id'],
                'type' => $eventType,
            ]);

            return response('Event did not name an account', 400);
        }

        $connection = $accounts->findConnectionByAccountId($accountId);
        if (!$connection instanceof GymPaymentConnection) {
            // Another node in the cluster owns this gym. Acknowledge it so
            // Stripe stops retrying a delivery this node can never act on.
            Log::info('Stripe account event is for an account this node does not hold', [
                'account' => $accountId,
                'event_id' => $diagnostics['event_id'],
            ]);

            return response('Account is not held on this node', 200);
        }

        $diagnostics['gym_id'] = (int) $connection->gym_id;

        $connection = $accounts->refreshAccountStatus($connection);
        $metadata = is_array($connection->metadata) ? $connection->metadata : [];

        Log::info('Stripe account capability updated', [
            'gym_id' => $connection->gym_id,
            'account' => $accountId,
            'merchant_capability_status' => $metadata['merchant_capability_status'] ?? null,
            'charges_enabled' => $metadata['charges_enabled'] ?? null,
        ]);

        return response('OK', 200);
    }

    protected function accountIdFromPayload(string $payload): ?string
    {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        $accountId = trim((string) (
            data_get($decoded, 'related_object.id')
            ?? data_get($decoded, 'context')
            ?? ''
        ));

        return $accountId === '' ? null : $accountId;
    }

    /**
     * Recorded the same way as the older Stripe webhook, so the admin
     * delivery history counts both endpoints.
     *
     * @param  array<string, mixed>  $diagnostics
     */
    protected function recordAttempt(Request $request, array $diagnostics, Response $response, float $startedAt): void
    {
        try {
            AuditLog::query()->create([
                'gym_id' => $diagnostics['gym_id'] ?? null,
                'user_id' => null,
                'auditable_type' => 'App\\Models\\System',
                'auditable_id' => 0,
                'event' => 'stripe_webhook',
                'old_values' => null,
                'new_values' => [
                    'verification_status' => (string) $diagnostics['verification_status'],
                    'event_type' => $diagnostics['event_type'],
                    'event_id' => $diagnostics['event_id'],
                    'livemode' => $diagnostics['livemode'],
                    'connected_account_id' => $diagnostics['connected_account_id'],
                    'response_status' => $response->getStatusCode(),
                    'response_message' => mb_substr((string) $response->getContent(), 0, 240),
                    'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ],
                'ip_address' => $request->ip(),
                'user_agent' => (string) $request->userAgent(),
                'url' => $request->fullUrl(),
                'notes' => 'Stripe account event ' . (string) $diagnostics['verification_status'],
            ]);
        } catch (Throwable $exception) {
            Log::warning('Failed to persist Stripe account event diagnostics record', [
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
