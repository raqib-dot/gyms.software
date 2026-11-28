<?php

namespace Tests\Feature;

use App\Models\KioskAppRelease;
use App\Models\KioskLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Compiling the Android app should put it on the downloads page: the command
 * reads what Gradle wrote, and the upload endpoint is how a build machine
 * reaches a remote site.
 */
class KioskAppPublishCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $buildDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(KioskAppRelease::STORAGE_DISK);

        config([
            'app.soft_maintenance_mode' => false,
            'cluster.node_role' => 'admin',
            'kiosk_app.publish_url' => null,
            'kiosk_app.publish_token' => null,
        ]);

        $this->buildDirectory = storage_path('framework/testing/kiosk-apk-'.uniqid());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->buildDirectory);

        parent::tearDown();
    }

    #[Test]
    public function it_publishes_what_gradle_built(): void
    {
        $this->writeBuild('checkin', 'release', versionCode: 7, versionName: '1.4.0-checkin');
        $this->writeBuild('pos', 'release', versionCode: 7, versionName: '1.4.0-pos');

        $this->artisan('kiosk:publish-app', [
            '--path' => $this->buildDirectory,
            '--build-type' => 'release',
            '--local' => true,
            '--min-android' => '5.0',
        ])->assertSuccessful();

        $this->assertSame(2, KioskAppRelease::query()->count());

        $checkIn = KioskAppRelease::query()->where('terminal_type', KioskLink::TYPE_CHECK_IN)->firstOrFail();

        // The flavor suffix Gradle appends is stripped for display.
        $this->assertSame('1.4.0', $checkIn->version_name);
        $this->assertSame(7, $checkIn->version_code);
        $this->assertSame('5.0', $checkIn->min_android_version);
        $this->assertTrue($checkIn->is_published);
        Storage::disk(KioskAppRelease::STORAGE_DISK)->assertExists($checkIn->file_path);
    }

    #[Test]
    public function recompiling_the_same_version_replaces_it_rather_than_failing(): void
    {
        $this->writeBuild('checkin', 'release', versionCode: 7, versionName: '1.4.0-checkin', body: 'first build');

        $this->artisan('kiosk:publish-app', [
            '--path' => $this->buildDirectory,
            '--build-type' => 'release',
            '--local' => true,
        ])->assertSuccessful();

        $first = KioskAppRelease::query()->firstOrFail();

        $this->writeBuild('checkin', 'release', versionCode: 7, versionName: '1.4.0-checkin', body: 'second build');

        $this->artisan('kiosk:publish-app', [
            '--path' => $this->buildDirectory,
            '--build-type' => 'release',
            '--local' => true,
        ])->assertSuccessful();

        $this->assertSame(1, KioskAppRelease::query()->count());

        $second = KioskAppRelease::query()->firstOrFail();
        $this->assertSame($first->id, $second->id);
        $this->assertNotSame($first->file_path, $second->file_path);
        $this->assertSame(hash('sha256', 'second build'), $second->file_hash);

        // The superseded binary is not left behind.
        Storage::disk(KioskAppRelease::STORAGE_DISK)->assertMissing($first->file_path);
    }

    #[Test]
    public function draft_builds_are_uploaded_but_stay_hidden_from_gyms(): void
    {
        $this->writeBuild('checkin', 'release', versionCode: 7, versionName: '1.4.0-checkin');

        $this->artisan('kiosk:publish-app', [
            '--path' => $this->buildDirectory,
            '--build-type' => 'release',
            '--local' => true,
            '--draft' => true,
        ])->assertSuccessful();

        $this->assertFalse(KioskAppRelease::query()->firstOrFail()->is_published);
    }

    #[Test]
    public function it_ignores_instrumentation_builds_and_unknown_flavors(): void
    {
        $this->writeBuild('androidTest', 'release', versionCode: 7, versionName: '1.4.0-checkin');
        $this->writeBuild('somethingelse', 'release', versionCode: 7, versionName: '1.4.0');
        $this->writeBuild('checkin', 'release', versionCode: 7, versionName: '1.4.0-checkin');

        $this->artisan('kiosk:publish-app', [
            '--path' => $this->buildDirectory,
            '--build-type' => 'release',
            '--local' => true,
        ])->assertSuccessful();

        $this->assertSame(
            [KioskLink::TYPE_CHECK_IN],
            KioskAppRelease::query()->pluck('terminal_type')->all()
        );
    }

    #[Test]
    public function it_fails_when_there_is_nothing_built(): void
    {
        File::ensureDirectoryExists($this->buildDirectory);

        $this->artisan('kiosk:publish-app', [
            '--path' => $this->buildDirectory,
            '--build-type' => 'release',
            '--local' => true,
        ])->assertFailed();

        $this->assertSame(0, KioskAppRelease::query()->count());
    }

    #[Test]
    public function the_upload_endpoint_refuses_a_wrong_or_missing_token(): void
    {
        config(['kiosk_app.publish_token' => 'the-real-token']);

        $this->postJson(route('api.kiosk-app.releases.store'), $this->uploadPayload())
            ->assertStatus(401);

        $this->withToken('not-the-token')
            ->postJson(route('api.kiosk-app.releases.store'), $this->uploadPayload())
            ->assertStatus(401);

        $this->assertSame(0, KioskAppRelease::query()->count());
    }

    #[Test]
    public function the_upload_endpoint_is_off_until_a_token_is_configured(): void
    {
        config(['kiosk_app.publish_token' => '']);

        // An unconfigured site must not accept a build even from a caller that
        // sends an empty token back at it.
        $this->withToken('')
            ->postJson(route('api.kiosk-app.releases.store'), $this->uploadPayload())
            ->assertStatus(401);

        $this->assertSame(0, KioskAppRelease::query()->count());
    }

    #[Test]
    public function the_upload_endpoint_publishes_a_build_with_a_valid_token(): void
    {
        config(['kiosk_app.publish_token' => 'the-real-token']);

        $this->withToken('the-real-token')
            ->post(route('api.kiosk-app.releases.store'), $this->uploadPayload())
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('release.terminalType', KioskLink::TYPE_CHECK_IN)
            ->assertJsonPath('release.versionCode', 14)
            ->assertJsonPath('release.published', true);

        $release = KioskAppRelease::query()->firstOrFail();
        $this->assertSame('1.4.0', $release->version_name);
        Storage::disk(KioskAppRelease::STORAGE_DISK)->assertExists($release->file_path);
    }

    /**
     * @return array<string, mixed>
     */
    private function uploadPayload(): array
    {
        return [
            'terminal_type' => KioskLink::TYPE_CHECK_IN,
            'version_name' => '1.4.0',
            'version_code' => 14,
            'apk' => UploadedFile::fake()->create(
                'app-checkin-release.apk',
                120,
                'application/vnd.android.package-archive'
            ),
        ];
    }

    /**
     * Write the APK plus the output-metadata.json the Android Gradle plugin
     * produces beside it, so the command sees exactly what a real build leaves.
     */
    private function writeBuild(
        string $flavor,
        string $buildType,
        int $versionCode,
        string $versionName,
        string $body = 'apk-bytes'
    ): void {
        $directory = $this->buildDirectory.'/'.$flavor.'/'.$buildType;
        File::ensureDirectoryExists($directory);

        $outputFile = 'app-'.$flavor.'-'.$buildType.'.apk';
        File::put($directory.'/'.$outputFile, $body);
        File::put($directory.'/output-metadata.json', json_encode([
            'version' => 3,
            'artifactType' => ['type' => 'APK', 'kind' => 'Directory'],
            'applicationId' => 'com.gymsoftware.kioskwebview.'.$flavor,
            'variantName' => $flavor.ucfirst($buildType),
            'elements' => [[
                'type' => 'SINGLE',
                'filters' => [],
                'attributes' => [],
                'versionCode' => $versionCode,
                'versionName' => $versionName,
                'outputFile' => $outputFile,
            ]],
            'elementType' => 'File',
        ], JSON_PRETTY_PRINT));
    }
}
