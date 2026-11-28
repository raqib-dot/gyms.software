<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ReadsMembersPayload;
use Tests\TestCase;

class MembersIndexShowsPhotoTest extends TestCase
{
    use RefreshDatabase, ReadsMembersPayload;

    #[Test]
    public function members_index_renders_photo_thumbnail_when_available()
    {
        Storage::fake('local');
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $photoMember = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'first_name' => 'Paula',
            'last_name' => 'Zane',
            'photo_path' => 'member-photos/' . $gym->id . '/test.jpg',
        ]);
        Storage::disk('local')->put($photoMember->photo_path, 'photo');

        $noPhotoMember = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'first_name' => 'Quinn',
            'last_name' => 'Xavier',
            'photo_path' => null,
        ]);

        $this->actingAs($owner);

        $response = $this->get('/members');

        $response->assertStatus(200);

        $withPhoto = $this->memberRow($response, $photoMember->full_name);
        $this->assertNotNull($withPhoto, 'The member with a photo was missing from the payload.');
        $this->assertSame($photoMember->photo_url, $withPhoto['photo_url']);

        $withoutPhoto = $this->memberRow($response, $noPhotoMember->full_name);
        $this->assertNotNull($withoutPhoto, 'The member without a photo was missing from the payload.');
        $this->assertNull($withoutPhoto['photo_url']);
        $this->assertSame('QX', $withoutPhoto['initials']);
    }
}
