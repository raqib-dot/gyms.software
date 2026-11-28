<?php

namespace Database\Factories;

use App\Models\Gym;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Gym>
 */
class GymFactory extends Factory
{
    protected $model = Gym::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->company() . ' Gym';

        return [
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            // Ensure slug uniqueness even if faker returns the same company name.
            'slug' => Str::slug($name) . '-' . strtolower(Str::random(6)),
            'email' => fake()->companyEmail(),
            'phone' => fake()->phoneNumber(),
            'country' => 'GB',
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'locale' => 'en_GB',
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addMonthNoOverflow(),
            'is_active' => true,
        ];
    }

    public function subscribed(): static
    {
        return $this->state(fn () => [
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);
    }
}
