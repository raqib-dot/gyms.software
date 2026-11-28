<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A tablet or browser that has been serving a till, and how much it is still
 * holding that the server has not seen.
 */
class PosOfflineDevice extends Model
{
    use BelongsToGym, HasFactory;

    public const STATUS_IDLE = 'idle';

    public const STATUS_SYNCING = 'syncing';

    public const STATUS_BEHIND = 'behind';

    public const STATUS_ERROR = 'error';

    protected $fillable = [
        'gym_id',
        'pos_register_id',
        'client_id',
        'device_id',
        'label',
        'last_seen_at',
        'pending_outbox_count',
        'sync_status',
    ];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'pending_outbox_count' => 'integer',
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

    /** @return HasMany<PosOfflineEvent> */
    public function events(): HasMany
    {
        return $this->hasMany(PosOfflineEvent::class, 'pos_offline_device_id');
    }
}
