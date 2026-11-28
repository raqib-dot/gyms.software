<?php

namespace Tests\Feature;

use App\Models\Gym;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FingerprintServiceLogSyncTest extends TestCase
{
    use RefreshDatabase;

    private array $createdLogs = [];

    protected function tearDown(): void
    {
        foreach ($this->createdLogs as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_it_syncs_the_completed_previous_day_log_at_gym_local_midnight(): void
    {
        Storage::fake('local');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-16 00:02:00', 'Europe/London')->utc());

        $gym = Gym::factory()->create([
            'name' => 'Premium Fitness',
            'slug' => 'premium-fitness',
            'timezone' => 'Europe/London',
            'settings' => [
                'biometric' => [
                    'url' => 'https://bio-premium-fitness.gyms.software',
                    'api_key' => 'engine-secret',
                ],
            ],
        ]);

        $remoteFile = 'fingerprint-service-2026-05-15.log';
        $content = "[2026-05-15 23:59:59.120 +01:00] [INFO] last fingerprint entry\n";

        Http::fake([
            'https://bio-premium-fitness.gyms.software/logs/read*' => Http::response([
                'success' => true,
                'file' => $remoteFile,
                'content' => $content,
            ], 200),
        ]);

        $this->artisan('fingerprint:sync-logs')
            ->expectsOutputToContain('Synced fingerprint log for Premium Fitness')
            ->assertExitCode(0);

        $syncedFile = storage_path("logs/fingerprint-gym-{$gym->id}-premium-fitness-{$remoteFile}");
        $this->createdLogs[] = $syncedFile;

        $this->assertFileExists($syncedFile);
        $this->assertSame($content, file_get_contents($syncedFile));

        Storage::disk('local')->assertExists("fingerprint-log-sync/{$gym->id}/2026-05-15.json");

        Http::assertSent(function (HttpRequest $request) use ($remoteFile): bool {
            return $request->url() === 'https://bio-premium-fitness.gyms.software/logs/read?file='.rawurlencode($remoteFile).'&full=1'
                && $request->hasHeader('Authorization', 'Bearer engine-secret');
        });
    }

    public function test_it_can_force_sync_a_specific_log_date(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create([
            'name' => 'City Gym',
            'slug' => 'city-gym',
            'settings' => [
                'biometric' => [
                    'url' => 'https://bio-city.gyms.software',
                    'api_key' => 'engine-secret',
                ],
            ],
        ]);

        $remoteFile = 'fingerprint-service-2026-05-14.log';
        $content = "[2026-05-14 12:00:00.000 +01:00] [INFO] captured\n";

        Http::fake([
            'https://bio-city.gyms.software/logs/read*' => Http::response([
                'success' => true,
                'file' => $remoteFile,
                'content' => $content,
            ], 200),
        ]);

        $this->artisan('fingerprint:sync-logs', [
            '--gym_id' => $gym->id,
            '--date' => '2026-05-14',
            '--force' => true,
        ])->assertExitCode(0);

        $syncedFile = storage_path("logs/fingerprint-gym-{$gym->id}-city-gym-{$remoteFile}");
        $this->createdLogs[] = $syncedFile;

        $this->assertFileExists($syncedFile);
        $this->assertSame($content, file_get_contents($syncedFile));
    }

    public function test_it_incrementally_appends_new_entries_to_the_admin_log(): void
    {
        Storage::fake('local');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-15 14:30:00', 'Europe/London')->utc());

        $gym = Gym::factory()->create([
            'name' => 'Premium Fitness',
            'slug' => 'premium-fitness',
            'timezone' => 'Europe/London',
            'settings' => [
                'biometric' => [
                    'url' => 'https://bio-premium-fitness.gyms.software',
                    'api_key' => 'engine-secret',
                ],
            ],
        ]);

        $remoteFile = 'fingerprint-service-2026-05-15.log';
        $existing = "[2026-05-15 14:29:00.000 +01:00] [INFO] existing\n";
        $newEntries = "[2026-05-15 14:30:01.000 +01:00] [INFO] captured\n";
        $syncedFile = storage_path("logs/fingerprint-gym-{$gym->id}-premium-fitness-{$remoteFile}");
        $this->createdLogs[] = $syncedFile;

        file_put_contents($syncedFile, $existing);
        Storage::disk('local')->put("fingerprint-log-sync/{$gym->id}/offsets/{$remoteFile}.json", json_encode([
            'offset' => strlen($existing),
        ]));

        Http::fake([
            'https://bio-premium-fitness.gyms.software/logs/read*' => Http::response([
                'success' => true,
                'file' => $remoteFile,
                'content' => $newEntries,
                'from_offset' => strlen($existing),
                'next_offset' => strlen($existing) + strlen($newEntries),
                'truncated' => false,
            ], 200),
        ]);

        $this->artisan('fingerprint:sync-logs', [
            '--incremental' => true,
        ])->assertExitCode(0);

        $this->assertSame($existing.$newEntries, file_get_contents($syncedFile));

        $marker = Storage::disk('local')->get("fingerprint-log-sync/{$gym->id}/offsets/{$remoteFile}.json");
        $this->assertSame(strlen($existing) + strlen($newEntries), data_get(json_decode($marker, true), 'offset'));

        Http::assertSent(function (HttpRequest $request) use ($remoteFile, $existing): bool {
            $query = [];
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?: '', $query);

            return str_starts_with($request->url(), 'https://bio-premium-fitness.gyms.software/logs/read?')
                && ($query['file'] ?? null) === $remoteFile
                && (string) ($query['offset'] ?? '') === (string) strlen($existing)
                && ! array_key_exists('full', $query)
                && $request->hasHeader('Authorization', 'Bearer engine-secret');
        });
    }
}
