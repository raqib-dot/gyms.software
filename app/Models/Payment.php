<?php

namespace App\Models;

use App\Support\Billing\PlatformCurrency;
use App\Support\Payments\PaymentRetryPolicy;
use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use App\Support\GymReportingCache;
use Carbon\Carbon;

class Payment extends Model
{
    use HasFactory, SoftDeletes, BelongsToGym;

    /**
     * Persist datetimes with microseconds (needed for tests that compare against
     * Carbon instances like now()->endOfMonth() which carry .999999).
     */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'uuid',
        'payment_reference',
        'gym_id',
        'transaction_id',
        'membership_id',
        'user_id',
        'payment_method',
        'payment_provider',
        'provider_payment_id',
        'provider_customer_id',
        'provider_mandate_id',
        'amount',
        'currency',
        'status',
        'failure_reason',
        'failure_code',
        'scheduled_date',
        'processed_at',
        'refunded_at',
        'refund_amount',
        'refund_reason',
        'metadata',
        'idempotency_key',
        'retry_count',
        'next_retry_at',
        'is_recurring',
        'billing_period_start',
        'billing_period_end',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'refund_amount' => 'decimal:2',
            'scheduled_date' => 'date',
            'processed_at' => 'datetime',
            'refunded_at' => 'datetime',
            'next_retry_at' => 'datetime',
            'metadata' => 'array',
            'is_recurring' => 'boolean',
            'billing_period_start' => 'datetime',
            'billing_period_end' => 'datetime',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($payment) {
            if (empty($payment->uuid)) {
                $payment->uuid = (string) Str::uuid();
            }
            if (empty($payment->idempotency_key)) {
                $payment->idempotency_key = (string) Str::uuid();
            }
            if (empty($payment->payment_reference)) {
                $payment->payment_reference = static::generatePaymentReference();
            }
            if (empty($payment->currency)) {
                $payment->currency = 'GBP';
            }
        });

        static::created(function (self $model) {
            static::flushRelevantCache($model);
        });

        static::updated(function (self $model) {
            static::flushRelevantCache($model);
        });

        static::deleted(function (self $model) {
            static::flushRelevantCache($model);
        });
    }

    /**
     * Drop this gym's cached dashboard and report figures. On a file or
     * database store this must not flush the whole cache: that also wipes the
     * kiosk PIN lockout counters, login throttles and signup codes. See
     * GymReportingCache.
     */
    protected static function flushRelevantCache(?self $model = null): void
    {
        GymReportingCache::forgetForGym($model?->gym_id, ['payments', 'dashboard', 'analytics', 'reporting']);
    }

    // Relationships
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function processedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    // Scopes
    public function scopeForGym(Builder $query, int $gymId): Builder
    {
        return $query->where('gym_id', $gymId);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function scopeProcessing(Builder $query): Builder
    {
        return $query->where('status', 'processing');
    }

    public function scopeSuccessful(Builder $query): Builder
    {
        return $query->where('status', 'succeeded');
    }

    public function scopeFailed(Builder $query): Builder
    {
        return $query->where('status', 'failed');
    }

    public function scopeRefunded(Builder $query): Builder
    {
        return $query->where('status', 'refunded');
    }

    public function scopeRecurring(Builder $query): Builder
    {
        return $query->where('is_recurring', true);
    }

    public function scopeScheduledFor(Builder $query, Carbon $date): Builder
    {
        return $query->where('scheduled_date', $date->toDateString());
    }

    public function scopeDueForCollection(Builder $query): Builder
    {
        // A payment already handed to the provider (it has a provider id) is
        // waiting for confirmation, not for collection.
        return $query->where('status', 'pending')
            ->whereNull('provider_payment_id')
            ->where('scheduled_date', '<=', now()->toDateString());
    }

    public function scopeByProvider(Builder $query, string $provider): Builder
    {
        return $query->where('payment_provider', $provider);
    }

    /**
     * Payments that renewed a membership by themselves: a card or Direct
     * Debit payment that came in for a period after the membership's first.
     * Nothing stamps renewed_at for these (that is a renewal made by hand, at
     * the desk, kiosk or till), so the Reach "membership renewal" email
     * reads them from here.
     *
     * The first money taken on a membership is the joining payment, not a
     * renewal. It is usually dated the day the membership starts, but a
     * Direct Debit set up with nothing paid collects days later, so both
     * checks are needed to leave it out. A period staff waived is recorded
     * as a payment of nothing, and is not one either.
     */
    public function scopeAutomaticRenewals(Builder $query): Builder
    {
        return $query
            ->where('payments.is_recurring', true)
            ->where('payments.status', 'succeeded')
            ->where('payments.amount', '>', 0)
            ->whereNotNull('payments.processed_at')
            ->whereNotNull('payments.billing_period_start')
            ->whereExists(function ($membership): void {
                $membership->selectRaw('1')
                    ->from('memberships as renewed_memberships')
                    ->whereColumn('renewed_memberships.id', 'payments.membership_id')
                    ->whereRaw('DATE(payments.billing_period_start) > renewed_memberships.start_date');
            })
            ->whereExists(function ($earlier): void {
                $earlier->selectRaw('1')
                    ->from('payments as earlier_payments')
                    ->whereColumn('earlier_payments.membership_id', 'payments.membership_id')
                    ->whereColumn('earlier_payments.id', '<', 'payments.id')
                    ->whereNull('earlier_payments.deleted_at')
                    ->whereIn('earlier_payments.status', ['succeeded', 'refunded']);
            });
    }

    /**
     * Failed payments that are still owed another attempt.
     *
     * Pass the gym to honour the retry rule from Settings → Billing &
     * Payments; without one the old three-attempt limit applies.
     */
    public function scopeRetryable(Builder $query, int|Gym|null $gym = null): Builder
    {
        $policy = PaymentRetryPolicy::forGym($gym instanceof Gym ? $gym : ($gym === null ? null : Gym::find($gym)));

        $query->where('status', 'failed')
            ->where('retry_count', '<', $policy->attempts)
            // Charged back: see wasChargedBack().
            ->whereNull('metadata->charged_back_at')
            // Bought nothing: see boughtNothing().
            ->whereNull('metadata->renewal_bought_nothing_at')
            ->where(function ($q) {
                $q->whereNull('next_retry_at')
                  ->orWhere('next_retry_at', '<=', now());
            });

        if (! $policy->directDebitRetries) {
            $query->where('payment_method', '!=', 'direct_debit');
        }

        return $query;
    }

    // Status checks
    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isProcessing(): bool
    {
        return $this->status === 'processing';
    }

    public function isSuccessful(): bool
    {
        return $this->status === 'succeeded';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }

    public function isRefunded(): bool
    {
        return $this->status === 'refunded';
    }

    public function isPartiallyRefunded(): bool
    {
        return $this->refund_amount > 0 && $this->refund_amount < $this->amount;
    }

    public function canBeRefunded(): bool
    {
        return $this->isSuccessful() && !$this->isRefunded();
    }

    public function canBeRetried(): bool
    {
        $policy = PaymentRetryPolicy::forGym($this->gym);

        return $this->isFailed()
            && ! $this->wasChargedBack()
            && ! $this->boughtNothing()
            && $policy->allows($this->payment_method)
            && $this->retry_count < $policy->attempts;
    }

    /**
     * An amount written in this payment's own currency: "£50.00", "€50.00",
     * "SEK 50.00". Receipts and payment emails used to put a pound sign on
     * every payment, so a euro gym's receipt stated the wrong currency.
     */
    public function formatMoney(float|int|string|null $amount): string
    {
        return PlatformCurrency::format((float) ($amount ?? 0), strtoupper(trim((string) ($this->currency ?: 'GBP'))));
    }

    /**
     * The member disputed this Direct Debit with their bank, or it is a
     * retry of one they disputed. It is never taken again without asking
     * them, whatever the gym's retry rule says: that invites another claim
     * and another fee. The member pays at the gym or in the portal.
     */
    public function wasChargedBack(): bool
    {
        return trim((string) data_get($this->metadata, 'charged_back_at', '')) !== '';
    }

    /**
     * The failed payment for a renewal that was never given: Pay & Renew on
     * a membership that does not renew by itself, whose payment had already
     * failed when the checkout completed. Nothing is owed on it, and taking
     * it again, whatever the gym's retry rule says, would buy nothing.
     */
    public function boughtNothing(): bool
    {
        return trim((string) data_get($this->metadata, 'renewal_bought_nothing_at', '')) !== '';
    }

    // Accessors
    public function getFormattedAmountAttribute(): string
    {
        return $this->formatMoney($this->amount);
    }

    public function getFormattedRefundAmountAttribute(): string
    {
        return $this->formatMoney($this->refund_amount);
    }

    public function getNetAmountAttribute(): float
    {
        // Worked out in pence: 25.56 - 10.00 is 15.559999... in floating
        // point, which made the last penny of a refund look like too much.
        return (self::toPence($this->amount) - self::toPence($this->refund_amount)) / 100;
    }

    /**
     * Whether a refund of this size is more than is left on the payment,
     * compared in whole pence so float rounding cannot block the last penny.
     */
    public function refundExceedsNetAmount(float $amount): bool
    {
        return self::toPence($amount) > self::toPence($this->amount) - self::toPence($this->refund_amount);
    }

    private static function toPence(mixed $value): int
    {
        return (int) round(((float) ($value ?? 0)) * 100);
    }

    public function getFormattedNetAmountAttribute(): string
    {
        return $this->formatMoney($this->net_amount);
    }

    public function getPaymentMethodDisplayAttribute(): string
    {
        $methods = [
            'direct_debit' => 'Direct Debit',
            'card' => 'Card',
            'cash' => 'Cash',
            'bank_transfer' => 'Bank Transfer',
        ];

        return $methods[$this->payment_method] ?? ucfirst($this->payment_method);
    }

    public function getProviderDisplayAttribute(): string
    {
        $providers = [
            'gocardless' => 'GoCardless',
            'tide' => 'Tide',
            'stripe' => 'Stripe',
            'manual' => 'Manual',
        ];

        return $providers[$this->payment_provider] ?? ucfirst($this->payment_provider);
    }

    public function getStatusBadgeClassAttribute(): string
    {
        return match($this->status) {
            'succeeded' => 'badge-success',
            'pending' => 'badge-warning',
            'processing' => 'badge-info',
            'failed' => 'badge-danger',
            'refunded' => 'badge-default',
            'cancelled' => 'badge-default',
            default => 'badge-default',
        };
    }

    // Status transitions
    public function markAsProcessing(): void
    {
        $this->update(['status' => 'processing']);
    }

    public function markAsSuccessful(?string $providerPaymentId = null): void
    {
        $data = [
            'status' => 'succeeded',
            'processed_at' => now(),
            'failure_reason' => null,
            'failure_code' => null,
        ];

        if ($providerPaymentId) {
            $data['provider_payment_id'] = $providerPaymentId;
        }

        $this->update($data);

        // Transaction status updates are handled by the EPOS/Transaction flow.
        // Avoid coupling Payment success to a Transaction method that may not exist.

        // Update membership billing date if recurring
        if ($this->is_recurring && $this->membership) {
            $this->membership->recordSuccessfulPayment($this);
        }
    }

    /**
     * Handed to the provider but not yet collected (a Direct Debit waiting
     * for GoCardless to confirm it). Only the confirmation marks it paid.
     */
    public function markAsSubmitted(?string $providerPaymentId = null): void
    {
        $data = [
            'status' => 'pending',
            'failure_reason' => null,
            'failure_code' => null,
        ];

        if ($providerPaymentId) {
            $data['provider_payment_id'] = $providerPaymentId;
        }

        $this->update($data);
    }

    public function markAsFailed(string $reason, ?string $code = null): void
    {
        // Keep within typical VARCHAR(255) limits.
        $reason = Str::limit($reason, 250);
        $code = $code !== null ? Str::limit($code, 100) : null;

        $policy = PaymentRetryPolicy::forGym($this->gym);
        $retryCount = $this->retry_count + 1;

        $nextRetry = $policy->allows($this->payment_method)
            ? (($days = $policy->daysUntilNextAttempt($retryCount)) === null ? null : now()->addDays($days))
            : null;

        $this->update([
            'status' => 'failed',
            'failure_reason' => $reason,
            'failure_code' => $code,
            'retry_count' => $retryCount,
            'next_retry_at' => $nextRetry,
        ]);

        // Update associated transaction
        if ($this->transaction) {
            $this->transaction->update(['payment_status' => 'failed']);
        }
    }

    public function markAsCancelled(): void
    {
        $this->update(['status' => 'cancelled']);
    }

    /**
     * @param  \DateTimeInterface|null  $refundedAt  when the money went back,
     *         for a refund booked after the provider made it (a refund from the
     *         GoCardless dashboard). Now when not given.
     */
    public function processRefund(float $amount, string $reason, ?\DateTimeInterface $refundedAt = null): bool
    {
        if (!$this->canBeRefunded()) {
            return false;
        }

        if ($this->refundExceedsNetAmount($amount)) {
            return false;
        }

        $nextRefundPence = self::toPence($this->refund_amount) + self::toPence($amount);
        $nextRefundAmount = $nextRefundPence / 100;
        $isFullRefund = $nextRefundPence >= self::toPence($this->amount);

        $this->update([
            'status' => $isFullRefund ? 'refunded' : 'succeeded',
            'refund_amount' => $nextRefundAmount,
            'refund_reason' => $reason,
            'refunded_at' => $refundedAt ?? now(),
        ]);

        // Update transaction
        if ($this->transaction && $isFullRefund) {
            $this->transaction->update(['status' => 'refunded']);
        }

        return true;
    }

    // Factory methods
    public static function createForTransaction(
        Transaction $transaction,
        string $paymentMethod,
        ?string $provider = null
    ): self {
        return self::create([
            'gym_id' => $transaction->gym_id,
            'transaction_id' => $transaction->id,
            'user_id' => $transaction->customer_id,
            'payment_method' => $paymentMethod,
            'payment_provider' => $provider ?? self::getDefaultProvider($paymentMethod),
            'amount' => $transaction->total_amount,
            'status' => 'pending',
            'is_recurring' => false,
        ]);
    }

    public static function createRecurringForMembership(
        Membership $membership,
        Carbon $billingPeriodStart,
        Carbon $billingPeriodEnd
    ): self {
        $user = $membership->user;
        $plan = $membership->membershipPlan;

        return self::create([
            'gym_id' => $membership->gym_id,
            'membership_id' => $membership->id,
            'user_id' => $membership->user_id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'provider_customer_id' => $user->gocardless_customer_id,
            'provider_mandate_id' => $user->gocardless_mandate_id,
            'amount' => $plan->price,
            'status' => 'pending',
            'scheduled_date' => $membership->next_billing_date,
            'is_recurring' => true,
            'billing_period_start' => $billingPeriodStart,
            'billing_period_end' => $billingPeriodEnd,
        ]);
    }

    public static function createCashPayment(
        int $gymId,
        int $userId,
        float $amount,
        ?int $transactionId = null
    ): self {
        // Cash is in the gym's own currency. Left empty, the creating hook
        // filed it as GBP, so a euro gym's receipt and payment page said £.
        $currency = \App\Support\Billing\MembershipPlanCurrencySync::normalise(
            Gym::query()->withoutGlobalScopes()->whereKey($gymId)->value('currency')
        ) ?? 'GBP';

        $payment = self::create([
            'gym_id' => $gymId,
            'transaction_id' => $transactionId,
            'user_id' => $userId,
            'payment_method' => 'cash',
            'payment_provider' => 'manual',
            'amount' => $amount,
            'currency' => $currency,
            'status' => 'succeeded',
            'processed_at' => now(),
            'is_recurring' => false,
        ]);

        return $payment;
    }

    public static function generatePaymentReference(): string
    {
        // Similar spirit to Membership::generateMembershipNumber(), but unique across all payments.
        // The UNIQUE constraint is the real safety net; we also loop to reduce collision chance.
        do {
            $ref = 'PAY' . now()->format('ymd') . strtoupper(Str::random(8));
        } while (self::where('payment_reference', $ref)->exists());

        return $ref;
    }

    protected static function getDefaultProvider(string $paymentMethod): string
    {
        return match($paymentMethod) {
            'direct_debit' => 'gocardless',
            'bank_transfer' => 'tide',
            'card' => 'stripe',
            'cash' => 'manual',
            default => 'manual',
        };
    }

    // Reporting helpers
    public static function totalCollectedForGym(int $gymId, ?Carbon $from = null, ?Carbon $to = null): float
    {
        $query = self::forGym($gymId)->successful();

        if ($from) {
            $query->where('processed_at', '>=', $from);
        }
        if ($to) {
            $query->where('processed_at', '<=', $to);
        }

        return $query->sum('amount') - $query->sum('refund_amount');
    }

    public static function pendingForGym(int $gymId): float
    {
        return self::forGym($gymId)->pending()->sum('amount');
    }

    public static function failedForGym(int $gymId, ?Carbon $from = null): float
    {
        $query = self::forGym($gymId)->failed();

        if ($from) {
            $query->where('created_at', '>=', $from);
        }

        return $query->sum('amount');
    }
}
