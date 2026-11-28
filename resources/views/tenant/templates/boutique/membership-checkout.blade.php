@php
    $isExistingMemberDetected = (bool) session('existing_member_detected', false);
    $existingMemberCheckoutHref = (string) session('existing_member_checkout_url', $existingMemberCheckoutUrl ?? '/member/billing/setup');

    $prefillName = trim((string) old('name', data_get($prefill, 'name', '')));
    $prefillFirstName = trim((string) old('first_name', data_get($prefill, 'first_name', '')));
    $prefillLastName = trim((string) old('last_name', data_get($prefill, 'last_name', '')));
    if ($prefillFirstName === '' && $prefillLastName === '' && $prefillName !== '') {
        $parts = preg_split('/\s+/', $prefillName) ?: [];
        $prefillFirstName = array_shift($parts) ?: '';
        $prefillLastName = trim(implode(' ', $parts));
    }
    if ($prefillName === '') {
        $prefillName = trim($prefillFirstName . ' ' . $prefillLastName);
    }

    $prefillEmail = trim((string) old('email', data_get($prefill, 'email', '')));
    $prefillPhone = trim((string) old('phone', data_get($prefill, 'phone', '')));
    $prefillDob = trim((string) old('date_of_birth', data_get($prefill, 'date_of_birth', '')));
    $prefillAddress1 = trim((string) old('address_line_1', data_get($prefill, 'address_line_1', '')));
    $prefillAddress2 = trim((string) old('address_line_2', data_get($prefill, 'address_line_2', '')));
    $prefillCity = trim((string) old('city', data_get($prefill, 'city', '')));
    $prefillPostcode = trim((string) old('postcode', data_get($prefill, 'postcode', '')));
    $prefillCountry = trim((string) old('country', data_get($prefill, 'country', 'United Kingdom')));
    $prefillCountry = $prefillCountry !== '' ? $prefillCountry : 'United Kingdom';
    $prefillEmergencyName = trim((string) old('emergency_contact_name', data_get($prefill, 'emergency_contact_name', '')));
    $prefillEmergencyPhone = trim((string) old('emergency_contact_phone', data_get($prefill, 'emergency_contact_phone', '')));
    $transactionalConsentChecked = old('transactional_consent', data_get($prefill, 'transactional_consent'));
    $marketingConsentChecked = old('marketing_consent', data_get($prefill, 'marketing_consent'));
    $waiverAcceptedChecked = old('waiver_accepted', data_get($prefill, 'waiver_accepted'));

    $minAgeYears = (int) config('kiosk.min_member_age_years', 16);
    $maxDob = now()->subYears($minAgeYears)->toDateString();
    $availablePlans = collect($availablePlans ?? [])
        ->filter(fn (mixed $plan): bool => $plan instanceof \App\Models\MembershipPlan)
        ->values();
    if (!$selectedPlan instanceof \App\Models\MembershipPlan && $availablePlans->isNotEmpty()) {
        $selectedPlan = $availablePlans->first();
    }

    $formatAmount = static function (float $amount, string $currency = 'GBP'): string {
        $currency = strtoupper(trim($currency));
        $prefix = $currency === 'GBP' ? html_entity_decode('&pound;') : $currency . ' ';

        return $prefix . number_format($amount, 2);
    };

    $selectedPlanName = $selectedPlan?->name ?? 'Selected membership';
    $selectedPlanPrice = $selectedPlan?->formatted_price ?? $formatAmount(0);
    $selectedJoiningFeeAmount = max(0.0, (float) ($selectedPlan?->joining_fee ?? 0));
    $selectedJoiningFee = $selectedPlan instanceof \App\Models\MembershipPlan
        ? $formatAmount($selectedJoiningFeeAmount, (string) ($selectedPlan->currency ?: 'GBP'))
        : $formatAmount(0);
    $selectedPlanPeriod = $selectedPlan instanceof \App\Models\MembershipPlan
        ? \App\Models\MembershipPlan::normalizeBillingPeriod((string) $selectedPlan->billing_period)
        : null;
    $selectedPlanIsRecurring = $selectedPlan instanceof \App\Models\MembershipPlan
        && (bool) $selectedPlan->auto_renew
        && in_array($selectedPlanPeriod, ['weekly', 'monthly', 'bi_annual', 'yearly'], true);
    $selectedPlanBillingDescription = $selectedPlan?->billing_description ?? '';
    $publicPaymentMethods = collect((array) ($publicPaymentMethods ?? []))
        ->filter(fn (mixed $method): bool => is_array($method) && filled($method['label'] ?? null))
        ->values()
        ->all();
    $selectedPlanRecurring = $selectedPlanIsRecurring && $selectedPlanBillingDescription !== ''
        ? $selectedPlanPrice . ' / ' . $selectedPlanBillingDescription
        : $selectedPlanPrice . ' one-time';
    $selectedPlanRecurringLabel = $selectedPlanIsRecurring ? 'Billing cycle' : 'Payment type';
    $selectedPaymentMethod = (string) old('payment_method', data_get(
        collect($publicPaymentMethods)->first(fn (array $method): bool => (bool) ($method['checkout_supported'] ?? false)),
        'payment_method',
        ''
    ));
    // Only a card or PayPal checkout takes the plan's joining fee, with the
    // first payment. Direct Debit and paying at the counter do not, so for
    // them the fee is left out of the summary and of today's total. The
    // script below keeps this in step with the method the buyer picks; this
    // is the method ticked when the page opens.
    $joiningFeeMethods = ['stripe', 'paypal'];
    $initialPaymentMethod = '';
    foreach ($publicPaymentMethods as $initialIndex => $initialMethod) {
        $initialValue = (string) ($initialMethod['payment_method'] ?? '');
        $initialDisabled = !((bool) ($initialMethod['checkout_supported'] ?? false))
            || ($initialValue === 'paypal' && $selectedPlanIsRecurring);
        $initialChecked = $selectedPaymentMethod !== ''
            ? $selectedPaymentMethod === $initialValue && !$initialDisabled
            : !$initialDisabled && $initialIndex === 0;
        if ($initialChecked) {
            $initialPaymentMethod = $initialValue;
            break;
        }
    }
    $selectedJoiningFeeCharged = $selectedJoiningFeeAmount > 0 && in_array($initialPaymentMethod, $joiningFeeMethods, true);
    $selectedTotalDue = $selectedPlan instanceof \App\Models\MembershipPlan && $selectedJoiningFeeCharged
        ? $formatAmount((float) $selectedPlan->price + $selectedJoiningFeeAmount, (string) ($selectedPlan->currency ?: 'GBP'))
        : $selectedPlanPrice;

    $homeHref = data_get($website, 'pages.home.href', '/');
    $contactHref = data_get($website, 'pages.contact.href', '/contact');
    $brandWords = collect(preg_split('/\s+/', trim($website['gym']['name'])) ?: [])->filter()->values();
    $brandMain = $brandWords->count() > 1 ? $brandWords->slice(0, -1)->implode(' ') : (string) ($brandWords->first() ?: $website['gym']['name']);
    $brandSub = $brandWords->count() > 1 ? (string) $brandWords->last() : 'Fitness';
    $navItems = [
        ['key' => 'home', 'label' => 'Home', 'href' => $homeHref],
        ['key' => 'facilities', 'label' => 'Facilities', 'href' => data_get($website, 'pages.facilities.href', '/facilities')],
        ['key' => 'memberships', 'label' => 'Memberships', 'href' => data_get($website, 'pages.memberships.href', '/memberships')],
        ['key' => 'coaching', 'label' => 'Coaching', 'href' => $homeHref . '#boutique-coaching'],
        ['key' => 'about', 'label' => 'About', 'href' => $homeHref . '#boutique-about'],
        ['key' => 'contact', 'label' => 'Contact', 'href' => $contactHref],
    ];
    $navItems = array_values(array_filter($navItems, fn (array $item): bool => in_array($item['key'], ['coaching', 'about'], true) || data_get($website, "pages.{$item['key']}.visible", true)));
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Membership Application | {{ $website['gym']['name'] }}</title>
    <x-google-analytics />
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700,800,900&display=swap" rel="stylesheet" />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        :root {
            color-scheme: light;
            --meta-blue: #0064E0;
            --meta-blue-hover: #0143B5;
            --ink: #1C2B33;
            --slate: #5D6C7B;
            --soft: #F1F4F7;
            --line: #DEE3E9;
            --field: #CED0D4;
        }

        body {
            margin: 0;
            background: #fff;
            color: var(--ink);
            font-family: Inter, "Helvetica Neue", Arial, sans-serif;
            -webkit-font-smoothing: antialiased;
        }

        .bc-page a { color: inherit; text-decoration: none; }
        .bc-shell { max-width: 1180px; margin: 0 auto; padding: 0 24px; }
        .bc-nav-wrap { position: sticky; top: 0; z-index: 50; padding: 12px 0; background: rgba(255,255,255,.78); backdrop-filter: blur(18px); border-bottom: 1px solid rgba(222,227,233,.65); }
        .bc-nav { min-height: 64px; display: grid; grid-template-columns: auto 1fr auto; align-items: center; gap: 24px; }
        .bc-brand { display: inline-flex; align-items: center; gap: 12px; min-width: 0; }
        .bc-brand-mark { width: 44px; height: 44px; flex: 0 0 auto; }
        .bc-brand-main { display: block; max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #071228; font-size: 20px; font-weight: 900; line-height: 1; letter-spacing: 0; text-transform: uppercase; }
        .bc-brand-sub { display: block; margin-top: 5px; color: rgba(7,18,40,.72); font-size: 9px; font-weight: 700; line-height: 1; letter-spacing: 0; text-transform: uppercase; }
        .bc-nav-links { display: flex; align-items: center; justify-content: center; gap: 28px; color: #071228; font-size: 14px; font-weight: 600; }
        .bc-nav-links a { transition: color .18s ease; }
        .bc-nav-links a:hover { color: var(--meta-blue); }
        .bc-nav-actions { display: flex; align-items: center; gap: 12px; }
        .bc-mobile-menu { display: none; border: 0; background: transparent; color: #071228; padding: 8px; cursor: pointer; }
        .bc-tour { min-height: 44px; display: inline-flex; align-items: center; justify-content: center; gap: 8px; color: var(--meta-blue); font-size: 14px; font-weight: 700; }
        .bc-btn { min-height: 48px; display: inline-flex; align-items: center; justify-content: center; gap: 10px; border-radius: 100px; padding: 0 24px; border: 1px solid transparent; font-size: 15px; font-weight: 800; cursor: pointer; transition: background-color .18s ease, border-color .18s ease, transform .18s ease; }
        .bc-btn:hover { transform: translateY(-1px); }
        .bc-btn-primary { background: var(--meta-blue); color: #fff; box-shadow: 0 14px 28px rgba(0,100,224,.18); }
        .bc-btn-primary:hover { background: var(--meta-blue-hover); }
        .bc-btn-secondary { background: #fff; color: var(--ink); border-color: var(--line); }
        .bc-btn-secondary:hover { border-color: #B9C2CF; background: #FAFBFC; }

        .bc-hero { padding: 66px 0 34px; }
        .bc-eyebrow { margin: 0 0 16px; color: var(--meta-blue); font-size: 13px; font-weight: 800; letter-spacing: 0; }
        .bc-hero h1 { margin: 0; max-width: 760px; color: var(--ink); font-size: 64px; line-height: 1.02; letter-spacing: 0; font-weight: 700; }
        .bc-hero-copy { margin: 20px 0 0; max-width: 620px; color: var(--slate); font-size: 18px; line-height: 1.65; }
        .bc-steps { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 28px; }
        .bc-step { display: inline-flex; align-items: center; min-height: 36px; border-radius: 100px; border: 1px solid var(--line); background: #fff; padding: 0 14px; color: var(--slate); font-size: 13px; font-weight: 700; }
        .bc-step:first-child { border-color: rgba(0,100,224,.28); background: #EAF2FF; color: var(--meta-blue); }

        .bc-checkout { background: var(--soft); border-top: 1px solid var(--line); padding: 38px 0 80px; }
        .bc-layout { display: grid; grid-template-columns: minmax(0, 1fr) 360px; gap: 28px; align-items: start; }
        .bc-form { display: grid; gap: 22px; }
        .bc-card { border: 1px solid var(--line); border-radius: 24px; background: #fff; box-shadow: 0 18px 46px rgba(28,43,51,.07); }
        .bc-section { padding: 28px; }
        .bc-section + .bc-section { margin-top: 22px; }
        .bc-section-head { margin-bottom: 22px; }
        .bc-section-title { margin: 0; color: var(--ink); font-size: 22px; line-height: 1.2; font-weight: 800; letter-spacing: 0; }
        .bc-section-copy { margin: 7px 0 0; color: var(--slate); font-size: 14px; line-height: 1.55; }
        .bc-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; }
        .bc-field { display: grid; gap: 8px; }
        .bc-field-full { grid-column: 1 / -1; }
        .bc-label { color: var(--ink); font-size: 14px; font-weight: 700; }
        .bc-input, .bc-select { width: 100%; min-height: 50px; border: 1px solid var(--field); border-radius: 8px; background: #fff; color: var(--ink); padding: 0 14px; font-size: 16px; transition: border-color .16s ease, box-shadow .16s ease; }
        .bc-input::placeholder { color: #9AA3AD; }
        .bc-input:focus, .bc-select:focus { outline: none; border-color: var(--meta-blue); box-shadow: 0 0 0 4px rgba(0,100,224,.16); }
        .bc-help { color: var(--slate); font-size: 13px; line-height: 1.45; }
        .bc-alert { border: 1px solid #F0B8B8; border-radius: 20px; background: #FFF5F5; color: #8B1E1E; padding: 16px 18px; display: grid; gap: 6px; font-size: 14px; }
        .bc-note { border: 1px solid rgba(0,100,224,.22); border-radius: 20px; background: #EAF2FF; color: var(--ink); padding: 16px 18px; font-size: 14px; line-height: 1.5; }

        .bc-plan-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
        .bc-plan-card { position: relative; text-align: left; border: 1px solid var(--line); border-radius: 22px; background: #fff; padding: 22px; cursor: pointer; transition: border-color .16s ease, background-color .16s ease, box-shadow .16s ease, transform .16s ease; }
        .bc-plan-card:hover { transform: translateY(-2px); box-shadow: 0 16px 32px rgba(28,43,51,.09); }
        .bc-plan-card[data-plan-selected="true"] { border-color: var(--meta-blue); background: #F5F9FF; box-shadow: 0 0 0 3px rgba(0,100,224,.10); }
        .bc-plan-card[disabled] { cursor: not-allowed; opacity: .72; transform: none; }
        .bc-plan-badge { display: none; position: absolute; right: 18px; top: 18px; border-radius: 100px; background: var(--meta-blue); color: #fff; padding: 6px 10px; font-size: 12px; font-weight: 800; }
        .bc-plan-card[data-plan-selected="true"] .bc-plan-badge { display: inline-flex; }
        .bc-plan-name { margin: 0; padding-right: 76px; color: var(--ink); font-size: 18px; font-weight: 800; letter-spacing: 0; }
        .bc-plan-price { margin: 18px 0 0; color: var(--ink); font-size: 32px; line-height: 1; font-weight: 800; letter-spacing: 0; }
        .bc-plan-cycle { margin: 7px 0 0; color: var(--slate); font-size: 14px; font-weight: 600; }
        .bc-plan-desc { margin: 16px 0 0; color: var(--slate); font-size: 14px; line-height: 1.5; }
        .bc-benefits { margin: 16px 0 0; padding: 0; list-style: none; display: grid; gap: 8px; color: var(--ink); font-size: 14px; }
        .bc-benefits li { display: flex; gap: 8px; }
        .bc-benefits li::before { content: ""; width: 6px; height: 6px; margin-top: 7px; border-radius: 999px; background: var(--meta-blue); flex: 0 0 auto; }

        .bc-consent { display: flex; gap: 12px; align-items: flex-start; border: 1px solid var(--line); border-radius: 18px; padding: 16px; background: #fff; }
        .bc-consent + .bc-consent { margin-top: 12px; }
        .bc-consent input { width: 18px; height: 18px; margin-top: 2px; accent-color: var(--meta-blue); }
        .bc-consent strong { display: block; color: var(--ink); font-size: 15px; }
        .bc-consent span { display: block; margin-top: 3px; color: var(--slate); font-size: 14px; line-height: 1.45; }
        .bc-payment-option { display: flex; gap: 12px; align-items: flex-start; border: 1px solid var(--line); border-radius: 18px; padding: 16px; background: #fff; }
        .bc-payment-option + .bc-payment-option { margin-top: 12px; }
        .bc-payment-option input { width: 18px; height: 18px; margin-top: 2px; accent-color: var(--meta-blue); }
        .bc-payment-option strong { display: block; color: var(--ink); font-size: 15px; }
        .bc-payment-option span { display: block; margin-top: 3px; color: var(--slate); font-size: 14px; line-height: 1.45; }

        .bc-summary { position: sticky; top: 96px; padding: 26px; }
        .bc-summary-eyebrow { margin: 0; color: var(--slate); font-size: 12px; font-weight: 800; letter-spacing: 0; text-transform: uppercase; }
        .bc-summary-title { margin: 12px 0 0; color: var(--ink); font-size: 24px; font-weight: 800; letter-spacing: 0; }
        .bc-summary-cycle { margin: 6px 0 0; color: var(--slate); font-size: 14px; line-height: 1.45; }
        .bc-summary-lines { margin: 24px 0 0; display: grid; gap: 0; }
        .bc-summary-lines div { display: flex; align-items: flex-start; justify-content: space-between; gap: 18px; padding: 14px 0; border-top: 1px solid var(--line); }
        .bc-summary-lines dt { color: var(--slate); font-size: 14px; font-weight: 700; }
        .bc-summary-lines dd { margin: 0; color: var(--ink); font-size: 15px; font-weight: 800; text-align: right; }
        .bc-summary-lines .bc-total { align-items: center; padding-top: 20px; }
        .bc-summary-lines .bc-total dt { color: var(--ink); font-size: 16px; }
        .bc-summary-lines .bc-total dd { color: var(--ink); font-size: 30px; letter-spacing: 0; }
        .bc-secure { margin: 18px 0 0; border-radius: 18px; background: var(--soft); padding: 16px; color: var(--slate); font-size: 13px; line-height: 1.5; }
        .bc-actions { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 24px 28px; border-top: 1px solid var(--line); background: #fff; border-radius: 0 0 24px 24px; }
        .bc-mobile-submit { display: none; position: sticky; bottom: 0; z-index: 40; padding: 12px 18px calc(12px + env(safe-area-inset-bottom)); border-top: 1px solid var(--line); background: rgba(255,255,255,.9); backdrop-filter: blur(18px); }

        @media (max-width: 1080px) {
            .bc-nav-links { display: none; }
            .bc-mobile-menu { display: inline-flex; }
            .bc-layout { grid-template-columns: 1fr; }
            .bc-summary { position: static; order: -1; }
            .bc-hero h1 { font-size: 52px; }
        }

        @media (max-width: 720px) {
            .bc-shell { padding: 0 18px; }
            .bc-nav { min-height: 56px; gap: 10px; }
            .bc-brand-mark { width: 38px; height: 38px; }
            .bc-brand-main { max-width: 128px; font-size: 16px; letter-spacing: 0; }
            .bc-brand-sub { font-size: 8px; letter-spacing: 0; }
            .bc-hero h1 { font-size: 40px; }
            .bc-tour { font-size: 13px; }
            .bc-nav-actions .bc-btn-primary { display: none; }
            .bc-hero { padding: 42px 0 28px; }
            .bc-hero-copy { font-size: 16px; }
            .bc-checkout { padding-bottom: 0; }
            .bc-grid, .bc-plan-grid { grid-template-columns: 1fr; }
            .bc-section { padding: 22px; }
            .bc-actions { display: none; }
            .bc-mobile-submit { display: block; }
            .bc-mobile-submit .bc-btn { width: 100%; }
        }
    </style>
</head>
<body data-boutique-checkout="application">
    <div data-boutique-checkout-nav>
        <x-tenant.website.nav
            :website="$website"
            :template="$template"
            current-page="memberships"
        />
    </div>

    <div class="bc-page">
        <main>
            <section class="bc-hero">
                <div class="bc-shell">
                    <p class="bc-eyebrow">Membership application</p>
                    <h1>Complete Your Membership Application</h1>
                    <p class="bc-hero-copy">Secure your place at {{ $website['gym']['name'] }} with a guided, coaching-led membership experience.</p>
                    <div class="bc-steps" aria-label="Checkout progress">
                        @foreach (['Membership', 'Details', 'Waiver', 'Payment', 'Confirmation'] as $step)
                            <span class="bc-step">{{ $step }}</span>
                        @endforeach
                    </div>
                </div>
            </section>

            <section class="bc-checkout">
                <div class="bc-shell">
                    @if ($errors->any())
                        <div class="bc-alert" role="alert">
                            @foreach ($errors->all() as $error)
                                <span>{{ $error }}</span>
                            @endforeach
                        </div>
                    @endif

                    {{-- The plan in the link is not one the checkout sells. After a refused
                         submit the same sentence is already in the errors above. --}}
                    @if (!empty($planNotice) && !$errors->has('plan_id'))
                        <div class="bc-alert" role="alert">
                            <span>{{ $planNotice }}</span>
                        </div>
                    @endif

                    @if ($isExistingMemberDetected)
                        <div class="bc-note" style="margin-top: 18px;">
                            Existing member account found. Please use your member login to continue with this application.
                            <a href="{{ $existingMemberCheckoutHref }}" style="font-weight: 800; color: #0064E0;">Continue from member billing</a>
                        </div>
                    @endif

                    @if (!$hasSupportedCheckoutMethod)
                        <section class="bc-card bc-section" style="margin-top: 24px;">
                            <h2 class="bc-section-title">Online checkout is not active yet</h2>
                            <p class="bc-section-copy">Contact {{ $website['gym']['name'] }} to complete this membership application while online payment setup is being finished.</p>
                            <a href="/memberships" class="bc-btn bc-btn-secondary" style="margin-top: 20px;">Back to memberships</a>
                        </section>
                    @else
                        <div class="bc-layout" style="margin-top: 24px;">
                            <form id="website-checkout-form" class="bc-form" method="POST" action="{{ route('tenant.website.memberships.checkout.start', absolute: false) }}" data-gym-id="{{ $gym->id }}" data-plan-id="{{ $selectedPlan?->id }}" data-email-check-url="{{ route('tenant.website.memberships.checkout.email-check', absolute: false) }}" data-member-login-url="{{ $existingMemberCheckoutHref }}">
                                @csrf
                                <input type="hidden" name="plan_id" id="plan_id" value="{{ $selectedPlan?->id }}">
                                <input type="hidden" name="handoff_token" value="{{ old('handoff_token', $handoffToken ?? '') }}">
                                <input type="hidden" name="payment_method" id="payment_method" value="{{ $selectedPaymentMethod }}">
                                <input type="hidden" name="name" id="full_name" value="{{ $prefillName }}">

                                <section class="bc-card bc-section">
                                    <div class="bc-section-head">
                                        <h2 class="bc-section-title">Membership Application</h2>
                                        <p class="bc-section-copy">Choose the membership that best matches the support and access you want from the club.</p>
                                    </div>
                                    <div class="bc-plan-grid">
                                        @foreach ($availablePlans as $planOption)
                                            @php
                                                $planPeriod = \App\Models\MembershipPlan::normalizeBillingPeriod((string) $planOption->billing_period);
                                                $planIsRecurring = (bool) $planOption->auto_renew && in_array($planPeriod, ['weekly', 'monthly', 'bi_annual', 'yearly'], true);
                                                $planSummaryLine = $planIsRecurring && $planOption->billing_description !== ''
                                                    ? $planOption->formatted_price . ' / ' . $planOption->billing_description
                                                    : $planOption->formatted_price . ' one-time';
                                                $planFeatureHighlights = collect((array) $planOption->feature_highlights)
                                                    ->map(fn (mixed $feature): string => trim((string) $feature))
                                                    ->filter()
                                                    ->values()
                                                    ->all();
                                                if ($planFeatureHighlights === []) {
                                                    $planFeatureHighlights = ['Coaching-led onboarding', 'Premium training environment', 'Member support and reviews'];
                                                }
                                                $joiningFee = (float) ($planOption->joining_fee ?? 0);
                                            @endphp
                                            <button
                                                type="button"
                                                class="bc-plan-card"
                                                data-plan-choice="{{ $planOption->id }}"
                                                data-plan-name="{{ $planOption->name }}"
                                                data-plan-price="{{ $planOption->formatted_price }}"
                                                data-plan-summary-line="{{ $planSummaryLine }}"
                                                data-plan-billing="{{ $planOption->billing_description }}"
                                                data-plan-recurring="{{ $planIsRecurring ? '1' : '0' }}"
                                                data-plan-joining-fee="{{ $formatAmount($joiningFee, (string) ($planOption->currency ?: 'GBP')) }}"
                                                data-plan-has-joining-fee="{{ $joiningFee > 0 ? '1' : '0' }}"
                                                data-plan-total-due="{{ $formatAmount((float) $planOption->price + $joiningFee, (string) ($planOption->currency ?: 'GBP')) }}"
                                                data-plan-selected="{{ (int) $planOption->id === (int) ($selectedPlan?->id ?? 0) ? 'true' : 'false' }}"
                                                {{ !empty($isKioskHandoff) ? 'disabled' : '' }}
                                            >
                                                <span class="bc-plan-badge">Selected</span>
                                                <p class="bc-plan-name">{{ $planOption->name }}</p>
                                                <p class="bc-plan-price">{{ $planOption->formatted_price }}</p>
                                                <p class="bc-plan-cycle">{{ $planOption->billing_description }}</p>
                                                {{-- A plan sold to one gender says so here too: the buyer picked it
                                                     on the memberships page and this is where they pay. --}}
                                                @if($planOption->isGendered())
                                                    <p class="bc-plan-cycle" data-plan-audience>{{ __('website.ui.plan_audience_field') }}: {{ __('website.ui.plan_audience_'.$planOption->audience) }}</p>
                                                @endif
                                                @if(filled($planOption->description))
                                                    <p class="bc-plan-desc">{{ $planOption->description }}</p>
                                                @endif
                                                <ul class="bc-benefits">
                                                    @foreach(array_slice($planFeatureHighlights, 0, 3) as $feature)
                                                        <li>{{ $feature }}</li>
                                                    @endforeach
                                                </ul>
                                            </button>
                                        @endforeach
                                    </div>
                                    @if (!empty($isKioskHandoff))
                                        <p class="bc-help" style="margin-top: 14px;">This checkout came from kiosk handoff, so the selected membership is locked for security.</p>
                                    @endif
                                </section>

                                <section class="bc-card bc-section">
                                    <div class="bc-section-head">
                                        <h2 class="bc-section-title">Personal Information</h2>
                                        <p class="bc-section-copy">Tell us who the membership is for. We use this to prepare your member profile.</p>
                                    </div>
                                    <div class="bc-grid">
                                        <label class="bc-field"><span class="bc-label">First name *</span><input id="first_name" class="bc-input" type="text" name="first_name" value="{{ $prefillFirstName }}" autocomplete="given-name" required></label>
                                        <label class="bc-field"><span class="bc-label">Last name *</span><input id="last_name" class="bc-input" type="text" name="last_name" value="{{ $prefillLastName }}" autocomplete="family-name" required></label>
                                        <label class="bc-field"><span class="bc-label">Email address *</span><input id="email" class="bc-input" type="email" name="email" value="{{ $prefillEmail }}" autocomplete="email" required></label>
                                        <label class="bc-field"><span class="bc-label">Phone *</span><input id="phone" class="bc-input" type="tel" name="phone" value="{{ $prefillPhone }}" autocomplete="tel" required></label>
                                        <label class="bc-field bc-field-full"><span class="bc-label">Date of birth *</span><input id="date_of_birth" class="bc-input" type="date" name="date_of_birth" value="{{ $prefillDob }}" max="{{ $maxDob }}" required></label>
                                    </div>
                                </section>

                                <section class="bc-card bc-section">
                                    <div class="bc-section-head">
                                        <h2 class="bc-section-title">Address</h2>
                                        <p class="bc-section-copy">Your address helps us keep your billing and membership records accurate.</p>
                                    </div>
                                    <div class="bc-grid">
                                        <label class="bc-field bc-field-full"><span class="bc-label">Address line 1</span><input id="address_line_1" class="bc-input" type="text" name="address_line_1" value="{{ $prefillAddress1 }}" autocomplete="address-line1"></label>
                                        <label class="bc-field bc-field-full"><span class="bc-label">Address line 2</span><input id="address_line_2" class="bc-input" type="text" name="address_line_2" value="{{ $prefillAddress2 }}" autocomplete="address-line2"></label>
                                        <label class="bc-field"><span class="bc-label">City</span><input id="city" class="bc-input" type="text" name="city" value="{{ $prefillCity }}" autocomplete="address-level2"></label>
                                        <label class="bc-field"><span class="bc-label">Postcode</span><input id="postcode" class="bc-input" type="text" name="postcode" value="{{ $prefillPostcode }}" autocomplete="postal-code"></label>
                                        <label class="bc-field bc-field-full"><span class="bc-label">Country</span><input id="country" class="bc-input" type="text" name="country" value="{{ $prefillCountry }}" autocomplete="country-name"></label>
                                    </div>
                                </section>

                                <section class="bc-card bc-section">
                                    <div class="bc-section-head">
                                        <h2 class="bc-section-title">Emergency Contact</h2>
                                        <p class="bc-section-copy">Someone we can contact if you need support during a visit.</p>
                                    </div>
                                    <div class="bc-grid">
                                        <label class="bc-field"><span class="bc-label">Contact name *</span><input id="emergency_contact_name" class="bc-input" type="text" name="emergency_contact_name" value="{{ $prefillEmergencyName }}" required></label>
                                        <label class="bc-field"><span class="bc-label">Contact phone *</span><input id="emergency_contact_phone" class="bc-input" type="tel" name="emergency_contact_phone" value="{{ $prefillEmergencyPhone }}" required></label>
                                    </div>
                                </section>

                                <section class="bc-card bc-section">
                                    <div class="bc-section-head">
                                        <h2 class="bc-section-title">Waiver & Updates</h2>
                                        <p class="bc-section-copy">Confirm the essentials before we prepare your payment step.</p>
                                    </div>
                                    <label class="bc-consent" for="waiver_accepted">
                                        <input id="waiver_accepted" type="checkbox" name="waiver_accepted" value="1" {{ $waiverAcceptedChecked ? 'checked' : '' }} required>
                                        <span><strong>I accept the liability waiver *</strong><span>I have read and agree to the gym's waiver and registration terms.</span></span>
                                    </label>
                                    <label class="bc-consent" for="transactional_consent">
                                        <input id="transactional_consent" type="checkbox" name="transactional_consent" value="1" {{ $transactionalConsentChecked ? 'checked' : '' }} required>
                                        <span><strong>Send essential membership emails *</strong><span>Required for OTPs, payment receipts, booking confirmations, membership notices, and account support.</span></span>
                                    </label>
                                    <label class="bc-consent" for="marketing_consent">
                                        <input id="marketing_consent" type="checkbox" name="marketing_consent" value="1" {{ $marketingConsentChecked ? 'checked' : '' }}>
                                        <span><strong>Send gym updates</strong><span>Optional member updates, announcements, and coaching notes.</span></span>
                                    </label>
                                </section>

                                <section class="bc-card bc-section">
                                    <div class="bc-section-head">
                                        <h2 class="bc-section-title">Payment</h2>
                                        <p class="bc-section-copy">Choose how you would like to complete the secure payment step.</p>
                                    </div>
                                    @foreach ($publicPaymentMethods as $index => $method)
                                        @php
                                            $methodId = 'payment_method_choice_' . $index;
                                            $methodValue = (string) ($method['payment_method'] ?? '');
                                            $methodLabel = (string) ($method['label'] ?? 'Payment method');
                                            $methodDescription = (string) ($method['description'] ?? '');
                                            $methodSupported = (bool) ($method['checkout_supported'] ?? false);
                                            $methodPathHint = trim((string) ($method['path_hint'] ?? ''));
                                            $methodOneOffOnly = $methodValue === 'paypal';
                                            $methodVisibleForSelectedPlan = !$methodOneOffOnly || !$selectedPlanIsRecurring;
                                            $methodDisabled = !$methodSupported || !$methodVisibleForSelectedPlan;
                                            $methodChecked = $selectedPaymentMethod !== ''
                                                ? $selectedPaymentMethod === $methodValue && !$methodDisabled
                                                : !$methodDisabled && $index === 0;
                                        @endphp
                                        <label
                                            class="bc-payment-option"
                                            for="{{ $methodId }}"
                                            data-payment-option="1"
                                            style="{{ !$methodVisibleForSelectedPlan ? 'display:none;' : '' }}{{ !$methodSupported ? 'opacity:.72;' : '' }}"
                                        >
                                            <input
                                                id="{{ $methodId }}"
                                                type="radio"
                                                name="payment_method_choice"
                                                value="{{ $methodValue }}"
                                                data-method-supported="{{ $methodSupported ? '1' : '0' }}"
                                                data-payment-one-off-only="{{ $methodOneOffOnly ? '1' : '0' }}"
                                                data-payment-takes-joining-fee="{{ in_array($methodValue, $joiningFeeMethods, true) ? '1' : '0' }}"
                                                {{ $methodDisabled ? 'disabled' : '' }}
                                                {{ $methodChecked ? 'checked' : '' }}
                                                required
                                            >
                                            <span>
                                                <strong>{{ $methodLabel }}{{ $methodSupported && $methodValue === 'stripe' ? ' (Secure card)' : '' }}</strong>
                                                @if($methodDescription !== '')
                                                    <span>{{ $methodDescription }}</span>
                                                @endif
                                                @if(!$methodSupported)
                                                    <span>This integration is connected, but this checkout path is not currently available.</span>
                                                    @if($methodPathHint !== '')
                                                        <span>Path: {{ $methodPathHint }}</span>
                                                    @endif
                                                @endif
                                            </span>
                                        </label>
                                    @endforeach
                                    <p class="bc-help" style="margin-top: 14px;">Secure Stripe payment note: card payments are handled by Stripe where available; bank payment options use the gym's connected payment provider.</p>
                                </section>

                                <div class="bc-card bc-actions">
                                    <a href="{{ data_get($website, 'pages.memberships.href', '/memberships') }}" class="bc-btn bc-btn-secondary">Previous</a>
                                    <button type="submit" class="bc-btn bc-btn-primary">Continue Application</button>
                                </div>
                            </form>

                            <aside class="bc-card bc-summary" data-boutique-checkout-summary aria-label="Order summary">
                                <p class="bc-summary-eyebrow">Order summary</p>
                                <h2 class="bc-summary-title" id="summary-plan-name">{{ $selectedPlanName }}</h2>
                                <p class="bc-summary-cycle" id="summary-plan-cycle">{{ $selectedPlanRecurring }}</p>
                                <dl class="bc-summary-lines">
                                    <div>
                                        <dt>Selected membership</dt>
                                        <dd id="summary-plan-name-line">{{ $selectedPlanName }}</dd>
                                    </div>
                                    <div>
                                        <dt id="summary-cost-label">{{ $selectedPlanRecurringLabel }}</dt>
                                        <dd id="summary-cost-value">{{ $selectedPlanRecurring }}</dd>
                                    </div>
                                    <div id="summary-joining-fee-row" style="{{ $selectedJoiningFeeCharged ? '' : 'display:none' }}">
                                        <dt>{{ __('website.ui.joining_fee') }}</dt>
                                        <dd id="summary-joining-fee">{{ $selectedJoiningFee }}</dd>
                                    </div>
                                    <div class="bc-total">
                                        <dt>Total due today</dt>
                                        <dd id="summary-total-due">{{ $selectedTotalDue }}</dd>
                                    </div>
                                </dl>
                                <p class="bc-secure">Secure Stripe payment note: you will confirm payment on the secure provider step. Your application details stay protected throughout checkout.</p>
                            </aside>
                        </div>

                        <div class="bc-mobile-submit">
                            <button type="submit" form="website-checkout-form" class="bc-btn bc-btn-primary">Continue Application</button>
                        </div>
                    @endif
                </div>
            </section>
        </main>
    </div>

    <script @cspNonce>
        (() => {
            const form = document.getElementById('website-checkout-form');
            if (!form) return;

            const planInput = document.getElementById('plan_id');
            const planCards = Array.from(form.querySelectorAll('[data-plan-choice]'));
            const paymentMethodInput = document.getElementById('payment_method');
            const paymentInputs = Array.from(form.querySelectorAll('input[name="payment_method_choice"]'));
            const paymentOptions = paymentInputs.map((input) => ({
                input,
                container: input.closest('[data-payment-option="1"]'),
            }));
            const firstName = document.getElementById('first_name');
            const lastName = document.getElementById('last_name');
            const fullName = document.getElementById('full_name');
            const summaryPlanName = document.getElementById('summary-plan-name');
            const summaryPlanNameLine = document.getElementById('summary-plan-name-line');
            const summaryPlanCycle = document.getElementById('summary-plan-cycle');
            const summaryCostLabel = document.getElementById('summary-cost-label');
            const summaryCostValue = document.getElementById('summary-cost-value');
            const summaryJoiningFee = document.getElementById('summary-joining-fee');
            const summaryJoiningFeeRow = document.getElementById('summary-joining-fee-row');
            const summaryTotalDue = document.getElementById('summary-total-due');
            let currentPlanCard = null;

            const syncName = () => {
                if (!fullName) return;
                fullName.value = `${String(firstName?.value || '').trim()} ${String(lastName?.value || '').trim()}`.trim();
            };

            // Only a card or PayPal checkout takes the joining fee, with the
            // first payment. For a bank debit or paying at the counter it is
            // not part of today's total, so it is not shown.
            const syncTotals = () => {
                const card = currentPlanCard;
                if (!card) return;
                const selected = paymentInputs.find((input) => input.checked && !input.disabled);
                const methodTakesFee = selected ? String(selected.dataset.paymentTakesJoiningFee || '0') === '1' : false;
                const price = String(card.dataset.planPrice || '');
                const feeCharged = methodTakesFee && String(card.dataset.planHasJoiningFee || '0') === '1';
                if (summaryJoiningFee) summaryJoiningFee.textContent = String(card.dataset.planJoiningFee || '');
                if (summaryJoiningFeeRow) summaryJoiningFeeRow.style.display = feeCharged ? '' : 'none';
                if (summaryTotalDue) summaryTotalDue.textContent = feeCharged ? String(card.dataset.planTotalDue || price) : price;
            };

            const syncPaymentMethod = () => {
                if (!paymentMethodInput) return;
                const selected = paymentInputs.find((input) => input.checked && !input.disabled);
                paymentMethodInput.value = selected ? String(selected.value || '').trim() : '';
                syncTotals();
            };

            const syncPaymentOptions = (isRecurring) => {
                let firstEnabled = null;
                paymentOptions.forEach(({ input, container }) => {
                    const supported = String(input.dataset.methodSupported || '0') === '1';
                    const oneOffOnly = String(input.dataset.paymentOneOffOnly || '0') === '1';
                    const visible = !(oneOffOnly && isRecurring);
                    const enabled = supported && visible;

                    input.disabled = !enabled;
                    if (!enabled) input.checked = false;
                    if (enabled && !firstEnabled) firstEnabled = input;
                    if (container) {
                        container.style.display = visible ? '' : 'none';
                        container.style.opacity = supported ? '' : '.72';
                    }
                });

                if (!paymentInputs.some((input) => input.checked && !input.disabled) && firstEnabled) {
                    firstEnabled.checked = true;
                }
                syncPaymentMethod();
            };

            const applyPlan = (card) => {
                if (!card || card.disabled) return;

                const isRecurring = String(card.dataset.planRecurring || '0') === '1';
                const planName = String(card.dataset.planName || '');
                const summaryLine = String(card.dataset.planSummaryLine || '');
                const price = String(card.dataset.planPrice || '');

                currentPlanCard = card;
                if (planInput) planInput.value = String(card.dataset.planChoice || '');
                planCards.forEach((entry) => {
                    entry.dataset.planSelected = entry === card ? 'true' : 'false';
                });

                if (summaryPlanName) summaryPlanName.textContent = planName;
                if (summaryPlanNameLine) summaryPlanNameLine.textContent = planName;
                if (summaryPlanCycle) summaryPlanCycle.textContent = summaryLine;
                if (summaryCostLabel) summaryCostLabel.textContent = isRecurring ? 'Billing cycle' : 'Payment type';
                if (summaryCostValue) summaryCostValue.textContent = summaryLine;
                syncPaymentOptions(isRecurring);
            };

            planCards.forEach((card) => {
                card.addEventListener('click', () => applyPlan(card));
            });
            firstName?.addEventListener('input', syncName);
            lastName?.addEventListener('input', syncName);
            paymentInputs.forEach((input) => {
                input.addEventListener('change', syncPaymentMethod);
            });

            // A double tap must send the form once. A second copy found the
            // member the first had just made and showed "existing member"
            // over the confirmation.
            const submitButtons = Array.from(document.querySelectorAll('button[type="submit"]'))
                .filter((button) => button.form === form);
            let submitting = false;
            form.addEventListener('submit', (event) => {
                if (submitting) {
                    event.preventDefault();
                    return;
                }
                submitting = true;
                syncName();
                syncPaymentMethod();
                submitButtons.forEach((button) => { button.disabled = true; });
            });
            // Coming back with the browser's back button can show this page
            // as it was left, so the form has to work again.
            window.addEventListener('pageshow', (event) => {
                if (!event.persisted) return;
                submitting = false;
                submitButtons.forEach((button) => { button.disabled = false; });
            });

            applyPlan(planCards.find((card) => card.dataset.planSelected === 'true') || planCards[0]);
            syncName();
        })();
    </script>
    <x-tenant.website.footer :website="$website" />
</body>
</html>
