<?php

namespace Tests\Feature;

use App\Jobs\CheckStockLevels;
use App\Models\Gym;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CheckStockLevelsJobTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_logs_a_low_stock_alert_for_the_gym_owner_using_current_inventory_columns(): void
    {
        $gym = Gym::factory()->create(['is_active' => true]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $product = Product::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'track_inventory' => true,
            'stock_quantity' => 2,
            'low_stock_threshold' => 5,
        ]);

        Log::spy();

        (new CheckStockLevels())->handle();

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(function (string $message, array $context) use ($gym, $owner, $product): bool {
                return $message === 'CheckStockLevels: Low stock alert'
                    && (int) ($context['gym_id'] ?? 0) === (int) $gym->id
                    && (int) ($context['owner_id'] ?? 0) === (int) $owner->id
                    && (int) ($context['product_id'] ?? 0) === (int) $product->id
                    && (int) ($context['reorder_level'] ?? -1) === 5;
            });
    }
}
