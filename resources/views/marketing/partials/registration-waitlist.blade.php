{{--
    Settings for the "Notify me when registration is open" form. Any element marked
    data-registration-waitlist opens it (resources/js/app.js). The navigation includes
    this partial, so every marketing page has it.
--}}
@once
    @include('marketing.partials.ui-translations')
    @php
        // The contact form's rule: Turnstile guards the waitlist form once an admin
        // has configured it, and never in local or test runs.
        $waitlistTurnstileActive = (bool) config('services.cloudflare_turnstile.enabled', false)
            && trim((string) config('services.cloudflare_turnstile.sitekey', '')) !== ''
            && ! app()->environment(['local', 'testing']);
        $waitlistLocale = app(\App\Services\LocaleResolver::class)->toUrlSegment(app()->getLocale());
        $waitlistSettings = [
            'submitUrl' => route('registration-waitlist.submit.localized', ['locale' => $waitlistLocale], absolute: false),
            'csrf' => csrf_token(),
            'turnstile' => [
                'enabled' => $waitlistTurnstileActive,
                'sitekey' => $waitlistTurnstileActive ? (string) config('services.cloudflare_turnstile.sitekey') : '',
            ],
        ];
    @endphp
    <script id="registration-waitlist-props" type="application/json" @cspNonce>{!! json_encode($waitlistSettings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) !!}</script>
@endonce
