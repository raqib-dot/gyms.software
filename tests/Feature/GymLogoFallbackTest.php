<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GymLogoFallbackTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function gym_logo_route_serves_default_logo_when_path_points_to_another_gym(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $otherGym = Gym::factory()->create();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $gym->update([
            'logo_path' => 'gyms/' . $otherGym->id . '/wrong-logo.png',
        ]);

        Storage::disk('local')->put($gym->logo_path, 'cross-gym-logo');

        $fallbackPath = public_path('images/logo-black.png');
        $this->assertTrue(is_file($fallbackPath));
        $fallbackBinary = file_get_contents($fallbackPath);
        $this->assertIsString($fallbackBinary);

        $response = $this->actingAs($owner)->get(route('gyms.logo', $gym));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'image/png');
        $this->assertSame($fallbackBinary, $response->streamedContent());
    }
}
