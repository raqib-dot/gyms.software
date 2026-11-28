<?php

declare(strict_types=1);

namespace App\Services\Offline;

use App\Models\Gym;

/**
 * Which of the two things this install is.
 *
 * The same code runs on a gym's cloud node and on the PC in the gym. Almost
 * nothing needs to care, but the handful of places that do should all ask the
 * same question the same way rather than each reading config and each deciding
 * for itself what a missing value means.
 *
 * A node with nothing configured is a cloud node that has never heard of a hub.
 * That is every install that exists today, and it must stay that way: this
 * feature does not switch itself on.
 */
class OfflineMode
{
    public const ROLE_CLOUD = 'cloud';

    public const ROLE_HUB = 'hub';

    public function role(): string
    {
        return ((string) config('offline.role', self::ROLE_CLOUD)) === self::ROLE_HUB
            ? self::ROLE_HUB
            : self::ROLE_CLOUD;
    }

    public function isHub(): bool
    {
        return $this->role() === self::ROLE_HUB;
    }

    public function isCloud(): bool
    {
        return ! $this->isHub();
    }

    /**
     * A hub that has been activated: it knows who it is, who it belongs to and
     * where to call.
     *
     * A hub missing any of those has been installed but never connected, which
     * is a real state — the PC is sitting there with an empty database — and
     * the commands need to say so rather than half-running.
     */
    public function isActivated(): bool
    {
        return $this->isHub()
            && $this->hubUuid() !== null
            && $this->hubToken() !== null
            && $this->gymId() !== null
            && $this->cloudUrl() !== null;
    }

    public function hubUuid(): ?string
    {
        return $this->nonEmpty(config('offline.hub.uuid'));
    }

    public function hubToken(): ?string
    {
        return $this->nonEmpty(config('offline.hub.token'));
    }

    public function gymId(): ?int
    {
        $gymId = config('offline.hub.gym_id');

        return is_numeric($gymId) && (int) $gymId > 0 ? (int) $gymId : null;
    }

    /** The gym this hub is a copy of. Null on a cloud node, or before activation. */
    public function gym(): ?Gym
    {
        $gymId = $this->gymId();

        return $gymId === null ? null : Gym::query()->find($gymId);
    }

    public function cloudUrl(): ?string
    {
        $url = $this->nonEmpty(config('offline.hub.cloud_url'));

        return $url === null ? null : rtrim($url, '/');
    }

    /**
     * What a tablet should call this PC.
     *
     * Loopback is the one answer that is always wrong here: it is what a
     * development machine has in .env by default, and a kiosk handed
     * 127.0.0.1 would talk to itself and quietly never reach the hub. Treat it
     * as not configured.
     */
    public function lanUrl(): ?string
    {
        $url = $this->nonEmpty(config('offline.hub.lan_url'));

        if ($url === null) {
            return null;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($host === 'localhost' || $host === '127.0.0.1' || $host === '::1' || $host === '[::1]') {
            return null;
        }

        return rtrim($url, '/');
    }

    public function label(): ?string
    {
        return $this->nonEmpty(config('offline.hub.label'));
    }

    private function nonEmpty(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
