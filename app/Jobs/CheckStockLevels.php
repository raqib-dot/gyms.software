<?php

namespace App\Jobs;

use App\Models\Gym;
use App\Models\Product;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Check stock levels and alert owners for low inventory
 * 
 * Per spec: POS terminal alerts for low stock
 * - Alert when product stock falls below reorder_level
 * - Notify gym owner
 */
class CheckStockLevels implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $startTime = now();
        $alerts = [];

        Log::info('CheckStockLevels: Starting stock level check');

        // Find products with stock below reorder level
        Gym::where('is_active', true)->chunk(10, function ($gyms) use (&$alerts) {
            foreach ($gyms as $gym) {
                $lowStockProducts = Product::where('gym_id', $gym->id)
                    ->where('is_active', true)
                    ->where('track_inventory', true)
                    ->whereColumn('stock_quantity', '<=', 'low_stock_threshold')
                    ->where('stock_quantity', '>=', 0) // Not already out of stock notification
                    ->get();

                if ($lowStockProducts->isEmpty()) {
                    continue;
                }

                foreach ($lowStockProducts as $product) {
                    $alerts[] = [
                        'gym_id' => $gym->id,
                        'gym_name' => $gym->name,
                        'product_id' => $product->id,
                        'product_name' => $product->name,
                        'current_stock' => $product->stock_quantity,
                        'reorder_level' => $product->low_stock_threshold,
                    ];

                    // Notify owner
                    $this->notifyLowStock($gym, $product);
                }
            }
        });

        Log::info('CheckStockLevels: Completed stock level check', [
            'duration_seconds' => now()->diffInSeconds($startTime),
            'alerts_count' => count($alerts),
        ]);
    }

    /**
     * Notify gym owner about low stock.
     */
    protected function notifyLowStock(Gym $gym, Product $product): void
    {
        try {
            $owner = $gym->owners()
                ->where('is_active', true)
                ->orderBy('id')
                ->first();
            
            if (!$owner) {
                return;
            }

            // Log the notification (actual email/SMS would use Laravel Notification)
            Log::warning('CheckStockLevels: Low stock alert', [
                'gym_id' => $gym->id,
                'owner_id' => $owner->id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'current_stock' => $product->stock_quantity,
                'reorder_level' => $product->low_stock_threshold,
            ]);

            // TODO: Send notification via Laravel Notification system
            // $owner->notify(new LowStockNotification($product));

        } catch (\Exception $e) {
            Log::error('CheckStockLevels: Failed to notify owner', [
                'gym_id' => $gym->id,
                'product_id' => $product->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The job failed to process.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('CheckStockLevels: Job failed', [
            'error' => $exception->getMessage(),
        ]);
    }
}
