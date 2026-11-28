<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PaymentWebhookReceipt extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'reconciliation_data' => 'array',
            'attempts' => 'integer',
            'processed_at' => 'datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function isFinal(): bool
    {
        return in_array($this->status, ['processed', 'needs_review'], true);
    }
}
