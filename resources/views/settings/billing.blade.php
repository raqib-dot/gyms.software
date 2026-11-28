@extends('layouts.app')

@section('title', 'Plan & Subscription')

@section('content')
@php
    // A plan that has ended is not the current plan, even while the gym's
    // settings still name its package: it is listed below to buy again.
    $planEnded = empty($gym->stripe_subscription_id) && ! $gym->hasCurrentPlan();
    $pkg = $currentPackage ?? (($planEnded || (in_array($subscriptionStatus, ['trial', 'active_trial'], true) && $trialExpired)) ? null : $gym->effectiveGymPackage());
    $currentPlanDetails = is_array($currentPlanDetails ?? null) ? $currentPlanDetails : null;
    $availablePlanDetailsById = (array) ($availablePlanDetailsById ?? []);
    // The currency this gym pays the platform in (GBP / USD / EUR).
    $billingCurrency = \App\Support\Billing\PlatformCurrency::normalize($billingCurrency ?? $gym->resolvedBillingCurrency());
    $formatBillingMoney = static fn (float|int|string $amount, ?string $currency = null): string => \App\Support\Billing\PlatformCurrency::format($amount, $currency ?: $billingCurrency);
    $packages = collect($availablePackages ?? [])->sortBy(fn ($plan) => $plan instanceof \App\Models\GymPackage ? $plan->priceAmountFor($billingCurrency) : (float) ($plan->price ?? 0))->values();
    $usageMetrics = collect($usageMetrics ?? []);
    $packageAddonRows = collect($packageAddonRows ?? []);
    $billingRows = collect($billingHistory ?? []);
    $paymentMethodSummary = is_array($paymentMethodSummary ?? null) ? $paymentMethodSummary : null;
    $activePackageAddons = collect($activePackageAddons ?? []);

    $platformBillingEnabled = (bool) ($platformBillingEnabled ?? config('services.stripe.billing_enabled', false));
    $canManageBilling = auth()->user() && auth()->user()->canManageGym();

    $trialExpired = (bool) ($trialExpired ?? false);
    $paidSignupTrialEndsAt = $gym->paidSignupTrialEndsAt();
    $paidSignupTrialActive = $paidSignupTrialEndsAt !== null && $paidSignupTrialEndsAt->isFuture();
    $displayTrialEndsAt = $gym->trial_ends_at ?: ($paidSignupTrialActive ? $paidSignupTrialEndsAt : null);
    $trialDaysRemaining = $displayTrialEndsAt
        ? max(0, now()->startOfDay()->diffInDays($displayTrialEndsAt->copy()->startOfDay(), false))
        : null;
    $trialPriceAmount = (float) ($trialPrice ?? 0.99);
    $trialPriceLabelText = $trialPriceAmount > 0
        ? $formatBillingMoney($trialPriceAmount)
        : (string) ($trialPriceLabel ?? '');
    $trialPriceLabelParen = $trialPriceLabelText !== '' ? (' (' . $trialPriceLabelText . ')') : '';

    $currentPackageId = $pkg ? (int) $pkg->id : null;
    $candidateCurrentPlanDetails = $currentPackageId !== null ? data_get($availablePlanDetailsById, (string) $currentPackageId) : null;
    $effectiveCurrentPlanDetails = is_array($candidateCurrentPlanDetails) ? $candidateCurrentPlanDetails : $currentPlanDetails;

    $currentPlanFeatureRows = collect(data_get($effectiveCurrentPlanDetails, 'features', []))
        ->filter(fn ($feature) => (bool) data_get($feature, 'enabled', false))
        ->values();
    $currentPlanLimitRows = collect(data_get($effectiveCurrentPlanDetails, 'limits', []))
        ->reject(fn ($limit) => is_numeric(data_get($limit, 'value')) && (int) data_get($limit, 'value') === 0)
        ->values();

    $currentPlanPriceLabel = $effectiveCurrentPlanDetails
        ? $formatBillingMoney((float) data_get($effectiveCurrentPlanDetails, 'price', 0), (string) data_get($effectiveCurrentPlanDetails, 'currency', ''))
        : '';
    $currentPlanPeriod = (string) data_get($effectiveCurrentPlanDetails, 'billing_period', 'monthly');
    $currentPlanPeriodLabel = match (true) {
        str_starts_with($currentPlanPeriod, 'month') => 'month',
        str_starts_with($currentPlanPeriod, 'year') => 'year',
        default => $currentPlanPeriod,
    };
    // The period this gym pays on. The plan switch opens on it, so changing
    // plan keeps a yearly gym on yearly billing unless the owner picks Monthly.
    $gymBillingPeriod = ($gymBillingPeriod ?? 'monthly') === 'yearly' ? 'yearly' : 'monthly';

    // Add-on price labels follow the gym's own billing period: a gym billed
    // yearly sees the annual add-on prices it would actually pay.
    $addonLabelPeriod = str_starts_with($currentPlanPeriod, 'year') ? 'yearly' : 'monthly';
    if ($addonLabelPeriod === 'yearly') {
        $addonConfigService = app(\App\Services\PackageAddonConfigService::class);
        $packageAddonRows = $packageAddonRows->map(function ($addon) use ($addonConfigService, $billingCurrency): array {
            $addonKey = (string) data_get($addon, 'key');
            $definition = $addonConfigService->definition($addonKey);

            if (! is_array($definition)) {
                return $addon;
            }

            $yearlySuffix = str_replace('/month', '/year', (string) ($definition['price_suffix'] ?? '/month'));
            $yearlyLabel = $addonConfigService->formattedUnitAmountLabel($addonKey, $yearlySuffix, $billingCurrency, 'yearly');

            if ($yearlyLabel !== '') {
                $addon['price_label'] = $yearlyLabel;
            }

            return $addon;
        });
    }

    $defaultPlanName = (in_array($subscriptionStatus, ['trial', 'active_trial'], true) && !$trialExpired)
        ? '1 Month Trial'
        : 'No active paid plan';

    $renewalDate = $gym->subscription_ends_at ?: $displayTrialEndsAt;
    $renewalDateLabel = $renewalDate ? $renewalDate->format('M j, Y') : 'Not scheduled';
    $activeAddonMonthlyTotal = $activePackageAddons
        ->filter(fn ($addon) => (string) data_get($addon, 'status') === 'active' && (int) data_get($addon, 'quantity', 0) > 0)
        ->sum(fn ($addon) => max(1, (int) data_get($addon, 'quantity', 1)) * max(0, (int) data_get($addon, 'unit_amount_pence', 0)) / 100);
    $nextInvoiceAmountLabel = $effectiveCurrentPlanDetails
        ? $formatBillingMoney((float) data_get($effectiveCurrentPlanDetails, 'price', 0) + $activeAddonMonthlyTotal, (string) data_get($effectiveCurrentPlanDetails, 'currency', ''))
        : 'N/A';

    $comparisonPlans = $packages->filter(fn ($plan) => $currentPackageId === null || (int) $plan->id !== $currentPackageId)->values();
    $tooltipCopy = [
        'kiosk_licenses' => 'Shared capacity for sign-in, sign-out, registration, and classes kiosks.',
        'kiosk_pos_licenses' => 'POS terminal licences are separate from shared kiosk capacity.',
    ];

    $baseFeatureRows = collect(data_get($effectiveCurrentPlanDetails, 'features', []));
    if ($baseFeatureRows->isEmpty() && $comparisonPlans->isNotEmpty()) {
        $firstComparison = data_get($availablePlanDetailsById, (string) data_get($comparisonPlans->first(), 'id'));
        $baseFeatureRows = collect(data_get($firstComparison, 'features', []));
    }
    $comparisonFeatureRows = $baseFeatureRows
        ->map(fn ($row) => ['key' => (string) data_get($row, 'key'), 'label' => (string) data_get($row, 'label')])
        ->values();

    $baseLimitRows = collect(data_get($effectiveCurrentPlanDetails, 'limits', []));
    if ($baseLimitRows->isEmpty() && $comparisonPlans->isNotEmpty()) {
        $firstComparison = data_get($availablePlanDetailsById, (string) data_get($comparisonPlans->first(), 'id'));
        $baseLimitRows = collect(data_get($firstComparison, 'limits', []));
    }
    $comparisonLimitRows = $baseLimitRows
        ->reject(fn ($row) => is_numeric(data_get($row, 'value')) && (int) data_get($row, 'value') === 0)
        ->map(fn ($row) => ['key' => (string) data_get($row, 'key'), 'label' => (string) data_get($row, 'label')])
        ->values();

    $formatLimitValue = static function ($value): string {
        return is_null($value) ? 'Unlimited' : (string) $value;
    };
    $formatKioskCount = static function ($value) use ($formatLimitValue): string {
        if (is_null($value)) {
            return 'Unlimited';
        }

        $count = (int) $value;
        return $count . ' ' . ($count === 1 ? 'kiosk' : 'kiosks');
    };
    $resolvePlanDetails = static function (int $planId) use ($availablePlanDetailsById) {
        $details = data_get($availablePlanDetailsById, (string) $planId);
        return is_array($details) ? $details : null;
    };

    $statusLabel = match ((string) $subscriptionStatus) {
        'active' => 'Active',
        'active_trial' => 'Active trial',
        'trial' => $trialExpired ? 'Trial expired' : 'Trial',
        'past_due' => 'Past due',
        'cancelling' => 'Cancelling',
        default => $paidSignupTrialActive ? 'Launch trial' : 'Inactive',
    };
    $statusClass = match ($statusLabel) {
        'Active' => 'bg-emerald-500 text-white',
        'Launch trial', 'Trial', 'Active trial' => 'bg-amber-400 text-slate-950',
        'Past due', 'Cancelling', 'Trial expired' => 'bg-rose-500 text-white',
        default => 'bg-slate-500 text-white',
    };

    $kioskUsage = $usageMetrics->first(fn ($row) => (string) data_get($row, 'key') === 'kiosk_licenses');
    $includedKioskLimit = data_get(
        $currentPlanLimitRows->first(fn ($row) => (string) data_get($row, 'key') === 'kiosk_licenses'),
        'value'
    );
    $usedKiosks = (int) data_get($kioskUsage, 'used', 0);
    $extraKioskAddon = $packageAddonRows->first(fn ($addon) => (string) data_get($addon, 'key') === \App\Services\PackageAddonConfigService::EXTRA_KIOSK);
    $extraKioskActive = (bool) data_get($extraKioskAddon, 'active', false);
    $extraKioskConfigured = (bool) data_get($extraKioskAddon, 'configured', false);
    $extraKioskQuantity = max(1, (int) data_get($extraKioskAddon, 'quantity', 1));
    // Still billed but no longer sold on this plan: the server refuses more,
    // so the stepper only goes down. Turning it off is on the add-on card.
    $extraKioskLowerOnly = $extraKioskActive && ! (bool) data_get($extraKioskAddon, 'eligible', false);
    // Lowering keeps the price the gym bought at, so it needs no catalogue price.
    $extraKioskCanChange = $extraKioskAddon && $platformBillingEnabled && $canManageBilling && ! (bool) data_get($extraKioskAddon, 'included', false)
        && ($extraKioskLowerOnly ? $extraKioskQuantity > 1 : $extraKioskConfigured);
    $activeExtraKioskQuantity = $extraKioskActive ? $extraKioskQuantity : 0;
    $totalKioskLimit = data_get($kioskUsage, 'limit', $includedKioskLimit);

    $monthlyLabel = 'Monthly';
    $yearlyLabel = 'Yearly';
@endphp

<style>
    .billing-current-plan-hero {
        background: linear-gradient(135deg, #061936 0%, #082a63 52%, #0b56c8 100%) !important;
        color: #ffffff;
    }

    .billing-current-plan-grid {
        display: grid;
        gap: 1.5rem;
    }

    .billing-current-plan-summary {
        background: rgba(255, 255, 255, 0.07);
        border: 1px solid rgba(255, 255, 255, 0.12);
    }

    @media (min-width: 1024px) {
        .billing-current-plan-grid {
            grid-template-columns: minmax(0, 1fr) 340px;
            align-items: center;
        }
    }
</style>

<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-slate-950 dark:text-white">Plan &amp; Subscription</h1>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Your plan, what you have used, and the card you pay us with. To change how members pay you, go to <a class="font-semibold text-blue-600 underline dark:text-blue-400" href="{{ route('settings.payments') }}">Member Payments</a>.</p>
        </div>
        <a href="{{ route('settings.index') }}" class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100 dark:hover:bg-slate-800">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 12H5m7-7-7 7 7 7" />
            </svg>
            Back to Settings
        </a>
    </div>

    <section class="billing-current-plan-hero overflow-hidden rounded-2xl p-6 shadow-sm">
        <div class="billing-current-plan-grid">
            <div>
                <p class="text-xs font-bold uppercase tracking-[0.16em] text-blue-100">Current plan</p>
                <h2 class="mt-2 text-3xl font-bold">{{ $pkg ? $pkg->name : $defaultPlanName }}</h2>
                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <span class="rounded-full px-3 py-1 text-xs font-bold uppercase {{ $statusClass }}">{{ $statusLabel }}</span>
                    @if($currentPlanPriceLabel !== '')
                        <span class="text-sm font-semibold text-blue-50">{{ $currentPlanPriceLabel }} / {{ $currentPlanPeriodLabel }}</span>
                    @endif
                </div>

                @if($currentPlanFeatureRows->isNotEmpty())
                    <div class="mt-5 flex flex-wrap gap-2">
                        @foreach($currentPlanFeatureRows->take(4) as $feature)
                            <span class="inline-flex items-center rounded-lg bg-white/10 px-3 py-1.5 text-xs font-semibold text-blue-50 ring-1 ring-white/15">
                                {{ data_get($feature, 'label') }}
                            </span>
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="billing-current-plan-summary space-y-4 rounded-2xl p-5">
                <div>
                    <p class="text-xs font-bold uppercase tracking-[0.16em] text-blue-100">Renewal date</p>
                    <div class="mt-2 flex items-center gap-2">
                        <svg class="h-5 w-5 text-blue-100" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3M4 11h16M5 5h14a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Z" />
                        </svg>
                        <p class="text-lg font-bold">{{ $renewalDateLabel }}</p>
                    </div>
                    @if((in_array($subscriptionStatus, ['trial', 'active_trial'], true) || $paidSignupTrialActive) && !$trialExpired && !is_null($trialDaysRemaining))
                        <p class="mt-1 text-xs text-blue-100">{{ $trialDaysRemaining }} day{{ $trialDaysRemaining === 1 ? '' : 's' }} remaining in {{ $paidSignupTrialActive ? 'launch trial' : 'trial' }}</p>
                    @endif
                </div>
                <div class="border-t border-white/15 pt-4">
                    <p class="text-xs font-bold uppercase tracking-[0.16em] text-blue-100">Next invoice amount</p>
                    <div class="mt-2 flex items-center gap-2">
                        <svg class="h-5 w-5 text-blue-100" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 7h18M5 11h14M6 17h4m-6 3h16a1 1 0 0 0 1-1V5a1 1 0 0 0-1-1H4a1 1 0 0 0-1 1v14a1 1 0 0 0 1 1Z" />
                        </svg>
                        <p class="text-xl font-bold">{{ $nextInvoiceAmountLabel }}</p>
                    </div>
                </div>
            </div>
        </div>

        @if($subscriptionStatus === 'cancelling' && $gym->stripe_subscription_id && $platformBillingEnabled && $canManageBilling)
            <div class="mt-5 flex flex-col gap-3 rounded-xl bg-amber-300/15 p-4 text-amber-50 ring-1 ring-amber-200/30 sm:flex-row sm:items-center sm:justify-between">
                <p class="text-sm font-medium">Your subscription is scheduled to cancel at the end of the current billing period.</p>
                <form action="{{ route('settings.billing.resume-subscription') }}" method="POST">
                    @csrf
                    <button type="submit" class="rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-800 hover:bg-blue-50">Resume subscription</button>
                </form>
            </div>
        @elseif(in_array($subscriptionStatus, ['active', 'past_due'], true) && $gym->stripe_subscription_id && $platformBillingEnabled && $canManageBilling)
            <div class="mt-5 flex flex-col gap-3 rounded-xl bg-white/10 p-4 text-blue-50 ring-1 ring-white/15 sm:flex-row sm:items-center sm:justify-between">
                <p class="text-sm font-medium">Cancellation is available at the end of the current billing period.</p>
                <form action="{{ route('settings.billing.cancel-subscription') }}" method="POST" data-confirm="Are you sure you want to cancel your subscription? You will retain access until the end of your current billing period.">
                    @csrf
                    <button type="submit" class="rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-800 hover:bg-blue-50">Cancel subscription</button>
                </form>
            </div>
        @endif
    </section>

    @if($trialExpired)
        <section class="rounded-2xl border border-amber-200 bg-amber-50 p-5 text-amber-900 shadow-sm dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-100">
            <p class="text-xs font-bold uppercase tracking-[0.16em] text-amber-700 dark:text-amber-300">Action Required</p>
            <h3 class="mt-2 text-lg font-bold">No active paid plan</h3>
            <p class="mt-1 text-sm">
                Your 1-month trial ended on {{ $gym->trial_ends_at ? $gym->trial_ends_at->format('M j, Y') : 'the scheduled end date' }}.
                Please switch to a paid plan to continue.
            </p>
        </section>
    @endif

    <section id="available-plans" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h3 class="text-lg font-bold text-slate-950 dark:text-white">Choose your plan</h3>
                <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Pick the plan that best matches your gym's growth.</p>
            </div>
            <div class="inline-flex items-center rounded-full border border-slate-200 bg-white p-1 text-xs font-bold shadow-sm dark:border-slate-700 dark:bg-slate-950" data-billing-period-toggle data-billing-period-initial="{{ $gymBillingPeriod }}">
                <button type="button" data-billing-toggle="monthly" class="rounded-full bg-blue-600 px-4 py-2 text-white">{{ $monthlyLabel }}</button>
                <button type="button" data-billing-toggle="yearly" class="rounded-full px-4 py-2 text-slate-600 dark:text-slate-300">{{ $yearlyLabel }}</button>
            </div>
        </div>

        @if(!$platformBillingEnabled)
            <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-700 dark:border-amber-700 dark:bg-amber-900/20 dark:text-amber-300">
                Platform subscription payments are not enabled yet. Plan actions are disabled.
            </div>
        @endif

        <div class="mt-5 grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-6">
            @forelse($packages as $p)
                @php
                    $isCurrent = $pkg && (int) $pkg->id === (int) $p->id;
                    $planDetails = $resolvePlanDetails((int) $p->id);
                    $planFeatureRows = collect(data_get($planDetails, 'features', []))
                        ->filter(fn ($feature) => (bool) data_get($feature, 'enabled', false))
                        ->values();
                    $planLimitRows = collect(data_get($planDetails, 'limits', []));
                    $planKioskLimit = data_get($planLimitRows->first(fn ($limit) => (string) data_get($limit, 'key') === 'kiosk_licenses'), 'value');
                    $visibleFeatureRows = $planFeatureRows->reject(fn ($feature) => (string) data_get($feature, 'key') === 'kiosks_enabled')->values();

                    $isTrialPackage = strtolower((string) ($p->code ?? '')) === 'trial';
                    $trialCheckoutEligible = $isTrialPackage
                        && !$gym->stripe_subscription_id
                        && $gym->trial_ends_at === null
                        && !in_array($subscriptionStatus, ['trial', 'active_trial'], true)
                        && empty(data_get($gym->settings, 'billing.trial_used_at'));
                    $canSubscribe = $platformBillingEnabled
                        && !empty($p->stripe_price_id)
                        && !$isCurrent
                        && (!$isTrialPackage || $trialCheckoutEligible)
                        && $canManageBilling;
                    $planPeriod = (string) ($p->billing_period ?? 'monthly');
                    $planPeriodLabel = str_starts_with($planPeriod, 'month') ? 'mo' : $planPeriod;
                    $isPopular = strtolower((string) ($p->code ?? '')) === 'growth';
                    $planPricing = $p instanceof \App\Models\GymPackage
                        ? $p->priceFor($billingCurrency)
                        : ['currency' => (string) ($p->currency ?? ''), 'price' => (float) ($p->price ?? 0)];
                    $planPriceLabel = $isTrialPackage && $trialPriceLabelText !== ''
                        ? $trialPriceLabelText
                        : $formatBillingMoney($planPricing['price'], $planPricing['currency']);

                    // Annual variant from the admin package config. Null when
                    // the admin has not set an annual price for this package.
                    $annualPricing = (! $isTrialPackage && $p instanceof \App\Models\GymPackage)
                        ? $p->priceForPeriod($billingCurrency, 'yearly')
                        : null;
                    $hasAnnual = $annualPricing !== null;
                    $annualPriceLabel = $hasAnnual ? $formatBillingMoney($annualPricing['price'], $annualPricing['currency']) : '';
                    $annualHasStripePrice = $hasAnnual && ($annualPricing['stripe_price_id'] ?? '') !== '';
                    $annualIsBasePeriod = strtolower((string) ($p->billing_period ?? 'monthly')) === 'yearly';
                    $canSubscribeAnnual = $platformBillingEnabled
                        && $annualHasStripePrice
                        && ! $isTrialPackage
                        && $canManageBilling;
                @endphp

                <div class="flex min-h-[330px] flex-col rounded-xl border p-4 transition {{ $isCurrent ? 'border-blue-500 bg-blue-50/30 shadow-[0_0_0_1px_rgba(37,99,235,0.1)] dark:bg-blue-950/20' : 'border-slate-200 bg-white hover:border-blue-200 dark:border-slate-700 dark:bg-slate-950 dark:hover:border-blue-800' }}">
                    <div class="flex items-start justify-between gap-2">
                        <h4 class="font-bold text-slate-950 dark:text-white">{{ $p->name }}</h4>
                        @if($isCurrent)
                            <span class="rounded-full bg-blue-100 px-2 py-1 text-[10px] font-bold text-blue-700 dark:bg-blue-900/40 dark:text-blue-200">Current Plan</span>
                        @elseif($isPopular)
                            <span class="rounded-full bg-emerald-100 px-2 py-1 text-[10px] font-bold text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-200">Most Popular</span>
                        @endif
                    </div>
                    <div class="mt-5">
                        <span class="text-2xl font-black text-slate-950 dark:text-white"
                            data-plan-price
                            data-monthly="{{ $planPriceLabel }}"
                            data-yearly="{{ $hasAnnual ? $annualPriceLabel : '—' }}">{{ $planPriceLabel }}</span>
                        <span class="text-xs font-semibold text-slate-500 dark:text-slate-400"
                            data-plan-period
                            data-monthly="/{{ $planPeriodLabel }}"
                            data-yearly="{{ $hasAnnual ? '/yr' : '' }}">/{{ $planPeriodLabel }}</span>
                    </div>
                    <div class="mt-5 flex-1 space-y-3 text-sm">
                        @if(!is_null($planKioskLimit))
                            <div class="flex items-start gap-2 text-slate-700 dark:text-slate-300">
                                <span class="mt-0.5 text-emerald-500">&check;</span>
                                <span><span class="font-semibold">Kiosks</span><br><span class="text-xs text-slate-500 dark:text-slate-400">{{ $formatKioskCount($planKioskLimit) }} included</span></span>
                            </div>
                        @endif
                        @foreach($visibleFeatureRows->take(4) as $feature)
                            <div class="flex items-start gap-2 text-slate-700 dark:text-slate-300">
                                <span class="mt-0.5 text-emerald-500">&check;</span>
                                <span>{{ data_get($feature, 'label') }}</span>
                            </div>
                        @endforeach
                        @if($visibleFeatureRows->count() > 4)
                            <p class="text-xs font-semibold text-blue-700 dark:text-blue-300">+{{ $visibleFeatureRows->count() - 4 }} more included capabilities</p>
                        @endif
                    </div>

                    @if($isCurrent)
                        <button class="mt-5 w-full rounded-lg bg-blue-50 px-4 py-2.5 text-sm font-bold text-blue-700 dark:bg-blue-950 dark:text-blue-200" data-current-plan-button disabled>Current Plan</button>
                        @if($canSubscribeAnnual && ! $annualIsBasePeriod && ! str_starts_with($currentPlanPeriod, 'year') && $gymBillingPeriod !== 'yearly')
                            {{-- Same package, annual billing: shown only on the Yearly view. --}}
                            <form action="{{ route('settings.billing.checkout', absolute: false) }}" method="POST" class="mt-2 hidden" data-annual-switch-form>
                                @csrf
                                <input type="hidden" name="package_id" value="{{ $p->id }}">
                                <input type="hidden" name="billing_period" value="yearly">
                                <button type="submit" class="w-full rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-bold text-white transition hover:bg-blue-700">Switch to annual billing</button>
                            </form>
                        @endif
                    @elseif($canSubscribe)
                        <form action="{{ route('settings.billing.checkout', absolute: false) }}" method="POST" class="mt-5">
                            @csrf
                            <input type="hidden" name="package_id" value="{{ $p->id }}">
                            <input type="hidden" name="billing_period" value="{{ $gymBillingPeriod }}" data-billing-period-input>
                            <button type="submit"
                                class="w-full rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-bold text-white transition hover:bg-blue-700 disabled:cursor-not-allowed disabled:bg-slate-200 disabled:text-slate-500 dark:disabled:bg-slate-800 dark:disabled:text-slate-400"
                                data-plan-subscribe
                                data-yearly-ok="{{ $canSubscribeAnnual ? '1' : '0' }}"
                                data-label="{{ $isTrialPackage ? ('Start trial' . $trialPriceLabelParen) : 'Upgrade' }}">{{ $isTrialPackage ? ('Start trial' . $trialPriceLabelParen) : 'Upgrade' }}</button>
                        </form>
                    @else
                        <button class="mt-5 w-full rounded-lg bg-slate-100 px-4 py-2.5 text-sm font-bold text-slate-500 dark:bg-slate-800 dark:text-slate-400" disabled>
                            @if(!$canManageBilling)
                                Gym owner required
                            @elseif(!$platformBillingEnabled)
                                Billing unavailable
                            @elseif(empty($p->stripe_price_id))
                                Price not configured
                            @else
                                Unavailable
                            @endif
                        </button>
                    @endif
                </div>
            @empty
                <div class="rounded-xl border border-dashed border-slate-300 p-6 text-sm text-slate-500 dark:border-slate-700 dark:text-slate-400 md:col-span-2 xl:col-span-3 2xl:col-span-6">
                    No available plans were returned.
                </div>
            @endforelse
        </div>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900">
        <h3 class="text-lg font-bold text-slate-950 dark:text-white">Kiosks</h3>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Add or remove kiosks from your package.</p>
        <div class="mt-5 grid gap-4 rounded-xl border border-blue-100 bg-blue-50/40 p-4 dark:border-blue-900/40 dark:bg-blue-950/20 lg:grid-cols-[1fr_1fr_1.35fr]">
            <div class="flex items-center gap-3 border-b border-blue-100 pb-4 dark:border-blue-900/40 lg:border-b-0 lg:border-r lg:pb-0 lg:pr-4">
                <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-200">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 3h8a1 1 0 0 1 1 1v16a1 1 0 0 1-1 1H8a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1Zm3 15h2" />
                    </svg>
                </div>
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-slate-500 dark:text-slate-400">Included in {{ $pkg ? $pkg->name : 'current' }} plan</p>
                    <p class="mt-1 text-sm font-bold text-slate-950 dark:text-white">{{ $formatKioskCount($includedKioskLimit) }}</p>
                </div>
            </div>
            <div class="border-b border-blue-100 pb-4 dark:border-blue-900/40 lg:border-b-0 lg:border-r lg:pb-0 lg:pr-4">
                <p class="text-xs font-bold uppercase tracking-wide text-slate-500 dark:text-slate-400">Currently used</p>
                <p class="mt-2 text-sm font-bold text-slate-950 dark:text-white">{{ $formatKioskCount($usedKiosks) }}</p>
            </div>
            <div>
                <p class="text-xs font-bold uppercase tracking-wide text-slate-500 dark:text-slate-400">Add more kiosks</p>
                <div class="mt-2 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p class="text-sm font-bold text-slate-950 dark:text-white">{{ data_get($extraKioskAddon, 'price_label', $formatBillingMoney(26).'/month/kiosk') }}</p>
                        @if($activeExtraKioskQuantity > 0)
                            <p class="mt-1 text-xs font-semibold text-emerald-700 dark:text-emerald-300">{{ $activeExtraKioskQuantity }} active extra {{ $activeExtraKioskQuantity === 1 ? 'kiosk' : 'kiosks' }}. {{ is_null($totalKioskLimit) ? 'Unlimited' : (int) $totalKioskLimit }} total kiosks available.</p>
                        @endif
                    </div>
                    <form action="{{ $extraKioskActive ? data_get($extraKioskAddon, 'update_url', route('settings.billing.addons.update', \App\Services\PackageAddonConfigService::EXTRA_KIOSK)) : data_get($extraKioskAddon, 'enable_url', route('settings.billing.addons.enable', \App\Services\PackageAddonConfigService::EXTRA_KIOSK)) }}" method="POST" class="flex items-center gap-2">
                        @csrf
                        @if($extraKioskActive)
                            @method('PATCH')
                        @endif
                        <div class="inline-flex h-10 items-center rounded-lg border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-950" data-quantity-stepper>
                            <button type="button" class="h-10 w-9 text-slate-500 hover:text-slate-900 dark:hover:text-white" data-step="-1" @disabled(!$extraKioskCanChange)>-</button>
                            <input type="number" name="quantity" min="1" @if($extraKioskLowerOnly) max="{{ $extraKioskQuantity }}" @endif step="1" value="{{ $extraKioskQuantity }}" class="h-10 w-12 border-0 bg-transparent p-0 text-center text-sm font-bold text-slate-950 focus:ring-0 dark:text-white" @disabled(!$extraKioskCanChange)>
                            <button type="button" class="h-10 w-9 text-slate-500 hover:text-slate-900 dark:hover:text-white" data-step="1" @disabled(!$extraKioskCanChange)>+</button>
                        </div>
                        <button type="submit" class="rounded-lg border border-blue-600 px-4 py-2 text-sm font-bold text-blue-700 hover:bg-blue-50 disabled:border-slate-200 disabled:text-slate-400 dark:border-blue-500 dark:text-blue-200 dark:hover:bg-blue-950/40" @disabled(!$extraKioskCanChange)>{{ $extraKioskActive ? 'Update' : 'Add' }}</button>
                    </form>
                </div>
            </div>
        </div>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900">
        <h3 class="text-lg font-bold text-slate-950 dark:text-white">Add-ons</h3>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Enhance your plan with powerful add-ons.</p>
        @if($packageAddonRows->isEmpty())
            <div class="mt-5 rounded-xl border border-dashed border-slate-300 p-5 text-sm text-slate-500 dark:border-slate-700 dark:text-slate-400">No package add-ons are available for your current package.</div>
        @else
            <div class="mt-5 grid gap-4 lg:grid-cols-2">
                @foreach($packageAddonRows as $addon)
                    @php
                        $addonKey = (string) data_get($addon, 'key');
                        $isIncluded = (bool) data_get($addon, 'included', false);
                        $isActive = (bool) data_get($addon, 'active', false);
                        $isConfigured = (bool) data_get($addon, 'configured', false);
                        $isQuantityBased = (bool) data_get($addon, 'quantity_based', false);
                        $quantity = max(1, (int) data_get($addon, 'quantity', 1));
                        // Active but no longer sold on this plan (switched off in the
                        // catalogue, or the plan cannot buy it). The server refuses
                        // anything but a lower quantity, so only offer that.
                        $isLowerOnly = $isActive && !$isIncluded && !(bool) data_get($addon, 'eligible', false);
                        // Lowering keeps the price the gym bought at, so it needs no catalogue price.
                        $canChangeAddon = $platformBillingEnabled && $canManageBilling && !$isIncluded
                            && ($isLowerOnly ? ($isQuantityBased && $quantity > 1) : $isConfigured);
                        // disable() removes the stored Stripe item, so it needs no
                        // price and no eligibility. A gym must always be able to stop paying.
                        $canDisableAddon = $platformBillingEnabled && $canManageBilling;
                    @endphp
                    <div class="rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                        <div class="flex items-start gap-3">
                            <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-blue-50 text-blue-600 dark:bg-blue-950 dark:text-blue-200">
                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 7h.01M17 7h.01M7 17h.01M17 17h.01M5 3h4a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Zm10 0h4a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2ZM5 13h4a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2Zm10 0h4a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-4a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2Z" />
                                </svg>
                            </div>
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <h4 class="font-bold text-slate-950 dark:text-white">{{ data_get($addon, 'title') }}</h4>
                                    @if($isIncluded)
                                        <span class="rounded-full bg-emerald-100 px-2 py-1 text-xs font-bold text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300">Included</span>
                                    @elseif($isActive)
                                        <span class="rounded-full bg-blue-100 px-2 py-1 text-xs font-bold text-blue-700 dark:bg-blue-900/30 dark:text-blue-200">Active</span>
                                    @endif
                                </div>
                                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ data_get($addon, 'description') }}</p>
                                <p class="mt-3 text-sm text-slate-600 dark:text-slate-300">Included: <span class="font-bold text-slate-950 dark:text-white">{{ $isIncluded ? 'Yes' : ($isActive ? ($quantity . ' unit') : 'No') }}</span></p>
                                <p class="mt-1 text-sm font-bold text-slate-950 dark:text-white">{{ $isIncluded ? 'Included in your package' : data_get($addon, 'price_label') }}</p>
                                @if($isLowerOnly)
                                    <p class="mt-2 text-xs font-semibold text-amber-700 dark:text-amber-300">{{ $canChangeAddon ? 'This add-on is no longer sold on your plan. You can lower the number or turn it off.' : 'This add-on is no longer sold on your plan. You can keep it or turn it off.' }}</p>
                                @elseif(!$isIncluded && !$isConfigured)
                                    <p class="mt-2 text-xs font-semibold text-amber-700 dark:text-amber-300">Stripe price not configured</p>
                                @endif

                                @if(!$isIncluded && (!$isLowerOnly || $canChangeAddon))
                                    <form action="{{ $isActive ? data_get($addon, 'update_url') : data_get($addon, 'enable_url') }}" method="POST" class="mt-4 flex flex-wrap items-center justify-end gap-2">
                                        @csrf
                                        @if($isActive)
                                            @method('PATCH')
                                        @endif
                                        @if($isQuantityBased)
                                            <div class="inline-flex h-10 items-center rounded-lg border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-950" data-quantity-stepper>
                                                <button type="button" class="h-10 w-9 text-slate-500 hover:text-slate-900 dark:hover:text-white" data-step="-1" @disabled(!$canChangeAddon)>-</button>
                                                <input type="number" name="quantity" min="1" @if($isLowerOnly) max="{{ $quantity }}" @endif step="1" value="{{ $quantity }}" class="h-10 w-12 border-0 bg-transparent p-0 text-center text-sm font-bold text-slate-950 focus:ring-0 dark:text-white" @disabled(!$canChangeAddon)>
                                                <button type="button" class="h-10 w-9 text-slate-500 hover:text-slate-900 dark:hover:text-white" data-step="1" @disabled(!$canChangeAddon)>+</button>
                                            </div>
                                        @endif
                                        <button type="submit" class="rounded-lg border border-blue-600 px-5 py-2 text-sm font-bold text-blue-700 hover:bg-blue-50 disabled:border-slate-200 disabled:text-slate-400 dark:border-blue-500 dark:text-blue-200 dark:hover:bg-blue-950/40" @disabled(!$canChangeAddon)>{{ $isActive ? 'Update' : 'Add' }}</button>
                                    </form>
                                @endif
                                @if($isActive)
                                    <form action="{{ data_get($addon, 'disable_url') }}" method="POST" class="mt-2 text-right">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="text-xs font-bold text-slate-500 hover:text-rose-600 disabled:text-slate-400" @disabled(!$canDisableAddon)>Disable add-on</button>
                                    </form>
                                @endif
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900">
        <h3 class="text-lg font-bold text-slate-950 dark:text-white">Usage &amp; limits</h3>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Track your usage in real time and catch upgrade pressure early.</p>
        @if($usageMetrics->isEmpty())
            <div class="mt-5 rounded-xl border border-dashed border-slate-300 p-5 text-sm text-slate-500 dark:border-slate-700 dark:text-slate-400">Usage data will appear after an active package is assigned.</div>
        @else
            <div class="mt-5 grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                @foreach($usageMetrics as $metric)
                    @php
                        $percentage = data_get($metric, 'percentage');
                        $status = (string) data_get($metric, 'status', 'green');
                        $barClass = $status === 'red' ? 'bg-rose-500' : ($status === 'amber' ? 'bg-amber-400' : 'bg-blue-600');
                        $usedValue = (int) data_get($metric, 'used', 0);
                        $limitValue = data_get($metric, 'limit');
                        $displayLimit = is_null($limitValue) ? 'Unlimited' : (string) $limitValue;
                    @endphp
                    <div class="rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                        <div class="flex items-start gap-3">
                            <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-blue-50 text-blue-600 dark:bg-blue-950 dark:text-blue-200">
                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6l4 2m5-2a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                                </svg>
                            </div>
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center justify-between gap-3">
                                    <p class="text-sm font-bold text-slate-950 dark:text-white">{{ data_get($metric, 'label') }}</p>
                                    @if(!is_null($percentage))
                                        <span class="text-xs font-bold text-slate-500 dark:text-slate-400">{{ $percentage }}%</span>
                                    @endif
                                </div>
                                <p class="mt-1 text-xs font-semibold text-slate-500 dark:text-slate-400">{{ $usedValue }} / {{ $displayLimit }} used</p>
                                @if(!is_null($percentage))
                                    <div class="mt-3 h-2 rounded-full bg-slate-200 dark:bg-slate-800">
                                        <div class="h-full rounded-full {{ $barClass }}" style="width: {{ max(0, min(100, (int) $percentage)) }}%"></div>
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h3 class="text-lg font-bold text-slate-950 dark:text-white">Plan comparison</h3>
                <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Compare what you have now vs what each upgrade unlocks.</p>
            </div>
            <div class="inline-flex rounded-xl border border-slate-200 p-1 text-xs font-bold dark:border-slate-700">
                <button type="button" class="rounded-lg bg-blue-50 px-3 py-2 text-blue-700 dark:bg-blue-950 dark:text-blue-200" data-comparison-toggle="features">Features</button>
                <button type="button" class="rounded-lg px-3 py-2 text-slate-600 dark:text-slate-300" data-comparison-toggle="limits">Limits</button>
            </div>
        </div>

        @if($comparisonPlans->isEmpty())
            <div class="mt-5 rounded-xl border border-dashed border-slate-300 p-5 text-sm text-slate-500 dark:border-slate-700 dark:text-slate-400">No alternative plans are available to compare right now.</div>
        @else
            <div id="comparison-features" class="mt-5 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="border-b border-slate-200 text-left dark:border-slate-700">
                            <th class="py-3 pr-4 text-xs font-bold uppercase tracking-wide text-slate-500">Feature</th>
                            <th class="px-4 py-3 text-xs font-bold uppercase tracking-wide text-slate-500">{{ $pkg ? $pkg->name : 'Current' }} <span class="text-blue-600">(Current)</span></th>
                            @foreach($comparisonPlans as $plan)
                                <th class="px-4 py-3 text-xs font-bold uppercase tracking-wide text-slate-500">{{ $plan->name }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($comparisonFeatureRows as $row)
                            @php
                                $featureKey = (string) data_get($row, 'key');
                                $featureLabel = (string) data_get($row, 'label');
                                $currentEnabled = collect(data_get($effectiveCurrentPlanDetails, 'features', []))
                                    ->first(fn ($feature) => (string) data_get($feature, 'key') === $featureKey && (bool) data_get($feature, 'enabled', false));
                            @endphp
                            <tr class="border-b border-slate-100 dark:border-slate-800">
                                <td class="py-3 pr-4 font-medium text-slate-700 dark:text-slate-300">{{ $featureLabel }}</td>
                                <td class="px-4 py-3">
                                    @if($currentEnabled)
                                        <span class="font-bold text-emerald-600 dark:text-emerald-400">&check; Included</span>
                                    @else
                                        <span class="text-slate-400">&mdash;</span>
                                    @endif
                                </td>
                                @foreach($comparisonPlans as $plan)
                                    @php
                                        $planDetails = $resolvePlanDetails((int) $plan->id);
                                        $planEnabled = collect(data_get($planDetails, 'features', []))
                                            ->first(fn ($feature) => (string) data_get($feature, 'key') === $featureKey && (bool) data_get($feature, 'enabled', false));
                                    @endphp
                                    <td class="px-4 py-3">
                                        @if($planEnabled)
                                            <span class="font-bold text-emerald-600 dark:text-emerald-400">&check; Included</span>
                                        @else
                                            <span class="text-slate-400">&mdash;</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="mt-3 flex gap-5 text-xs font-semibold text-slate-500 dark:text-slate-400">
                    <span><span class="text-emerald-600">&check;</span> Included</span>
                    <span>&mdash; Not included</span>
                </div>
            </div>

            <div id="comparison-limits" class="mt-5 hidden overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="border-b border-slate-200 text-left dark:border-slate-700">
                            <th class="py-3 pr-4 text-xs font-bold uppercase tracking-wide text-slate-500">Limit</th>
                            <th class="px-4 py-3 text-xs font-bold uppercase tracking-wide text-slate-500">{{ $pkg ? $pkg->name : 'Current' }} <span class="text-blue-600">(Current)</span></th>
                            @foreach($comparisonPlans as $plan)
                                <th class="px-4 py-3 text-xs font-bold uppercase tracking-wide text-slate-500">{{ $plan->name }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($comparisonLimitRows as $row)
                            @php
                                $limitKey = (string) data_get($row, 'key');
                                $limitLabel = (string) data_get($row, 'label');
                                $currentLimitRow = collect(data_get($effectiveCurrentPlanDetails, 'limits', []))
                                    ->first(fn ($limit) => (string) data_get($limit, 'key') === $limitKey);
                            @endphp
                            <tr class="border-b border-slate-100 dark:border-slate-800">
                                <td class="py-3 pr-4 font-medium text-slate-700 dark:text-slate-300">
                                    {{ $limitLabel }}
                                    @if(array_key_exists($limitKey, $tooltipCopy))
                                        <span class="ml-1 inline-flex h-4 w-4 items-center justify-center rounded-full bg-slate-100 text-[10px] font-bold text-slate-500 dark:bg-slate-800" title="{{ $tooltipCopy[$limitKey] }}">i</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 font-bold text-slate-950 dark:text-white">{{ $formatLimitValue(data_get($currentLimitRow, 'value')) }}</td>
                                @foreach($comparisonPlans as $plan)
                                    @php
                                        $planDetails = $resolvePlanDetails((int) $plan->id);
                                        $planLimitRow = collect(data_get($planDetails, 'limits', []))
                                            ->first(fn ($limit) => (string) data_get($limit, 'key') === $limitKey);
                                    @endphp
                                    <td class="px-4 py-3 font-bold text-slate-950 dark:text-white">{{ $formatLimitValue(data_get($planLimitRow, 'value')) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="grid gap-4 xl:grid-cols-3">
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h3 class="text-lg font-bold text-slate-950 dark:text-white">Payment method</h3>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Primary card used for package subscription billing.</p>
                </div>
                @if($platformBillingEnabled && $gym->stripe_customer_id && $canManageBilling)
                    <a href="{{ route('settings.billing.portal') }}" class="text-sm font-bold text-blue-700 hover:text-blue-800 dark:text-blue-300">Edit</a>
                @endif
            </div>
            @if($paymentMethodSummary)
                <div class="mt-5 rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                    <p class="text-sm font-bold text-slate-950 dark:text-white">{{ data_get($paymentMethodSummary, 'brand', 'CARD') }} &bull;&bull;&bull;&bull; {{ data_get($paymentMethodSummary, 'last4', '----') }}</p>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Expires {{ data_get($paymentMethodSummary, 'exp_month', '--') }}/{{ data_get($paymentMethodSummary, 'exp_year', '--') }}</p>
                </div>
            @else
                <div class="mt-5 rounded-xl border border-dashed border-slate-300 p-4 text-sm text-slate-500 dark:border-slate-700 dark:text-slate-400">No payment method on file yet. Add one in the billing portal.</div>
            @endif
        </div>

        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900">
            <h3 class="text-lg font-bold text-slate-950 dark:text-white">Current package detail</h3>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Quick snapshot of limits currently applied to your gym.</p>
            @if($currentPlanLimitRows->isNotEmpty())
                <div class="mt-4 space-y-2">
                    @foreach($currentPlanLimitRows->take(6) as $limit)
                        @php
                            $limitValue = (string) data_get($limit, 'key') === 'kiosk_licenses'
                                ? $totalKioskLimit
                                : data_get($limit, 'value');
                        @endphp
                        <div class="flex items-center justify-between gap-3 border-b border-slate-100 py-2 text-sm last:border-0 dark:border-slate-800">
                            <span class="text-slate-600 dark:text-slate-300">{{ data_get($limit, 'label') }}</span>
                            <span class="font-bold text-slate-950 dark:text-white">{{ $formatLimitValue($limitValue) }}</span>
                        </div>
                    @endforeach
                </div>
            @else
                <div class="mt-5 rounded-xl border border-dashed border-slate-300 p-4 text-sm text-slate-500 dark:border-slate-700 dark:text-slate-400">No active limit rows available for this package.</div>
            @endif
        </div>

        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h3 class="text-lg font-bold text-slate-950 dark:text-white">Recent invoices</h3>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Quick access to recent billing documents.</p>
                </div>
                @if($gym->stripe_customer_id && $platformBillingEnabled)
                    <a href="{{ route('settings.billing.portal') }}" class="text-sm font-bold text-blue-700 hover:text-blue-800 dark:text-blue-300">View all</a>
                @endif
            </div>
            @if($billingRows->isEmpty())
                <div class="mt-5 rounded-xl border border-dashed border-slate-300 p-4 text-sm text-slate-500 dark:border-slate-700 dark:text-slate-400">No invoices found yet for this gym.</div>
            @else
                <div class="mt-4 overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead>
                            <tr class="text-left text-xs font-bold uppercase tracking-wide text-slate-500">
                                <th class="py-2 pr-3">Date</th>
                                <th class="px-3 py-2">Invoice</th>
                                <th class="px-3 py-2">Amount</th>
                                <th class="px-3 py-2">Status</th>
                                <th class="py-2 pl-3">Document</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($billingRows->take(4) as $invoice)
                                @php
                                    $invoiceStatus = (string) data_get($invoice, 'status', 'open');
                                    $statusClass = $invoiceStatus === 'paid'
                                        ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300'
                                        : 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300';
                                    $pdfUrl = (string) data_get($invoice, 'pdf_url', '');
                                    $invoiceCurrency = strtoupper((string) data_get($invoice, 'currency', 'GBP'));
                                @endphp
                                <tr class="border-t border-slate-100 dark:border-slate-800">
                                    <td class="py-3 pr-3 font-semibold text-slate-700 dark:text-slate-200">{{ data_get($invoice, 'date') ? data_get($invoice, 'date')->format('M j, Y') : '&mdash;' }}</td>
                                    <td class="px-3 py-3 text-slate-600 dark:text-slate-300">{{ data_get($invoice, 'description', 'Invoice') }}</td>
                                    <td class="px-3 py-3 font-bold text-slate-950 dark:text-white">{{ \App\Support\Billing\PlatformCurrency::format((float) data_get($invoice, 'amount', 0), $invoiceCurrency) }}</td>
                                    <td class="px-3 py-3"><span class="rounded-full px-2 py-1 text-xs font-bold {{ $statusClass }}">{{ ucfirst($invoiceStatus) }}</span></td>
                                    <td class="py-3 pl-3">
                                        @if($pdfUrl !== '')
                                            <a href="{{ $pdfUrl }}" target="_blank" rel="noopener" class="font-bold text-blue-700 hover:text-blue-800 dark:text-blue-300">Download PDF</a>
                                        @else
                                            <span class="text-slate-400">&mdash;</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>
</div>

<script @cspNonce>
    window.__billingComparisonToggle = function (type) {
        const features = document.getElementById('comparison-features')
        const limits = document.getElementById('comparison-limits')

        if (!features || !limits) {
            return
        }

        if (type === 'limits') {
            limits.classList.remove('hidden')
            features.classList.add('hidden')
            return
        }

        features.classList.remove('hidden')
        limits.classList.add('hidden')
    }

    document.querySelectorAll('[data-comparison-toggle]').forEach((button) => {
        button.addEventListener('click', () => window.__billingComparisonToggle(button.dataset.comparisonToggle))
    })

    // Monthly / Yearly plan switch: swap every card to the prices configured
    // in Admin > Packages and point checkout at the matching billing period.
    ;(() => {
        const toggleButtons = document.querySelectorAll('[data-billing-toggle]')
        if (!toggleButtons.length) {
            return
        }

        const ACTIVE = 'rounded-full bg-blue-600 px-4 py-2 text-white'
        const INACTIVE = 'rounded-full px-4 py-2 text-slate-600 dark:text-slate-300'

        const setPeriod = (period) => {
            toggleButtons.forEach((button) => {
                button.className = button.dataset.billingToggle === period ? ACTIVE : INACTIVE
            })

            document.querySelectorAll('[data-plan-price], [data-plan-period]').forEach((el) => {
                el.textContent = period === 'yearly' ? (el.dataset.yearly ?? '') : (el.dataset.monthly ?? '')
            })

            document.querySelectorAll('[data-billing-period-input]').forEach((input) => {
                input.value = period
            })

            document.querySelectorAll('[data-plan-subscribe]').forEach((button) => {
                const yearlyBlocked = period === 'yearly' && button.dataset.yearlyOk !== '1'
                button.disabled = yearlyBlocked
                button.textContent = yearlyBlocked ? 'Annual price not set' : button.dataset.label
            })

            document.querySelectorAll('[data-annual-switch-form]').forEach((form) => {
                form.classList.toggle('hidden', period !== 'yearly')
            })
        }

        toggleButtons.forEach((button) => {
            button.addEventListener('click', () => setPeriod(button.dataset.billingToggle))
        })

        // A gym billed yearly starts on the Yearly view.
        if (document.querySelector('[data-billing-period-toggle]')?.dataset.billingPeriodInitial === 'yearly') {
            setPeriod('yearly')
        }
    })()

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
@endsection
