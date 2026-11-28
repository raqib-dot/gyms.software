<?php

namespace Tests\Feature;

use App\Events\LowStockAlert;
use App\Models\Gym;
use App\Models\Product;
use App\Services\ProductService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Selling a tracked product down to its low-stock level goes through
 * adjustStock(), which dispatches LowStockAlert. The event class was missing
 * for a while, so every such sale died on "Class ... not found" before the
 * dispatcher was ever reached. These cover the crossing itself, not any
 * listener - nothing listens for this event yet.
 */
class LowStockAlertTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function crossing_the_low_stock_threshold_does_not_throw(): void
    {
        $product = $this->trackedProduct(stock: 5, threshold: 10);

        $adjusted = app(ProductService::class)->adjustStock($product->id, -1, 'sale');

        $this->assertSame(4, $adjusted->stock_quantity);
    }

    #[Test]
    public function crossing_the_low_stock_threshold_dispatches_the_alert_with_the_product(): void
    {
        Event::fake([LowStockAlert::class]);

        $product = $this->trackedProduct(stock: 5, threshold: 10);

        app(ProductService::class)->adjustStock($product->id, -1, 'sale');

        Event::assertDispatched(
            LowStockAlert::class,
            fn (LowStockAlert $event): bool => $event->product->is($product)
        );
    }

    #[Test]
    public function selling_down_to_zero_does_not_dispatch_the_alert(): void
    {
        Event::fake([LowStockAlert::class]);

        $product = $this->trackedProduct(stock: 1, threshold: 10);

        app(ProductService::class)->adjustStock($product->id, -1, 'sale');

        // Zero is out of stock, which is a different message to the owner.
        Event::assertNotDispatched(LowStockAlert::class);
    }

    #[Test]
    public function the_alert_survives_queue_serialization(): void
    {
        $product = $this->trackedProduct(stock: 5, threshold: 10);

        $revived = unserialize(serialize(new LowStockAlert($product)));

        $this->assertTrue($revived->product->is($product));
    }

    private function trackedProduct(int $stock, int $threshold): Product
    {
        return Product::factory()->create([
            'gym_id' => Gym::factory(),
            'track_inventory' => true,
            'stock_quantity' => $stock,
            'low_stock_threshold' => $threshold,
        ]);
    }
}
