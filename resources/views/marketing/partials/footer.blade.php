@php
    $shellCopy = __('marketing-shell.text');
    $shellText = static fn (string $text): string => is_array($shellCopy) ? ($shellCopy[$text] ?? $text) : $text;
    $localeResolver = app(\App\Services\LocaleResolver::class);
    $footerLocale = $localeResolver->toUrlSegment(app()->getLocale());

    $footerHome = route('home.localized', ['locale' => $footerLocale]);
    $footerGroups = \App\Support\Marketing\FooterNavigation::groups($footerLocale);
@endphp
@include('marketing.partials.logo-variant-styles')
<footer class="mk-footer">
    <div class="mk-container">
        <div class="mk-footer-grid">
            <div class="mk-footer-brand">
                <a href="{{ $footerHome }}" title="{{ $shellText('Home') }}" aria-label="{{ $shellText('Home') }}">
                    <img src="{{ asset('images/logo-white.png') }}?v={{ filemtime(public_path('images/logo-white.png')) }}" alt="Gyms Software" data-logo-variant="white">
                    <img src="{{ asset('images/logo-black.png') }}?v={{ filemtime(public_path('images/logo-black.png')) }}" alt="Gyms Software" data-logo-variant="black">
                </a>
                <p class="mk-footer-tagline">{{ $shellText('All-in-one gym management software.') }}</p>
            </div>
            @foreach($footerGroups as $group)
                <div class="mk-footer-col">
                    <h4>{{ $shellText($group['title']) }}</h4>
                    <ul>
                        @foreach($group['links'] as $link)
                            <li><a href="{{ $link['href'] }}">{{ $shellText($link['label']) }}</a></li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
        </div>
        <div class="mk-footer-bottom">
            <span>&copy; {{ now()->year }} gyms.software</span>
            <span>{{ $shellText('All rights reserved.') }}</span>
        </div>
    </div>
</footer>
