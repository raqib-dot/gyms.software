@php
    $isAuthenticatedShell = auth()->check() && !($forceGuestLayout ?? false);
    $localeResolver = app(\App\Services\LocaleResolver::class);
    $localeSegment = $localeResolver->toUrlSegment(app()->getLocale());
    $homeUrl = \Illuminate\Support\Facades\Route::has('home.localized')
        ? route('home.localized', ['locale' => $localeSegment])
        : '/';
    $solutionsUrl = \Illuminate\Support\Facades\Route::has('solutions.localized')
        ? route('solutions.localized', ['locale' => $localeSegment])
        : null;
    $featuresUrl = \Illuminate\Support\Facades\Route::has('features.localized')
        ? route('features.localized', ['locale' => $localeSegment])
        : null;
    $pricingUrl = \Illuminate\Support\Facades\Route::has('pricing.localized')
        ? route('pricing.localized', ['locale' => $localeSegment])
        : null;
    $privacyUrl = \Illuminate\Support\Facades\Route::has('privacy.localized')
        ? route('privacy.localized', ['locale' => $localeSegment])
        : route('privacy');
    $termsUrl = \Illuminate\Support\Facades\Route::has('terms.localized')
        ? route('terms.localized', ['locale' => $localeSegment])
        : route('terms');
    $contactUrl = \Illuminate\Support\Facades\Route::has('contact.localized')
        ? route('contact.localized', ['locale' => $localeSegment])
        : route('contact');

    // A gym's own host does not serve the platform's marketing and legal pages
    // (those routes answer 404 there), so its footer carries the gym's name
    // and only the links that host has.
    $footerHostContext = app()->bound(\App\Support\TenantHostContext::class)
        ? app(\App\Support\TenantHostContext::class)
        : null;
    $footerGym = $footerHostContext?->isTenantHost() ? $footerHostContext->gym : null;
    if ($footerGym) {
        $solutionsUrl = $featuresUrl = $pricingUrl = $privacyUrl = $termsUrl = null;
    }
@endphp
@unless($isAuthenticatedShell)
<footer class="border-t border-slate-200 bg-white py-10">
    <div class="mx-auto flex flex-col items-center justify-between gap-4 px-5 text-sm text-slate-500 sm:px-8 md:flex-row">
        <a href="{{ $homeUrl }}" class="inline-flex items-center gap-3" title="Home" aria-label="Home">
            @if($footerGym)
                @if($footerGym->public_logo_url)
                    <img src="{{ $footerGym->public_logo_url }}" alt="" class="h-8 w-auto">
                @endif
                <span>&copy; {{ date('Y') }} {{ $footerGym->name }}. {{ __('marketing.footer.rights_reserved') }}</span>
            @else
                <img src="{{ asset('images/logo-black.png') }}" alt="Gyms Software" class="h-8 w-auto">
                <span>&copy; {{ date('Y') }} {{ config('app.name', 'Gyms Software') }}. {{ __('marketing.footer.rights_reserved') }}</span>
            @endif
        </a>
        <nav class="flex flex-wrap justify-center gap-x-6 gap-y-3" aria-label="Footer">
            @if($solutionsUrl)<a href="{{ $solutionsUrl }}" class="hover:text-blue-600 transition-colors">Solutions</a>@endif
            @if($featuresUrl)<a href="{{ $featuresUrl }}" class="hover:text-blue-600 transition-colors">Features</a>@endif
            @if($pricingUrl)<a href="{{ $pricingUrl }}" class="hover:text-blue-600 transition-colors">Pricing</a>@endif
            <a href="{{ $contactUrl }}" class="hover:text-blue-600 transition-colors">{{ __('marketing.footer.contact') }}</a>
            @if($privacyUrl)<a href="{{ $privacyUrl }}" class="hover:text-blue-600 transition-colors">{{ __('marketing.footer.privacy') }}</a>@endif
            @if($termsUrl)<a href="{{ $termsUrl }}" class="hover:text-blue-600 transition-colors">{{ __('marketing.footer.terms') }}</a>@endif
        </nav>
    </div>
</footer>
@endunless
