<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StripePaymentFailure extends Model
{
    use HasFactory;

    protected $fillable = [
        'gym_id',
        'stripe_event_id',
        'stripe_invoice_id',
        'stripe_subscription_id',
        'stripe_customer_id',
        'amount_due_minor',
        'currency',
        'failure_code',
        'failure_message',
        'payment_method_reference',
        'occurred_at',
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'amount_due_minor' => 'integer',
            'occurred_at' => 'datetime',
            'payload' => 'array',
        ];
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }
}

