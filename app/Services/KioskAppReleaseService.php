<?php

namespace App\Services;

use App\Models\KioskAppRelease;
use App\Models\ServerNode;
use App\Support\Kiosk\KioskAppFlavors;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves the Android kiosk app builds to gym owners.
 *
 * The APK files live on the admin node. A gym on a client node reads the list
 * over the internal cluster API and its downloads are streamed through, so an
 * owner never needs an address other than their own gym's.
 */
class KioskAppReleaseService
{
    /** Client nodes reuse the admin node's answer for this long. */
    private const CATALOG_CACHE_SECONDS = 300;

    private const CATALOG_CACHE_KEY = 'kiosk-app-releases.catalog';

    public function __construct(
        private readonly ServerConnector $serverConnector,
        private readonly ClusterSyncJobService $syncJobs,
    ) {
    }

    /**
     * Take a compiled APK and put it on the downloads page.
     *
     * Re-running a build with the same version code replaces that build rather
     * than failing, so recompiling without bumping still leaves one row per
     * version. The old file is removed once the new one is stored.
     *
     * @param  array{terminal_type: string, version_name: string, version_code: int, source_path: string, file_name?: string|null, release_notes?: string|null, min_android_version?: string|null}  $build
     */
    public function importBuild(array $build, bool $publish = true, ?int $uploadedByUserId = null): KioskAppRelease
    {
        $type = (string) $build['terminal_type'];

        if (! KioskAppFlavors::isValidType($type)) {
            throw new InvalidArgumentException("Unknown kiosk terminal type [{$type}].");
        }

        $sourcePath = (string) $build['source_path'];

        if (! is_file($sourcePath)) {
            throw new InvalidArgumentException("No APK found at [{$sourcePath}].");
        }

        $disk = Storage::disk(KioskAppRelease::STORAGE_DISK);
        $versionCode = (int) $build['version_code'];

        $existing = KioskAppRelease::query()
            ->where('terminal_type', $type)
            ->where('version_code', $versionCode)
            ->first();

        $storedPath = KioskAppRelease::STORAGE_DIRECTORY.'/'
            .KioskAppFlavors::gradleFlavor($type).'-'.$versionCode.'-'.Str::random(8).'.apk';

        $handle = fopen($sourcePath, 'rb');
        if ($handle === false) {
            throw new InvalidArgumentException("Unable to read the APK at [{$sourcePath}].");
        }

        try {
            $disk->put($storedPath, $handle);
        } finally {
            fclose($handle);
        }

        $previousPath = $existing?->file_path;

        $attributes = [
            'terminal_type' => $type,
            'version_name' => (string) $build['version_name'],
            'version_code' => $versionCode,
            'file_path' => $storedPath,
            'file_name' => (string) ($build['file_name'] ?? basename($sourcePath)),
            'file_size' => (int) $disk->size($storedPath),
            'file_hash' => (string) hash_file('sha256', $sourcePath),
            'release_notes' => $build['release_notes'] ?? $existing?->release_notes,
            'min_android_version' => $build['min_android_version'] ?? $existing?->min_android_version,
            'is_published' => $publish,
            'published_at' => $publish ? now() : null,
            'uploaded_by_user_id' => $uploadedByUserId ?? $existing?->uploaded_by_user_id,
        ];

        if ($existing !== null) {
            $existing->forceFill($attributes)->save();
            $release = $existing;
        } else {
            $release = KioskAppRelease::create($attributes);
        }

        // Only drop the old binary once the row points at the new one.
        if ($previousPath !== null && $previousPath !== '' && $previousPath !== $storedPath) {
            $disk->delete($previousPath);
        }

        $this->forgetCachedCatalog();
        $this->broadcastCatalogRefresh();

        return $release;
    }

    /**
     * Tell every client node to drop its cached catalogue, so a build shows up
     * across the platform straight away instead of when the cache expires.
     *
     * Best effort: a node that is down gets the job queued for retry, and a
     * node that never receives it still picks the build up within the cache
     * window. Publishing must not fail because one node is unreachable.
     */
    public function broadcastCatalogRefresh(): void
    {
        if (! $this->isAdminNode()) {
            return;
        }

        $clientNodes = ServerNode::query()->where('is_admin_node', false)->get();

        foreach ($clientNodes as $node) {
            try {
                $this->syncJobs->dispatchToNodeOrQueue(
                    node: $node,
                    eventType: 'kiosk_app_releases_refresh',
                    endpoint: '/api/internal/kiosk/app-releases/refresh',
                    payload: [],
                    direction: 'admin_to_client',
                    timeoutSeconds: 10,
                );
            } catch (\Throwable $exception) {
                Log::warning('Unable to refresh kiosk app releases on a client node.', [
                    'node' => $node->uuid,
                    'message' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * The newest published build for each terminal type, in the order gyms set
     * their terminals up in.
     *
     * @return list<array<string, mixed>>
     */
    public function latestReleases(): array
    {
        $releases = $this->isAdminNode()
            ? $this->localLatestReleases()
            : $this->remoteLatestReleases();

        $byType = collect($releases)->keyBy(fn (array $release): string => (string) ($release['terminalType'] ?? ''));

        return collect(KioskAppFlavors::types())
            ->map(fn (string $type): ?array => $byType->get($type))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * The newest published build for one terminal type, or null when there is
     * none. This is what a tablet checking for an update is answered from, so
     * it follows the same admin-or-relayed path as the downloads page.
     *
     * @return array<string, mixed>|null
     */
    public function latestReleaseFor(string $type): ?array
    {
        return collect($this->latestReleases())
            ->first(fn (array $release): bool => ($release['terminalType'] ?? null) === $type);
    }

    /**
     * The newest published build per terminal type, read from this node's own
     * database. Only meaningful on the admin node.
     *
     * @return list<array<string, mixed>>
     */
    public function localLatestReleases(): array
    {
        return $this->localPublished()
            ->groupBy('terminal_type')
            ->map(fn (Collection $group) => $group->first())
            ->map(fn (KioskAppRelease $release): array => $this->serialize($release))
            ->values()
            ->all();
    }

    /**
     * Hand the browser the APK bytes for one release.
     *
     * The two paths return different response classes — the admin node streams
     * straight off its own disk, while a client node relays a temporary file —
     * so this is typed to their shared parent rather than either one.
     */
    public function download(string $uuid): Response
    {
        return $this->isAdminNode()
            ? $this->downloadLocally($uuid)
            : $this->downloadFromAdmin($uuid);
    }

    /**
     * Stream a release stored on this node. Used both by the owner-facing
     * download route on the admin node and by the internal cluster route that
     * relays bytes to a client node.
     */
    public function streamLocalFile(KioskAppRelease $release): StreamedResponse
    {
        $disk = Storage::disk(KioskAppRelease::STORAGE_DISK);

        abort_unless($disk->exists((string) $release->file_path), 404);

        return $disk->download(
            (string) $release->file_path,
            $release->downloadFileName(),
            ['Content-Type' => 'application/vnd.android.package-archive']
        );
    }

    public function findPublishedLocally(string $uuid): ?KioskAppRelease
    {
        return KioskAppRelease::query()
            ->published()
            ->where('uuid', $uuid)
            ->first();
    }

    /**
     * Drop the cached list so a newly published build shows up without a wait.
     * Client nodes hold the cache, so this matters after a cluster refresh.
     */
    public function forgetCachedCatalog(): void
    {
        Cache::forget(self::CATALOG_CACHE_KEY);
    }

    /**
     * @return array<string, mixed>
     */
    public function serialize(KioskAppRelease $release): array
    {
        return [
            'uuid' => (string) $release->uuid,
            'terminalType' => (string) $release->terminal_type,
            'terminalLabel' => $release->terminalLabel(),
            'appName' => $release->appName(),
            'description' => KioskAppFlavors::description((string) $release->terminal_type),
            'versionName' => (string) $release->version_name,
            'versionCode' => (int) $release->version_code,
            'size' => $release->readableSize(),
            // The kiosk app updates itself from these two: the byte count sizes
            // its download and the hash proves the file arrived whole.
            'sizeBytes' => (int) $release->file_size,
            'sha256' => (string) $release->file_hash,
            'fileName' => $release->downloadFileName(),
            'releaseNotes' => $release->release_notes,
            'minAndroidVersion' => $release->min_android_version,
            'publishedAt' => $release->published_at?->toIso8601String(),
        ];
    }

    /**
     * @return Collection<int, KioskAppRelease>
     */
    private function localPublished(): Collection
    {
        return KioskAppRelease::query()
            ->published()
            ->newestFirst()
            ->get();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function remoteLatestReleases(): array
    {
        $cached = Cache::get(self::CATALOG_CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = $this->serverConnector
                ->toAdmin()
                ->timeout(15)
                ->get('/api/internal/kiosk/app-releases');

            if (! $response->successful() || ! (bool) $response->json('success')) {
                return [];
            }

            $releases = $response->json('releases');
            if (! is_array($releases)) {
                return [];
            }

            $releases = array_values(array_filter($releases, 'is_array'));

            // Only a good answer is worth remembering; a blip should not leave
            // the page empty for the next five minutes.
            Cache::put(self::CATALOG_CACHE_KEY, $releases, self::CATALOG_CACHE_SECONDS);

            return $releases;
        } catch (\Throwable $exception) {
            Log::warning('Unable to read kiosk app releases from the admin node.', [
                'message' => $exception->getMessage(),
            ]);

            return [];
        }
    }

    private function downloadLocally(string $uuid): StreamedResponse
    {
        $release = $this->findPublishedLocally($uuid);

        abort_if($release === null, 404);

        return $this->streamLocalFile($release);
    }

    /**
     * Pull the APK from the admin node and pass it straight on to the browser.
     * The bytes go to a temporary file first so a large build never has to sit
     * in memory on a small client node.
     */
    private function downloadFromAdmin(string $uuid): BinaryFileResponse
    {
        $release = collect($this->latestReleases())
            ->first(fn (array $candidate): bool => ($candidate['uuid'] ?? null) === $uuid);

        abort_if($release === null, 404);

        $temporaryPath = tempnam(sys_get_temp_dir(), 'kiosk-apk-');
        abort_if($temporaryPath === false, 500, 'Unable to prepare the download.');

        try {
            $response = $this->serverConnector
                ->toAdmin()
                ->timeout(120)
                ->sink($temporaryPath)
                ->get('/api/internal/kiosk/app-releases/'.$uuid.'/download');
        } catch (\Throwable $exception) {
            @unlink($temporaryPath);

            Log::warning('Unable to fetch a kiosk app build from the admin node.', [
                'release' => $uuid,
                'message' => $exception->getMessage(),
            ]);

            abort(503, 'The download is unavailable right now. Please try again shortly.');
        }

        if (! $response->successful()) {
            @unlink($temporaryPath);

            abort(503, 'The download is unavailable right now. Please try again shortly.');
        }

        return response()
            ->download(
                $temporaryPath,
                (string) ($release['fileName'] ?? 'gym-kiosk.apk'),
                ['Content-Type' => 'application/vnd.android.package-archive']
            )
            ->deleteFileAfterSend(true);
    }

    private function isAdminNode(): bool
    {
        return (string) config('cluster.node_role', 'admin') === 'admin';
    }
}
