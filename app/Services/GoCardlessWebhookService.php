<?php

namespace App\Services;

use App\Models\BillingIntent;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\Payment;
use App\Support\Payments\PaymentRetryPolicy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GoCardlessWebhookService
{
    private MembershipBillingStateService $billingState;

    public function __construct(
        private readonly ?GoCardlessClientFactory $clientFactory = null,
        private readonly ?GoCardlessProfileSyncService $profileSyncService = null,
        ?MembershipBillingStateService $billingState = null,
    ) {
        $this->billingState = $billingState ?? app(MembershipBillingStateService::class);
    }

    /**
     * Payment statuses GoCardless reports, mapped to the payment's local
     * status. Anything not listed keeps the local status and only records
     * GoCardless's own status for display.
     */
    private const PAYMENT_PENDING_ACTIONS = [
        'created',
        'submitted',
        'pending_customer_approval',
        'customer_approval_granted',
        'resubmission_requested',
    ];

    /**
     * @param iterable<int, object|array<string, mixed>> $events
     */
    public function handleEvents(iterable $events): void
    {
        foreach ($events as $event) {
            $normalized = $this->normalizeEvent($event);
            if ($this->eventAlreadyHandled($normalized)) {
                continue;
            }

            // Recorded as handled only once it has been: if handling throws,
            // the controller answers 500 and GoCardless's retry of the same
            // event is processed rather than skipped.
            $this->handleEvent($normalized);
            $this->markEventHandled($normalized);
        }
    }

    /**
     * @param array<string, mixed> $event
     */
    private function handleEvent(array $event): void
    {
        match ((string) ($event['resource_type'] ?? '')) {
            'payments' => $this->handlePaymentEvent($event),
            'mandates' => $this->handleMandateEvent($event),
            'subscriptions' => $this->handleSubscriptionEvent($event),
            'refunds' => $this->handleRefundEvent($event),
            'instalment_schedules' => $this->handleInstalmentScheduleEvent($event),
            'billing_requests' => $this->handleBillingRequestEvent($event),
            'creditors' => $this->handleCreditorEvent($event),
            'organisations' => $this->handleOrganisationEvent($event),
            'outbound_payments' => $this->handleOutboundPaymentEvent($event),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $event
     */
    private function handlePaymentEvent(array $event): void
    {
        $paymentId = trim((string) data_get($event, 'links.payment', ''));
        if ($paymentId === '') {
            return;
        }

        $mandateId = trim((string) data_get($event, 'links.mandate', ''));
        $subscriptionId = trim((string) data_get($event, 'links.subscription', ''));
        $instalmentScheduleId = trim((string) data_get($event, 'links.instalment_schedule', ''));

        $payment = $this->findPaymentByProviderId($paymentId);

        if (!$payment) {
            $profile = $this->resolveBillingProfileForProviderLinks($mandateId, $subscriptionId);
            $payment = $this->createPaymentFromWebhook(
                $paymentId,
                $profile,
                $mandateId,
                $subscriptionId,
                $instalmentScheduleId,
            );
        }

        if (!$payment) {
            return;
        }

        $action = trim((string) ($event['action'] ?? ''));
        $now = now();
        $this->recordProviderStatus($payment, $action, $event);

        if (in_array($action, ['confirmed', 'paid_out', 'chargeback_cancelled', 'late_failure_cancelled'], true)) {
            $processedAt = $payment->processed_at ?? $now;
            // Only a succeeded payment can be refunded, so a refunded one was
            // already collected. GoCardless lets a gym refund a confirmed
            // payment before it is paid out, and paid_out still follows.
            // Setting it back to succeeded hid the full refund, and the
            // success steps ran again: a second "payment received" for money
            // already given back.
            $wasRefunded = $payment->status === 'refunded';
            $wasAlreadySucceeded = $payment->status === 'succeeded' || $wasRefunded;

            $payment->forceFill([
                'status' => $wasRefunded ? 'refunded' : 'succeeded',
                'processed_at' => $processedAt,
                'failure_reason' => null,
                'failure_code' => null,
                'next_retry_at' => null,
                'provider_mandate_id' => $mandateId !== '' ? $mandateId : $payment->provider_mandate_id,
                'webhook_data' => $event,
                'webhook_received_at' => $now,
            ])->save();

            $this->updateBillingProfileForPayment($payment, $processedAt);

            // The membership is paid up again: clear any past-due block and
            // move its next due date past the period this payment covers.
            // paid_out follows confirmed for the same payment, so only the
            // first of the two says so.
            if ($payment->membership && !$wasAlreadySucceeded) {
                $this->billingState->recordSuccess($payment->membership, $payment);

                // The last collection a contract owes: cancel the
                // subscription before it takes another.
                app(MembershipRenewalChargeService::class)->stopCollectingAfterLastContractPayment($payment->membership, 'gocardless');
            }

            return;
        }

        if ($action === 'cancelled') {
            // GoCardless drops pending payments when a mandate or subscription
            // is cancelled. A row we had already withdrawn is cancelled here
            // too; only one still open was cancelled by someone else.
            $wasOpen = in_array($payment->status, ['pending', 'processing'], true);

            if ($payment->status !== 'succeeded') {
                $payment->forceFill([
                    'status' => 'cancelled',
                    'next_retry_at' => null,
                    'provider_mandate_id' => $mandateId !== '' ? $mandateId : $payment->provider_mandate_id,
                    'webhook_data' => $event,
                    'webhook_received_at' => $now,
                ])->save();
            }

            if ($wasOpen && $payment->membership) {
                $this->handleOpenPaymentCancelled($payment, $event);
            }

            return;
        }

        if ($action === 'failed' && (bool) data_get($event, 'details.will_attempt_retry', false)) {
            // Success+ will collect this again on the best day for the payer.
            // It is not a failure yet: nobody is chased, the gym's own retry
            // does not start, and the member is not stopped at the door.
            $metadata = is_array($payment->metadata) ? $payment->metadata : [];
            $metadata['success_plus_retry_pending'] = true;
            $metadata['success_plus_last_failure'] = (string) data_get($event, 'details.description', '');

            $payment->forceFill([
                'status' => 'pending',
                'next_retry_at' => null,
                'provider_mandate_id' => $mandateId !== '' ? $mandateId : $payment->provider_mandate_id,
                'metadata' => $metadata,
                'webhook_data' => $event,
                'webhook_received_at' => $now,
            ])->save();

            return;
        }

        if ($action === 'failed' && $payment->status === 'cancelled'
            && array_key_exists('superseded_by_payment_id', is_array($payment->metadata) ? $payment->metadata : [])) {
            // The member already paid for this period another way (at the
            // kiosk or the desk) and this Direct Debit was withdrawn. If it
            // had already been submitted, GoCardless can still report it
            // failing. Nothing is owed, so nobody is chased or stopped.
            $payment->forceFill([
                'webhook_data' => $event,
                'webhook_received_at' => $now,
            ])->save();

            return;
        }

        if (in_array($action, ['failed', 'charged_back', 'late_failure', 'late_failure_settled', 'customer_approval_denied'], true)) {
            $reason = (string) data_get($event, 'details.description', 'Payment failed');
            $wasAlreadyFailed = $payment->status === 'failed';
            $metadata = is_array($payment->metadata) ? $payment->metadata : [];
            $retriedByGoCardless = (bool) ($metadata['success_plus_retry_pending'] ?? false);
            unset($metadata['success_plus_retry_pending']);

            $payment->forceFill([
                'provider_mandate_id' => $mandateId !== '' ? $mandateId : $payment->provider_mandate_id,
                'metadata' => $metadata,
                'webhook_data' => $event,
                'webhook_received_at' => $now,
            ])->save();

            if ($payment->boughtNothing()) {
                // Pay & Renew that had already failed when the checkout
                // completed, so the membership was left as it was. Nothing
                // is owed on it. Recording the failure marked a member who
                // was still paid up as unpaid, stopped them at the door and
                // emailed them.
                return;
            }

            if (!$wasAlreadyFailed) {
                // markAsFailed also sets the retry clock from the gym's rule.
                $payment->markAsFailed($reason, is_string(data_get($event, 'details.cause')) ? (string) data_get($event, 'details.cause') : null);

                // Success+ already retried this one; charging again on the
                // gym's own schedule would be a second round of retries.
                if ($retriedByGoCardless) {
                    $payment->forceFill([
                        'next_retry_at' => null,
                        'retry_count' => max((int) $payment->retry_count, PaymentRetryPolicy::forGym($payment->gym)->attempts),
                    ])->save();
                }
            }

            // The member disputed this payment with their bank. The retry
            // sweep would take the same money again without asking them,
            // which invites another claim and another fee. The period stays
            // unpaid until they pay at the gym or in the portal. With the
            // retry count at the gym's limit the payments ledger does not
            // offer Retry on it either.
            if ($action === 'charged_back') {
                $metadata = is_array($payment->metadata) ? $payment->metadata : [];
                $metadata['charged_back_at'] = $metadata['charged_back_at'] ?? $now->toIso8601String();

                $payment->forceFill([
                    'next_retry_at' => null,
                    'retry_count' => max((int) $payment->retry_count, PaymentRetryPolicy::forGym($payment->gym)->attempts),
                    'metadata' => $metadata,
                ])->save();
            }

            $this->updateBillingProfileForFailure($payment, $reason);

            // A checkout's first payment for a membership that renews by
            // itself is a period the member now owes, like a failed renewal.
            $this->billingState->markFirstPaymentAsOwed($payment);

            // Stop the member at the door and tell the owner and the member.
            if ($payment->membership) {
                $this->billingState->recordFailure($payment, $reason);
            }

            return;
        }

        if (in_array($action, self::PAYMENT_PENDING_ACTIONS, true)) {
            // An earlier step arriving late does not undo a collection, or
            // the full refund of one.
            $payment->forceFill([
                'status' => in_array($payment->status, ['succeeded', 'refunded'], true) ? $payment->status : 'pending',
                'failure_reason' => $action === 'resubmission_requested' ? null : $payment->failure_reason,
                'failure_code' => $action === 'resubmission_requested' ? null : $payment->failure_code,
                'provider_mandate_id' => $mandateId !== '' ? $mandateId : $payment->provider_mandate_id,
                'webhook_data' => $event,
                'webhook_received_at' => $now,
            ])->save();
        }
    }

    /**
     * A charge still on its way was cancelled at GoCardless before any money
     * moved.
     *
     * When the member cancelled it at their bank, or the mandate or bank
     * account stopped working, the period it was for is still owed: it is
     * treated as a failed payment. The nightly run moved the due date past
     * that period when it made the charge, so leaving it cancelled gave the
     * member the period for nothing.
     *
     * When the gym cancelled the payment itself, that was the owner's
     * decision, for example to waive it or to take cash. It is left alone,
     * and not charged again. That includes the gym cancelling the mandate
     * (the Cancel mandate button, or its own API call): GoCardless then
     * cancels the payment with the mandate as the cause, but the request
     * came from the gym (origin "api"), not the member. It also includes a
     * mandate GoCardless cancelled because the gym asked it to (origin
     * "gocardless"), which can end every mandate the gym has at once.
     *
     * @param array<string, mixed> $event
     */
    private function handleOpenPaymentCancelled(Payment $payment, array $event): void
    {
        $cause = strtolower(trim((string) data_get($event, 'details.cause', '')));
        $origin = strtolower(trim((string) data_get($event, 'details.origin', '')));
        $description = (string) data_get($event, 'details.description', '');

        if (!self::cancellationLeavesPeriodOwed($origin, $cause, $description)) {
            Log::warning('A GoCardless payment was cancelled by the gym or for an unknown reason. The period it was for was left as it is.', [
                'payment_id' => $payment->id,
                'membership_id' => $payment->membership_id,
                'provider_payment_id' => $payment->provider_payment_id,
                'cause' => $cause,
                'origin' => $origin,
            ]);

            return;
        }

        $this->billingState->reopenCancelledPeriod($payment, $cause);
    }

    /**
     * Whether GoCardless cancelled a payment because of the payer, their
     * bank or their mandate, so the period it was for is still owed, rather
     * than because the gym asked. Read from the event's details, following
     * GoCardless's list of causes for a cancelled payment:
     *
     * - origin "bank" (or the payer): the payer or their bank stopped it.
     *   The mandate was cancelled at the bank, the account closed or moved,
     *   the payment was stopped or disputed, and so on. Owed.
     * - origin "gocardless": owed only when the mandate expired. A mandate
     *   GoCardless cancelled, or an instalment schedule it ended, was at the
     *   gym's request. For PayTo (faster_payments) mandates, GoCardless
     *   reports an expired mandate with the cause "mandate_cancelled" and
     *   says so in the description, so that is read too.
     * - origin "api": the gym, from the dashboard or its own calls.
     * - no origin: owed only for a mandate or bank account cause, as before.
     */
    private static function cancellationLeavesPeriodOwed(string $origin, string $cause, string $description = ''): bool
    {
        $origin = strtolower(trim($origin));
        $cause = strtolower(trim($cause));

        return match ($origin) {
            'bank', 'customer', 'payer' => true,
            'gocardless' => $cause === 'mandate_expired'
                || ($cause === 'mandate_cancelled' && str_contains(strtolower($description), 'expired')),
            '' => $cause !== '' && (
                str_starts_with($cause, 'mandate_')
                || str_starts_with($cause, 'bank_account_')
                || in_array($cause, ['invalid_bank_details', 'direct_debit_not_enabled', 'customer_approval_denied'], true)
            ),
            default => false,
        };
    }

    /**
     * Keeps GoCardless's own status for the payment (pending_submission,
     * submitted, confirmed, paid_out, failed, charged_back, ...) so staff see
     * exactly where the collection is.
     *
     * @param array<string, mixed> $event
     */
    private function recordProviderStatus(Payment $payment, string $action, array $event): void
    {
        $status = match ($action) {
            'created' => 'pending_submission',
            'customer_approval_granted', 'resubmission_requested' => 'pending_submission',
            'chargeback_cancelled', 'late_failure_cancelled' => 'confirmed',
            'late_failure', 'late_failure_settled' => 'failed',
            'chargeback_settled' => 'charged_back',
            default => $action,
        };

        if ($status === '') {
            return;
        }

        $metadata = is_array($payment->metadata) ? $payment->metadata : [];
        $metadata['gocardless_status'] = $status;
        $metadata['gocardless_status_at'] = (string) ($event['created_at'] ?? now()->toIso8601String());
        if ($action === 'paid_out') {
            $payoutId = trim((string) data_get($event, 'links.payout', ''));
            if ($payoutId !== '') {
                $metadata['gocardless_payout_id'] = $payoutId;
            }
        }

        $payment->forceFill(['metadata' => $metadata])->save();
    }

    private function findPaymentByProviderId(string $providerPaymentId): ?Payment
    {
        // The oldest row is the payment itself; refund ledger rows are written
        // later and carry the refund id instead.
        return Payment::query()
            ->where('payment_provider', 'gocardless')
            ->where('provider_payment_id', $providerPaymentId)
            ->where('amount', '>=', 0)
            ->orderBy('id')
            ->first();
    }

    /**
     * @param array<string, mixed> $event
     */
    private function handleMandateEvent(array $event): void
    {
        if (!MemberBillingProfile::storageReady()) {
            return;
        }

        $mandateId = (string) data_get($event, 'links.mandate', '');
        if ($mandateId === '') {
            return;
        }

        $profile = MemberBillingProfile::query()
            ->where('provider', 'gocardless')
            ->where('provider_mandate_id', $mandateId)
            ->first();

        if (!$profile) {
            return;
        }

        $action = (string) ($event['action'] ?? '');
        $reason = (string) data_get($event, 'details.description', ucfirst(str_replace('_', ' ', $action)));

        if ($action === 'replaced') {
            // The bank moved the mandate to a new one (for example a new
            // scheme identifier). Carry on charging the new mandate.
            $newMandateId = trim((string) data_get($event, 'links.new_mandate', ''));
            if ($newMandateId !== '') {
                $profile->forceFill([
                    'provider_mandate_id' => $newMandateId,
                    'action_required' => false,
                    'action_reason' => null,
                ])->save();

                Membership::query()
                    ->where('gym_id', $profile->gym_id)
                    ->where('user_id', $profile->user_id)
                    ->where('gocardless_mandate_id', $mandateId)
                    ->update(['gocardless_mandate_id' => $newMandateId]);

                $this->syncProfileRecurringState($profile->fresh() ?? $profile);
            }

            return;
        }

        // GoCardless does not promise order. Once a mandate is dead, only
        // "reinstated" (after a cancellation) or "resubmission_requested"
        // (after a failure) bring it back. A late "active" or "submitted"
        // delivered after the cancellation must not make a dead mandate look
        // usable, or billing would try to collect on it.
        $terminal = ['cancelled', 'failed', 'expired', 'blocked', 'consumed'];
        if (in_array((string) $profile->mandate_status, $terminal, true)
            && !in_array($action, array_merge($terminal, ['reinstated', 'resubmission_requested', 'replaced']), true)) {
            Log::info('Ignored a late GoCardless mandate event for a mandate that has ended', [
                'mandate_id' => $mandateId,
                'mandate_status' => $profile->mandate_status,
                'action' => $action,
            ]);

            return;
        }

        if ($action === 'reinstated' || $action === 'active') {
            $profile->forceFill([
                'mandate_status' => 'active',
                'action_required' => $action === 'reinstated' ? false : (bool) $profile->action_required,
                'action_reason' => $action === 'reinstated' ? null : $profile->action_reason,
            ])->save();

            if ($action === 'reinstated') {
                // A reinstated mandate can be charged again. Give it back to
                // the member's live memberships that lost it.
                Membership::query()
                    ->where('gym_id', $profile->gym_id)
                    ->where('user_id', $profile->user_id)
                    ->whereNull('gocardless_mandate_id')
                    ->where('payment_method', 'direct_debit')
                    ->whereIn('status', [Membership::STATUS_ACTIVE, Membership::STATUS_PENDING])
                    ->get()
                    ->each(function (Membership $membership) use ($mandateId): void {
                        $membership->forceFill(['gocardless_mandate_id' => $mandateId])->save();
                        $this->billingState->clearPaymentMethodRequired($membership);
                    });
            }

            return;
        }

        if ($action === 'suspended_by_payer') {
            // The payer paused the mandate from their banking app (PayTo).
            // It still exists, but nothing can be collected until they resume.
            $profile->forceFill([
                'mandate_status' => 'suspended_by_payer',
                'action_required' => true,
                'action_reason' => $reason,
            ])->save();

            return;
        }

        if (!in_array($action, ['cancelled', 'failed', 'expired', 'blocked', 'consumed'], true)) {
            $status = match ($action) {
                'created', 'customer_approval_granted', 'customer_approval_skipped' => 'pending_submission',
                'submitted' => 'submitted',
                'resubmission_requested' => 'pending_submission',
                'transferred' => (string) ($profile->mandate_status ?: 'active'),
                default => '',
            };
            if ($status !== '' && $status !== (string) $profile->mandate_status) {
                $profile->forceFill(['mandate_status' => $status])->save();
            }

            $this->syncProfileRecurringState($profile);

            return;
        }

        $profile->forceFill([
            'mandate_status' => $action,
            'action_required' => true,
            'action_reason' => $reason,
        ])->save();

        // The mandate is gone. A pay-at-gym membership just loses the id. A
        // membership that is meant to renew by itself (a contract, or a member
        // who chose automatic) keeps renewing but now needs a payment method,
        // and the nightly job makes it unpaid on the due date if none arrives.
        Membership::query()
            ->where('gym_id', $profile->gym_id)
            ->where('user_id', $profile->user_id)
            ->where('gocardless_mandate_id', $mandateId)
            ->with('membershipPlan')
            ->get()
            ->each(function (Membership $membership): void {
                $membership->forceFill(['gocardless_mandate_id' => null])->save();

                if ($membership->auto_renew) {
                    $this->billingState->markPaymentMethodRequired($membership);
                }
            });
    }

    /**
     * @param array<string, mixed> $event
     */
    private function handleSubscriptionEvent(array $event): void
    {
        if (!MemberBillingProfile::storageReady()) {
            return;
        }

        $subscriptionId = (string) data_get($event, 'links.subscription', '');
        if ($subscriptionId === '') {
            return;
        }

        $profile = MemberBillingProfile::query()
            ->where('provider', 'gocardless')
            ->where('provider_subscription_id', $subscriptionId)
            ->first();

        if (!$profile) {
            return;
        }

        $action = (string) ($event['action'] ?? '');
        if (in_array($action, ['paused', 'resumed'], true)) {
            $profile->forceFill([
                'subscription_status' => $action === 'paused' ? 'paused' : 'active',
            ])->save();
            $this->syncProfileRecurringState($profile);

            return;
        }

        if (!in_array($action, ['cancelled', 'finished', 'expired'], true)) {
            $this->syncProfileRecurringState($profile);

            return;
        }

        $reason = (string) data_get($event, 'details.description', ucfirst($action));

        // We cancel subscriptions ourselves for a plan change, a pause, a
        // switch to paying at the gym or a cancelled membership, and record
        // that on the profile. Nothing is wrong then, so the member is not
        // flagged: the flag warned them in the portal and turned off Direct
        // Debit Pay & Renew for staff.
        $cancelledByUs = $action === 'cancelled'
            && (string) data_get($profile->metadata, 'cancelled_by_app.subscription_id') === $subscriptionId;

        $profile->forceFill([
            'subscription_status' => $action,
            'next_billing_date' => null,
            'action_required' => $cancelledByUs ? (bool) $profile->action_required : true,
            'action_reason' => $cancelledByUs ? $profile->action_reason : $reason,
        ])->save();

        // The subscription has stopped collecting. The membership keeps its
        // renewal mode: the nightly job charges the mandate directly from the
        // next due date, or ends a contract whose term is up. Flipping
        // auto_renew here used to turn contracts into pay-at-gym memberships.
        Membership::query()
            ->where('gym_id', $profile->gym_id)
            ->where('user_id', $profile->user_id)
            ->where('gocardless_subscription_id', $subscriptionId)
            ->update([
                'gocardless_subscription_id' => null,
            ]);
    }

    /**
     * A refund moves through created, paid and refund_settled. If the money
     * comes back (failed, funds_returned) the refund is undone here: the
     * payment is owed its full value again and the refund row is voided.
     *
     * A refund the payment does not list was made outside the app, from the
     * gym's GoCardless dashboard. It is booked here like one made in the app.
     * Before, only its status was noted, so the payment still showed as
     * collected in full and could be refunded again.
     *
     * @param array<string, mixed> $event
     */
    private function handleRefundEvent(array $event): void
    {
        $refundId = trim((string) data_get($event, 'links.refund', ''));
        if ($refundId === '') {
            return;
        }

        $action = trim((string) ($event['action'] ?? ''));
        $payment = $this->findPaymentForRefund($refundId, trim((string) data_get($event, 'links.payment', '')));
        if (!$payment) {
            return;
        }

        $knownRefundIds = data_get($payment->metadata, 'provider_refund_ids', []);
        $isKnownRefund = is_array($knownRefundIds) && in_array($refundId, array_map('strval', $knownRefundIds), true);
        if (!$isKnownRefund && in_array($action, ['created', 'paid', 'refund_settled'], true)) {
            $this->bookRefundMadeInGoCardless($payment, $refundId, $event);
        }

        // A bounced refund needs its amount. When the payment never noted it,
        // it is read from GoCardless now, before the row is locked, so the
        // lock is not held while GoCardless answers.
        $isBounce = in_array($action, ['failed', 'funds_returned'], true);
        $fetchedAmount = null;
        if ($isBounce) {
            $current = $payment->fresh() ?? $payment;
            $listedIds = data_get($current->metadata, 'provider_refund_ids', []);
            if (is_array($listedIds)
                && in_array($refundId, array_map('strval', $listedIds), true)
                && $this->refundEventAmount($current, $refundId) === null) {
                $fetchedAmount = $this->fetchRefundAmount($payment, $refundId);
            }
        }

        // Written under the payment's row lock and merged into the row as it
        // is now. A refund made in the app saves its refund id on this row;
        // saving back a copy read before that wiped the id, and GoCardless's
        // next event for that refund then looked unknown and booked it again.
        $reversed = DB::transaction(function () use ($payment, $refundId, $action, $isBounce, $fetchedAmount): bool {
            $payment = Payment::query()
                ->withoutGlobalScopes()
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->first();

            if (!$payment instanceof Payment) {
                return false;
            }

            $metadata = is_array($payment->metadata) ? $payment->metadata : [];
            $refundStatuses = is_array($metadata['provider_refund_statuses'] ?? null) ? $metadata['provider_refund_statuses'] : [];
            $previousStatus = (string) ($refundStatuses[$refundId] ?? '');
            $refundStatuses[$refundId] = $action;
            $metadata['provider_refund_statuses'] = $refundStatuses;

            $events = is_array($metadata['refund_events'] ?? null) ? $metadata['refund_events'] : [];
            $refundAmount = null;
            foreach ($events as $index => $entry) {
                if (is_array($entry) && (string) ($entry['provider_refund_id'] ?? '') === $refundId) {
                    $events[$index]['provider_status'] = $action;
                    $refundAmount = isset($entry['amount']) ? (float) $entry['amount'] : null;
                }
            }
            $metadata['refund_events'] = array_values($events);

            // Only a refund this payment has booked can be undone. One that was
            // never booked (its amount could not be read) took nothing off the
            // payment, so taking its amount back would cancel a different refund.
            $knownRefundIds = $metadata['provider_refund_ids'] ?? [];
            $refundWasBooked = $refundAmount !== null
                || (is_array($knownRefundIds) && in_array($refundId, array_map('strval', $knownRefundIds), true));

            $isReversal = $refundWasBooked
                && $isBounce
                && !in_array($previousStatus, ['failed', 'funds_returned'], true);

            if (!$isReversal) {
                $payment->forceFill(['metadata' => $metadata])->save();

                return false;
            }

            $refundAmount = max(0.0, (float) ($refundAmount ?? $fetchedAmount ?? 0));
            $remainingRefunded = max(0.0, round((float) ($payment->refund_amount ?? 0) - $refundAmount, 2));
            $metadata['refund_notes'] = array_values(array_merge(
                is_array($metadata['refund_notes'] ?? null) ? $metadata['refund_notes'] : [],
                [sprintf('%s Refund %s %s: %.2f returned to the gym', now()->format('Y-m-d H:i'), $refundId, $action === 'failed' ? 'failed' : 'bounced', $refundAmount)],
            ));

            $payment->forceFill([
                'status' => $payment->status === 'refunded' ? 'succeeded' : $payment->status,
                'refund_amount' => $remainingRefunded,
                'refunded_at' => $remainingRefunded > 0 ? $payment->refunded_at : null,
                'metadata' => $metadata,
            ])->save();

            // The negative ledger row for this refund no longer happened.
            Payment::query()
                ->withoutGlobalScopes()
                ->where('gym_id', (int) $payment->gym_id)
                ->where('payment_provider', 'gocardless')
                ->where('provider_payment_id', $refundId)
                ->where('amount', '<', 0)
                ->get()
                ->each(function (Payment $row) use ($action): void {
                    $rowMetadata = is_array($row->metadata) ? $row->metadata : [];
                    $rowMetadata['refund_reversed'] = $action;
                    $row->forceFill([
                        'status' => 'failed',
                        'failure_reason' => $action === 'failed' ? 'Refund failed' : 'Refund returned by the bank',
                        'metadata' => $rowMetadata,
                    ])->save();
                });

            return true;
        });

        if ($reversed) {
            Log::warning('GoCardless refund reversed', [
                'payment_id' => $payment->id,
                'refund_id' => $refundId,
                'action' => $action,
            ]);
        }
    }

    /**
     * The amount the payment noted for one of its refunds, or null when it
     * never noted one.
     */
    private function refundEventAmount(Payment $payment, string $refundId): ?float
    {
        $amount = null;
        foreach ((array) data_get($payment->metadata, 'refund_events', []) as $entry) {
            if (is_array($entry) && (string) ($entry['provider_refund_id'] ?? '') === $refundId && isset($entry['amount'])) {
                $amount = (float) $entry['amount'];
            }
        }

        return $amount;
    }

    private function findPaymentForRefund(string $refundId, string $providerPaymentId): ?Payment
    {
        $payment = Payment::query()
            ->where('payment_provider', 'gocardless')
            ->where('amount', '>=', 0)
            ->whereJsonContains('metadata->provider_refund_ids', $refundId)
            ->orderBy('id')
            ->first();

        if ($payment) {
            return $payment;
        }

        if ($providerPaymentId !== '') {
            return $this->findPaymentByProviderId($providerPaymentId);
        }

        // Older events do not link the payment; the refund row does.
        $ledgerRow = Payment::query()
            ->where('payment_provider', 'gocardless')
            ->where('provider_payment_id', $refundId)
            ->where('amount', '<', 0)
            ->first();
        $originalId = (int) data_get($ledgerRow?->metadata, 'refund_for_payment_id', 0);

        return $originalId > 0 ? Payment::query()->find($originalId) : null;
    }

    /**
     * Book the refunds GoCardless told us about before refunds made from its
     * dashboard were booked. Their events only left a status on the payment,
     * so the payment still shows as collected in full. Used by the
     * payments:book-gocardless-refunds command; safe to run again.
     *
     * Every refund tried is returned, booked or not, so the operator sees
     * each one. On a dry run each refund is still read from GoCardless, and
     * refunds on the same payment are taken off what is left in turn, as a
     * real run would book them.
     *
     * reason is null for a refund booked (or, on a dry run, one that would
     * be), otherwise one of: amount_unknown (GoCardless did not give its
     * amount), other_payment (GoCardless says it belongs to another payment),
     * nothing_left (the payment has nothing left to refund) or
     * already_booked (booked a moment ago, by its webhook).
     *
     * @return array<int, array{refund_id: string, amount: float|null, refunded_at: Carbon|null, booked: bool, reason: string|null}>
     */
    public function bookUnbookedRefunds(Payment $payment, bool $dryRun = false): array
    {
        $statuses = data_get($payment->metadata, 'provider_refund_statuses', []);
        if (!is_array($statuses) || $statuses === []) {
            return [];
        }

        $left = $payment->canBeRefunded() ? max(0.0, round((float) $payment->net_amount, 2)) : 0.0;
        $results = [];
        foreach ($statuses as $refundId => $status) {
            $refundId = trim((string) $refundId);
            $knownRefundIds = data_get($payment->metadata, 'provider_refund_ids', []);
            if ($refundId === ''
                || (is_array($knownRefundIds) && in_array($refundId, array_map('strval', $knownRefundIds), true))
                || !in_array((string) $status, ['created', 'paid', 'refund_settled'], true)) {
                continue;
            }

            if (!$dryRun) {
                $results[] = ['refund_id' => $refundId] + $this->bookRefundMadeInGoCardless($payment, $refundId, ['action' => (string) $status]);
                $payment = $payment->fresh() ?? $payment;

                continue;
            }

            $refund = $this->readGoCardlessRefund($payment, $refundId);
            $reason = match (true) {
                $refund['names_other_payment'] => 'other_payment',
                $refund['amount'] <= 0 => 'amount_unknown',
                $left < 0.01 => 'nothing_left',
                default => null,
            };
            $amount = $reason === null ? round(min($refund['amount'], $left), 2) : null;
            if ($amount !== null) {
                $left = round($left - $amount, 2);
            }

            $results[] = [
                'refund_id' => $refundId,
                'amount' => $amount,
                'refunded_at' => $refund['refunded_at'],
                'booked' => $reason === null,
                'reason' => $reason,
            ];
        }

        return $results;
    }

    /**
     * Book a refund made from the gym's GoCardless dashboard. The event does
     * not carry the amount, so the refund is read from GoCardless. When it
     * cannot be read, nothing is booked and the next event for the refund
     * tries again.
     *
     * @param array<string, mixed> $event
     * @return array{amount: float|null, refunded_at: Carbon|null, booked: bool, reason: string|null}
     *         what was booked, or why nothing was (see bookUnbookedRefunds)
     */
    private function bookRefundMadeInGoCardless(Payment $payment, string $refundId, array $event): array
    {
        $refund = $this->readGoCardlessRefund($payment, $refundId, $event);
        $notBooked = fn (string $reason): array => [
            'amount' => null,
            'refunded_at' => $refund['refunded_at'],
            'booked' => false,
            'reason' => $reason,
        ];

        // A refund names the payment it came from. One that names another
        // payment must not be booked against this one.
        if ($refund['names_other_payment']) {
            Log::warning('GoCardless refund names a different payment; not booked', [
                'payment_id' => $payment->id,
                'refund_id' => $refundId,
                'refund_payment_id' => $refund['payment_id'],
            ]);

            return $notBooked('other_payment');
        }

        if ($refund['amount'] <= 0) {
            Log::warning('GoCardless refund made outside the app could not be booked: its amount could not be read', [
                'payment_id' => $payment->id,
                'gym_id' => $payment->gym_id,
                'refund_id' => $refundId,
                'action' => (string) ($event['action'] ?? ''),
            ]);

            return $notBooked('amount_unknown');
        }

        $refunded = app(PaymentService::class)->recordProviderRefund(
            $payment,
            $refund['amount'],
            $refundId,
            'Refunded in GoCardless',
            $refund['refunded_at'],
        );

        if ($refunded === null) {
            $knownRefundIds = data_get(($payment->fresh() ?? $payment)->metadata, 'provider_refund_ids', []);

            return $notBooked(is_array($knownRefundIds) && in_array($refundId, array_map('strval', $knownRefundIds), true)
                ? 'already_booked'
                : 'nothing_left');
        }

        // Only what was left on the payment is booked, which can be less
        // than GoCardless's figure (recordProviderRefund logs the difference).
        $bookedEvent = collect((array) data_get($refunded->metadata, 'refund_events', []))
            ->last(fn (mixed $row): bool => is_array($row) && (string) ($row['provider_refund_id'] ?? '') === $refundId);
        $bookedAmount = is_array($bookedEvent) && isset($bookedEvent['amount']) ? (float) $bookedEvent['amount'] : $refund['amount'];

        Log::info('GoCardless refund made outside the app booked', [
            'payment_id' => $payment->id,
            'refund_id' => $refundId,
            'amount' => $bookedAmount,
        ]);

        return [
            'amount' => $bookedAmount,
            'refunded_at' => $refund['refunded_at'],
            'booked' => true,
            'reason' => null,
        ];
    }

    /**
     * What GoCardless says about one refund: its amount (0 when it could not
     * be read), when it was made, and whether it names a different payment.
     *
     * The refund is dated when GoCardless made it, so reports put it on the
     * day the money went back, even when that is in a period already closed.
     *
     * @param array<string, mixed> $event
     * @return array{amount: float, refunded_at: Carbon|null, payment_id: string, names_other_payment: bool}
     */
    private function readGoCardlessRefund(Payment $payment, string $refundId, array $event = []): array
    {
        $resource = $this->safeGetProviderResource((int) $payment->gym_id, 'refunds', $refundId);
        $amountMinor = (int) $this->readProviderValue($resource, ['amount']);
        $refundedPaymentId = trim((string) $this->readProviderValue($resource, ['links', 'payment']));

        $refundedAt = null;
        $createdAt = trim((string) ($this->readProviderValue($resource, ['created_at']) ?? ($event['created_at'] ?? '')));
        if ($createdAt !== '') {
            try {
                $refundedAt = Carbon::parse($createdAt);
            } catch (\Throwable) {
                $refundedAt = null;
            }
        }

        return [
            'amount' => $amountMinor > 0 ? round($amountMinor / 100, 2) : 0.0,
            'refunded_at' => $refundedAt,
            'payment_id' => $refundedPaymentId,
            'names_other_payment' => $refundedPaymentId !== '' && $refundedPaymentId !== trim((string) $payment->provider_payment_id),
        ];
    }

    private function fetchRefundAmount(Payment $payment, string $refundId): float
    {
        $resource = $this->safeGetProviderResource((int) $payment->gym_id, 'refunds', $refundId);
        $amountMinor = (int) $this->readProviderValue($resource, ['amount']);

        return $amountMinor > 0 ? round($amountMinor / 100, 2) : 0.0;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function handleInstalmentScheduleEvent(array $event): void
    {
        $scheduleId = trim((string) data_get($event, 'links.instalment_schedule', ''));
        if ($scheduleId === '' || !MemberBillingProfile::storageReady()) {
            return;
        }

        $profile = MemberBillingProfile::query()
            ->where('provider', 'gocardless')
            ->whereJsonContainsKey('metadata->instalment_schedules->' . $scheduleId)
            ->first();

        if (!$profile) {
            return;
        }

        $action = trim((string) ($event['action'] ?? ''));
        $status = match ($action) {
            'created' => 'active',
            'creation_failed' => 'creation_failed',
            'completed' => 'completed',
            'cancelled' => 'cancelled',
            'errored' => 'errored',
            'resumed' => 'active',
            default => '',
        };

        if ($status === '') {
            return;
        }

        $metadata = is_array($profile->metadata) ? $profile->metadata : [];
        $metadata['instalment_schedules'][$scheduleId]['status'] = $status;
        $metadata['instalment_schedules'][$scheduleId]['updated_at'] = now()->toIso8601String();
        $description = trim((string) data_get($event, 'details.description', ''));
        if ($description !== '' && in_array($status, ['creation_failed', 'errored', 'cancelled'], true)) {
            $metadata['instalment_schedules'][$scheduleId]['status_reason'] = $description;
        }

        $profile->forceFill(['metadata' => $metadata])->save();
    }

    /**
     * @param array<string, mixed> $event
     */
    private function handleBillingRequestEvent(array $event): void
    {
        $billingRequestId = trim((string) data_get($event, 'links.billing_request', ''));
        if ($billingRequestId === '') {
            return;
        }

        $action = trim((string) ($event['action'] ?? ''));
        $billingService = app(GoCardlessBillingService::class);

        if ($action === 'fulfilled') {
            // The member may have closed the tab before GoCardless sent them
            // back; finish the checkout from the webhook in that case.
            try {
                $billingService->completeFromFulfilledWebhook($billingRequestId);
            } catch (\Throwable $exception) {
                Log::warning('GoCardless billing request could not be completed from webhook', [
                    'billing_request_id' => $billingRequestId,
                    'error' => $exception->getMessage(),
                ]);

                throw $exception;
            }

            return;
        }

        if (in_array($action, ['cancelled', 'failed'], true)) {
            $intent = BillingIntent::query()
                ->where('provider', 'gocardless')
                ->where('provider_billing_request_id', $billingRequestId)
                ->where('status', '!=', 'completed')
                ->first();

            if ($intent) {
                $billingService->markIntentFailed(
                    $intent,
                    (string) data_get($event, 'details.description', 'GoCardless checkout did not complete.'),
                    ['provider_state' => $action],
                );
            }
        }
    }

    /**
     * A creditor changed, most often its verification status. Refresh what
     * the gym's settings page shows.
     *
     * @param array<string, mixed> $event
     */
    private function handleCreditorEvent(array $event): void
    {
        $creditorId = trim((string) data_get($event, 'links.creditor', ''));
        $organisationId = trim((string) data_get($event, 'links.organisation', ''));
        if ($creditorId === '' && $organisationId === '') {
            return;
        }

        $connections = GymPaymentConnection::query()
            ->where('provider', 'gocardless')
            ->where('status', 'connected')
            ->where(function ($query) use ($creditorId, $organisationId): void {
                if ($creditorId !== '') {
                    $query->orWhere('provider_creditor_id', $creditorId);
                }
                if ($organisationId !== '') {
                    $query->orWhere('provider_organisation_id', $organisationId);
                }
            })
            ->get();

        $partnerService = app(GoCardlessPartnerService::class);
        foreach ($connections as $connection) {
            try {
                $partnerService->refreshConnectionVerificationStatus($connection);
            } catch (\Throwable $exception) {
                Log::warning('GoCardless creditor refresh from webhook failed', [
                    'gym_id' => $connection->gym_id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * The gym disconnected this app from its GoCardless account.
     *
     * @param array<string, mixed> $event
     */
    private function handleOrganisationEvent(array $event): void
    {
        $action = trim((string) ($event['action'] ?? ''));
        if (!in_array($action, ['disconnected', 'access_revoked', 'app_disconnected'], true)) {
            return;
        }

        $organisationId = trim((string) data_get($event, 'links.organisation', ''));
        if ($organisationId === '') {
            return;
        }

        $partnerService = app(GoCardlessPartnerService::class);
        GymPaymentConnection::query()
            ->where('provider', 'gocardless')
            ->where('provider_organisation_id', $organisationId)
            ->where('status', 'connected')
            ->get()
            ->each(fn (GymPaymentConnection $connection) => $partnerService->markConnectionRevoked($connection, 'webhook_' . $action));
    }

    /**
     * @param array<string, mixed> $event
     */
    private function handleOutboundPaymentEvent(array $event): void
    {
        $outboundPaymentId = trim((string) data_get($event, 'links.outbound_payment', ''));
        if ($outboundPaymentId === '' || !MemberBillingProfile::storageReady()) {
            return;
        }

        $profile = MemberBillingProfile::query()
            ->where('provider', 'gocardless')
            ->whereJsonContainsKey('metadata->outbound_payments->' . $outboundPaymentId)
            ->first();

        if (!$profile) {
            return;
        }

        $action = trim((string) ($event['action'] ?? ''));
        if ($action === '') {
            return;
        }

        $metadata = is_array($profile->metadata) ? $profile->metadata : [];
        $metadata['outbound_payments'][$outboundPaymentId]['status'] = $action;
        $metadata['outbound_payments'][$outboundPaymentId]['updated_at'] = now()->toIso8601String();
        $description = trim((string) data_get($event, 'details.description', ''));
        if ($description !== '') {
            $metadata['outbound_payments'][$outboundPaymentId]['status_reason'] = $description;
        }

        $profile->forceFill(['metadata' => $metadata])->save();
    }

    private function updateBillingProfileForPayment(Payment $payment, Carbon $processedAt): void
    {
        $profile = $this->resolveBillingProfileForPayment($payment);
        if (!$profile) {
            return;
        }

        $profile->forceFill([
            'last_successful_payment_at' => $processedAt,
            'action_required' => false,
            'action_reason' => null,
        ])->save();

        $this->syncProfileRecurringState($profile);
    }

    private function updateBillingProfileForFailure(Payment $payment, string $reason): void
    {
        $profile = $this->resolveBillingProfileForPayment($payment);
        if (!$profile) {
            return;
        }

        $profile->forceFill([
            'last_failed_payment_at' => now(),
            'action_required' => true,
            'action_reason' => $reason,
        ])->save();
    }

    private function resolveBillingProfileForPayment(Payment $payment): ?MemberBillingProfile
    {
        if (!MemberBillingProfile::storageReady()) {
            return null;
        }

        $query = MemberBillingProfile::query()
            ->where('gym_id', $payment->gym_id)
            ->where('user_id', $payment->user_id)
            ->where('provider', 'gocardless');

        if ($payment->provider_mandate_id) {
            $profile = (clone $query)
                ->where('provider_mandate_id', $payment->provider_mandate_id)
                ->first();

            if ($profile) {
                return $profile;
            }
        }

        return $query->first();
    }

    private function resolveBillingProfileForProviderLinks(string $mandateId, string $subscriptionId): ?MemberBillingProfile
    {
        if (!MemberBillingProfile::storageReady()) {
            return null;
        }

        if ($subscriptionId !== '') {
            $profile = MemberBillingProfile::query()
                ->where('provider', 'gocardless')
                ->where('provider_subscription_id', $subscriptionId)
                ->first();

            if ($profile) {
                return $profile;
            }
        }

        if ($mandateId !== '') {
            return MemberBillingProfile::query()
                ->where('provider', 'gocardless')
                ->where('provider_mandate_id', $mandateId)
                ->first();
        }

        return null;
    }

    private function createPaymentFromWebhook(
        string $paymentId,
        ?MemberBillingProfile $profile,
        string $mandateId,
        string $subscriptionId,
        string $instalmentScheduleId = '',
    ): ?Payment {
        if (!$profile) {
            return null;
        }

        $membership = Membership::query()
            ->where('gym_id', $profile->gym_id)
            ->where('user_id', $profile->user_id)
            ->latest('start_date')
            ->first();

        $snapshot = $this->fetchProviderPaymentSnapshot($profile->gym_id, $paymentId);
        $currency = (string) ($snapshot['currency'] ?? ($membership?->membershipPlan?->currency ?: 'GBP'));
        $scheduledDate = $snapshot['charge_date'] ?? null;

        // An instalment plan is its own debt, collected on the same mandate.
        // It is not the membership fee. Booked on the membership, each
        // instalment counted as a renewal: the due date moved past all of
        // them and the fee was not charged, a renewal already on its way was
        // withdrawn, and a failed instalment stopped a paid-up member at the
        // door. So the row carries no membership and no period.
        if ($instalmentScheduleId === '') {
            $instalmentScheduleId = (string) ($snapshot['provider_instalment_schedule_id'] ?? '');
        }
        $isInstalment = $instalmentScheduleId !== '';
        if ($isInstalment) {
            $membership = null;
        }

        $amount = $snapshot['amount'] ?? (float) ($membership?->membershipPlan?->price ?? 0);

        // The period this collection pays for, so a failure can put the
        // membership back to the unpaid period and a success can move it on.
        $periodStart = null;
        $periodEnd = null;
        $plan = $membership?->membershipPlan;
        if ($plan) {
            $anchor = $scheduledDate ? Carbon::parse($scheduledDate) : Carbon::now();
            [$periodStart, $periodEnd] = $plan->billingPeriodWindow($anchor);
        }
        $providerMandateId = (string) ($snapshot['provider_mandate_id'] ?? '');
        $providerSubscriptionId = (string) ($snapshot['provider_subscription_id'] ?? '');

        return Payment::query()->create([
            'gym_id' => $profile->gym_id,
            'membership_id' => $membership?->id,
            'user_id' => $profile->user_id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'provider_payment_id' => $paymentId,
            'provider_customer_id' => $profile->provider_customer_id,
            'provider_mandate_id' => $mandateId !== ''
                ? $mandateId
                : ($providerMandateId !== '' ? $providerMandateId : $profile->provider_mandate_id),
            'amount' => $amount,
            'currency' => $currency,
            'status' => 'pending',
            'scheduled_date' => $scheduledDate,
            'is_recurring' => !$isInstalment,
            'billing_period_start' => $periodStart,
            'billing_period_end' => $periodEnd,
            'metadata' => array_filter([
                'source' => 'gocardless_webhook',
                'provider_instalment_schedule_id' => $instalmentScheduleId,
                'provider_subscription_id' => $subscriptionId !== ''
                    ? $subscriptionId
                    : ($providerSubscriptionId !== '' ? $providerSubscriptionId : ($isInstalment ? null : $profile->provider_subscription_id)),
            ], static fn ($value): bool => $value !== null && $value !== ''),
        ]);
    }

    /**
     * @return array{amount?: float, currency?: string, charge_date?: string, provider_mandate_id?: string, provider_subscription_id?: string}
     */
    private function fetchProviderPaymentSnapshot(int $gymId, string $paymentId): array
    {
        $resource = $this->safeGetProviderResource($gymId, 'payments', $paymentId);
        if (!$resource) {
            return [];
        }

        $amountMinor = (int) $this->readProviderValue($resource, ['amount']);
        $currency = strtoupper(trim((string) $this->readProviderValue($resource, ['currency'])));
        $chargeDate = $this->normalizeDateString($this->readProviderValue($resource, ['charge_date']));
        $mandateId = trim((string) $this->readProviderValue($resource, ['links', 'mandate']));
        $subscriptionId = trim((string) $this->readProviderValue($resource, ['links', 'subscription']));
        $instalmentScheduleId = trim((string) $this->readProviderValue($resource, ['links', 'instalment_schedule']));

        $snapshot = [];
        if ($instalmentScheduleId !== '') {
            $snapshot['provider_instalment_schedule_id'] = $instalmentScheduleId;
        }

        if ($amountMinor > 0) {
            $snapshot['amount'] = round($amountMinor / 100, 2);
        }

        if ($currency !== '') {
            $snapshot['currency'] = $currency;
        }

        if ($chargeDate !== null) {
            $snapshot['charge_date'] = $chargeDate;
        }

        if ($mandateId !== '') {
            $snapshot['provider_mandate_id'] = $mandateId;
        }

        if ($subscriptionId !== '') {
            $snapshot['provider_subscription_id'] = $subscriptionId;
        }

        return $snapshot;
    }

    private function safeGetProviderResource(int $gymId, string $resource, string $resourceId): object|array|null
    {
        if (!$this->clientFactory || $resourceId === '') {
            return null;
        }

        $connection = GymPaymentConnection::findForGym($gymId, 'gocardless', 'connected', latest: true);
        if (!$connection) {
            return null;
        }

        try {
            $client = $this->clientFactory->makeForConnection($connection);
            if (!method_exists($client, $resource)) {
                return null;
            }

            $resourceClient = $client->{$resource}();
            if (!is_object($resourceClient) || !method_exists($resourceClient, 'get')) {
                return null;
            }

            return $resourceClient->get($resourceId);
        } catch (\Throwable $exception) {
            Log::warning('GoCardless webhook resource fetch failed', [
                'gym_id' => $gymId,
                'resource' => $resource,
                'resource_id' => $resourceId,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function syncProfileRecurringState(MemberBillingProfile $profile): void
    {
        if ($this->profileSyncService) {
            $this->profileSyncService->syncProfile($profile);

            return;
        }

        if ($this->clientFactory) {
            (new GoCardlessProfileSyncService($this->clientFactory))->syncProfile($profile);
        }
    }

    /**
     * @param object|array<string, mixed>|null $resource
     */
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

    private function normalizeDateString(mixed $value): ?string
    {
        $normalized = trim((string) $value);
        if ($normalized === '') {
            return null;
        }

        try {
            return Carbon::parse($normalized)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param object|array<string, mixed> $event
     * @return array<string, mixed>
     */
    private function normalizeEvent(object|array $event): array
    {
        if (is_array($event)) {
            return $event;
        }

        $normalized = $this->normalizeValue($event);

        return is_array($normalized) ? $normalized : [];
    }

    /**
     * @param array<string, mixed> $event
     */
    private function eventAlreadyHandled(array $event): bool
    {
        return Cache::has($this->eventCacheKey($event));
    }

    /**
     * @param array<string, mixed> $event
     */
    private function markEventHandled(array $event): void
    {
        // GoCardless retries a failed delivery for up to a week.
        Cache::put($this->eventCacheKey($event), true, now()->addDays(14));
    }

    /**
     * @param array<string, mixed> $event
     */
    private function eventCacheKey(array $event): string
    {
        $eventId = trim((string) ($event['id'] ?? ''));

        return $eventId !== ''
            ? 'gocardless:webhook:event:' . $eventId
            : 'gocardless:webhook:hash:' . hash('sha256', json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: serialize($event));
    }

    private function normalizeValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->normalizeValue($item), $value);
        }

        if (!is_object($value)) {
            return $value;
        }

        if (method_exists($value, '__get') && str_starts_with($value::class, 'GoCardlessPro\\Resources\\')) {
            $resourceKeys = [
                'id',
                'resource_type',
                'action',
                'links',
                'details',
                'metadata',
                'resource_metadata',
                'created_at',
                'customer_notifications',
            ];

            $normalized = [];
            foreach ($resourceKeys as $key) {
                if (!isset($value->{$key})) {
                    continue;
                }

                $normalized[$key] = $this->normalizeValue($value->{$key});
            }

            return $normalized;
        }

        $properties = get_object_vars($value);
        if ($properties !== []) {
            $normalized = [];
            foreach ($properties as $key => $item) {
                $normalized[$key] = $this->normalizeValue($item);
            }

            return $normalized;
        }

        return [];
    }
}
