@extends('layouts.app')

@section('title', 'Choose your launch package')

@section('content')
@php
    use App\Support\Billing\PlatformCurrency;

    // Everything on this page is printed from the picker payload
    // (App\Services\RegistrationPackagePickerPayload): plans, add-ons, prices,
    // the trial length and the commitment fee all come from live data.
    $picker = is_array($picker ?? null) ? $picker : [];
    $cur = $picker['currency'] ?? [];
    $trial = $picker['trial'] ?? [];
    $billing = $picker['billing'] ?? [];
    $plans = collect($picker['packages'] ?? [])->values();
    $addonTiles = array_values($picker['addons'] ?? []);

    $code = (string) ($cur['code'] ?? PlatformCurrency::normalize($billingCurrency ?? null));
    $currencySymbol = (string) ($cur['symbol'] ?? PlatformCurrency::symbol($code));
    $currencyLocale = (string) ($cur['locale'] ?? PlatformCurrency::locale($code));
    $currencyLocked = (bool) ($cur['locked'] ?? false);
    $currencyOptions = array_values($cur['options'] ?? []);

    $days = (int) ($trial['days'] ?? 14);
    $feeLabel = (string) ($trial['feeLabel'] ?? \App\Support\Billing\OnboardingCommitmentFee::label($code));
    $firstChargeDate = (string) ($trial['firstChargeDate'] ?? now()->addDays($days)->format('j M Y'));

    $platformEnabled = (bool) ($billing['platformEnabled'] ?? ($platformBillingEnabled ?? false));
    $anyAnnual = (bool) ($billing['anyAnnual'] ?? false);
    $savingsPercent = $billing['savingsPercent'] ?? null;

    $anyBuyableMonthly = $plans->contains(fn (array $plan): bool => (bool) $plan['monthly']['buyable']);
    $anyBuyable = $anyBuyableMonthly || $plans->contains(fn (array $plan): bool => (bool) ($plan['yearly']['buyable'] ?? false));

    // The recommended plan starts selected. When it cannot be bought in this
    // currency the first plan that can be takes its place.
    $recommended = $plans->firstWhere('recommended', true);
    $selected = ($recommended !== null && $recommended['monthly']['buyable'])
        ? $recommended
        : ($plans->first(fn (array $plan): bool => (bool) $plan['monthly']['buyable']) ?? $recommended ?? $plans->first());
    $selectedPerYear = $selected !== null && $selected['basePeriod'] === 'yearly';

    // A plan that is billed yearly to begin with takes yearly add-on prices.
    $addonPeriodKey = $selectedPerYear ? 'yearly' : 'monthly';

    // The charge after the trial is only promised when Pay can be pressed.
    $showRecurringNote = $platformEnabled && $selected !== null && (bool) $selected['monthly']['buyable'];

    // AED has no symbol of its own (it prints as "AED "), so the code is
    // not repeated next to it.
    $symbolText = static fn (string $symbol, string $currencyCode): string => trim($symbol) === $currencyCode ? '' : trim($symbol);

    $dash = "\u{2014}";
    $zeroLabel = PlatformCurrency::formatMinor(0, $code);
    $unavailableInCurrency = 'Not available in '.$code.' yet';
    $planGridRows = max(1, (int) ceil($plans->count() / 3));

    // How an add-on tile starts out for the plan that is selected on load.
    // The script keeps it in step when the plan or billing period changes.
    $addonState = static function (array $addon) use ($selected, $unavailableInCurrency, $addonPeriodKey): array {
        $rule = $selected['addons'][$addon['key']] ?? null;

        if ($rule['included'] ?? false) {
            return ['included', 'Included with '.($selected['name'] ?? 'this plan')];
        }

        if (! ($rule['canBuy'] ?? false)) {
            return ['off', 'Not available on '.($selected['name'] ?? 'this plan')];
        }

        if (! ($addon[$addonPeriodKey]['buyable'] ?? false)) {
            return ['off', $addonPeriodKey === 'yearly' && $addon['monthly']['buyable'] ? 'Monthly only' : $unavailableInCurrency];
        }

        return ['optional', 'Optional'];
    };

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
        return '<svg class="rp-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            .($iconPaths[$name] ?? $iconPaths['addon'])
            .'</svg>';
    };

    // What the script needs, and nothing else.
    $slimPlanPrice = static fn (?array $price): ?array => $price === null ? null : [
        'priceMinor' => (int) $price['priceMinor'],
        'priceLabel' => (string) $price['priceLabel'],
        'currency' => (string) $price['currency'],
        'buyable' => (bool) $price['buyable'],
    ];
    $slimAddonPrice = static fn (?array $price): ?array => $price === null ? null : [
        'unitMinor' => (int) $price['unitMinor'],
        'buyable' => (bool) $price['buyable'],
    ];

    $pickerJs = [
        'currency' => [
            'code' => $code,
            'symbol' => $currencySymbol,
            'locale' => $currencyLocale,
            'symbols' => (object) collect($currencyOptions)->pluck('symbol', 'code')->all(),
        ],
        'trial' => ['firstChargeDate' => $firstChargeDate],
        'billing' => ['platformEnabled' => $platformEnabled],
        'packages' => $plans->map(fn (array $plan): array => [
            'id' => (int) $plan['id'],
            'name' => (string) $plan['name'],
            'basePeriod' => (string) $plan['basePeriod'],
            'monthly' => $slimPlanPrice($plan['monthly']),
            'yearly' => $slimPlanPrice($plan['yearly']),
            'addons' => (object) $plan['addons'],
        ])->all(),
        'addons' => array_map(fn (array $addon): array => [
            'key' => (string) $addon['key'],
            'label' => (string) $addon['label'],
            'maxQuantity' => (int) $addon['maxQuantity'],
            'monthly' => $slimAddonPrice($addon['monthly']),
            'yearly' => $slimAddonPrice($addon['yearly']),
        ], $addonTiles),
    ];
@endphp

<script @cspNonce>
    document.documentElement.classList.add('package-selection-page');
</script>

<style>
    @import url('https://fonts.bunny.net/css?family=caveat:500,600');

    html.package-selection-page body {
        background: #f7fbff !important;
    }

    html.dark.package-selection-page body {
        background: #071426 !important;
    }

    /* <body> carries overflow-x-hidden from the layout, which makes it a
       scroll container and stops position: sticky from working. */
    html.package-selection-page body {
        overflow-x: hidden !important;
        overflow-x: clip !important;
    }

    html.package-selection-page #main-content {
        padding: 0 !important;
        overflow-x: hidden !important;
        overflow-x: clip !important;
    }

    html.package-selection-page .app-topbar {
        display: none !important;
    }

    html.package-selection-page footer {
        display: none !important;
    }

    [data-package-selection-shell] {
        --rp-blue: #006bff;
        --rp-fill: #006bff;
        --rp-fill-hover: #0057d1;
        --rp-blue-soft: #eaf2ff;
        --rp-blue-line: #c6dcfd;
        --rp-ink: #07111f;
        --rp-text: #334155;
        --rp-muted: #64748b;
        --rp-faint: #94a3b8;
        --rp-line: #dbe3ee;
        --rp-card-bg: rgba(255, 255, 255, 0.94);
        --rp-card-shadow: 0 18px 44px rgba(15, 23, 42, 0.06);
        --rp-well: #f3f6fb;
        --rp-green: #15803d;
        --rp-green-soft: #e7f6ec;
        --rp-purple: #7c3aed;
        --rp-purple-soft: #f1eaff;
        --rp-hero-bg: linear-gradient(120deg, #eaf2ff 0%, #f1f5fb 52%, #e3ebf7 100%);
        --rp-hero-ink: #1c3f7a;
        position: relative;
        min-height: 100vh;
        margin: 0;
        padding: 2rem 1.25rem 3rem;
        overflow-x: clip;
        background:
            radial-gradient(circle at 66% -12%, rgba(0, 107, 255, 0.1), transparent 26rem),
            linear-gradient(180deg, #fbfdff 0%, #f7fbff 44%, #f5f8fc 100%);
        color: var(--rp-ink);
        font-family: inherit;
    }

    html.dark [data-package-selection-shell] {
        --rp-blue: #6aa8ff;
        --rp-fill: #1f6fe5;
        --rp-fill-hover: #3b82f6;
        --rp-blue-soft: rgba(59, 130, 246, 0.16);
        --rp-blue-line: rgba(96, 165, 250, 0.4);
        --rp-ink: #f8fbff;
        --rp-text: #d5deec;
        --rp-muted: #9fb0ca;
        --rp-faint: #71829d;
        --rp-line: rgba(96, 116, 145, 0.36);
        --rp-card-bg: linear-gradient(180deg, rgba(18, 32, 55, 0.9), rgba(13, 25, 44, 0.92));
        --rp-card-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.06), 0 24px 56px rgba(2, 6, 23, 0.28);
        --rp-well: rgba(8, 20, 38, 0.66);
        --rp-green: #4ade80;
        --rp-green-soft: rgba(34, 197, 94, 0.16);
        --rp-purple: #c0a2ff;
        --rp-purple-soft: rgba(139, 92, 246, 0.2);
        --rp-hero-bg: linear-gradient(120deg, rgba(31, 111, 229, 0.26) 0%, rgba(18, 32, 55, 0.9) 58%, rgba(13, 25, 44, 0.92) 100%);
        --rp-hero-ink: #cfe1ff;
        background:
            radial-gradient(circle at 56% -10%, rgba(37, 99, 235, 0.24), transparent 30rem),
            linear-gradient(180deg, #08162a 0%, #061224 46%, #051021 100%);
    }

    [data-package-selection-shell] [data-package-theme-toggle] {
        background: rgba(255, 255, 255, 0.78);
        border-color: rgba(203, 213, 225, 0.9);
        box-shadow: 0 12px 32px rgba(15, 23, 42, 0.08);
    }

    html.dark [data-package-selection-shell] [data-package-theme-toggle] {
        background: rgba(15, 27, 47, 0.72);
        border-color: rgba(148, 163, 184, 0.32);
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.08), 0 18px 40px rgba(2, 6, 23, 0.36);
    }

    /* The app's focus ring is a box-shadow, which the shadows set on this
       page replace, so these controls get an outline instead. */
    [data-package-selection-shell] [data-package-theme-toggle]:focus-visible,
    .rp-pay:focus-visible {
        outline: 2px solid var(--rp-blue);
        outline-offset: 3px;
    }

    .rp-wrap {
        width: 100%;
        max-width: 78rem;
        margin: 0 auto;
    }

    .rp-sr-only {
        position: absolute;
        width: 1px;
        height: 1px;
        margin: -1px;
        padding: 0;
        overflow: hidden;
        clip: rect(0, 0, 0, 0);
        white-space: nowrap;
        border: 0;
    }

    .rp-ico {
        width: 1.25rem;
        height: 1.25rem;
        flex: none;
    }

    .rp-card {
        background: var(--rp-card-bg);
        border: 1px solid var(--rp-line);
        border-radius: 1rem;
        box-shadow: var(--rp-card-shadow);
    }

    .rp-round,
    .rp-tile {
        display: inline-flex;
        flex: none;
        align-items: center;
        justify-content: center;
        background: var(--rp-blue-soft);
        color: var(--rp-blue);
    }

    .rp-round {
        width: 2.5rem;
        height: 2.5rem;
        border-radius: 999px;
    }

    .rp-tile {
        width: 2.75rem;
        height: 2.75rem;
        border-radius: 0.8rem;
    }

    .rp-round--green,
    .rp-tile--green {
        background: var(--rp-green-soft);
        color: var(--rp-green);
    }

    .rp-tile--purple {
        background: var(--rp-purple-soft);
        color: var(--rp-purple);
    }

    /* Header */
    .rp-head {
        display: grid;
        gap: 1.5rem;
        align-items: center;
    }

    .rp-head-text {
        padding-right: 5.5rem;
    }

    .rp-eyebrow {
        margin: 0;
        font-size: 0.7rem;
        font-weight: 800;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: var(--rp-green);
    }

    .rp-title {
        margin: 0.5rem 0 0;
        font-size: 2rem;
        line-height: 1.15;
        font-weight: 900;
        letter-spacing: -0.02em;
        color: var(--rp-ink);
    }

    .rp-subtitle {
        max-width: 38rem;
        margin: 0.75rem 0 0;
        font-size: 0.95rem;
        line-height: 1.6;
        color: var(--rp-muted);
    }

    .rp-hero {
        position: relative;
        display: none;
        min-height: 9.5rem;
        overflow: hidden;
        border: 1px solid var(--rp-line);
        border-radius: 1.25rem;
        background: var(--rp-hero-bg);
    }

    .rp-hero-dumbbell {
        position: absolute;
        right: -1.5rem;
        bottom: -1.25rem;
        width: 15rem;
        height: auto;
        color: var(--rp-blue);
        opacity: 0.16;
        transform: rotate(-18deg);
    }

    .rp-hero-line {
        position: relative;
        max-width: 14rem;
        margin: 0;
        padding: 1.6rem 1.5rem;
        font-family: 'Caveat', 'Segoe Script', cursive;
        font-size: 1.85rem;
        font-weight: 600;
        line-height: 1.1;
        color: var(--rp-hero-ink);
        transform: rotate(-3deg);
    }

    /* Trust strip */
    .rp-trust {
        display: grid;
        margin-top: 1.5rem;
        padding: 0.4rem 1.25rem;
    }

    .rp-trust-item {
        display: flex;
        align-items: center;
        gap: 0.85rem;
        padding: 0.85rem 0;
    }

    .rp-trust-item + .rp-trust-item {
        border-top: 1px solid var(--rp-line);
    }

    .rp-trust-title {
        display: block;
        font-size: 0.85rem;
        font-weight: 800;
        color: var(--rp-ink);
    }

    .rp-trust-sub {
        display: block;
        margin-top: 0.1rem;
        font-size: 0.78rem;
        color: var(--rp-muted);
    }

    /* Banners */
    .rp-banner {
        margin-top: 1.25rem;
        padding: 0.9rem 1rem;
        border: 1px solid;
        border-radius: 0.8rem;
        font-size: 0.875rem;
        font-weight: 600;
    }

    .rp-banner--error {
        border-color: #fecaca;
        background: #fef2f2;
        color: #991b1b;
    }

    .rp-banner--warn {
        border-color: #fde68a;
        background: #fffbeb;
        color: #78350f;
    }

    .rp-banner--info {
        border-color: var(--rp-blue-line);
        background: var(--rp-blue-soft);
        color: var(--rp-ink);
    }

    html.dark .rp-banner--error {
        border-color: rgba(127, 29, 29, 0.7);
        background: rgba(69, 10, 10, 0.4);
        color: #fecaca;
    }

    html.dark .rp-banner--warn {
        border-color: rgba(120, 53, 15, 0.7);
        background: rgba(69, 26, 3, 0.4);
        color: #fde68a;
    }

    /* Currency and billing period */
    .rp-controls {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 0.9rem 1.5rem;
        margin-top: 1.5rem;
    }

    .rp-control {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 0.6rem;
        font-size: 0.8rem;
        font-weight: 700;
        color: var(--rp-muted);
    }

    .rp-seg {
        display: inline-flex;
        flex-wrap: wrap;
        gap: 0.15rem;
        padding: 0.2rem;
        border: 1px solid var(--rp-line);
        border-radius: 1.1rem;
        background: var(--rp-card-bg);
    }

    .rp-seg-item {
        display: inline-flex;
        align-items: center;
        gap: 0.3rem;
        min-height: 1.9rem;
        padding: 0 0.5rem;
        border: 0;
        border-radius: 999px;
        background: transparent;
        font: inherit;
        font-size: 0.75rem;
        font-weight: 800;
        line-height: 1;
        color: var(--rp-text);
        text-decoration: none;
        cursor: pointer;
        transition: background-color 0.15s ease, color 0.15s ease;
    }

    .rp-seg-item:hover {
        background: var(--rp-well);
    }

    .rp-seg-item.is-active,
    .rp-seg-item.is-active:hover {
        background: var(--rp-fill);
        color: #ffffff;
    }

    .rp-control--period {
        margin-left: auto;
    }

    .rp-seg--period .rp-seg-item {
        min-height: 2.1rem;
        padding: 0 1.05rem;
    }

    .rp-save {
        display: inline-flex;
        align-items: center;
        min-height: 1.75rem;
        padding: 0 0.7rem;
        border-radius: 999px;
        background: var(--rp-green-soft);
        font-size: 0.72rem;
        font-weight: 800;
        color: var(--rp-green);
    }

    /* Plans and summary */
    .rp-main {
        display: grid;
        gap: 1.75rem 1.25rem;
        margin-top: 2rem;
        align-items: stretch;
    }

    .rp-plan {
        position: relative;
        display: block;
        min-width: 0;
        cursor: pointer;
    }

    .rp-plan-card {
        position: relative;
        display: flex;
        flex-direction: column;
        height: 100%;
        padding: 1.5rem 1.25rem 1.25rem;
        transition: border-color 0.15s ease, box-shadow 0.15s ease, transform 0.15s ease;
    }

    .rp-plan:hover .rp-plan-card {
        transform: translateY(-2px);
    }

    .rp-plan--recommended .rp-plan-card {
        border-color: var(--rp-blue);
    }

    .rp-plan-radio:checked + .rp-plan-card {
        border-color: var(--rp-blue);
        box-shadow: 0 0 0 3px rgba(0, 107, 255, 0.16), var(--rp-card-shadow);
    }

    .rp-plan:has(input:checked) .rp-plan-card {
        border-color: var(--rp-blue);
        box-shadow: 0 0 0 3px rgba(0, 107, 255, 0.16), var(--rp-card-shadow);
    }

    .rp-plan-radio:focus-visible + .rp-plan-card {
        outline: 2px solid var(--rp-blue);
        outline-offset: 3px;
    }

    .rp-popular {
        position: absolute;
        top: 0;
        left: 50%;
        padding: 0.3rem 0.8rem;
        border-radius: 999px;
        background: var(--rp-fill);
        font-size: 0.68rem;
        font-weight: 800;
        line-height: 1;
        white-space: nowrap;
        color: #ffffff;
        transform: translate(-50%, -50%);
    }

    .rp-plan-head {
        display: flex;
        align-items: flex-start;
        gap: 0.85rem;
    }

    .rp-plan-name {
        margin: 0;
        font-size: 1.05rem;
        font-weight: 900;
        letter-spacing: -0.01em;
        color: var(--rp-ink);
    }

    .rp-plan-desc {
        display: block;
        margin: 0.3rem 0 0;
        font-size: 0.78rem;
        line-height: 1.5;
        color: var(--rp-muted);
    }

    .rp-price {
        display: flex;
        flex-wrap: wrap;
        align-items: baseline;
        gap: 0.15rem 0.4rem;
        margin-top: 1.25rem;
    }

    .rp-price-amount {
        font-size: 1.85rem;
        font-weight: 900;
        line-height: 1.1;
        letter-spacing: -0.02em;
        color: var(--rp-ink);
    }

    .rp-price-period {
        font-size: 0.8rem;
        font-weight: 700;
        color: var(--rp-muted);
    }

    .rp-price-note {
        margin: 0.4rem 0 0;
        font-size: 0.75rem;
        font-weight: 600;
        color: var(--rp-muted);
    }

    .rp-choose {
        display: flex;
        align-items: center;
        justify-content: center;
        min-height: 2.6rem;
        margin-top: 1.1rem;
        padding: 0.5rem 0.75rem;
        border: 1.5px solid var(--rp-blue);
        border-radius: 0.7rem;
        font-size: 0.8rem;
        font-weight: 800;
        text-align: center;
        color: var(--rp-blue);
        transition: background-color 0.15s ease, color 0.15s ease;
    }

    .rp-plan-radio:checked + .rp-plan-card .rp-choose {
        border-color: var(--rp-fill);
        background: var(--rp-fill);
        color: #ffffff;
    }

    .rp-plan:has(input:checked) .rp-choose {
        border-color: var(--rp-fill);
        background: var(--rp-fill);
        color: #ffffff;
    }

    .rp-plan.is-unavailable {
        cursor: not-allowed;
    }

    .rp-plan.is-unavailable .rp-plan-radio + .rp-plan-card {
        box-shadow: var(--rp-card-shadow);
        opacity: 0.58;
        transform: none;
    }

    .rp-plan.is-unavailable .rp-plan-radio + .rp-plan-card .rp-choose {
        border-color: var(--rp-line);
        background: transparent;
        color: var(--rp-muted);
    }

    .rp-features {
        margin-top: 1.25rem;
    }

    .rp-feature {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 0.15rem 0.75rem;
        padding: 0.5rem 0;
        border-top: 1px solid var(--rp-line);
        font-size: 0.78rem;
        color: var(--rp-text);
    }

    .rp-feature-label {
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
        flex: none;
    }

    .rp-feature-label .rp-ico {
        width: 1rem;
        height: 1rem;
        color: var(--rp-faint);
    }

    .rp-feature-value {
        min-width: 0;
        margin-left: auto;
        font-weight: 800;
        text-align: right;
        color: var(--rp-ink);
    }

    .rp-feature-value.is-off {
        font-weight: 700;
        color: var(--rp-faint);
    }

    .rp-all-features {
        margin-top: auto;
        padding-top: 1rem;
        font-size: 0.78rem;
        font-weight: 800;
        color: var(--rp-blue);
        text-decoration: none;
    }

    .rp-all-features:hover {
        text-decoration: underline;
    }

    .rp-summary-col {
        min-width: 0;
    }

    .rp-summary {
        padding: 1.25rem;
    }

    .rp-summary-title {
        margin: 0;
        font-size: 0.75rem;
        font-weight: 900;
        letter-spacing: 0.06em;
        text-transform: uppercase;
        color: var(--rp-ink);
    }

    .rp-sum-block {
        padding: 1rem 0;
        border-bottom: 1px solid var(--rp-line);
    }

    .rp-sum-block--plain {
        border-bottom: 0;
        padding-bottom: 0.25rem;
    }

    .rp-sum-label {
        margin: 0 0 0.6rem;
        font-size: 0.75rem;
        font-weight: 700;
        color: var(--rp-muted);
    }

    .rp-sum-row {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 0.75rem;
        font-size: 0.85rem;
        color: var(--rp-text);
    }

    .rp-sum-row + .rp-sum-row {
        margin-top: 0.6rem;
    }

    .rp-sum-row--muted {
        color: var(--rp-muted);
    }

    .rp-sum-right {
        flex: none;
        text-align: right;
    }

    .rp-sum-strong {
        font-weight: 800;
        color: var(--rp-ink);
    }

    .rp-sum-small {
        display: block;
        margin-top: 0.15rem;
        font-size: 0.7rem;
        font-weight: 600;
        color: var(--rp-muted);
    }

    .rp-today {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 0.75rem;
        margin-top: 1rem;
        padding: 0.85rem 1rem;
        border: 1px solid var(--rp-blue-line);
        border-radius: 0.8rem;
        background: var(--rp-blue-soft);
        font-size: 0.9rem;
        font-weight: 800;
        color: var(--rp-blue);
    }

    .rp-today-amount {
        font-size: 1.35rem;
        font-weight: 900;
    }

    .rp-pay {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 0.5rem;
        width: 100%;
        min-height: 3rem;
        margin-top: 1rem;
        padding: 0.7rem 1rem;
        border: 0;
        border-radius: 0.8rem;
        background: var(--rp-fill);
        box-shadow: 0 12px 26px rgba(0, 107, 255, 0.22);
        font: inherit;
        font-size: 0.9rem;
        font-weight: 800;
        color: #ffffff;
        cursor: pointer;
        transition: background-color 0.15s ease;
    }

    .rp-pay:hover {
        background: var(--rp-fill-hover);
    }

    .rp-pay:disabled {
        box-shadow: none;
        opacity: 0.55;
        cursor: not-allowed;
    }

    .rp-pay:disabled:hover {
        background: var(--rp-fill);
    }

    .rp-pay .rp-ico {
        width: 1rem;
        height: 1rem;
    }

    .rp-recurring:empty {
        display: none;
    }

    .rp-fineprint,
    .rp-recurring {
        margin: 0.7rem 0 0;
        font-size: 0.72rem;
        font-weight: 600;
        text-align: center;
        color: var(--rp-muted);
    }

    .rp-recurring {
        margin-top: 0.3rem;
        font-weight: 500;
    }

    .rp-perks {
        display: grid;
        gap: 0.75rem;
        margin-top: 1.1rem;
        padding-top: 1.1rem;
        border-top: 1px solid var(--rp-line);
        font-size: 0.78rem;
        font-weight: 600;
        color: var(--rp-text);
    }

    .rp-perk {
        display: flex;
        align-items: center;
        gap: 0.7rem;
    }

    .rp-perk .rp-ico {
        width: 1rem;
        height: 1rem;
        color: var(--rp-blue);
    }

    /* Add-ons */
    /* The add-ons sit inside the plan grid, between the plans and the summary
       in page order, so a narrow screen reads plan, add-ons, then pay. */
    .rp-addons {
        grid-column: 1 / -1;
        min-width: 0;
        margin-top: 0.75rem;
    }

    .rp-addons-head {
        display: flex;
        align-items: center;
        gap: 0.85rem;
    }

    .rp-section-title {
        margin: 0;
        font-size: 1.1rem;
        font-weight: 900;
        color: var(--rp-ink);
    }

    .rp-section-sub {
        margin: 0.2rem 0 0;
        font-size: 0.82rem;
        color: var(--rp-muted);
    }

    .rp-addon-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(min(100%, max(17rem, calc((100% - 2rem) / 3))), 1fr));
        gap: 1rem;
        margin-top: 1.25rem;
    }

    .rp-addon {
        position: relative;
        min-width: 0;
        padding: 1rem;
        container-type: inline-size;
        transition: border-color 0.15s ease, opacity 0.15s ease;
    }

    .rp-addon.is-on {
        border-color: var(--rp-blue);
    }

    .rp-addon.is-off {
        opacity: 0.6;
    }

    .rp-addon-in {
        display: grid;
        grid-template-columns: auto minmax(0, 1fr);
        grid-template-areas:
            "icon text"
            "side side";
        gap: 0.85rem;
        height: 100%;
    }

    .rp-addon-in > .rp-tile {
        grid-area: icon;
        width: 2.5rem;
        height: 2.5rem;
    }

    .rp-addon-text {
        grid-area: text;
        min-width: 0;
    }

    .rp-addon-title {
        margin: 0;
        font-size: 0.88rem;
        font-weight: 800;
        line-height: 1.3;
        color: var(--rp-ink);
    }

    .rp-addon-copy {
        margin: 0.25rem 0 0;
        font-size: 0.76rem;
        line-height: 1.5;
        color: var(--rp-muted);
    }

    .rp-addon-status {
        margin: 0.4rem 0 0;
        font-size: 0.72rem;
        font-weight: 700;
        color: var(--rp-faint);
    }

    .rp-addon.is-included .rp-addon-status {
        color: var(--rp-green);
    }

    .rp-addon.is-included .rp-addon-side {
        display: none;
    }

    .rp-addon-side {
        grid-area: side;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 0.75rem;
        align-self: end;
        padding-top: 0.85rem;
        border-top: 1px solid var(--rp-line);
    }

    .rp-addon-price {
        margin: 0;
        font-size: 0.88rem;
        font-weight: 800;
        white-space: nowrap;
        color: var(--rp-ink);
    }

    .rp-addon-unit {
        margin: 0.1rem 0 0;
        font-size: 0.7rem;
        font-weight: 600;
        color: var(--rp-muted);
    }

    .rp-stepper {
        display: inline-grid;
        grid-template-columns: 2rem 2.4rem 2rem;
        flex: none;
        height: 2.1rem;
        overflow: hidden;
        border: 1px solid var(--rp-line);
        border-radius: 0.65rem;
        background: var(--rp-card-bg);
    }

    .rp-step {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        padding: 0;
        border: 0;
        background: transparent;
        font: inherit;
        font-size: 1rem;
        font-weight: 800;
        line-height: 1;
        color: var(--rp-blue);
        cursor: pointer;
    }

    .rp-step:hover {
        background: var(--rp-blue-soft);
    }

    .rp-step:focus-visible {
        outline: 2px solid var(--rp-blue);
        outline-offset: -2px;
        box-shadow: none;
    }

    .rp-step:disabled {
        background: transparent;
        color: var(--rp-faint);
        cursor: not-allowed;
    }

    .rp-qty {
        width: 100%;
        height: 100%;
        margin: 0;
        padding: 0;
        border: 0;
        border-left: 1px solid var(--rp-line);
        border-right: 1px solid var(--rp-line);
        border-radius: 0;
        background: transparent;
        box-shadow: none;
        font: inherit;
        font-size: 0.82rem;
        font-weight: 800;
        text-align: center;
        color: var(--rp-ink);
        appearance: textfield;
        -moz-appearance: textfield;
    }

    .rp-qty::-webkit-outer-spin-button,
    .rp-qty::-webkit-inner-spin-button {
        margin: 0;
        -webkit-appearance: none;
    }

    .rp-qty:focus {
        outline: 2px solid var(--rp-blue);
        outline-offset: -2px;
        box-shadow: none;
    }

    .rp-qty:disabled {
        color: var(--rp-faint);
    }

    @container (min-width: 23rem) {
        .rp-addon-in {
            grid-template-columns: auto minmax(0, 1fr) auto;
            grid-template-areas: "icon text side";
        }

        .rp-addon-side {
            flex-direction: column;
            align-items: flex-end;
            justify-content: flex-start;
            align-self: start;
            padding-top: 0;
            border-top: 0;
            text-align: right;
        }
    }

    /* Help band and empty state */
    .rp-help {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 1rem;
        margin-top: 2rem;
        padding: 1.1rem 1.25rem;
    }

    .rp-help-text {
        flex: 1 1 14rem;
        min-width: 0;
    }

    .rp-help-title {
        margin: 0;
        font-size: 0.95rem;
        font-weight: 800;
        color: var(--rp-ink);
    }

    .rp-help-sub {
        margin: 0.15rem 0 0;
        font-size: 0.82rem;
        color: var(--rp-muted);
    }

    .rp-btn-outline {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-height: 2.6rem;
        padding: 0.5rem 1.1rem;
        border: 1.5px solid var(--rp-blue);
        border-radius: 0.7rem;
        font-size: 0.82rem;
        font-weight: 800;
        color: var(--rp-blue);
        text-decoration: none;
        transition: background-color 0.15s ease;
    }

    .rp-btn-outline:hover {
        background: var(--rp-blue-soft);
    }

    .rp-empty {
        margin-top: 1.5rem;
        padding: 2rem;
        text-align: center;
    }

    .rp-empty-title {
        margin: 0;
        font-size: 1.1rem;
        font-weight: 800;
        color: var(--rp-ink);
    }

    .rp-empty-sub {
        margin: 0.5rem 0 0;
        font-size: 0.875rem;
        color: var(--rp-muted);
    }

    @media (min-width: 640px) {
        [data-package-selection-shell] {
            padding: 2rem 2rem 3rem;
        }

        .rp-title {
            font-size: 2.15rem;
        }
    }

    /* The layout's sidebar takes 280px from 640px up, so the columns below
       wait for 1024px, where the content is wide enough to hold them. */
    @media (min-width: 1024px) {
        [data-package-selection-shell] {
            padding: 2rem 2.5rem 3.5rem;
        }

        .rp-trust {
            grid-template-columns: repeat(3, minmax(0, 1fr));
            padding: 1rem 0.5rem;
        }

        .rp-trust-item {
            padding: 0.15rem 1.1rem;
        }

        .rp-trust-item + .rp-trust-item {
            border-top: 0;
            border-left: 1px solid var(--rp-line);
        }

        .rp-main {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }

        .rp-summary-col {
            grid-column: 1 / -1;
        }
    }

    @media (min-width: 1280px) {
        .rp-head {
            grid-template-columns: minmax(0, 1fr) 23rem;
            gap: 2.5rem;
        }

        .rp-head-text {
            padding-right: 0;
        }

        .rp-hero {
            display: block;
            margin-top: 2.5rem;
        }

        .rp-main {
            grid-template-columns: repeat(3, minmax(0, 1fr));
        }

        .rp-summary-col {
            grid-column: 1 / -1;
        }
    }

    @media (min-width: 1024px) and (max-width: 1439px) {
        .rp-summary {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            column-gap: 2.5rem;
            align-items: start;
        }

        .rp-summary-title {
            grid-column: 1 / -1;
        }
    }

    @media (min-width: 1440px) {
        .rp-main {
            grid-template-columns: repeat(3, minmax(0, 1fr)) 20rem;
        }

        .rp-summary-col {
            grid-column: 4;
            grid-row: 1 / span var(--rp-rows, 1);
        }

        .rp-addons {
            grid-row: calc(var(--rp-rows, 1) + 1);
        }

        .rp-summary {
            position: sticky;
            top: 1.5rem;
        }
    }

    @media (min-width: 1440px) and (max-width: 1599px) {
        .rp-price-amount {
            font-size: 1.55rem;
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .rp-plan-card,
        .rp-choose,
        .rp-seg-item,
        .rp-pay,
        .rp-addon,
        .rp-btn-outline {
            transition: none;
        }

        .rp-plan:hover .rp-plan-card {
            transform: none;
        }
    }
</style>

<div
    data-package-checkout
    data-registration-package-mockup
    data-package-selection-shell
    data-currency="{{ $code }}"
    data-currency-symbol="{{ $currencySymbol }}"
    data-currency-locale="{{ $currencyLocale }}"
>
    <button
        type="button"
        class="absolute right-5 top-6 z-20 inline-flex h-10 items-center gap-1 rounded-full border px-2 text-slate-500 transition hover:text-slate-950 dark:text-slate-300 dark:hover:text-white sm:right-8 lg:right-10 xl:right-12"
        data-theme-toggle
        data-package-theme-toggle
        aria-label="Toggle theme"
    >
        <span class="inline-flex h-7 w-7 items-center justify-center rounded-full">
            <svg class="h-4 w-4 block dark:hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
            <svg class="h-4 w-4 hidden dark:block" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
        </span>
        <span class="inline-flex h-7 w-7 items-center justify-center rounded-full">
            <svg class="h-4 w-4 hidden dark:block" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>
            <svg class="h-4 w-4 block dark:hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
        </span>
    </button>

    <div class="rp-wrap">
        <header class="rp-head">
            <div class="rp-head-text">
                <p class="rp-eyebrow">Step 4 of 4</p>
                <h1 class="rp-title">Choose your launch package</h1>
                <p class="rp-subtitle">
                    Start with a {{ $feeLabel }} commitment payment, get full access for {{ $days }} days, then continue on the package that fits your gym.
                </p>
            </div>

            <div class="rp-hero" data-package-hero aria-hidden="true">
                <svg class="rp-hero-dumbbell" viewBox="0 0 200 100" fill="currentColor">
                    <rect x="44" y="44" width="112" height="12" rx="6"/>
                    <rect x="28" y="20" width="20" height="60" rx="7"/>
                    <rect x="10" y="32" width="14" height="36" rx="6"/>
                    <rect x="152" y="20" width="20" height="60" rx="7"/>
                    <rect x="176" y="32" width="14" height="36" rx="6"/>
                </svg>
                <p class="rp-hero-line">Everything you need to run your gym</p>
            </div>
        </header>

        @if(session('error'))
            <div class="rp-banner rp-banner--error" role="alert">
                {{ session('error') }}
            </div>
        @endif

        @if(! $platformEnabled)
            <div class="rp-banner rp-banner--warn" role="alert">
                Billing is temporarily unavailable. Please contact support.
            </div>
        @endif

        <div class="rp-card rp-trust" data-package-trust-strip="top">
            <div class="rp-trust-item">
                <span class="rp-round">{!! $ico('calendar') !!}</span>
                <span>
                    <span class="rp-trust-title">{{ $days }}-day trial for {{ $feeLabel }}</span>
                    <span class="rp-trust-sub">Full access to all features</span>
                </span>
            </div>
            <div class="rp-trust-item">
                <span class="rp-round">{!! $ico('shield') !!}</span>
                <span>
                    <span class="rp-trust-title">Cancel anytime</span>
                    <span class="rp-trust-sub">No long-term contracts</span>
                </span>
            </div>
            <div class="rp-trust-item">
                <span class="rp-round rp-round--green">{!! $ico('lock') !!}</span>
                <span>
                    <span class="rp-trust-title">Secure checkout</span>
                    <span class="rp-trust-sub">Card details handled by Stripe</span>
                </span>
            </div>
        </div>

        <div class="rp-controls">
            <div class="rp-control" data-billing-currency-switch>
                @if($currencyLocked)
                    @php $lockedSymbol = $symbolText($currencySymbol, $code); @endphp
                    <span>Your account is billed in {{ $code }}@if($lockedSymbol !== '') ({{ $lockedSymbol }})@endif.</span>
                @else
                    <span>Show prices in:</span>
                    <div class="rp-seg" role="group" aria-label="Billing currency">
                        @foreach($currencyOptions as $option)
                            @php $isCurrentCurrency = $option['code'] === $code; @endphp
                            <a
                                href="{{ route('register.packages.show', ['currency' => $option['code']], false) }}"
                                class="rp-seg-item {{ $isCurrentCurrency ? 'is-active' : '' }}"
                                title="{{ $option['name'] }}"
                                data-billing-currency-option="{{ $option['code'] }}"
                                @if($isCurrentCurrency) aria-current="true" @endif
                            >
                                @if($symbolText((string) $option['symbol'], (string) $option['code']) !== '')
                                    <span>{{ $option['symbol'] }}</span>
                                @endif
                                <span>{{ $option['code'] }}</span>
                            </a>
                        @endforeach
                    </div>
                @endif
            </div>

            @if($plans->isNotEmpty() && $anyAnnual)
                <div class="rp-control rp-control--period">
                    <div class="rp-seg rp-seg--period" role="group" aria-label="Billing period" data-billing-period-toggle>
                        <button type="button" class="rp-seg-item is-active" data-billing-toggle="monthly" aria-pressed="true">Monthly</button>
                        <button type="button" class="rp-seg-item" data-billing-toggle="yearly" aria-pressed="false">Yearly</button>
                    </div>
                    @if($savingsPercent !== null)
                        <span class="rp-save" data-savings-badge>Save up to {{ (int) $savingsPercent }}%</span>
                    @endif
                </div>
            @endif
        </div>

        @if($plans->isEmpty())
            <div class="rp-card rp-empty">
                <h2 class="rp-empty-title">No packages are currently available.</h2>
                <p class="rp-empty-sub">Please contact support and we will help finish your setup.</p>
            </div>
        @else
            @if(! $anyBuyable)
                <div class="rp-banner rp-banner--info" data-no-buyable-plan-notice>
                    @if($currencyLocked)
                        No plan can be bought in {{ $code }} yet. Please contact support.
                    @else
                        No plan can be bought in {{ $code }} yet. Pick another currency above or contact support.
                    @endif
                </div>
            @endif

            <form method="POST" action="{{ route('register.packages.checkout', absolute: false) }}" data-package-form>
                @csrf
                <input type="hidden" name="billing_period" value="monthly" data-billing-period-input>
                @unless($currencyLocked)
                    {{-- The checkout opens in the currency these prices were shown in. --}}
                    <input type="hidden" name="currency" value="{{ $code }}">
                @endunless

                <div class="rp-main" style="--rp-rows: {{ $planGridRows }};" data-onboarding-package-grid>
                    @foreach($plans as $plan)
                        @php
                            $monthly = $plan['monthly'];
                            $yearly = $plan['yearly'];
                            $monthlyBuyable = (bool) $monthly['buyable'];
                            $yearlyBuyable = (bool) ($yearly['buyable'] ?? false);
                            $perYearBase = $plan['basePeriod'] === 'yearly';
                            $isSelected = $selected !== null && $selected['id'] === $plan['id'];
                            $monthlyPeriodLabel = $perYearBase ? '/year' : '/month';
                            // A plan that cannot be bought at all leaves the reason to its button.
                            $yearlyPeriodLabel = match (true) {
                                $yearlyBuyable, $perYearBase => '/year',
                                $monthlyBuyable => 'Monthly only',
                                default => '',
                            };
                            $chooseLabel = 'Choose '.$plan['name'];
                        @endphp

                        <label
                            class="rp-plan {{ $plan['recommended'] ? 'rp-plan--recommended' : '' }} {{ $monthlyBuyable ? '' : 'is-unavailable' }}"
                            data-package-card
                            data-has-annual="{{ $yearlyBuyable ? '1' : '0' }}"
                            data-buyable-monthly="{{ $monthlyBuyable ? '1' : '0' }}"
                            data-buyable-yearly="{{ $yearlyBuyable ? '1' : '0' }}"
                        >
                            <input
                                class="rp-sr-only rp-plan-radio"
                                type="radio"
                                name="package_id"
                                value="{{ $plan['id'] }}"
                                data-package-radio
                                @checked($isSelected)
                                @disabled(! $monthlyBuyable)
                                required
                            >
                            <article class="rp-card rp-plan-card">
                                @if($plan['recommended'])
                                    <span class="rp-popular" data-most-popular>Most Popular</span>
                                @endif

                                <div class="rp-plan-head">
                                    <span class="rp-tile {{ $plan['icon'] === 'crown' ? 'rp-tile--purple' : '' }}">{!! $ico($plan['icon']) !!}</span>
                                    <span>
                                        <h2 class="rp-plan-name">{{ $plan['name'] }}</h2>
                                        @if($plan['description'] !== '')
                                            <span class="rp-plan-desc">{{ $plan['description'] }}</span>
                                        @endif
                                    </span>
                                </div>

                                <div class="rp-price">
                                    <span class="rp-price-amount"
                                        data-reg-plan-price
                                        data-monthly="{{ $monthly['priceLabel'] }}"
                                        data-yearly="{{ $yearlyBuyable ? $yearly['priceLabel'] : $dash }}">{{ $monthly['priceLabel'] }}</span>
                                    <span class="rp-price-period"
                                        data-reg-plan-period
                                        data-monthly="{{ $monthlyPeriodLabel }}"
                                        data-yearly="{{ $yearlyPeriodLabel }}">{{ $monthlyPeriodLabel }}</span>
                                </div>
                                <p class="rp-price-note">After your {{ $days }}-day trial.</p>

                                <span class="rp-choose" data-plan-choose data-choose-label="{{ $chooseLabel }}">{{ $monthlyBuyable ? $chooseLabel : $unavailableInCurrency }}</span>

                                <div class="rp-features">
                                    @foreach($plan['features'] as $feature)
                                        <div class="rp-feature" @if($feature['dataFeature']) data-package-feature="{{ $feature['dataFeature'] }}" @endif>
                                            <span class="rp-feature-label">{!! $ico('check') !!}{{ $feature['label'] }}</span>
                                            <span class="rp-feature-value {{ $feature['included'] === false ? 'is-off' : '' }}">{{ $feature['value'] }}</span>
                                        </div>
                                    @endforeach
                                </div>

                                <a href="{{ route('pricing', absolute: false) }}#plans-grid" class="rp-all-features" data-view-all-features-link>
                                    View all features <span aria-hidden="true">&rarr;</span>
                                </a>
                            </article>
                        </label>
                    @endforeach

                @if($addonTiles !== [])
                    <section class="rp-addons" data-addons-section>
                        <div class="rp-addons-head">
                            <span class="rp-tile">{!! $ico('grid') !!}</span>
                            <div>
                                <h2 class="rp-section-title">Add-ons (optional)</h2>
                                <p class="rp-section-sub">Add them now, or later from Settings &rarr; Billing. You can remove them at any time.</p>
                            </div>
                        </div>

                        <div class="rp-addon-grid">
                            @foreach($addonTiles as $addon)
                                @php
                                    $addonKey = $addon['key'];
                                    [$addonMode, $addonStatus] = $addonState($addon);
                                    $addonOff = $addonMode !== 'optional';
                                    $addonYearly = $addon['yearly'];
                                @endphp
                                <div
                                    class="rp-card rp-addon {{ $addonMode === 'off' ? 'is-off' : '' }} {{ $addonMode === 'included' ? 'is-included' : '' }}"
                                    data-addon-row="{{ $addonKey }}"
                                >
                                    <input
                                        class="rp-sr-only"
                                        type="checkbox"
                                        name="addons[]"
                                        value="{{ $addonKey }}"
                                        tabindex="-1"
                                        aria-hidden="true"
                                        data-addon-checkbox="{{ $addonKey }}"
                                        data-addon-price="{{ $addon['monthly']['unitMinor'] }}"
                                        data-addon-price-yearly="{{ $addonYearly['unitMinor'] ?? '' }}"
                                        @disabled($addonOff)
                                    >
                                    <div class="rp-addon-in">
                                        <span class="rp-tile">{!! $ico($addon['icon']) !!}</span>
                                        <div class="rp-addon-text">
                                            <p class="rp-addon-title" data-addon-title="{{ $addonKey }}">{{ $addon['label'] }}</p>
                                            @if($addon['description'] !== '')
                                                <p class="rp-addon-copy" data-addon-copy="{{ $addonKey }}">{{ $addon['description'] }}</p>
                                            @endif
                                            <p class="rp-addon-status" data-addon-status="{{ $addonKey }}">{{ $addonStatus }}</p>
                                        </div>
                                        <div class="rp-addon-side">
                                            <div>
                                                <p class="rp-addon-price"
                                                    data-addon-price-label="{{ $addonKey }}"
                                                    data-monthly="{{ $addon['monthly']['label'] }}"
                                                    data-yearly="{{ $addonYearly['label'] ?? $addon['monthly']['label'] }}">{{ $selectedPerYear ? ($addonYearly['label'] ?? $addon['monthly']['label']) : $addon['monthly']['label'] }}</p>
                                                @if($addon['unitLabel'])
                                                    <p class="rp-addon-unit">{{ $addon['unitLabel'] }}</p>
                                                @endif
                                            </div>
                                            <div class="rp-stepper" data-addon-quantity-controls="{{ $addonKey }}">
                                                <button
                                                    type="button"
                                                    class="rp-step"
                                                    aria-label="Remove one {{ $addon['label'] }}"
                                                    data-addon-quantity-step="{{ $addonKey }}"
                                                    data-addon-quantity-delta="-1"
                                                    disabled
                                                >&minus;</button>
                                                <input
                                                    type="number"
                                                    class="rp-qty"
                                                    inputmode="numeric"
                                                    value="0"
                                                    min="0"
                                                    max="{{ (int) $addon['maxQuantity'] }}"
                                                    aria-label="How many: {{ $addon['label'] }}"
                                                    data-addon-quantity="{{ $addonKey }}"
                                                    @if($addon['variableQuantity']) name="addon_quantities[{{ $addonKey }}]" @else readonly @endif
                                                    @disabled($addonOff)
                                                >
                                                <button
                                                    type="button"
                                                    class="rp-step"
                                                    aria-label="Add one {{ $addon['label'] }}"
                                                    data-addon-quantity-step="{{ $addonKey }}"
                                                    data-addon-quantity-delta="1"
                                                    @disabled($addonOff)
                                                >+</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </section>
                @endif

                    <aside class="rp-summary-col" data-checkout-addons>
                        <section class="rp-card rp-summary" data-checkout-summary-card>
                            <p class="rp-summary-title">Checkout summary</p>

                            <div class="rp-summary-lines">
                            <div class="rp-sum-block">
                                <p class="rp-sum-label">Selected Plan</p>
                                <div class="rp-sum-row">
                                    <span class="rp-sum-strong" data-selected-plan-name>{{ $selected['name'] }}</span>
                                    <span class="rp-sum-right">
                                        <span class="rp-sum-strong" data-selected-plan-price>{{ $selected['monthly']['priceLabel'] }}</span>
                                        <span class="rp-sum-small" data-selected-plan-billing>{{ $selectedPerYear ? 'Billed yearly' : 'Billed monthly' }}</span>
                                    </span>
                                </div>
                            </div>

                            <div class="rp-sum-block">
                                <p class="rp-sum-label">Add-ons</p>
                                <div data-selected-addons>
                                    <div class="rp-sum-row rp-sum-row--muted">
                                        <span>None selected</span>
                                        <span data-addons-total>{{ $zeroLabel }}</span>
                                    </div>
                                </div>
                            </div>

                            <div class="rp-sum-block rp-sum-block--plain">
                                <div class="rp-sum-row">
                                    <span data-subtotal-label>{{ $selectedPerYear ? 'Subtotal (Yearly)' : 'Subtotal (Monthly)' }}</span>
                                    <span class="rp-sum-strong" data-monthly-subtotal>{{ $selected['monthly']['priceLabel'] }}</span>
                                </div>
                                <div class="rp-sum-row">
                                    <span>Trial ({{ $days }} days)</span>
                                    <span class="rp-sum-strong" data-trial-fee>{{ $feeLabel }}</span>
                                </div>
                            </div>

                            </div>

                            <div class="rp-summary-pay">
                            <div class="rp-today">
                                <span>Today's Payment</span>
                                <span class="rp-today-amount" data-today-payment>{{ $feeLabel }}</span>
                            </div>

                            <button
                                type="submit"
                                class="rp-pay"
                                data-checkout-submit
                                @disabled(! $platformEnabled || ! $anyBuyableMonthly)
                            >
                                {!! $ico('lock') !!}
                                <span>Pay {{ $feeLabel }} and start trial</span>
                            </button>
                            <p class="rp-fineprint">Full access for {{ $days }} days. Cancel anytime.</p>
                            <p class="rp-recurring" data-recurring-note>@if($showRecurringNote)Then {{ $selected['monthly']['priceLabel'] }} every {{ $selectedPerYear ? 'year' : 'month' }}, from {{ $firstChargeDate }}.@endif</p>

                            <div class="rp-perks" data-package-summary-perks>
                                <div class="rp-perk">{!! $ico('clock') !!}<span>No long-term contracts</span></div>
                                <div class="rp-perk">{!! $ico('shield') !!}<span>Secure payments</span></div>
                                <div class="rp-perk">{!! $ico('headset') !!}<span>Priority support</span></div>
                            </div>
                            </div>
                        </section>
                    </aside>
                </div>
            </form>
        @endif

        <section class="rp-card rp-help" data-help-band>
            <span class="rp-round">{!! $ico('headset') !!}</span>
            <div class="rp-help-text">
                <p class="rp-help-title">Need help choosing?</p>
                <p class="rp-help-sub">Our team can help you find the right plan for your gym.</p>
            </div>
            <a href="{{ route('contact', absolute: false) }}" class="rp-btn-outline">Contact Support</a>
        </section>
    </div>
</div>

@push('scripts')
    <script @cspNonce>
        (() => {
            const root = document.querySelector('[data-package-checkout]');

            if (!root) {
                return;
            }

            const picker = {!! \Illuminate\Support\Js::from($pickerJs) !!};
            const currency = picker.currency;
            const plans = new Map(picker.packages.map((plan) => [String(plan.id), plan]));
            const one = (selector, scope = root) => scope.querySelector(selector);
            const all = (selector, scope = root) => Array.from(scope.querySelectorAll(selector));

            const radios = all('[data-package-radio]');
            const cards = all('[data-package-card]');
            const submit = one('[data-checkout-submit]');
            const periodInput = one('[data-billing-period-input]');
            const addonLines = one('[data-selected-addons]');
            const emptyAddonLine = addonLines ? addonLines.firstElementChild : null;
            const unavailableInCurrency = `Not available in ${currency.code} yet`;
            let period = 'monthly';

            // The plan the visitor picked themselves and the add-on quantities
            // they set. Something that cannot be bought in one billing period
            // comes back when the period is switched again.
            let chosenPlanId = (radios.find((item) => item.checked) || {}).value || null;
            const wanted = new Map();
            const addonsByKey = new Map(picker.addons.map((addon) => [addon.key, addon]));

            const money = (minor, code) => {
                const amount = Number(minor || 0) / 100;
                const symbols = currency.symbols || {};
                const symbol = Object.prototype.hasOwnProperty.call(symbols, code) ? symbols[code] : currency.symbol;
                let number = amount.toFixed(2);

                // Grouped the way the server prints its labels (1,234.56) in
                // every currency, so both read the same on one card.
                try {
                    number = amount.toLocaleString('en-US', {
                        minimumFractionDigits: 2,
                        maximumFractionDigits: 2,
                    });
                } catch (error) {
                    // Keep the plain two-decimal number.
                }

                return `${symbol}${number}`;
            };

            const setText = (node, text) => {
                if (node && node.textContent !== text) {
                    node.textContent = text;
                }
            };

            const planPrice = (plan, forPeriod) => (forPeriod === 'yearly' ? plan.yearly : plan.monthly);
            const planBuyable = (plan, forPeriod) => Boolean(planPrice(plan, forPeriod)?.buyable);
            const anyPlanBuyable = (forPeriod) => picker.packages.some((plan) => planBuyable(plan, forPeriod));

            // A plan that is billed yearly to begin with is yearly whichever
            // way the Monthly/Yearly switch is set: its add-ons take their
            // yearly prices and the checkout is posted as yearly.
            const periodFor = (plan) => (plan && plan.basePeriod === 'yearly' && plan.yearly ? 'yearly' : period);
            const planBuyableNow = (plan) => planBuyable(plan, periodFor(plan));
            const anyPlanBuyableNow = () => picker.packages.some(planBuyableNow);

            const selectedPlan = () => {
                const radio = radios.find((item) => item.checked);

                return radio ? plans.get(String(radio.value)) || null : null;
            };

            const quantityInput = (key) => one(`[data-addon-quantity="${key}"]`);

            const quantityOf = (addon) => {
                const input = quantityInput(addon.key);
                const value = Math.floor(Number(input ? input.value : 0));

                if (!Number.isFinite(value)) {
                    return 0;
                }

                return Math.min(addon.maxQuantity, Math.max(0, value));
            };

            const remember = (key) => {
                const addon = addonsByKey.get(key);

                if (addon) {
                    wanted.set(key, quantityOf(addon));
                }
            };

            // What a tile says for the chosen plan and billing period, and the
            // price it is sold at when it can be bought.
            const addonState = (addon, plan) => {
                const rule = plan && plan.addons ? plan.addons[addon.key] : null;

                if (rule && rule.included) {
                    return { mode: 'included', text: `Included with ${plan ? plan.name : 'this plan'}`, price: null };
                }

                if (!rule || !rule.canBuy) {
                    return { mode: 'off', text: `Not available on ${plan ? plan.name : 'this plan'}`, price: null };
                }

                const addonPeriod = periodFor(plan);
                const price = addonPeriod === 'yearly' ? addon.yearly : addon.monthly;

                if (price && price.buyable) {
                    return { mode: 'optional', text: 'Optional', price };
                }

                if (addonPeriod === 'yearly' && addon.monthly && addon.monthly.buyable) {
                    return { mode: 'off', text: 'Monthly only', price: null };
                }

                return { mode: 'off', text: unavailableInCurrency, price: null };
            };

            const renderPlans = () => {
                const yearly = period === 'yearly';

                cards.forEach((card) => {
                    const radio = one('[data-package-radio]', card);
                    const plan = radio ? plans.get(String(radio.value)) : null;

                    if (!radio || !plan) {
                        return;
                    }

                    const buyable = planBuyableNow(plan);
                    const price = one('[data-reg-plan-price]', card);
                    const periodNode = one('[data-reg-plan-period]', card);
                    const choose = one('[data-plan-choose]', card);
                    const attribute = yearly ? 'data-yearly' : 'data-monthly';

                    setText(price, price ? price.getAttribute(attribute) || '' : '');
                    setText(periodNode, periodNode ? periodNode.getAttribute(attribute) || '' : '');

                    radio.disabled = !buyable;
                    if (!buyable && radio.checked && anyPlanBuyableNow()) {
                        radio.checked = false;
                    }

                    card.classList.toggle('is-unavailable', !buyable);

                    if (choose) {
                        const blockedLabel = yearly && planBuyable(plan, 'monthly') ? 'Monthly only' : unavailableInCurrency;
                        setText(choose, buyable ? choose.getAttribute('data-choose-label') || '' : blockedLabel);
                    }
                });

                // The visitor's own pick is selected whenever it can be bought
                // in this billing period. While it cannot, the first plan that
                // can be bought stands in for it.
                const chosen = chosenPlanId === null ? null : radios.find((radio) => radio.value === chosenPlanId);

                if (chosen && !chosen.disabled) {
                    chosen.checked = true;
                } else if (!radios.some((radio) => radio.checked)) {
                    const fallback = radios.find((radio) => !radio.disabled);

                    if (fallback) {
                        fallback.checked = true;
                    }
                }
            };

            const renderAddonLines = (lines) => {
                if (!addonLines) {
                    return;
                }

                addonLines.replaceChildren();

                if (lines.length === 0) {
                    if (emptyAddonLine) {
                        addonLines.appendChild(emptyAddonLine);
                    }

                    return;
                }

                lines.forEach((line) => {
                    const row = document.createElement('div');
                    const label = document.createElement('span');
                    const amount = document.createElement('span');

                    row.className = 'rp-sum-row';
                    row.setAttribute('data-selected-addon-line', line.key);
                    label.textContent = `${line.label} \u00d7 ${line.quantity}`;
                    amount.className = 'rp-sum-strong';
                    amount.textContent = money(line.amount, currency.code);
                    row.append(label, amount);
                    addonLines.appendChild(row);
                });
            };

            const render = () => {
                renderPlans();

                const plan = selectedPlan();
                const planPeriod = periodFor(plan);
                const yearly = planPeriod === 'yearly';
                const price = plan ? planPrice(plan, planPeriod) || plan.monthly : null;
                const perYear = Boolean(plan) && ((yearly && Boolean(plan.yearly)) || plan.basePeriod === 'yearly');

                if (periodInput) {
                    periodInput.value = planPeriod;
                }
                const lines = [];
                let addonTotal = 0;

                picker.addons.forEach((addon) => {
                    const state = addonState(addon, plan);
                    const usable = state.mode === 'optional';
                    const tile = one(`[data-addon-row="${addon.key}"]`);
                    const checkbox = one(`[data-addon-checkbox="${addon.key}"]`);
                    const input = quantityInput(addon.key);
                    const priceLabel = one(`[data-addon-price-label="${addon.key}"]`);

                    // An add-on that cannot be bought shows 0, and the
                    // quantity the visitor set comes back with the add-on.
                    const quantity = usable ? Math.min(addon.maxQuantity, Math.max(0, wanted.get(addon.key) || 0)) : 0;

                    if (input) {
                        input.disabled = !usable;

                        // A number that is being typed is left alone.
                        if ((!usable || document.activeElement !== input) && input.value !== String(quantity)) {
                            input.value = String(quantity);
                        }
                    }

                    if (checkbox) {
                        checkbox.disabled = !usable;
                        checkbox.checked = usable && quantity > 0;
                    }

                    all(`[data-addon-quantity-step="${addon.key}"]`).forEach((button) => {
                        const delta = Number(button.getAttribute('data-addon-quantity-delta') || 0);
                        button.disabled = !usable || (delta < 0 ? quantity <= 0 : quantity >= addon.maxQuantity);
                    });

                    if (tile) {
                        tile.classList.toggle('is-off', state.mode === 'off');
                        tile.classList.toggle('is-included', state.mode === 'included');
                        tile.classList.toggle('is-on', quantity > 0);
                    }

                    setText(one(`[data-addon-status="${addon.key}"]`), state.text);

                    if (priceLabel) {
                        setText(priceLabel, priceLabel.getAttribute(yearly ? 'data-yearly' : 'data-monthly') || '');
                    }

                    if (quantity > 0 && state.price) {
                        const amount = Number(state.price.unitMinor || 0) * quantity;
                        addonTotal += amount;
                        lines.push({ key: addon.key, label: addon.label, quantity, amount });
                    }
                });

                renderAddonLines(lines);

                // With no add-ons the subtotal is the plan's own price label,
                // which already carries the right currency symbol.
                const subtotal = price
                    ? (lines.length === 0 ? price.priceLabel : money(price.priceMinor + addonTotal, price.currency))
                    : money(addonTotal, currency.code);

                setText(one('[data-selected-plan-name]'), plan ? plan.name : 'No plan selected');
                setText(one('[data-selected-plan-price]'), price ? price.priceLabel : '');
                setText(one('[data-selected-plan-billing]'), plan ? (perYear ? 'Billed yearly' : 'Billed monthly') : '');
                setText(one('[data-subtotal-label]'), perYear ? 'Subtotal (Yearly)' : 'Subtotal (Monthly)');
                setText(one('[data-monthly-subtotal]'), subtotal);

                // The charge after the trial is only promised when Pay can be pressed.
                const blocked = !picker.billing.platformEnabled || !plan || !planBuyableNow(plan);

                setText(
                    one('[data-recurring-note]'),
                    blocked ? '' : `Then ${subtotal} every ${perYear ? 'year' : 'month'}, from ${picker.trial.firstChargeDate}.`
                );

                if (submit) {
                    submit.disabled = blocked;
                }
            };

            const applyPeriod = (next) => {
                period = next === 'yearly' ? 'yearly' : 'monthly';

                all('[data-billing-toggle]').forEach((button) => {
                    const active = button.getAttribute('data-billing-toggle') === period;
                    button.classList.toggle('is-active', active);
                    button.setAttribute('aria-pressed', active ? 'true' : 'false');
                });

                render();
            };

            root.addEventListener('click', (event) => {
                const target = event.target instanceof Element ? event.target : null;
                const toggle = target ? target.closest('[data-billing-toggle]') : null;
                const step = target ? target.closest('[data-addon-quantity-step]') : null;

                if (toggle) {
                    applyPeriod(toggle.getAttribute('data-billing-toggle'));

                    return;
                }

                if (!step || step.disabled) {
                    return;
                }

                const stepKey = step.getAttribute('data-addon-quantity-step') || '';
                const input = quantityInput(stepKey);

                if (!input || input.disabled) {
                    return;
                }

                const max = Number(input.getAttribute('max') || 1);
                const delta = Number(step.getAttribute('data-addon-quantity-delta') || 0);
                const current = Math.floor(Number(input.value || 0));

                input.value = String(Math.min(max, Math.max(0, (Number.isFinite(current) ? current : 0) + delta)));
                remember(stepKey);
                render();
            });

            root.addEventListener('change', (event) => {
                const target = event.target instanceof Element ? event.target : null;

                if (!target) {
                    return;
                }

                if (target.matches('[data-addon-quantity]')) {
                    const max = Number(target.getAttribute('max') || 1);
                    const value = Math.floor(Number(target.value || 0));

                    target.value = String(Math.min(max, Math.max(0, Number.isFinite(value) ? value : 0)));
                    remember(target.getAttribute('data-addon-quantity') || '');
                    render();

                    return;
                }

                if (target.matches('[data-package-radio]')) {
                    chosenPlanId = target.value;
                    render();

                    // Add-ons the new plan cannot take are let go for good.
                    picker.addons.forEach((addon) => remember(addon.key));
                }
            });

            root.addEventListener('input', (event) => {
                if (event.target instanceof Element && event.target.matches('[data-addon-quantity]')) {
                    remember(event.target.getAttribute('data-addon-quantity') || '');
                    render();
                }
            });

            picker.addons.forEach((addon) => remember(addon.key));

            // A catalogue that can only be bought yearly opens on Yearly.
            applyPeriod(!anyPlanBuyable('monthly') && anyPlanBuyable('yearly') ? 'yearly' : 'monthly');
        })();
    </script>
@endpush
@endsection
