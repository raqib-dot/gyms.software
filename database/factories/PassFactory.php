<?php

namespace Database\Factories;

use App\Models\Gym;
use App\Models\Pass;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Pass>
 */
class PassFactory extends Factory
{
    protected $model = Pass::class;

    public function definition(): array
    {
        $qty = $this->faker->numberBetween(1, 20);

        return [
            'gym_id' => Gym::factory(),
            'user_id' => User::factory(),
            'uuid' => (string) Str::uuid(),
            'type' => $this->faker->randomElement(['day', 'multi_day', 'trainer_bundle', 'class', 'trial']),
            'label' => ucfirst($this->faker->words(2, true)),
            'total_quantity' => $qty,
            'remaining' => $qty,
            'price' => $this->faker->randomFloat(2, 0, 100),
            'purchased_at' => now(),
            'activated_at' => now(),
            'expires_at' => now()->addDays(30),
            'is_active' => true,
            'notes' => null,
        ];
    }

    public function expired(): static
    {
        return $this->state([
            'is_active' => true,
            'expires_at' => now()->subDay(),
        ]);
    }
}
