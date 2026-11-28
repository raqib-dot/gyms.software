<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailSuppression extends Model
{
    protected $fillable = [
        'email',
        'reason',
        'source',
        'provider_message_id',
        'metadata',
        'suppressed_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'suppressed_at' => 'datetime',
        ];
    }

    public const REASON_BOUNCE = 'bounce';
    public const REASON_COMPLAINT = 'complaint';
    public const REASON_UNSUBSCRIBE = 'unsubscribe';
    public const REASON_MANUAL = 'manual';
}
