@php
    $editProductPayload = [
        'id'                => $product->id,
        'name'              => $product->name,
        'short_description' => $product->short_description,
        'description'       => $product->description,
        'price'             => $product->price,
        'currency'          => $product->currency,
        'shop_category_id'  => $product->shop_category_id,
        'sku'               => $product->sku,
        'is_active'         => $product->is_active,
        'is_featured'       => $product->is_featured,
        'image_url'         => $product->image_path ? Storage::url($product->image_path) : null,
    ];
@endphp

<div class="group relative flex flex-col overflow-hidden rounded-2xl border border-neutral-200 bg-white shadow-sm transition-shadow duration-200 hover:shadow-md dark:border-neutral-700 dark:bg-neutral-800">

    {{-- Image — fixed height so all cards align in the grid row --}}
    <div class="relative h-56 w-full overflow-hidden bg-neutral-50 dark:bg-neutral-700">
        @if ($product->image_path)
            <img
                src="{{ Storage::url($product->image_path) }}"
                alt="{{ $product->name }}"
                class="h-full w-full object-contain p-3 transition-transform duration-300 group-hover:scale-105"
            >
        @else
            <div class="flex h-full items-center justify-center">
                <svg class="h-14 w-14 text-neutral-300 dark:text-neutral-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/>
                </svg>
            </div>
        @endif

        {{-- Badges --}}
        <div class="absolute left-3 top-3 flex flex-wrap gap-1.5">
            @if ($product->is_featured)
                <span class="inline-flex items-center gap-1 rounded-full bg-amber-500 px-2 py-0.5 text-xs font-semibold text-white shadow">
                    <svg class="h-3 w-3" fill="currentColor" viewBox="0 0 20 20"><path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z"/></svg>
                    Featured
                </span>
            @endif
            @if (!$product->is_active)
                <span class="inline-flex items-center rounded-full bg-neutral-700/80 px-2 py-0.5 text-xs font-semibold text-neutral-200 shadow">
                    Inactive
                </span>
            @endif
        </div>

        {{-- Action buttons — always visible on touch, hover-reveal on pointer devices --}}
        <div class="absolute right-3 top-3 flex gap-1.5 opacity-100 transition-opacity duration-150 sm:opacity-0 sm:group-hover:opacity-100">
            <button
                type="button"
                data-edit-product="{{ \Illuminate\Support\Js::encode($editProductPayload) }}"
                class="flex h-8 w-8 items-center justify-center rounded-full bg-white/90 text-neutral-600 shadow transition hover:bg-white hover:text-primary-600 dark:bg-neutral-900/90 dark:text-neutral-300 dark:hover:text-primary-400"
                title="Edit product"
            >
                <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/>
                </svg>
            </button>
            <form
                action="{{ route('admin.shop.hardware.products.destroy', $product) }}"
                method="POST"
                data-confirm="Delete {{ $product->name }}? This cannot be undone."
            >
                @csrf
                @method('DELETE')
                <button
                    type="submit"
                    class="flex h-8 w-8 items-center justify-center rounded-full bg-white/90 text-neutral-600 shadow transition hover:bg-white hover:text-red-600 dark:bg-neutral-900/90 dark:text-neutral-300 dark:hover:text-red-400"
                    title="Delete product"
                >
                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                    </svg>
                </button>
            </form>
        </div>
    </div>

    {{-- Content --}}
    <div class="flex flex-1 flex-col p-4">

        {{-- Category tag --}}
        @if ($product->category)
            @php
                $catColor = $product->category->color;
            @endphp
            <span class="mb-2 inline-flex w-fit items-center rounded-full px-2.5 py-0.5 text-xs font-medium"
                @if ($catColor)
                    style="background-color: {{ $catColor }}1a; color: {{ $catColor }};"
                @else
                    style="background-color: #eef2ff; color: #4f46e5;"
                @endif
            >
                {{ $product->category->name }}
            </span>
        @endif

        {{-- Title --}}
        <h3 class="line-clamp-2 text-sm font-semibold leading-snug text-neutral-900 dark:text-neutral-100">
            {{ $product->name }}
        </h3>

        {{-- Short description --}}
        @if ($product->short_description)
            <p class="mt-1.5 line-clamp-2 text-xs leading-relaxed text-neutral-500 dark:text-neutral-400">
                {{ $product->short_description }}
            </p>
        @endif

        {{-- Price — pinned to bottom of card --}}
        <div class="mt-auto flex items-baseline gap-2 pt-4">
            <span class="text-base font-bold tracking-tight text-neutral-900 dark:text-neutral-100">
                {{ $product->formattedPrice() }}
            </span>
            @if ($product->sku)
                <span class="font-mono text-xs text-neutral-400">{{ $product->sku }}</span>
            @endif
        </div>

        <a
            href="{{ route('admin.shop.hardware.products.description.edit', $product) }}"
            class="mt-3 inline-flex w-full items-center justify-center rounded-lg border border-neutral-200 bg-white px-3 py-2 text-sm font-semibold text-neutral-700 transition hover:border-primary-300 hover:text-primary-700 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-200 dark:hover:border-primary-500 dark:hover:text-primary-300"
        >
            Design details
        </a>

    </div>
</div>
