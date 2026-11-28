<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReachAccessControlTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function reach_is_hidden_when_disabled_and_owner_only_when_enabled(): void
    {
        $disabledPackage = GymPackage::query()->create([
            'code' => 'reach-disabled',
            'name' => 'Reach Disabled',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'reach_enabled' => false,
                'reach' => false,
            ],
        ]);

        $enabledPackage = GymPackage::query()->create([
            'code' => 'reach-enabled',
            'name' => 'Reach Enabled',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'reach_enabled' => true,
                'reach' => true,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $disabledPackage->id,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $trainer = User::factory()->trainer()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        // Reach disabled => even owner is blocked.
        $this->actingAs($owner)
            ->get('/reach/campaigns')
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error');

        $this->actingAs($owner)
            ->get('/reach/templates')
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error');

        // Switch the gym onto a package that includes Reach.
        $gym->update([
            'gym_package_id' => $enabledPackage->id,
        ]);

        // Owner can access.
        $this->actingAs($owner)->get('/reach/campaigns')->assertStatus(200);
        $this->actingAs($owner)->get('/reach/templates')->assertStatus(200);
        $this->actingAs($owner)->get('/reach/automations')->assertStatus(200);

        // Trainer is blocked (owner-only).
        $this->actingAs($trainer)->get('/reach/campaigns')->assertStatus(403);
        $this->actingAs($trainer)->get('/reach/templates')->assertStatus(403);
        $this->actingAs($trainer)->get('/reach/automations')->assertStatus(403);
    }
}
