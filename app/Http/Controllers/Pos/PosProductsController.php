<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pos;

use App\Exceptions\ProductException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesPosContext;
use App\Models\Gym;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\PosProductsPayload;
use App\Services\ProductService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The shop: what is on sale, what it costs and how much of it is left.
 *
 * Nothing shows on a till until a product has `show_on_pos` set, and before
 * this screen there was nowhere in gym-software to create a product at all —
 * the catalogue could only be seeded from the database.
 *
 * Every write goes through App\Services\ProductService so stock lands in
 * stock_adjustments and the low-stock alert still fires. The list query is
 * built here because the service's filters cannot express the two questions
 * this screen exists to answer: what is on the till, and what is archived.
 */
class PosProductsController extends Controller
{
    use ResolvesPosContext;

    public function __construct(
        private readonly ProductService $products,
        private readonly PosProductsPayload $payload,
    ) {
    }

    /**
     * The list.
     */
    public function index(Request $request): View
    {
        Gate::authorize('manage-products');

        $gym = $this->currentGym($request);
        $filters = $this->filters($request);

        $posProductsPayload = $this->payload->buildList(
            $gym,
            $request->user(),
            $this->paginate($gym, $filters),
            $filters
        );

        return view('pos.products.page', compact('posProductsPayload'));
    }

    /**
     * The same list as JSON, for searching and paging without a reload.
     */
    public function data(Request $request): JsonResponse
    {
        Gate::authorize('manage-products');

        $gym = $this->currentGym($request);
        $filters = $this->filters($request);

        return $this->posOk([
            'payload' => $this->payload->buildList(
                $gym,
                $request->user(),
                $this->paginate($gym, $filters),
                $filters
            ),
        ]);
    }

    /**
     * The new product form.
     */
    public function create(Request $request): View
    {
        Gate::authorize('manage-products');

        $gym = $this->currentGym($request);

        $posProductsPayload = $this->payload->buildForm($gym, $request->user(), null);

        return view('pos.products.page', compact('posProductsPayload'));
    }

    /**
     * The edit form.
     */
    public function edit(Request $request, int $product): View
    {
        Gate::authorize('manage-products');

        $gym = $this->currentGym($request);
        $model = $this->findProduct($gym, $product);

        $this->authorize('view', $model);

        $posProductsPayload = $this->payload->buildForm($gym, $request->user(), $model);

        return view('pos.products.page', compact('posProductsPayload'));
    }

    /**
     * Create a product.
     */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('manage-products');

        $gym = $this->currentGym($request);
        $data = $this->validateProduct($request, $gym, null);

        try {
            $product = $this->products->createProduct((int) $gym->id, [
                'name' => $data['name'],
                'sku' => $data['sku'] ?? null,
                'barcode' => $data['barcode'] ?? null,
                'description' => $data['description'] ?? null,
                'category_id' => $data['product_category_id'] ?? null,
                'price' => $data['price'],
                'cost_price' => $data['cost_price'] ?? null,
                'member_price' => $data['member_price'] ?? null,
                'tax_rate' => $data['tax_rate'],
                'stock_quantity' => $data['stock_quantity'] ?? 0,
                'low_stock_threshold' => $data['low_stock_threshold'] ?? 5,
                'track_inventory' => $data['track_inventory'] ?? false,
                'is_active' => $data['is_active'] ?? true,
            ]);

            // createProduct writes the fields the original stock screens knew
            // about. The rest — including show_on_pos, without which the till
            // never shows the product — is saved straight after.
            $product = $this->products->updateProduct($product, $this->remainingAttributes($gym, $data));
        } catch (ProductException $failure) {
            return $this->posFail($this->productExceptionMessage($failure));
        }

        return $this->posOk([
            'product' => $this->productResponse($product),
            'message' => 'Product saved.',
            'redirect' => route('pos.products.edit', ['product' => $product->id]),
        ], 201);
    }

    /**
     * Save a product.
     */
    public function update(Request $request, int $product): JsonResponse
    {
        Gate::authorize('manage-products');

        $gym = $this->currentGym($request);
        $model = $this->findProduct($gym, $product);

        $this->authorize('view', $model);

        $data = $this->validateProduct($request, $gym, $model);

        $attributes = $this->remainingAttributes($gym, $data) + [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'barcode' => $this->blankToNull($data['barcode'] ?? null),
            'price' => (float) $data['price'],
            'cost_price' => $this->numberOrNull($data['cost_price'] ?? null),
            'member_price' => $this->numberOrNull($data['member_price'] ?? null),
            'tax_rate' => (float) $data['tax_rate'],
            'track_inventory' => (bool) ($data['track_inventory'] ?? false),
            'low_stock_threshold' => (int) ($data['low_stock_threshold'] ?? 5),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];

        $sku = trim((string) ($data['sku'] ?? ''));
        if ($sku !== '') {
            $attributes['sku'] = $sku;
        }

        try {
            $model = $this->products->updateProduct($model, $attributes);
        } catch (ProductException $failure) {
            return $this->posFail($this->productExceptionMessage($failure));
        }

        return $this->posOk([
            'product' => $this->productResponse($model),
            'message' => 'Product saved.',
        ]);
    }

    /**
     * Add stock, take stock off, or correct the count after a stocktake.
     *
     * Always through ProductService::adjustStock: it writes the stock_adjustments
     * row and fires the low-stock alert, and a direct write would do neither.
     */
    public function adjustStock(Request $request, int $product): JsonResponse
    {
        Gate::authorize('manage-products');

        $gym = $this->currentGym($request);
        $model = $this->findProduct($gym, $product);

        $this->authorize('view', $model);

        $data = $request->validate([
            'mode' => ['required', Rule::in(['add', 'remove', 'set'])],
            'quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'reason' => ['required', Rule::in(array_keys(PosProductsPayload::STOCK_REASONS))],
            'notes' => ['nullable', 'string', 'max:255'],
        ], [
            'mode.required' => 'Choose whether you are adding stock, taking some off, or setting the count.',
            'quantity.required' => 'Enter how many.',
            'quantity.integer' => 'Enter a whole number.',
            'quantity.min' => 'Enter a number of items, not a negative.',
            'reason.required' => 'Say why the stock changed.',
            'reason.in' => 'Say why the stock changed.',
        ]);

        if (! $model->track_inventory) {
            return $this->posFail('This product is not set to track stock. Turn stock tracking on first.');
        }

        $quantity = (int) $data['quantity'];
        $change = match ($data['mode']) {
            'add' => $quantity,
            'remove' => -$quantity,
            default => $quantity - (int) $model->stock_quantity,
        };

        if ($change === 0) {
            return $this->posOk([
                'product' => $this->productResponse($model),
                'message' => 'Nothing changed — the count is already '.$model->stock_quantity.'.',
            ]);
        }

        try {
            $model = $this->products->adjustStock(
                (int) $model->id,
                $change,
                (string) $data['reason'],
                $this->blankToNull($data['notes'] ?? null)
            );
        } catch (ProductException $failure) {
            return $this->posFail($this->productExceptionMessage($failure));
        }

        return $this->posOk([
            'product' => $this->productResponse($model),
            'message' => 'Stock is now '.$model->stock_quantity.'.',
        ]);
    }

    /**
     * Upload a picture for the catalogue tile.
     *
     * The file is kept on the local disk under the gym's own folder and served
     * back through pos.products.image, the same way gym logos are handled.
     * ProductService::uploadImage writes to the private S3 media bucket, which
     * the catalogue has no signed URL for, so the path is saved through
     * updateProduct instead and the bytes stay where this app can read them.
     */
    public function uploadImage(Request $request, int $product): JsonResponse
    {
        Gate::authorize('manage-products');

        $gym = $this->currentGym($request);
        $model = $this->findProduct($gym, $product);

        $this->authorize('view', $model);

        $request->validate([
            'image' => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:2048'],
        ], [
            'image.required' => 'Choose a picture to upload.',
            'image.image' => 'That file is not a picture.',
            'image.mimes' => 'Use a JPG, PNG or WEBP picture.',
            'image.max' => 'That picture is too big. Use one under 2MB.',
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('image');
        $previous = trim((string) ($model->image_path ?? ''));

        $path = 'gyms/'.(int) $gym->id.'/pos/products/'.Str::uuid()->toString().'.'
            .strtolower($file->getClientOriginalExtension() ?: 'jpg');

        Storage::disk('local')->put($path, $file->get());

        $model = $this->products->updateProduct($model, ['image_path' => $path]);

        if ($previous !== '' && $previous !== $path && ! str_contains($previous, '..')) {
            Storage::disk('local')->delete($previous);
        }

        return $this->posOk([
            'product' => $this->productResponse($model),
            'message' => 'Picture uploaded.',
        ]);
    }

    /**
     * Stream a product picture.
     */
    public function image(Request $request, int $product): StreamedResponse|Response
    {
        Gate::authorize('manage-products');

        $gym = $this->currentGym($request);
        $model = $this->findProduct($gym, $product);

        $path = trim((string) ($model->image_path ?? ''));

        if ($path === '' || str_contains($path, '..') || ! Storage::disk('local')->exists($path)) {
            abort(404);
        }

        $contentType = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        return Storage::disk('local')->response($path, null, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Archive a product.
     *
     * A product that has been sold is kept and switched off instead of deleted,
     * so old receipts and reports still read back.
     */
    public function destroy(Request $request, int $product): JsonResponse
    {
        Gate::authorize('manage-products');

        $gym = $this->currentGym($request);
        $model = $this->findProduct($gym, $product);

        $this->authorize('delete', $model);

        $sold = $model->transactionItems()->count() > 0;

        $this->products->deleteProduct($model);

        return $this->posOk([
            'message' => $sold
                ? 'Switched off. It has been sold before, so it is kept for old receipts and reports.'
                : 'Product removed.',
            'redirect' => route('pos.products.index'),
        ]);
    }

    /**
     * Look a product up by the barcode on the packet.
     */
    public function findByBarcode(Request $request): JsonResponse
    {
        Gate::authorize('manage-products');

        $gym = $this->currentGym($request);

        $data = $request->validate([
            'barcode' => ['required', 'string', 'max:64'],
        ], [
            'barcode.required' => 'Scan or type a barcode.',
        ]);

        $product = $this->products->findByBarcode((int) $gym->id, trim((string) $data['barcode']));

        if ($product === null || (int) $product->gym_id !== (int) $gym->id) {
            return $this->posFail('No product here has that barcode.', 404);
        }

        return $this->posOk(['product' => $this->productResponse($product)]);
    }

    /**
     * The category list.
     */
    public function categories(Request $request): JsonResponse
    {
        Gate::authorize('manage-products');

        $gym = $this->currentGym($request);

        return $this->posOk(['categories' => $this->payload->categories($gym)]);
    }

    /**
     * Create a category.
     */
    public function storeCategory(Request $request): JsonResponse
    {
        Gate::authorize('manage-products');

        $gym = $this->currentGym($request);
        $data = $this->validateCategory($request, $gym, null);

        // Not through ProductService::createCategory: it reads and writes a
        // sort_order column, and product_categories has display_order instead,
        // so the read alone fails with an unknown column. Editing goes back
        // through the service, which is sound.
        $category = new ProductCategory();
        $category->gym_id = (int) $gym->id;
        $category->name = trim((string) $data['name']);
        $category->description = $this->blankToNull($data['description'] ?? null);
        $category->color = (string) ($data['color'] ?? '#6b7280');
        $category->display_order = (int) ($data['display_order'] ?? $this->nextCategoryOrder($gym));
        $category->is_active = (bool) ($data['is_active'] ?? true);
        $category->save();

        return $this->posOk([
            'category' => [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
            ],
            'categories' => $this->payload->categories($gym),
            'message' => 'Category added.',
        ], 201);
    }

    /**
     * Rename or reorder a category.
     */
    public function updateCategory(Request $request, int $category): JsonResponse
    {
        Gate::authorize('manage-products');

        $gym = $this->currentGym($request);
        $model = $this->findCategory($gym, $category);
        $data = $this->validateCategory($request, $gym, $model);

        $this->products->updateCategory($model, [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'color' => $data['color'] ?? ($model->color ?: '#6b7280'),
            'display_order' => (int) ($data['display_order'] ?? $model->display_order),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ]);

        return $this->posOk([
            'categories' => $this->payload->categories($gym),
            'message' => 'Category saved.',
        ]);
    }

    // Internals.

    /**
     * @return array<string, mixed>
     */
    private function filters(Request $request): array
    {
        $sortBy = (string) $request->query('sort_by', 'name');
        $sortDir = strtolower((string) $request->query('sort_dir', 'asc'));
        $status = (string) $request->query('status', 'all');
        $categoryId = (int) $request->query('category_id', 0);

        return [
            'search' => trim((string) $request->query('search', '')),
            'category_id' => $categoryId > 0 ? $categoryId : null,
            'status' => in_array($status, ['all', 'on_pos', 'off_pos', 'low_stock', 'archived'], true)
                ? $status
                : 'all',
            'sort_by' => in_array($sortBy, ['name', 'price', 'stock_quantity', 'created_at'], true) ? $sortBy : 'name',
            'sort_dir' => $sortDir === 'desc' ? 'desc' : 'asc',
            'page' => max(1, (int) $request->query('page', 1)),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function paginate(Gym $gym, array $filters): LengthAwarePaginator
    {
        $query = Product::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->with('category');

        if ($filters['status'] === 'archived') {
            $query->onlyTrashed();
        }

        $search = (string) $filters['search'];
        if ($search !== '') {
            $query->where(static function ($inner) use ($search): void {
                $inner->where('name', 'like', '%'.$search.'%')
                    ->orWhere('sku', 'like', '%'.$search.'%')
                    ->orWhere('barcode', 'like', '%'.$search.'%');
            });
        }

        if ($filters['category_id'] !== null) {
            $query->where('product_category_id', (int) $filters['category_id']);
        }

        match ($filters['status']) {
            'on_pos' => $query->where('show_on_pos', true)->where('is_active', true),
            'off_pos' => $query->where(static function ($inner): void {
                $inner->where('show_on_pos', false)->orWhere('is_active', false);
            }),
            'low_stock' => $query->where('track_inventory', true)
                ->whereColumn('stock_quantity', '<=', 'low_stock_threshold'),
            default => null,
        };

        return $query
            ->orderBy((string) $filters['sort_by'], (string) $filters['sort_dir'])
            ->orderBy('id')
            ->paginate(PosProductsPayload::PER_PAGE, ['*'], 'page', (int) $filters['page']);
    }

    /**
     * The product, checked against this gym.
     *
     * The tenant scope applies nothing for a software admin, so the gym is
     * named here rather than trusted to a global scope.
     */
    private function findProduct(Gym $gym, int $productId): Product
    {
        $product = Product::query()
            ->withoutGlobalScope('gym')
            ->withTrashed()
            ->with('category')
            ->where('gym_id', (int) $gym->id)
            ->find($productId);

        if (! $product instanceof Product) {
            abort(404);
        }

        return $product;
    }

    private function findCategory(Gym $gym, int $categoryId): ProductCategory
    {
        $category = ProductCategory::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->find($categoryId);

        if (! $category instanceof ProductCategory) {
            abort(404);
        }

        return $category;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateProduct(Request $request, Gym $gym, ?Product $product): array
    {
        $gymId = (int) $gym->id;

        return $request->validate([
            'name' => [
                'required', 'string', 'max:120',
                function (string $attribute, mixed $value, callable $fail) use ($gymId, $product): void {
                    // products has a unique (gym_id, slug) index and the slug is
                    // made from the name on create, so a second product with the
                    // same name fails in the database. Say so here instead.
                    if (! is_string($value)) {
                        return; // the 'string' rule has already refused it
                    }

                    $slug = Str::slug($value);
                    if ($slug === '') {
                        return;
                    }

                    $clash = Product::query()
                        ->withoutGlobalScope('gym')
                        ->withTrashed()
                        ->where('gym_id', $gymId)
                        ->where('slug', $slug)
                        ->when($product !== null, static fn ($query) => $query->where('id', '!=', $product->id))
                        ->exists();

                    if ($clash) {
                        $fail('There is already a product with that name here. It may be one you archived.');
                    }
                },
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'sku' => ['nullable', 'string', 'max:64'],
            'barcode' => ['nullable', 'string', 'max:64'],
            'product_category_id' => [
                'nullable', 'integer',
                Rule::exists('product_categories', 'id')->where('gym_id', $gymId)->whereNull('deleted_at'),
            ],
            'price' => ['required', 'numeric', 'min:0', 'max:99999.99'],
            'cost_price' => ['nullable', 'numeric', 'min:0', 'max:99999.99'],
            'member_price' => ['nullable', 'numeric', 'min:0', 'max:99999.99'],
            'tax_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'price_includes_tax' => ['sometimes', 'boolean'],
            'eligible_for_member_discount' => ['sometimes', 'boolean'],
            'member_discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'track_inventory' => ['sometimes', 'boolean'],
            // Only a new product takes its count from this form. Saving an
            // existing one never writes it (the stock panel does), but the
            // form still sends the current count. A till sale can now take
            // that count below zero, and checking it here then refused every
            // rename or price change over a field the form does not show.
            'stock_quantity' => $product === null
                ? ['nullable', 'integer', 'min:0', 'max:1000000']
                : ['nullable'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'allow_backorder' => ['sometimes', 'boolean'],
            'show_on_pos' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ], [
            'name.required' => 'Give the product a name.',
            'name.max' => 'That name is too long for a receipt. Keep it under 120 characters.',
            'product_category_id.exists' => 'Pick a category from this gym.',
            'price.required' => 'Enter a price.',
            'price.numeric' => 'Enter the price as a number, like 2.50.',
            'cost_price.numeric' => 'Enter what it cost you as a number, like 1.20.',
            'member_price.numeric' => 'Enter the member price as a number, like 2.00.',
            'tax_rate.required' => 'Enter a tax rate. Use 0 if there is none.',
            'tax_rate.numeric' => 'Enter the tax rate as a number, like 20.',
            'tax_rate.max' => 'A tax rate cannot be over 100%.',
            'member_discount_percentage.max' => 'A discount cannot be over 100%.',
            'stock_quantity.integer' => 'Enter a whole number of items.',
            'low_stock_threshold.integer' => 'Enter a whole number.',
        ]);
    }

    /**
     * The fields ProductService::createProduct does not write.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function remainingAttributes(Gym $gym, array $data): array
    {
        return [
            'product_category_id' => isset($data['product_category_id']) && (int) $data['product_category_id'] > 0
                ? (int) $data['product_category_id']
                : null,
            'currency' => strtoupper((string) ($gym->currency ?: 'GBP')),
            'price_includes_tax' => (bool) ($data['price_includes_tax'] ?? true),
            'eligible_for_member_discount' => (bool) ($data['eligible_for_member_discount'] ?? false),
            'member_discount_percentage' => $this->numberOrNull($data['member_discount_percentage'] ?? null),
            'allow_backorder' => (bool) ($data['allow_backorder'] ?? false),
            'show_on_pos' => (bool) ($data['show_on_pos'] ?? true),
            'display_order' => (int) ($data['display_order'] ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateCategory(Request $request, Gym $gym, ?ProductCategory $category): array
    {
        $gymId = (int) $gym->id;

        return $request->validate([
            'name' => [
                'required', 'string', 'max:80',
                function (string $attribute, mixed $value, callable $fail) use ($gymId, $category): void {
                    if (! is_string($value)) {
                        return; // the 'string' rule has already refused it
                    }

                    $slug = Str::slug($value);
                    if ($slug === '') {
                        return;
                    }

                    $clash = ProductCategory::query()
                        ->withoutGlobalScope('gym')
                        ->withTrashed()
                        ->where('gym_id', $gymId)
                        ->where('slug', $slug)
                        ->when($category !== null, static fn ($query) => $query->where('id', '!=', $category->id))
                        ->exists();

                    if ($clash) {
                        $fail('There is already a category with that name.');
                    }
                },
            ],
            'description' => ['nullable', 'string', 'max:255'],
            'color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['sometimes', 'boolean'],
        ], [
            'name.required' => 'Give the category a name.',
            'color.regex' => 'Pick a colour from the swatches.',
        ]);
    }

    private function nextCategoryOrder(Gym $gym): int
    {
        $highest = (int) ProductCategory::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->max('display_order');

        return $highest + 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function productResponse(Product $product): array
    {
        $product->loadMissing('category');

        return [
            'id' => (int) $product->id,
            'name' => (string) $product->name,
            'sku' => (string) ($product->sku ?? ''),
            'barcode' => (string) ($product->barcode ?? ''),
            'price' => (float) $product->price,
            'taxRate' => (float) $product->tax_rate,
            'priceIncludesTax' => (bool) $product->price_includes_tax,
            'memberPrice' => $product->member_price === null ? null : (float) $product->member_price,
            'showOnPos' => (bool) $product->show_on_pos,
            'isActive' => (bool) $product->is_active,
            'tracksStock' => (bool) $product->track_inventory,
            'stockQuantity' => (int) $product->stock_quantity,
            'categoryId' => $product->product_category_id === null ? null : (int) $product->product_category_id,
            'categoryName' => (string) ($product->category?->name ?? ''),
            'imageUrl' => trim((string) ($product->image_path ?? '')) === ''
                ? null
                : route('pos.products.image', ['product' => $product->id]),
        ];
    }

    /**
     * ProductException carries a developer sentence; this is the one a person
     * at the desk can act on.
     */
    private function productExceptionMessage(ProductException $failure): string
    {
        $message = $failure->getMessage();

        if (str_contains($message, 'SKU')) {
            return 'Another product already uses that product code. It may be one you archived. Change the code and save again.';
        }

        if (str_contains($message, 'Insufficient stock')) {
            return 'That would take the stock below zero. Check the count and try again.';
        }

        return 'That could not be saved. Check the details and try again.';
    }

    private function blankToNull(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function numberOrNull(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (float) $value;
    }
}
