<?php

namespace App\Services;

use App\Support\Geo\Countries;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Every Vultr location a gym's server can be launched in, with coordinates so
 * they can be ranked by distance from the gym.
 *
 * The shipped list is the full public Vultr map. When a Vultr account is
 * configured the live /regions catalogue is merged in (cached), so a location
 * Vultr adds later still shows up — placed at its country's centre point until
 * the shipped list is updated.
 */
class VultrRegionCatalogService
{
    public const CACHE_KEY = 'vultr.regions.live';

    private const CACHE_TTL_SECONDS = 12 * 3600;

    private const FAILURE_RETRY_SECONDS = 600;

    /**
     * id => [city, country code, continent, latitude, longitude, cluster region label]
     *
     * The cluster region label matches the free-text `server_nodes.region`
     * values the tenant-placement code already understands (eu-west, us-east…).
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: float, 4: float, 5: string}>
     */
    private const REGIONS = [
        'ams' => ['Amsterdam', 'NL', 'Europe', 52.37, 4.90, 'eu-west'],
        'atl' => ['Atlanta', 'US', 'North America', 33.75, -84.39, 'us-east'],
        'blr' => ['Bangalore', 'IN', 'Asia', 12.97, 77.59, 'ap-south'],
        'bom' => ['Mumbai', 'IN', 'Asia', 19.08, 72.88, 'ap-south'],
        'cdg' => ['Paris', 'FR', 'Europe', 48.86, 2.35, 'eu-west'],
        'del' => ['Delhi NCR', 'IN', 'Asia', 28.61, 77.21, 'ap-south'],
        'dfw' => ['Dallas', 'US', 'North America', 32.78, -96.80, 'us-central'],
        'ewr' => ['New Jersey', 'US', 'North America', 40.73, -74.17, 'us-east'],
        'fra' => ['Frankfurt', 'DE', 'Europe', 50.11, 8.68, 'eu-central'],
        'hnl' => ['Honolulu', 'US', 'North America', 21.31, -157.86, 'us-west'],
        'icn' => ['Seoul', 'KR', 'Asia', 37.57, 126.98, 'ap-northeast'],
        'itm' => ['Osaka', 'JP', 'Asia', 34.69, 135.50, 'ap-northeast'],
        'jnb' => ['Johannesburg', 'ZA', 'Africa', -26.20, 28.05, 'af-south'],
        'lax' => ['Los Angeles', 'US', 'North America', 34.05, -118.24, 'us-west'],
        'lhr' => ['London', 'GB', 'Europe', 51.51, -0.13, 'eu-west'],
        'mad' => ['Madrid', 'ES', 'Europe', 40.42, -3.70, 'eu-west'],
        'man' => ['Manchester', 'GB', 'Europe', 53.48, -2.24, 'eu-west'],
        'mel' => ['Melbourne', 'AU', 'Australia', -37.81, 144.96, 'ap-southeast'],
        'mex' => ['Mexico City', 'MX', 'North America', 19.43, -99.13, 'na-south'],
        'mia' => ['Miami', 'US', 'North America', 25.76, -80.19, 'us-east'],
        'nrt' => ['Tokyo', 'JP', 'Asia', 35.68, 139.69, 'ap-northeast'],
        'ord' => ['Chicago', 'US', 'North America', 41.88, -87.63, 'us-central'],
        'sao' => ['São Paulo', 'BR', 'South America', -23.55, -46.63, 'sa-east'],
        'scl' => ['Santiago', 'CL', 'South America', -33.45, -70.67, 'sa-west'],
        'sea' => ['Seattle', 'US', 'North America', 47.61, -122.33, 'us-west'],
        'sgp' => ['Singapore', 'SG', 'Asia', 1.35, 103.82, 'ap-southeast'],
        'sjc' => ['Silicon Valley', 'US', 'North America', 37.34, -121.89, 'us-west'],
        'sto' => ['Stockholm', 'SE', 'Europe', 59.33, 18.07, 'eu-north'],
        'syd' => ['Sydney', 'AU', 'Australia', -33.87, 151.21, 'ap-southeast'],
        'tlv' => ['Tel Aviv', 'IL', 'Asia', 32.09, 34.78, 'me-west'],
        'waw' => ['Warsaw', 'PL', 'Europe', 52.23, 21.01, 'eu-central'],
        'yto' => ['Toronto', 'CA', 'North America', 43.65, -79.38, 'us-east'],
    ];

    public function __construct(
        private readonly ServerNodeLaunchConfigService $launchConfig,
        private readonly VultrApiClient $vultr,
    ) {
    }

    /**
     * The shipped list only — no network, no cache.
     *
     * @return array<int, array{id: string, city: string, country: string, country_name: string, continent: string, lat: float, lng: float, cluster_region: string}>
     */
    public static function shipped(): array
    {
        $rows = [];
        foreach (self::REGIONS as $id => [$city, $country, $continent, $lat, $lng, $clusterRegion]) {
            $rows[] = [
                'id' => $id,
                'city' => $city,
                'country' => $country,
                'country_name' => Countries::name($country) ?? $country,
                'continent' => $continent,
                'lat' => $lat,
                'lng' => $lng,
                'cluster_region' => $clusterRegion,
            ];
        }

        return $rows;
    }

    /**
     * Shipped list merged with whatever Vultr reports live (when an account
     * token is configured). Failures fall back to the shipped list silently.
     *
     * @return array<int, array{id: string, city: string, country: string, country_name: string, continent: string, lat: float, lng: float, cluster_region: string}>
     */
    public function all(): array
    {
        $byId = [];
        foreach (self::shipped() as $row) {
            $byId[$row['id']] = $row;
        }

        foreach ($this->liveRegions() as $live) {
            $id = strtolower(trim((string) ($live['id'] ?? '')));
            if ($id === '' || isset($byId[$id])) {
                continue;
            }

            $country = Countries::normalizeCode((string) ($live['country'] ?? ''));
            $centre = Countries::centre($country);
            if ($centre === null) {
                continue;
            }

            $byId[$id] = [
                'id' => $id,
                'city' => trim((string) ($live['city'] ?? $id)) ?: $id,
                'country' => $country,
                'country_name' => Countries::name($country) ?? $country,
                'continent' => trim((string) ($live['continent'] ?? '')),
                'lat' => $centre['lat'],
                'lng' => $centre['lng'],
                'cluster_region' => strtolower(str_replace(' ', '-', trim((string) ($live['continent'] ?? 'other')))) ?: 'other',
            ];
        }

        $rows = array_values($byId);
        usort($rows, fn (array $a, array $b): int => [$a['country_name'], $a['city']] <=> [$b['country_name'], $b['city']]);

        return $rows;
    }

    /**
     * @return array{id: string, city: string, country: string, country_name: string, continent: string, lat: float, lng: float, cluster_region: string}|null
     */
    public function find(?string $regionId): ?array
    {
        $needle = strtolower(trim((string) $regionId));
        if ($needle === '') {
            return null;
        }

        foreach ($this->all() as $row) {
            if ($row['id'] === $needle) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Every location, nearest to the given country first, each carrying
     * `distance_km` (null when the country is unknown).
     *
     * @return array<int, array<string, mixed>>
     */
    public function sortedByDistanceFromCountry(?string $countryCode): array
    {
        $centre = Countries::centre($countryCode);
        $rows = $this->all();

        if ($centre === null) {
            return array_map(fn (array $row): array => $row + ['distance_km' => null], $rows);
        }

        $rows = array_map(function (array $row) use ($centre): array {
            $row['distance_km'] = (int) round(Countries::distanceKm($centre['lat'], $centre['lng'], $row['lat'], $row['lng']));

            return $row;
        }, $rows);

        usort($rows, fn (array $a, array $b): int => [$a['distance_km'], $a['city']] <=> [$b['distance_km'], $b['city']]);

        return $rows;
    }

    /**
     * Countries that have at least one location, nearest first, each with its
     * locations (also nearest first).
     *
     * @return array<int, array{code: string, name: string, distance_km: int|null, locations: array<int, array<string, mixed>>}>
     */
    public function countriesByDistanceFrom(?string $countryCode): array
    {
        $grouped = [];
        foreach ($this->sortedByDistanceFromCountry($countryCode) as $row) {
            $code = (string) $row['country'];
            if (! isset($grouped[$code])) {
                $grouped[$code] = [
                    'code' => $code,
                    'name' => (string) $row['country_name'],
                    'distance_km' => $row['distance_km'],
                    'locations' => [],
                ];
            }
            $grouped[$code]['locations'][] = $row;
        }

        return array_values($grouped);
    }

    public function forgetLiveCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function liveRegions(): array
    {
        $account = $this->launchConfig->vultrAccounts()[0] ?? null;
        $token = trim((string) ($account['token'] ?? ''));
        if ($token === '') {
            return [];
        }

        try {
            $cached = Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, function () use ($token): array {
                return $this->vultr->listRegions($token);
            });
        } catch (\Throwable $e) {
            Log::info('Vultr live region catalogue unavailable; using the shipped list.', [
                'message' => $e->getMessage(),
            ]);

            // Don't make every onboarding page load wait on a Vultr outage.
            Cache::put(self::CACHE_KEY, [], self::FAILURE_RETRY_SECONDS);

            return [];
        }

        return is_array($cached) ? $cached : [];
    }
}
