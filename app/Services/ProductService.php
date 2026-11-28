<?php

namespace App\Services;

use App\Models\OfflineHubEvent;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\Offline\OfflineOutboxRecorder;
use App\Events\LowStockAlert;
use App\Exceptions\ProductException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Collection;
use Illuminate\Http\UploadedFile;

class ProductService
{
    /**
     * How many callers are recording a sale that has already happened.
     * See recordingSaleAlreadyMade().
     */
    private static int $salesAlreadyMade = 0;

    /**
     * Record a sale whose money is already taken, even if the count says the
     * shelf is short.
     *
     * A till that sold while offline, or a card the reader has already
     * charged, took the money before the server saw the sale. Refusing it on
     * the stock count then left cash in the drawer, or a charged card, with no
     * sale behind it: takings, VAT and the shift's expected cash all came out
     * short. The customer has the goods, so it is the count that is wrong. It
     * may go below zero and shows as out of stock until someone counts the
     * shelf.
     *
     * Only stock taken off for a sale is let through. Anything else inside
     * the callback is checked as normal. This applies to every tracked
     * product, including one an owner counts as a limit rather than a shelf,
     * so for a paid till sale the till's own refusal at zero is the only
     * stock check left.
     *
     * @template T
     *
     * @param  callable(): T  $record
     * @return T
     */
    public static function recordingSaleAlreadyMade(callable $record): mixed
    {
        self::$salesAlreadyMade++;

        try {
            return $record();
        } finally {
            self::$salesAlreadyMade--;
        }
    }

    /**
     * Get all products for a gym
     */
    public function getProducts(
        int $gymId,
        array $filters = [],
        int $perPage = 25
    ) {
        $query = Product::where('gym_id', $gymId)
            ->with('category');

        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('sku', 'like', "%{$search}%")
                  ->orWhere('barcode', 'like', "%{$search}%");
            });
        }

        if (!empty($filters['category_id'])) {
            $query->where('product_category_id', $filters['category_id']);
        }

        if (isset($filters['is_active'])) {
            $query->where('is_active', $filters['is_active']);
        }

        if (!empty($filters['low_stock'])) {
            $query->whereRaw('stock_quantity <= low_stock_threshold');
        }

        $sortField = $filters['sort_by'] ?? 'name';
        $sortDir = $filters['sort_dir'] ?? 'asc';
        $query->orderBy($sortField, $sortDir);

        return $perPage > 0 
            ? $query->paginate($perPage)
            : $query->get();
    }

    /**
     * Get a single product
     */
    public function getProduct(int $productId, int $gymId): ?Product
    {
        return Product::where('id', $productId)
            ->where('gym_id', $gymId)
            ->with('category')
            ->first();
    }

    /**
     * Create a new product
     */
    public function createProduct(int $gymId, array $data): Product
    {
        return DB::transaction(function () use ($gymId, $data) {
            // Generate SKU if not provided
            if (empty($data['sku'])) {
                $data['sku'] = $this->generateSku($gymId, $data['name']);
            }

            // Check for duplicate SKU. An archived (soft-deleted) product still
            // holds its SKU in the unique (gym_id, sku) index, so it counts:
            // skipping it let the insert fail with a server error instead.
            if (Product::withTrashed()->where('gym_id', $gymId)->where('sku', $data['sku'])->exists()) {
                throw ProductException::duplicateSku($data['sku']);
            }

            $product = Product::create([
                'uuid' => \Illuminate\Support\Str::uuid(),
                'gym_id' => $gymId,
                'product_category_id' => $data['category_id'] ?? null,
                'name' => $data['name'],
                'sku' => $data['sku'],
                'barcode' => $data['barcode'] ?? null,
                'description' => $data['description'] ?? null,
                'price' => $data['price'],
                'cost_price' => $data['cost_price'] ?? null,
                'member_price' => $data['member_price'] ?? null,
                'tax_rate' => $data['tax_rate'] ?? 20,
                'stock_quantity' => $data['stock_quantity'] ?? 0,
                'low_stock_threshold' => $data['low_stock_threshold'] ?? 5,
                'track_inventory' => $data['track_inventory'] ?? true,
                'is_active' => $data['is_active'] ?? true,
            ]);

            Log::info('Product created', [
                'product_id' => $product->id,
                'gym_id' => $gymId,
                'sku' => $product->sku,
            ]);

            return $product;
        });
    }

    /**
     * Update a product
     */
    public function updateProduct(Product $product, array $data): Product
    {
        // Check SKU uniqueness if changed
        if (!empty($data['sku']) && $data['sku'] !== $product->sku) {
            // Archived products count too, as in createProduct().
            if (Product::withTrashed()
                ->where('gym_id', $product->gym_id)
                ->where('sku', $data['sku'])
                ->where('id', '!=', $product->id)
                ->exists()) {
                throw ProductException::duplicateSku($data['sku']);
            }
        }

        $product->update($data);

        Log::info('Product updated', [
            'product_id' => $product->id,
        ]);

        return $product->fresh();
    }

    /**
     * Delete a product
     */
    public function deleteProduct(Product $product): bool
    {
        // Check if product has been used in transactions
        $transactionCount = $product->transactionItems()->count();

        if ($transactionCount > 0) {
            // Soft delete by deactivating
            $product->update(['is_active' => false]);
            return true;
        }

        // Hard delete if never used
        $product->delete();

        Log::info('Product deleted', [
            'product_id' => $product->id,
        ]);

        return true;
    }

    /**
     * Adjust stock quantity
     */
    /**
     * Tell the gym's cloud node that a shelf moved.
     *
     * Only does anything on the offline hub; the recorder returns null
     * everywhere else, so a cloud node runs this and nothing happens.
     *
     * What travels is the change, not the new total. Two tills sell off the
     * same shelf, and while this PC is offline the front desk is still
     * selling: if this sent its own count, whichever write landed last would
     * win and the other's sales would vanish from the stock figure. Deltas
     * from both add up to the truth whatever order they arrive in.
     */
    private function queueStockChangeForCloud(Product $product, int $quantityChange): void
    {
        if ($quantityChange === 0) {
            return;
        }

        $recorder = app(OfflineOutboxRecorder::class);

        $recorder->record(
            OfflineHubEvent::TYPE_SALE,
            [$recorder->adjust('products', (string) $product->uuid, 'stock_quantity', $quantityChange)],
        );
    }

    public function adjustStock(
        int $productId,
        int $quantityChange,
        string $reason,
        ?string $notes = null
    ): Product {
        // Archived (soft-deleted) products included. A till that still had
        // one in its catalogue can sell it, and a refund can bring one back.
        // Missing it here threw after the money was taken and rolled the
        // whole sale back, even for a product whose stock is not counted.
        $product = Product::withTrashed()->findOrFail($productId);

        if (!$product->track_inventory) {
            return $product;
        }

        // The change is applied in the database, not worked out here and
        // written back: two tills selling off the same shelf at once would
        // otherwise both read 10, both write 9, and one sale would vanish from
        // the count. The "enough on the shelf" check rides on the same
        // statement for the same reason.
        //
        // A product that allows backorder may go below zero, the same rule
        // Product::hasStock() lets a sale through on. Refusing here instead
        // threw after the card had already been charged. Putting stock back
        // is never refused, even on a shelf that is still short.
        $update = Product::query()
            ->withoutGlobalScopes()
            ->whereKey($product->getKey());

        // A sale whose money is already taken goes through whatever the count
        // says. See recordingSaleAlreadyMade().
        $saleAlreadyMade = $reason === 'sale' && self::$salesAlreadyMade > 0;

        if ($quantityChange < 0 && ! $product->allow_backorder && ! $saleAlreadyMade) {
            $update->where('stock_quantity', '>=', -$quantityChange);
        }

        // The update and the read-back share a transaction: the row stays
        // locked from the UPDATE until commit, so the count read back is this
        // change's result and not another till's that landed in between.
        $newQuantity = DB::transaction(function () use ($update, $quantityChange, $product): int {
            // MySQL counts changed rows, so a zero change would read as a refusal.
            if ($quantityChange !== 0 && $update->increment('stock_quantity', $quantityChange) === 0) {
                throw ProductException::insufficientStock($product->name);
            }

            return (int) Product::query()
                ->withoutGlobalScopes()
                ->whereKey($product->getKey())
                ->value('stock_quantity');
        });
        $oldQuantity = $newQuantity - $quantityChange;

        // The low stock alert below reads the model, so give it the real count.
        $product->setAttribute('stock_quantity', $newQuantity);
        $product->syncOriginalAttribute('stock_quantity');

        $this->queueStockChangeForCloud($product, $quantityChange);

        // Log the adjustment
        DB::table('stock_adjustments')->insert([
            'product_id' => $product->id,
            'gym_id' => $product->gym_id,
            'quantity_change' => $quantityChange,
            'old_quantity' => $oldQuantity,
            'new_quantity' => $newQuantity,
            'reason' => $reason,
            'notes' => $notes,
            'adjusted_by' => auth()->id(),
            'created_at' => now(),
        ]);

        // Check for low stock alert
        if ($newQuantity <= $product->low_stock_threshold && $newQuantity > 0) {
            event(new LowStockAlert($product));
        }

        Log::info('Stock adjusted', [
            'product_id' => $product->id,
            'change' => $quantityChange,
            'new_quantity' => $newQuantity,
            'reason' => $reason,
        ]);

        return $product->fresh();
    }

    /**
     * Bulk stock update
     */
    public function bulkStockUpdate(int $gymId, array $updates): array
    {
        $results = [
            'success' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        foreach ($updates as $update) {
            try {
                $product = Product::where('gym_id', $gymId)
                    ->where('id', $update['product_id'])
                    ->firstOrFail();

                $this->adjustStock(
                    $product->id,
                    $update['quantity_change'],
                    $update['reason'] ?? 'bulk_update',
                    $update['notes'] ?? null
                );

                $results['success']++;

            } catch (\Exception $e) {
                $results['failed']++;
                $results['errors'][] = [
                    'product_id' => $update['product_id'] ?? 'unknown',
                    'error' => $e->getMessage(),
                ];
            }
        }

        return $results;
    }

    /**
     * Get low stock products
     */
    public function getLowStockProducts(int $gymId): Collection
    {
        return Product::where('gym_id', $gymId)
            ->where('is_active', true)
            ->where('track_inventory', true)
            ->whereRaw('stock_quantity <= low_stock_threshold')
            ->orderBy('stock_quantity')
            ->get();
    }

    /**
     * Upload product image
     */
    public function uploadImage(Product $product, UploadedFile $file): Product
    {
        // Delete old image if exists
        if ($product->image_path) {
            Storage::disk('gym-media')->delete($product->image_path);
        }

        $path = $file->store(
            "products/{$product->gym_id}",
            'gym-media'
        );

        $product->update(['image_path' => $path]);

        return $product->fresh();
    }

    /**
     * Get categories for a gym
     */
    public function getCategories(int $gymId): Collection
    {
        return ProductCategory::where('gym_id', $gymId)
            ->withCount(['products' => fn($q) => $q->where('is_active', true)])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * Create a category
     */
    public function createCategory(int $gymId, array $data): ProductCategory
    {
        $maxOrder = ProductCategory::where('gym_id', $gymId)->max('sort_order') ?? 0;

        return ProductCategory::create([
            'gym_id' => $gymId,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'sort_order' => $data['sort_order'] ?? $maxOrder + 1,
            'is_active' => $data['is_active'] ?? true,
        ]);
    }

    /**
     * Update a category
     */
    public function updateCategory(ProductCategory $category, array $data): ProductCategory
    {
        $category->update($data);
        return $category->fresh();
    }

    /**
     * Delete a category
     */
    public function deleteCategory(ProductCategory $category): bool
    {
        // Move products to uncategorized
        Product::where('product_category_id', $category->id)
            ->update(['product_category_id' => null]);

        $category->delete();

        return true;
    }

    /**
     * Get product by barcode
     */
    public function findByBarcode(int $gymId, string $barcode): ?Product
    {
        return Product::where('gym_id', $gymId)
            ->where('barcode', $barcode)
            ->where('is_active', true)
            ->first();
    }

    /**
     * Get product by SKU
     */
    public function findBySku(int $gymId, string $sku): ?Product
    {
        return Product::where('gym_id', $gymId)
            ->where('sku', $sku)
            ->where('is_active', true)
            ->first();
    }

    /**
     * Get inventory valuation
     */
    public function getInventoryValuation(int $gymId): array
    {
        $products = Product::where('gym_id', $gymId)
            ->where('track_inventory', true)
            ->where('is_active', true)
            ->get();

        $totalRetailValue = $products->sum(fn($p) => $p->stock_quantity * $p->price);
        $totalCostValue = $products->sum(fn($p) => $p->stock_quantity * ($p->cost_price ?? 0));

        return [
            'total_products' => $products->count(),
            'total_units' => $products->sum('stock_quantity'),
            'retail_value' => $totalRetailValue,
            'cost_value' => $totalCostValue,
            'potential_profit' => $totalRetailValue - $totalCostValue,
        ];
    }

    /**
     * Get stock history for a product
     */
    public function getStockHistory(int $productId, int $limit = 50): Collection
    {
        return DB::table('stock_adjustments')
            ->where('product_id', $productId)
            ->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get();
    }

    /**
     * Get best selling products
     */
    public function getBestSellers(int $gymId, int $limit = 10, ?int $days = 30): Collection
    {
        $from = $days ? now()->subDays($days) : null;

        $query = DB::table('transaction_items')
            ->join('transactions', 'transaction_items.transaction_id', '=', 'transactions.id')
            ->join('products', 'transaction_items.product_id', '=', 'products.id')
            ->where('transactions.gym_id', $gymId)
            ->where('transactions.status', 'completed')
            ->whereNotNull('transaction_items.product_id');

        if ($from) {
            $query->where('transactions.created_at', '>=', $from);
        }

        return $query->selectRaw('
                products.id,
                products.name,
                products.sku,
                SUM(transaction_items.quantity) as total_sold,
                SUM(transaction_items.line_total) as total_revenue
            ')
            ->groupBy('products.id', 'products.name', 'products.sku')
            ->orderByDesc('total_sold')
            ->limit($limit)
            ->get();
    }

    /**
     * Import products from CSV
     */
    public function importProducts(int $gymId, array $rows): array
    {
        $results = [
            'created' => 0,
            'updated' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        foreach ($rows as $index => $row) {
            try {
                $existing = null;
                
                if (!empty($row['sku'])) {
                    $existing = Product::where('gym_id', $gymId)
                        ->where('sku', $row['sku'])
                        ->first();
                }

                if ($existing) {
                    $this->updateProduct($existing, $row);
                    $results['updated']++;
                } else {
                    $this->createProduct($gymId, $row);
                    $results['created']++;
                }

            } catch (\Exception $e) {
                $results['failed']++;
                $results['errors'][] = [
                    'row' => $index + 1,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return $results;
    }

    // Helper methods

    protected function generateSku(int $gymId, string $name): string
    {
        $prefix = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $name), 0, 3));
        $random = strtoupper(substr(md5(uniqid()), 0, 4));

        $sku = "{$prefix}-{$random}";

        // Ensure uniqueness
        $count = 1;
        $originalSku = $sku;
        // Archived products still hold their SKU in the unique index.
        while (Product::withTrashed()->where('gym_id', $gymId)->where('sku', $sku)->exists()) {
            $sku = "{$originalSku}-{$count}";
            $count++;
        }

        return $sku;
    }
}