@php
    // One add-on card for Shop → Add-ons. $addon is a row from
    // App\Support\Billing\PackageAddonRows; $ico renders an icon by name.
    $addonKey = (string) data_get($addon, 'key');
    $availability = (string) data_get($addon, 'availability', 'available');
    $isIncluded = $availability === 'included';
    $isActive = (bool) data_get($addon, 'active', false);
    $isUnavailable = $availability === 'unavailable';
    $isConfigured = (bool) data_get($addon, 'configured', false);
    $isQuantityBased = (bool) data_get($addon, 'quantity_based', false);
    $quantity = max(1, (int) data_get($addon, 'quantity', 1));
    // Active but no longer sold on this plan (switched off in the catalogue,
    // or the plan cannot buy it). The server refuses anything but a lower
    // quantity, so only offer that.
    $isLowerOnly = $isActive && ! $isIncluded && ! (bool) data_get($addon, 'eligible', false);
    // Lowering keeps the price the gym bought at, so it needs no catalogue price.
    $canChangeAddon = $canChange && ! $isIncluded && ! $isUnavailable
        && ($isLowerOnly ? ($isQuantityBased && $quantity > 1) : $isConfigured);
    // Removing drops the stored Stripe item, so it needs no price and no
    // eligibility. A gym must always be able to stop paying.
    $canDisableAddon = $canChange && $isActive;
    $priceLabel = (string) data_get($addon, 'price_label', '');
    $paidTotalLabel = (string) data_get($addon, 'paid_total_label', '');
    $stripePriceId = (string) data_get($addon, 'stripe_price_id', '');
    // The POS add-on is one terminal. More come one per extra kiosk.
    $morePosViaKiosks = $addonKey === \App\Services\PackageAddonConfigService::POS
        && ($isIncluded || $isActive)
        && (bool) ($extraKioskOffered ?? false);
@endphp

<article id="addon-{{ $addonKey }}" class="flex h-full flex-col rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-700 dark:bg-slate-900" data-package-addon="{{ $addonKey }}" data-availability="{{ $availability }}"@if($stripePriceId !== '') data-stripe-price="{{ $stripePriceId }}"@endif>
    <div class="flex items-start gap-3">
        <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-blue-50 text-blue-600 dark:bg-blue-950 dark:text-blue-200">
            {!! $ico((string) data_get($addon, 'icon', 'addon')) !!}
        </div>
        <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="font-bold text-slate-950 dark:text-white">{{ data_get($addon, 'title') }}</h3>
                @if($isIncluded)
                    <span class="rounded-full bg-emerald-100 px-2 py-1 text-xs font-bold text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300">Included</span>
                @elseif($isActive)
                    <span class="rounded-full bg-blue-100 px-2 py-1 text-xs font-bold text-blue-700 dark:bg-blue-900/30 dark:text-blue-200">Active</span>
                @elseif($isUnavailable)
                    <span class="rounded-full bg-slate-100 px-2 py-1 text-xs font-bold text-slate-600 dark:bg-slate-800 dark:text-slate-300">Not available on your plan</span>
                @endif
            </div>
            @if(trim((string) data_get($addon, 'description', '')) !== '')
                <p class="mt-1 text-xs leading-relaxed text-slate-500 dark:text-slate-400">{{ data_get($addon, 'description') }}</p>
            @endif
        </div>
    </div>

    <div class="mt-4 border-t border-slate-100 pt-3 dark:border-slate-800">
        @if($isIncluded)
            <p class="text-sm font-bold text-slate-950 dark:text-white">Included in your plan</p>
            @if($isActive)
                {{-- The plan now covers this, but the add-on is still on the subscription. --}}
                <p class="mt-1 text-xs font-semibold text-amber-700 dark:text-amber-300">You still pay {{ $paidTotalLabel }} for this. Remove it to stop.</p>
            @endif
        @else
            <p class="text-sm font-bold text-slate-950 dark:text-white">{{ $priceLabel !== '' ? $priceLabel : 'Price on request' }}</p>
            @if($isActive)
                <p class="mt-1 text-xs text-slate-600 dark:text-slate-300">
                    @if($isQuantityBased)
                        You have {{ $quantity }} and pay {{ $paidTotalLabel }}.
                    @else
                        You pay {{ $paidTotalLabel }}.
                    @endif
                </p>
            @endif
        @endif

        @if($morePosViaKiosks)
            <p class="mt-2 text-xs text-slate-600 dark:text-slate-300" data-more-pos-via-kiosks>Need more than one POS terminal? Each extra kiosk adds one. <a href="#addon-extra_kiosk" class="font-bold text-blue-700 hover:underline dark:text-blue-300">Extra Kiosks Including POS</a></p>
        @endif

        @if($isLowerOnly)
            <p class="mt-2 text-xs font-semibold text-amber-700 dark:text-amber-300">{{ $canChangeAddon ? 'This add-on is no longer sold on your plan. You can lower the number or remove it.' : 'This add-on is no longer sold on your plan. You can keep it or remove it.' }}</p>
        @elseif(! $isIncluded && ! $isUnavailable && ! $isConfigured)
            <p class="mt-2 text-xs font-semibold text-amber-700 dark:text-amber-300">Not priced for your billing yet. Contact support to add it.</p>
        @endif
    </div>

    @if(! $isIncluded && ! $isUnavailable && (! $isLowerOnly || $canChangeAddon))
        <form action="{{ $isActive ? data_get($addon, 'update_url') : data_get($addon, 'enable_url') }}" method="POST" class="mt-auto flex flex-wrap items-center justify-end gap-2 pt-4">
            @csrf
            @if($isActive)
                @method('PATCH')
            @endif
            @if($isQuantityBased)
                <div class="inline-flex h-10 items-center rounded-lg border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-950" data-quantity-stepper>
                    <button type="button" class="h-10 w-9 text-slate-500 hover:text-slate-900 dark:hover:text-white" data-step="-1" aria-label="One fewer" @disabled(!$canChangeAddon)>-</button>
                    <input type="number" name="quantity" min="1" @if($isLowerOnly) max="{{ $quantity }}" @endif step="1" value="{{ $quantity }}" aria-label="Quantity" class="h-10 w-12 border-0 bg-transparent p-0 text-center text-sm font-bold text-slate-950 focus:ring-0 dark:text-white" @disabled(!$canChangeAddon)>
                    <button type="button" class="h-10 w-9 text-slate-500 hover:text-slate-900 dark:hover:text-white" data-step="1" aria-label="One more" @disabled(!$canChangeAddon)>+</button>
                </div>
            @endif
            <button type="submit" class="rounded-lg bg-blue-600 px-5 py-2 text-sm font-bold text-white hover:bg-blue-700 disabled:bg-slate-200 disabled:text-slate-400 dark:disabled:bg-slate-800 dark:disabled:text-slate-400" @disabled(!$canChangeAddon)>{{ $isActive ? 'Update' : 'Add' }}</button>
        </form>
    @elseif($isUnavailable)
        <div class="mt-auto pt-4 text-right">
            <a href="{{ route('settings.billing') }}" class="text-xs font-bold text-blue-700 hover:underline dark:text-blue-300">Change plan</a>
        </div>
    @endif

    @if($isActive)
        <form action="{{ data_get($addon, 'disable_url') }}" method="POST" class="mt-2 text-right">
            @csrf
            @method('DELETE')
            <button type="submit" class="text-xs font-bold text-slate-500 hover:text-rose-600 disabled:text-slate-400" @disabled(!$canDisableAddon)>Remove</button>
        </form>
    @endif
</article>
