<?php

namespace App\Console\Commands;

use App\Models\Gym;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SyncFingerprintServiceLogs extends Command
{
    protected $signature = 'fingerprint:sync-logs
        {--gym_id= : Sync one gym only}
        {--date= : Sync a specific local log date, YYYY-MM-DD}
        {--incremental : Append only new log entries for the current local day}
        {--force : Ignore the local-midnight window and existing sync marker}';

    protected $description = 'Sync fingerprint service logs through each gym biometric tunnel.';

    public function handle(): int
    {
        $nowUtc = CarbonImmutable::now('UTC');
        $dateOption = trim((string) $this->option('date'));
        $force = (bool) $this->option('force');

        $gyms = Gym::query()
            ->when($this->option('gym_id'), fn ($query, $gymId) => $query->whereKey((int) $gymId))
            ->orderBy('id')
            ->get();

        if ($gyms->isEmpty()) {
            $this->warn('No gyms found for fingerprint log sync.');
            return self::SUCCESS;
        }

        if ((bool) $this->option('incremental')) {
            return $this->handleIncrementalSync($gyms, $nowUtc, $dateOption);
        }

        $synced = 0;
        $failed = 0;

        foreach ($gyms as $gym) {
            $timezone = $this->timezoneFor($gym);
            $targetDate = $dateOption !== ''
                ? $this->normalizeDate($dateOption, $timezone)
                : $this->targetDateForRun($gym, $nowUtc, $force);

            if ($targetDate === null) {
                continue;
            }

            if (! $force && $this->alreadySynced($gym, $targetDate)) {
                continue;
            }

            $config = $this->engineConfigFor($gym);
            if ($config['base_url'] === '' || $config['api_key'] === '') {
                $this->line("Skipping {$gym->name}: biometric tunnel URL/API key is not configured.");
                continue;
            }

            try {
                $remoteFile = "fingerprint-service-{$targetDate}.log";
                $content = $this->fetchRemoteLog($config, $remoteFile);
                $localFile = $this->writeLocalLog($gym, $remoteFile, $content);
                $this->markSynced($gym, $targetDate, $remoteFile, $localFile);
                $synced++;

                $this->info("Synced fingerprint log for {$gym->name}: {$localFile}");
            } catch (\Throwable $e) {
                $failed++;
                $this->error("Failed to sync fingerprint log for {$gym->name}: {$e->getMessage()}");
            }
        }

        $this->line("Fingerprint log sync complete. Synced={$synced}, failed={$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param \Illuminate\Support\Collection<int, Gym> $gyms
     */
    private function handleIncrementalSync($gyms, CarbonImmutable $nowUtc, string $dateOption): int
    {
        $synced = 0;
        $failed = 0;

        foreach ($gyms as $gym) {
            $targetDate = $dateOption !== ''
                ? $this->normalizeDate($dateOption, $this->timezoneFor($gym))
                : $nowUtc->setTimezone($this->timezoneFor($gym))->toDateString();

            $config = $this->engineConfigFor($gym);
            if ($config['base_url'] === '' || $config['api_key'] === '') {
                continue;
            }

            try {
                $remoteFile = "fingerprint-service-{$targetDate}.log";
                $offset = $this->currentOffset($gym, $remoteFile);
                $result = $this->fetchRemoteLogFromOffset($config, $remoteFile, $offset);
                $localFile = $this->appendLocalLog(
                    $gym,
                    $remoteFile,
                    $result['content'],
                    $result['from_offset'],
                    $offset
                );

                $this->markOffset($gym, $remoteFile, $result['next_offset'], $localFile);

                if ($result['content'] !== '') {
                    $synced++;
                    $this->info("Appended fingerprint log entries for {$gym->name}: {$localFile}");
                }
            } catch (RequestException $e) {
                if ($e->response->status() === 404) {
                    continue;
                }

                $failed++;
                $this->error("Failed to append fingerprint log entries for {$gym->name}: {$e->getMessage()}");
            } catch (\Throwable $e) {
                $failed++;
                $this->error("Failed to append fingerprint log entries for {$gym->name}: {$e->getMessage()}");
            }
        }

        $this->line("Fingerprint incremental log sync complete. Updated={$synced}, failed={$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function timezoneFor(Gym $gym): string
    {
        $timezone = trim((string) ($gym->timezone ?: config('app.timezone', 'UTC')));

        return $timezone !== '' ? $timezone : 'UTC';
    }

    private function normalizeDate(string $date, string $timezone): string
    {
        return CarbonImmutable::parse($date, $timezone)->toDateString();
    }

    private function targetDateForRun(Gym $gym, CarbonImmutable $nowUtc, bool $force): ?string
    {
        $localNow = $nowUtc->setTimezone($this->timezoneFor($gym));

        if ($force) {
            return $localNow->subDay()->toDateString();
        }

        if ((int) $localNow->format('H') !== 0 || (int) $localNow->format('i') >= 10) {
            return null;
        }

        return $localNow->subDay()->toDateString();
    }

    /**
     * @return array{base_url: string, api_key: string, headers: array<string, string>}
     */
    private function engineConfigFor(Gym $gym): array
    {
        $baseUrl = trim((string) ($gym->getSetting('biometric.url') ?: config('services.biometric.url', '')));
        $apiKey = trim((string) ($gym->getSetting('biometric.api_key') ?: config('services.biometric.api_key', '')));
        $cfAccessClientId = trim((string) $gym->getSetting('biometric.cloudflare_access_client_id', ''));
        $cfAccessClientSecret = trim((string) $gym->getSetting('biometric.cloudflare_access_client_secret', ''));

        $headers = [];
        if ($cfAccessClientId !== '' && $cfAccessClientSecret !== '') {
            $headers['CF-Access-Client-Id'] = $cfAccessClientId;
            $headers['CF-Access-Client-Secret'] = $cfAccessClientSecret;
        }

        return [
            'base_url' => rtrim($baseUrl, '/'),
            'api_key' => $apiKey,
            'headers' => $headers,
        ];
    }

    /**
     * @param array{base_url: string, api_key: string, headers: array<string, string>} $config
     */
    private function fetchRemoteLog(array $config, string $remoteFile): string
    {
        $response = Http::timeout(60)
            ->withToken($config['api_key'])
            ->withHeaders($config['headers'])
            ->get($config['base_url'].'/logs/read', [
                'file' => $remoteFile,
                'full' => 1,
            ]);

        if (! $response->successful()) {
            throw new RequestException($response);
        }

        $content = $response->json('content');
        if (! is_string($content)) {
            throw new \RuntimeException('Fingerprint service returned an invalid log response.');
        }

        return $content;
    }

    /**
     * @param array{base_url: string, api_key: string, headers: array<string, string>} $config
     * @return array{content: string, from_offset: int, next_offset: int}
     */
    private function fetchRemoteLogFromOffset(array $config, string $remoteFile, int $offset): array
    {
        $response = Http::timeout(20)
            ->withToken($config['api_key'])
            ->withHeaders($config['headers'])
            ->get($config['base_url'].'/logs/read', [
                'file' => $remoteFile,
                'offset' => $offset,
            ]);

        if (! $response->successful()) {
            throw new RequestException($response);
        }

        $content = $response->json('content');
        if (! is_string($content)) {
            throw new \RuntimeException('Fingerprint service returned an invalid incremental log response.');
        }

        $fromOffset = (int) $response->json('from_offset', $offset);
        $nextOffset = (int) $response->json('next_offset', $offset + strlen($content));

        return [
            'content' => $content,
            'from_offset' => max(0, $fromOffset),
            'next_offset' => max(0, $nextOffset),
        ];
    }

    private function writeLocalLog(Gym $gym, string $remoteFile, string $content): string
    {
        if (! preg_match('/^fingerprint-service-\d{4}-\d{2}-\d{2}\.log$/', $remoteFile)) {
            throw new \InvalidArgumentException('Unexpected fingerprint log filename.');
        }

        $filename = $this->localLogFileName($gym, $remoteFile);
        $path = $this->localLogPath($filename);

        File::ensureDirectoryExists(dirname($path));
        File::put($path, $content);

        return $filename;
    }

    private function appendLocalLog(Gym $gym, string $remoteFile, string $content, int $fromOffset, int $previousOffset): string
    {
        if (! preg_match('/^fingerprint-service-\d{4}-\d{2}-\d{2}\.log$/', $remoteFile)) {
            throw new \InvalidArgumentException('Unexpected fingerprint log filename.');
        }

        $filename = $this->localLogFileName($gym, $remoteFile);
        $path = $this->localLogPath($filename);

        File::ensureDirectoryExists(dirname($path));

        if ($fromOffset === 0 && $previousOffset > 0) {
            File::put($path, $content);
        } elseif ($content !== '') {
            File::append($path, $content);
        } elseif (! File::exists($path)) {
            File::put($path, '');
        }

        return $filename;
    }

    private function localLogFileName(Gym $gym, string $remoteFile): string
    {
        $slug = Str::slug((string) ($gym->slug ?: $gym->name ?: 'gym-'.$gym->id));

        return "fingerprint-gym-{$gym->id}-{$slug}-{$remoteFile}";
    }

    private function localLogPath(string $filename): string
    {
        return storage_path('logs'.DIRECTORY_SEPARATOR.$filename);
    }

    private function alreadySynced(Gym $gym, string $date): bool
    {
        return Storage::disk('local')->exists($this->markerPath($gym, $date));
    }

    private function markSynced(Gym $gym, string $date, string $remoteFile, string $localFile): void
    {
        Storage::disk('local')->put($this->markerPath($gym, $date), json_encode([
            'gym_id' => $gym->id,
            'date' => $date,
            'remote_file' => $remoteFile,
            'local_file' => $localFile,
            'synced_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT));
    }

    private function markerPath(Gym $gym, string $date): string
    {
        return "fingerprint-log-sync/{$gym->id}/{$date}.json";
    }

    private function currentOffset(Gym $gym, string $remoteFile): int
    {
        $path = $this->offsetMarkerPath($gym, $remoteFile);
        if (! Storage::disk('local')->exists($path)) {
            return 0;
        }

        $payload = json_decode((string) Storage::disk('local')->get($path), true);
        $offset = data_get($payload, 'offset', 0);

        return is_numeric($offset) ? max(0, (int) $offset) : 0;
    }

    private function markOffset(Gym $gym, string $remoteFile, int $offset, string $localFile): void
    {
        Storage::disk('local')->put($this->offsetMarkerPath($gym, $remoteFile), json_encode([
            'gym_id' => $gym->id,
            'remote_file' => $remoteFile,
            'local_file' => $localFile,
            'offset' => max(0, $offset),
            'synced_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT));
    }

    private function offsetMarkerPath(Gym $gym, string $remoteFile): string
    {
        return "fingerprint-log-sync/{$gym->id}/offsets/{$remoteFile}.json";
    }
}
