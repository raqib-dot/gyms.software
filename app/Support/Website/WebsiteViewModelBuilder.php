<?php

namespace App\Support\Website;

use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\LocaleResolver;
use App\Support\Payments\PaymentMethodAvailabilityService;
use App\Support\Payments\PaymentSurface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class WebsiteViewModelBuilder
{
    public function __construct(
        private readonly PaymentMethodAvailabilityService $paymentAvailability,
    ) {}

    /**
     * @param  array<string, mixed>  $template
     * @return array<string, mixed>
     */
    public function build(Gym $gym, array $template): array
    {
        $brandPrimary = trim((string) data_get($gym->settings, 'website.brand.primary', ''));
        $brandSecondary = trim((string) data_get($gym->settings, 'website.brand.secondary', ''));
        $brandAccent = trim((string) data_get($gym->settings, 'website.brand.accent', ''));
        $heroHeading = trim((string) data_get($gym->settings, 'website.overrides.hero.heading', ''));
        $heroSubheading = trim((string) data_get($gym->settings, 'website.overrides.hero.subheading', ''));
        $ctaLabel = trim((string) data_get($gym->settings, 'website.overrides.hero.cta_label', ''));
        $publicPaymentMethods = $this->publicPaymentMethods($gym);
        $hasPublicCheckoutMethod = collect($publicPaymentMethods)->contains(
            fn (array $method): bool => (bool) ($method['checkout_supported'] ?? false)
        );
        $hasPublicDirectDebitCheckout = collect($publicPaymentMethods)->contains(
            fn (array $method): bool => ($method['key'] ?? null) === 'gocardless'
        );
        $plans = $this->plans($gym, $hasPublicCheckoutMethod);
        $classes = $this->classes($gym);
        $openingHours = $this->openingHours($gym);
        $hasPublicContact = $this->hasPublicContact($gym, $openingHours);
        $content = $this->content(
            $gym,
            $template,
            $heroHeading,
            $heroSubheading,
            $ctaLabel,
        );

        return [
            'template' => [
                'key' => $template['key'],
                'name' => $template['name'],
                'supported_pages' => $template['supported_pages'],
                'palette' => $template['palette'],
            ],
            'gym' => [
                'name' => $gym->name,
                'description' => trim((string) ($gym->description ?? '')),
                'email' => trim((string) ($gym->email ?? '')),
                'phone' => trim((string) ($gym->phone ?? '')),
                'website' => trim((string) ($gym->website ?? '')),
                'city' => trim((string) ($gym->city ?? '')),
                'full_address' => trim((string) $gym->full_address),
                'logo_url' => $gym->public_logo_url,
                // For dark sections; the main logo when the gym has no light version.
                'light_logo_url' => $gym->public_light_logo_url,
                'primary_color' => $brandPrimary !== ''
                    ? $brandPrimary
                    : (trim((string) ($gym->primary_color ?? '')) !== ''
                        ? (string) $gym->primary_color
                        : (string) data_get($template, 'palette.primary', '#111827')),
                'secondary_color' => $brandSecondary !== ''
                    ? $brandSecondary
                    : (trim((string) ($gym->secondary_color ?? '')) !== ''
                        ? (string) $gym->secondary_color
                        : (string) data_get($template, 'palette.secondary', '#374151')),
                'accent_color' => $brandAccent !== ''
                    ? $brandAccent
                    : (string) data_get($template, 'palette.primary', '#111827'),
                'opening_hours' => $openingHours->all(),
            ],
            'hero' => [
                'eyebrow' => (string) data_get($template, 'eyebrow'),
                'heading' => (string) data_get($content, 'home.hero.heading'),
                'subheading' => (string) data_get($content, 'home.hero.subheading'),
                'cta_label' => (string) data_get($content, 'home.hero.cta_label'),
                'media_url' => (string) data_get($content, 'home.hero.media_url'),
            ],
            'brand' => [
                'primary' => $brandPrimary !== '' ? $brandPrimary : (string) data_get($template, 'palette.primary', '#111827'),
                'secondary' => $brandSecondary !== '' ? $brandSecondary : (string) data_get($template, 'palette.secondary', '#374151'),
                'accent' => $brandAccent !== '' ? $brandAccent : (string) data_get($template, 'palette.secondary', '#374151'),
            ],
            'logo' => [
                'strength' => [
                    'width' => $this->logoDimension($gym, 'width', 44, 24, 180),
                    'height' => $this->logoDimension($gym, 'height', 44, 24, 150),
                ],
            ],
            'content' => $content,
            'custom_sections' => $this->customSections($gym),
            'highlights' => data_get($template, 'highlights', []),
            'plans' => $plans->all(),
            'classes' => $classes->all(),
            'pages' => $this->pages($gym, $template, $plans, $classes, $hasPublicContact),
            'availability' => [
                'has_public_memberships' => $plans->isNotEmpty(),
                'has_public_day_pass' => $plans->contains('is_day_pass', true),
                'has_public_classes' => $classes->isNotEmpty(),
                'has_public_contact' => $hasPublicContact,
                'has_public_direct_debit_checkout' => $hasPublicDirectDebitCheckout,
                'public_payment_methods' => $publicPaymentMethods,
            ],
        ];
    }

    /**
     * @return array<string, array{enabled: bool, html: string}>
     */
    private function customSections(Gym $gym): array
    {
        $sanitizer = app(WebsiteSafeHtmlSanitizer::class);
        $sections = [];

        foreach (['home', 'facilities', 'classes', 'memberships', 'contact'] as $page) {
            $html = $sanitizer->sanitize((string) data_get($gym->settings, "website.custom_sections.{$page}.html", ''));

            $sections[$page] = [
                'enabled' => (bool) data_get($gym->settings, "website.custom_sections.{$page}.enabled", false),
                'html' => $html,
            ];
        }

        return $sections;
    }

    /**
     * @param  array<string, mixed>  $template
     */
    private function defaultSubheading(Gym $gym, array $template): string
    {
        $description = trim((string) ($gym->description ?? ''));

        if ($description !== '') {
            return $description;
        }

        return (string) data_get($template, 'supporting', __('website.defaults.subheading'));
    }

    private function logoDimension(Gym $gym, string $dimension, int $fallback, int $minimum, int $maximum): int
    {
        $value = filter_var(data_get($gym->settings, "website.logo.strength.{$dimension}", $fallback), FILTER_VALIDATE_INT);

        if ($value === false) {
            $value = $fallback;
        }

        return min(max((int) $value, $minimum), $maximum);
    }

    /**
     * The plans shown on the public site.
     *
     * Every plan is listed, including the ones a gym sells only to women or
     * only to men. A visitor has not signed in, so the site cannot know who is
     * reading it, and hiding half the prices from someone about to join would
     * cost the gym the sale. The card says who each plan is for instead.
     *
     * A plan the gym cannot sell (a contract with no card or Direct Debit
     * provider connected) is listed too, but with no checkout link: the
     * checkout does not offer it.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function plans(Gym $gym, bool $hasPublicCheckoutMethod): Collection
    {
        $open24Hours = (bool) data_get($gym->settings, 'general.open_24_hours', false);

        return MembershipPlan::query()
            ->where('gym_id', $gym->id)
            ->available()
            ->orderByDesc('is_featured')
            ->orderBy('display_order')
            ->orderBy('name')
            ->get()
            ->map(fn (MembershipPlan $plan): array => [
                'id' => $plan->id,
                'name' => $plan->name,
                'description' => trim((string) ($plan->description ?? '')),
                'price' => $plan->formatted_price,
                'billing' => $plan->billing_description,
                'is_day_pass' => MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period) === 'per_session',
                'badge' => trim((string) ($plan->badge_text ?? '')),
                'audience' => (string) $plan->audience,
                'audience_label' => $plan->audienceLabel(),
                'features' => $plan->feature_highlights,
                // Members on this plan can train at any hour: the plan sells
                // it, or the gym never closes.
                'has_24_7_access' => $plan->has_24_7_access || $open24Hours,
                // 0 unless the plan is a contract.
                'minimum_contract_months' => $plan->effectiveMinimumContractMonths(),
                'payment_terms' => $plan->payment_terms,
                'auto_renew' => (bool) $plan->auto_renew,
                'is_featured' => (bool) $plan->is_featured,
                'checkout_path' => $hasPublicCheckoutMethod && $plan->canBeSoldBy($gym)
                    ? $this->tenantPagePath('/memberships/checkout').'?plan='.$plan->id
                    : null,
            ]);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function classes(Gym $gym): Collection
    {
        if (! $gym->hasFeature('classes')) {
            return collect();
        }

        $gymClasses = GymClass::query()
            ->where('gym_id', $gym->id)
            ->active()
            ->visible()
            ->orderByDesc('is_featured')
            ->orderBy('display_order')
            ->orderBy('name')
            ->limit(3)
            ->get();

        if ($gymClasses->isEmpty()) {
            return collect();
        }

        // Session times are stored on the gym's own clock. A visitor who is
        // not signed in gets the server's clock (UTC), so "upcoming" has to be
        // measured against the gym's time here, not now().
        $nextSchedules = ClassSchedule::query()
            ->where('gym_id', $gym->id)
            ->whereIn('gym_class_id', $gymClasses->pluck('id'))
            ->scheduled()
            ->where('starts_at', '>=', $this->gymNow($gym)->format('Y-m-d H:i:s'))
            ->with([
                'trainer:id,name,first_name,last_name',
                'substituteTrainer:id,name,first_name,last_name',
            ])
            ->orderBy('starts_at')
            ->get()
            ->groupBy('gym_class_id')
            ->map(fn (Collection $schedules): ?ClassSchedule => $schedules->first());

        return $gymClasses->map(function (GymClass $gymClass) use ($nextSchedules): array {
            /** @var ClassSchedule|null $schedule */
            $schedule = $nextSchedules->get($gymClass->id);

            // Coach, spaces and length come from the session itself, so the
            // public timetable never shows a full class as open or the class's
            // default length for a session that runs longer.
            $trainer = $schedule !== null && $schedule->is_substitute && $schedule->substituteTrainer !== null
                ? $schedule->substituteTrainer
                : $schedule?->trainer;
            $capacity = $schedule?->max_capacity ?? $gymClass->max_capacity;
            $spacesLeft = $schedule !== null && $capacity !== null
                ? max(0, (int) $capacity - (int) $schedule->booked_count)
                : null;
            $sessionMinutes = (int) ($schedule?->duration_minutes ?? 0);

            return [
                'name' => $gymClass->name,
                'description' => trim((string) ($gymClass->short_description ?: $gymClass->description ?: '')),
                'duration' => $gymClass->formatted_duration,
                'next_session' => $schedule?->starts_at?->format('D j M, g:ia'),
                'location' => trim((string) ($schedule?->location ?? '')),
                'session_duration' => $sessionMinutes > 0 ? $this->formatMinutes($sessionMinutes) : null,
                'coach' => $trainer !== null ? $this->publicCoachName($trainer) : null,
                'spaces_left' => $spacesLeft,
                'is_full' => $spacesLeft === 0,
            ];
        });
    }

    /**
     * The current time on the gym's clock. A missing or unknown timezone
     * falls back to the request's clock.
     */
    private function gymNow(Gym $gym): Carbon
    {
        $timezone = trim((string) ($gym->timezone ?? ''));

        if ($timezone === '') {
            return Carbon::now();
        }

        try {
            return Carbon::now($timezone);
        } catch (\Throwable) {
            return Carbon::now();
        }
    }

    /**
     * Same shape as GymClass::formatted_duration ("45m", "1h", "1h 15m").
     */
    private function formatMinutes(int $minutes): string
    {
        if ($minutes < 60) {
            return "{$minutes}m";
        }

        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return $rest > 0 ? "{$hours}h {$rest}m" : "{$hours}h";
    }

    /**
     * First name and last initial ("Maya S.") for the public site. The full
     * name stays inside the app, and an email address is never shown.
     */
    private function publicCoachName(User $trainer): ?string
    {
        $first = trim((string) $trainer->first_name);
        $last = trim((string) $trainer->last_name);

        if ($first === '' && $last === '') {
            $parts = preg_split('/\s+/', trim((string) $trainer->name)) ?: [];
            $first = (string) ($parts[0] ?? '');
            $last = count($parts) > 1 ? (string) end($parts) : '';
        }

        // An account with no real name often has its email address in the
        // name column. That is not something to print on a public timetable.
        if (str_contains($first.$last, '@')) {
            return null;
        }

        if ($first === '') {
            return $last !== '' ? $last : null;
        }

        return $last !== '' ? $first.' '.mb_strtoupper(mb_substr($last, 0, 1)).'.' : $first;
    }

    /**
     * @param  array<string, mixed>  $template
     * @return array<string, array<string, array<string, string>>>
     */
    private function content(
        Gym $gym,
        array $template,
        string $heroHeading,
        string $heroSubheading,
        string $ctaLabel,
    ): array {
        $defaultHomeHeading = (string) data_get($template, 'headline', '');

        return [
            'home' => [
                'hero' => [
                    'heading' => trim((string) data_get($gym->settings, 'website.content.home.hero.heading', '')) !== ''
                        ? trim((string) data_get($gym->settings, 'website.content.home.hero.heading'))
                        : ($heroHeading !== '' ? $heroHeading : ($defaultHomeHeading !== '' ? $defaultHomeHeading : $gym->name)),
                    'subheading' => trim((string) data_get($gym->settings, 'website.content.home.hero.subheading', '')) !== ''
                        ? trim((string) data_get($gym->settings, 'website.content.home.hero.subheading'))
                        : ($heroSubheading !== '' ? $heroSubheading : $this->defaultSubheading($gym, $template)),
                    'cta_label' => trim((string) data_get($gym->settings, 'website.content.home.hero.cta_label', '')) !== ''
                        ? trim((string) data_get($gym->settings, 'website.content.home.hero.cta_label'))
                        : ($ctaLabel !== '' ? $ctaLabel : (string) data_get($template, 'copy_defaults.home.hero.cta_label', __('website.defaults.cta_label'))),
                    'media_url' => $this->pageHeroImage($gym, 'home', $template),
                ],
                'story' => [
                    'media_url' => $this->pageSupportingImage(
                        $gym,
                        'home.story.secondary',
                        $template,
                        (string) data_get($template, 'hero_image_path', '')
                    ),
                ],
            ],
            'classes' => [
                'hero' => [
                    'heading' => $this->pageHeadingOverride(
                        $gym,
                        'classes',
                        __('website.pages.classes_heading', ['gym' => $gym->name])
                    ),
                    'subheading' => $this->pageSubheadingOverride(
                        $gym,
                        'classes',
                        __('website.pages.classes_subheading')
                    ),
                    'media_url' => $this->pageHeroImage($gym, 'classes', $template),
                ],
                'schedule' => [
                    'media_url' => $this->pageSupportingImage(
                        $gym,
                        'classes.schedule.support',
                        $template,
                        (string) data_get($template, 'hero_image_path', '')
                    ),
                ],
            ],
            'memberships' => [
                'hero' => [
                    'heading' => $this->pageHeadingOverride(
                        $gym,
                        'memberships',
                        __('website.pages.memberships_heading', ['gym' => $gym->name])
                    ),
                    'subheading' => $this->pageSubheadingOverride(
                        $gym,
                        'memberships',
                        __('website.pages.memberships_subheading')
                    ),
                    'media_url' => $this->pageHeroImage($gym, 'memberships', $template),
                ],
                'feature' => [
                    'media_url' => $this->pageSupportingImage(
                        $gym,
                        'memberships.feature.secondary',
                        $template,
                        (string) data_get($template, 'hero_image_path', '')
                    ),
                ],
            ],
            'contact' => [
                'hero' => [
                    'heading' => $this->pageHeadingOverride(
                        $gym,
                        'contact',
                        __('website.pages.contact_heading', ['gym' => $gym->name])
                    ),
                    'subheading' => $this->pageSubheadingOverride(
                        $gym,
                        'contact',
                        __('website.pages.contact_subheading')
                    ),
                    'media_url' => $this->pageHeroImage($gym, 'contact', $template),
                ],
                'visit' => [
                    'media_url' => $this->pageSupportingImage(
                        $gym,
                        'contact.visit.secondary',
                        $template,
                        (string) data_get($template, 'hero_image_path', '')
                    ),
                ],
            ],
            'facilities' => [
                'hero' => [
                    'media_url' => $this->pageHeroImage($gym, 'facilities', $template),
                ],
                'feature' => [
                    'media_url' => $this->pageSupportingImage(
                        $gym,
                        'facilities.feature.secondary',
                        $template,
                        (string) data_get($template, 'hero_image_path', '')
                    ),
                ],
            ],
        ];
    }

    private function pageHeadingOverride(Gym $gym, string $page, string $fallback): string
    {
        $value = trim((string) data_get($gym->settings, "website.content.{$page}.hero.heading", ''));

        return $value !== '' ? $value : $fallback;
    }

    private function pageSubheadingOverride(Gym $gym, string $page, string $fallback): string
    {
        $value = trim((string) data_get($gym->settings, "website.content.{$page}.hero.subheading", ''));

        return $value !== '' ? $value : $fallback;
    }

    /**
     * @param  array<string, mixed>  $template
     */
    private function pageHeroImage(Gym $gym, string $page, array $template): string
    {
        $slotUrl = $this->assignedSlotUrl($gym, "{$page}.hero.primary");

        if ($slotUrl !== null) {
            return $slotUrl;
        }

        $overrideUrl = trim((string) data_get($gym->settings, "website.images.{$page}.hero.url", ''));

        if ($overrideUrl !== '') {
            return $overrideUrl;
        }

        $defaultAsset = app(WebsiteImageCatalog::class)->defaultForSlot(
            "{$page}.hero.primary",
            (string) data_get($template, 'key', '')
        );
        $defaultUrl = trim((string) ($defaultAsset['local_path'] ?? ''));

        return $defaultUrl !== '' ? $defaultUrl : (string) data_get($template, 'hero_image_path', '');
    }

    /**
     * @param  array<string, mixed>  $template
     */
    private function pageSupportingImage(Gym $gym, string $slotId, array $template, string $fallback = ''): string
    {
        $slotUrl = $this->assignedSlotUrl($gym, $slotId);

        if ($slotUrl !== null) {
            return $slotUrl;
        }

        $defaultAsset = app(WebsiteImageCatalog::class)->defaultForSlot(
            $slotId,
            (string) data_get($template, 'key', '')
        );
        $defaultUrl = trim((string) ($defaultAsset['local_path'] ?? ''));

        return $defaultUrl !== '' ? $defaultUrl : $fallback;
    }

    private function assignedSlotUrl(Gym $gym, string $slotId): ?string
    {
        $assignments = data_get($gym->settings, 'website.media.assignments', []);

        if (! is_array($assignments)) {
            return null;
        }

        $assignment = $assignments[$slotId] ?? null;

        if (! is_array($assignment)) {
            return null;
        }

        $source = trim((string) ($assignment['source'] ?? ''));
        $assetId = trim((string) ($assignment['asset_id'] ?? ''));

        if ($source === 'catalog' && $assetId !== '') {
            $asset = app(WebsiteImageCatalog::class)->find($assetId);
            $path = trim((string) ($asset['local_path'] ?? ''));

            return $path !== '' ? $path : null;
        }

        if ($source === 'library' && $assetId !== '') {
            $library = data_get($gym->settings, 'website.media.library', []);

            if (! is_array($library)) {
                return null;
            }

            foreach ($library as $asset) {
                if (! is_array($asset) || (string) ($asset['id'] ?? '') !== $assetId) {
                    continue;
                }

                $previewUrl = trim((string) ($asset['preview_url'] ?? ''));

                if ($previewUrl !== '') {
                    return $previewUrl;
                }

                $path = trim((string) ($asset['path'] ?? ''));

                return $path !== '' ? Storage::disk('public')->url($path) : null;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $template
     * @return array<string, array<string, mixed>>
     */
    private function pages(
        Gym $gym,
        array $template,
        Collection $plans,
        Collection $classes,
        bool $hasPublicContact,
    ): array {
        $supportedPages = array_map('strval', (array) data_get($template, 'supported_pages', []));
        $availability = [
            'home' => true,
            'facilities' => true,
            'classes' => $classes->isNotEmpty(),
            'memberships' => $plans->isNotEmpty(),
            'contact' => $hasPublicContact,
        ];

        $pages = [];

        foreach (['home', 'facilities', 'classes', 'memberships', 'contact'] as $page) {
            $enabled = (bool) data_get($gym->settings, "website.pages.{$page}.enabled", true);
            $supported = in_array($page, $supportedPages, true);
            $available = (bool) ($availability[$page] ?? false);

            $pages[$page] = [
                'key' => $page,
                'label' => Lang::has('website.pages.'.$page)
                    ? __('website.pages.'.$page)
                    : Str::headline($page),
                'href' => $this->tenantPagePath($page === 'home' ? '/' : '/'.$page),
                'enabled' => $enabled,
                'available' => $available,
                'supported' => $supported,
                'visible' => $enabled && $available && $supported,
            ];
        }

        return $pages;
    }

    /**
     * @return Collection<int, array<string, string>>
     */
    private function openingHours(Gym $gym): Collection
    {
        $openingHours = data_get($gym->opening_hours, null);
        if (! is_array($openingHours)) {
            $openingHours = is_array($gym->settings) ? (array) data_get($gym->settings, 'opening_hours', []) : [];
        }

        $orderedDays = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

        // A gym that runs around the clock says so once, instead of listing
        // seven identical rows.
        $open24Hours = (bool) data_get($gym->settings, 'general.open_24_hours', false);

        return collect($orderedDays)
            ->filter(fn (string $day): bool => is_array($openingHours[$day] ?? null))
            ->map(function (string $day) use ($openingHours, $open24Hours): array {
                $entry = (array) $openingHours[$day];
                $closed = (bool) ($entry['closed'] ?? false);
                $open = trim((string) ($entry['open'] ?? ''));
                $close = trim((string) ($entry['close'] ?? ''));

                if ($open24Hours) {
                    return [
                        'day' => ucfirst($day),
                        'hours' => __('website.opening_hours.open_24_hours'),
                    ];
                }

                return [
                    'day' => ucfirst($day),
                    'hours' => $closed || $open === '' || $close === '' ? __('website.opening_hours.closed') : "{$open} - {$close}",
                ];
            })
            ->values();
    }

    private function hasPublicContact(Gym $gym, Collection $openingHours): bool
    {
        return trim((string) ($gym->email ?? '')) !== ''
            || trim((string) ($gym->phone ?? '')) !== ''
            || trim((string) ($gym->website ?? '')) !== ''
            || trim((string) $gym->full_address) !== ''
            || $openingHours->isNotEmpty();
    }

    /**
     * @return array<int, array<string, scalar|null>>
     */
    private function publicPaymentMethods(Gym $gym): array
    {
        $methods = [];

        if ($this->paymentAvailability->methodIsAvailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'gocardless')) {
            $methods[] = [
                'key' => 'gocardless',
                'payment_method' => 'direct_debit',
                'label' => __('website.payment_methods.gocardless.label'),
                'description' => __('website.payment_methods.gocardless.description'),
                'checkout_supported' => true,
                'path_hint' => $this->tenantPagePath('/memberships/checkout'),
            ];
        }

        if ($this->paymentAvailability->methodIsAvailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'stripe')) {
            $methods[] = [
                'key' => 'stripe',
                'payment_method' => 'stripe',
                'label' => __('website.payment_methods.stripe.label'),
                'description' => __('website.payment_methods.stripe.description'),
                'checkout_supported' => true,
                'path_hint' => $this->tenantPagePath('/memberships/checkout'),
            ];
        }

        if ($this->paymentAvailability->methodIsAvailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'paypal')) {
            $methods[] = [
                'key' => 'paypal',
                'payment_method' => 'paypal',
                'label' => __('website.payment_methods.paypal.label'),
                'description' => __('website.payment_methods.paypal.description'),
                'checkout_supported' => true,
                'path_hint' => $this->tenantPagePath('/memberships/checkout'),
            ];
        }

        if ((bool) data_get($gym->settings, 'payments.providers.cash.enabled', false)) {
            $methods[] = [
                'key' => 'cash',
                'payment_method' => 'cash',
                'label' => __('website.payment_methods.cash.label'),
                'description' => __('website.payment_methods.cash.description'),
                'checkout_supported' => true,
                'path_hint' => $this->tenantPagePath('/memberships/checkout'),
            ];
        }

        return $methods;
    }

    private function tenantPagePath(string $path): string
    {
        $locale = app(LocaleResolver::class)->toUrlSegment(app()->getLocale());

        return '/'.$locale.($path === '/' ? '' : $path);
    }
}
