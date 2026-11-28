<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class ShopOrder extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PROCESSING,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
    ];

    public const PAYMENT_UNPAID = 'unpaid';
    public const PAYMENT_PAID = 'paid';

    protected $fillable = [
        'uuid',
        'order_number',
        'gym_id',
        'gym_uuid',
        'gym_name',
        'gym_email',
        'gym_subdomain',
        'owner_user_id',
        'owner_uuid',
        'owner_name',
        'owner_email',
        'status',
        'payment_status',
        'currency',
        'subtotal',
        'total',
        'customer_note',
        'admin_note',
        'source_node_id',
        'stripe_checkout_session_id',
        'stripe_payment_intent_id',
        'shipping_address',
        'paid_at',
        'completed_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'total' => 'decimal:2',
            'shipping_address' => 'array',
            'paid_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ShopOrderItem::class);
    }

    public function formattedTotal(): string
    {
        $symbol = match (strtoupper($this->currency ?? 'GBP')) {
            'USD' => '$',
            'EUR' => "\u{20AC}",
            'AUD' => 'A$',
            'CAD' => 'C$',
            default => "\u{00A3}",
        };

        return $symbol.number_format((float) $this->total, 2);
    }

    public function statusLabel(): string
    {
        return ucfirst(str_replace('_', ' ', (string) $this->status));
    }

    public function isPaid(): bool
    {
        return (string) $this->payment_status === self::PAYMENT_PAID;
    }

    /**
     * Whether the owner can still pay for this order by card.
     */
    public function awaitsPayment(): bool
    {
        return ! $this->isPaid() && (string) $this->status !== self::STATUS_CANCELLED;
    }

    public function paymentLabel(): string
    {
        return $this->isPaid() ? 'Paid' : 'Awaiting payment';
    }

    /**
     * The shipping address Stripe Checkout collected, one line per part.
     *
     * @return array<int, string>
     */
    public function shippingAddressLines(): array
    {
        $shipping = is_array($this->shipping_address) ? $this->shipping_address : [];
        $address = is_array($shipping['address'] ?? null) ? $shipping['address'] : [];

        return array_values(array_filter(array_map(
            static fn ($part): string => trim((string) $part),
            [
                $shipping['name'] ?? null,
                $address['line1'] ?? null,
                $address['line2'] ?? null,
                $address['city'] ?? null,
                $address['state'] ?? null,
                $address['postal_code'] ?? null,
                $address['country'] ?? null,
            ]
        ), static fn (string $part): bool => $part !== ''));
    }
}
