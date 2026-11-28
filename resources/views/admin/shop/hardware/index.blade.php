@extends('layouts.app')

@section('title', 'Hardware Shop')

@section('content')
@php
    $allProducts = $categories->flatMap(fn($c) => $c->activeProducts)->merge($uncategorized);
    $totalProducts = $allProducts->count();
    $totalCategories = $categories->count();
@endphp

{{-- ── PAGE HEADER ────────────────────────────────────────────────────────────── --}}
<div class="flex flex-col gap-6 w-full">

    <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-start sm:justify-between sm:gap-4">
        <div>
            <h1 class="font-display text-2xl font-bold text-neutral-900 dark:text-white">Hardware</h1>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                {{ $totalProducts }} {{ Str::plural('product', $totalProducts) }} across {{ $totalCategories }} {{ Str::plural('category', $totalCategories) }}
            </p>
        </div>
        <div class="flex items-center gap-3 sm:shrink-0">
            <button
                type="button"
                data-modal-open="modal-add-category"
                class="btn-secondary flex-1 sm:flex-none justify-center"
            >
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z"/></svg>
                Add Category
            </button>
            <button
                type="button"
                data-modal-open="modal-add-product"
                class="btn-primary flex-1 sm:flex-none justify-center"
            >
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                Add Product
            </button>
        </div>
    </div>

    @if(session('success'))
        <div class="flex items-center gap-3 rounded-xl border border-secondary-200 bg-secondary-50 px-4 py-3 text-sm text-secondary-800 dark:border-secondary-800/60 dark:bg-secondary-950/20 dark:text-secondary-300">
            <svg class="h-4 w-4 shrink-0 text-secondary-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
            {{ session('success') }}
        </div>
    @endif

    @if($errors->any())
        <div class="rounded-xl border border-error-200 bg-error-50 px-4 py-3 text-sm text-error-700 dark:border-error-800/60 dark:bg-error-950/20 dark:text-error-300" role="alert">
            <p class="font-medium">The changes were not saved.</p>
            <ul class="mt-1 list-disc pl-5">
                @foreach($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if($totalProducts === 0 && $totalCategories === 0)
        {{-- ── EMPTY STATE ─────────────────────────────────────────────────────── --}}
        <div class="flex flex-col items-center justify-center rounded-2xl border border-dashed border-neutral-300 bg-neutral-50 py-24 dark:border-neutral-700 dark:bg-neutral-900/30">
            <div class="flex h-16 w-16 items-center justify-center rounded-2xl bg-neutral-100 dark:bg-neutral-800">
                <svg class="h-8 w-8 text-neutral-400 dark:text-neutral-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
            </div>
            <h3 class="mt-4 text-base font-semibold text-neutral-900 dark:text-white">No products yet</h3>
            <p class="mt-1.5 max-w-xs text-center text-sm text-neutral-500 dark:text-neutral-400">Start by adding a category to organise your hardware, then add your first product.</p>
            <div class="mt-6 flex gap-3">
                <button type="button" data-modal-open="modal-add-category" class="btn-secondary btn-sm">Add Category</button>
                <button type="button" data-modal-open="modal-add-product" class="btn-primary btn-sm">Add Product</button>
            </div>
        </div>
    @else

        {{-- ── CATEGORY FILTER BAR ─────────────────────────────────────────────── --}}
        @if($categories->count() > 0)
        <div class="flex flex-wrap items-center gap-2" id="category-filters">
            <button type="button" data-cat="all" class="cat-pill active rounded-full border border-neutral-300 bg-white px-4 py-1.5 text-xs font-semibold text-neutral-700 shadow-sm transition hover:border-primary-400 hover:text-primary-700 data-[active]:border-primary-500 data-[active]:bg-primary-600 data-[active]:text-white dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-200 dark:hover:border-primary-500">
                All
            </button>
            @foreach($categories as $cat)
            <button type="button" data-cat="cat-{{ $cat->id }}" class="cat-pill rounded-full border border-neutral-300 bg-white px-4 py-1.5 text-xs font-semibold text-neutral-700 shadow-sm transition hover:border-primary-400 hover:text-primary-700 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-200 dark:hover:border-primary-500">
                {{ $cat->name }}
                <span class="ml-1 rounded-full bg-neutral-100 px-1.5 py-0.5 text-[10px] text-neutral-500 dark:bg-neutral-800 dark:text-neutral-400">{{ $cat->activeProducts->count() }}</span>
            </button>
            @endforeach
            @if($uncategorized->count())
            <button type="button" data-cat="cat-0" class="cat-pill rounded-full border border-neutral-300 bg-white px-4 py-1.5 text-xs font-semibold text-neutral-700 shadow-sm transition hover:border-primary-400 hover:text-primary-700 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-200 dark:hover:border-primary-500">
                Uncategorised
                <span class="ml-1 rounded-full bg-neutral-100 px-1.5 py-0.5 text-[10px] text-neutral-500 dark:bg-neutral-800 dark:text-neutral-400">{{ $uncategorized->count() }}</span>
            </button>
            @endif
        </div>
        @endif

        {{-- ── PRODUCT SECTIONS ────────────────────────────────────────────────── --}}
        <div id="product-sections" class="space-y-10">

            @foreach($categories as $category)
            @if($category->activeProducts->count())
            <section class="product-section" data-section="cat-{{ $category->id }}">
                {{-- Category heading --}}
                <div class="mb-5 flex items-center justify-between gap-4">
                    <div class="flex items-center gap-3">
                        @if($category->color)
                        <span class="h-3 w-3 rounded-full" style="background:{{ $category->color }}"></span>
                        @endif
                        <h2 class="font-display text-lg font-semibold text-neutral-900 dark:text-white">{{ $category->name }}</h2>
                        <span class="rounded-full bg-neutral-100 px-2.5 py-0.5 text-xs font-medium text-neutral-500 dark:bg-neutral-800 dark:text-neutral-400">{{ $category->activeProducts->count() }}</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <button
                            type="button"
                            data-edit-category="{{ \Illuminate\Support\Js::encode(['id' => $category->id, 'name' => $category->name, 'description' => $category->description ?? '', 'color' => $category->color ?? '', 'order' => $category->display_order]) }}"
                            class="inline-flex items-center gap-1.5 rounded-lg border border-neutral-200 bg-white px-2.5 py-1.5 text-xs font-medium text-neutral-600 transition hover:border-neutral-300 hover:text-neutral-900 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-300 dark:hover:border-neutral-600 dark:hover:text-white sm:px-3"
                        >
                            <svg class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>
                            <span class="hidden sm:inline">Edit</span>
                        </button>
                        <form method="POST" action="{{ route('admin.shop.hardware.categories.destroy', $category) }}" data-confirm="Delete this category? Products will become uncategorised.">
                            @csrf @method('DELETE')
                            <button type="submit" class="inline-flex items-center gap-1.5 rounded-lg border border-neutral-200 bg-white px-2.5 py-1.5 text-xs font-medium text-error-600 transition hover:border-error-200 hover:bg-error-50 dark:border-neutral-700 dark:bg-neutral-900 dark:text-error-400 dark:hover:border-error-800/60 dark:hover:bg-error-950/20 sm:px-3">
                                <svg class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                <span class="hidden sm:inline">Delete</span>
                            </button>
                        </form>
                    </div>
                </div>

                {{-- 4-column product grid --}}
                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                    @foreach($category->activeProducts as $product)
                        @include('admin.shop.hardware._product-card', ['product' => $product])
                    @endforeach
                </div>
            </section>
            @endif
            @endforeach

            @if($uncategorized->count())
            <section class="product-section" data-section="cat-0">
                <div class="mb-5 flex items-center gap-3">
                    <h2 class="font-display text-lg font-semibold text-neutral-900 dark:text-white">Uncategorised</h2>
                    <span class="rounded-full bg-neutral-100 px-2.5 py-0.5 text-xs font-medium text-neutral-500 dark:bg-neutral-800 dark:text-neutral-400">{{ $uncategorized->count() }}</span>
                </div>
                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                    @foreach($uncategorized as $product)
                        @include('admin.shop.hardware._product-card', ['product' => $product])
                    @endforeach
                </div>
            </section>
            @endif

        </div>
    @endif

</div>

{{-- ════════════════════════════════════════════════════════════════════════════
     MODALS
══════════════════════════════════════════════════════════════════════════════ --}}

{{-- ── ADD CATEGORY ──────────────────────────────────────────────────────────── --}}
<div id="modal-add-category" class="hidden fixed inset-0 z-50 flex items-end justify-center sm:items-center sm:p-4">
    <div class="absolute inset-0 bg-black/50 backdrop-blur-sm" data-modal-close="modal-add-category"></div>
    <div class="relative w-full rounded-t-2xl bg-white p-6 pb-8 shadow-2xl dark:bg-neutral-900 sm:max-w-md sm:rounded-2xl sm:pb-6">
        <div class="mb-4 flex justify-center sm:hidden"><div class="h-1 w-10 rounded-full bg-neutral-300 dark:bg-neutral-600"></div></div>
        <div class="mb-5 flex items-start justify-between gap-3">
            <div>
                <h3 class="font-display text-base font-semibold text-neutral-900 dark:text-white">Add Category</h3>
                <p class="mt-0.5 text-sm text-neutral-500 dark:text-neutral-400">Group related products together.</p>
            </div>
            <button type="button" data-modal-close="modal-add-category" class="rounded-lg p-1.5 text-neutral-400 hover:bg-neutral-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <form method="POST" action="{{ route('admin.shop.hardware.categories.store') }}" class="space-y-4">
            @csrf
            <div>
                <label class="form-label">Name <span class="text-error-500">*</span></label>
                <input type="text" name="name" required maxlength="100" class="form-input" placeholder="e.g. Barcode Scanners">
            </div>
            <div>
                <label class="form-label">Description</label>
                <textarea name="description" maxlength="500" rows="2" class="form-input" placeholder="Brief description of this category…"></textarea>
            </div>
            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="form-label">Accent Colour</label>
                    <input type="color" name="color" value="#6366f1" class="h-10 w-full cursor-pointer rounded-lg border border-neutral-200 bg-white p-1 dark:border-neutral-700 dark:bg-neutral-800">
                </div>
                <div>
                    <label class="form-label">Display Order</label>
                    <input type="number" name="display_order" value="0" min="0" class="form-input">
                </div>
            </div>
            <div class="flex justify-end gap-3 pt-1">
                <button type="button" data-modal-close="modal-add-category" class="btn-secondary">Cancel</button>
                <button type="submit" class="btn-primary">Create Category</button>
            </div>
        </form>
    </div>
</div>

{{-- ── EDIT CATEGORY ─────────────────────────────────────────────────────────── --}}
<div id="modal-edit-category" class="hidden fixed inset-0 z-50 flex items-end justify-center sm:items-center sm:p-4">
    <div class="absolute inset-0 bg-black/50 backdrop-blur-sm" data-modal-close="modal-edit-category"></div>
    <div class="relative w-full rounded-t-2xl bg-white p-6 pb-8 shadow-2xl dark:bg-neutral-900 sm:max-w-md sm:rounded-2xl sm:pb-6">
        <div class="mb-4 flex justify-center sm:hidden"><div class="h-1 w-10 rounded-full bg-neutral-300 dark:bg-neutral-600"></div></div>
        <div class="mb-5 flex items-start justify-between gap-3">
            <h3 class="font-display text-base font-semibold text-neutral-900 dark:text-white">Edit Category</h3>
            <button type="button" data-modal-close="modal-edit-category" class="rounded-lg p-1.5 text-neutral-400 hover:bg-neutral-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <form id="edit-category-form" method="POST" class="space-y-4">
            @csrf @method('PUT')
            <div>
                <label class="form-label">Name <span class="text-error-500">*</span></label>
                <input type="text" id="edit-cat-name" name="name" required maxlength="100" class="form-input">
            </div>
            <div>
                <label class="form-label">Description</label>
                <textarea id="edit-cat-description" name="description" maxlength="500" rows="2" class="form-input"></textarea>
            </div>
            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="form-label">Accent Colour</label>
                    <input type="color" id="edit-cat-color" name="color" class="h-10 w-full cursor-pointer rounded-lg border border-neutral-200 bg-white p-1 dark:border-neutral-700 dark:bg-neutral-800">
                </div>
                <div>
                    <label class="form-label">Display Order</label>
                    <input type="number" id="edit-cat-order" name="display_order" min="0" class="form-input">
                </div>
            </div>
            <div class="flex justify-end gap-3 pt-1">
                <button type="button" data-modal-close="modal-edit-category" class="btn-secondary">Cancel</button>
                <button type="submit" class="btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

{{-- ── ADD PRODUCT ───────────────────────────────────────────────────────────── --}}
<div id="modal-add-product" class="hidden fixed inset-0 z-50 flex items-end justify-center sm:items-center sm:p-4">
    <div class="absolute inset-0 bg-black/50 backdrop-blur-sm" data-modal-close="modal-add-product"></div>
    <div class="relative w-full rounded-t-2xl bg-white shadow-2xl dark:bg-neutral-900 sm:max-w-xl sm:rounded-2xl">
        <div class="flex justify-center pt-3 sm:hidden"><div class="h-1 w-10 rounded-full bg-neutral-300 dark:bg-neutral-600"></div></div>
        <div class="flex items-start justify-between gap-3 border-b border-neutral-200 px-6 py-4 dark:border-neutral-800 sm:py-5">
            <div>
                <h3 class="font-display text-base font-semibold text-neutral-900 dark:text-white">Add Product</h3>
                <p class="mt-0.5 text-sm text-neutral-500 dark:text-neutral-400">Add a hardware product to the platform shop.</p>
            </div>
            <button type="button" data-modal-close="modal-add-product" class="rounded-lg p-1.5 text-neutral-400 hover:bg-neutral-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <form method="POST" action="{{ route('admin.shop.hardware.products.store') }}" enctype="multipart/form-data" class="max-h-[72vh] overflow-y-auto px-6 py-5 sm:max-h-[80vh]">
            @csrf
            <div class="space-y-4">
                {{-- Image upload --}}
                <div>
                    <label class="form-label">Product Image</label>
                    <div class="relative flex h-40 cursor-pointer items-center justify-center rounded-xl border-2 border-dashed border-neutral-300 bg-neutral-50 transition hover:border-primary-400 hover:bg-primary-50/30 dark:border-neutral-700 dark:bg-neutral-900/60 dark:hover:border-primary-500/60" id="add-image-drop">
                        <input type="file" name="image" accept="image/jpeg,image/png,image/webp" class="absolute inset-0 z-10 cursor-pointer opacity-0" data-image-preview="add-image-preview" data-image-drop="add-image-drop">
                        <div id="add-image-preview" class="flex flex-col items-center gap-2 text-neutral-400 dark:text-neutral-500">
                            <svg class="h-10 w-10" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                            <span class="text-sm">Click or drag to upload</span>
                            <span class="text-xs">JPG, PNG or WebP · max 4 MB</span>
                        </div>
                    </div>
                </div>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <label class="form-label">Product Name <span class="text-error-500">*</span></label>
                        <input type="text" name="name" required maxlength="200" class="form-input" placeholder="e.g. USB Barcode Scanner Pro">
                    </div>
                    <div class="sm:col-span-2">
                        <label class="form-label">Short Description <span class="text-xs text-neutral-400 font-normal">(shown on card, max 160 chars)</span></label>
                        <input type="text" name="short_description" maxlength="160" class="form-input" placeholder="One-line summary for the shop listing…">
                    </div>
                    <div>
                        <label class="form-label">Price <span class="text-error-500">*</span></label>
                        <input type="number" name="price" required min="0" step="0.01" class="form-input" placeholder="0.00">
                    </div>
                    <div>
                        <label class="form-label">Currency</label>
                        <select name="currency" class="form-select">
                            <option value="GBP">GBP £</option>
                            <option value="USD">USD $</option>
                            <option value="EUR">EUR €</option>
                            <option value="AUD">AUD A$</option>
                        </select>
                    </div>
                    <div>
                        <label class="form-label">Category</label>
                        <select name="shop_category_id" class="form-select">
                            <option value="">— Uncategorised —</option>
                            @foreach($categories as $cat)
                            <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="form-label">SKU</label>
                        <input type="text" name="sku" maxlength="100" class="form-input" placeholder="Optional">
                    </div>
                    <div class="sm:col-span-2">
                        <label class="form-label">Full Description</label>
                        <textarea name="description" rows="3" class="form-input" placeholder="Detailed product description…"></textarea>
                    </div>
                    <div class="sm:col-span-2 flex items-center gap-6">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="hidden" name="is_active" value="0">
                            <input type="checkbox" name="is_active" value="1" checked class="h-4 w-4 rounded border-neutral-300 text-primary-600 focus:ring-primary-500">
                            <span class="text-sm text-neutral-700 dark:text-neutral-300">Active (visible to gym owners)</span>
                        </label>
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="hidden" name="is_featured" value="0">
                            <input type="checkbox" name="is_featured" value="1" class="h-4 w-4 rounded border-neutral-300 text-primary-600 focus:ring-primary-500">
                            <span class="text-sm text-neutral-700 dark:text-neutral-300">Featured</span>
                        </label>
                    </div>
                </div>
            </div>
            <div class="mt-6 flex justify-end gap-3 border-t border-neutral-200 pt-5 dark:border-neutral-800">
                <button type="button" data-modal-close="modal-add-product" class="btn-secondary">Cancel</button>
                <button type="submit" class="btn-primary">Add Product</button>
            </div>
        </form>
    </div>
</div>

{{-- ── EDIT PRODUCT ──────────────────────────────────────────────────────────── --}}
<div id="modal-edit-product" class="hidden fixed inset-0 z-50 flex items-end justify-center sm:items-center sm:p-4">
    <div class="absolute inset-0 bg-black/50 backdrop-blur-sm" data-modal-close="modal-edit-product"></div>
    <div class="relative w-full rounded-t-2xl bg-white shadow-2xl dark:bg-neutral-900 sm:max-w-xl sm:rounded-2xl">
        <div class="flex justify-center pt-3 sm:hidden"><div class="h-1 w-10 rounded-full bg-neutral-300 dark:bg-neutral-600"></div></div>
        <div class="flex items-start justify-between gap-3 border-b border-neutral-200 px-6 py-4 dark:border-neutral-800 sm:py-5">
            <h3 class="font-display text-base font-semibold text-neutral-900 dark:text-white">Edit Product</h3>
            <button type="button" data-modal-close="modal-edit-product" class="rounded-lg p-1.5 text-neutral-400 hover:bg-neutral-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <form id="edit-product-form" method="POST" enctype="multipart/form-data" class="max-h-[72vh] overflow-y-auto px-6 py-5 sm:max-h-[80vh]">
            @csrf @method('PUT')
            <div class="space-y-4">
                <div>
                    <label class="form-label">Product Image</label>
                    <div class="relative flex h-40 cursor-pointer items-center justify-center rounded-xl border-2 border-dashed border-neutral-300 bg-neutral-50 transition hover:border-primary-400 hover:bg-primary-50/30 dark:border-neutral-700 dark:bg-neutral-900/60 dark:hover:border-primary-500/60" id="edit-image-drop">
                        <input type="file" name="image" accept="image/jpeg,image/png,image/webp" class="absolute inset-0 z-10 cursor-pointer opacity-0" data-image-preview="edit-image-preview" data-image-drop="edit-image-drop">
                        <div id="edit-image-preview" class="flex flex-col items-center gap-2 text-neutral-400 dark:text-neutral-500">
                            <svg class="h-10 w-10" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                            <span class="text-sm">Click or drag to replace image</span>
                            <span class="text-xs">JPG, PNG or WebP · max 4 MB</span>
                        </div>
                    </div>
                </div>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <label class="form-label">Product Name <span class="text-error-500">*</span></label>
                        <input type="text" id="edit-prod-name" name="name" required maxlength="200" class="form-input">
                    </div>
                    <div class="sm:col-span-2">
                        <label class="form-label">Short Description</label>
                        <input type="text" id="edit-prod-short-desc" name="short_description" maxlength="160" class="form-input">
                    </div>
                    <div>
                        <label class="form-label">Price <span class="text-error-500">*</span></label>
                        <input type="number" id="edit-prod-price" name="price" required min="0" step="0.01" class="form-input">
                    </div>
                    <div>
                        <label class="form-label">Currency</label>
                        <select id="edit-prod-currency" name="currency" class="form-select">
                            <option value="GBP">GBP £</option>
                            <option value="USD">USD $</option>
                            <option value="EUR">EUR €</option>
                            <option value="AUD">AUD A$</option>
                        </select>
                    </div>
                    <div>
                        <label class="form-label">Category</label>
                        <select id="edit-prod-category" name="shop_category_id" class="form-select">
                            <option value="">— Uncategorised —</option>
                            @foreach($categories as $cat)
                            <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="form-label">SKU</label>
                        <input type="text" id="edit-prod-sku" name="sku" maxlength="100" class="form-input">
                    </div>
                    <div class="sm:col-span-2">
                        <label class="form-label">Full Description</label>
                        <textarea id="edit-prod-description" name="description" rows="3" class="form-input"></textarea>
                    </div>
                    <div class="sm:col-span-2 flex items-center gap-6">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="hidden" name="is_active" value="0">
                            <input type="checkbox" id="edit-prod-active" name="is_active" value="1" class="h-4 w-4 rounded border-neutral-300 text-primary-600 focus:ring-primary-500">
                            <span class="text-sm text-neutral-700 dark:text-neutral-300">Active</span>
                        </label>
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="hidden" name="is_featured" value="0">
                            <input type="checkbox" id="edit-prod-featured" name="is_featured" value="1" class="h-4 w-4 rounded border-neutral-300 text-primary-600 focus:ring-primary-500">
                            <span class="text-sm text-neutral-700 dark:text-neutral-300">Featured</span>
                        </label>
                    </div>
                </div>
            </div>
        </form>
        <div class="mx-6 mb-5 flex items-center justify-between gap-3 border-t border-neutral-200 pt-5 dark:border-neutral-800">
            <form id="delete-product-form" method="POST" data-confirm="Delete this product?">
                @csrf @method('DELETE')
                <button type="submit" class="btn-secondary !border-error-200 !text-error-600 hover:!border-error-300 hover:!bg-error-50 dark:!border-error-800/60 dark:!text-error-400 dark:hover:!bg-error-950/20">Delete</button>
            </form>
            <div class="flex gap-3">
                <button type="button" data-modal-close="modal-edit-product" class="btn-secondary">Cancel</button>
                <button type="submit" form="edit-product-form" class="btn-primary">Save Changes</button>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script @cspNonce>
// ── Category filter ──────────────────────────────────────────────────────────
function filterCategory(key) {
    document.querySelectorAll('.cat-pill').forEach(btn => {
        const isActive = btn.dataset.cat === key;
        btn.classList.toggle('!bg-primary-600', isActive);
        btn.classList.toggle('!text-white', isActive);
        btn.classList.toggle('!border-primary-500', isActive);
    });

    document.querySelectorAll('.product-section').forEach(section => {
        if (key === 'all') {
            section.style.display = '';
        } else {
            section.style.display = section.dataset.section === key ? '' : 'none';
        }
    });
}

// ── Image preview ────────────────────────────────────────────────────────────
const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const IMAGE_MAX_BYTES = 4 * 1024 * 1024;

// The server rejects anything else, so say so now instead of losing the upload on save.
function previewImage(input, previewId, dropId) {
    const file = input.files[0];
    if (!file) return;
    if (!IMAGE_TYPES.includes(file.type)) {
        input.value = '';
        alert('That picture is a ' + (file.type || 'unknown') + ' file. Please choose a JPG, PNG or WebP image.');
        return;
    }
    if (file.size > IMAGE_MAX_BYTES) {
        input.value = '';
        alert('That picture is ' + (file.size / 1024 / 1024).toFixed(1) + ' MB. Please choose an image of 4 MB or less.');
        return;
    }
    const reader = new FileReader();
    reader.onload = e => {
        const drop = document.getElementById(dropId);
        const existing = drop.querySelector('img');
        if (existing) existing.remove();
        const img = document.createElement('img');
        img.src = e.target.result;
        img.className = 'pointer-events-none absolute inset-0 h-full w-full object-cover rounded-xl';
        drop.appendChild(img);
        document.getElementById(previewId).style.opacity = '0';
    };
    reader.readAsDataURL(file);
}

// ── Edit category modal ──────────────────────────────────────────────────────
function openEditCategory(id, name, description, color, order) {
    document.getElementById('edit-cat-name').value = name;
    document.getElementById('edit-cat-description').value = description;
    document.getElementById('edit-cat-color').value = color || '#6366f1';
    document.getElementById('edit-cat-order').value = order;
    document.getElementById('edit-category-form').action = `/admin/shop/hardware/categories/${id}`;
    document.getElementById('modal-edit-category').classList.remove('hidden');
}

// ── Edit product modal ───────────────────────────────────────────────────────
function openEditProduct(data) {
    document.getElementById('edit-prod-name').value        = data.name || '';
    document.getElementById('edit-prod-short-desc').value  = data.short_description || '';
    document.getElementById('edit-prod-price').value       = data.price || '';
    document.getElementById('edit-prod-currency').value    = data.currency || 'GBP';
    document.getElementById('edit-prod-category').value    = data.shop_category_id || '';
    document.getElementById('edit-prod-sku').value         = data.sku || '';
    document.getElementById('edit-prod-description').value = data.description || '';
    document.getElementById('edit-prod-active').checked    = !!data.is_active;
    document.getElementById('edit-prod-featured').checked  = !!data.is_featured;

    const drop    = document.getElementById('edit-image-drop');
    const preview = document.getElementById('edit-image-preview');
    const existing = drop.querySelector('img');
    if (existing) existing.remove();
    preview.style.opacity = '1';

    if (data.image_url) {
        const img = document.createElement('img');
        img.src = data.image_url;
        img.className = 'pointer-events-none absolute inset-0 h-full w-full object-cover rounded-xl';
        drop.appendChild(img);
        preview.style.opacity = '0';
    }

    document.getElementById('edit-product-form').action   = `/admin/shop/hardware/products/${data.id}`;
    document.getElementById('delete-product-form').action = `/admin/shop/hardware/products/${data.id}`;
    document.getElementById('modal-edit-product').classList.remove('hidden');
}

// The CSP blocks inline on* handlers, so every control is wired up here.
document.addEventListener('click', e => {
    const open = e.target.closest('[data-modal-open]');
    if (open) return document.getElementById(open.dataset.modalOpen)?.classList.remove('hidden');

    const close = e.target.closest('[data-modal-close]');
    if (close) return document.getElementById(close.dataset.modalClose)?.classList.add('hidden');

    const pill = e.target.closest('.cat-pill[data-cat]');
    if (pill) return filterCategory(pill.dataset.cat);

    const editCategory = e.target.closest('[data-edit-category]');
    if (editCategory) {
        const c = JSON.parse(editCategory.dataset.editCategory);
        return openEditCategory(c.id, c.name, c.description, c.color, c.order);
    }

    const editProduct = e.target.closest('[data-edit-product]');
    if (editProduct) return openEditProduct(JSON.parse(editProduct.dataset.editProduct));
});

document.addEventListener('change', e => {
    const input = e.target;
    if (input.dataset?.imagePreview) previewImage(input, input.dataset.imagePreview, input.dataset.imageDrop);
});

// Close modals on Escape
document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
        ['modal-add-category','modal-edit-category','modal-add-product','modal-edit-product']
            .forEach(id => document.getElementById(id)?.classList.add('hidden'));
    }
});
</script>
@endpush

@endsection
