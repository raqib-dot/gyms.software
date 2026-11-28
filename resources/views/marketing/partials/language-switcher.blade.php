@php
    $shellCopy = __('marketing-shell.text');
    $shellText = static fn (string $text): string => is_array($shellCopy) ? ($shellCopy[$text] ?? $text) : $text;
    /**
     * Rendered twice per page (nav bar + mobile drawer), so the id is passed in
     * rather than baked in.
     *
     * @var string $switcherId
     */
    $localeResolver = app(\App\Services\LocaleResolver::class);
    $currentLocaleSegment = $localeResolver->toUrlSegment(app()->getLocale());
    $supportedLocales = $localeResolver->supportedLocales();
    $localeFlags = (array) config('localization.locale_flags', []);
    $localeLabels = (array) config('localization.locale_labels', []);
    $localeUrls = \App\Support\Marketing\LocaleNavigation::urls(request(), $localeResolver);
@endphp

<div class="{{ $formClass ?? 'mk-nav-lang-form' }}">
    <label class="mk-lang mk-lang-native" id="{{ $switcherId }}" aria-label="{{ $shellText('Language') }}">
        <span class="mk-lang-value" dir="ltr" aria-hidden="true">{{ $localeFlags[app()->getLocale()] ?? '🌐' }} {{ strtoupper($localeResolver->toHreflang(app()->getLocale())) }}</span>
        <select name="locale" data-language-navigation autocomplete="off" dir="ltr" aria-label="{{ $shellText('Language') }}">
            @foreach($supportedLocales as $locale)
                @php
                    $hreflang = $localeResolver->toHreflang($locale);
                    $segment  = $localeResolver->toUrlSegment($locale);
                    $isCurrent = $segment === $currentLocaleSegment;
                @endphp
                <option value="{{ $locale }}" data-locale-url="{{ $localeUrls[$locale] }}"{{ $isCurrent ? ' selected' : '' }}>
                    {{ $localeFlags[$locale] ?? '🌐' }} {{ $localeLabels[$locale] ?? strtoupper($hreflang) }}
                </option>
            @endforeach
        </select>
    </label>
    <noscript>
        @once
            <style @cspNonce>
                .mk-lang-native { display: none; }
                .mk-nav .mk-nav-lang-form { display: contents; }
                .mk-lang-fallback { position: relative; }
                .mk-lang-fallback summary { cursor: pointer; }
                .mk-lang-fallback ul { position: absolute; top: 100%; right: 0; min-width: 160px; max-height: 320px; overflow: auto; padding: 12px; background: var(--gs-surface, #fff); border: 1px solid var(--gs-border, #dbeafe); border-radius: 12px; }
                .mk-lang-fallback a { display: block; padding: 6px; }
            </style>
        @endonce
        <details class="mk-lang mk-lang-fallback">
            <summary>{{ $shellText('Language') }}</summary>
            <ul>
                @foreach($supportedLocales as $locale)
                    <li><a href="{{ $localeUrls[$locale] }}" hreflang="{{ $localeResolver->toHreflang($locale) }}" lang="{{ $localeResolver->toHreflang($locale) }}" dir="auto"><span class="mk-lang-flag" aria-hidden="true">{{ $localeFlags[$locale] ?? '🌐' }}</span> {{ $localeLabels[$locale] ?? $locale }}</a></li>
                @endforeach
            </ul>
        </details>
    </noscript>
</div>
