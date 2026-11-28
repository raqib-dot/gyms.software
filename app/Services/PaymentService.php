<?php

namespace App\Services;

use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Models\Gym;
use App\Events\PaymentSucceeded;
use App\Events\PaymentFailed;
use App\Exceptions\PaymentException;
use App\Services\Pos\PosSaleService;
use App\Support\Billing\GymReceiptSettings;
use App\Support\Billing\MembershipPlanCurrencySync;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Collection;
use Carbon\Carbon;

class PaymentService
{
    protected ?GoCardlessService $goCardlessService;
    protected ?TideService $tideService;

    /**
     * What the last refund made through this service did to a membership its
     * till sale paid for, or null when it had none. See
     * tillMembershipOutcomeOfLastRefund().
     *
     * @var array{outcome: string, message: string, membership_id: int|null}|null
     */
    private ?array $lastTillMembershipOutcome = null;

    /**
     * The reason given for the refund being asked of the provider right now.
     * processProviderRefund() has no reason parameter (tests stand in their
     * own version of it), and Stripe takes the till's reason with the refund.
     */
    private ?string $refundReasonForProvider = null;

    public function __construct(
        ?GoCardlessService $goCardlessService = null,
        ?TideService $tideService = null
    ) {
        $this->goCardlessService = $goCardlessService;
        $this->tideService = $tideService;
    }

    /**
     * Create a transaction with items
     */
    public function createTransaction(
        int $gymId,
        int $customerId,
        string $type,
        array $items,
        array $options = []
    ): Transaction {
        return DB::transaction(function () use ($gymId, $customerId, $type, $items, $options) {
            // Calculate totals
            $subtotal = 0;
            $taxTotal = 0;
            $discountTotal = 0;

            foreach ($items as &$item) {
                $lineSubtotal = $item['unit_price'] * $item['quantity'];
                $taxAmount = isset($item['tax_rate']) 
                    ? $lineSubtotal * ($item['tax_rate'] / 100) 
                    : 0;
                $discountAmount = $item['discount_amount'] ?? 0;

                $item['tax_amount'] = $taxAmount;
                $item['line_total'] = $lineSubtotal + $taxAmount - $discountAmount;

                $subtotal += $lineSubtotal;
                $taxTotal += $taxAmount;
                $discountTotal += $discountAmount;
            }

            $total = $subtotal + $taxTotal - $discountTotal;

            $transaction = Transaction::create([
                'uuid' => \Illuminate\Support\Str::uuid(),
                'gym_id' => $gymId,
                'customer_id' => $customerId,
                'processed_by' => $options['staff_id'] ?? null,
                'transaction_type' => $type,
                'status' => 'pending',
                'subtotal' => $subtotal,
                'tax_amount' => $taxTotal,
                'discount_amount' => $discountTotal,
                'total_amount' => $total,
                'payment_status' => 'pending',
                'notes' => $options['notes'] ?? null,
                'reference_type' => $options['reference_type'] ?? null,
                'reference_id' => $options['reference_id'] ?? null,
            ]);

            // Create transaction items
            foreach ($items as $item) {
                TransactionItem::create([
                    'uuid' => \Illuminate\Support\Str::uuid(),
                    'transaction_id' => $transaction->id,
                    'product_id' => $item['product_id'] ?? null,
                    'membership_plan_id' => $item['membership_plan_id'] ?? null,
                    'class_booking_id' => $item['class_booking_id'] ?? null,
                    'name' => $item['name'],
                    'sku' => $item['sku'] ?? null,
                    'description' => $item['description'] ?? null,
                    'item_type' => $item['item_type'] ?? 'product',
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'tax_rate' => $item['tax_rate'] ?? 0,
                    'tax_amount' => $item['tax_amount'],
                    'discount_amount' => $item['discount_amount'] ?? 0,
                    'line_total' => $item['line_total'],
                ]);
            }

            Log::info('Transaction created', [
                'transaction_id' => $transaction->id,
                'gym_id' => $gymId,
                'total' => $total,
            ]);

            return $transaction;
        });
    }

    /**
     * Process a payment for a transaction
     */
    public function processPayment(
        int $gymId,
        int $userId,
        float $amount,
        string $paymentMethod,
        array $metadata = []
    ): Payment {
        $user = $userId > 0 ? User::find($userId) : null;
        if ($userId > 0 && !$user) {
            throw new \RuntimeException('User not found for payment');
        }

        return DB::transaction(function () use ($gymId, $user, $amount, $paymentMethod, $metadata) {
            $payment = Payment::create([
                'gym_id' => $gymId,
                'transaction_id' => $metadata['transaction_id'] ?? null,
                'membership_id' => $metadata['membership_id'] ?? null,
                'user_id' => $user?->id,
                'payment_method' => $paymentMethod,
                'payment_provider' => $this->getProvider($paymentMethod),
                'amount' => $amount,
                // Left unset, a payment is filed as GBP (the model's default
                // when this is null). A saved card or mandate was then charged
                // in pounds at a euro gym, and the receipt said so.
                'currency' => $this->currencyForNewPayment($gymId, $metadata),
                'status' => 'pending',
                'metadata' => $metadata,
            ]);

            // Process based on payment method.
            // IMPORTANT: event/broadcast delivery is best-effort and must not change the
            // payment outcome (e.g. a websocket/pusher outage should not flip a successful
            // cash payment into a failed payment).
            try {
                $result = match ($paymentMethod) {
                    'direct_debit' => $this->processDirectDebit($payment, $user),
                    'card' => $this->processCard($payment, $user),
                    'cash' => $this->processCash($payment),
                    'bank_transfer' => $this->processBankTransfer($payment, $user),
                    default => throw PaymentException::unsupportedMethod($paymentMethod),
                };
            } catch (\Exception $e) {
                $payment->markAsFailed($e->getMessage());

                try {
                    event(new PaymentFailed($payment));
                } catch (\Exception $eventException) {
                    Log::warning('PaymentFailed event dispatch failed', [
                        'payment_id' => $payment->id,
                        'error' => $eventException->getMessage(),
                    ]);
                }

                throw $e;
            }

            if ($result['success'] && ($result['pending'] ?? false)) {
                $payment->markAsSubmitted($result['provider_id'] ?? null);
            } elseif ($result['success']) {
                $payment->markAsSuccessful($result['provider_id'] ?? null);

                try {
                    event(new PaymentSucceeded($payment));
                } catch (\Exception $eventException) {
                    Log::warning('PaymentSucceeded event dispatch failed', [
                        'payment_id' => $payment->id,
                        'error' => $eventException->getMessage(),
                    ]);
                }
            } else {
                $payment->markAsFailed($result['error'], $result['code'] ?? null);

                try {
                    event(new PaymentFailed($payment));
                } catch (\Exception $eventException) {
                    Log::warning('PaymentFailed event dispatch failed', [
                        'payment_id' => $payment->id,
                        'error' => $eventException->getMessage(),
                    ]);
                }
            }

            return $payment->fresh();
        });
    }

    /**
     * The currency a payment made here is taken in: the sale's for a till
     * sale, otherwise the membership plan's, as renewals and the website
     * checkout charge in, then the membership's own, then the gym's. Null
     * when none of them has a usable code.
     */
    protected function currencyForNewPayment(int $gymId, array $metadata): ?string
    {
        $transactionId = (int) ($metadata['transaction_id'] ?? 0);
        if ($transactionId > 0) {
            $currency = MembershipPlanCurrencySync::normalise(Transaction::query()
                ->withoutGlobalScopes()
                ->where('gym_id', $gymId)
                ->whereKey($transactionId)
                ->value('currency'));
            if ($currency !== null) {
                return $currency;
            }
        }

        $membershipId = (int) ($metadata['membership_id'] ?? 0);
        if ($membershipId > 0) {
            $membership = Membership::query()
                ->withoutGlobalScopes()
                ->where('gym_id', $gymId)
                ->whereKey($membershipId)
                ->first(['id', 'membership_plan_id', 'currency']);

            if ($membership !== null) {
                $planCurrency = (int) $membership->membership_plan_id > 0
                    ? MembershipPlan::query()
                        ->withoutGlobalScopes()
                        ->whereKey((int) $membership->membership_plan_id)
                        ->value('currency')
                    : null;

                $currency = MembershipPlanCurrencySync::normalise($planCurrency)
                    ?? MembershipPlanCurrencySync::normalise($membership->currency);
                if ($currency !== null) {
                    return $currency;
                }
            }
        }

        return MembershipPlanCurrencySync::normalise(Gym::query()
            ->withoutGlobalScopes()
            ->whereKey($gymId)
            ->value('currency'));
    }

    /**
     * Process a refund
     *
     * $performedBy is the member of staff giving the refund, when the caller
     * knows. It goes on a membership the refund takes back, so the note and
     * cancelled_by say who did it.
     */
    public function processRefund(int $transactionId, float $amount, string $reason, ?User $performedBy = null): Payment
    {
        $this->lastTillMembershipOutcome = null;

        // The limit check works in pence; the provider and our records get
        // the same pence, not a fraction of one the check rounded away.
        $amount = round($amount, 2);
        if ($amount < 0.01) {
            throw PaymentException::refundFailed('Enter a refund of at least 0.01.');
        }

        $transaction = Transaction::findOrFail($transactionId);
        $originalPayment = $transaction->payments()->successful()->first();

        if (!$originalPayment) {
            throw PaymentException::noPaymentToRefund();
        }

        $refunded = DB::transaction(function () use ($originalPayment, $amount, $reason) {
            // Locked and re-read for the same reason as refundPaymentRecord():
            // two refunds at once must not both see the whole amount left.
            $originalPayment = Payment::query()
                ->withoutGlobalScopes()
                ->whereKey($originalPayment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (!$originalPayment->canBeRefunded()) {
                throw PaymentException::cannotRefund();
            }

            if ($originalPayment->refundExceedsNetAmount($amount)) {
                throw PaymentException::refundExceedsPayment();
            }

            // Process refund with provider
            $this->refundReasonForProvider = $reason;
            try {
                $result = $this->processProviderRefund($originalPayment, $amount);
            } finally {
                $this->refundReasonForProvider = null;
            }

            if ($result['success']) {
                $originalPayment->processRefund($amount, $reason);

                // Keep the provider's refund id, as refundPaymentRecord()
                // does. The provider's own event for this refund then finds
                // it and does not book the same refund a second time.
                if (!empty($result['refund_id'])) {
                    $originalPayment = $originalPayment->fresh() ?? $originalPayment;
                    $metadata = is_array($originalPayment->metadata) ? $originalPayment->metadata : [];
                    $refundIds = is_array($metadata['provider_refund_ids'] ?? null) ? $metadata['provider_refund_ids'] : [];
                    $refundIds[] = (string) $result['refund_id'];
                    $metadata['provider_refund_ids'] = array_values(array_unique(array_filter($refundIds)));
                    $originalPayment->forceFill(['metadata' => $metadata])->save();
                }

                Log::info('Refund processed', [
                    'payment_id' => $originalPayment->id,
                    'amount' => $amount,
                    'reason' => $reason,
                ]);
            } else {
                throw PaymentException::refundFailed($result['error']);
            }

            return $originalPayment->fresh();
        });

        $this->undoTillMembershipAfterRefund($refunded, $performedBy);

        return $refunded;
    }

    public function refundPaymentRecord(Payment $payment, float $amount, string $reason, ?User $performedBy = null): Payment
    {
        $this->lastTillMembershipOutcome = null;

        // The limit check works in pence. Callers other than the ledger (the
        // till, the GoCardless members screen) pass their own figures, and
        // 15.564 against 15.56 left passed the check while the provider was
        // asked for the unrounded amount. Everyone now gets the same pence.
        $amount = round($amount, 2);
        if ($amount < 0.01) {
            throw PaymentException::refundFailed('Enter a refund of at least 0.01.');
        }

        $refunded = DB::transaction(function () use ($payment, $amount, $reason, $performedBy) {
            // Read the payment again under a row lock before asking how much is
            // left to give back. Two tills refunding the same payment at once
            // each held a copy read before either refund landed, so both saw
            // the full amount left and both paid it out. The second one now
            // waits here and sees what the first took.
            $payment = Payment::query()
                ->withoutGlobalScopes()
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (!$payment->canBeRefunded()) {
                throw PaymentException::cannotRefund();
            }

            if ($payment->refundExceedsNetAmount($amount)) {
                throw PaymentException::refundExceedsPayment();
            }

            $this->refundReasonForProvider = $reason;
            try {
                $result = $this->processProviderRefund($payment, $amount);
            } finally {
                $this->refundReasonForProvider = null;
            }

            if (!($result['success'] ?? false)) {
                throw PaymentException::refundFailed((string) ($result['error'] ?? 'Refund failed.'));
            }

            $payment = $this->bookRefund(
                payment: $payment,
                amount: $amount,
                reason: $reason,
                providerRefundId: !empty($result['refund_id']) ? (string) $result['refund_id'] : null,
                performedBy: $performedBy,
                refundedAt: now(),
            );

            Log::info('Payment record refunded', [
                'payment_id' => $payment->id,
                'amount' => $amount,
                'reason' => $reason,
                'provider_refund_id' => $result['refund_id'] ?? null,
                'performed_by' => $performedBy?->id,
            ]);

            return $payment;
        });

        $this->undoTillMembershipAfterRefund($refunded, $performedBy);

        return $refunded;
    }

    /**
     * Book a refund the provider made without us: a gym refunding a Direct
     * Debit from its GoCardless dashboard, or a card payment from its Stripe
     * dashboard. The money has already gone back, so the provider is not
     * asked for anything. The payment shows the refund and a negative ledger
     * row is written, as for a refund made here.
     *
     * Safe to call for every refund event: a refund id the payment already
     * lists is skipped, and nothing more than what is left on the payment is
     * booked. Returns the refunded payment, or null when nothing was booked.
     *
     * A till sale that paid for a membership has it taken back once the sale
     * is refunded in full, the same as a refund made at the till. Without
     * that, a card sale refunded in Stripe left the member with the time.
     * Booking an old refund after the fact passes $undoTillMembership false:
     * staff may have dealt with the membership since, so it is left to them.
     */
    public function recordProviderRefund(
        Payment $payment,
        float $amount,
        string $providerRefundId,
        string $reason,
        ?Carbon $refundedAt = null,
        bool $undoTillMembership = true,
    ): ?Payment {
        $this->lastTillMembershipOutcome = null;

        $providerRefundId = trim($providerRefundId);
        $amount = round($amount, 2);
        if ($providerRefundId === '' || $amount < 0.01) {
            return null;
        }

        $refunded = $this->bookProviderRefund($payment, $amount, $providerRefundId, $reason, $refundedAt);

        if ($refunded instanceof Payment && $undoTillMembership) {
            $this->undoTillMembershipAfterRefund($refunded, null);
        }

        return $refunded;
    }

    private function bookProviderRefund(
        Payment $payment,
        float $amount,
        string $providerRefundId,
        string $reason,
        ?Carbon $refundedAt,
    ): ?Payment {
        return DB::transaction(function () use ($payment, $amount, $providerRefundId, $reason, $refundedAt): ?Payment {
            // Under the same row lock as a refund made here. A refund started
            // in the app holds this lock until it has saved its refund id, so
            // the provider's event for it waits and then finds the id.
            $payment = Payment::query()
                ->withoutGlobalScopes()
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->first();

            if (!$payment instanceof Payment) {
                return null;
            }

            $knownIds = data_get($payment->metadata, 'provider_refund_ids', []);
            if (is_array($knownIds) && in_array($providerRefundId, array_map('strval', $knownIds), true)) {
                return null;
            }

            // The provider's refund can be more than the payment has left
            // when the app and the provider disagree, for example after a
            // refund was booked twice. Only what is left is booked, and the
            // difference is logged so someone can look at it.
            $left = $payment->canBeRefunded() ? max(0.0, round((float) $payment->net_amount, 2)) : 0.0;
            if ($amount - $left >= 0.01) {
                Log::warning('Provider refund is more than the payment has left; only what is left was booked', [
                    'payment_id' => $payment->id,
                    'gym_id' => $payment->gym_id,
                    'provider' => $payment->payment_provider,
                    'provider_refund_id' => $providerRefundId,
                    'provider_amount' => $amount,
                    'left_on_payment' => $left,
                    'status' => $payment->status,
                ]);
            }

            $amount = min($amount, $left);
            if ($amount < 0.01) {
                return null;
            }

            return $this->bookRefund(
                payment: $payment,
                amount: $amount,
                reason: $reason,
                providerRefundId: $providerRefundId,
                performedBy: null,
                refundedAt: $refundedAt ?? now(),
            );
        });
    }

    /**
     * Write a refund onto the payment and add its negative ledger row. The
     * caller holds the payment's row lock and has already checked the amount.
     */
    private function bookRefund(
        Payment $payment,
        float $amount,
        string $reason,
        ?string $providerRefundId,
        ?User $performedBy,
        Carbon $refundedAt,
    ): Payment {
        // Dated like its ledger row: a refund booked from a provider event
        // happened when the provider made it, not when we heard about it.
        $payment->processRefund($amount, $reason, $refundedAt);

        $payment = $payment->fresh() ?? $payment;
        $metadata = is_array($payment->metadata) ? $payment->metadata : [];
        $refundIds = $metadata['provider_refund_ids'] ?? [];
        if (!is_array($refundIds)) {
            $refundIds = [];
        }

        if ($providerRefundId !== null && $providerRefundId !== '') {
            $refundIds[] = $providerRefundId;
        }

        $refundHistory = $metadata['refund_events'] ?? [];
        if (!is_array($refundHistory)) {
            $refundHistory = [];
        }

        $refundEvent = array_filter([
            'at' => $refundedAt->toIso8601String(),
            'amount' => round($amount, 2),
            'reason' => $reason,
            'provider' => $payment->payment_provider,
            'provider_refund_id' => $providerRefundId !== '' ? $providerRefundId : null,
            'performed_by_user_id' => $performedBy?->id,
            'performed_by_name' => $performedBy?->name,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
        $refundHistory[] = $refundEvent;

        $refundNotes = $metadata['refund_notes'] ?? [];
        if (!is_array($refundNotes)) {
            $refundNotes = [];
        }

        $refundNotes[] = sprintf(
            '%s Refunded %s%s%s',
            $refundedAt->format('Y-m-d H:i'),
            $payment->formatMoney(round($amount, 2)),
            $reason !== '' ? ' | Reason: ' . $reason : '',
            ($providerRefundId !== null && $providerRefundId !== '') ? ' | Provider refund: ' . $providerRefundId : ''
        );

        $payment->update([
            'metadata' => array_merge($metadata, [
                'provider_refund_ids' => array_values(array_unique(array_filter($refundIds))),
                'refund_events' => array_values($refundHistory),
                'refund_notes' => array_values($refundNotes),
            ]),
        ]);

        $payment = $payment->fresh() ?? $payment;
        $this->createRefundLedgerEntry(
            payment: $payment,
            amount: $amount,
            reason: $reason,
            providerRefundId: $providerRefundId,
            performedBy: $performedBy,
            refundedAt: $refundedAt,
        );

        return $payment;
    }

    /**
     * Take back a membership a till sale paid for, once that sale has been
     * refunded in full.
     *
     * A till sale that renewed or started a membership writes down what it
     * did on its payments. The till's own refund button already undid it, but
     * a refund made from the payment's page left the member with the extra
     * time and the money. Every refund through this service now does the
     * same check. PosSaleService only undoes the change when the whole sale
     * has been given back and the membership has not moved since, and it is
     * safe to run twice.
     *
     * Runs once this service's own database transaction for the refund has
     * finished. A caller that opened its own transaction around the refund
     * (TransactionService::refundTransaction does) is still inside it, so
     * this change is saved or rolled back with the rest of that caller's
     * work. It never throws: the money has already gone back, and an error
     * here must not look like a failed refund.
     */
    private function undoTillMembershipAfterRefund(?Payment $payment, ?User $performedBy): void
    {
        if (! $payment instanceof Payment || ! $payment->transaction_id) {
            return;
        }

        try {
            $metadata = is_array($payment->metadata) ? $payment->metadata : [];
            if (! is_array($metadata[PosSaleService::MEMBERSHIP_CHANGE_KEY] ?? null)) {
                return;
            }

            $sale = Transaction::query()->withoutGlobalScopes()->whereKey((int) $payment->transaction_id)->first();
            $gym = $sale instanceof Transaction
                ? Gym::query()->withoutGlobalScopes()->whereKey((int) $sale->gym_id)->first()
                : null;

            if (! $sale instanceof Transaction || ! $gym instanceof Gym) {
                return;
            }

            $outcome = app(PosSaleService::class)->membershipAfterRefund($gym, $sale, $performedBy);
            $this->lastTillMembershipOutcome = $outcome;

            if ($outcome !== null) {
                Log::info('A refund checked the membership its till sale paid for.', [
                    'payment_id' => (int) $payment->id,
                    'transaction_id' => (int) $sale->id,
                    'outcome' => $outcome['outcome'],
                    'message' => $outcome['message'],
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('A refund could not check the membership its till sale paid for.', [
                'payment_id' => (int) $payment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * What the last refund made through this service did to a membership its
     * till sale paid for: 'reversed' (the time it added was taken off),
     * 'cancelled' (the membership it started was cancelled) or 'kept' (left
     * alone, with what to check), each with a message for the person who
     * gave the refund. Null when the payment paid for no membership at the
     * till.
     *
     * The payment page shows this, so an owner who refunds a till sale in
     * full is told the membership went with it.
     *
     * @return array{outcome: string, message: string, membership_id: int|null}|null
     */
    public function tillMembershipOutcomeOfLastRefund(): ?array
    {
        return $this->lastTillMembershipOutcome;
    }

    /**
     * Process pending payments for collection
     */
    public function processScheduledPayments(int $gymId): array
    {
        $duePayments = Payment::forGym($gymId)
            ->dueForCollection()
            ->get();

        $results = [
            'processed' => 0,
            'succeeded' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        foreach ($duePayments as $payment) {
            $results['processed']++;

            try {
                $this->collectPayment($payment);
                $results['succeeded']++;
            } catch (\Exception $e) {
                $results['failed']++;
                $results['errors'][] = [
                    'payment_id' => $payment->id,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return $results;
    }

    /**
     * Retry failed payments
     */
    public function retryFailedPayments(int $gymId): array
    {
        $retryablePayments = Payment::forGym($gymId)
            ->retryable($gymId)
            ->get();

        $results = [
            'retried' => 0,
            'succeeded' => 0,
            'failed' => 0,
        ];

        foreach ($retryablePayments as $payment) {
            $results['retried']++;

            try {
                $this->collectPayment($payment);
                $results['succeeded']++;
            } catch (\Exception $e) {
                $results['failed']++;
                
                Log::warning('Payment retry failed', [
                    'payment_id' => $payment->id,
                    'retry_count' => $payment->retry_count,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $results;
    }

    /**
     * Get payment statistics
     */
    public function getStatistics(int $gymId, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $from = $from ?? now()->startOfMonth();
        $to = $to ?? now();

        $collected = Payment::totalCollectedForGym($gymId, $from, $to);
        $pending = Payment::pendingForGym($gymId);
        $failed = Payment::failedForGym($gymId, $from);

        $byMethod = Payment::forGym($gymId)
            ->successful()
            ->whereBetween('processed_at', [$from, $to])
            ->selectRaw('payment_method, SUM(amount) as total')
            ->groupBy('payment_method')
            ->pluck('total', 'payment_method')
            ->toArray();

        $dailyRevenue = Payment::forGym($gymId)
            ->successful()
            ->whereBetween('processed_at', [$from, $to])
            ->selectRaw('DATE(processed_at) as date, SUM(amount - COALESCE(refund_amount, 0)) as total')
            ->groupBy('date')
            ->orderBy('date')
            ->pluck('total', 'date')
            ->toArray();

        return [
            'total_collected' => $collected,
            'pending_amount' => $pending,
            'failed_amount' => $failed,
            'by_payment_method' => $byMethod,
            'daily_revenue' => $dailyRevenue,
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
            ],
        ];
    }

    /**
     * Generate payment receipt
     *
     * The number is the gym's own receipt series (Settings > Payments), given
     * the first time a receipt is issued for this payment. A refund row is a
     * refund document with its own number: it used to reuse the sale's number
     * and list the sold items against a negative total.
     *
     * Staff can open the receipt of any payment, including one that failed or
     * is still pending. Such a payment gets no number from the series and no
     * tax line: no money was taken, and a series number cannot be taken back
     * (ReceiptNumberService::takesNumber).
     */
    public function generateReceipt(Payment $payment): array
    {
        $transaction = $payment->transaction;
        $gym = $payment->gym;
        $user = $payment->user;
        $isRefund = self::isRefundEntry($payment);
        $refundedPayment = $isRefund ? $this->refundedPayment($payment) : null;
        $numbers = app(ReceiptNumberService::class);
        $moneyMoved = ReceiptNumberService::takesNumber($payment);

        // A refund names the receipt of the payment it gave back. That
        // receipt is numbered first, so its number comes before the refund's
        // even when nobody opened it before the refund was made.
        $refundFor = $refundedPayment instanceof Payment ? $numbers->forPayment($refundedPayment) : null;
        $receiptNumber = $numbers->forPayment($payment);

        // The tax line and the tax number were fixed when the receipt was
        // issued. A receipt without a number from the series has neither.
        $issuedTax = ReceiptNumberService::issuedTax($payment);
        $taxNumberLabel = ($issuedTax['label'] !== '' ? $issuedTax['label'] : GymReceiptSettings::taxLabel($gym)).' no.';

        $items = [];
        if (! $isRefund && $transaction) {
            // Written through the sale: a line's own accessors look up its
            // sale for the currency, one query per line.
            $items = $transaction->items->map(fn($item) => [
                'description' => $item->name,
                'quantity' => $item->quantity,
                'unit_price' => $transaction->formatMoney($item->unit_price),
                'total' => $transaction->formatMoney($item->line_total),
            ])->toArray();
        }

        return [
            'title' => $isRefund ? 'Refund' : 'Receipt',
            'is_refund' => $isRefund,
            'receipt_number' => $receiptNumber,
            'sale_number' => $transaction?->transaction_number,
            'refund_for' => $refundFor,
            'date' => $payment->processed_at?->format('d/m/Y H:i') ?? $payment->created_at->format('d/m/Y H:i'),
            'gym' => [
                'name' => $gym->name,
                'address' => GymReceiptSettings::address($gym) ?: null,
                'phone' => GymReceiptSettings::phone($gym) ?: null,
                'email' => $gym->email,
                'vat_number' => $issuedTax['number'] !== '' ? $issuedTax['number'] : null,
                // "VAT no." for most gyms; the gym's own tax label otherwise,
                // so a US tax id is not printed as a VAT number.
                'tax_number_label' => $taxNumberLabel,
            ],
            'customer' => [
                'name' => $user ? trim($user->first_name.' '.$user->last_name) : 'Walk-in customer',
                'email' => $user?->email,
                'membership_number' => $user?->member_number,
            ],
            'items' => $items,
            'subtotal' => (! $isRefund ? $transaction?->formatted_subtotal : null) ?? $payment->formatted_amount,
            'tax' => (! $isRefund ? $transaction?->formatted_tax_amount : null) ?? $payment->formatMoney(0),
            'tax_lines' => ($isRefund || ! $moneyMoved) ? [] : $this->receiptTaxLines($payment, $issuedTax['lines']),
            'discount' => (! $isRefund ? $transaction?->formatted_discount_amount : null) ?? $payment->formatMoney(0),
            // A refund row is stored as a negative amount. Its document says
            // "Total refunded", so the amount is shown without the minus.
            'total' => $isRefund ? $payment->formatMoney(abs((float) $payment->amount)) : $payment->formatted_amount,
            'refunded' => ! $isRefund && (float) $payment->refund_amount > 0 ? $payment->formatted_refund_amount : null,
            'payment_method' => $payment->payment_method_display,
            'status' => $payment->status,
        ];
    }

    /**
     * A negative row written for a refund, as opposed to a payment that was
     * later refunded.
     */
    public static function isRefundEntry(Payment $payment): bool
    {
        return (bool) data_get($payment->metadata, 'refund_entry', false) || (float) $payment->amount < 0;
    }

    private function refundedPayment(Payment $refund): ?Payment
    {
        $originalId = (int) data_get($refund->metadata, 'refund_for_payment_id', 0);
        if ($originalId <= 0) {
            return null;
        }

        return Payment::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $refund->gym_id)
            ->whereKey($originalId)
            ->first();
    }

    /**
     * The tax lines on a receipt, as they were fixed when the receipt was
     * issued (ReceiptNumberService::issuedTax). Today's tax settings are not
     * read here: a receipt a member already has must not change when the gym
     * registers for VAT or changes its rate.
     *
     * @param  list<array{label: string, rate: float|null, amount: float, included: bool}>  $lines
     * @return array<int, array{label: string, amount: string}>
     */
    private function receiptTaxLines(Payment $payment, array $lines): array
    {
        return array_map(function (array $line) use ($payment): array {
            $label = $line['label'] !== '' ? $line['label'] : 'Tax';

            if ($line['included'] && $line['rate'] !== null) {
                $rate = rtrim(rtrim(number_format($line['rate'], 2, '.', ''), '0'), '.');
                $label = sprintf('%s (%s%%) included', $label, $rate);
            }

            return ['label' => $label, 'amount' => $payment->formatMoney($line['amount'])];
        }, $lines);
    }

    // Private methods

    protected function getProvider(string $paymentMethod): string
    {
        return match($paymentMethod) {
            'direct_debit' => 'gocardless',
            'bank_transfer' => 'tide',
            'card' => 'stripe',
            'cash' => 'manual',
            default => 'manual',
        };
    }

    protected function processDirectDebit(Payment $payment, ?User $user): array
    {
        $gym = $payment->gym;
        if (!$this->goCardlessService || !$gym || !$this->goCardlessService->isConfiguredForGym($gym)) {
            return [
                'success' => false,
                'error' => 'Direct Debit service is not configured',
                'code' => 'SERVICE_UNAVAILABLE',
            ];
        }

        if (!$user) {
            return [
                'success' => false,
                'error' => 'User is required for Direct Debit payments',
                'code' => 'USER_REQUIRED',
            ];
        }

        $profile = $user
            ? MemberBillingProfile::findForGymMember($gym->id, $user->id)
            : null;

        $mandateId = $profile?->provider_mandate_id ?: $payment->membership?->gocardless_mandate_id;
        if (!$mandateId) {
            return [
                'success' => false,
                'error' => 'No Direct Debit mandate set up',
                'code' => 'NO_MANDATE',
            ];
        }

        try {
            $gcPayment = $this->goCardlessService->createPaymentForMandate(
                $gym,
                $mandateId,
                $payment->amount,
                'Payment - ' . ($payment->membership?->membershipPlan?->name ?? 'Gym services'),
                $user?->id ?? $payment->user_id ?? 0,
                $payment->id,
                array_filter([
                    'provider_customer_id' => $profile?->provider_customer_id,
                    'provider_subscription_id' => $profile?->provider_subscription_id,
                ], static fn ($value): bool => $value !== null),
                (string) ($payment->currency ?: ''),
                sprintf('payment:%s:%d', $payment->uuid ?? $payment->id, (int) $payment->retry_count),
            );

            $payment->update([
                'provider_payment_id' => $gcPayment->id,
                'provider_customer_id' => $profile?->provider_customer_id,
                'provider_mandate_id' => $mandateId,
                'metadata' => array_filter(array_merge($payment->metadata ?? [], [
                    'provider_subscription_id' => $profile?->provider_subscription_id,
                ]), static fn ($value): bool => $value !== null),
            ]);

            // Submitted, not collected: GoCardless says whether it was paid
            // with payments.confirmed, and the webhook marks it succeeded.
            return [
                'success' => true,
                'pending' => true,
                'provider_id' => $gcPayment->id,
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'code' => 'GOCARDLESS_ERROR',
            ];
        }
    }

    protected function processCard(Payment $payment, ?User $user): array
    {
        // A recurring charge the billing job or a retry asked for: take it from
        // the member's saved card on the gym's Stripe account. Everything else
        // that comes through here as 'card' was already paid on a terminal at
        // the desk and is only being recorded.
        if ((string) data_get($payment->metadata, 'charge_mode') === StripeMemberBillingService::CHARGE_MODE_OFF_SESSION) {
            return $this->chargeSavedCardOffSession($payment);
        }

        // Card-present payments are captured on the kiosk POS terminal and then
        // recorded here as succeeded for accounting/audit consistency.
        return [
            'success' => true,
            'provider_id' => 'CARD-' . $payment->uuid,
        ];
    }

    /**
     * @return array{success: bool, provider_id?: string, error?: string, code?: string}
     */
    protected function chargeSavedCardOffSession(Payment $payment): array
    {
        $membership = $payment->membership;
        if (!$membership) {
            return ['success' => false, 'error' => 'No membership to charge for', 'code' => 'MEMBERSHIP_MISSING'];
        }

        $stripe = app(StripeMemberBillingService::class);
        $profile = $stripe->savedCardProfile($membership);
        if (!$profile) {
            return ['success' => false, 'error' => MembershipBillingStateService::REASON_NO_PAYMENT_METHOD, 'code' => 'NO_SAVED_CARD'];
        }

        // chargeSavedCard marks the payment itself (succeeded or failed with
        // the decline reason); collectPayment then only needs the verdict.
        if ($stripe->chargeSavedCard($membership, $payment, $profile)) {
            return ['success' => true, 'provider_id' => (string) $payment->fresh()?->provider_payment_id];
        }

        $fresh = $payment->fresh();

        return [
            'success' => false,
            'error' => (string) ($fresh?->failure_reason ?: 'Card payment failed'),
            'code' => (string) ($fresh?->failure_code ?: 'card_declined'),
        ];
    }

    protected function processCash(Payment $payment): array
    {
        // Cash payments are immediately successful
        return [
            'success' => true,
            'provider_id' => 'CASH-' . $payment->uuid,
        ];
    }

    protected function processBankTransfer(Payment $payment, ?User $user): array
    {
        // Check if Tide service is available
        if (!$this->tideService || !$this->tideService->isAvailable()) {
            return [
                'success' => false,
                'error' => 'Bank transfer service is not configured',
                'code' => 'SERVICE_UNAVAILABLE',
            ];
        }

        if (!$user) {
            return [
                'success' => false,
                'error' => 'User is required for bank transfer payments',
                'code' => 'USER_REQUIRED',
            ];
        }

        // Create bank transfer request via Tide
        try {
            $transferId = $this->tideService->createPaymentRequest(
                $user->email,
                $payment->amount,
                'Payment for gym services'
            );

            $payment->update([
                'provider_payment_id' => $transferId,
            ]);

            // Bank transfers are pending until confirmed
            return [
                'success' => false,
                'error' => 'Awaiting bank transfer',
                'code' => 'PENDING_TRANSFER',
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'code' => 'TIDE_ERROR',
            ];
        }
    }

    /**
     * Try one failed payment again, the way the ledger's Retry button does.
     *
     * Collection throws on failure so the caller can say what went wrong; the
     * payment itself is already marked failed by then.
     */
    public function retryPayment(Payment $payment): Payment
    {
        if (!$payment->canBeRetried()) {
            throw PaymentException::collectionFailed('This payment cannot be retried.');
        }

        if ($payment->payment_method === 'card') {
            return $this->retryCardPayment($payment);
        }

        $this->collectPayment($payment);

        return $payment->fresh() ?? $payment;
    }

    /**
     * A card payment can only be tried again when it is one of our own
     * nightly charges against the member's saved card. That goes through the
     * renewal service, which makes a new Payment row for the attempt: Stripe
     * keys each charge by the row's uuid and, for a day, answers a repeated
     * key with the first result, so charging the declined row again only
     * replayed the decline. The new row also clears the member's unpaid state
     * when it succeeds, the same as the nightly retry does.
     *
     * Any other failed card row (a Stripe subscription invoice, a card
     * reader or checkout payment) has no saved card behind it that we may
     * charge. processCard() would only have recorded it as paid.
     */
    private function retryCardPayment(Payment $payment): Payment
    {
        $membership = $payment->membership;
        $isOurCharge = (string) data_get($payment->metadata, 'charge_mode') === StripeMemberBillingService::CHARGE_MODE_OFF_SESSION;

        if (!$isOurCharge || !$membership) {
            throw PaymentException::collectionFailed(
                'This card payment cannot be taken again from here. Ask the member to pay at the desk or from their account.'
            );
        }

        $outcome = app(MembershipRenewalChargeService::class)
            ->retryOutstanding($membership, force: true, only: $payment);

        if ($outcome === MembershipRenewalChargeService::OUTCOME_NO_METHOD) {
            throw PaymentException::collectionFailed(
                'The member has no saved card or Direct Debit. Ask them to add one or pay at the desk.'
            );
        }

        $supersededBy = (int) data_get($payment->fresh()?->metadata, 'superseded_by_payment_id', 0);
        $attempt = $supersededBy > 0 ? Payment::query()->withoutGlobalScopes()->find($supersededBy) : null;

        if ($outcome === null || !$attempt instanceof Payment) {
            throw PaymentException::collectionFailed(
                'This payment cannot be tried again. The membership may have ended or stopped renewing, or someone has just tried it.'
            );
        }

        if ($outcome === MembershipRenewalChargeService::OUTCOME_FAILED) {
            throw PaymentException::collectionFailed((string) ($attempt->failure_reason ?: 'Card payment failed'));
        }

        return $attempt;
    }

    protected function collectPayment(Payment $payment): void
    {
        $payment->markAsProcessing();

        $user = $payment->user;

        $result = match($payment->payment_method) {
            'direct_debit' => $this->processDirectDebit($payment, $user),
            'card' => $this->processCard($payment, $user),
            default => ['success' => false, 'error' => 'Unsupported method'],
        };

        if ($result['success'] && ($result['pending'] ?? false)) {
            $payment->markAsSubmitted($result['provider_id'] ?? null);
        } elseif ($result['success']) {
            $payment->markAsSuccessful($result['provider_id'] ?? null);
            event(new PaymentSucceeded($payment));
        } else {
            $payment->markAsFailed($result['error'], $result['code'] ?? null);
            event(new PaymentFailed($payment));
            throw PaymentException::collectionFailed($result['error']);
        }
    }

    protected function processProviderRefund(Payment $payment, float $amount): array
    {
        if ($payment->payment_provider === 'gocardless') {
            $gym = $payment->gym;
            $providerPaymentId = trim((string) ($payment->provider_payment_id ?? ''));

            if (!$this->goCardlessService) {
                Log::warning('GoCardless refund blocked: service is not initialized', [
                    'payment_id' => $payment->id,
                    'gym_id' => $payment->gym_id,
                ]);

                return ['success' => false, 'error' => 'GoCardless refund service is not initialized on this node.'];
            }

            if (!$gym) {
                Log::warning('GoCardless refund blocked: payment gym context missing', [
                    'payment_id' => $payment->id,
                    'gym_id' => $payment->gym_id,
                ]);

                return ['success' => false, 'error' => 'GoCardless refund is blocked: gym context is missing for this payment on this node.'];
            }

            if ($providerPaymentId === '') {
                Log::warning('GoCardless refund blocked: provider payment id missing', [
                    'payment_id' => $payment->id,
                    'gym_id' => $payment->gym_id,
                ]);

                return ['success' => false, 'error' => 'GoCardless refund is blocked: this payment is missing its GoCardless payment reference.'];
            }

            $alreadyRefunded = round((float) ($payment->refund_amount ?? 0), 2);
            $refundSequence = count(is_array($payment->metadata['provider_refund_ids'] ?? null) ? $payment->metadata['provider_refund_ids'] : []) + 1;

            return $this->goCardlessService->refundGymPayment(
                $gym,
                $providerPaymentId,
                $amount,
                round($alreadyRefunded + $amount, 2),
                sprintf('refund:%s:%d', $payment->uuid ?? $payment->id, $refundSequence),
                ['payment_id' => (string) $payment->id],
            );
        }

        if ($payment->payment_provider === 'stripe') {
            return $this->processStripeRefund($payment, $amount);
        }

        return match($payment->payment_provider) {
            'manual', 'cash' => ['success' => true],
            default => ['success' => false, 'error' => 'Provider not supported for refunds'],
        };
    }

    /**
     * Give money back on a card payment the gym's own Stripe account took: a
     * till or kiosk sale, or a member's card charge.
     *
     * Every Stripe payment used to be turned away here, so a card sale could
     * not be refunded from the till at all. The till sent staff to the Stripe
     * dashboard instead, and nothing brought that refund back.
     *
     * The caller holds the payment's row lock and books the refund only when
     * this says it worked, so a refund Stripe refused is never recorded. The
     * request key is the payment plus how many refunds it already has, as for
     * GoCardless: sending the same refund again after a timeout gets Stripe's
     * first answer back, not a second refund.
     *
     * When Stripe does not answer, nobody knows whether the money went back.
     * That throws a RuntimeException instead of returning a refusal, so the
     * till keeps the manager's approval used and tells the cashier to look in
     * Stripe first. If the refund did go through, Stripe's charge.refunded
     * event records it (StripeChargeRefundRecorder).
     *
     * @return array{success: bool, error?: string, refund_id?: string}
     */
    private function processStripeRefund(Payment $payment, float $amount): array
    {
        $reference = self::stripeReferenceFor($payment);
        if ($reference === '') {
            Log::warning('Stripe refund blocked: the payment has no Stripe payment reference', [
                'payment_id' => $payment->id,
                'gym_id' => $payment->gym_id,
                'provider_payment_id' => $payment->provider_payment_id,
            ]);

            return ['success' => false, 'error' => 'This card payment has no Stripe reference, so it cannot be refunded here. Refund it in your Stripe dashboard.'];
        }

        $gym = Gym::query()->withoutGlobalScopes()->find((int) $payment->gym_id);
        if (! $gym instanceof Gym) {
            return ['success' => false, 'error' => 'The gym for this payment could not be found.'];
        }

        if (! app(StripeMemberBillingService::class)->isAvailableForGym($gym)) {
            return ['success' => false, 'error' => 'Stripe is not connected for this gym, so card payments cannot be refunded here.'];
        }

        $currency = (string) ($payment->currency ?: $gym->currency ?: 'GBP');
        $refundIds = data_get($payment->metadata, 'provider_refund_ids', []);
        $refundSequence = (is_array($refundIds) ? count($refundIds) : 0) + 1;
        $idempotencyKey = sprintf('refund:%s:%d', $payment->uuid ?? $payment->id, $refundSequence);

        // Stripe only knows three reasons. The till sends one of them; the
        // payments page sends its own words, which go in the metadata.
        $reason = trim((string) ($this->refundReasonForProvider ?? ''));
        $stripeReason = in_array($reason, ['duplicate', 'fraudulent', 'requested_by_customer'], true) ? $reason : null;

        try {
            $refund = app(StripeRefundService::class)->refund(
                $gym,
                $reference,
                \App\Support\Payments\StripeMinorUnits::fromAmount($amount, $currency),
                $idempotencyKey,
                $stripeReason,
                array_filter([
                    'payment_id' => (string) $payment->id,
                    'payment_uuid' => (string) ($payment->uuid ?? ''),
                    'gym_id' => (string) $payment->gym_id,
                    'note' => $stripeReason === null && $reason !== '' ? mb_substr($reason, 0, 450) : '',
                ], static fn (string $value): bool => $value !== ''),
            );
        } catch (\Stripe\Exception\ApiErrorException $e) {
            $status = (int) ($e->getHttpStatus() ?? 0);

            // A 4xx answer is Stripe turning the request down before any money
            // moved. Anything else (no answer, a Stripe fault, or this key
            // already used for another request) may have made the refund.
            if ($status >= 400 && $status < 500 && ! $e instanceof \Stripe\Exception\IdempotencyException) {
                Log::warning('Stripe refused a refund', [
                    'payment_id' => $payment->id,
                    'gym_id' => $payment->gym_id,
                    'reference' => $reference,
                    'amount' => $amount,
                    'status' => $status,
                    'code' => $e->getStripeCode(),
                    'error' => $e->getMessage(),
                ]);

                return ['success' => false, 'error' => self::stripeRefundRefusal($e)];
            }

            $this->throwStripeRefundOutcomeUnknown($payment, $reference, $amount, $idempotencyKey, $e);
        } catch (\Throwable $e) {
            $this->throwStripeRefundOutcomeUnknown($payment, $reference, $amount, $idempotencyKey, $e);
        }

        $refundId = trim((string) ($refund->id ?? ''));
        $status = (string) ($refund->status ?? '');

        // Pending is a card refund on its way back to the card: Stripe has
        // taken it on, so it is booked now like one that has gone through.
        if ($refundId !== '' && in_array($status, ['succeeded', 'pending'], true)) {
            return ['success' => true, 'refund_id' => $refundId];
        }

        if ($status === 'requires_action') {
            // Stripe has the refund but is waiting on the gym. It is booked
            // when Stripe says it has gone through.
            throw new \RuntimeException('Stripe needs you to finish this refund in your Stripe dashboard. It shows here once Stripe has made it.');
        }

        Log::warning('Stripe did not make a refund', [
            'payment_id' => $payment->id,
            'gym_id' => $payment->gym_id,
            'reference' => $reference,
            'refund_id' => $refundId,
            'status' => $status,
            'failure_reason' => (string) ($refund->failure_reason ?? ''),
        ]);

        return ['success' => false, 'error' => 'Stripe could not make this refund. Check the payment in your Stripe dashboard.'];
    }

    private function throwStripeRefundOutcomeUnknown(Payment $payment, string $reference, float $amount, string $idempotencyKey, \Throwable $e): never
    {
        Log::error('A Stripe refund got no clear answer; it may or may not have gone through', [
            'payment_id' => $payment->id,
            'gym_id' => $payment->gym_id,
            'reference' => $reference,
            'amount' => $amount,
            'idempotency_key' => $idempotencyKey,
            'error' => $e->getMessage(),
        ]);

        throw new \RuntimeException(
            'We could not get an answer from Stripe, so we do not know if the refund went through. Check the payment in your Stripe dashboard before you try again. A refund made there shows here once Stripe tells us.',
            0,
            $e
        );
    }

    /**
     * Why Stripe turned a refund down, in words a cashier can act on.
     */
    private static function stripeRefundRefusal(\Stripe\Exception\ApiErrorException $e): string
    {
        return match ((string) $e->getStripeCode()) {
            'charge_already_refunded' => 'Stripe says this payment has already been refunded in full. Check it in your Stripe dashboard.',
            'amount_too_large' => 'That is more than Stripe has left to refund on this payment. Check it in your Stripe dashboard.',
            'charge_disputed' => 'The customer has disputed this payment with their bank, so Stripe will not refund it. Answer the dispute in your Stripe dashboard.',
            'resource_missing' => 'Stripe could not find this payment on the gym\'s Stripe account. Check it in your Stripe dashboard.',
            default => match ((int) ($e->getHttpStatus() ?? 0)) {
                429 => 'Stripe is busy. Try the refund again in a minute.',
                401, 403 => 'Stripe would not let us make refunds on the gym\'s Stripe account. Refund it in your Stripe dashboard.',
                default => trim('Stripe did not make the refund. '.trim((string) $e->getMessage())),
            },
        };
    }

    /**
     * The Stripe payment intent or charge a card payment was taken with, or
     * '' when it has none (a subscription invoice, or a row written by hand).
     */
    public static function stripeReferenceFor(Payment $payment): string
    {
        foreach ([$payment->provider_payment_id, data_get($payment->metadata, 'stripe_payment_intent_id')] as $candidate) {
            $candidate = trim((string) $candidate);

            if (preg_match('/^(pi|ch|py)_[A-Za-z0-9_]+$/', $candidate) === 1) {
                return $candidate;
            }
        }

        return '';
    }

    private function createRefundLedgerEntry(
        Payment $payment,
        float $amount,
        string $reason,
        ?string $providerRefundId,
        ?User $performedBy,
        Carbon $refundedAt,
    ): void {
        $entryMetadata = array_filter([
            'refund_entry' => true,
            'refund_for_payment_id' => (int) $payment->id,
            'refund_for_payment_reference' => (string) ($payment->payment_reference ?? ''),
            'provider_refund_id' => $providerRefundId,
            'provider_payment_id' => (string) ($payment->provider_payment_id ?? ''),
            'reason' => $reason,
            'created_by_user_id' => $performedBy?->id,
            'created_by_name' => $performedBy?->name,
            'created_at' => $refundedAt->toIso8601String(),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        Payment::query()->create([
            'gym_id' => (int) $payment->gym_id,
            'transaction_id' => $payment->transaction_id,
            'membership_id' => $payment->membership_id,
            'user_id' => $payment->user_id,
            'payment_method' => (string) $payment->payment_method,
            'payment_provider' => (string) $payment->payment_provider,
            'provider_payment_id' => $providerRefundId ?: $payment->provider_payment_id,
            'provider_customer_id' => $payment->provider_customer_id,
            'provider_mandate_id' => $payment->provider_mandate_id,
            'amount' => round($amount * -1, 2),
            'currency' => (string) ($payment->currency ?: 'GBP'),
            'status' => 'refunded',
            'processed_at' => $refundedAt,
            'refunded_at' => $refundedAt,
            'refund_amount' => 0,
            'refund_reason' => $reason,
            'metadata' => $entryMetadata,
            'is_recurring' => false,
            'billing_period_start' => null,
            'billing_period_end' => null,
        ]);
    }
}
