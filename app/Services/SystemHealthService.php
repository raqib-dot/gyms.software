<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Live health checks against the app's own services.
 *
 * Used by the System Settings page (health card, maintenance preflight)
 * and by the scheduled maintenance window runner.
 */
class SystemHealthService
{
    /**
     * @return array{checks: array<string, array{status: string, message: string}>, checkedAt: string}
     */
    public function run(): array
    {
        return [
            'checks' => [
                'app_url' => $this->checkAppUrl(),
                'database' => $this->checkDatabase(),
                'cache' => $this->checkCache(),
                'queue' => $this->checkQueue(),
                'storage' => $this->checkStorage(),
            ],
            'checkedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array{status: string, message: string}
     */
    public function checkAppUrl(): array
    {
        $appUrl = trim((string) config('app.url'));
        if ($appUrl === '') {
            return ['status' => 'failed', 'message' => 'APP_URL is not configured.'];
        }

        $target = rtrim($appUrl, '/').'/up';

        try {
            $response = Http::timeout(5)->connectTimeout(5)->get($target);
        } catch (\Throwable $e) {
            return ['status' => 'failed', 'message' => 'Could not reach '.$target.': '.$e->getMessage()];
        }

        if ($response->successful()) {
            return ['status' => 'healthy', 'message' => 'HTTP '.$response->status().' from '.$target];
        }

        return ['status' => 'failed', 'message' => 'HTTP '.$response->status().' from '.$target];
    }

    /**
     * @return array{status: string, message: string}
     */
    public function checkDatabase(): array
    {
        try {
            $startedAt = microtime(true);
            DB::connection()->select('select 1');
            $ms = (int) round((microtime(true) - $startedAt) * 1000);

            return ['status' => 'healthy', 'message' => 'Connected to '.DB::connection()->getName()." ({$ms} ms)"];
        } catch (\Throwable $e) {
            return ['status' => 'failed', 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array{status: string, message: string}
     */
    public function checkCache(): array
    {
        $key = 'admin-health-check-'.Str::random(12);

        try {
            Cache::put($key, 'ok', 30);
            $value = Cache::pull($key);

            if ($value === 'ok') {
                return ['status' => 'healthy', 'message' => 'Read/write OK on '.(string) config('cache.default')];
            }

            return ['status' => 'failed', 'message' => 'Cache wrote but read back an unexpected value.'];
        } catch (\Throwable $e) {
            return ['status' => 'failed', 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array{status: string, message: string}
     */
    public function checkQueue(): array
    {
        $connection = (string) config('queue.default', 'sync');

        try {
            $size = Queue::connection($connection)->size();

            return ['status' => 'healthy', 'message' => "Connected to {$connection} ({$size} pending)"];
        } catch (\Throwable $e) {
            return ['status' => 'failed', 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array{status: string, message: string}
     */
    public function checkStorage(): array
    {
        $disk = (string) config('filesystems.default', 'local');
        $probePath = 'health-checks/'.Str::random(16).'.txt';

        try {
            $written = Storage::disk($disk)->put($probePath, 'ok');
            if ($written === false) {
                return ['status' => 'failed', 'message' => "Could not write to the {$disk} disk."];
            }

            Storage::disk($disk)->delete($probePath);

            return ['status' => 'healthy', 'message' => "Read/write OK on the {$disk} disk"];
        } catch (\Throwable $e) {
            return ['status' => 'failed', 'message' => $e->getMessage()];
        }
    }
}
