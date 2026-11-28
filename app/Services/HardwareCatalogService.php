<?php

namespace App\Services;

use App\Models\ShopCategory;
use App\Models\ShopProduct;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class HardwareCatalogService
{
    public function __construct(
        private readonly ServerConnector $serverConnector,
    ) {
    }

    /**
     * @return array{categories: Collection<int, ShopCategory>, uncategorized: Collection<int, ShopProduct>, productCount: int}
     */
    public function catalog(): array
    {
        if ($this->shouldUseLocalCatalog()) {
            return $this->localCatalog();
        }

        try {
            $response = $this->serverConnector
                ->toAdmin()
                ->timeout(15)
                ->get('/api/internal/shop/hardware');

            if (!$response->successful() || !(bool) $response->json('success')) {
                return $this->emptyCatalog();
            }

            $payload = $response->json('catalog');
            if (! is_array($payload)) {
                return $this->emptyCatalog();
            }

            return $this->hydrateCatalog($payload);
        } catch (\Throwable) {
            return $this->emptyCatalog();
        }
    }

    /**
     * @return array{categories: Collection<int, ShopCategory>, uncategorized: Collection<int, ShopProduct>, productCount: int}
     */
    public function localCatalog(): array
    {
        $catalogConnection = $this->catalogConnection();

        if ($catalogConnection === null) {
            return $this->emptyCatalog();
        }

        $productsByCategory = ShopProduct::on($catalogConnection)
            ->active()
            ->whereNotNull('shop_category_id')
            ->ordered()
            ->get()
            ->groupBy('shop_category_id');

        $categories = ShopCategory::on($catalogConnection)
            ->active()
            ->ordered()
            ->get()
            ->map(function (ShopCategory $category) use ($productsByCategory): ShopCategory {
                $category->setRelation(
                    'activeProducts',
                    $productsByCategory->get($category->id, collect())->values()
                );

                return $category;
            })
            ->filter(fn (ShopCategory $category): bool => $category->activeProducts->isNotEmpty())
            ->values();

        $uncategorized = ShopProduct::on($catalogConnection)
            ->whereNull('shop_category_id')
            ->active()
            ->ordered()
            ->get();

        return $this->withProductCount($categories, $uncategorized);
    }

    private function shouldUseLocalCatalog(): bool
    {
        return (string) config('cluster.node_role', 'admin') === 'admin';
    }

    private function catalogConnection(): ?string
    {
        $connection = (new ShopCategory())->getConnectionName() ?: DB::getDefaultConnection();

        try {
            $schema = Schema::connection($connection);

            if ($schema->hasTable('shop_categories') && $schema->hasTable('shop_products')) {
                return $connection;
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{categories: Collection<int, ShopCategory>, uncategorized: Collection<int, ShopProduct>, productCount: int}
     */
    private function hydrateCatalog(array $payload): array
    {
        $categories = collect($payload['categories'] ?? [])
            ->map(fn ($row) => is_array($row) ? $this->hydrateCategory($row) : null)
            ->filter(fn ($category): bool => $category instanceof ShopCategory)
            ->filter(fn (ShopCategory $category): bool => $category->activeProducts->isNotEmpty())
            ->values();

        $uncategorized = collect($payload['uncategorized'] ?? [])
            ->map(fn ($row) => is_array($row) ? $this->hydrateProduct($row) : null)
            ->filter(fn ($product): bool => $product instanceof ShopProduct)
            ->values();

        return $this->withProductCount($categories, $uncategorized);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function hydrateCategory(array $payload): ?ShopCategory
    {
        if (! isset($payload['id']) || ! is_numeric($payload['id'])) {
            return null;
        }

        $categoryId = (int) $payload['id'];

        $category = new ShopCategory();
        $category->forceFill([
            'id' => $categoryId,
            'name' => (string) ($payload['name'] ?? ''),
            'description' => $payload['description'] ?? null,
            'color' => $payload['color'] ?? null,
            'display_order' => isset($payload['display_order']) ? (int) $payload['display_order'] : 0,
            'is_active' => true,
        ]);
        $category->exists = true;

        $products = collect($payload['products'] ?? [])
            ->map(fn ($row) => is_array($row) ? $this->hydrateProduct($row, $categoryId) : null)
            ->filter(fn ($product): bool => $product instanceof ShopProduct)
            ->values();

        $category->setRelation('activeProducts', $products);

        return $category;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function hydrateProduct(array $payload, ?int $categoryId = null): ?ShopProduct
    {
        if (! isset($payload['id']) || ! is_numeric($payload['id'])) {
            return null;
        }

        $product = new ShopProduct();
        $product->forceFill([
            'id' => (int) $payload['id'],
            'shop_category_id' => $categoryId,
            'name' => (string) ($payload['name'] ?? ''),
            'description' => $payload['description'] ?? null,
            'description_html' => $payload['description_html'] ?? null,
            'short_description' => $payload['short_description'] ?? null,
            'price' => isset($payload['price']) ? (float) $payload['price'] : 0.0,
            'currency' => (string) ($payload['currency'] ?? 'GBP'),
            'sku' => $payload['sku'] ?? null,
            'image_url' => $payload['image_url'] ?? null,
            'is_active' => true,
            'is_featured' => (bool) ($payload['is_featured'] ?? false),
            'display_order' => isset($payload['display_order']) ? (int) $payload['display_order'] : 0,
        ]);
        $product->exists = true;

        return $product;
    }

    /**
     * @param Collection<int, ShopCategory> $categories
     * @param Collection<int, ShopProduct> $uncategorized
     * @return array{categories: Collection<int, ShopCategory>, uncategorized: Collection<int, ShopProduct>, productCount: int}
     */
    private function withProductCount(Collection $categories, Collection $uncategorized): array
    {
        $productCount = $categories->sum(
            fn (ShopCategory $category): int => $category->activeProducts->count()
        ) + $uncategorized->count();

        return [
            'categories' => $categories,
            'uncategorized' => $uncategorized,
            'productCount' => $productCount,
        ];
    }

    /**
     * @return array{categories: Collection<int, ShopCategory>, uncategorized: Collection<int, ShopProduct>, productCount: int}
     */
    private function emptyCatalog(): array
    {
        return [
            'categories' => collect(),
            'uncategorized' => collect(),
            'productCount' => 0,
        ];
    }
}
