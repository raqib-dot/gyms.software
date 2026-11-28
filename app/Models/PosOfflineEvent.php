<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing a till did while it was offline, and what came of it.
 *
 * `event_id` is generated on the device and is unique per gym. A flush that
 * arrives twice — the till sent it, the reply was lost, the till sent it again
 * — matches the existing row and is answered 'duplicate' rather than ringing
 * the sale up a second time. The row must be written before any other work the
 * event triggers, or a later failure lets a retry through as a new event.
 */
class PosOfflineEvent extends Model
{
    use BelongsToGym, HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_DUPLICATE = 'duplicate';

    public const STATUS_CONFLICT = 'conflict';

    public const STATUS_ERROR = 'error';

    /** The ack words the till understands. Anything else parks the event. */
    public const ACK_STATUSES = [
        self::STATUS_APPLIED,
        self::STATUS_DUPLICATE,
        self::STATUS_CONFLICT,
        self::STATUS_ERROR,
    ];

    protected $fillable = [
        'gym_id',
        'pos_register_id',
        'pos_offline_device_id',
        'event_id',
        'device_id',
        'sequence_no',
        'event_type',
        'payload',
        'status',
        'error',
        'transaction_id',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'sequence_no' => 'integer',
            'processed_at' => 'datetime',
        ];
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function register(): BelongsTo
    {
        return $this->belongsTo(PosRegister::class, 'pos_register_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(PosOfflineDevice::class, 'pos_offline_device_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
