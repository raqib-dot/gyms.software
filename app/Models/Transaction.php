<?php

namespace App\Models;

use App\Support\Billing\PlatformCurrency;
use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class Transaction extends Model
{
    use HasFactory, SoftDeletes, BelongsToGym;

    public const STATUS_PENDING = 'pending';
    public const STATUS_AWAITING_RECEPTION_PAYMENT = 'awaiting_reception_payment';

    /**
     * Sales whose money was taken. A refund moves a sale to refunded or
     * partially refunded but does not undo the takings: revenue counts the
     * sale on the day it was paid and the refund against it, never neither.
     */
    public const COLLECTED_STATUSES = ['completed', 'partially_refunded', 'refunded'];

    protected $fillable = [
        'uuid',
        'gym_id',
        'user_id',
        'staff_id',
        'membership_id',
        'transaction_number',
        'receipt_number',
        'type',
        'source',
        'subtotal',
        'tax_amount',
        'discount_amount',
        'total_amount',
        'tip_amount',
        'currency',
        'discount_type',
        'discount_value',
        'discount_reason',
        'discount_code',
        'payment_status',
        'amount_paid',
        'amount_due',
        'change_given',
        'status',
        'completed_at',
        'voided_at',
        'voided_by',
        'void_reason',
        'original_transaction_id',
        'terminal_id',
        'location',
        'pos_register_id',
        'pos_register_session_id',
        'client_sale_id',
        'is_held',
        'notes',
        'staff_notes',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'tip_amount' => 'decimal:2',
            'is_held' => 'boolean',
            'discount_value' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'amount_due' => 'decimal:2',
            'change_given' => 'decimal:2',
            'completed_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($transaction) {
            if (empty($transaction->uuid)) {
                $transaction->uuid = (string) Str::uuid();
            }
            if (empty($transaction->transaction_number)) {
                $transaction->transaction_number = static::generateTransactionNumber();
            }
        });

        static::created(function (self $transaction) {
            static::flushRelevantCache($transaction);
        });

        static::updated(function (self $transaction) {
            static::flushRelevantCache($transaction);
        });

        static::deleted(function (self $transaction) {
            static::flushRelevantCache($transaction);
        });
    }

    /**
     * The per-gym figures a sale changes: the dashboard tiles, the owner pulse
     * and the revenue trend.
     *
     * A tagged store can drop them by tag. A file or database store cannot, and
     * this used to call Cache::flush() there, which empties the whole
     * application cache — settings, packages, localisation, everything — twice
     * per sale. A till doing thirty sales an hour would keep the site
     * permanently cold. So on an untaggable store we forget the keys we can
     * name, for this gym only.
     *
     * ReportingService bakes the tag list into the key on those stores, so each
     * key has to be forgotten under both spellings.
     *
     * Report keys carrying an arbitrary date range are not named here: they
     * cannot be enumerated, and they already expire on their own (ten to
     * thirty minutes).
     */
    protected static function flushRelevantCache(?self $transaction = null): void
    {
        $store = Cache::getStore();
        if ($store instanceof \Illuminate\Cache\TaggableStore) {
            Cache::tags(['transactions', 'dashboard', 'analytics', 'reporting'])->flush();

            return;
        }

        $gymId = (int) ($transaction?->gym_id ?? 0);
        if ($gymId <= 0) {
            return;
        }

        $keys = [
            "dashboard_stats_{$gymId}",
            "owner_pulse_{$gymId}",
            "member_stats_{$gymId}",
            "analytics:overview:{$gymId}",
            "analytics:projection:{$gymId}",
        ];

        // The trend and momentum windows the dashboard actually asks for.
        foreach ([7, 30, 90] as $days) {
            $keys[] = "revenue_momentum_{$gymId}_{$days}";
            $keys[] = "revenue_trends_{$gymId}_{$days}";
        }

        foreach ($keys as $key) {
            Cache::forget($key);
            Cache::forget('tags:reporting|dashboard:'.$key);
            Cache::forget('tags:reporting:'.$key);
            Cache::forget('tags:analytics:'.$key);
        }
    }

    // Relationships
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Backwards-compat alias.
     *
     * Some older reporting/UI code expects transactions to expose a `user()`
     * relationship, where `user_id` is the customer/member.
     */
    public function user(): BelongsTo
    {
        return $this->customer();
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_id');
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    public function voidedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function originalTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'original_transaction_id');
    }

    public function refundTransactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'original_transaction_id');
    }

    public function posRegister(): BelongsTo
    {
        return $this->belongsTo(PosRegister::class, 'pos_register_id');
    }

    public function posRegisterSession(): BelongsTo
    {
        return $this->belongsTo(PosRegisterSession::class, 'pos_register_session_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(TransactionItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Backwards-compat alias.
     *
     * Some older reporting/UI code expects a singular `payment` relationship.
     * We expose it as the latest payment recorded for the transaction.
     */
    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class, 'transaction_id')->latestOfMany();
    }

    // Scopes
    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    public function scopePending($query)
    {
        return $query->whereIn('status', [
            self::STATUS_PENDING,
            self::STATUS_AWAITING_RECEPTION_PAYMENT,
        ]);
    }

    public function scopeVoided($query)
    {
        return $query->where('status', 'voided');
    }

    public function scopeSales($query)
    {
        return $query->where('type', 'sale');
    }

    public function scopeRefunds($query)
    {
        return $query->where('type', 'refund');
    }

    public function scopePaid($query)
    {
        return $query->where('payment_status', 'paid');
    }

    public function scopeForGym($query, int $gymId)
    {
        return $query->where('gym_id', $gymId);
    }

    public function scopeToday($query)
    {
        return $query->whereDate('created_at', today());
    }

    /** Bills parked at the till: nothing paid, no stock moved. */
    public function scopeHeld($query)
    {
        return $query->where('is_held', true);
    }

    // Status checks
    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    public function isPending(): bool
    {
        return in_array((string) $this->status, [
            self::STATUS_PENDING,
            self::STATUS_AWAITING_RECEPTION_PAYMENT,
        ], true);
    }

    public function isVoided(): bool
    {
        return $this->status === 'voided';
    }

    public function isPaid(): bool
    {
        return $this->payment_status === 'paid';
    }

    public function isPartiallyPaid(): bool
    {
        return $this->payment_status === 'partial';
    }

    public function isSale(): bool
    {
        return $this->type === 'sale';
    }

    public function isRefund(): bool
    {
        return $this->type === 'refund';
    }

    // Actions
    public function complete(): void
    {
        $this->update([
            'status' => 'completed',
            'completed_at' => now(),
        ]);
    }

    public function void(?int $voidedBy = null, ?string $reason = null): void
    {
        $this->update([
            'status' => 'voided',
            'voided_at' => now(),
            'voided_by' => $voidedBy,
            'void_reason' => $reason,
        ]);

        // Restore stock for voided items
        foreach ($this->items as $item) {
            if ($item->product) {
                $item->product->incrementStock($item->quantity);
            }
        }
    }

    public function recordPayment(float $amount): void
    {
        $this->increment('amount_paid', $amount);
        $this->decrement('amount_due', $amount);

        if ($this->amount_due <= 0) {
            $this->update(['payment_status' => 'paid']);
        } else {
            $this->update(['payment_status' => 'partial']);
        }
    }

    // Accessors
    public function getTotalAttribute(): float
    {
        return (float) $this->total_amount;
    }

    /**
     * An amount written in this sale's own currency: "£50.00", "€50.00",
     * "SEK 50.00". Receipts used to put a pound sign on every sale.
     */
    public function formatMoney(float|int|string|null $amount): string
    {
        return PlatformCurrency::format((float) ($amount ?? 0), strtoupper(trim((string) ($this->currency ?: 'GBP'))));
    }

    public function getFormattedTotalAttribute(): string
    {
        return $this->formatMoney($this->total_amount);
    }

    public function getFormattedSubtotalAttribute(): string
    {
        return $this->formatMoney($this->subtotal);
    }

    public function getFormattedTaxAttribute(): string
    {
        return $this->formatMoney($this->tax_amount);
    }

    public function getFormattedDiscountAttribute(): string
    {
        return $this->formatMoney($this->discount_amount);
    }

    // The receipt builders (PaymentService, TransactionService) and the
    // TransactionCompleted broadcast ask for these longer names. They did not
    // exist, so a receipt's tax and discount always read "£0.00" and the
    // broadcast total was empty.
    public function getFormattedTotalAmountAttribute(): string
    {
        return $this->formatted_total;
    }

    public function getFormattedTaxAmountAttribute(): string
    {
        return $this->formatted_tax;
    }

    public function getFormattedDiscountAmountAttribute(): string
    {
        return $this->formatted_discount;
    }

    public function getItemCountAttribute(): int
    {
        return $this->items->sum('quantity');
    }

    // Static methods
    public static function generateTransactionNumber(): string
    {
        return 'TXN' . now()->format('ymdHis') . strtoupper(Str::random(4));
    }

    public static function generateReceiptNumber(): string
    {
        return 'RCP' . now()->format('ymd') . strtoupper(Str::random(6));
    }

    // Calculate totals
    public function recalculateTotals(): void
    {
        $subtotal = $this->items->sum('line_total');
        $taxAmount = $this->items->sum('tax_amount');
        
        $this->update([
            'subtotal' => $subtotal,
            'tax_amount' => $taxAmount,
            'total_amount' => $subtotal - $this->discount_amount,
            'amount_due' => ($subtotal - $this->discount_amount) - $this->amount_paid,
        ]);
    }
}
