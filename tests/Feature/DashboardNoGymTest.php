<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardNoGymTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_returns_403_when_user_has_no_gym(): void
    {
        // Approved + active so the owner-onboarding flow does not intercept the
        // request with a redirect before the missing-gym check runs.
        $user = User::factory()->create([
            'gym_id' => null,
            'role' => 'gym_owner',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertStatus(403);
    }
}
