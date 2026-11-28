@php
    $activeNav = 'pricing';
    $localeResolver = app(\App\Services\LocaleResolver::class);
    $currentLocaleSegment = $localeResolver->toUrlSegment(app()->getLocale());
    $fallbackLocaleSegment = $localeResolver->toUrlSegment((string) config('localization.fallback_locale', 'en'));
    $homeLocalizedUrl = route('home.localized', ['locale' => $currentLocaleSegment]);
    $solutionsLocalizedUrl = route('solutions.localized', ['locale' => $currentLocaleSegment]);
    $featuresLocalizedUrl = route('features.localized', ['locale' => $currentLocaleSegment]);
    $pricingLocalizedUrl = route('pricing.localized', ['locale' => $currentLocaleSegment]);
    $customersLocalizedUrl = route('customers.localized', ['locale' => $currentLocaleSegment]);
    $resourcesLocalizedUrl = route('resources.localized', ['locale' => $currentLocaleSegment]);
    $contactLocalizedUrl = route('contact.localized', ['locale' => $currentLocaleSegment]);
    $privacyLocalizedUrl = route('privacy.localized', ['locale' => $currentLocaleSegment]);
    $termsLocalizedUrl = route('terms.localized', ['locale' => $currentLocaleSegment]);
    $acceptableUseLocalizedUrl = route('acceptable-use.localized', ['locale' => $currentLocaleSegment]);
    $pricingAlternateUrls = [];
    $pricingHeroHeading = __('pricing-page.hero_heading');
    $pricingComparisonHeading = __('pricing-page.comparison.heading');

    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $pricingAlternateUrls[$localeResolver->toHreflang($seoLocale)] = route('pricing.localized', [
            'locale' => $localeResolver->toUrlSegment($seoLocale),
        ]);
    }

    // Prices read in the visitor's platform currency — USD for America, GBP
    // for Britain, EUR for Europe (resolved by the view composer).
    $pricingCurrency = \App\Support\Billing\PlatformCurrency::normalize($pricingCurrency ?? null);
    $pricingCurrencySymbol = \App\Support\Billing\PlatformCurrency::symbol($pricingCurrency);
    $pricingCurrencyOptions = is_array($pricingCurrencyOptions ?? null) ? $pricingCurrencyOptions : \App\Support\Billing\PlatformCurrency::options();
    $formatPricingMoney = static fn (float|int|string $amount, ?string $currency = null): string => \App\Support\Billing\PlatformCurrency::format($amount, $currency ?: $pricingCurrency, true);

    $packageAddonConfig = app(\App\Services\PackageAddonConfigService::class);

    // Each catalogue add-on is priced monthly and yearly, so every label the
    // page prints carries both variants; the billing toggle swaps them.
    $addonLabelPair = static function (string $key, string $monthlyLangKey, string $yearlyLangKey) use ($packageAddonConfig, $pricingCurrency): array {
        $monthlyPrice = $packageAddonConfig->formattedUnitAmountLabel($key, '', $pricingCurrency, 'monthly');
        $yearlyPrice = $packageAddonConfig->formattedUnitAmountLabel($key, '', $pricingCurrency, 'yearly');
        $monthly = __($monthlyLangKey, ['price' => $monthlyPrice]);

        // An add-on without an annual price (e.g. the legacy POS row) keeps
        // its monthly label on both toggle positions.
        $yearly = $yearlyPrice !== '' ? __($yearlyLangKey, ['price' => $yearlyPrice]) : $monthly;

        return [$monthly, $yearly];
    };
    $addonLabelSpan = static function (array $pair): \Illuminate\Support\HtmlString {
        [$monthly, $yearly] = $pair;

        return new \Illuminate\Support\HtmlString(sprintf(
            '<span data-pricing-addon-label data-monthly="%s" data-annual="%s">%s</span>',
            e($monthly),
            e($yearly),
            e($monthly)
        ));
    };

    $extraKioskAddonPair = $addonLabelPair(\App\Services\PackageAddonConfigService::EXTRA_KIOSK, 'pricing-page.addons.kiosk_label', 'pricing-page.addons.kiosk_yearly_label');
    $extraKioskAddonLabel = $addonLabelSpan($extraKioskAddonPair);
    $posAddonPair = $addonLabelPair(\App\Services\PackageAddonConfigService::POS, 'pricing-page.addons.monthly_label', 'pricing-page.addons.yearly_label');
    $posAddonLabel = $addonLabelSpan($posAddonPair);
    $qrAccessAddonPair = $addonLabelPair(\App\Services\PackageAddonConfigService::QR_ACCESS, 'pricing-page.addons.monthly_label', 'pricing-page.addons.yearly_label');
    $qrAccessAddonLabel = $addonLabelSpan($qrAccessAddonPair);
    $fingerprintAccessAddonPair = $addonLabelPair(\App\Services\PackageAddonConfigService::FINGERPRINT_ACCESS, 'pricing-page.addons.monthly_label', 'pricing-page.addons.yearly_label');
    $fingerprintAccessAddonLabel = $addonLabelSpan($fingerprintAccessAddonPair);
    $rfidAccessAddonPair = $addonLabelPair(\App\Services\PackageAddonConfigService::RFID_ACCESS, 'pricing-page.addons.monthly_label', 'pricing-page.addons.yearly_label');
    $rfidAccessAddonLabel = $addonLabelSpan($rfidAccessAddonPair);
    $brandedAppAddonPair = $addonLabelPair(\App\Services\PackageAddonConfigService::BRANDED_APP, 'pricing-page.addons.mobile_label', 'pricing-page.addons.mobile_yearly_label');
    $brandedAppAddonLabel = $addonLabelSpan($brandedAppAddonPair);
    $telephoneAppAddonPrice = $packageAddonConfig->formattedUnitAmountLabel(\App\Services\PackageAddonConfigService::TELEPHONE_APP, '', $pricingCurrency, 'monthly');
    $telephoneAppAddonYearlyPrice = $packageAddonConfig->formattedUnitAmountLabel(\App\Services\PackageAddonConfigService::TELEPHONE_APP, '', $pricingCurrency, 'yearly');
    // API access is a PRO plan feature rather than a catalogue add-on, so it
    // has no PackageAddonConfigService row to price it from.
    $apiAccessAddonLabel = __('pricing-page.addons.api_addon_label');

    $planKeywords = __('pricing-page.meta.keywords');

    // The plan list below is only used when the gym_packages catalogue is
    // empty. Its amounts are the platform's own list prices in the platform
    // currency, so they carry that currency explicitly — printing the
    // visitor's symbol over them relabels an amount rather than converting it.
    $fallbackPlanCurrency = \App\Support\Billing\PlatformCurrency::DEFAULT;

    $plans = [
        [
            'name' => 'Basic',
            'price' => 68,
            'annual_amount' => round(680 / 12, 2),
            'annual_total' => 680,
            'accent' => 'blue',
            'summary' => __('pricing-page.plans.basic.summary'),
            'popular' => false,
            'features' => [
                'members' => '100',
                'emails' => '500',
                'automations' => false,
                'sms' => false,
                'inbox' => false,
                'website' => false,
                'domain' => false,
                'templates' => false,
                'classes' => '30',
                'trainers' => '3',
                'staff_accounts' => '3',
                'reports' => true,
                'kiosks' => '1',
                'available_kiosks' => __('pricing-page.available_kiosks'),
                'extra_kiosks' => $extraKioskAddonLabel,
                'pos' => $posAddonLabel,
                'access_pin' => true,
                'access_qr' => $qrAccessAddonLabel,
                'access_fingerprint' => $fingerprintAccessAddonLabel,
                'access_rfid' => $rfidAccessAddonLabel,
                'turnstile_integration' => true,
                'mobile' => $brandedAppAddonLabel,
                'support' => true,
                'api' => false,
            ],
            'bullets' => [
                __('pricing-page.bullets.up_to_members', ['count' => '100']),
                __('pricing-page.bullets.self_service_kiosk', ['count' => '1']),
                __('pricing-page.bullets.stripe_billing'),
                __('pricing-page.bullets.pin_included'),
                __('pricing-page.bullets.uk_support'),
            ],
        ],
        [
            'name' => 'Scale',
            'price' => 337,
            'annual_amount' => round(3370 / 12, 2),
            'annual_total' => 3370,
            'accent' => 'violet',
            'summary' => __('pricing-page.plans.scale.summary'),
            'popular' => true,
            'features' => [
                'members' => '1,500',
                'emails' => '5,500',
                'automations' => true,
                'sms' => true,
                'inbox' => true,
                'website' => true,
                'domain' => true,
                'templates' => true,
                'classes' => '250',
                'trainers' => '25',
                'staff_accounts' => '25',
                'reports' => true,
                'kiosks' => '8',
                'available_kiosks' => __('pricing-page.available_kiosks'),
                'extra_kiosks' => $extraKioskAddonLabel,
                'pos' => true,
                'access_pin' => true,
                'access_qr' => true,
                'access_fingerprint' => true,
                'access_rfid' => true,
                'turnstile_integration' => true,
                'mobile' => $brandedAppAddonLabel,
                'support' => true,
                'api' => $apiAccessAddonLabel,
            ],
            'bullets' => [
                __('pricing-page.bullets.up_to_members', ['count' => '1,500']),
                __('pricing-page.bullets.email_sends', ['count' => '5,500']),
                __('pricing-page.bullets.advanced_automations'),
                __('pricing-page.bullets.sms_inbox'),
                __('pricing-page.bullets.kiosks_pos', ['count' => '8']),
                __('pricing-page.bullets.full_access'),
                __('pricing-page.bullets.class_types', ['count' => '250']),
            ],
        ],
        [
            'name' => 'Pro',
            'price' => 567,
            'annual_amount' => round(5670 / 12, 2),
            'annual_total' => 5670,
            'accent' => 'purple',
            'summary' => __('pricing-page.plans.pro.summary'),
            'popular' => false,
            'features' => [
                'members' => '10,000',
                'emails' => '30,000',
                'automations' => true,
                'sms' => true,
                'inbox' => true,
                'website' => true,
                'domain' => true,
                'templates' => true,
                'classes' => __('pricing-page.unlimited'),
                'trainers' => __('pricing-page.unlimited'),
                'staff_accounts' => __('pricing-page.unlimited'),
                'reports' => true,
                'kiosks' => '20',
                'available_kiosks' => __('pricing-page.available_kiosks'),
                'extra_kiosks' => $extraKioskAddonLabel,
                'pos' => true,
                'access_pin' => true,
                'access_qr' => true,
                'access_fingerprint' => true,
                'access_rfid' => true,
                'turnstile_integration' => true,
                'mobile' => $brandedAppAddonLabel,
                'support' => true,
                'api' => true,
            ],
            'bullets' => [
                __('pricing-page.bullets.up_to_members', ['count' => '10,000']),
                __('pricing-page.bullets.email_sends', ['count' => '30,000']),
                __('pricing-page.bullets.unlimited_classes'),
                __('pricing-page.bullets.unlimited_inbox'),
                __('pricing-page.bullets.kiosks_pos', ['count' => '20']),
                __('pricing-page.bullets.api_included'),
                __('pricing-page.bullets.priority_support'),
            ],
        ],
    ];

    $plans = array_map(static function (array $plan) use ($fallbackPlanCurrency): array {
        return [
            ...$plan,
            'price_currency' => $fallbackPlanCurrency,
        ];
    }, $plans);

    $formatPlanPrice = static function (float|int|string|null $amount): string {
        $numeric = is_numeric($amount) ? (float) $amount : 0.0;

        return fmod($numeric, 1.0) === 0.0
            ? number_format($numeric, 0, '.', '')
            : number_format($numeric, 2, '.', '');
    };

    $formatPackageLimit = static function (?int $limit): string {
        return $limit === null ? __('pricing-page.unlimited') : number_format($limit);
    };

    $formatEntitledPackageLimit = static function (bool $included, ?int $limit) use ($formatPackageLimit): bool|string {
        if (! $included || $limit === 0) {
            return false;
        }

        return $formatPackageLimit($limit);
    };

    $addonOrIncluded = static function (bool $included, bool $canBuy, \Illuminate\Support\HtmlString|string $addonLabel): bool|\Illuminate\Support\HtmlString|string {
        if ($included) {
            return true;
        }

        return $canBuy ? $addonLabel : false;
    };

    $fallbackPlansByCode = collect($plans)->mapWithKeys(static function (array $plan): array {
        return [strtolower((string) $plan['name']) => $plan];
    });

    $publicPricingPackages = collect($publicMarketingPackages ?? [])
        ->filter(static fn ($package): bool => $package instanceof \App\Models\GymPackage)
        ->filter(static function (\App\Models\GymPackage $package): bool {
            return (bool) $package->is_active
                && (bool) $package->is_public
                && strtolower(trim((string) $package->code)) !== 'trial';
        })
        ->sortBy(static function (\App\Models\GymPackage $package): string {
            return str_pad((string) ((int) ($package->display_order ?? 0)), 5, '0', STR_PAD_LEFT)
                .'-'.strtolower((string) ($package->name ?? $package->code));
        })
        ->values();

    if ($publicPricingPackages->isNotEmpty()) {
        $plans = $publicPricingPackages->map(static function (\App\Models\GymPackage $package) use (
            $packageAddonConfig,
            $fallbackPlansByCode,
            $formatPlanPrice,
            $pricingCurrency,
            $formatPackageLimit,
            $formatEntitledPackageLimit,
            $addonOrIncluded,
            $extraKioskAddonLabel,
            $posAddonLabel,
            $qrAccessAddonLabel,
            $fingerprintAccessAddonLabel,
            $rfidAccessAddonLabel,
            $brandedAppAddonLabel,
            $apiAccessAddonLabel
        ): array {
            $code = strtolower(trim((string) $package->code));
            $fallback = $fallbackPlansByCode->get($code, []);
            $name = trim((string) $package->name) !== '' ? (string) $package->name : ($fallback['name'] ?? ucfirst($code));
            $packagePricing = $package->priceFor($pricingCurrency);
            $priceAmount = (float) $packagePricing['price'];
            // Annual billing quotes the per-month equivalent of the yearly
            // price an admin configured, and only when that price is in the
            // same currency as the monthly one — otherwise the card would
            // compare a dollar amount against a pound one.
            $annualPricing = $package->annualPriceFor($packagePricing['currency']);
            $annualTotal = $annualPricing !== null
                && $annualPricing['currency'] === $packagePricing['currency']
                && (float) $annualPricing['price'] > 0
                    ? (float) $annualPricing['price']
                    : null;
            $annualAmount = $annualTotal !== null ? round($annualTotal / 12, 2) : null;
            $members = $formatPackageLimit($package->limit('max_members'));
            $emailLimit = $formatPackageLimit($package->limit('monthly_email_limit'));
            $reachIncluded = $package->hasFeature('reach') || $package->hasFeature('reach_enabled');
            $classesIncluded = $package->hasFeature('classes') || $package->hasFeature('classes_enabled');
            $reportsIncluded = $package->hasFeature('reports') || $package->hasFeature('reports_enabled');
            $websiteIncluded = $package->hasFeature('website') || $package->hasFeature('website_enabled');
            $includedKioskLimit = $packageAddonConfig->packageIncludedNonPosKioskLimit($package);
            $kioskDisplay = match (true) {
                $includedKioskLimit === null => __('pricing-page.unlimited'),
                $includedKioskLimit <= 0 => false,
                default => number_format($includedKioskLimit),
            };

            $pinIncluded = (bool) $kioskDisplay || $package->hasFeature('kiosk_pin');

            $apiAccess = match (true) {
                $package->hasFeature('api_access') || $package->hasFeature('api_access_enabled') || $code === 'pro' => true,
                $code === 'scale' => $apiAccessAddonLabel,
                default => false,
            };

            $features = [
                'members' => $members,
                'emails' => $emailLimit,
                'automations' => $reachIncluded,
                'sms' => $reachIncluded,
                'inbox' => $reachIncluded,
                'website' => $websiteIncluded,
                'domain' => $websiteIncluded,
                'templates' => $websiteIncluded,
                'classes' => $formatEntitledPackageLimit($classesIncluded, $package->limit('max_classes')),
                'trainers' => $formatEntitledPackageLimit($classesIncluded, $package->limit('max_trainers')),
                'staff_accounts' => $formatPackageLimit($package->limit('max_staff_seats')),
                'reports' => $reportsIncluded,
                'kiosks' => $kioskDisplay,
                'available_kiosks' => __('pricing-page.available_kiosks'),
                'extra_kiosks' => $packageAddonConfig->packageCanBuyExtraKiosk($package) ? $extraKioskAddonLabel : false,
                'pos' => $addonOrIncluded(
                    $packageAddonConfig->packageIncludesPos($package),
                    $packageAddonConfig->packageCanBuyPos($package),
                    $posAddonLabel
                ),
                'access_pin' => $pinIncluded,
                'access_qr' => $addonOrIncluded(
                    $packageAddonConfig->packageIncludesAccessMethod($package, 'qr'),
                    $packageAddonConfig->packageCanBuyAccessMethod($package, 'qr'),
                    $qrAccessAddonLabel
                ),
                'access_fingerprint' => $addonOrIncluded(
                    $packageAddonConfig->packageIncludesAccessMethod($package, 'fingerprint'),
                    $packageAddonConfig->packageCanBuyAccessMethod($package, 'fingerprint'),
                    $fingerprintAccessAddonLabel
                ),
                'access_rfid' => $addonOrIncluded(
                    $packageAddonConfig->packageIncludesAccessMethod($package, 'rfid'),
                    $packageAddonConfig->packageCanBuyAccessMethod($package, 'rfid'),
                    $rfidAccessAddonLabel
                ),
                'turnstile_integration' => $pinIncluded,
                'mobile' => $packageAddonConfig->packageCanBuyBrandedApp($package) ? $brandedAppAddonLabel : false,
                'support' => true,
                'api' => $apiAccess,
            ];

            $kioskBullet = is_string($kioskDisplay)
                ? __($includedKioskLimit === 1 ? 'pricing-page.bullets.kiosk' : 'pricing-page.bullets.kiosks', ['count' => str_replace("\n", ' ', $kioskDisplay)])
                : null;
            $bullets = array_values(array_filter([
                __('pricing-page.bullets.members', ['count' => $members]),
                __('pricing-page.bullets.emails', ['count' => $emailLimit]),
                $reachIncluded ? __('pricing-page.bullets.reach_included') : __('pricing-page.bullets.transactional_email'),
                $kioskBullet,
            ]));

            // Translate shipped copy while preserving descriptions written by an administrator.
            $description = trim((string) $package->description);
            $summary = $description !== '' ? (string) $package->description : ($fallback['summary'] ?? __('pricing-page.fallback_summary'));
            foreach (['summary', 'catalogue_summary'] as $summaryVariant) {
                $summaryKey = 'pricing-page.plans.'.$code.'.'.$summaryVariant;
                if ($description !== '' && $description === __($summaryKey, [], 'en')) {
                    $summary = __($summaryKey);
                    break;
                }
            }

            return [
                'id' => (string) $package->id,
                'code' => $code,
                'name' => $name,
                'price' => $formatPlanPrice($priceAmount),
                'price_amount' => $priceAmount,
                'price_currency' => (string) $packagePricing['currency'],
                'annual_amount' => $annualAmount,
                'annual_total' => $annualTotal,
                'accent' => $fallback['accent'] ?? 'blue',
                'summary' => $summary,
                'popular' => (bool) ($fallback['popular'] ?? $code === 'scale'),
                'features' => $features,
                'bullets' => ! empty($bullets) ? $bullets : ($fallback['bullets'] ?? []),
            ];
        })->all();
    }

    $plans = array_values($plans);

    // What the annual toggle actually saves, read off the plans on the page.
    // Annual prices are configured per package, so a fixed percentage in the
    // markup goes stale the moment one of them changes.
    $paidPlanCount = 0;
    $annualDiscounts = [];
    foreach ($plans as $plan) {
        $monthly = (float) ($plan['price_amount'] ?? $plan['price'] ?? 0);
        if ($monthly <= 0) {
            continue;
        }

        $paidPlanCount++;
        // Compare the real yearly total with twelve monthly payments, and
        // round down. The per-month figure is already rounded to the penny,
        // and rounding its saving up turned $680 against $816 (16.67%) into
        // "Save 17%", more than the plan saves and not what the homepage says.
        $annualTotal = $plan['annual_total'] ?? (isset($plan['annual_amount']) ? (float) $plan['annual_amount'] * 12 : null);
        if ($annualTotal !== null && (float) $annualTotal < $monthly * 12) {
            $annualDiscounts[] = max(0, (int) floor((1 - ((float) $annualTotal / ($monthly * 12))) * 100 + 0.000000001));
        }
    }

    $annualSavingPercent = $annualDiscounts !== [] ? max($annualDiscounts) : 0;
    $everyPlanSavesTheSame = count($annualDiscounts) === $paidPlanCount
        && count(array_unique($annualDiscounts)) === 1;
    $annualSavingLabel = match (true) {
        $annualSavingPercent <= 0 => '',
        $everyPlanSavesTheSame => __('pricing-page.billing.save', ['percent' => $annualSavingPercent]),
        default => __('pricing-page.billing.save_up_to', ['percent' => $annualSavingPercent]),
    };

    // "From $68/month" — the cheapest paid plan, in the currency it is priced in.
    $lowestPlan = collect($plans)
        ->filter(static fn (array $plan): bool => (float) ($plan['price_amount'] ?? $plan['price'] ?? 0) > 0)
        ->sortBy(static fn (array $plan): float => (float) ($plan['price_amount'] ?? $plan['price'] ?? 0))
        ->first();
    $lowestPlanPriceLabel = $lowestPlan
        ? $formatPricingMoney((float) ($lowestPlan['price_amount'] ?? $lowestPlan['price'] ?? 0), (string) ($lowestPlan['price_currency'] ?? $pricingCurrency))
        : $formatPricingMoney(68, $fallbackPlanCurrency);
    // Fallback display for the 14-day trial commitment payment. Checkout
    // The commitment fee is GBP £9.99 converted per currency — see
    // OnboardingCommitmentFee; this label matches what checkout will charge.
    $trialCommitmentLabel = \App\Support\Billing\OnboardingCommitmentFee::label($pricingCurrency);

    $signupUrlForPlan = static function (array $plan): string {
        $packageKey = trim((string) ($plan['id'] ?? $plan['code'] ?? \Illuminate\Support\Str::slug((string) ($plan['name'] ?? ''))));

        return $packageKey !== ''
            ? route('register', ['package' => $packageKey])
            : route('register');
    };

    $featureGroups = [
        __('pricing-page.groups.members') => [
            ['label' => __('pricing-page.features.members'), 'key' => 'members', 'row_id' => 'max-active-members'],
        ],
        __('pricing-page.groups.communication') => [
            ['label' => __('pricing-page.features.emails'), 'key' => 'emails', 'row_id' => 'email-sends'],
            ['label' => __('pricing-page.features.automations'), 'key' => 'automations'],
            ['label' => __('pricing-page.features.sms'), 'key' => 'sms'],
            ['label' => __('pricing-page.features.inbox'), 'key' => 'inbox', 'row_id' => 'inbox-conversations'],
        ],
        __('pricing-page.groups.website') => [
            ['label' => __('pricing-page.features.website'), 'key' => 'website', 'row_id' => 'website-builder'],
            ['label' => __('pricing-page.features.domain'), 'key' => 'domain', 'row_id' => 'byod'],
            ['label' => __('pricing-page.features.templates'), 'key' => 'templates', 'row_id' => 'pre-built-templates'],
        ],
        __('pricing-page.groups.classes_trainers') => [
            ['label' => __('pricing-page.features.classes'), 'key' => 'classes', 'row_id' => 'classes'],
            ['label' => __('pricing-page.features.trainers'), 'key' => 'trainers', 'row_id' => 'trainers'],
            ['label' => __('pricing-page.features.staff_accounts'), 'key' => 'staff_accounts', 'row_id' => 'staff-accounts'],
        ],
        __('pricing-page.groups.operations') => [
            ['label' => __('pricing-page.features.kiosks'), 'key' => 'kiosks', 'row_id' => 'kiosks-included'],
            ['label' => __('pricing-page.features.available_kiosks'), 'key' => 'available_kiosks', 'row_id' => 'available-kiosks'],
            ['label' => __('pricing-page.features.pos'), 'key' => 'pos', 'row_id' => 'pos'],
        ],
        __('pricing-page.groups.access') => [
            ['label' => __('pricing-page.features.access_pin'), 'key' => 'access_pin', 'row_id' => 'pin-access'],
            ['label' => __('pricing-page.features.access_qr'), 'key' => 'access_qr', 'row_id' => 'qr-access'],
            ['label' => __('pricing-page.features.access_fingerprint'), 'key' => 'access_fingerprint', 'row_id' => 'fingerprint-access'],
            ['label' => __('pricing-page.features.access_rfid'), 'key' => 'access_rfid', 'row_id' => 'rfid-access'],
            ['label' => __('pricing-page.features.turnstile_integration'), 'key' => 'turnstile_integration', 'row_id' => 'turnstile-integration'],
        ],
        __('pricing-page.groups.platform') => [
            ['label' => __('pricing-page.features.reports'), 'key' => 'reports', 'row_id' => 'reports'],
            ['label' => __('pricing-page.features.support'), 'key' => 'support', 'row_id' => 'dedicated-platform-support'],
            ['label' => __('pricing-page.features.api'), 'key' => 'api', 'row_id' => 'api-access'],
        ],
    ];

    $addonDeckCard = static function (string $key, string $monthlyLangKey, string $yearlyLangKey) use ($packageAddonConfig, $pricingCurrency): array {
        $monthlyPrice = $packageAddonConfig->formattedUnitAmountLabel($key, '', $pricingCurrency, 'monthly');
        $yearlyPrice = $packageAddonConfig->formattedUnitAmountLabel($key, '', $pricingCurrency, 'yearly');

        return [
            'price' => __($monthlyLangKey, ['price' => $monthlyPrice]),
            'price_yearly' => $yearlyPrice !== '' ? __($yearlyLangKey, ['price' => $yearlyPrice]) : null,
        ];
    };

    $addons = [
        [
            'key' => \App\Services\PackageAddonConfigService::EXTRA_KIOSK,
            'category' => __('pricing-page.addons.kiosks_category'),
            'title' => __('pricing-page.addons.kiosks_title'),
            ...$addonDeckCard(\App\Services\PackageAddonConfigService::EXTRA_KIOSK, 'pricing-page.addons.kiosk_label', 'pricing-page.addons.kiosk_yearly_label'),
            'copy' => __('pricing-page.addons.kiosks_copy'),
            'tone' => 'blue',
            'icon' => 'monitor',
            'featured' => false,
            'badge' => __('pricing-page.addons.kiosks_badge'),
            'cta' => __('pricing-page.addons.talk_to_team'),
            'bullets' => [],
        ],
        [
            'key' => \App\Services\PackageAddonConfigService::CUSTOM_WEBSITE,
            'category' => __('pricing-page.groups.website'),
            'title' => __('pricing-page.addons.website_title'),
            ...$addonDeckCard(\App\Services\PackageAddonConfigService::CUSTOM_WEBSITE, 'pricing-page.addons.price_monthly', 'pricing-page.addons.price_yearly'),
            'copy' => __('pricing-page.addons.website_copy'),
            'tone' => 'violet',
            'icon' => 'globe',
            'featured' => false,
            'badge' => __('pricing-page.addons.website_badge'),
            'cta' => __('pricing-page.addons.talk_to_team'),
            'bullets' => [],
        ],
        [
            'key' => \App\Services\PackageAddonConfigService::QR_ACCESS,
            'category' => __('pricing-page.groups.access'),
            'title' => __('pricing-page.addons.qr_title'),
            ...$addonDeckCard(\App\Services\PackageAddonConfigService::QR_ACCESS, 'pricing-page.addons.price_monthly', 'pricing-page.addons.price_yearly'),
            'copy' => __('pricing-page.addons.qr_copy'),
            'tone' => 'green',
            'icon' => 'qr',
            'featured' => false,
            'badge' => __('pricing-page.addons.qr_badge'),
            'cta' => __('pricing-page.addons.talk_to_team'),
            'bullets' => [],
        ],
        [
            'key' => \App\Services\PackageAddonConfigService::FINGERPRINT_ACCESS,
            'category' => __('pricing-page.groups.access'),
            'title' => __('pricing-page.addons.fingerprint_title'),
            ...$addonDeckCard(\App\Services\PackageAddonConfigService::FINGERPRINT_ACCESS, 'pricing-page.addons.price_monthly', 'pricing-page.addons.price_yearly'),
            'copy' => __('pricing-page.addons.fingerprint_copy'),
            'tone' => 'green',
            'icon' => 'fingerprint',
            'featured' => false,
            'badge' => __('pricing-page.addons.fingerprint_badge'),
            'cta' => __('pricing-page.addons.talk_to_team'),
            'bullets' => [],
        ],
        [
            'key' => \App\Services\PackageAddonConfigService::RFID_ACCESS,
            'category' => __('pricing-page.groups.access'),
            'title' => __('pricing-page.addons.rfid_title'),
            ...$addonDeckCard(\App\Services\PackageAddonConfigService::RFID_ACCESS, 'pricing-page.addons.price_monthly', 'pricing-page.addons.price_yearly'),
            'copy' => __('pricing-page.addons.rfid_copy'),
            'tone' => 'green',
            'icon' => 'rfid',
            'featured' => false,
            'badge' => __('pricing-page.addons.rfid_badge'),
            'cta' => __('pricing-page.addons.talk_to_team'),
            'bullets' => [],
        ],
        [
            'key' => \App\Services\PackageAddonConfigService::BRANDED_APP,
            'category' => __('pricing-page.addons.mobile_category'),
            'title' => __('pricing-page.addons.mobile_title'),
            ...$addonDeckCard(\App\Services\PackageAddonConfigService::BRANDED_APP, 'pricing-page.addons.price_monthly', 'pricing-page.addons.price_yearly'),
            'copy' => __('pricing-page.addons.mobile_copy'),
            'tone' => 'blue',
            'icon' => 'phone-screen',
            'featured' => false,
            'badge' => __('pricing-page.addons.mobile_badge'),
            'cta' => __('pricing-page.addons.talk_to_team'),
            'bullets' => [],
        ],
        [
            'key' => \App\Services\PackageAddonConfigService::TELEPHONE_APP,
            'category' => __('pricing-page.groups.communication'),
            'title' => __('pricing-page.addons.telephone_title'),
            ...$addonDeckCard(\App\Services\PackageAddonConfigService::TELEPHONE_APP, 'pricing-page.addons.price_monthly', 'pricing-page.addons.price_yearly'),
            'copy' => __('pricing-page.addons.telephone_copy'),
            'tone' => 'green',
            'icon' => 'phone',
            'featured' => true,
            'badge' => __('pricing-page.addons.telephone_badge'),
            'cta' => __('pricing-page.addons.talk_to_team'),
            'note' => __('pricing-page.addons.telephone_note'),
            'bullets' => [
                __('pricing-page.addons.calls_identify'),
                __('pricing-page.addons.calls_log'),
                __('pricing-page.addons.calls_leads'),
                __('pricing-page.addons.calls_powered'),
            ],
        ],
    ];

    $faqs = [
        ['q' => __('pricing-page.faq.trial_question', ['price' => $trialCommitmentLabel]), 'a' => __('pricing-page.faq.trial_answer', ['price' => $trialCommitmentLabel])],
        ['q' => __('pricing-page.faq.change_question'), 'a' => __('pricing-page.faq.change_answer')],
        ['q' => __('pricing-page.faq.limits_question'), 'a' => __('pricing-page.faq.limits_answer')],
        ['q' => __('pricing-page.faq.hardware_question'), 'a' => __('pricing-page.faq.hardware_answer')],
        ['q' => __('pricing-page.faq.setup_question'), 'a' => __('pricing-page.faq.setup_answer')],
        ['q' => __('pricing-page.faq.countries_question'), 'a' => __('pricing-page.faq.countries_answer')],
        ['q' => __('pricing-page.faq.calls_question'), 'a' => __('pricing-page.faq.calls_answer', ['price' => $telephoneAppAddonPrice])],
    ];

    $renderFeatureValue = static function (mixed $value): string {
        if ($value instanceof \Illuminate\Support\HtmlString) {
            return $value->toHtml();
        }

        if ($value === true) {
            return '<span class="pr-check" aria-label="'.e(__('pricing-page.included')).'">&#10003;</span>';
        }

        if ($value === false || $value === '—') {
            return '<span class="pr-dash" aria-label="'.e(__('pricing-page.not_included')).'">&mdash;</span>';
        }

        return nl2br(e((string) $value));
    };

    $pricingOffers = array_values(array_map(static function (array $plan) use ($pricingLocalizedUrl, $pricingCurrency): array {
        $priceAmount = isset($plan['price_amount'])
            ? (float) $plan['price_amount']
            : (float) ($plan['price'] ?? 0);
        $priceCurrency = (string) ($plan['price_currency'] ?? $pricingCurrency);

        return [
            '@type' => 'Offer',
            'name' => (string) ($plan['name'] ?? ''),
            'price' => number_format($priceAmount, 2, '.', ''),
            'priceCurrency' => $priceCurrency,
            'priceSpecification' => [
                '@type' => 'UnitPriceSpecification',
                'price' => number_format($priceAmount, 2, '.', ''),
                'priceCurrency' => $priceCurrency,
                'unitText' => 'MONTH',
                'billingDuration' => 'P1M',
            ],
            'description' => (string) ($plan['summary'] ?? ''),
            'url' => $pricingLocalizedUrl,
            'availability' => 'https://schema.org/InStock',
        ];
    }, $plans));

    $pricingJsonLd = [
        [
            '@context' => 'https://schema.org',
            '@type' => 'SoftwareApplication',
            'name' => 'Gyms Software',
            'applicationCategory' => 'BusinessApplication',
            'operatingSystem' => 'Web',
            'url' => $pricingLocalizedUrl,
            'description' => __('pricing-page.meta.schema_description'),
            'offers' => $pricingOffers,
        ],
        [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => array_values(array_map(static function (array $faq): array {
                return [
                    '@type' => 'Question',
                    'name' => (string) ($faq['q'] ?? ''),
                    'acceptedAnswer' => [
                        '@type' => 'Answer',
                        'text' => (string) ($faq['a'] ?? ''),
                    ],
                ];
            }, $faqs)),
        ],
        [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => __('pricing-page.home'), 'item' => $homeLocalizedUrl],
                ['@type' => 'ListItem', 'position' => 2, 'name' => __('pricing-page.pricing'), 'item' => $pricingLocalizedUrl],
            ],
        ],
    ];
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" class="scroll-smooth pricing-page">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <x-seo-meta
        :title="__('pricing-page.meta.title', ['price' => $lowestPlanPriceLabel])"
        :description="__('pricing-page.meta.description', ['price' => $lowestPlanPriceLabel])"
        :keywords="$planKeywords"
        image="images/og/pricing.jpg"
        image-alt="Three plan comparison cards and a question bubble for pricing and FAQs"
        :url="$pricingLocalizedUrl"
        type="website"
        :jsonLd="$pricingJsonLd"
        :alternates="$pricingAlternateUrls"
        :x-default="route('pricing.localized', ['locale' => $fallbackLocaleSegment])"
    />

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800" rel="stylesheet" />
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.js', 'resources/js/marketing-pricing/index.jsx'])
    <script @cspNonce defer src="https://cdn.jsdelivr.net/npm/@alpinejs/csp@3.17.4/dist/cdn.min.js" integrity="sha384-DQd2BgbtOQrdt/JbxcM+wSb8poOHwsG5W2jbbXskj85r7SWPwqpBFgGGR1devM/D" crossorigin="anonymous" referrerpolicy="no-referrer"></script>

    @include('marketing.partials.typography-styles')
</head>
<body class="gs-page gs-marketing mk-shell antialiased font-sans" data-marketing="true" data-active="pricing" data-screen-label="{{ __('pricing-page.pricing') }}" data-theme="light">
    @include('marketing.partials.navigation')

    <svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false">
        <defs>
            <symbol id="i-arrow-right" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <line x1="5" y1="12" x2="19" y2="12" />
                <polyline points="12 5 19 12 12 19" />
            </symbol>
        </defs>
    </svg>

    <div id="marketing-pricing-root" hidden></div>
    <div id="marketing-pricing-fallback">
    <main class="mk-page">
        <section class="mk-subhero mk-section pr-hero">
            <svg class="pr-hero-arc" viewBox="0 0 1400 320" preserveAspectRatio="none" aria-hidden="true">
                <defs>
                    <linearGradient id="prHeroArc" x1="0" x2="1" y1="0.5" y2="0.5">
                        <stop offset="0%" stop-color="#65a9ff" stop-opacity="0"/>
                        <stop offset="50%" stop-color="#65a9ff" stop-opacity="0.9"/>
                        <stop offset="100%" stop-color="#65a9ff" stop-opacity="0"/>
                    </linearGradient>
                    <radialGradient id="prHeroGlow" cx="50%" cy="100%" r="70%">
                        <stop offset="0%" stop-color="#006bff" stop-opacity="0.35"/>
                        <stop offset="100%" stop-color="#006bff" stop-opacity="0"/>
                    </radialGradient>
                </defs>
                <ellipse cx="700" cy="380" rx="900" ry="220" fill="url(#prHeroGlow)"/>
                <path d="M 0 280 Q 700 100 1400 280" stroke="url(#prHeroArc)" stroke-width="1.5" fill="none"/>
                <path d="M 0 296 Q 700 120 1400 296" stroke="url(#prHeroArc)" stroke-width="1" fill="none" opacity="0.65"/>
                <path d="M 0 312 Q 700 140 1400 312" stroke="url(#prHeroArc)" stroke-width="1" fill="none" opacity="0.45"/>
            </svg>
            <div class="mk-container pr-hero-inner" style="text-align:center;position:relative">
                <span class="mk-eyebrow">{{ __('pricing-page.pricing') }}</span>
                <h1 style="text-align:center;max-width:900px;margin:24px auto 0">{{ $pricingHeroHeading }}</h1>
                <p class="mk-lede" style="margin:22px auto 0;max-width:680px">{{ __('pricing-page.hero_description') }}</p>
                {{-- Hidden when there is one price list, so there is nothing to switch between. --}}
                <div class="pr-currency-switch" data-pricing-currency-switch @if(count($pricingCurrencyOptions) < 2) hidden @endif>
                    <span>{{ __('pricing-page.billing.prices_in') }}</span>
                    <div class="pr-currency-switch-options" role="group" aria-label="{{ __('pricing-page.billing.currency') }}">
                        @foreach($pricingCurrencyOptions as $option)
                            <a
                                href="{{ route('pricing.localized', ['locale' => $currentLocaleSegment, 'currency' => $option['code']]) }}"
                                class="{{ $option['code'] === $pricingCurrency ? 'is-active' : '' }}"
                                data-pricing-currency-option="{{ $option['code'] }}"
                                @if($option['code'] === $pricingCurrency) aria-current="true" @endif
                            ><span>{{ $option['symbol'] }}</span><span>{{ $option['code'] }}</span></a>
                        @endforeach
                    </div>
                </div>
                <div class="pr-billing-toggle" id="billing-toggle">
                    <button type="button" data-period="monthly" class="is-active">{{ __('pricing-page.billing.monthly') }}</button>
                    <button type="button" data-period="annual"><span>{{ __('pricing-page.billing.annual') }}</span>@if($annualSavingLabel !== '') <span class="pr-save-pill" style="margin-left:8px">{{ $annualSavingLabel }}</span>@endif</button>
                </div>
            </div>
        </section>

        <section class="mk-section" style="padding-top:24px">
            <div class="mk-container">
                <div class="pr-tier-grid">
                    @foreach($plans as $plan)
                        @php
                            $monthlyPriceAmount = (float) ($plan['price_amount'] ?? $plan['price'] ?? 0);
                            $monthlyPriceLabel = $monthlyPriceAmount > 0
                                ? (string) ($plan['price'] ?? $formatPlanPrice($monthlyPriceAmount))
                                : __('pricing-page.custom');
                            $annualPriceLabel = $monthlyPriceAmount > 0
                                ? $formatPlanPrice($plan['annual_amount'] ?? $monthlyPriceAmount)
                                : __('pricing-page.custom');
                            $planSignupUrl = $signupUrlForPlan($plan);
                            $planName = (string) ($plan['name'] ?? __('pricing-page.plan'));
                            $planCode = strtolower((string) ($plan['code'] ?? $planName));
                            $planCadence = __('pricing-page.billing.monthly_cadence');
                            $planFooter = __('pricing-page.plan_footer');
                        @endphp
                        <article class="pr-tier{{ $plan['popular'] ? ' is-popular' : '' }}">
                            @if($plan['popular'])
                                <span class="pr-popular-badge">{{ __('pricing-page.most_popular') }}</span>
                            @endif
                            <div class="pr-tier-name">{{ $planName }}</div>
                            <p class="pr-tier-tagline">{{ $plan['summary'] }}</p>
                            <div class="pr-tier-price">
                                @if($monthlyPriceAmount > 0)
                                    <span class="pr-tier-price-currency">{{ \App\Support\Billing\PlatformCurrency::symbol($plan['price_currency'] ?? $pricingCurrency) }}</span>
                                @endif
                                <span class="pr-tier-price-value" data-monthly="{{ $monthlyPriceLabel }}" data-annual="{{ $annualPriceLabel }}" @if($monthlyPriceAmount <= 0) style="font-size:30px" @endif>{{ $monthlyPriceLabel }}</span>
                                <span class="pr-tier-price-cadence" @if($monthlyPriceAmount > 0) data-billing-cadence @endif>{{ $monthlyPriceAmount > 0 ? $planCadence : __('pricing-page.talk_to_sales') }}</span>
                            </div>
                            @if($monthlyPriceAmount > 0)
                                <x-signup-cta :href="$planSignupUrl" class="mk-btn {{ $plan['popular'] ? 'mk-btn-primary' : 'mk-btn-secondary' }} pr-tier-cta" waitlist-class="pr-tier-cta">{{ __('pricing-page.start_trial') }}</x-signup-cta>
                            @else
                                <a href="{{ $planSignupUrl }}" class="mk-btn {{ $plan['popular'] ? 'mk-btn-primary' : 'mk-btn-secondary' }} pr-tier-cta">{{ __('pricing-page.talk_to_sales') }}</a>
                            @endif
                            <ul>
                                @foreach(array_slice($plan['bullets'], 0, 6) as $bullet)
                                    <li>{{ $bullet }}</li>
                                @endforeach
                            </ul>
                            <div class="pr-tier-footer">{{ $planFooter }}</div>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="mk-section">
            <div class="mk-container">
                <div class="mk-section-head" style="text-align:left;justify-items:start;margin-bottom:32px;max-width:760px">
                    <span class="mk-eyebrow">{{ __('pricing-page.comparison.eyebrow') }}</span>
                    <h2 id="plan-comparison-title" class="mk-h2"><span>{{ $pricingComparisonHeading }}</span> <span class="mk-gradient">{{ __('pricing-page.comparison.heading_accent') }}</span></h2>
                </div>

                <p id="plan-comparison-hint" class="pr-table-hint">{{ __('pricing-page.comparison.hint') }}</p>
                <div class="pr-table-wrap" role="region" aria-labelledby="plan-comparison-title" aria-describedby="plan-comparison-hint" tabindex="0">
                    <table class="pr-table" style="--pr-plan-count: {{ count($plans) }}">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('pricing-page.comparison.feature') }}</th>
                                @foreach($plans as $plan)
                                    <th scope="col">{{ $plan['name'] }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($featureGroups as $groupName => $rows)
                                <tr class="pr-group-row"><td colspan="{{ count($plans) + 1 }}"><span>{{ $groupName }}</span></td></tr>
                                @foreach($rows as $row)
                                    <tr @isset($row['row_id']) data-feature-row="{{ $row['row_id'] }}" @endisset>
                                        <th scope="row">{{ $row['label'] }}</th>
                                        @foreach($plans as $plan)
                                            <td>{!! $renderFeatureValue($plan['features'][$row['key']] ?? false) !!}</td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <section class="mk-section" id="addons">
            <div class="mk-container">
                <div class="mk-section-head">
                    <span class="mk-eyebrow">{{ __('pricing-page.addons.section_eyebrow') }}</span>
                    <h2 class="mk-h2"><span>{{ __('pricing-page.addons.section_heading') }}</span></h2>
                    <p class="mk-lede" style="margin:14px auto 0;max-width:640px">{{ __('pricing-page.addons.section_description') }}</p>
                </div>
                <div class="pr-addon-grid">
                    @foreach($addons as $addon)
                        <article class="pr-addon-card{{ !empty($addon['featured']) ? ' is-featured' : '' }}">
                            <div class="pr-addon-card-top">
                                <span class="pr-addon-category">{{ $addon['category'] }}</span>
                                @if(!empty($addon['badge']))
                                    <span class="pr-addon-badge">{{ $addon['badge'] }}</span>
                                @endif
                            </div>
                            <h3 class="pr-addon-title">{{ $addon['title'] }}</h3>
                            <div class="pr-addon-price">
                                <span data-pricing-addon-label data-monthly="{{ $addon['price'] }}" data-annual="{{ $addon['price_yearly'] ?? $addon['price'] }}">{{ $addon['price'] }}</span>
                            </div>
                            <p class="pr-addon-copy">{{ $addon['copy'] }}</p>
                            @if(!empty($addon['bullets']))
                                <ul class="pr-addon-bullets">
                                    @foreach($addon['bullets'] as $bullet)
                                        <li>{{ $bullet }}</li>
                                    @endforeach
                                </ul>
                            @endif
                            @if(!empty($addon['note']))
                                <p class="pr-addon-note">{{ $addon['note'] }}</p>
                            @endif
                            <a href="{{ $contactLocalizedUrl }}" class="mk-btn mk-btn-secondary pr-addon-cta">{{ $addon['cta'] }}</a>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="mk-section" id="faq">
            <div class="mk-container">
                <div class="mk-section-head">
                    <span class="mk-eyebrow">{{ __('pricing-page.faq.eyebrow') }}</span>
                    <h2 class="mk-h2"><span>{{ __('pricing-page.faq.heading') }}</span> <span class="mk-gradient">{{ __('pricing-page.faq.heading_accent') }}</span></h2>
                </div>
                <div class="pr-faq">
                    @foreach($faqs as $faq)
                        <details>
                            <summary>{{ $faq['q'] }}</summary>
                            <p>{{ $faq['a'] }}</p>
                        </details>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="mk-section" id="trial">
            <div class="mk-container">
                <div class="mk-final-card pr-final-card">
                    <svg class="pr-final-waves" viewBox="0 0 1200 320" preserveAspectRatio="none" aria-hidden="true">
                        <defs>
                            <linearGradient id="prFinalWave" x1="0" x2="1" y1="0.5" y2="0.5">
                                <stop offset="0%" stop-color="#65a9ff" stop-opacity="0"/>
                                <stop offset="50%" stop-color="#65a9ff" stop-opacity="0.5"/>
                                <stop offset="100%" stop-color="#65a9ff" stop-opacity="0"/>
                            </linearGradient>
                        </defs>
                        <g fill="none" stroke="url(#prFinalWave)">
                            <path d="M 0 230 Q 250 80 600 230 T 1200 230" stroke-width="1.5"/>
                            <path d="M 0 250 Q 250 110 600 250 T 1200 250" stroke-width="1" opacity="0.7"/>
                            <path d="M 0 270 Q 250 140 600 270 T 1200 270" stroke-width="1" opacity="0.5"/>
                            <path d="M 0 290 Q 250 170 600 290 T 1200 290" stroke-width="1" opacity="0.35"/>
                        </g>
                    </svg>
                    <div class="pr-final-content">
                        <span class="mk-eyebrow">{{ __('pricing-page.trial.eyebrow') }}</span>
                        <h2 class="mk-h2"><span>{{ __('pricing-page.trial.heading') }}</span> <span class="mk-gradient">{{ __('pricing-page.trial.heading_accent') }}</span></h2>
                        <p>{{ __('pricing-page.trial.description', ['price' => $trialCommitmentLabel]) }}</p>
                        <x-signup-cta :href="route('register')" class="mk-btn mk-btn-primary mk-btn-lg">{{ __('pricing-page.trial.cta') }}
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><use href="#i-arrow-right" /></svg>
                        </x-signup-cta>

                    </div>
                </div>
            </div>
        </section>
    </main>

    </div>
    @include('marketing.partials.pricing-react-props')
    @include('marketing.partials.footer')

    <script @cspNonce>
        (() => {
            const toggle = document.getElementById('billing-toggle');

            if (!toggle) {
                return;
            }

            const buttons = Array.from(toggle.querySelectorAll('button[data-period]'));
            const cadenceLabels = {{ \Illuminate\Support\Js::from([
                'monthly' => __('pricing-page.billing.monthly_cadence'),
                'annual' => __('pricing-page.billing.annual_cadence'),
            ]) }};

            buttons.forEach((button) => {
                button.addEventListener('click', () => {
                    buttons.forEach((item) => item.classList.remove('is-active'));
                    button.classList.add('is-active');

                    const period = button.dataset.period || 'monthly';

                    document.querySelectorAll('.pr-tier-price-value[data-monthly]').forEach((price) => {
                        price.textContent = price.dataset[period] || price.textContent;
                    });

                    document.querySelectorAll('[data-pricing-addon-label]').forEach((label) => {
                        label.textContent = label.dataset[period] || label.textContent;
                    });

                    document.querySelectorAll('[data-billing-cadence]').forEach((cadence) => {
                        cadence.textContent = cadenceLabels[period] || cadenceLabels.monthly;
                    });
                });
            });
        })();
    </script>
</body>
</html>
