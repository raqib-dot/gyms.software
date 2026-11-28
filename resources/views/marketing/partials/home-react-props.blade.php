@php
    $signupAvailability = app(\App\Services\SignupAvailabilityService::class);
    $homePayload = [
        'hero' => ['title' => $homeHeroTitle, 'highlight' => $homeHeroHighlight],
        'urls' => [
            'home' => $homeLocalizedUrl,
            'signup' => $signupUrl,
            'contact' => $contactLocalizedUrl,
            'features' => $featuresLocalizedUrl,
            'solutions' => $solutionsLocalizedUrl,
            'pricing' => $pricingLocalizedUrl,
            'customers' => $customersLocalizedUrl,
            'resources' => $resourcesLocalizedUrl,
            'privacy' => route('privacy.localized', ['locale' => $currentLocaleSegment]),
            'terms' => route('terms.localized', ['locale' => $currentLocaleSegment]),
        ],
        'signup' => [
            'open' => $signupAvailability->isOpen(),
            'closedMessage' => $signupAvailability->closedMessage(),
        ],
        'footerGroups' => \App\Support\Marketing\FooterNavigation::groups($currentLocaleSegment),
        'images' => [
            'owner' => $ownerImage,
            'logo' => asset('images/logo-black.png').'?v='.filemtime(public_path('images/logo-black.png')),
            'logoWhite' => asset('images/logo-white.png').'?v='.filemtime(public_path('images/logo-white.png')),
            'dashboard' => asset('images/dashboard-iron-paradise-ss1.png'),
        ],
        'packages' => $homePricingPackages->map(static function (\App\Models\GymPackage $package) use ($formatHomePackagePrice, $formatHomePackageLimit, $formatHomePriceAmount, $pricingCurrency, $homeText): array {
            [$symbol, $price] = $formatHomePackagePrice($package);
            $key = trim((string) ($package->id ?: $package->code));
            $monthlyPricing = $package->priceFor($pricingCurrency);
            $annualPricing = $package->annualPriceFor($monthlyPricing['currency']);
            $yearly = null;
            // Match the catalogue's annual amount without comparing different currencies.
            if ($annualPricing !== null
                && $annualPricing['currency'] === $monthlyPricing['currency']
                && (float) $annualPricing['price'] > 0) {
                $yearlyTotal = (float) $annualPricing['price'];
                $yearlyPrice = $formatHomePriceAmount(round($yearlyTotal / 12, 2));
                $monthlyAmount = (float) $monthlyPricing['price'];
                $yearly = [
                    'price' => $yearlyPrice,
                    'priceLabel' => $symbol.$yearlyPrice,
                    'totalLabel' => $symbol.$formatHomePriceAmount($yearlyTotal),
                    'savingsPercent' => $monthlyAmount > 0
                        ? max(0, (int) floor((1 - $yearlyTotal / ($monthlyAmount * 12)) * 100 + 0.000000001))
                        : 0,
                ];
            }

            return [
                'id' => $key,
                'name' => $package->name,
                'description' => $package->description ?: $homeText('Flexible tools for your gym.'),
                'symbol' => $symbol,
                'price' => $price,
                'priceLabel' => $symbol.$price,
                'yearly' => $yearly,
                'signupUrl' => $key !== '' ? route('register', ['package' => $key]) : route('register'),
                'ctaLabel' => $homeText('Start on :plan', ['plan' => $package->name]),
                'featured' => in_array(strtolower((string) $package->code), ['scale', 'growth'], true),
                'features' => [
                    ['label' => $homeText('Members'), 'value' => $formatHomePackageLimit($package->limit('max_members'), 'members')],
                    ['label' => $homeText('Locations'), 'value' => $formatHomePackageLimit($package->limit('max_gyms'), 'gyms')],
                    ['label' => $homeText('Classes'), 'value' => $package->hasFeature('classes') ? $formatHomePackageLimit($package->limit('max_classes'), 'classes') : $homeText('Add-on ready')],
                    ['label' => $homeText('Kiosk access'), 'value' => $homeText($package->hasFeature('kiosk') ? 'Included' : 'Available add-on')],
                    ['label' => $homeText('Reports'), 'value' => $homeText($package->hasFeature('reports') ? 'Included' : 'Core reports')],
                ],
            ];
        })->all(),
        'partners' => collect([
            ['Stripe', 'stripe.svg'], ['MailCast', 'mailcast.png'], ['Twilio', 'twilio.svg'],
            ['GoCardless', 'gocardless.svg'], ['Google Analytics', 'google-analytics.svg'], ['FreePBX', 'freepbx.png'],
        ])->map(static fn (array $partner): array => ['name' => $partner[0], 'src' => asset('images/partners/'.$partner[1])])->all(),
        // The trial costs the one-off commitment fee checkout charges, in the
        // currency the plans above are priced in. It is not a package, so it
        // never comes from the catalogue.
        'trialDescription' => $homeText(':price for 14 days. Cancel before day 14 and pay nothing more. No setup fee. No long contracts.', [
            'price' => \App\Support\Billing\OnboardingCommitmentFee::label($pricingCurrency),
        ]),
        'year' => now()->year,
    ];
@endphp
<script id="marketing-home-props" type="application/json" @cspNonce>{!! json_encode($homePayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
