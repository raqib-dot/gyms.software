<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ShopCategory;
use App\Models\ShopProduct;
use App\Services\MailcastService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AdminShopHardwareController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        $categories = ShopCategory::ordered()->with(['activeProducts' => function ($q) {
            $q->ordered();
        }])->get();

        $uncategorized = ShopProduct::whereNull('shop_category_id')
            ->active()
            ->ordered()
            ->get();

        return view('admin.shop.hardware.index', compact('categories', 'uncategorized'));
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'name'         => ['required', 'string', 'max:100'],
            'description'  => ['nullable', 'string', 'max:500'],
            'color'        => ['nullable', 'string', 'max:20'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ]);

        $validated['slug'] = Str::slug($validated['name']);
        if (ShopCategory::where('slug', $validated['slug'])->exists()) {
            $validated['slug'] .= '-'.Str::random(4);
        }

        ShopCategory::create($validated);

        return back()->with('success', 'Category created.');
    }

    public function updateCategory(Request $request, ShopCategory $shopCategory): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'name'         => ['required', 'string', 'max:100'],
            'description'  => ['nullable', 'string', 'max:500'],
            'color'        => ['nullable', 'string', 'max:20'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'is_active'    => ['boolean'],
        ]);

        $shopCategory->update($validated);

        return back()->with('success', 'Category updated.');
    }

    public function destroyCategory(Request $request, ShopCategory $shopCategory): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $shopCategory->products()->update(['shop_category_id' => null]);
        $shopCategory->delete();

        return back()->with('success', 'Category deleted.');
    }

    public function storeProduct(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'name'              => ['required', 'string', 'max:200'],
            'shop_category_id'  => ['bail', 'nullable', 'integer', 'exists:shop_categories,id'],
            'short_description' => ['nullable', 'string', 'max:160'],
            'description'       => ['nullable', 'string', 'max:5000'],
            'price'             => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'currency'          => ['required', 'string', 'size:3'],
            'sku'               => ['nullable', 'string', 'max:100', 'unique:shop_products,sku'],
            'is_active'         => ['boolean'],
            'is_featured'       => ['boolean'],
            'display_order'     => ['nullable', 'integer', 'min:0', 'max:65535'],
            'image'             => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);

        $imagePath = null;
        if ($request->hasFile('image')) {
            $imagePath = $request->file('image')->store('shop/products', 'public');
        }

        ShopProduct::create([
            ...$validated,
            'image_path' => $imagePath,
            'is_active'  => $request->boolean('is_active', true),
            'is_featured' => $request->boolean('is_featured', false),
        ]);

        return back()->with('success', 'Product added.');
    }

    public function updateProduct(Request $request, ShopProduct $shopProduct): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'name'              => ['required', 'string', 'max:200'],
            'shop_category_id'  => ['bail', 'nullable', 'integer', 'exists:shop_categories,id'],
            'short_description' => ['nullable', 'string', 'max:160'],
            'description'       => ['nullable', 'string', 'max:5000'],
            'price'             => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'currency'          => ['required', 'string', 'size:3'],
            'sku'               => ['nullable', 'string', 'max:100', 'unique:shop_products,sku,'.$shopProduct->id],
            'is_active'         => ['boolean'],
            'is_featured'       => ['boolean'],
            'display_order'     => ['nullable', 'integer', 'min:0', 'max:65535'],
            'image'             => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);

        $previousImagePath = trim((string) ($shopProduct->image_path ?? ''));

        if ($request->hasFile('image')) {
            $validated['image_path'] = $request->file('image')->store('shop/products', 'public');
        }

        $validated['is_active']  = $request->boolean('is_active', true);
        $validated['is_featured'] = $request->boolean('is_featured', false);

        $shopProduct->update($validated);

        // A replaced picture is removed from storage, not left behind as a stale public file.
        if (isset($validated['image_path']) && $previousImagePath !== '' && $previousImagePath !== $validated['image_path']) {
            Storage::disk('public')->delete($previousImagePath);
        }

        return back()->with('success', 'Product updated.');
    }

    public function editProductDescription(Request $request, ShopProduct $shopProduct): View
    {
        $this->authorizeAdmin($request);

        return view('admin.shop.hardware.description', [
            'product' => $shopProduct->load('category'),
            'mailcastEditor' => $this->resolveProductMailcastEditor($request, $shopProduct),
        ]);
    }

    public function updateProductDescription(Request $request, ShopProduct $shopProduct): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'description' => ['nullable', 'string', 'max:5000'],
            'description_html' => ['nullable', 'string'],
            'description_editor_state_json' => ['nullable', 'json'],
        ]);

        $shopProduct->forceFill([
            'description' => $this->nullableString($validated['description'] ?? null),
            'description_html' => $this->nullableString($validated['description_html'] ?? null),
            'description_editor_state_json' => $this->decodeEditorState($validated['description_editor_state_json'] ?? null),
        ])->save();

        return redirect()
            ->route('admin.shop.hardware.products.description.edit', $shopProduct)
            ->with('success', 'Product details updated.');
    }

    public function destroyProduct(Request $request, ShopProduct $shopProduct): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $shopProduct->delete();

        return back()->with('success', 'Product deleted.');
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'software_admin', 403);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveProductMailcastEditor(Request $request, ShopProduct $product): array
    {
        /** @var MailcastService $mailcast */
        $mailcast = app(MailcastService::class);
        $previewTokens = $this->buildProductPreviewTokens($product);

        $editor = [
            'required' => false,
            'available' => false,
            'access_token' => '',
            'base_url' => $mailcast->baseUrl(),
            'script_url' => $mailcast->scriptUrl(),
            'initial_design' => $mailcast->extractDesign($product->description_editor_state_json),
            'merge_tags' => $mailcast->buildMergeTags($previewTokens),
            'error' => null,
        ];

        if (!$mailcast->isEnabled()) {
            $editor['script_url'] = '';
            $editor['error'] = 'Mailcast is disabled. You can still save the plain fallback description.';

            return $editor;
        }

        if (!$mailcast->isConfigured()) {
            $editor['script_url'] = '';
            $editor['error'] = 'Mailcast is enabled but the platform integration is not fully configured yet.';

            return $editor;
        }

        $workspaceResult = $mailcast->ensurePlatformWorkspace();
        if (!($workspaceResult['success'] ?? false)) {
            $message = (string) ($workspaceResult['message'] ?? 'Mailcast workspace provisioning failed.');
            $request->session()->flash('warning', $message);
            $editor['error'] = $message;

            return $editor;
        }

        $tokenResult = $mailcast->issuePlatformEditorToken();
        if (!($tokenResult['success'] ?? false)) {
            $message = (string) ($tokenResult['message'] ?? 'Mailcast editor token request failed.');
            $request->session()->flash('warning', $message);
            $editor['error'] = $message;

            return $editor;
        }

        $accessToken = (string) ($tokenResult['access_token'] ?? '');
        $initialDesign = $editor['initial_design'];

        if (!is_array($initialDesign)) {
            $starterResult = $mailcast->buildDesignFromHtml(
                $accessToken,
                $this->starterProductDescriptionHtml($product),
                'Product description',
                $previewTokens
            );

            if ($starterResult['success'] ?? false) {
                $initialDesign = $starterResult['design'] ?? null;
            } else {
                $request->session()->flash(
                    'warning',
                    (string) ($starterResult['message'] ?? 'Mailcast could not preload the product description.')
                );
            }
        }

        return array_merge($editor, [
            'available' => true,
            'access_token' => $accessToken,
            'initial_design' => $initialDesign,
            'error' => null,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function buildProductPreviewTokens(ShopProduct $product): array
    {
        return [
            'product_name' => (string) $product->name,
            'product_price' => $product->formattedPrice(),
            'product_sku' => (string) ($product->sku ?? ''),
            'platform_name' => (string) config('app.name', 'Gyms Software'),
        ];
    }

    private function starterProductDescriptionHtml(ShopProduct $product): string
    {
        $body = $this->nullableString($product->description)
            ?? $this->nullableString($product->short_description)
            ?? 'Describe what is included, setup requirements, and who this hardware is best suited for.';

        return '<div style="font-family:Arial,sans-serif;line-height:1.6;color:#111827;">'
            .'<h1 style="margin:0 0 16px;font-size:28px;line-height:1.2;">'.e($product->name).'</h1>'
            .'<p style="margin:0;font-size:16px;color:#374151;">'.nl2br(e($body)).'</p>'
            .'</div>';
    }

    private function decodeEditorState(mixed $value): ?array
    {
        $value = $this->nullableString($value);
        if ($value === null) {
            return null;
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function nullableString(mixed $value): ?string
    {
        if (!is_scalar($value) && $value !== null) {
            return null;
        }

        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}
