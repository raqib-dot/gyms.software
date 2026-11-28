<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One open browser tab holding one till.
 *
 * Not the shift — see PosRegisterSession for that. This row exists so a second
 * tab opening the same till can say who already has it and offer to take over.
 */
class PosRegisterActiveSession extends Model
{
    use BelongsToGym, HasFactory;

    /** A tab that has not checked in for this long has gone. */
    public const STALE_AFTER_SECONDS = 90;

    protected $fillable = [
        'gym_id',
        'pos_register_id',
        'session_instance_id',
        'device_id',
        'user_id',
        'user_name',
        'user_agent',
        'ip_address',
        'mode',
        'claimed_at',
        'last_heartbeat_at',
        'terminated_at',
        'terminated_reason',
        'terminated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'claimed_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'terminated_at' => 'datetime',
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function terminatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'terminated_by_user_id');
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query
            ->whereNull('terminated_at')
            ->where('last_heartbeat_at', '>=', now()->subSeconds(self::STALE_AFTER_SECONDS));
    }

    public function isLive(): bool
    {
        if ($this->terminated_at !== null) {
            return false;
        }

        return $this->last_heartbeat_at !== null
            && $this->last_heartbeat_at->gte(now()->subSeconds(self::STALE_AFTER_SECONDS));
    }

    /**
     * End this tab's hold on the till. A terminated row never comes back — the
     * tab that lost it has to claim again with a new session_instance_id.
     */
    public function terminate(string $reason, ?int $byUserId = null): void
    {
        $this->forceFill([
            'terminated_at' => now(),
            'terminated_reason' => $reason,
            'terminated_by_user_id' => $byUserId,
        ])->save();
    }
}
