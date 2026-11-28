<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UserPhotoUrlAttributeTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_returns_null_when_photo_file_is_missing(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'photo_path' => 'member-photos/' . $gym->id . '/missing.jpg',
        ]);

        $this->assertNull($member->photo_url);
    }

    #[Test]
    public function it_returns_route_when_photo_file_exists_and_path_matches_gym(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'photo_path' => 'member-photos/' . $gym->id . '/ok.jpg',
        ]);
        Storage::disk('local')->put($member->photo_path, 'photo');

        $this->assertNotNull($member->photo_url);
        $this->assertStringContainsString('/members/' . $member->id . '/photo', (string) $member->photo_url);
    }
}
