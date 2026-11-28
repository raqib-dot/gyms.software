<?php

declare(strict_types=1);

namespace App\Services\Offline;

use App\Models\OfflineCursor;
use Illuminate\Support\Carbon;

/**
 * Has the PC in the gym lost the gym's server?
 *
 * The PC cannot see the internet, only whether its own syncing is getting
 * through. Every fetch that works stamps the table it fetched, even when
 * nothing had changed, so the newest of those stamps is the last time the
 * server demonstrably answered. Sync runs every minute; a few missed in a row
 * means the line is down rather than one request having been unlucky.
 *
 * Always false on a cloud node, and on a PC that has not been connected to a
 * gym yet — neither has a server to have lost.
 */
class OfflineCloudContact
{
    public function __construct(
        private readonly OfflineMode $mode,
    ) {}

    /** When the gym's server last answered this PC. Null when it never has. */
    public function lastContactAt(): ?Carbon
    {
        $gymId = $this->mode->gymId();

        if ($gymId === null) {
            return null;
        }

        $latest = OfflineCursor::query()->where('gym_id', $gymId)->max('last_pulled_at');

        return $latest === null ? null : Carbon::parse($latest);
    }

    public function isCutOff(): bool
    {
        if (! $this->mode->isActivated()) {
            return false;
        }

        $last = $this->lastContactAt();

        if ($last === null) {
            // Connected to a gym but never fetched anything. There is no copy
            // of the gym here to be working from, so there is nothing to
            // protect yet.
            return false;
        }

        $after = max(60, (int) config('offline.sync.cut_off_after', 180));

        return $last->lt(now()->subSeconds($after));
    }
}
