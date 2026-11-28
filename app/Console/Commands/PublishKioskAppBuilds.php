<?php

namespace App\Console\Commands;

use App\Services\KioskAppReleaseService;
use App\Support\Kiosk\KioskAppFlavors;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Takes the APKs Gradle just built and puts them on the gym-facing downloads
 * page — on this site, on a remote site, or both.
 *
 * Everything it needs about a build (version name, version code, file name)
 * comes from the output-metadata.json the Android Gradle plugin writes beside
 * each APK, so nothing has to be typed twice or parsed out of the binary.
 */
class PublishKioskAppBuilds extends Command
{
    protected $signature = 'kiosk:publish-app
        {--build-type= : release or debug (defaults to config kiosk_app.default_build_type)}
        {--flavor=* : only publish these Gradle flavors, e.g. checkin}
        {--path= : override the APK output directory}
        {--notes= : release notes shown to gyms}
        {--min-android= : lowest Android version that can install the build, e.g. 5.0}
        {--local : publish to this site only}
        {--remote : publish to the configured remote site only}
        {--draft : upload the build but leave it hidden from gyms}';

    protected $description = 'Publish compiled Android kiosk APKs to the downloads page';

    public function handle(KioskAppReleaseService $releases): int
    {
        $buildType = strtolower((string) ($this->option('build-type') ?: config('kiosk_app.default_build_type', 'release')));
        $directory = $this->resolveBuildDirectory();

        if (! is_dir($directory)) {
            $this->components->error("No APK output directory at [{$directory}]. Build the app first.");

            return self::FAILURE;
        }

        $builds = $this->discoverBuilds($directory, $buildType);

        if ($builds === []) {
            $this->components->error("No {$buildType} APKs found under [{$directory}].");
            $this->line('  Build them with: <comment>gradlew assemble'.ucfirst($buildType).'</comment>');

            return self::FAILURE;
        }

        [$toLocal, $toRemote] = $this->resolveTargets();

        if (! $toLocal && ! $toRemote) {
            $this->components->error('Nothing to publish to: --remote was asked for but no publish URL or token is configured.');

            return self::FAILURE;
        }

        $publish = ! $this->option('draft');
        $rows = [];
        $failed = 0;

        foreach ($builds as $build) {
            $label = KioskAppFlavors::appName($build['terminal_type']).' '.$build['version_name'];
            $outcomes = [];

            if ($toLocal) {
                try {
                    $releases->importBuild($build, publish: $publish);
                    $outcomes[] = 'this site';
                } catch (\Throwable $exception) {
                    $failed++;
                    $this->components->error("{$label} — this site: ".$exception->getMessage());
                }
            }

            if ($toRemote) {
                $error = $this->publishToRemote($build, $publish);

                if ($error === null) {
                    $outcomes[] = 'remote site';
                } else {
                    $failed++;
                    $this->components->error("{$label} — remote site: {$error}");
                }
            }

            if ($outcomes !== []) {
                $rows[] = [
                    KioskAppFlavors::appName($build['terminal_type']),
                    $build['version_name'],
                    (string) $build['version_code'],
                    $this->readableSize((int) $build['file_size']),
                    implode(', ', $outcomes),
                ];
            }
        }

        if ($rows !== []) {
            $this->newLine();
            $this->table(['App', 'Version', 'Code', 'Size', 'Published to'], $rows);
        }

        if ($rows === []) {
            return self::FAILURE;
        }

        if ($publish) {
            $this->components->info('Gyms can download these now.');
        } else {
            $this->components->info('Uploaded as drafts. Publish them from Settings → Kiosk App when you are ready.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function resolveBuildDirectory(): string
    {
        $path = (string) ($this->option('path') ?: config('kiosk_app.build_output_path'));

        // A relative path is relative to the repo, so the command works the
        // same from the project root and from a Gradle hook.
        if (! preg_match('#^([A-Za-z]:[\\\\/]|[\\\\/])#', $path)) {
            $path = base_path($path);
        }

        return rtrim(str_replace('\\', '/', $path), '/');
    }

    /**
     * Read every flavor's output-metadata.json for the given build type.
     *
     * @return list<array<string, mixed>>
     */
    private function discoverBuilds(string $directory, string $buildType): array
    {
        $onlyFlavors = array_map('strtolower', (array) $this->option('flavor'));
        $builds = [];

        foreach (glob($directory.'/*/'.$buildType.'/output-metadata.json') ?: [] as $metadataPath) {
            $metadataPath = str_replace('\\', '/', $metadataPath);
            $flavor = basename(dirname($metadataPath, 2));

            // Instrumentation APKs live under apk/androidTest/... and are not
            // something a gym should ever be handed.
            if (strtolower($flavor) === 'androidtest') {
                continue;
            }

            if ($onlyFlavors !== [] && ! in_array(strtolower($flavor), $onlyFlavors, true)) {
                continue;
            }

            $type = KioskAppFlavors::typeForGradleFlavor($flavor);

            if ($type === null) {
                $this->components->warn("Skipping [{$flavor}] — it is not a kiosk terminal type.");
                continue;
            }

            $metadata = json_decode((string) file_get_contents($metadataPath), true);
            $element = is_array($metadata) ? ($metadata['elements'][0] ?? null) : null;

            if (! is_array($element) || ! isset($element['outputFile'])) {
                $this->components->warn("Skipping [{$flavor}] — its build metadata is unreadable.");
                continue;
            }

            $apkPath = dirname($metadataPath).'/'.$element['outputFile'];

            if (! is_file($apkPath)) {
                $this->components->warn("Skipping [{$flavor}] — no APK at [{$apkPath}].");
                continue;
            }

            $builds[] = [
                'terminal_type' => $type,
                'version_name' => KioskAppFlavors::stripVersionSuffix((string) ($element['versionName'] ?? '0.0.0'), $type),
                'version_code' => (int) ($element['versionCode'] ?? 1),
                'source_path' => $apkPath,
                'file_name' => (string) $element['outputFile'],
                'file_size' => (int) filesize($apkPath),
                'release_notes' => $this->option('notes') ?: null,
                'min_android_version' => $this->option('min-android') ?: null,
            ];
        }

        return $builds;
    }

    /**
     * @return array{0: bool, 1: bool}
     */
    private function resolveTargets(): array
    {
        $remoteConfigured = trim((string) config('kiosk_app.publish_url', '')) !== ''
            && trim((string) config('kiosk_app.publish_token', '')) !== '';

        if ($this->option('local')) {
            return [true, false];
        }

        if ($this->option('remote')) {
            return [false, $remoteConfigured];
        }

        // With nothing asked for, publish here and — when it is set up —
        // to the remote site as well.
        return [true, $remoteConfigured];
    }

    /**
     * @param  array<string, mixed>  $build
     * @return string|null  An error message, or null when the upload succeeded.
     */
    private function publishToRemote(array $build, bool $publish): ?string
    {
        $url = rtrim((string) config('kiosk_app.publish_url'), '/').'/api/kiosk-app/releases';
        $handle = fopen((string) $build['source_path'], 'rb');

        if ($handle === false) {
            return 'unable to read the APK.';
        }

        try {
            $response = Http::withToken((string) config('kiosk_app.publish_token'))
                ->timeout((int) config('kiosk_app.publish_timeout', 300))
                ->attach('apk', $handle, (string) $build['file_name'])
                ->post($url, [
                    'terminal_type' => $build['terminal_type'],
                    'version_name' => $build['version_name'],
                    'version_code' => $build['version_code'],
                    'release_notes' => $build['release_notes'],
                    'min_android_version' => $build['min_android_version'],
                    'publish' => $publish ? 1 : 0,
                ]);
        } catch (\Throwable $exception) {
            return $exception->getMessage();
        } finally {
            fclose($handle);
        }

        if ($response->successful() && (bool) $response->json('success')) {
            return null;
        }

        return (string) ($response->json('message') ?? 'HTTP '.$response->status());
    }

    private function readableSize(int $bytes): string
    {
        return $bytes >= 1024 * 1024
            ? round($bytes / (1024 * 1024), 1).' MB'
            : round($bytes / 1024).' KB';
    }
}
