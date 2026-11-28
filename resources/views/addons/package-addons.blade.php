@extends('layouts.app')

@section('title', 'Add-ons')

@section('content')
@php
    $onPlanRows = collect($onPlanRows ?? []);
    $availableRows = collect($availableRows ?? []);
    $unavailableRows = collect($unavailableRows ?? []);
    $planName = trim((string) ($package?->name ?? ''));
    $periodWord = ($billingPeriod ?? 'monthly') === 'yearly' ? 'year' : 'month';
    $currencyCode = strtoupper((string) ($billingCurrency ?? ''));
    $canChange = (bool) ($platformBillingEnabled ?? false) && (bool) ($canManageBilling ?? false) && ! (bool) ($billingSkipped ?? false);
    // Each extra kiosk adds a POS terminal, so the POS card points at the
    // Extra Kiosks card whenever that add-on is on the plan or can be added.
    $extraKioskOffered = $onPlanRows->merge($availableRows)
        ->contains(fn ($row) => (string) data_get($row, 'key') === \App\Services\PackageAddonConfigService::EXTRA_KIOSK);

    $iconPaths = [
        'calendar' => '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M8 2v4"/><path d="M16 2v4"/><path d="M3 10h18"/>',
        'shield' => '<path d="M12 3 5 6v6c0 4 3 7 7 9 4-2 7-5 7-9V6l-7-3Z"/><path d="m9 12 2 2 4-5"/>',
        'lock' => '<rect x="5" y="10" width="14" height="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'headset' => '<path d="M4 14v-2a8 8 0 0 1 16 0v2"/><rect x="2.5" y="13" width="4" height="6" rx="1.5"/><rect x="17.5" y="13" width="4" height="6" rx="1.5"/><path d="M20 19a4 4 0 0 1-4 3h-3"/>',
        'check' => '<rect x="4" y="4" width="16" height="16" rx="3"/><path d="m9 12 2 2 4-5"/>',
        'grid' => '<rect x="4" y="4" width="6" height="6" rx="1.5"/><rect x="14" y="4" width="6" height="6" rx="1.5"/><rect x="4" y="14" width="6" height="6" rx="1.5"/><rect x="14" y="14" width="6" height="6" rx="1.5"/>',
        'briefcase' => '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M9 7V5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2"/><path d="M3 12h18"/><path d="M12 12v2"/>',
        'chart' => '<path d="M3 21h18"/><rect x="5" y="12" width="3.5" height="9" rx="1"/><rect x="10.25" y="7" width="3.5" height="14" rx="1"/><rect x="15.5" y="3" width="3.5" height="18" rx="1"/>',
        'crown' => '<path d="m3 8 4 3 5-7 5 7 4-3-2 11H5L3 8Z"/><path d="M5 19h14"/>',
        'badge' => '<path d="M8 3h8l3 4v13a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V7l3-4Z"/><path d="M8 3v4h8V3"/><path d="M9 14h6"/>',
        'kiosk' => '<rect x="6" y="3" width="12" height="14" rx="2"/><path d="M12 17v4"/><path d="M8 21h8"/><path d="M10 13h4"/>',
        'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a14 14 0 0 1 0 18"/><path d="M12 3a14 14 0 0 0 0 18"/>',
        'qr' => '<rect x="4" y="4" width="6" height="6" rx="1"/><rect x="14" y="4" width="6" height="6" rx="1"/><rect x="4" y="14" width="6" height="6" rx="1"/><path d="M14 14h2v2h-2z"/><path d="M18 18h2v2h-2z"/><path d="M19 14h1"/><path d="M14 19v1"/>',
        'fingerprint' => '<path d="M12 10a2 2 0 0 0-2 2c0 1.02-.1 2.51-.26 4"/><path d="M14 13.12c0 2.38 0 6.38-1 8.88"/><path d="M17.29 21.02c.12-.6.43-2.3.5-3.02"/><path d="M2 12a10 10 0 0 1 18-6"/><path d="M2 16h.01"/><path d="M21.8 16c.2-2 .131-5.354 0-6"/><path d="M5 19.5C5.5 18 6 15 6 12a6 6 0 0 1 .34-2"/><path d="M8.65 22c.21-.66.45-1.32.57-2"/><path d="M9 6.8a6 6 0 0 1 9 5.2v2"/>',
        'rfid' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M8.5 10.5a2.5 2.5 0 0 1 0 3"/><path d="M11.5 9a5 5 0 0 1 0 6"/><path d="M14.5 7.5a7.5 7.5 0 0 1 0 9"/>',
        'mobile' => '<rect x="7" y="2" width="10" height="20" rx="2"/><path d="M11 18h2"/>',
        'addon' => '<rect x="4" y="4" width="16" height="16" rx="3"/><path d="M12 8v8"/><path d="M8 12h8"/>',
    ];
    $ico = static function (string $name) use ($iconPaths): string {
        return '<svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            .($iconPaths[$name] ?? $iconPaths['addon'])
            .'</svg>';
    };
@endphp

<div class="w-full space-y-6">

    <div class="app-shop-hero">
        <div>
            <span class="app-shop-hero-eyebrow">Shop</span>
            <h1 class="app-shop-hero-title">Add-ons</h1>
            <p class="app-shop-hero-sub">
                @if($planName !== '')
                    Each add-on is billed with your {{ $planName }} plan, per {{ $periodWord }}. Add or remove them here.
                @else
                    Each add-on is billed with your plan, per {{ $periodWord }}. Add or remove them here.
                @endif
            </p>
        </div>
        <div class="app-shop-hero-actions">
            <a href="{{ route('settings.billing') }}" class="btn btn-secondary">Billing</a>
            <span style="font-size:13px;color:rgba(255,255,255,0.55);font-weight:600;">
                {{ $recurringCount }} billed {{ Str::plural('add-on', $recurringCount) }}
            </span>
        </div>
    </div>

    @if(($billingSkipped ?? false))
        <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-800 dark:border-amber-700 dark:bg-amber-500/10 dark:text-amber-200">
            Billing is paused for your gym, so add-ons cannot be bought yet. Contact support to start your subscription.
        </div>
    @elseif(! ($platformBillingEnabled ?? false))
        <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-800 dark:border-amber-700 dark:bg-amber-500/10 dark:text-amber-200">
            Card billing is not set up yet, so add-ons cannot be changed from here.
        </div>
    @endif

    {{-- Terminals --}}
    @php
        $terminals = is_array($terminals ?? null) ? $terminals : null;
        $countLabel = static fn ($value): string => $value === null ? 'Unlimited' : (string) (int) $value;
    @endphp
    @if($terminals !== null)
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900" aria-labelledby="addons-terminals-heading" data-terminal-summary>
            <h2 id="addons-terminals-heading" class="app-card-title">Your terminals</h2>
            <p class="app-card-sub">Each extra kiosk can run one check-in kiosk or one POS terminal.</p>
            <dl class="mt-4 grid gap-4 md:grid-cols-2">
                <div class="rounded-xl border border-slate-200 p-4 dark:border-slate-700" data-terminal-row="kiosks">
                    <dt class="text-sm font-bold text-slate-950 dark:text-white">Kiosk terminals</dt>
                    <dd class="mt-2 space-y-1 text-sm text-slate-600 dark:text-slate-300">
                        <p>Included with {{ $planName !== '' ? $planName : 'your plan' }}: <span class="font-bold text-slate-950 dark:text-white" data-kiosks-included>{{ $countLabel($terminals['kiosks']['included']) }}</span></p>
                        <p>Extra kiosks: <span class="font-bold text-slate-950 dark:text-white" data-kiosks-extra>{{ (int) $terminals['kiosks']['extra'] }}</span></p>
                        <p>In use: <span class="font-bold text-slate-950 dark:text-white" data-kiosks-in-use>{{ (int) $terminals['kiosks']['in_use'] }} of {{ $countLabel($terminals['kiosks']['total']) }}</span></p>
                    </dd>
                </div>
                <div class="rounded-xl border border-slate-200 p-4 dark:border-slate-700" data-terminal-row="pos">
                    <dt class="text-sm font-bold text-slate-950 dark:text-white">POS terminals</dt>
                    <dd class="mt-2 space-y-1 text-sm text-slate-600 dark:text-slate-300">
                        <p>Included with {{ $planName !== '' ? $planName : 'your plan' }}: <span class="font-bold text-slate-950 dark:text-white" data-pos-included>{{ $countLabel($terminals['pos']['included']) }}</span></p>
                        <p>In use: <span class="font-bold text-slate-950 dark:text-white" data-pos-in-use>{{ (int) $terminals['pos']['in_use'] }} of {{ $countLabel($terminals['pos']['total']) }}</span></p>
                        @if($extraKioskOffered)
                            <p data-pos-need-more>Need more? <a href="#addon-extra_kiosk" class="font-bold text-blue-700 hover:underline dark:text-blue-300">Buy extra kiosks</a>. Each one adds a POS terminal.</p>
                        @endif
                    </dd>
                </div>
            </dl>
        </section>
    @endif

    {{-- On your plan --}}
    <section class="space-y-4" aria-labelledby="addons-on-plan-heading">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h2 id="addons-on-plan-heading" class="app-card-title">On your plan</h2>
                <p class="app-card-sub">
                    @if($planName !== '')
                        Included with {{ $planName }}, or added and billed each {{ $periodWord }}.
                    @else
                        Included with your plan, or added and billed each {{ $periodWord }}.
                    @endif
                </p>
            </div>
            @if($recurringCount > 0)
                <p class="text-sm font-bold text-slate-950 dark:text-white" data-addons-recurring-total>Billed add-ons: {{ $recurringTotalLabel }}</p>
            @endif
        </div>

        @if($onPlanRows->isEmpty())
            <div class="app-empty">
                <h4>Nothing added yet</h4>
                <p>Add-ons you add show here with what they cost each {{ $periodWord }}.</p>
            </div>
        @else
            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                @foreach($onPlanRows as $addon)
                    @include('addons.partials.package-addon-card', ['addon' => $addon, 'ico' => $ico, 'canChange' => $canChange, 'currencyCode' => $currencyCode, 'periodWord' => $periodWord, 'extraKioskOffered' => $extraKioskOffered])
                @endforeach
            </div>
        @endif
    </section>

    {{-- Available to add --}}
    <section class="space-y-4" aria-labelledby="addons-available-heading">
        <div>
            <h2 id="addons-available-heading" class="app-card-title">Available to add</h2>
            <p class="app-card-sub">Prices are per {{ $periodWord }}@if($currencyCode !== '') in {{ $currencyCode }}@endif.</p>
        </div>

        @if($availableRows->isEmpty())
            <div class="app-empty">
                <h4>Nothing left to add</h4>
                <p>Every add-on your plan can take is already on it.</p>
            </div>
        @else
            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                @foreach($availableRows as $addon)
                    @include('addons.partials.package-addon-card', ['addon' => $addon, 'ico' => $ico, 'canChange' => $canChange, 'currencyCode' => $currencyCode, 'periodWord' => $periodWord, 'extraKioskOffered' => $extraKioskOffered])
                @endforeach
            </div>
        @endif
    </section>

    {{-- Not on this plan --}}
    @if($unavailableRows->isNotEmpty())
        <section class="space-y-4" aria-labelledby="addons-unavailable-heading">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h2 id="addons-unavailable-heading" class="app-card-title">Not available on your plan</h2>
                    <p class="app-card-sub">These need a different plan.</p>
                </div>
                <a href="{{ route('settings.billing') }}" class="text-sm font-bold text-blue-700 hover:underline dark:text-blue-300">Change plan</a>
            </div>

            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                @foreach($unavailableRows as $addon)
                    @include('addons.partials.package-addon-card', ['addon' => $addon, 'ico' => $ico, 'canChange' => $canChange, 'currencyCode' => $currencyCode, 'periodWord' => $periodWord, 'extraKioskOffered' => $extraKioskOffered])
                @endforeach
            </div>
        </section>
    @endif
</div>
@endsection

@push('scripts')
<script @cspNonce>
    document.querySelectorAll('[data-quantity-stepper]').forEach((stepper) => {
        const input = stepper.querySelector('input[type="number"]')
        if (!input) {
            return
        }

        stepper.querySelectorAll('[data-step]').forEach((button) => {
            button.addEventListener('click', () => {
                const step = Number(button.dataset.step || 0)
                const min = Number(input.getAttribute('min') || 1)
                // A no-longer-sold add-on can only go down, so it carries a max.
                const max = input.hasAttribute('max') ? Number(input.getAttribute('max')) : Infinity
                const current = Number(input.value || min)
                input.value = String(Math.min(max, Math.max(min, current + step)))
            })
        })
    })
</script>
@endpush
