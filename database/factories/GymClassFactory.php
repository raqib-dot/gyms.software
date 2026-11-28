<?php

namespace Database\Factories;

use App\Models\Gym;
use App\Models\GymClass;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<GymClass>
 */
class GymClassFactory extends Factory
{
    protected $model = GymClass::class;

    public function definition(): array
    {
        $name = $this->faker->words(2, true);

        return [
            'gym_id' => Gym::factory(),
            'uuid' => (string) Str::uuid(),
            'name' => ucfirst($name),
            'slug' => Str::slug($name),
            'description' => $this->faker->sentence(),
            'short_description' => $this->faker->sentence(),
            'category' => $this->faker->randomElement(['fitness', 'strength', 'cardio', 'yoga', 'hiit']),
            'difficulty_level' => $this->faker->randomElement(['beginner', 'intermediate', 'advanced']),
            'duration_minutes' => 60,
            'max_capacity' => 10,
            'min_capacity' => 1,
            'requires_booking' => true,
            'booking_opens_hours' => 168,
            'booking_closes_hours' => 0,
            'cancellation_hours' => 24,
            'allows_waitlist' => true,
            'waitlist_max' => 5,
            'requires_membership' => false,
            'allowed_membership_plans' => null,
            'requires_equipment' => false,
            'required_equipment' => null,
            'allow_drop_in' => false,
            'drop_in_price' => 0,
            'currency' => 'GBP',
            'image_path' => null,
            'thumbnail_path' => null,
            'video_url' => null,
            'color' => '#6366f1',
            'is_featured' => false,
            'display_order' => 0,
            'is_active' => true,
            'is_visible' => true,
        ];
    }
}
