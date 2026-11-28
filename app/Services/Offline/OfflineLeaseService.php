<?php

declare(strict_types=1);

namespace App\Services\Offline;

use App\Models\OfflineLease;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Only one classes kiosk books while the gym is offline.
 *
 * Check-in, check-out and the till have no such limit: they all write to one
 * MySQL on this PC, which serialises them exactly as the cloud would. Booking
 * is different because capacity is finite. Two tablets both holding the last
 * place in a spin class is not a sync problem — it is two members who both
 * think they are going.
 *
 * So one classes kiosk holds the lease and books; a second is told it is held
 * and refuses to book offline, rather than quietly overselling and leaving
 * somebody to be turned away at the door.
 *
 * The lease lapses on its own. A tablet unplugged mid-shift would otherwise
 * lock the gym out of offline booking until somebody noticed, which is a worse
 * failure than the one the lease exists to prevent.
 */
class OfflineLeaseService
{
    public function __construct(
        private readonly OfflineMode $mode,
    ) {}

    /**
     * Take the lease, or renew it if we already hold it.
     *
     * @return array{granted: bool, holder: ?string, expires_in: int}
     */
    public function acquire(
        string $leaseKey,
        string $token,
        ?string $device = null,
        ?string $label = null,
    ): array {
        $gymId = $this->mode->gymId();

        if ($gymId === null) {
            // Not a hub, or not activated. Nothing to hold a lease against,
            // and the kiosk is talking to the cloud anyway.
            return ['granted' => true, 'holder' => null, 'expires_in' => 0];
        }

        $ttl = max(30, (int) config('offline.leases.classes_booking_ttl', 120));

        return DB::transaction(function () use ($gymId, $leaseKey, $token, $device, $label, $ttl): array {
            $lease = OfflineLease::query()
                ->where('gym_id', $gymId)
                ->where('lease_key', $leaseKey)
                ->lockForUpdate()
                ->first();

            if ($lease instanceof OfflineLease && $lease->isHeldByAnother($token, $device)) {
                return [
                    'granted' => false,
                    'holder' => $lease->holder_label ?? $lease->holder_token,
                    'expires_in' => $lease->secondsRemaining(),
                ];
            }

            $attributes = [
                'holder_token' => mb_substr($token, 0, 64),
                'holder_device' => $device === null ? null : mb_substr($device, 0, 64),
                'holder_label' => $label,
                'renewed_at' => now(),
                'expires_at' => now()->addSeconds($ttl),
            ];

            if ($lease instanceof OfflineLease) {
                $lease->forceFill($attributes)->save();
            } else {
                try {
                    OfflineLease::query()->create($attributes + [
                        'gym_id' => $gymId,
                        'lease_key' => $leaseKey,
                        'acquired_at' => now(),
                    ]);
                } catch (QueryException) {
                    // Somebody won the race between the read and the write.
                    // The unique index is what actually enforces this; the
                    // lock above only makes the common case cheap.
                    return ['granted' => false, 'holder' => null, 'expires_in' => $ttl];
                }
            }

            return ['granted' => true, 'holder' => $label ?? $token, 'expires_in' => $ttl];
        });
    }

    /**
     * Give it up.
     *
     * Only the holder may, so a second kiosk cannot release a lease out from
     * under the one that is using it.
     */
    public function release(string $leaseKey, string $token, ?string $device = null): void
    {
        $gymId = $this->mode->gymId();

        if ($gymId === null) {
            return;
        }

        $lease = OfflineLease::query()
            ->where('gym_id', $gymId)
            ->where('lease_key', $leaseKey)
            ->first();

        if ($lease instanceof OfflineLease && ! $lease->isHeldByAnother($token, $device)) {
            $lease->delete();
        }
    }

    /**
     * May this kiosk book offline right now?
     *
     * Asked on the booking itself, not only when the screen opens. A tablet
     * that held the lease an hour ago and has been asleep since must not be
     * able to book on the strength of that.
     */
    public function holds(string $leaseKey, string $token, ?string $device = null): bool
    {
        $gymId = $this->mode->gymId();

        if ($gymId === null) {
            return true;
        }

        $lease = OfflineLease::query()
            ->where('gym_id', $gymId)
            ->where('lease_key', $leaseKey)
            ->first();

        if (! $lease instanceof OfflineLease || $lease->hasExpired()) {
            return false;
        }

        return ! $lease->isHeldByAnother($token, $device);
    }
}
