<?php

namespace App\Services;

use App\Models\GymPackage;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class GymPackageCatalogService
{
    public function __construct(
        private readonly ServerConnector $serverConnector,
    ) {
    }

    /**
     * @return Collection<int, GymPackage>
     */
    public function publicPackages(): Collection
    {
        if ($this->shouldUseLocalCatalog()) {
            return GymPackage::query()
                ->active()
                ->where('is_public', true)
                ->orderBy('display_order')
                ->orderBy('name')
                ->get();
        }

        $response = $this->serverConnector
            ->toAdmin()
            ->timeout(15)
            ->get('/api/internal/packages/public');

        if (!$response->successful() || !(bool) $response->json('success')) {
            $message = (string) ($response->json('message') ?? 'unknown error');
            throw new RuntimeException("Failed to load package catalog from main Gyms.Software: {$message}");
        }

        $payload = $response->json('packages');
        if (!is_array($payload)) {
            return collect();
        }

        return collect($payload)
            ->map(fn ($row) => is_array($row) ? $this->hydratePackage($row) : null)
            ->filter(fn ($pkg) => $pkg instanceof GymPackage)
            ->values();
    }

    public function findPublicPackageById(int $packageId): ?GymPackage
    {
        if ($packageId <= 0) {
            return null;
        }

        if ($this->shouldUseLocalCatalog()) {
            return GymPackage::query()
                ->active()
                ->where('is_public', true)
                ->find($packageId);
        }

        $response = $this->serverConnector
            ->toAdmin()
            ->timeout(15)
            ->get('/api/internal/packages/public/' . $packageId);

        if ($response->status() === 404) {
            return null;
        }

        if (!$response->successful() || !(bool) $response->json('success')) {
            $message = (string) ($response->json('message') ?? 'unknown error');
            throw new RuntimeException("Failed to load package from main Gyms.Software: {$message}");
        }

        $payload = $response->json('package');
        if (!is_array($payload)) {
            return null;
        }

        return $this->hydratePackage($payload);
    }

    /**
     * Seconds a client node keeps the admin node's answer for a package. Every
     * gated request resolves the gym's package, so without this a client node
     * makes several admin round-trips per page view.
     */
    public const CLIENT_CACHE_TTL_SECONDS = 120;

    public function findPackageById(int $packageId): ?GymPackage
    {
        if ($packageId <= 0) {
            return null;
        }

        if ($this->shouldUseLocalCatalog()) {
            return GymPackage::query()->find($packageId);
        }

        $cacheKey = self::clientCacheKey($packageId);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $this->hydratePackage($cached);
        }

        try {
            $payload = $this->fetchPackagePayloadFromAdmin($packageId);
        } catch (\Throwable $e) {
            // The admin node is unreachable or erroring. Client nodes mirror
            // gym_packages locally, so serve the mirrored row rather than
            // making every feature gate on this node fail closed.
            $local = GymPackage::query()->find($packageId);
            if ($local instanceof GymPackage) {
                Log::warning('Package catalog unavailable; using the locally mirrored package', [
                    'package_id' => $packageId,
                    'message' => $e->getMessage(),
                ]);

                return $local;
            }

            throw $e;
        }

        if ($payload === null) {
            return null;
        }

        Cache::put($cacheKey, $payload, self::CLIENT_CACHE_TTL_SECONDS);

        return $this->hydratePackage($payload);
    }

    public static function clientCacheKey(int $packageId): string
    {
        return 'cluster.package_catalog.package.'.$packageId;
    }

    /**
     * @return array<string, mixed>|null Null when the admin node has no such package.
     */
    private function fetchPackagePayloadFromAdmin(int $packageId): ?array
    {
        $response = $this->serverConnector
            ->toAdmin()
            ->timeout(15)
            ->get('/api/internal/packages/' . $packageId);

        if ($response->status() === 404) {
            return null;
        }

        if (!$response->successful() || !(bool) $response->json('success')) {
            $message = (string) ($response->json('message') ?? 'unknown error');
            throw new RuntimeException("Failed to load package from main Gyms.Software: {$message}");
        }

        $payload = $response->json('package');

        return is_array($payload) ? $payload : null;
    }

    private function shouldUseLocalCatalog(): bool
    {
        return (string) config('cluster.node_role', 'admin') === 'admin';
    }

    private function hydratePackage(array $payload): ?GymPackage
    {
        if (!isset($payload['id']) || !is_numeric($payload['id'])) {
            return null;
        }

        $package = new GymPackage();
        $package->forceFill([
            'id' => (int) $payload['id'],
            'code' => (string) ($payload['code'] ?? ''),
            'name' => (string) ($payload['name'] ?? ''),
            'description' => (string) ($payload['description'] ?? ''),
            'display_order' => isset($payload['display_order']) ? (int) $payload['display_order'] : 0,
            'is_active' => (bool) ($payload['is_active'] ?? false),
            'is_public' => (bool) ($payload['is_public'] ?? false),
            'currency' => (string) ($payload['currency'] ?? PlatformCurrency::DEFAULT),
            'price' => (float) ($payload['price'] ?? 0),
            'billing_period' => (string) ($payload['billing_period'] ?? 'monthly'),
            'stripe_price_id' => (string) ($payload['stripe_price_id'] ?? ''),
            'annual_price' => is_numeric($payload['annual_price'] ?? null) ? (float) $payload['annual_price'] : null,
            'annual_stripe_price_id' => (string) ($payload['annual_stripe_price_id'] ?? '') ?: null,
            'prices' => GymPackage::normalizePrices($payload['prices'] ?? [], (string) ($payload['currency'] ?? PlatformCurrency::DEFAULT)),
            'legacy_stripe_price_ids' => (array) ($payload['legacy_stripe_price_ids'] ?? []),
            'features' => is_array($payload['features'] ?? null) ? $payload['features'] : [],
            'limits' => is_array($payload['limits'] ?? null) ? $payload['limits'] : [],
        ]);

        return $package;
    }
}
