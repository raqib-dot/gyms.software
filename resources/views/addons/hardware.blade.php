@extends('layouts.app')

@section('title', 'Hardware Shop')

@section('content')
@php
    $hardwareProducts = $categories->flatMap(fn ($category) => $category->activeProducts)->merge($uncategorized);
    $buildDetailsHtml = static function ($product): string {
        $richHtml = trim((string) ($product->description_html ?? ''));
        if ($richHtml !== '') {
            return $richHtml;
        }

        $plain = trim((string) ($product->description ?? $product->short_description ?? ''));
        if ($plain === '') {
            $plain = 'No additional details are available for this product yet.';
        }

        return '<!doctype html><html><head><meta charset="utf-8"><style>body{font-family:Inter,Arial,sans-serif;margin:0;padding:24px;color:#111827;line-height:1.6;}h1{font-size:20px;line-height:1.25;margin:0 0 12px;}p{margin:0;font-size:15px;color:#374151;}</style></head><body><h1>'
            .e($product->name)
            .'</h1><p>'
            .nl2br(e($plain))
            .'</p></body></html>';
    };

    $hardwareProductDetails = $hardwareProducts
        ->mapWithKeys(fn ($product) => [
            (string) $product->id => [
                'name' => (string) $product->name,
                'price' => $product->formattedPrice(),
                'sku' => (string) ($product->sku ?? ''),
                'html' => $buildDetailsHtml($product),
            ],
        ])
        ->all();
@endphp

<div class="w-full space-y-6" data-hardware-cart @if(session('hardware_order_submitted')) data-cart-clear-on-load="1" @endif>

    <!-- Hero -->
    <div class="app-shop-hero">
        <div>
            <span class="app-shop-hero-eyebrow">Gyms Software hardware shop</span>
            <h1 class="app-shop-hero-title">Kit your front desk in one order.</h1>
            <p class="app-shop-hero-sub">Pre-imaged kiosks, fingerprint readers, printers, and Stripe terminals — all certified to work with your gym from the second you plug them in.</p>
        </div>
        <div class="app-shop-hero-actions">
            <a href="{{ route('addons.hardware.cart') }}" class="btn btn-secondary" aria-label="View hardware cart">
                Cart
                <span style="margin-left:6px;background:rgba(255,255,255,0.15);border-radius:999px;padding:2px 8px;font-size:11px;font-weight:800;">
                    <span data-cart-global-count>0</span>
                </span>
            </a>
            <span style="font-size:13px;color:rgba(255,255,255,0.55);font-weight:600;">
                {{ $productCount }} {{ Str::plural('product', $productCount) }}
            </span>
        </div>
    </div>

    @if($categories->isEmpty() && $uncategorized->isEmpty())
        <div class="app-empty">
            <h4>No hardware products are available yet</h4>
            <p>Check back soon for scanners, tablets, and front-desk devices.</p>
        </div>
    @else
        @foreach($categories as $category)
            @continue($category->activeProducts->isEmpty())

            <section class="product-section space-y-4" aria-labelledby="hardware-category-{{ $category->id }}">
                <div class="flex items-center gap-3">
                    @if($category->color)
                        <span class="h-3 w-3 shrink-0 rounded-full" style="background:{{ $category->color }}"></span>
                    @endif
                    <h2 id="hardware-category-{{ $category->id }}" class="app-card-title">{{ $category->name }}</h2>
                    <span class="app-pill app-pill-muted">{{ $category->activeProducts->count() }}</span>
                    @if($category->description)
                        <span class="app-card-sub">{{ $category->description }}</span>
                    @endif
                </div>

                <div class="app-product-grid">
                    @foreach($category->activeProducts as $product)
                        @include('addons.partials.hardware-product-card', ['product' => $product])
                    @endforeach
                </div>
            </section>
        @endforeach

        @if($uncategorized->isNotEmpty())
            <section class="product-section space-y-4" aria-labelledby="hardware-category-uncategorized">
                <div class="flex items-center gap-3">
                    <h2 id="hardware-category-uncategorized" class="app-card-title">More Hardware</h2>
                </div>

                <div class="app-product-grid">
                    @foreach($uncategorized as $product)
                        @include('addons.partials.hardware-product-card', ['product' => $product])
                    @endforeach
                </div>
            </section>
        @endif
    @endif

    <div id="hardware-product-details-modal" data-product-details-modal class="hidden fixed inset-0 z-[var(--z-modal)] items-end justify-center sm:items-center sm:p-4" role="dialog" aria-modal="true" aria-labelledby="hardware-product-details-title">
        <div class="absolute inset-0 bg-black/55 backdrop-blur-sm" data-product-details-close></div>
        <div class="relative flex max-h-[92vh] w-full flex-col overflow-hidden rounded-t-2xl bg-white shadow-2xl dark:bg-neutral-900 sm:max-w-3xl sm:rounded-2xl">
            <div class="flex items-start justify-between gap-4 border-b border-neutral-200 px-5 py-4 dark:border-neutral-700">
                <div class="min-w-0">
                    <h2 id="hardware-product-details-title" class="truncate text-base font-semibold text-neutral-900 dark:text-white">Product details</h2>
                    <p id="hardware-product-details-meta" class="mt-1 text-sm text-neutral-500 dark:text-neutral-400"></p>
                </div>
                <button type="button" class="rounded-lg p-1.5 text-neutral-400 transition hover:bg-neutral-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200" data-product-details-close aria-label="Close product details">
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
            <div class="bg-neutral-50 p-4 dark:bg-neutral-950">
                <iframe id="hardware-product-details-frame" data-product-details-frame title="Hardware product details" sandbox="" class="h-[60vh] w-full rounded-lg border border-neutral-200 bg-white dark:border-neutral-700"></iframe>
            </div>
        </div>
    </div>

    @if(($orderHistory ?? collect())->isNotEmpty())
        <section class="space-y-4" aria-labelledby="hardware-order-history-heading">
            <div class="app-card-head" style="border-bottom:1px solid var(--app-border);padding-bottom:12px;">
                <h2 id="hardware-order-history-heading" class="app-card-title">Order History</h2>
            </div>

            @include('addons.partials.hardware-order-history', ['orders' => $orderHistory])
        </section>
    @endif
</div>
@endsection

@push('scripts')
    @include('addons.partials.hardware-cart-script')
    <script @cspNonce>
        document.addEventListener('DOMContentLoaded', () => {
            const productDetails = {{ \Illuminate\Support\Js::from($hardwareProductDetails) }};
            const modal = document.getElementById('hardware-product-details-modal');
            const title = document.getElementById('hardware-product-details-title');
            const meta = document.getElementById('hardware-product-details-meta');
            const frame = document.getElementById('hardware-product-details-frame');

            if (!modal || !title || !meta || !frame) {
                return;
            }

            const modalHost = document.getElementById('modal-container') || document.body;
            if (modal.parentElement !== modalHost) {
                modalHost.appendChild(modal);
            }

            const escapeHtml = (value) => String(value ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');

            const buildDetailsDocument = (html, fallbackTitle) => {
                const content = String(html || '').trim();

                if (/<!doctype html|<html[\s>]/i.test(content)) {
                    return content;
                }

                const body = content || `<h1>${escapeHtml(fallbackTitle || 'Product details')}</h1><p>No additional details are available for this product yet.</p>`;

                return `<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
        body { margin: 0; padding: 24px; color: #171717; font-family: Inter, Arial, sans-serif; font-size: 15px; line-height: 1.65; }
        h1, h2, h3 { margin: 0 0 0.75rem; color: #111827; line-height: 1.25; }
        p, ul, ol, table, blockquote { margin-top: 0; margin-bottom: 1rem; }
        img, video { max-width: 100%; height: auto; border-radius: 8px; }
        table { max-width: 100%; border-collapse: collapse; }
        a { color: #2563eb; }
    </style>
</head>
<body>${body}</body>
</html>`;
            };

            const closeModal = () => {
                modal.classList.add('hidden');
                modal.classList.remove('flex');
                modal.removeAttribute('data-open');
                document.body.classList.remove('overflow-hidden');
                frame.removeAttribute('srcdoc');
            };

            const openModal = (productId) => {
                const details = productDetails[String(productId)];
                if (!details) {
                    return;
                }

                title.textContent = details.name || 'Product details';
                meta.textContent = [details.price, details.sku].filter(Boolean).join(' - ');
                frame.setAttribute('srcdoc', buildDetailsDocument(details.html, details.name));
                modal.classList.remove('hidden');
                modal.classList.add('flex');
                modal.setAttribute('data-open', 'true');
                document.body.classList.add('overflow-hidden');
            };

            document.addEventListener('click', (event) => {
                const trigger = event.target.closest('[data-product-details-open]');
                if (trigger) {
                    openModal(trigger.dataset.productId);

                    return;
                }

                if (event.target.closest('[data-product-details-close]')) {
                    closeModal();
                }
            });

            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && !modal.classList.contains('hidden')) {
                    closeModal();
                }
            });
        });
    </script>
@endpush
