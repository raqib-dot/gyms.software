<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing that happened in a gym while the line was down, and what came of it.
 *
 * `event_id` is generated on the hub and is unique per gym. A push that arrives
 * twice — the hub sent it, the reply was lost, the hub sent it again — matches
 * the existing row and is answered 'duplicate' rather than taking the money a
 * second time. The row must be written before any other work the event
 * triggers, or a later failure lets a retry through as a new event.
 *
 * Same four ack words as PosOfflineEvent, because the hub acts on them the same
 * way and two vocabularies for one idea is how they drift apart.
 */
class OfflineHubEvent extends Model
{
    use BelongsToGym, HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_DUPLICATE = 'duplicate';

    public const STATUS_CONFLICT = 'conflict';

    public const STATUS_ERROR = 'error';

    /** The ack words the hub understands. Anything else parks the event. */
    public const ACK_STATUSES = [
        self::STATUS_APPLIED,
        self::STATUS_DUPLICATE,
        self::STATUS_CONFLICT,
        self::STATUS_ERROR,
    ];

    /**
     * What a hub can tell us about.
     *
     * A type not in this list is still accepted and acked, so a hub on an
     * older build cannot wedge everything queued behind the one item this
     * server has never heard of.
     */
    public const TYPE_CHECK_IN = 'check_in.recorded';

    public const TYPE_CHECK_OUT = 'check_out.recorded';

    public const TYPE_CLASS_BOOKED = 'class.booked';

    public const TYPE_CLASS_CANCELLED = 'class.cancelled';

    public const TYPE_MEMBER_REGISTERED = 'member.registered';

    public const TYPE_MEMBERSHIP_STARTED = 'membership.started';

    public const TYPE_SALE = 'pos.sale';

    public const TYPE_PAYMENT = 'payment.taken';

    public const TYPE_WEBCAM_CAPTURE = 'webcam.capture';

    public const TYPE_TURNSTILE_EVENT = 'turnstile.event';

    public const TYPE_PASS_USAGE = 'pass.used';

    protected $fillable = [
        'gym_id',
        'offline_hub_id',
        'event_id',
        'sequence_no',
        'event_type',
        'stream_key',
        'payload',
        'status',
        'error',
        'result_type',
        'result_id',
        'occurred_at',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'sequence_no' => 'integer',
            'result_id' => 'integer',
            'occurred_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    /**
     * Kept in the central DB beside offline_hubs even in multi_db mode, so the
     * claim row is locked by the same connection that DB::transaction opens.
     */
    protected function usesTenantConnection(): bool
    {
        return false;
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function hub(): BelongsTo
    {
        return $this->belongsTo(OfflineHub::class, 'offline_hub_id');
    }

    /** Did this event finish, one way or another? */
    public function isSettled(): bool
    {
        return in_array($this->status, self::ACK_STATUSES, true);
    }

    /**
     * Events the gym should be told about: the ones that will never work and
     * were dropped. An 'error' is ours to retry and says nothing yet.
     */
    public function scopeRejected($query)
    {
        return $query->where('status', self::STATUS_CONFLICT);
    }
}
