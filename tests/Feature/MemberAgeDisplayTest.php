<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MemberAgeDisplayTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function member_show_page_displays_age_when_date_of_birth_is_set(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-02-02'));
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'date_of_birth' => '2000-01-01',
        ]);

        $this->actingAs($owner);

        $response = $this->get(route('members.show', $member));

        $response->assertStatus(200);
        $response->assertSee('(26 years)');

        Carbon::setTestNow();
    }
}
