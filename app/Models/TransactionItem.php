<?php

namespace App\Models;

use App\Support\Billing\PlatformCurrency;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class TransactionItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'uuid',
        'transaction_id',
        'product_id',
        'name',
        'sku',
        'description',
        'item_type',
        'quantity',
        'unit_price',
        'tax_rate',
        'tax_amount',
        'discount_amount',
        'line_total',
        'membership_plan_id',
        'class_booking_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($item) {
            if (empty($item->uuid)) {
                $item->uuid = (string) Str::uuid();
            }
            
            // Auto-calculate line total if not set
            if ($item->line_total === null) {
                $item->line_total = ($item->unit_price * $item->quantity) 
                    + $item->tax_amount 
                    - $item->discount_amount;
            }
        });
    }

    // Relationships
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function membershipPlan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class);
    }

    public function classBooking(): BelongsTo
    {
        return $this->belongsTo(ClassBooking::class);
    }

    // Scopes

    /**
     * Constrain to one gym.
     *
     * transaction_items has no gym_id column, so it cannot use BelongsToGym
     * and NOTHING scopes it automatically: a query that starts here — best
     * sellers, line-level reporting, the till's recall list — reads every
     * gym's lines until it is told otherwise. Every such query must start with
     * this scope, which reaches the gym through the parent transaction.
     *
     *   TransactionItem::forGym($gym->id)->products()->get()
     */
    public function scopeForGym($query, int $gymId)
    {
        return $query->whereHas('transaction', function ($transaction) use ($gymId): void {
            $transaction->withoutGlobalScope('gym')->where('transactions.gym_id', $gymId);
        });
    }

    /**
     * The same constraint as a join, for aggregate queries that need columns
     * from the sale header as well.
     */
    public function scopeJoinedToGym($query, int $gymId)
    {
        return $query
            ->join('transactions', 'transactions.id', '=', 'transaction_items.transaction_id')
            ->where('transactions.gym_id', $gymId)
            ->whereNull('transactions.deleted_at')
            ->select('transaction_items.*');
    }

    public function scopeProducts($query)
    {
        return $query->where('item_type', 'product');
    }

    public function scopeMemberships($query)
    {
        return $query->where('item_type', 'membership');
    }

    public function scopeClasses($query)
    {
        return $query->where('item_type', 'class');
    }

    // Accessors
    // A line has no currency of its own; it is in its sale's currency.
    public function getFormattedUnitPriceAttribute(): string
    {
        return $this->formatMoney($this->unit_price);
    }

    public function getFormattedLineTotalAttribute(): string
    {
        return $this->formatMoney($this->line_total);
    }

    private function formatMoney(float|int|string|null $amount): string
    {
        $currency = strtoupper(trim((string) ($this->transaction?->currency ?: 'GBP')));

        return PlatformCurrency::format((float) ($amount ?? 0), $currency);
    }

    public function getSubtotalAttribute(): float
    {
        return $this->unit_price * $this->quantity;
    }

    // Methods
    public function calculateTax(): float
    {
        $taxableAmount = $this->subtotal - $this->discount_amount;
        return $taxableAmount * ($this->tax_rate / 100);
    }

    public function calculateLineTotal(): float
    {
        return $this->subtotal + $this->tax_amount - $this->discount_amount;
    }

    public function recalculate(): void
    {
        $this->tax_amount = $this->calculateTax();
        $this->line_total = $this->calculateLineTotal();
        $this->save();

        // Update parent transaction totals
        $this->transaction->recalculateTotals();
    }

    // Static methods
    public static function createFromProduct(Product $product, int $quantity, ?User $customer = null): array
    {
        $unitPrice = $customer ? $product->getPriceForUser($customer) : $product->price;
        $discount = $product->price - $unitPrice;

        return [
            'product_id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'description' => $product->description,
            'item_type' => 'product',
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'tax_rate' => $product->tax_rate,
            'discount_amount' => $discount * $quantity,
        ];
    }

    public static function createFromMembershipPlan(MembershipPlan $plan): array
    {
        return [
            'membership_plan_id' => $plan->id,
            'name' => $plan->name,
            'description' => $plan->description,
            'item_type' => 'membership',
            'quantity' => 1,
            'unit_price' => $plan->price,
            'tax_rate' => 0, // Memberships typically VAT exempt in UK
            'tax_amount' => 0,
            'discount_amount' => 0,
        ];
    }

    public static function createFromClassBooking(ClassBooking $booking, GymClass $gymClass): array
    {
        return [
            'class_booking_id' => $booking->id,
            'name' => $gymClass->name . ' - Drop-in',
            'item_type' => 'class',
            'quantity' => 1,
            'unit_price' => $gymClass->drop_in_price,
            'tax_rate' => 20, // Standard VAT for services
            'discount_amount' => 0,
        ];
    }
}