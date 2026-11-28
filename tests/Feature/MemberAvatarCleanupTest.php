<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use App\Services\MemberDeletionService;
use App\Services\SoftDeletePurgeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Profile pictures live on the public disk, where anyone with the link can
 * download them without signing in. A deleted or erased member's face must
 * not stay there.
 */
class MemberAvatarCleanupTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_a_member_takes_their_picture_off_the_public_disk(): void
    {
        Storage::fake('public');

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'avatar_path' => 'avatars/face.jpg']);
        Storage::disk('public')->put('avatars/face.jpg', 'face');

        app(MemberDeletionService::class)->deleteMember($member);

        Storage::disk('public')->assertMissing('avatars/face.jpg');
        $this->assertSoftDeleted('users', ['id' => $member->id]);
        // A restored account shows no picture rather than a broken link.
        $this->assertNull(DB::table('users')->where('id', $member->id)->value('avatar_path'));
    }

    public function test_a_picture_another_account_still_points_at_is_kept(): void
    {
        Storage::fake('public');

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'avatar_path' => 'avatars/shared.jpg']);
        User::factory()->member()->create(['gym_id' => $gym->id, 'avatar_path' => 'avatars/shared.jpg']);
        Storage::disk('public')->put('avatars/shared.jpg', 'face');

        app(MemberDeletionService::class)->deleteMember($member);

        Storage::disk('public')->assertExists('avatars/shared.jpg');
    }

    public function test_purging_deleted_accounts_takes_their_pictures_down(): void
    {
        Storage::fake('public');

        $gym = Gym::factory()->create();
        // Deleted before deletes cleared the picture.
        $gone = User::factory()->member()->create(['gym_id' => $gym->id, 'avatar_path' => 'avatars/gone.jpg']);
        DB::table('users')->where('id', $gone->id)->update(['deleted_at' => now()]);
        User::factory()->member()->create(['gym_id' => $gym->id, 'avatar_path' => 'avatars/kept.jpg']);
        Storage::disk('public')->put('avatars/gone.jpg', 'face');
        Storage::disk('public')->put('avatars/kept.jpg', 'face');

        app(SoftDeletePurgeService::class)->purgeAllSoftDeletedRows();

        $this->assertNull(DB::table('users')->where('id', $gone->id)->first());
        Storage::disk('public')->assertMissing('avatars/gone.jpg');
        Storage::disk('public')->assertExists('avatars/kept.jpg');
    }
}
