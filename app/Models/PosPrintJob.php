<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A receipt waiting to come out of a printer.
 */
class PosPrintJob extends Model
{
    use BelongsToGym, HasFactory;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PRINTING = 'printing';

    public const STATUS_PRINTED = 'printed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_QUEUED,
        self::STATUS_PRINTING,
        self::STATUS_PRINTED,
        self::STATUS_FAILED,
        self::STATUS_CANCELLED,
    ];

    /** Stop retrying after this many goes and leave it for a person. */
    public const MAX_ATTEMPTS = 3;

    protected $fillable = [
        'gym_id',
        'transaction_id',
        'pos_printer_id',
        'created_by_user_id',
        'status',
        'attempts',
        'payload',
        'error',
        'client_ref',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
        ];
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function printer(): BelongsTo
    {
        return $this->belongsTo(PosPrinter::class, 'pos_printer_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function scopeQueued(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_QUEUED);
    }

    public function canRetry(): bool
    {
        return $this->status === self::STATUS_FAILED && $this->attempts < self::MAX_ATTEMPTS;
    }
}
