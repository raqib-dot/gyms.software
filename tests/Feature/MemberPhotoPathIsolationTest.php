<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MemberPhotoPathIsolationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function member_photo_route_rejects_cross_gym_storage_paths(): void
    {
        Storage::fake('local');
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gymA = Gym::factory()->create();
        $gymB = Gym::factory()->create();

        $ownerA = User::factory()->gymOwner()->create([
            'gym_id' => $gymA->id,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gymA->id,
            'photo_path' => 'member-photos/' . $gymB->id . '/leak.jpg',
        ]);

        Storage::disk('local')->put($member->photo_path, 'cross-gym-photo');

        $this->actingAs($ownerA)
            ->get(route('members.photo', ['member' => $member->id]))
            ->assertNotFound();
    }

    #[Test]
    public function member_photo_route_only_serves_files_from_the_member_photo_folder(): void
    {
        Storage::fake('local');
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gymA = Gym::factory()->create();
        $gymB = Gym::factory()->create();

        $ownerA = User::factory()->gymOwner()->create([
            'gym_id' => $gymA->id,
        ]);

        // A CSV import stores whatever photo path the file gives, and the
        // same disk holds every gym's logo at a path anyone can guess.
        $otherGymLogo = 'gyms/'.$gymB->id.'/logo-dark.png';
        Storage::disk('local')->put($otherGymLogo, 'another gym logo');

        $member = User::factory()->member()->create([
            'gym_id' => $gymA->id,
            'photo_path' => $otherGymLogo,
        ]);

        $this->actingAs($ownerA)
            ->get(route('members.photo', ['member' => $member->id]))
            ->assertNotFound();
        $this->assertNull($member->fresh()->photo_url);

        // The member's own photo still shows.
        $ownPhoto = 'member-photos/'.$gymA->id.'/own.jpg';
        Storage::disk('local')->put($ownPhoto, 'own photo');
        $member->forceFill(['photo_path' => $ownPhoto])->save();

        $this->actingAs($ownerA)
            ->get(route('members.photo', ['member' => $member->id]))
            ->assertOk();
        $this->assertNotNull($member->fresh()->photo_url);
    }
}
