@extends('tenant.templates.layout')

@php
    $isExistingMemberDetected = (bool) session('existing_member_detected', false);
    $existingMemberCheckoutHref = (string) session('existing_member_checkout_url', $existingMemberCheckoutUrl ?? '/member/billing/setup');
@endphp

@section('head')
<style>
.checkout-shell{max-width:1240px;margin:0 auto;display:grid;gap:1rem}
.checkout-card{border:1px solid var(--tenant-line);border-radius:1.15rem;background:linear-gradient(156deg,color-mix(in srgb,var(--tenant-surface-2) 94%,white 4%),color-mix(in srgb,var(--tenant-surface-3) 90%,black 10%));box-shadow:0 18px 40px rgba(2,6,23,.28)}
.checkout-hero{padding:1.1rem 1.2rem}
.checkout-hero h1{margin:0;color:var(--template-ink);font-family:var(--tenant-font-display,"Plus Jakarta Sans",sans-serif);font-size:clamp(1.45rem,3.4vw,2.15rem);line-height:1.06}
.checkout-hero p{margin:.45rem 0 0;color:var(--tenant-muted);line-height:1.55}
.checkout-existing-note{display:inline-flex;margin-top:.7rem;border-radius:999px;padding:.32rem .72rem;background:color-mix(in srgb,#f59e0b 15%,transparent);border:1px solid color-mix(in srgb,#f59e0b 58%,white 14%);color:#fcd34d;font-size:.8rem;font-weight:700}
.checkout-link{display:inline-flex;margin-top:.45rem;padding:.55rem .95rem;border-radius:999px;border:1px solid var(--tenant-line);color:var(--template-ink);text-decoration:none;font-size:.84rem;font-weight:700}
.checkout-handoff{margin-top:.72rem;border:1px solid color-mix(in srgb,var(--brand-primary) 35%,white 14%);background:color-mix(in srgb,var(--brand-primary) 10%,transparent);border-radius:.9rem;padding:.7rem .8rem;color:var(--tenant-muted-strong);font-size:.88rem}
.checkout-errors{border:1px solid rgba(248,113,113,.42);background:rgba(127,29,29,.2);border-radius:.85rem;color:#fecaca;padding:.72rem .82rem;display:grid;gap:.36rem}

.checkout-layout{display:grid;grid-template-columns:minmax(0,2fr) minmax(18rem,1fr);gap:1rem;align-items:start}
.checkout-main{padding:1rem 1rem .8rem;display:grid;grid-template-rows:auto minmax(0,1fr);gap:.95rem;min-height:clamp(35rem,74vh,52rem)}
.checkout-main-head{display:grid;gap:.52rem}
.wizard-progress{display:grid;gap:.6rem}
.wizard-track{height:.24rem;border-radius:999px;background:rgba(148,163,184,.2);overflow:hidden}
.wizard-fill{height:100%;width:16.666%;background:linear-gradient(90deg,#00d4ff,#2af5bf);box-shadow:0 0 14px rgba(0,212,255,.45);transition:width .16s ease}
.wizard-step-context{margin:0;color:var(--template-ink);font-family:var(--tenant-font-display,"Plus Jakarta Sans",sans-serif);font-size:clamp(1rem,2.2vw,1.26rem);font-weight:800;letter-spacing:.01em}

.wizard-form{display:grid;grid-template-rows:minmax(0,1fr) auto auto;gap:.75rem;min-height:0}
.wizard-stage{min-height:0;overflow:auto;padding-right:.2rem;display:grid}
.wizard-step{display:none;align-content:start;gap:.78rem}
.wizard-step.active{display:grid}
.wizard-step h2{margin:0;color:var(--template-ink);font-family:var(--tenant-font-display,"Plus Jakarta Sans",sans-serif);font-size:clamp(1.08rem,2.3vw,1.45rem)}
.wizard-note{margin:0;color:var(--tenant-muted);font-size:.9rem;line-height:1.5}
.wizard-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.7rem}
.wizard-field{display:grid;gap:.32rem}
.wizard-field label{font-size:.72rem;letter-spacing:.11em;text-transform:uppercase;color:var(--tenant-muted);font-weight:800}
.wizard-input,.wizard-select{min-height:2.9rem;border-radius:.82rem;border:1px solid rgba(148,163,184,.32);background:color-mix(in srgb,var(--tenant-surface-1) 82%,black 18%);color:var(--template-ink);padding:.75rem .84rem;transition:border-color .16s ease,box-shadow .16s ease,background-color .16s ease}
.wizard-input::placeholder{color:color-mix(in srgb,var(--tenant-muted) 85%,transparent)}
.wizard-input:focus,.wizard-select:focus{outline:none;border-color:#00d4ff;box-shadow:0 0 0 3px rgba(0,212,255,.18);background:color-mix(in srgb,var(--tenant-surface-1) 88%,black 12%)}
.wizard-dob{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:.46rem}
.wizard-consent{display:flex;gap:.56rem;padding:.72rem .78rem;border:1px solid rgba(148,163,184,.3);border-radius:.82rem;background:color-mix(in srgb,var(--tenant-surface-1) 87%,black 13%)}
.wizard-consent strong{display:block;color:var(--template-ink)}
.wizard-consent span{color:var(--tenant-muted);font-size:.86rem;line-height:1.44}
.wizard-consent input{width:1rem;height:1rem;margin-top:.1rem;accent-color:#00d4ff}
.wizard-payment{padding:.82rem;border:1px solid rgba(148,163,184,.33);border-radius:.85rem;background:color-mix(in srgb,var(--tenant-surface-1) 86%,black 14%)}
.wizard-payment p{margin:.3rem 0 0;color:var(--tenant-muted)}
.wizard-payment p:last-child{margin-top:.45rem}
.wizard-plan-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.7rem}
.wizard-plan-card{border:1px solid rgba(148,163,184,.34);border-radius:.9rem;background:color-mix(in srgb,var(--tenant-surface-1) 86%,black 14%);padding:.84rem .86rem;text-align:left;cursor:pointer;transition:border-color .16s ease,transform .16s ease,box-shadow .16s ease}
.wizard-plan-card:hover{transform:translateY(-1px);border-color:rgba(0,212,255,.5);box-shadow:0 10px 20px rgba(2,6,23,.22)}
.wizard-plan-card[data-plan-selected="true"]{border-color:#2af5bf;background:color-mix(in srgb,#2af5bf 12%,var(--tenant-surface-1));box-shadow:0 0 0 2px rgba(42,245,191,.18)}
.wizard-plan-card:disabled{cursor:not-allowed;opacity:.72;transform:none;box-shadow:none}
.wizard-plan-head{display:flex;justify-content:space-between;gap:.56rem}
.wizard-plan-name{margin:0;color:var(--template-ink);font-size:1rem;font-weight:800}
.wizard-plan-price{margin:0;color:#2af5bf;font-size:1.02rem;font-weight:900;line-height:1.12;white-space:nowrap}
.wizard-plan-cycle{margin:.2rem 0 0;color:var(--tenant-muted);font-size:.82rem}
.wizard-plan-desc{margin:.52rem 0 0;color:var(--tenant-muted);font-size:.84rem;line-height:1.42}
.wizard-plan-selected-note{margin:0;color:var(--tenant-muted);font-size:.82rem}
.wizard-error{display:none;border:1px solid rgba(248,113,113,.42);background:rgba(127,29,29,.2);border-radius:.75rem;color:#fecaca;padding:.6rem .74rem;font-size:.85rem}
.wizard-error.show{display:block}

.wizard-actions{display:flex;align-items:flex-end;justify-content:space-between;gap:.7rem;padding-top:.8rem;border-top:1px solid rgba(148,163,184,.22)}
.wizard-actions-right{display:flex;align-items:center;justify-content:flex-end;gap:.5rem;flex-wrap:wrap}
.wizard-btn{min-height:2.8rem;border-radius:999px;padding:.72rem 1.08rem;font-weight:800;border:1px solid transparent;cursor:pointer;transition:filter .16s ease,transform .16s ease}
.wizard-btn:hover:not([disabled]){filter:brightness(1.06);transform:translateY(-1px)}
.wizard-btn.secondary{background:transparent;border-color:var(--tenant-line);color:var(--template-ink)}
.wizard-btn.primary{background:linear-gradient(136deg,#f97316,#fb923c);color:#fff;box-shadow:0 12px 24px rgba(251,146,60,.25)}
.wizard-btn-submit-emphasis{min-height:3.08rem;padding:.9rem 1.5rem;font-size:1.02rem;letter-spacing:.015em;border-color:color-mix(in srgb,#f97316 75%,white 10%);box-shadow:0 16px 30px rgba(2,6,23,.4),0 0 0 1px color-mix(in srgb,#f97316 26%,transparent)}
.wizard-btn-submit-emphasis:not([disabled]){background:linear-gradient(140deg,#f97316,#fb923c)}
.wizard-btn[disabled]{opacity:.55;cursor:not-allowed;transform:none;filter:none}

.wizard-mobile-total-bar{display:none;align-items:center;justify-content:space-between;gap:.65rem;min-width:13.5rem;padding:.56rem .72rem;border-radius:.78rem;border:1px solid color-mix(in srgb,#2af5bf 45%,white 8%);background:color-mix(in srgb,var(--tenant-surface-1) 82%,black 18%)}
.wizard-mobile-total-label{margin:0;font-size:.66rem;letter-spacing:.1em;text-transform:uppercase;color:var(--tenant-muted);font-weight:800}
.wizard-mobile-total-value{margin:0;color:#2af5bf;font-size:1.05rem;font-weight:900;line-height:1}

.checkout-summary{padding:1rem;position:sticky;top:7.5rem;display:grid;gap:.9rem}
.summary-eyebrow{margin:0;color:var(--tenant-muted);font-size:.7rem;letter-spacing:.14em;text-transform:uppercase;font-weight:800}
.summary-plan{padding:.82rem .86rem;border:1px solid rgba(148,163,184,.34);border-radius:.85rem;background:color-mix(in srgb,var(--tenant-surface-1) 86%,black 14%)}
.summary-plan-name{margin:0;color:var(--template-ink);font-family:var(--tenant-font-display,"Plus Jakarta Sans",sans-serif);font-size:1.12rem;font-weight:800}
.summary-plan-cycle{margin:.24rem 0 0;color:var(--tenant-muted);font-size:.9rem}
.summary-lines{margin:0;display:grid;gap:.56rem}
.summary-lines>div{display:flex;justify-content:space-between;gap:.6rem;padding:.58rem .1rem;border-bottom:1px solid rgba(148,163,184,.18)}
.summary-lines dt{color:var(--tenant-muted);font-size:.79rem;text-transform:uppercase;letter-spacing:.09em;font-weight:700}
.summary-lines dd{margin:0;color:var(--template-ink);font-size:.95rem;font-weight:700;text-align:right}
.summary-lines .is-total{border-bottom:0;padding-top:.7rem;margin-top:.2rem}
.summary-lines .is-total dt{color:#d1fae5}
.summary-lines .is-total dd{color:#2af5bf;font-size:1.35rem;font-weight:900;line-height:1}
.summary-footnote{margin:.1rem 0 0;color:var(--tenant-muted);font-size:.78rem;line-height:1.4}

@media (max-width:1080px){
    .checkout-layout{grid-template-columns:minmax(0,1.6fr) minmax(17.5rem,1fr)}
}

@media (max-width:920px){
    .checkout-layout{grid-template-columns:1fr}
    .checkout-main{min-height:0}
    .wizard-stage{overflow:visible;padding-right:0}
    .checkout-summary{display:none}
    .wizard-mobile-total-bar{display:flex}
    .wizard-actions{position:sticky;bottom:0;z-index:10;padding:.75rem 0 calc(env(safe-area-inset-bottom,0px) + .72rem);margin:0 -.1rem -.1rem;background:linear-gradient(180deg,rgba(2,6,23,0),color-mix(in srgb,var(--tenant-surface-2) 95%,black 5%) 24%)}
}

@media (max-width:680px){
    .wizard-grid,.wizard-dob,.wizard-plan-grid{grid-template-columns:1fr}
    .wizard-actions{flex-direction:column;align-items:stretch}
    .wizard-actions-right{width:100%;flex-direction:column;align-items:stretch}
    .wizard-mobile-total-bar{width:100%;min-width:0}
    .wizard-btn{width:100%}
}
</style>
@endsection

@section('content')
@php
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
    $dobYear = '';
    $dobMonth = '';
    $dobDay = '';
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $prefillDob, $m)) {
        $dobYear = $m[1];
        $dobMonth = $m[2];
        $dobDay = $m[3];
    }
    $minAgeYears = (int) config('kiosk.min_member_age_years', 16);
    $maxYear = (int) now()->subYears($minAgeYears)->format('Y');
    $minYear = $maxYear - 100;
    $steps = [['id' => 'plan', 'label' => 'Plan'], ['id' => 'personal', 'label' => 'Personal'], ['id' => 'address', 'label' => 'Address'], ['id' => 'emergency', 'label' => 'Emergency'], ['id' => 'waiver', 'label' => 'Waiver'], ['id' => 'payment', 'label' => 'Payment']];
    $availablePlans = collect($availablePlans ?? [])
        ->filter(fn (mixed $plan): bool => $plan instanceof \App\Models\MembershipPlan)
        ->values();
    if (!$selectedPlan instanceof \App\Models\MembershipPlan && $availablePlans->isNotEmpty()) {
        $selectedPlan = $availablePlans->first();
    }
    $transactionalConsentChecked = old('transactional_consent', data_get($prefill, 'transactional_consent'));
    $marketingConsentChecked = old('marketing_consent', data_get($prefill, 'marketing_consent'));
    $waiverAcceptedChecked = old('waiver_accepted', data_get($prefill, 'waiver_accepted'));
    $publicPaymentMethods = collect((array) ($publicPaymentMethods ?? []))
        ->filter(fn (mixed $method): bool => is_array($method) && filled($method['label'] ?? null))
        ->values()
        ->all();
    $selectedPaymentMethod = (string) old('payment_method', data_get(
        collect($publicPaymentMethods)->first(fn (array $method): bool => (bool) ($method['checkout_supported'] ?? false)),
        'payment_method',
        ''
    ));
    $selectedPlanName = $selectedPlan?->name ?? 'Selected plan';
    $selectedPlanPrice = $selectedPlan?->formatted_price ?? '£0.00';
    $selectedPlanPeriod = $selectedPlan instanceof \App\Models\MembershipPlan
        ? \App\Models\MembershipPlan::normalizeBillingPeriod((string) $selectedPlan->billing_period)
        : null;
    $selectedPlanIsRecurring = $selectedPlan instanceof \App\Models\MembershipPlan
        && (bool) $selectedPlan->auto_renew
        && in_array($selectedPlanPeriod, ['weekly', 'monthly', 'bi_annual', 'yearly'], true);
    // Written the way the plan writes its own price.
    $formatAmount = static function (float $amount, string $currency = 'GBP'): string {
        $currency = strtoupper(trim($currency));
        $prefix = $currency === 'GBP' ? html_entity_decode('&pound;') : $currency . ' ';

        return $prefix . number_format($amount, 2);
    };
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
    $selectedJoiningFeeAmount = max(0.0, (float) ($selectedPlan?->joining_fee ?? 0));
    $selectedPlanCurrency = (string) ($selectedPlan?->currency ?: 'GBP');
    $selectedJoiningFee = $formatAmount($selectedJoiningFeeAmount, $selectedPlanCurrency);
    $selectedJoiningFeeCharged = $selectedJoiningFeeAmount > 0 && in_array($initialPaymentMethod, $joiningFeeMethods, true);
    $selectedTotalDue = $selectedPlan instanceof \App\Models\MembershipPlan && $selectedJoiningFeeCharged
        ? $formatAmount((float) $selectedPlan->price + $selectedJoiningFeeAmount, $selectedPlanCurrency)
        : $selectedPlanPrice;
    $selectedPlanBillingDescription = $selectedPlan?->billing_description ?? '';
    $selectedPlanRecurring = $selectedPlanIsRecurring && $selectedPlanBillingDescription !== ''
        ? $selectedPlanPrice . ' / ' . $selectedPlanBillingDescription
        : $selectedPlanPrice . ' one-time';
    $selectedPlanRecurringLabel = $selectedPlanIsRecurring ? 'Recurring cost' : 'One-time cost';
@endphp

<div class="checkout-shell">
    <section class="checkout-card checkout-hero">
        <h1>Complete your membership registration</h1>
        <p>Register your new membership with the gym by following the steps below</p>
        @if ($isExistingMemberDetected)
            <p class="checkout-existing-note">Existing member account found for this checkout flow.</p>
        @endif
        @if (!empty($isKioskHandoff))
            <div class="checkout-handoff">
                <strong>Continue your secure bank-payment setup</strong>
                @if($prefillName !== '') Member: {{ $prefillName }}. @endif
            </div>
        @endif
    </section>

    @if ($errors->any())
        <div class="checkout-errors" role="alert">
            @foreach ($errors->all() as $error)
                <span>{{ $error }}</span>
            @endforeach
        </div>
    @endif

    {{-- The plan in the link is not one the checkout sells. After a refused
         submit the same sentence is already in the errors above. --}}
    @if (!empty($planNotice) && !$errors->has('plan_id'))
        <div class="checkout-errors" role="alert">
            <span>{{ $planNotice }}</span>
        </div>
    @endif

    @if (!$hasSupportedCheckoutMethod)
        <section class="checkout-card">
            <h2 style="margin:0;color:var(--template-ink);font-family:var(--tenant-font-display,'Plus Jakarta Sans',sans-serif);">Online checkout is not active yet</h2>
            <p style="margin-top:.5rem;color:var(--tenant-muted);">Contact {{ $website['gym']['name'] }} to complete this plan while online payment setup is being finished.</p>
            <a href="/memberships" class="checkout-link" style="margin-top:.75rem;">Back to plans</a>
        </section>
    @else
        <section class="checkout-layout">
            <section class="checkout-card checkout-main">
                <div class="checkout-main-head">
                    <div class="wizard-progress">
                        <div class="wizard-track"><div id="wizard-fill" class="wizard-fill"></div></div>
                        <p id="wizard-title" class="wizard-step-context">Step 1 of 6: Select Membership Plan</p>
                    </div>
                </div>

                <form id="website-checkout-form" class="wizard-form" method="POST" action="{{ route('tenant.website.memberships.checkout.start', absolute: false) }}" data-gym-id="{{ $gym->id }}" data-plan-id="{{ $selectedPlan?->id }}" data-has-errors="{{ $errors->any() ? '1' : '0' }}" data-email-check-url="{{ route('tenant.website.memberships.checkout.email-check', absolute: false) }}" data-member-login-url="{{ $existingMemberCheckoutHref }}" data-is-kiosk-handoff="{{ !empty($isKioskHandoff) ? '1' : '0' }}">
                    @csrf
                    <input type="hidden" name="plan_id" id="plan_id" value="{{ $selectedPlan?->id }}">
                    <input type="hidden" name="handoff_token" value="{{ old('handoff_token', $handoffToken ?? '') }}">
                    <input type="hidden" name="payment_method" id="payment_method" value="{{ old('payment_method') }}">
                    <input type="hidden" name="name" id="full_name" value="{{ $prefillName }}">
                    <input type="hidden" name="date_of_birth" id="hidden_date_of_birth" value="{{ $prefillDob }}">

                    <div class="wizard-stage">
                        <section class="wizard-step active" data-step-id="plan">
                            <h2>Select Membership Plan</h2>
                            <div class="wizard-plan-grid">
                                @foreach ($availablePlans as $planOption)
                                    @php
                                        $planPeriod = \App\Models\MembershipPlan::normalizeBillingPeriod((string) $planOption->billing_period);
                                        $planIsRecurring = (bool) $planOption->auto_renew
                                            && in_array($planPeriod, ['weekly', 'monthly', 'bi_annual', 'yearly'], true);
                                        $planCycleDescription = $planIsRecurring && $planOption->billing_description !== ''
                                            ? $planOption->billing_description
                                            : 'one-time';
                                        $planSummaryLine = $planIsRecurring && $planOption->billing_description !== ''
                                            ? $planOption->formatted_price . ' / ' . $planOption->billing_description
                                            : $planOption->formatted_price . ' one-time';
                                        $planFeatureHighlights = collect((array) $planOption->feature_highlights)
                                            ->map(fn (mixed $feature): string => trim((string) $feature))
                                            ->filter()
                                            ->values()
                                            ->all();
                                        $planPaymentTerms = collect((array) $planOption->payment_terms)
                                            ->map(fn (mixed $term): string => trim((string) $term))
                                            ->filter()
                                            ->values()
                                            ->all();
                                        $planJoiningFee = max(0.0, (float) ($planOption->joining_fee ?? 0));
                                        $planCurrency = (string) ($planOption->currency ?: 'GBP');
                                    @endphp
                                    <button
                                        type="button"
                                        class="wizard-plan-card"
                                        data-plan-choice="{{ $planOption->id }}"
                                        data-plan-name="{{ $planOption->name }}"
                                        data-plan-price="{{ $planOption->formatted_price }}"
                                        data-plan-joining-fee="{{ $planJoiningFee > 0 ? $formatAmount($planJoiningFee, $planCurrency) : '' }}"
                                        data-plan-total-due="{{ $formatAmount((float) $planOption->price + $planJoiningFee, $planCurrency) }}"
                                        data-plan-billing="{{ $planOption->billing_description }}"
                                        data-plan-summary-line="{{ $planSummaryLine }}"
                                        data-plan-recurring="{{ $planIsRecurring ? '1' : '0' }}"
                                        data-plan-description="{{ $planOption->description ?? '' }}"
                                        data-plan-selected="{{ (int) $planOption->id === (int) ($selectedPlan?->id ?? 0) ? 'true' : 'false' }}"
                                        {{ !empty($isKioskHandoff) ? 'disabled' : '' }}
                                    >
                                        <div class="wizard-plan-head">
                                            <p class="wizard-plan-name">{{ $planOption->name }}</p>
                                            <p class="wizard-plan-price">{{ $planOption->formatted_price }}</p>
                                        </div>
                                        <p class="wizard-plan-cycle">{{ $planCycleDescription }}</p>
                                        {{-- A plan sold to one gender says so here too: the buyer picked it on
                                             the memberships page and this is where they hand over their details. --}}
                                        @if($planOption->isGendered())
                                            <p class="wizard-plan-cycle" data-plan-audience>{{ __('website.ui.plan_audience_field') }}: {{ __('website.ui.plan_audience_'.$planOption->audience) }}</p>
                                        @endif
                                        @if(filled($planOption->description))
                                            <p class="wizard-plan-desc">{{ $planOption->description }}</p>
                                        @endif
                                        @if($planFeatureHighlights !== [])
                                            <div class="wizard-plan-desc" style="margin-top: 0.5rem;">
                                                <strong>Plan features</strong>
                                                <ul style="margin-top: 0.25rem; padding-left: 1rem; display: grid; gap: 0.15rem;">
                                                    @foreach($planFeatureHighlights as $feature)
                                                        <li>{{ $feature }}</li>
                                                    @endforeach
                                                </ul>
                                            </div>
                                        @endif
                                        @if($planPaymentTerms !== [])
                                            <div class="wizard-plan-desc" style="margin-top: 0.5rem;">
                                                <strong>Payment terms</strong>
                                                <ul style="margin-top: 0.25rem; padding-left: 1rem; display: grid; gap: 0.15rem;">
                                                    @foreach($planPaymentTerms as $term)
                                                        <li>{{ $term }}</li>
                                                    @endforeach
                                                </ul>
                                            </div>
                                        @endif
                                    </button>
                                @endforeach
                            </div>
                            <div class="wizard-payment" id="selected-plan-preview">
                                <strong id="selected-plan-preview-name">{{ $selectedPlanName }}</strong>
                                <p id="selected-plan-preview-line">{{ $selectedPlanRecurring }}</p>
                                @if(filled($selectedPlan?->description))
                                    <p id="selected-plan-preview-description">{{ $selectedPlan->description }}</p>
                                @else
                                    <p id="selected-plan-preview-description" class="hidden"></p>
                                @endif
                            </div>
                            @if (!empty($isKioskHandoff))
                                <p class="wizard-plan-selected-note">This checkout came from kiosk handoff, so the selected plan is locked for security.</p>
                            @endif
                        </section>

                        <section class="wizard-step" data-step-id="personal">
                            <h2>Personal Information</h2>
                            <div class="wizard-grid">
                                <div class="wizard-field"><label for="first_name">First name *</label><input id="first_name" class="wizard-input" type="text" name="first_name" value="{{ $prefillFirstName }}" required></div>
                                <div class="wizard-field"><label for="last_name">Last name *</label><input id="last_name" class="wizard-input" type="text" name="last_name" value="{{ $prefillLastName }}" required></div>
                                <div class="wizard-field"><label for="email">Email address *</label><input id="email" class="wizard-input" type="email" name="email" value="{{ $prefillEmail }}" required></div>
                                <div class="wizard-field"><label for="phone">Phone *</label><input id="phone" class="wizard-input" type="tel" name="phone" value="{{ $prefillPhone }}" required></div>
                            </div>
                            <div class="wizard-field">
                                <label>Date of birth *</label>
                                <div class="wizard-dob">
                                    <select id="dob_day" class="wizard-select" name="dob_day" required>
                                        <option value="">Day</option>
                                        @for($day = 1; $day <= 31; $day++)
                                            <option
                                                value="{{ str_pad((string) $day, 2, '0', STR_PAD_LEFT) }}"
                                                @selected($dobDay === str_pad((string) $day, 2, '0', STR_PAD_LEFT))
                                            >
                                                {{ $day }}
                                            </option>
                                        @endfor
                                    </select>
                                    <select id="dob_month" class="wizard-select" name="dob_month" required>
                                        <option value="">Month</option>
                                        @foreach(['January','February','March','April','May','June','July','August','September','October','November','December'] as $i => $month)
                                            <option
                                                value="{{ str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT) }}"
                                                @selected($dobMonth === str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT))
                                            >
                                                {{ $month }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <select id="dob_year" class="wizard-select" name="dob_year" required>
                                        <option value="">Year</option>
                                        @for($year = $maxYear; $year >= $minYear; $year--)
                                            <option value="{{ $year }}" @selected((string) $year === $dobYear)>{{ $year }}</option>
                                        @endfor
                                    </select>
                                </div>
                            </div>
                        </section>

                        <section class="wizard-step" data-step-id="address">
                            <h2>Address</h2>
                            <div class="wizard-field"><label for="address_line_1">Address line 1</label><input id="address_line_1" class="wizard-input" type="text" name="address_line_1" value="{{ $prefillAddress1 }}"></div>
                            <div class="wizard-field"><label for="address_line_2">Address line 2</label><input id="address_line_2" class="wizard-input" type="text" name="address_line_2" value="{{ $prefillAddress2 }}"></div>
                            <div class="wizard-grid"><div class="wizard-field"><label for="city">City</label><input id="city" class="wizard-input" type="text" name="city" value="{{ $prefillCity }}"></div><div class="wizard-field"><label for="postcode">Postcode</label><input id="postcode" class="wizard-input" type="text" name="postcode" value="{{ $prefillPostcode }}"></div></div>
                            <div class="wizard-field"><label for="country">Country</label><input id="country" class="wizard-input" type="text" name="country" value="{{ $prefillCountry }}"></div>
                        </section>

                        <section class="wizard-step" data-step-id="emergency">
                            <h2>Emergency Contact</h2>
                            <div class="wizard-grid"><div class="wizard-field"><label for="emergency_contact_name">Contact name *</label><input id="emergency_contact_name" class="wizard-input" type="text" name="emergency_contact_name" value="{{ $prefillEmergencyName }}" required></div><div class="wizard-field"><label for="emergency_contact_phone">Contact phone *</label><input id="emergency_contact_phone" class="wizard-input" type="tel" name="emergency_contact_phone" value="{{ $prefillEmergencyPhone }}" required></div></div>
                        </section>

                        <section class="wizard-step" data-step-id="waiver">
                            <h2>Accept Waiver and Updates</h2>
                            <label class="wizard-consent" for="waiver_accepted"><input id="waiver_accepted" type="checkbox" name="waiver_accepted" value="1" {{ $waiverAcceptedChecked ? 'checked' : '' }} required><div><strong>I accept the liability waiver *</strong><span>I have read and agree to the gym's waiver and registration terms.</span></div></label>
                            <label class="wizard-consent" for="transactional_consent"><input id="transactional_consent" type="checkbox" name="transactional_consent" value="1" {{ $transactionalConsentChecked ? 'checked' : '' }} required><div><strong>Send essential membership emails *</strong><span>Required for OTPs, payment receipts, booking confirmations, membership notices, and account support.</span></div></label>
                            <label class="wizard-consent" for="marketing_consent"><input id="marketing_consent" type="checkbox" name="marketing_consent" value="1" {{ $marketingConsentChecked ? 'checked' : '' }}><div><strong>Send gym updates</strong><span>Optional offers and announcements.</span></div></label>
                        </section>

                        <section class="wizard-step" data-step-id="payment">
                            <h2>Payment</h2>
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
                                    $methodWrapperStyle = [];
                                    if (!$methodVisibleForSelectedPlan) {
                                        $methodWrapperStyle[] = 'display:none;';
                                    }
                                    if (!$methodSupported) {
                                        $methodWrapperStyle[] = 'opacity:.8;';
                                    }
                                    $methodChecked = $selectedPaymentMethod !== ''
                                        ? $selectedPaymentMethod === $methodValue && !$methodDisabled
                                        : !$methodDisabled && $index === 0;
                                @endphp
                                <label
                                    class="wizard-consent"
                                    for="{{ $methodId }}"
                                    style="{{ implode('', $methodWrapperStyle) }}"
                                    data-payment-option="1"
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
                                    >
                                    <div>
                                        <strong>{{ $methodLabel }}{{ $methodSupported && $methodValue === 'direct_debit' ? ' (Recommended)' : '' }}</strong>
                                        @if($methodDescription !== '')
                                            <span>{{ $methodDescription }}</span>
                                        @endif
                                        @if(!$methodSupported)
                                            <span>This integration is connected, but this checkout path currently completes via GoCardless only.</span>
                                            @if($methodPathHint !== '')
                                                <span>Path: {{ $methodPathHint }}</span>
                                            @endif
                                        @endif
                                    </div>
                                </label>
                            @endforeach
                        </section>
                    </div>

                    <div id="wizard-error" class="wizard-error" role="alert"></div>
                    <div class="wizard-actions">
                        <button type="button" id="wizard-prev" class="wizard-btn secondary">Previous</button>
                        <div class="wizard-actions-right">
                            <div class="wizard-mobile-total-bar">
                                <p class="wizard-mobile-total-label">Total Due Today</p>
                                <p class="wizard-mobile-total-value" id="mobile-total-due">{{ $selectedTotalDue }}</p>
                            </div>
                            <button type="button" id="wizard-next" class="wizard-btn primary">Continue</button>
                            <button type="submit" id="wizard-submit" class="wizard-btn primary wizard-btn-submit-emphasis" disabled>Complete Registration</button>
                        </div>
                    </div>
                </form>
            </section>

            <aside class="checkout-card checkout-summary" aria-label="Order summary">
                <p class="summary-eyebrow">Order Summary</p>
                <div class="summary-plan">
                    <p class="summary-plan-name" id="summary-plan-name">{{ $selectedPlanName }}</p>
                    <p class="summary-plan-cycle" id="summary-plan-cycle">{{ $selectedPlanRecurring }}</p>
                </div>
                <dl class="summary-lines">
                    <div>
                        <dt>Plan</dt>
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
                    <div class="is-total">
                        <dt>Total Due Today</dt>
                        <dd id="summary-total-due">{{ $selectedTotalDue }}</dd>
                    </div>
                </dl>
                <p class="summary-footnote">You will review and confirm payment details in the final step.</p>
            </aside>
        </section>
    @endif
</div>
@endsection

@section('scripts')
<script @cspNonce>
(() => {
    const form = document.getElementById('website-checkout-form');
    if (!form) return;
    const steps = Array.from(form.querySelectorAll('.wizard-step'));
    const fill = document.getElementById('wizard-fill');
    const title = document.getElementById('wizard-title');
    const prevBtn = document.getElementById('wizard-prev');
    const nextBtn = document.getElementById('wizard-next');
    const submitBtn = document.getElementById('wizard-submit');
    const errorEl = document.getElementById('wizard-error');
    const planIdInput = document.getElementById('plan_id');
    const fullNameInput = document.getElementById('full_name');
    const hiddenDobInput = document.getElementById('hidden_date_of_birth');
    const paymentMethodInput = document.getElementById('payment_method');
    const paymentChoiceInputs = Array.from(form.querySelectorAll('input[name="payment_method_choice"]'));
    const paymentChoiceContainers = paymentChoiceInputs.map((input) => ({
        input,
        container: input.closest('[data-payment-option="1"]'),
    }));
    const planCards = Array.from(form.querySelectorAll('button[data-plan-choice]'));
    const selectedPlanPreviewName = document.getElementById('selected-plan-preview-name');
    const selectedPlanPreviewLine = document.getElementById('selected-plan-preview-line');
    const selectedPlanPreviewDescription = document.getElementById('selected-plan-preview-description');
    const summaryPlanName = document.getElementById('summary-plan-name');
    const summaryPlanNameLine = document.getElementById('summary-plan-name-line');
    const summaryPlanCycle = document.getElementById('summary-plan-cycle');
    const summaryCostLabel = document.getElementById('summary-cost-label');
    const summaryCostValue = document.getElementById('summary-cost-value');
    const summaryTotalDue = document.getElementById('summary-total-due');
    const mobileTotalDue = document.getElementById('mobile-total-due');
    const summaryJoiningFeeRow = document.getElementById('summary-joining-fee-row');
    const summaryJoiningFee = document.getElementById('summary-joining-fee');
    const hasServerErrors = form.dataset.hasErrors === '1';
    const startOnPaymentStep = form.dataset.isKioskHandoff === '1';
    const emailCheckUrl = String(form.dataset.emailCheckUrl || '');
    const memberLoginUrl = String(form.dataset.memberLoginUrl || '');
    const csrfTokenInput = form.querySelector('input[name="_token"]');
    const personalStepId = 'personal';
    const fields = ['first_name','last_name','email','phone','dob_day','dob_month','dob_year','address_line_1','address_line_2','city','postcode','country','emergency_contact_name','emergency_contact_phone','waiver_accepted','transactional_consent','marketing_consent'];
    const draftKey = `website:membership-checkout:draft:${form.dataset.gymId || '0'}:${form.dataset.planId || '0'}`;
    const draftVersion = 1;
    let idx = 0;
    let restoredStepFromDraft = false;
    let emailCheckCache = { email: '', planId: '', exists: false, checked: false, checkoutUrl: '' };

    const val = (id) => { const el = document.getElementById(id); if (!el) return ''; if (el.type === 'checkbox') return el.checked ? '1' : '0'; return String(el.value || '').trim(); };
    const setIfEmpty = (id, value) => { const el = document.getElementById(id); if (!el) return; if (el.type === 'checkbox') { if (!el.checked && value === '1') el.checked = true; return; } if (String(el.value || '').trim() === '' && value !== '') el.value = value; };
    const showError = (msg) => { const text = String(msg || '').trim(); errorEl.textContent = text; errorEl.classList.toggle('show', text !== ''); };
    const normalizedEmail = () => String(val('email') || '').trim().toLowerCase();
    const selectedPaymentMethod = () => {
        const selected = paymentChoiceInputs.find((input) => input.checked);
        return selected ? String(selected.value || '').trim() : '';
    };
    const setSelectedPaymentMethod = (value) => {
        paymentChoiceInputs.forEach((input) => {
            input.checked = String(input.value || '').trim() === value;
        });
    };
    const isMethodAllowedForPlan = (input, isRecurring) => {
        const oneOffOnly = String(input.dataset.paymentOneOffOnly || '0') === '1';
        if (oneOffOnly && isRecurring) return false;
        return true;
    };
    const syncPaymentChoicesForPlan = (isRecurring) => {
        let firstEnabled = null;

        paymentChoiceContainers.forEach(({ input, container }) => {
            const supported = String(input.dataset.methodSupported || '0') === '1';
            const allowedForPlan = isMethodAllowedForPlan(input, isRecurring);
            const enabled = supported && allowedForPlan;

            input.disabled = !enabled;
            if (!enabled) {
                input.checked = false;
            } else if (!firstEnabled) {
                firstEnabled = input;
            }

            if (container) {
                container.style.display = allowedForPlan ? '' : 'none';
                container.style.opacity = supported ? '' : '0.8';
            }
        });

        const hasCheckedEnabled = paymentChoiceInputs.some((input) => input.checked && !input.disabled);
        if (!hasCheckedEnabled && firstEnabled) {
            firstEnabled.checked = true;
        }
    };
    const currentPlanId = () => String(planIdInput?.value || form.dataset.planId || '').trim();
    const recurringLabelForPlan = (isRecurring) => isRecurring ? 'Recurring cost' : 'One-time cost';
    let currentPlanChoice = null;
    // Only a card or PayPal checkout takes the joining fee, with the first
    // payment. For a bank debit or paying at the counter it is not part of
    // today's total, so it is not shown.
    const syncTotals = () => {
        const choice = currentPlanChoice;
        if (!choice) return;
        const selected = paymentChoiceInputs.find((input) => input.checked && !input.disabled);
        const methodTakesFee = selected ? String(selected.dataset.paymentTakesJoiningFee || '0') === '1' : false;
        const planPrice = String(choice.dataset.planPrice || '').trim();
        const planJoiningFee = String(choice.dataset.planJoiningFee || '').trim();
        const feeCharged = methodTakesFee && planJoiningFee !== '';
        const totalDue = feeCharged ? (String(choice.dataset.planTotalDue || '').trim() || planPrice) : planPrice;
        if (summaryJoiningFee) summaryJoiningFee.textContent = planJoiningFee;
        if (summaryJoiningFeeRow) summaryJoiningFeeRow.style.display = feeCharged ? '' : 'none';
        if (summaryTotalDue) summaryTotalDue.textContent = totalDue;
        if (mobileTotalDue) mobileTotalDue.textContent = totalDue;
    };
    const applyPlanChoice = (choice) => {
        if (!choice) return;
        currentPlanChoice = choice;
        const planId = String(choice.dataset.planChoice || '').trim();
        const planName = String(choice.dataset.planName || '').trim();
        const planSummaryLine = String(choice.dataset.planSummaryLine || '').trim();
        const planPrice = String(choice.dataset.planPrice || '').trim();
        const planDescription = String(choice.dataset.planDescription || '').trim();
        const isRecurring = String(choice.dataset.planRecurring || '0') === '1';

        if (planIdInput) {
            planIdInput.value = planId;
        }
        form.dataset.planId = planId;
        emailCheckCache = { email: normalizedEmail(), planId, exists: false, checked: false, checkoutUrl: '' };
        planCards.forEach((card) => {
            card.dataset.planSelected = card === choice ? 'true' : 'false';
        });

        if (selectedPlanPreviewName) selectedPlanPreviewName.textContent = planName;
        if (selectedPlanPreviewLine) selectedPlanPreviewLine.textContent = planSummaryLine;
        if (selectedPlanPreviewDescription) {
            selectedPlanPreviewDescription.textContent = planDescription;
            selectedPlanPreviewDescription.classList.toggle('hidden', planDescription === '');
        }

        if (summaryPlanName) summaryPlanName.textContent = planName;
        if (summaryPlanNameLine) summaryPlanNameLine.textContent = planName;
        if (summaryPlanCycle) summaryPlanCycle.textContent = planSummaryLine;
        if (summaryCostLabel) summaryCostLabel.textContent = recurringLabelForPlan(isRecurring);
        if (summaryCostValue) summaryCostValue.textContent = planSummaryLine;
        syncPaymentChoicesForPlan(isRecurring);
        syncTotals();
    };
    const selectPlanById = (planId) => {
        const normalized = String(planId || '').trim();
        if (normalized === '') return false;
        const selected = planCards.find((card) => String(card.dataset.planChoice || '').trim() === normalized);
        if (!selected) return false;
        applyPlanChoice(selected);
        return true;
    };
    const personalStepIndex = () => steps.findIndex((step) => String(step.dataset.stepId || '') === personalStepId);
    const existingMemberMessage = () => 'We found an existing member account for this email. Use Sign In from the header to continue.';
    const stepHeading = (step) => String(step?.querySelector('h2')?.textContent || '').trim();

    const syncHidden = () => {
        fullNameInput.value = `${val('first_name')} ${val('last_name')}`.trim();
        const y = val('dob_year'); const m = val('dob_month'); const d = val('dob_day');
        hiddenDobInput.value = y && m && d ? `${y}-${m}-${d}` : '';
        paymentMethodInput.value = selectedPaymentMethod();
    };

    const checkExistingMemberEmail = async () => {
        const email = normalizedEmail();
        const planId = currentPlanId();
        if (email === '') return { exists: false, checkoutUrl: memberLoginUrl };
        if (emailCheckCache.checked && emailCheckCache.email === email && emailCheckCache.planId === planId) {
            return { exists: emailCheckCache.exists, checkoutUrl: emailCheckCache.checkoutUrl || memberLoginUrl };
        }
        if (emailCheckUrl === '') return { exists: false, checkoutUrl: memberLoginUrl };

        try {
            const response = await fetch(emailCheckUrl, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfTokenInput ? String(csrfTokenInput.value || '') : '',
                },
                body: JSON.stringify({
                    email,
                    plan_id: planId,
                }),
            });

            if (!response.ok) return { exists: false, checkoutUrl: memberLoginUrl };

            const payload = await response.json();
            const exists = payload && payload.exists === true;
            const checkoutUrl = payload && typeof payload.checkout_url === 'string' ? payload.checkout_url : memberLoginUrl;
            emailCheckCache = { email, planId, exists, checked: true, checkoutUrl };
            return { exists, checkoutUrl };
        } catch (_) {
            return { exists: false, checkoutUrl: memberLoginUrl };
        }
    };

    const persist = () => { try { const payload = { version: draftVersion, idx, fields: {}, payment_method_choice: selectedPaymentMethod(), plan_id: currentPlanId() }; fields.forEach((id) => payload.fields[id] = val(id)); sessionStorage.setItem(draftKey, JSON.stringify(payload)); } catch (_) {} };
    const restore = () => { try { const raw = sessionStorage.getItem(draftKey); if (!raw) return; const d = JSON.parse(raw); if (!d || Number(d.version || 0) !== draftVersion) return; const saved = d.fields && typeof d.fields === 'object' ? d.fields : {}; fields.forEach((id) => { if (id in saved) setIfEmpty(id, String(saved[id] || '')); }); if (typeof d.payment_method_choice === 'string' && d.payment_method_choice.trim() !== '') { setSelectedPaymentMethod(d.payment_method_choice.trim()); } if (typeof d.plan_id === 'string' && d.plan_id.trim() !== '' && planIdInput) { planIdInput.value = d.plan_id.trim(); form.dataset.planId = d.plan_id.trim(); } const savedIdx = Number(d.idx || 0); if (!hasServerErrors && Number.isFinite(savedIdx) && savedIdx >= 0 && savedIdx < steps.length) { idx = savedIdx; restoredStepFromDraft = true; } } catch (_) {} };
    const clearDraft = () => { try { sessionStorage.removeItem(draftKey); } catch (_) {} };

    const validate = (stepIndex, show = true) => {
        const stepId = String(steps[stepIndex]?.dataset.stepId || '');
        const fail = (msg) => { if (show) showError(msg); return false; };
        if (stepId === 'plan') { if (!currentPlanId()) return fail('Please choose a membership plan.'); if (show) showError(''); return true; }
        if (stepId === 'address') { if (show) showError(''); return true; }
        if (stepId === 'personal') {
            if (!val('first_name') || !val('last_name') || !val('email') || !val('phone') || !val('dob_day') || !val('dob_month') || !val('dob_year')) return fail('Please complete all required personal details.');
            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val('email'))) return fail('Please enter a valid email address.');
            syncHidden();
            if (!hiddenDobInput.value) return fail('Please choose a valid date of birth.');
            if (show) showError('');
            return true;
        }
        if (stepId === 'emergency') { if (!val('emergency_contact_name') || !val('emergency_contact_phone')) return fail('Please provide emergency contact name and phone.'); if (show) showError(''); return true; }
        if (stepId === 'waiver') { if (val('waiver_accepted') !== '1') return fail('You must accept the liability waiver to continue.'); if (val('transactional_consent') !== '1') return fail('You must accept essential membership emails to continue.'); if (show) showError(''); return true; }
        if (stepId === 'payment') { syncHidden(); if (paymentMethodInput.value === '') return fail('Please choose a payment method before completing registration.'); if (show) showError(''); return true; }
        if (show) showError(''); return true;
    };

    const setStep = (next) => {
        if (next < 0 || next >= steps.length) return;
        idx = next;
        steps.forEach((s, i) => s.classList.toggle('active', i === idx));
        const progress = (((idx + 1) / steps.length) * 100).toFixed(2);
        fill.style.width = `${progress}%`;
        const heading = stepHeading(steps[idx]) || `Step ${idx + 1}`;
        title.textContent = `Step ${idx + 1} of ${steps.length}: ${heading}`;
        prevBtn.disabled = idx === 0;
        nextBtn.style.display = idx === steps.length - 1 ? 'none' : 'inline-flex';
        submitBtn.style.display = idx === steps.length - 1 ? 'inline-flex' : 'none';
        submitBtn.disabled = !(idx === steps.length - 1 && validate(idx, false));
        persist();
    };

    prevBtn.addEventListener('click', () => { if (idx > 0) setStep(idx - 1); });
    nextBtn.addEventListener('click', async () => {
        if (!validate(idx, true)) return;

        const currentStepId = String(steps[idx]?.dataset.stepId || '');
        if (currentStepId === personalStepId) {
            nextBtn.disabled = true;
            const existingMemberCheck = await checkExistingMemberEmail();
            nextBtn.disabled = false;

            if (existingMemberCheck.exists) {
                showError(existingMemberMessage());
                return;
            }
        }

        if (idx < steps.length - 1) setStep(idx + 1);
    });
    planCards.forEach((card) => {
        card.addEventListener('click', () => {
            if (card.disabled) return;
            applyPlanChoice(card);
            syncHidden();
            persist();
        });
    });
    fields.forEach((id) => { const field = document.getElementById(id); if (!field) return; const handler = () => { if (id === 'email') { const email = normalizedEmail(); if (emailCheckCache.email !== email) { emailCheckCache = { email, planId: currentPlanId(), exists: false, checked: false, checkoutUrl: '' }; if (String(steps[idx]?.dataset.stepId || '') === personalStepId) showError(''); } } syncHidden(); submitBtn.disabled = !(idx === steps.length - 1 && validate(idx, false)); persist(); }; field.addEventListener('input', handler); field.addEventListener('change', handler); });
    paymentChoiceInputs.forEach((input) => input.addEventListener('change', () => { syncHidden(); syncTotals(); submitBtn.disabled = !(idx === steps.length - 1 && validate(idx, false)); persist(); }));

    // A double tap must send the form once. A second copy found the member the
    // first had just made and showed "existing member" over the confirmation.
    let submitting = false;
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (submitting) return;
        syncHidden();
        for (let i = 0; i < steps.length; i += 1) { if (!validate(i, false)) { setStep(i); validate(i, true); event.preventDefault(); return; } }

        submitting = true;
        submitBtn.disabled = true;
        const existingMemberCheck = await checkExistingMemberEmail();
        if (existingMemberCheck.exists) {
            submitting = false;
            submitBtn.disabled = false;
            const target = personalStepIndex();
            if (target >= 0) setStep(target);
            showError(existingMemberMessage());
            return;
        }

        clearDraft();
        HTMLFormElement.prototype.submit.call(form);
    });
    // Coming back with the browser's back button can show this page as it was
    // left, so the form has to work again.
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        submitting = false;
        submitBtn.disabled = !(idx === steps.length - 1 && validate(idx, false));
    });

    restore();
    if (!selectPlanById(currentPlanId()) && planCards.length > 0) {
        applyPlanChoice(planCards[0]);
    }
    if (startOnPaymentStep && !hasServerErrors && !restoredStepFromDraft) {
        const paymentStepIndex = steps.findIndex((entry) => String(entry.dataset.stepId || '') === 'payment');
        if (paymentStepIndex >= 0) idx = paymentStepIndex;
    }
    syncHidden();
    if (hasServerErrors) { for (let i = 0; i < steps.length; i += 1) { if (!validate(i, false)) { idx = i; break; } } }
    setStep(idx);
})();
</script>
@endsection
