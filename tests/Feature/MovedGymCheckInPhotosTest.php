<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use App\Models\User;
use App\Models\WebcamCapture;
use App\Services\DatabaseCleanupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A gym gets a new id when it moves node. Its check-in photos kept the paths
 * from the old node (gyms/{old id}/check-in-captures/...), and a member purge
 * only deletes photos in the gym's own folder, so after a move the photos of
 * deleted members stayed on disk with nothing pointing at them.
 */
class MovedGymCheckInPhotosTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_move_puts_check_in_photos_in_the_gyms_own_folder(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $oldPath = 'gyms/999/check-in-captures/2026/09/01/capture_a.jpg';
        $olderLayout = 'webcam-captures/999/2025/12/01/capture_b.jpg';

        // As the data package leaves the rows: paths still name the old id.
        $capture = $this->capture($gym, null, $oldPath);
        $older = $this->capture($gym, null, $olderLayout);

        // Another gym's row with the same path here is never touched.
        $otherGym = Gym::factory()->create();
        $stranger = $this->capture($otherGym, null, $oldPath);

        foreach ([1, 2] as $run) {
            $this->postJson('/api/internal/tenants/import-photos', [
                'gym_uuid' => $gym->uuid,
                'encoding' => 'json',
                'data' => json_encode([
                    'member_photos' => [],
                    'webcam_photos' => [
                        ['capture_id' => 1, 'path' => $oldPath, 'data' => base64_encode('face-a')],
                        ['capture_id' => 2, 'path' => $olderLayout, 'data' => base64_encode('face-b')],
                    ],
                    'gym_media' => [],
                    'support_attachments' => [],
                ], JSON_THROW_ON_ERROR),
            ])->assertOk()->assertJsonPath('webcam_photos_imported', 2);

            $newPath = "gyms/{$gym->id}/check-in-captures/2026/09/01/capture_a.jpg";
            $newOlder = "webcam-captures/{$gym->id}/2025/12/01/capture_b.jpg";

            $this->assertSame($newPath, $capture->fresh()->local_path, "run {$run}");
            $this->assertSame($newPath, $capture->fresh()->s3_key, "run {$run}");
            $this->assertSame($newOlder, $older->fresh()->local_path, "run {$run}");
            $this->assertSame('face-a', Storage::disk('local')->get($newPath));
            $this->assertSame('face-b', Storage::disk('local')->get($newOlder));
            Storage::disk('local')->assertMissing($oldPath);
        }

        $this->assertSame($oldPath, $stranger->fresh()->local_path);
    }

    #[Test]
    public function purging_a_member_of_a_moved_gym_deletes_their_photos_from_the_old_id_folder(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $neighbourGym = Gym::factory()->create();
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);

        // No gym on this node has this id, so nobody else can own that folder.
        $goneId = (int) DB::table('gyms')->max('id') + 1000;
        $moved = "gyms/{$goneId}/check-in-captures/2026/09/01/capture_1.jpg";
        $movedOlder = "webcam-captures/{$goneId}/2025/12/01/capture_2.jpg";
        // Another gym here has this id: the folder may be its own, so the photo stays.
        $inNeighbourFolder = "gyms/{$neighbourGym->id}/check-in-captures/2026/09/01/capture_3.jpg";

        foreach ([$moved, $movedOlder, $inNeighbourFolder] as $path) {
            Storage::disk('local')->put($path, 'x');
            $this->capture($gym, $member, $path);
        }

        $member->delete();
        DB::table('users')->where('id', $member->id)->update(['deleted_at' => now()->subDays(60)]);

        $counts = app(DatabaseCleanupService::class)->cleanupGym((int) $gym->id, 30);

        $this->assertSame(1, $counts['users'] ?? null);
        Storage::disk('local')->assertMissing($moved);
        Storage::disk('local')->assertMissing($movedOlder);
        Storage::disk('local')->assertExists($inNeighbourFolder);
        $this->assertSame(0, WebcamCapture::withoutGlobalScopes()->where('user_id', $member->id)->count());
    }

    private function capture(Gym $gym, ?User $member, string $path): WebcamCapture
    {
        return WebcamCapture::withoutGlobalScopes()->create([
            'gym_id' => $gym->id,
            'user_id' => $member?->id,
            's3_key' => $path,
            'local_path' => $path,
            'reason' => 'security_check',
            'captured_at' => now(),
            'reviewed' => false,
        ]);
    }
}
