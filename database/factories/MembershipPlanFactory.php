<?php

namespace Database\Factories;

use App\Models\Gym;
use App\Models\MembershipPlan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\MembershipPlan>
 */
class MembershipPlanFactory extends Factory
{
    protected $model = MembershipPlan::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->randomElement(['Basic', 'Standard', 'Premium']) . ' Plan';

        return [
            'gym_id' => Gym::factory(),
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            // Ensure slug uniqueness even if faker returns duplicate names.
            'slug' => Str::slug($name) . '-' . strtolower(Str::random(6)),
            'description' => fake()->optional()->sentence(),
            'features' => fake()->optional()->randomElements([
                'Gym floor access',
                'Classes included',
                '24/7 access',
                'Personal training discount',
            ], fake()->numberBetween(1, 3)),

            // Pricing
            'price' => fake()->randomFloat(2, 10, 200),
            'joining_fee' => 0,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'billing_interval' => 1,

            // Duration
            'duration_days' => null,
            'auto_renew' => true,
            'commitment_type' => 'rolling',
            'minimum_contract_months' => null,
            'contract_end_behaviour' => 'roll_monthly',
            'renewal_collection' => 'member_choice',

            // Features
            'allows_linked_gym_access' => false,
            'linked_gym_access_gym_ids' => null,
            'has_class_access' => true,
            'class_bookings_per_period' => null,
            'visit_limit_per_period' => null,
            'has_trainer_access' => false,
            'trainer_sessions_per_period' => null,
            'has_epos_discount' => false,
            'epos_discount_percentage' => 0,
            'access_hours' => null,
            'has_24_7_access' => false,

            // Limits
            'max_members' => null,
            'current_member_count' => 0,
            'max_access_per_day' => null,

            // Display
            'is_featured' => false,
            'display_order' => 0,
            'badge_text' => null,
            'badge_color' => null,

            // Status
            'is_active' => true,
            'is_visible' => true,
            'audience' => MembershipPlan::AUDIENCE_ANYONE,
            'available_from' => null,
            'available_until' => null,
        ];
    }

    /** A plan the gym only sells to women. */
    public function women(): static
    {
        return $this->state(fn (): array => ['audience' => MembershipPlan::AUDIENCE_WOMEN]);
    }

    /** A plan the gym only sells to men. */
    public function men(): static
    {
        return $this->state(fn (): array => ['audience' => MembershipPlan::AUDIENCE_MEN]);
    }
}
