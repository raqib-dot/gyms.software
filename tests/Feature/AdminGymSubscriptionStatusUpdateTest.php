<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminGymSubscriptionStatusUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_software_admin_can_update_gym_subscription_status(): void
    {
        $gym = Gym::factory()->create([
            'subscription_status' => 'trial',
        ]);

        $admin = User::factory()->create([
            'role' => 'software_admin',
        ]);

        $this->actingAs($admin)
            ->put(route('admin.gyms.update', $gym), $this->editPayload($gym, 'active'))
            ->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        $this->assertSame('active', $gym->fresh()->subscription_status);
    }

    public function test_a_gym_with_a_stripe_subscription_cannot_be_set_to_cancelled(): void
    {
        $gym = Gym::factory()->create([
            'subscription_status' => 'active',
            'stripe_subscription_id' => 'sub_123',
        ]);

        $admin = User::factory()->create([
            'role' => 'software_admin',
        ]);

        $this->actingAs($admin)
            ->from(route('admin.gyms.edit', $gym))
            ->put(route('admin.gyms.update', $gym), $this->editPayload($gym, 'cancelled', ['name' => 'Renamed Gym']))
            ->assertRedirect(route('admin.gyms.edit', $gym))
            ->assertSessionHasErrors('subscription_status');

        $gym = $gym->fresh();
        $this->assertSame('active', $gym->subscription_status);
        $this->assertNotSame('Renamed Gym', $gym->name);

        // The Edit gym page saves over JSON.
        $this->actingAs($admin)
            ->putJson(route('admin.gyms.update', $gym), $this->editPayload($gym, 'cancelled'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('subscription_status');

        $this->assertSame('active', $gym->fresh()->subscription_status);
    }

    public function test_a_gym_with_no_stripe_subscription_can_be_set_to_cancelled(): void
    {
        $gym = Gym::factory()->create([
            'subscription_status' => 'active',
            'stripe_subscription_id' => null,
        ]);

        $admin = User::factory()->create([
            'role' => 'software_admin',
        ]);

        $this->actingAs($admin)
            ->put(route('admin.gyms.update', $gym), $this->editPayload($gym, 'cancelled'))
            ->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        $this->assertSame('cancelled', $gym->fresh()->subscription_status);
    }

    public function test_a_gym_already_cancelled_can_still_be_saved_while_it_holds_a_stripe_subscription_id(): void
    {
        $gym = Gym::factory()->create([
            'subscription_status' => 'cancelled',
            'stripe_subscription_id' => 'sub_123',
        ]);

        $admin = User::factory()->create([
            'role' => 'software_admin',
        ]);

        $this->actingAs($admin)
            ->put(route('admin.gyms.update', $gym), $this->editPayload($gym, 'cancelled', ['name' => 'Renamed Gym']))
            ->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        $this->assertSame('Renamed Gym', $gym->fresh()->name);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function editPayload(Gym $gym, string $subscriptionStatus, array $overrides = []): array
    {
        return array_merge([
            'slug' => $gym->slug,
            'name' => $gym->name,
            'email' => $gym->email,
            'phone' => $gym->phone,
            'website' => $gym->website,
            'description' => $gym->description,
            'address_line_1' => $gym->address_line_1,
            'address_line_2' => $gym->address_line_2,
            'city' => $gym->city,
            'county' => $gym->county,
            'postcode' => $gym->postcode,
            'country' => $gym->country,
            'timezone' => $gym->timezone,
            'currency' => $gym->currency,
            'subscription_status' => $subscriptionStatus,
            'trial_ends_at' => $gym->trial_ends_at?->toISOString(),
            'is_active' => 1,
        ], $overrides);
    }
}
