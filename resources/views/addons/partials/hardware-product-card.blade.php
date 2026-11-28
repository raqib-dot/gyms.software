@php
    $imageUrl = $product->image_url ?? null;

    if (! $imageUrl && $product->image_path) {
        $imageUrl = Storage::url($product->image_path);
    }
@endphp

<article class="group relative flex h-full flex-col overflow-hidden rounded-2xl border border-neutral-200 bg-white shadow-sm transition-shadow duration-200 hover:shadow-md dark:border-neutral-700 dark:bg-neutral-800">
    <div class="relative h-56 w-full overflow-hidden bg-neutral-50 dark:bg-neutral-700">
        @if($imageUrl)
            <img
                src="{{ $imageUrl }}"
                alt="{{ $product->name }}"
                class="h-full w-full object-contain p-3 transition-transform duration-300 group-hover:scale-105"
            >
        @else
            <div class="flex h-full items-center justify-center">
                <svg class="h-14 w-14 text-neutral-300 dark:text-neutral-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                </svg>
            </div>
        @endif

        @if($product->is_featured)
            <div class="absolute left-3 top-3">
                <span class="inline-flex items-center gap-1 rounded-full bg-amber-500 px-2 py-0.5 text-xs font-semibold text-white shadow">
                    Featured
                </span>
            </div>
        @endif
    </div>

    <div class="flex min-h-[13rem] flex-1 flex-col p-4">
        <h3 class="line-clamp-2 text-sm font-semibold leading-snug text-neutral-900 dark:text-neutral-100">
            {{ $product->name }}
        </h3>

        @if($product->short_description)
            <p class="mt-1.5 min-h-10 line-clamp-2 text-xs leading-relaxed text-neutral-500 dark:text-neutral-400">
                {{ $product->short_description }}
            </p>
        @else
            <div class="mt-1.5 min-h-10"></div>
        @endif

        <div class="mt-auto flex flex-col gap-3 pt-4">
            <div class="min-h-10">
                <p class="text-base font-bold tracking-tight text-neutral-900 dark:text-neutral-100">{{ $product->formattedPrice() }}</p>
                @if($product->sku)
                    <p class="mt-1 truncate font-mono text-xs text-neutral-400">{{ $product->sku }}</p>
                @endif
            </div>

            <div class="flex w-full gap-2">
                <button
                    type="button"
                    class="inline-flex w-1/2 min-w-0 items-center justify-center rounded-lg border border-neutral-200 bg-white px-2 py-2.5 text-sm font-semibold text-neutral-700 transition hover:border-neutral-300 hover:bg-neutral-50 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-200 dark:hover:border-neutral-600 dark:hover:bg-neutral-800"
                    data-product-details-open
                    data-product-id="{{ $product->id }}"
                    aria-haspopup="dialog"
                >
                    Details
                </button>

                <button
                    type="button"
                    class="inline-flex w-1/2 min-w-0 items-center justify-center rounded-lg bg-neutral-900 px-2 py-2.5 text-sm font-semibold text-white transition hover:bg-neutral-800 dark:bg-white dark:text-neutral-950 dark:hover:bg-neutral-200"
                    aria-label="Add {{ $product->name }} to cart"
                    data-cart-add
                    data-product-id="{{ $product->id }}"
                    data-product-name="{{ $product->name }}"
                    data-product-sku="{{ $product->sku }}"
                    data-product-price="{{ number_format((float) $product->price, 2, '.', '') }}"
                    data-product-currency="{{ strtoupper($product->currency ?? 'GBP') }}"
                    data-product-image="{{ $imageUrl ?? '' }}"
                    data-cart-redirect="{{ route('addons.hardware.cart') }}"
                >
                    Add to cart
                </button>
            </div>
        </div>
    </div>
</article>
