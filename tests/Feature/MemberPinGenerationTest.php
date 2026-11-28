<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MemberPinGenerationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function creating_a_member_without_a_pin_auto_generates_one_and_flashes_it(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($owner);

        $response = $this->post('/members', [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane.doe@example.com',
            'date_of_birth' => now()->subYears(28)->toDateString(),
            'transactional_consent' => '1',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $response->assertSessionHas('generated_pin');

        $generatedPin = (string) session('generated_pin');
        $this->assertMatchesRegularExpression('/^\d{5}$/', $generatedPin);

        $member = User::query()->where('email', 'jane.doe@example.com')->firstOrFail();
        $this->assertNotNull($member->pin_code);
        $this->assertTrue($member->verifyPin($generatedPin));
        $this->assertSame($generatedPin, $member->revealed_pin);
    }

    #[Test]
    public function staff_can_generate_a_new_pin_and_it_is_flashed_once(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'pin_code' => User::encodePinForStorage('12345'),
        ]);

        $this->actingAs($owner);

        $response = $this->post(route('members.reset-pin', $member), [
            'action' => 'generate',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $response->assertSessionHas('generated_pin');

        $generatedPin = (string) session('generated_pin');
        $this->assertMatchesRegularExpression('/^\d{5}$/', $generatedPin);

        $member->refresh();
        $this->assertTrue($member->verifyPin($generatedPin));
        $this->assertSame($generatedPin, $member->revealed_pin);
    }
}
