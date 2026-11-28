<?php

namespace Tests\Feature;

use App\Models\KioskAppRelease;
use App\Models\KioskLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Uploading a kiosk APK: an impossible version code is refused before the
 * file is stored, and a failed insert does not leave the APK behind.
 */
class AdminKioskAppUploadBoundsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(KioskAppRelease::STORAGE_DISK);
    }

    public function test_a_version_code_above_androids_limit_is_a_validation_error(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['approved_at' => now()]);

        $this->actingAs($admin)
            ->post(route('admin.kiosk-app.store'), $this->upload(99999999999))
            ->assertSessionHasErrors('version_code');

        $this->assertSame(0, KioskAppRelease::query()->count());
        $this->assertSame([], Storage::disk(KioskAppRelease::STORAGE_DISK)->allFiles());
    }

    public function test_the_largest_version_code_android_allows_uploads(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['approved_at' => now()]);

        $this->actingAs($admin)
            ->post(route('admin.kiosk-app.store'), $this->upload(2100000000))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(2100000000, KioskAppRelease::query()->firstOrFail()->version_code);
    }

    public function test_a_failed_insert_removes_the_stored_apk(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['approved_at' => now()]);

        KioskAppRelease::creating(function (): void {
            throw new \RuntimeException('insert failed');
        });

        $this->withoutExceptionHandling();

        try {
            $this->actingAs($admin)->post(route('admin.kiosk-app.store'), $this->upload(12));
            $this->fail('The insert failure should surface.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('insert failed', $exception->getMessage());
        }

        $this->assertSame([], Storage::disk(KioskAppRelease::STORAGE_DISK)->allFiles());
    }

    /**
     * @return array<string, mixed>
     */
    private function upload(int $versionCode): array
    {
        return [
            'terminal_type' => KioskLink::TYPE_CHECK_IN,
            'version_name' => '1.3.0',
            'version_code' => $versionCode,
            'apk' => UploadedFile::fake()->create(
                'app-checkin-release.apk',
                120,
                'application/vnd.android.package-archive'
            ),
        ];
    }
}
