@php
    $signups = app(\App\Services\SignupAvailabilityService::class);
    $comparisonRows = collect($featureGroups)->flatten(1)->values()->all();
    $comparisonKeys = array_column($comparisonRows, 'key');
    $pricingPayload = [
        'copy' => [
            'eyebrow' => __('pricing-page.pricing'),
            'hero' => __('pricing-page.design.hero'),
            'description' => __('pricing-page.design.description'),
            'startTrial' => __('pricing-page.start_trial'),
            'contact' => __('pricing-page.talk_to_sales'),
            'popular' => __('pricing-page.most_popular'),
            'monthly' => __('pricing-page.billing.monthly'),
            'annual' => __('pricing-page.billing.annual'),
            'monthlyCadence' => __('pricing-page.billing.monthly_cadence'),
            'annualCadence' => __('pricing-page.billing.annual_cadence'),
            'viewMonthly' => __('pricing-page.design.view_monthly'),
            'pricesIn' => __('pricing-page.billing.prices_in'),
            'currency' => __('pricing-page.billing.currency'),
            'currencyError' => __('pricing-page.billing.currency_error'),
            'saving' => $annualSavingLabel,
            'custom' => __('pricing-page.custom'),
            'included' => __('pricing-page.included'),
            'notIncluded' => __('pricing-page.not_included'),
            'assurances' => [__('pricing-page.trial.eyebrow'), __('pricing-page.plan_footer'), __('pricing-page.bullets.uk_support')],
            'compareEyebrow' => __('pricing-page.design.compare'),
            'compareHeading' => __('pricing-page.design.compare_heading'),
            'compareHint' => __('pricing-page.comparison.hint'),
            'feature' => __('pricing-page.comparison.feature'),
            'faqEyebrow' => __('pricing-page.faq.eyebrow'),
            'faqHeading' => __('pricing-page.design.faq_heading'),
            'faqDescription' => __('pricing-page.design.faq_description'),
            'addonsEyebrow' => __('pricing-page.addons.section_eyebrow'),
            'addonsHeading' => __('pricing-page.addons.section_heading'),
            'addonsDescription' => __('pricing-page.addons.section_description'),
            'trialEyebrow' => __('pricing-page.trial.eyebrow'),
            'trialHeading' => __('pricing-page.design.trial_heading'),
            'trialDescription' => __('pricing-page.trial.description', ['price' => $trialCommitmentLabel]),
            'featuresLink' => __('pricing-page.design.features_link'),
        ],
        'plans' => array_map(static function (array $plan) use ($formatPlanPrice, $pricingCurrency, $signupUrlForPlan, $contactLocalizedUrl, $comparisonKeys): array {
            $monthly = (float) ($plan['price_amount'] ?? $plan['price'] ?? 0);
            return [
                'id' => (string) ($plan['id'] ?? $plan['name']),
                'name' => $plan['name'],
                'summary' => $plan['summary'],
                'monthly' => $formatPlanPrice($monthly),
                'annual' => isset($plan['annual_amount']) ? $formatPlanPrice($plan['annual_amount']) : null,
                'symbol' => \App\Support\Billing\PlatformCurrency::symbol($plan['price_currency'] ?? $pricingCurrency),
                'popular' => (bool) $plan['popular'],
                'custom' => $monthly <= 0,
                'features' => array_map(
                    static fn ($value) => $value instanceof \Illuminate\Support\HtmlString ? strip_tags($value->toHtml()) : $value,
                    array_intersect_key($plan['features'], array_flip($comparisonKeys))
                ),
                'bullets' => $plan['bullets'],
                'signupUrl' => $monthly > 0 ? $signupUrlForPlan($plan) : $contactLocalizedUrl,
            ];
        }, $plans),
        'rows' => $comparisonRows,
        'faqs' => $faqs,
        'addons' => array_map(static fn (array $addon): array => [
            'key' => (string) ($addon['key'] ?? ''),
            'category' => (string) ($addon['category'] ?? ''),
            'title' => (string) ($addon['title'] ?? ''),
            'price' => (string) ($addon['price'] ?? ''),
            'priceYearly' => isset($addon['price_yearly']) ? (string) $addon['price_yearly'] : null,
            'copy' => (string) ($addon['copy'] ?? ''),
            'badge' => (string) ($addon['badge'] ?? ''),
            'note' => (string) ($addon['note'] ?? ''),
            'featured' => (bool) ($addon['featured'] ?? false),
            'cta' => (string) ($addon['cta'] ?? ''),
            'bullets' => array_map('strval', (array) ($addon['bullets'] ?? [])),
        ], $addons),
        'signup' => ['open' => $signups->isOpen(), 'closedMessage' => $signups->closedMessage()],
        'urls' => ['signup' => route('register'), 'contact' => $contactLocalizedUrl, 'features' => $featuresLocalizedUrl],
        // array_values keeps this a JSON array. PlatformCurrency::options() is
        // keyed by code and array_map preserves those keys, so without it the
        // payload carries an object, which has no .length and no .map — the
        // switcher then renders nothing at all.
        'currencies' => array_values(array_map(static fn (array $option): array => [
            ...$option,
            'selected' => $option['code'] === $pricingCurrency,
            'url' => route('pricing.localized', ['locale' => $currentLocaleSegment, 'currency' => $option['code']]),
        ], $pricingCurrencyOptions)),
    ];
@endphp
<script id="marketing-pricing-props" type="application/json" @cspNonce>{!! json_encode($pricingPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
