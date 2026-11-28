<?php

namespace Database\Factories;

use App\Models\Gym;
use App\Models\ProductCategory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class ProductCategoryFactory extends Factory
{
    protected $model = ProductCategory::class;

    public function definition(): array
    {
        $name = $this->faker->unique()->words(2, true);

        return [
            'gym_id' => Gym::factory(),
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'slug' => Str::slug($name),
            'description' => $this->faker->optional()->sentence(),
            'image_path' => null,
            'color' => '#6b7280',
            'display_order' => 0,
            'is_active' => true,
        ];
    }
}
