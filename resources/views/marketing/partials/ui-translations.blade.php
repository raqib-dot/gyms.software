@once
    @php
        $marketingUiRoute = (string) request()->route()?->getName();
        $marketingUiTranslations = (array) __('marketing-waitlist.text');
        if (in_array($marketingUiRoute, ['home', 'home.localized'], true)) {
            $marketingUiTranslations = array_replace((array) __('marketing-shell.text'), (array) __('home-page.text'), $marketingUiTranslations);
        }
        if (str_starts_with($marketingUiRoute, 'features') || str_starts_with($marketingUiRoute, 'solutions')) {
            $marketingUiTranslations = array_replace((array) __('marketing-ui'), $marketingUiTranslations);
        }
        if (in_array($marketingUiRoute, ['contact', 'contact.localized'], true)) {
            $marketingUiTranslations = array_replace($marketingUiTranslations, (array) __('contact-page.text'));
        }
    @endphp
    <script id="marketing-ui-translations" type="application/json" @cspNonce>{!! json_encode($marketingUiTranslations, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
@endonce
