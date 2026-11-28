<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Gym;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Support\Geo\CountryLocales;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Everything the shop screens (/pos/products) need, in one JSON blob.
 *
 * Two shapes come out of here: the list, and the form for one product. They
 * share the category list, the currency and the field rules, so they share a
 * builder.
 *
 * Nothing on the till is visible until a product has `show_on_pos` set, and
 * until this screen existed there was nowhere in gym-software to set it.
 */
class PosProductsPayload
{
    /** Rows per page on the list. */
    public const PER_PAGE = 24;

    /** Why stock was adjusted, in the words a receptionist would use. */
    public const STOCK_REASONS = [
        'delivery' => 'Stock delivered',
        'count' => 'Stock count correction',
        'damaged' => 'Damaged or out of date',
        'staff' => 'Staff or gym use',
        'other' => 'Something else',
    ];

    /**
     * The list screen.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function buildList(Gym $gym, User $viewer, LengthAwarePaginator $products, array $filters): array
    {
        return [
            'mode' => 'list',
            'gym' => $this->gym($gym),
            'filters' => [
                'search' => (string) ($filters['search'] ?? ''),
                'categoryId' => isset($filters['category_id']) && $filters['category_id'] !== null
                    ? (int) $filters['category_id']
                    : null,
                'status' => (string) ($filters['status'] ?? 'all'),
                'sortBy' => (string) ($filters['sort_by'] ?? 'name'),
                'sortDir' => (string) ($filters['sort_dir'] ?? 'asc'),
            ],
            'products' => array_map(
                fn (Product $product): array => $this->productRow($product),
                $products->items()
            ),
            'pagination' => [
                'page' => $products->currentPage(),
                'perPage' => $products->perPage(),
                'total' => $products->total(),
                'lastPage' => $products->lastPage(),
            ],
            'categories' => $this->categories($gym),
            'summary' => $this->summary($gym),
            'statusOptions' => [
                ['value' => 'all', 'label' => 'Everything'],
                ['value' => 'on_pos', 'label' => 'On the till'],
                ['value' => 'off_pos', 'label' => 'Not on the till'],
                ['value' => 'low_stock', 'label' => 'Low or no stock'],
                ['value' => 'archived', 'label' => 'Archived'],
            ],
            'permissions' => $this->permissions($viewer),
            'urls' => $this->urls(),
        ];
    }

    /**
     * The create / edit form.
     *
     * @return array<string, mixed>
     */
    public function buildForm(Gym $gym, User $viewer, ?Product $product): array
    {
        return [
            'mode' => 'form',
            'gym' => $this->gym($gym),
            'product' => $product === null ? null : $this->productForm($product),
            'categories' => $this->categories($gym),
            'stockReasons' => $this->stockReasonOptions(),
            'permissions' => $this->permissions($viewer),
            'urls' => $this->urls($product),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function gym(Gym $gym): array
    {
        return [
            'id' => (int) $gym->id,
            'name' => (string) $gym->name,
            'currency' => strtoupper((string) ($gym->currency ?: 'GBP')),
            'currencySymbol' => CountryLocales::currencySymbol((string) ($gym->currency ?: 'GBP')),
        ];
    }

    /**
     * @return array<string, bool>
     */
    private function permissions(User $viewer): array
    {
        return [
            'canManage' => $viewer->can('manage-products'),
            'canManageSettings' => $viewer->can('manage-settings'),
        ];
    }

    /**
     * One row on the list.
     *
     * Prices are cast decimal:2 in the model, which serialises them as strings,
     * so every money field is cast to a float here. A string price reaches the
     * page as "4.50" and quietly breaks any arithmetic done on it.
     *
     * @return array<string, mixed>
     */
    private function productRow(Product $product): array
    {
        return [
            'id' => (int) $product->id,
            'name' => (string) $product->name,
            'sku' => (string) ($product->sku ?? ''),
            'barcode' => (string) ($product->barcode ?? ''),
            'categoryId' => $product->product_category_id === null ? null : (int) $product->product_category_id,
            'categoryName' => (string) ($product->category?->name ?? ''),
            'price' => (float) $product->price,
            'priceExcludingTax' => round((float) $product->price_excluding_tax, 2),
            'priceIncludesTax' => (bool) $product->price_includes_tax,
            'memberPrice' => $product->member_price === null ? null : (float) $product->member_price,
            'taxRate' => (float) $product->tax_rate,
            'showOnPos' => (bool) $product->show_on_pos,
            'isActive' => (bool) $product->is_active,
            'isArchived' => $product->trashed(),
            'tracksStock' => (bool) $product->track_inventory,
            'stockQuantity' => (int) $product->stock_quantity,
            'lowStockThreshold' => (int) $product->low_stock_threshold,
            'isLowStock' => $product->track_inventory && $product->isLowStock(),
            'isOutOfStock' => $product->track_inventory && (int) $product->stock_quantity <= 0,
            'hasImage' => trim((string) ($product->image_path ?? '')) !== '',
            'imageUrl' => trim((string) ($product->image_path ?? '')) === ''
                ? null
                : route('pos.products.image', ['product' => $product->id]),
            'editUrl' => route('pos.products.edit', ['product' => $product->id]),
        ];
    }

    /**
     * The whole product, as the form edits it.
     *
     * @return array<string, mixed>
     */
    private function productForm(Product $product): array
    {
        return $this->productRow($product) + [
            'description' => (string) ($product->description ?? ''),
            'costPrice' => $product->cost_price === null ? null : (float) $product->cost_price,
            'eligibleForMemberDiscount' => (bool) $product->eligible_for_member_discount,
            'memberDiscountPercentage' => $product->member_discount_percentage === null
                ? null
                : (float) $product->member_discount_percentage,
            'allowBackorder' => (bool) $product->allow_backorder,
            'displayOrder' => (int) $product->display_order,
            'stockHistory' => $this->stockHistory($product),
        ];
    }

    /**
     * The last few stock changes, so the form can show what has been happening
     * rather than just a number.
     *
     * @return array<int, array<string, mixed>>
     */
    private function stockHistory(Product $product): array
    {
        return DB::table('stock_adjustments')
            ->leftJoin('users', 'users.id', '=', 'stock_adjustments.adjusted_by')
            ->where('stock_adjustments.gym_id', (int) $product->gym_id)
            ->where('stock_adjustments.product_id', (int) $product->id)
            ->orderByDesc('stock_adjustments.created_at')
            ->limit(10)
            ->get([
                'stock_adjustments.quantity_change',
                'stock_adjustments.new_quantity',
                'stock_adjustments.reason',
                'stock_adjustments.notes',
                'stock_adjustments.created_at',
                'users.name as adjusted_by_name',
            ])
            ->map(static fn (object $row): array => [
                'change' => (int) $row->quantity_change,
                'newQuantity' => (int) $row->new_quantity,
                'reason' => (string) $row->reason,
                'reasonLabel' => self::STOCK_REASONS[(string) $row->reason] ?? (string) $row->reason,
                'notes' => (string) ($row->notes ?? ''),
                'at' => (string) $row->created_at,
                'byName' => (string) ($row->adjusted_by_name ?? ''),
            ])
            ->values()
            ->all();
    }

    /**
     * The gym's categories, in the order they show on the till.
     *
     * Read here rather than through ProductService::getCategories, which orders
     * by a sort_order column product_categories does not have — the column is
     * display_order, and the query fails outright.
     *
     * @return array<int, array<string, mixed>>
     */
    public function categories(Gym $gym): array
    {
        return ProductCategory::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->withCount(['products as products_count' => static fn ($query) => $query->whereNull('deleted_at')])
            ->orderBy('display_order')
            ->orderBy('name')
            ->get()
            ->map(static fn (ProductCategory $category): array => [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
                'description' => (string) ($category->description ?? ''),
                'color' => (string) ($category->color ?: '#6b7280'),
                'displayOrder' => (int) $category->display_order,
                'isActive' => (bool) $category->is_active,
                'productsCount' => (int) ($category->products_count ?? 0),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function summary(Gym $gym): array
    {
        $gymId = (int) $gym->id;

        $base = static fn () => Product::query()->withoutGlobalScope('gym')->where('gym_id', $gymId);

        return [
            'total' => $base()->count(),
            'onPos' => $base()->where('show_on_pos', true)->where('is_active', true)->count(),
            'lowStock' => $base()
                ->where('is_active', true)
                ->where('track_inventory', true)
                ->whereColumn('stock_quantity', '<=', 'low_stock_threshold')
                ->count(),
            'archived' => Product::query()
                ->withoutGlobalScope('gym')
                ->onlyTrashed()
                ->where('gym_id', $gymId)
                ->count(),
        ];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function stockReasonOptions(): array
    {
        $options = [];

        foreach (self::STOCK_REASONS as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private function urls(?Product $product = null): array
    {
        $urls = [
            'index' => route('pos.products.index'),
            'data' => route('pos.products.data'),
            'create' => route('pos.products.create'),
            'store' => route('pos.products.store'),
            'barcode' => route('pos.products.barcode'),
            'categories' => route('pos.products.categories'),
            'categoriesStore' => route('pos.products.categories.store'),
            'categoryUpdate' => route('pos.products.categories.update', ['category' => 0]),
            'till' => route('pos.index'),
            'settings' => route('pos.settings.index'),
        ];

        if ($product !== null) {
            $urls['update'] = route('pos.products.update', ['product' => $product->id]);
            $urls['stock'] = route('pos.products.stock', ['product' => $product->id]);
            $urls['imageUpload'] = route('pos.products.image.upload', ['product' => $product->id]);
            $urls['destroy'] = route('pos.products.destroy', ['product' => $product->id]);
            $urls['image'] = route('pos.products.image', ['product' => $product->id]);
        }

        return $urls;
    }
}
