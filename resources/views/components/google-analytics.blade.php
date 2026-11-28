{{--
    Google Analytics tag. App\Support\GoogleAnalyticsTag decides per request
    whether this page gets the platform tag, the gym's own tag, or nothing.
--}}
@php
    $googleAnalyticsTag = app(\App\Support\GoogleAnalyticsTag::class);
    $googleAnalyticsId = $googleAnalyticsTag->wasRendered()
        ? null
        : $googleAnalyticsTag->measurementIdForRequest(request());

    if ($googleAnalyticsId !== null) {
        $googleAnalyticsTag->markRendered();
    }
@endphp
@if ($googleAnalyticsId !== null)
    <script @cspNonce async src="https://www.googletagmanager.com/gtag/js?id={{ $googleAnalyticsId }}"></script>
    <script @cspNonce>
        window.dataLayer = window.dataLayer || [];
        function gtag() { dataLayer.push(arguments); }
        gtag('js', new Date());
        (function () {
            // Only campaign parameters go to Google. Other query strings on these
            // pages can carry checkout and kiosk hand-off tokens.
            var keep = /^(utm_[a-z_]+|gclid|gbraid|wbraid|dclid)$/i;
            var clean = function (address) {
                try {
                    var url = new URL(address);
                    var query = new URLSearchParams();
                    url.searchParams.forEach(function (value, name) {
                        if (keep.test(name)) {
                            query.append(name, value);
                        }
                    });
                    var search = query.toString();

                    return url.origin + url.pathname + (search === '' ? '' : '?' + search);
                } catch (error) {
                    return '';
                }
            };
            var config = { page_location: clean(window.location.href) };
            if (document.referrer !== '') {
                config.page_referrer = clean(document.referrer);
            }
            gtag('config', @json($googleAnalyticsId), config);
        })();
    </script>
@endif
