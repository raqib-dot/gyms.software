<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A PC in a gym that is allowed to keep the kiosks running without us.
 *
 * This row lives on the cloud node. It is the register of which machines may
 * pull a gym's members down and push a gym's takings back up, and it is the
 * only thing standing between a stolen token and a copy of the membership
 * list — so `status` is checked on every request, not just at activation.
 *
 * The token is stored hashed. The plaintext is shown once, when the hub is
 * activated, and after that only the hub has it. There is no way to read it
 * back; a lost token means activating again.
 */
class OfflineHub extends Model
{
    use BelongsToGym, HasFactory;

    /** Syncing normally. */
    public const STATUS_ACTIVE = 'active';

    /** Switched off by the owner. Pushes are refused, the mirror stops. */
    public const STATUS_DISABLED = 'disabled';

    /** Token is dead. The PC must be activated again to come back. */
    public const STATUS_REVOKED = 'revoked';

    /**
     * How long a hub may be quiet before the owner's page stops calling it
     * connected. Two minutes is four missed pushes at the default interval —
     * long enough not to flicker on one slow request, short enough that a
     * gym notices before the day's takings are stuck on a PC.
     */
    public const STALE_AFTER_SECONDS = 120;

    protected $fillable = [
        'gym_id',
        'uuid',
        'token_hash',
        'label',
        'lan_url',
        'status',
        'app_version',
        'activated_at',
        'last_seen_at',
        'last_pull_at',
        'last_push_at',
        'pending_events',
    ];

    /**
     * The hash never leaves this object. Nothing renders a hub without
     * hitting this, so hiding it here is cheaper than remembering to.
     */
    protected $hidden = [
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'activated_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_pull_at' => 'datetime',
            'last_push_at' => 'datetime',
            'pending_events' => 'integer',
        ];
    }

    /**
     * Hubs are stored in the central DB even in multi_db mode: a hub signs in
     * by uuid before any gym is known, so there is no gym database to look in.
     */
    protected function usesTenantConnection(): bool
    {
        return false;
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(OfflineHubEvent::class);
    }

    /** May this hub sync right now? */
    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * Have we heard from it lately?
     *
     * A hub that has never called is not stale, it is new — the difference
     * matters on the owner's page, where "never connected" and "stopped
     * connecting" want different advice.
     */
    public function isStale(): bool
    {
        if (! $this->last_seen_at instanceof Carbon) {
            return false;
        }

        return $this->last_seen_at->lt(now()->subSeconds(self::STALE_AFTER_SECONDS));
    }

    public function hasEverConnected(): bool
    {
        return $this->last_seen_at instanceof Carbon;
    }

    /**
     * One word for the owner's page.
     *
     * 'waiting'      activated, never called home
     * 'connected'    talking to us
     * 'not-syncing'  activated and has called before, but not lately
     * 'disabled' / 'revoked'  the owner's own doing
     */
    public function connectionState(): string
    {
        if (! $this->isActive()) {
            return $this->status;
        }

        if (! $this->hasEverConnected()) {
            return 'waiting';
        }

        return $this->isStale() ? 'not-syncing' : 'connected';
    }

    public function scopeActive($query)
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }
}
