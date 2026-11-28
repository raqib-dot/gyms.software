<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The one-kiosk rule, written down.
 *
 * Only one classes kiosk may book while the gym is offline, so two tablets
 * cannot sell the last place in a class between them. The kiosk that gets there
 * first holds `classes.booking` for the gym and renews it while it is on
 * screen; a second classes kiosk asking is told the lease is held and refuses
 * to book offline rather than quietly overselling.
 *
 * The lease expires on its own. A tablet that is unplugged mid-shift would
 * otherwise lock the gym out of offline booking until somebody noticed, which
 * is a worse failure than the one the lease exists to prevent.
 */
class OfflineLease extends Model
{
    use HasFactory;

    protected $table = 'offline_leases';

    /** Booking a class while offline. The only lease there is today. */
    public const KEY_CLASSES_BOOKING = 'classes.booking';

    protected $fillable = [
        'gym_id',
        'lease_key',
        'holder_token',
        'holder_device',
        'holder_label',
        'acquired_at',
        'renewed_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'acquired_at' => 'datetime',
            'renewed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** Has this lapsed? A lease with no expiry is treated as lapsed, not held. */
    public function hasExpired(): bool
    {
        if (! $this->expires_at instanceof Carbon) {
            return true;
        }

        return $this->expires_at->isPast();
    }

    /** Is this lease being held right now by somebody other than the caller? */
    public function isHeldByAnother(string $token, ?string $device = null): bool
    {
        if ($this->hasExpired()) {
            return false;
        }

        if ($this->holder_token !== $token) {
            return true;
        }

        // Same terminal token on two tablets is the case the device id exists
        // for. Only treat it as another holder when we actually know both.
        $holderDevice = (string) ($this->holder_device ?? '');
        $device = (string) ($device ?? '');

        return $holderDevice !== '' && $device !== '' && $holderDevice !== $device;
    }

    /** Seconds left, floored at zero, for the kiosk to schedule its renewal. */
    public function secondsRemaining(): int
    {
        if (! $this->expires_at instanceof Carbon) {
            return 0;
        }

        // Carbon 3 answers in fractions of a second. Rounded up, so a kiosk
        // told "0" can rely on the hold really having lapsed.
        return max(0, (int) ceil(now()->diffInSeconds($this->expires_at, false)));
    }

    public function scopeLive($query)
    {
        return $query->where('expires_at', '>', now());
    }
}
