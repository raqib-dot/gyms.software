<?php

namespace Database\Factories;

use App\Models\Feedback;
use App\Models\Gym;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<\App\Models\Feedback>
 */
class FeedbackFactory extends Factory
{
    protected $model = Feedback::class;

    public function definition(): array
    {
        $category = $this->faker->randomElement([
            'facilities',
            'cleanliness',
            'staff',
            'equipment',
            'classes',
            'general',
        ]);

        $message = $this->faker->optional(0.8)->sentence(10) ?? '';

        return [
            'uuid' => (string) Str::uuid(),
            'gym_id' => Gym::factory(),
            'user_id' => null,
            'type' => 'general',
            'subject' => $message !== ''
                ? mb_substr($message, 0, 120)
                : ucfirst($category) . ' feedback',
            'message' => $message,
            'rating' => $this->faker->numberBetween(1, 5),
            'category' => $category,
            'is_anonymous' => true,
            'wants_response' => false,
            'status' => 'new',
            'priority' => 'normal',
        ];
    }

    public function identified(int $userId): static
    {
        return $this->state(fn () => [
            'user_id' => $userId,
            'is_anonymous' => false,
        ]);
    }
}
