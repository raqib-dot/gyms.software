<?php

declare(strict_types=1);

namespace App\Services\Offline;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\Setting;
use App\Services\PackageAddonConfigService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * What the gym pays for, as the gym's server last told the PC in the gym.
 *
 * Packages, networks and add-ons are not mirrored, and the PC cannot ask the
 * admin node. So on a hub every feature check (classes, QR, fingerprint,
 * RFID, PIN, POS) used to find no package and say no, which switched the
 * kiosks off exactly when the hub was the only thing serving them.
 *
 * The server sends its answer with every pull: the package it resolves for
 * the gym (network and add-on rules already applied) and the add-ons the gym
 * has on. The hub keeps the last answer and Gym reads it in place of its own
 * package lookup, so every rule built on top runs the same code as the server.
 * The plan's dates and status come from the gym row, which is mirrored, so a
 * trial that ends during an outage still ends on time.
 *
 * With no answer on record, or one for another gym, the hub has no package
 * and kiosk features stay off. Guessing would let a gym use what it has not
 * paid for.
 */
class OfflineEntitlements
{
    /**
     * Where the hub keeps the last answer. The server never has this key, so
     * the settings mirror never writes over it.
     */
    public const SETTING_KEY = 'offline.hub.entitlements';

    // ─────────────────────────────────────────────────────────────────────
    // On the gym's server
    // ─────────────────────────────────────────────────────────────────────

    /**
     * The gym's package and add-ons as this server sees them right now.
     *
     * A gym this server does not have gets "no package", so a hub that
     * outlived its gym stops unlocking anything.
     *
     * @return array{gym_id: int, package: ?array<string, mixed>, addons: array<int, array{key: string, quantity: int, grants_feature: ?string}>}
     */
    public function snapshot(int $gymId): array
    {
        $gym = Gym::query()->find($gymId);

        if (! $gym instanceof Gym) {
            return ['gym_id' => $gymId, 'package' => null, 'addons' => []];
        }

        $package = $gym->effectiveGymPackage();

        return [
            'gym_id' => (int) $gym->id,
            'package' => $package instanceof GymPackage ? $this->packageToWire($package) : null,
            'addons' => $this->addonsToWire($gym),
        ];
    }

    /**
     * Only what the feature and kiosk rules read. Prices in other currencies
     * and Stripe ids stay on the server: the PC never bills anybody.
     *
     * @return array<string, mixed>
     */
    private function packageToWire(GymPackage $package): array
    {
        return [
            'id' => (int) $package->id,
            'code' => (string) $package->code,
            'name' => (string) $package->name,
            'is_active' => (bool) $package->is_active,
            'is_public' => (bool) $package->is_public,
            'currency' => (string) $package->currency,
            'price' => (float) $package->price,
            'billing_period' => (string) $package->billing_period,
            'features' => is_array($package->features) ? $package->features : [],
            'limits' => is_array($package->limits) ? $package->limits : [],
        ];
    }

    /**
     * Active add-ons, each with the feature it unlocks. The hub's own copy of
     * the add-on catalogue is only the built-in list, so what an add-on
     * unlocks has to come from here.
     *
     * @return array<int, array{key: string, quantity: int, grants_feature: ?string}>
     */
    private function addonsToWire(Gym $gym): array
    {
        if (! GymPackageAddon::storageReady()) {
            return [];
        }

        $config = app(PackageAddonConfigService::class);

        return $gym->packageAddons()
            ->where('status', 'active')
            ->where('quantity', '>', 0)
            ->get()
            ->map(fn (GymPackageAddon $addon): array => [
                'key' => (string) $addon->key,
                'quantity' => (int) $addon->quantity,
                'grants_feature' => $config->grantedFeature((string) $addon->key),
            ])
            ->values()
            ->all();
    }

    // ─────────────────────────────────────────────────────────────────────
    // On the hub
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Keep what the server said.
     *
     * Anything that is not a readable answer for this hub's gym is kept as
     * "no package". The server only leaves the answer out when it could not
     * work one out, and then the hub keeps the last one; that case never
     * reaches here.
     */
    public function store(int $gymId, mixed $snapshot): void
    {
        $clean = [
            'gym_id' => $gymId,
            'package' => null,
            'addons' => [],
        ];

        if (is_array($snapshot) && (int) ($snapshot['gym_id'] ?? 0) === $gymId) {
            $clean['package'] = $this->cleanPackage($snapshot['package'] ?? null);
            $clean['addons'] = $this->cleanAddons($snapshot['addons'] ?? null);
        }

        // Pulls run every minute and the answer rarely changes.
        if ($this->read() === $clean) {
            return;
        }

        Setting::set(self::SETTING_KEY, $clean, 'json');

        Log::info('Offline hub stored what the gym pays for', [
            'gym_id' => $gymId,
            'package' => $clean['package']['code'] ?? null,
            'addons' => array_column($clean['addons'], 'key'),
        ]);
    }

    /** The gym's package as the server last described it, or null. */
    public function package(Gym $gym): ?GymPackage
    {
        $payload = $this->storedFor($gym)['package'] ?? null;

        if (! is_array($payload)) {
            return null;
        }

        // Never saved. It stands in for a row this PC does not have.
        $package = new GymPackage();
        $package->forceFill($payload);

        return $package;
    }

    /**
     * The gym's active add-ons, keyed by add-on key, in the shape
     * Gym::activePackageAddon() hands out.
     *
     * @return Collection<string, GymPackageAddon>
     */
    public function activeAddons(Gym $gym): Collection
    {
        return collect($this->storedFor($gym)['addons'] ?? [])
            ->map(function (array $row) use ($gym): GymPackageAddon {
                $addon = new GymPackageAddon();
                $addon->forceFill([
                    'gym_id' => (int) $gym->id,
                    'key' => $row['key'],
                    'status' => 'active',
                    'quantity' => $row['quantity'],
                ]);

                return $addon;
            })
            ->keyBy('key');
    }

    /**
     * The gym's add-ons that unlock this feature, by what the server says
     * each one unlocks.
     *
     * @return array<int, string>
     */
    public function addonKeysGrantingFeature(Gym $gym, string $feature): array
    {
        $feature = PackageAddonConfigService::canonicalFeatureKey($feature);

        if ($feature === '') {
            return [];
        }

        $keys = [];

        foreach ($this->storedFor($gym)['addons'] ?? [] as $row) {
            $grants = PackageAddonConfigService::canonicalFeatureKey((string) ($row['grants_feature'] ?? ''));

            if ($grants === $feature) {
                $keys[] = $row['key'];
            }
        }

        return $keys;
    }

    /** @return array<string, mixed> */
    private function storedFor(Gym $gym): array
    {
        $stored = $this->read();

        if ($stored === null || (int) ($stored['gym_id'] ?? 0) !== (int) $gym->id) {
            return [];
        }

        return $stored;
    }

    /** @return array<string, mixed>|null */
    private function read(): ?array
    {
        try {
            $value = Setting::get(self::SETTING_KEY);
        } catch (\Throwable) {
            return null;
        }

        return is_array($value) ? $value : null;
    }

    /** @return array<string, mixed>|null */
    private function cleanPackage(mixed $package): ?array
    {
        if (! is_array($package) || ! is_numeric($package['id'] ?? null) || (int) $package['id'] <= 0) {
            return null;
        }

        return [
            'id' => (int) $package['id'],
            'code' => (string) ($package['code'] ?? ''),
            'name' => (string) ($package['name'] ?? ''),
            'is_active' => (bool) ($package['is_active'] ?? false),
            'is_public' => (bool) ($package['is_public'] ?? false),
            'currency' => (string) ($package['currency'] ?? ''),
            'price' => is_numeric($package['price'] ?? null) ? (float) $package['price'] : 0.0,
            'billing_period' => (string) ($package['billing_period'] ?? 'monthly'),
            'features' => is_array($package['features'] ?? null) ? $package['features'] : [],
            'limits' => is_array($package['limits'] ?? null) ? $package['limits'] : [],
        ];
    }

    /** @return array<int, array{key: string, quantity: int, grants_feature: ?string}> */
    private function cleanAddons(mixed $addons): array
    {
        if (! is_array($addons)) {
            return [];
        }

        $clean = [];

        foreach ($addons as $row) {
            $key = is_array($row) && is_string($row['key'] ?? null) ? trim($row['key']) : '';
            $quantity = is_array($row) && is_numeric($row['quantity'] ?? null) ? (int) $row['quantity'] : 0;

            if ($key === '' || $quantity <= 0) {
                continue;
            }

            $grants = is_string($row['grants_feature'] ?? null) ? trim($row['grants_feature']) : '';

            $clean[] = [
                'key' => $key,
                'quantity' => $quantity,
                'grants_feature' => $grants !== '' ? $grants : null,
            ];
        }

        return $clean;
    }
}
