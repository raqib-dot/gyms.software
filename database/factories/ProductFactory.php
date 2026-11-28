<?php

namespace Database\Factories;

use App\Models\Gym;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->words(3, true);

        return [
            'gym_id' => Gym::factory(),
            'product_category_id' => null,
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            // Ensure slug uniqueness per gym.
            'slug' => Str::slug($name) . '-' . strtolower(Str::random(6)),
            'description' => fake()->optional()->sentence(),
            'sku' => null,
            'barcode' => null,
            'price' => fake()->randomFloat(2, 1, 100),
            'cost_price' => null,
            'currency' => 'GBP',
            'tax_rate' => 20.00,
            'price_includes_tax' => true,
            'eligible_for_member_discount' => true,
            'member_discount_percentage' => null,
            'member_price' => null,
            'track_inventory' => false,
            'stock_quantity' => 0,
            'low_stock_threshold' => 5,
            'allow_backorder' => false,
            'product_type' => 'physical',
            'image_path' => null,
            'thumbnail_path' => null,
            'display_order' => 0,
            'is_featured' => false,
            'show_on_pos' => true,
            'is_active' => true,
        ];
    }
}
