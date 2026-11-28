@php
    $localeResolver = app(\App\Services\LocaleResolver::class);
    $locale = $localeResolver->toUrlSegment(app()->getLocale());
    // A part-translated file gets no English fallback from Laravel, so fill its gaps here.
    $copy = array_replace_recursive((array) trans($solutionCopy, [], 'en'), (array) __($solutionCopy));
    $signups = app(\App\Services\SignupAvailabilityService::class);
    $activeNav = $solutionActiveNav ?? 'solutions';
    $marketingFeaturePage = $activeNav === 'features';
    $marketingDefaultTheme = 'light';
    $hideNavigationSignup = true;
    $canonicalUrl = route($solutionRoute, ['locale' => $locale]);
    $featuresUrl = route('features.localized', ['locale' => $locale]);
    $alternates = [];
    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $alternates[$localeResolver->toHreflang($seoLocale)] = route($solutionRoute, ['locale' => $localeResolver->toUrlSegment($seoLocale)]);
    }
    $solutionPayload = [
        'copy' => $copy,
        'signup' => ['open' => $signups->isOpen(), 'closedMessage' => $signups->closedMessage(), 'url' => route('register')],
        'featuresUrl' => $featuresUrl,
        'contactUrl' => route('contact.localized', ['locale' => $locale]),
        'images' => $solutionImages,
    ];
    $solutionPayload = array_merge($solutionPayload, $solutionExtraPayload ?? []);
@endphp

@extends('layouts.public')

@section('title', $copy['title'])
@section('seo')
    <x-seo-meta
        :title="$copy['title']"
        :description="$copy['description']"
        :keywords="__('public-seo.keywords.'.$solutionKey)"
        :image="'images/og/'.($marketingFeaturePage ? 'features' : 'solutions').'-'.$solutionKey.'.jpg'"
        :image-alt="$copy['title']"
        :url="$canonicalUrl"
        :alternates="$alternates"
        :x-default="route($solutionRoute, ['locale' => 'en'])"
    />
@endsection

@push('head')
    @viteReactRefresh
    @vite($solutionEntry)
@endpush

@section('content')
    <div id="marketing-{{ $solutionKey }}-root" hidden></div>
    <div id="marketing-{{ $solutionKey }}-fallback" class="ig-page {{ $solutionClass ?? '' }}">
        <div class="ig-container">
            <section class="ig-hero ig-fallback-hero" aria-labelledby="ig-hero-title">
                <div class="ig-hero-copy">
                    <span class="ig-eyebrow">{{ $copy['hero']['eyebrow'] }}</span>
                    <h1 id="ig-hero-title">{{ $copy['hero']['title'] }} <span>{{ $copy['hero']['highlight'] }}</span></h1>
                    @if(isset($copy['hero']['subtitle']))
                        <p>{{ $copy['hero']['subtitle'] }} {{ $copy['hero']['accent'] }}</p>
                    @endif
                    <p>{{ $copy['hero']['body'] }}</p>
                    <div id="start-trial" class="ig-signup">
                        @if($solutionPayload['signup']['open'])
                            <a href="{{ $solutionPayload['signup']['url'] }}" class="ig-button">{{ $copy['hero']['cta'] }} <span aria-hidden="true">→</span></a>
                        @else
                            <x-registration-waitlist-button :label="$solutionPayload['signup']['closedMessage']" />
                        @endif
                    </div>
                </div>
            </section>
            <nav class="ig-feature-grid" aria-label="{{ $copy['featuresLabel'] }}">
                @foreach($copy['features'] as $feature)
                    <a class="ig-feature" href="#{{ $feature['target'] }}"><h2>{{ $feature['title'] }}</h2><p>{{ $feature['body'] }}</p></a>
                @endforeach
            </nav>
            <div class="ig-sections">
                @foreach($copy['sections'] as $section)
                    <section id="{{ $section['id'] }}" class="ig-section ig-fallback-section" aria-labelledby="{{ $section['id'] }}-title">
                        <div class="ig-section-copy">
                            <span class="ig-eyebrow">{{ $section['eyebrow'] }}</span>
                            <h2 id="{{ $section['id'] }}-title">{{ $section['title'] }} @if(isset($section['highlight']))<span>{{ $section['highlight'] }}</span>@endif</h2>
                            <p>{{ $section['body'] }}</p>
                            <ul class="ig-checklist">@foreach($section['bullets'] as $bullet)<li>{{ $bullet }}</li>@endforeach</ul>
                            <a class="ig-text-link" href="{{ $solutionSectionUrls[$section['id']] ?? $featuresUrl . '#' . $section['anchor'] }}">{{ $section['link'] }} <span aria-hidden="true">→</span></a>
                        </div>
                    </section>
                @endforeach
            </div>
            @if(isset($copy['examples']))
                <section id="examples" class="ig-section ig-fallback-section" aria-labelledby="examples-title">
                    <div class="ig-section-copy">
                        <span class="ig-eyebrow">{{ $copy['examples']['eyebrow'] }}</span>
                        <h2 id="examples-title">{{ $copy['examples']['title'] }}</h2>
                        <p>{{ $copy['examples']['body'] }}</p>
                        <p>{{ $copy['examples']['note'] }}</p>
                    </div>
                </section>
            @endif
            @if(isset($copy['apps']))
                <section id="native-apps" class="ig-benefits" aria-labelledby="native-apps-title">
                    <header class="ig-section-heading"><span class="ig-eyebrow">{{ $copy['apps']['eyebrow'] }}</span><h2 id="native-apps-title">{{ $copy['apps']['title'] }}</h2><p>{{ $copy['apps']['body'] }}</p></header>
                    <div class="ig-benefit-grid">@foreach($copy['apps']['options'] as $option)<article class="ig-benefit"><h3>{{ $option['title'] }}</h3><ul class="ig-checklist">@foreach($option['bullets'] as $bullet)<li>{{ $bullet }}</li>@endforeach</ul></article>@endforeach</div>
                    <a class="ig-text-link" href="{{ $solutionPayload['contactUrl'] }}">{{ $copy['apps']['link'] }} →</a>
                </section>
            @endif
            <section class="ig-benefits" aria-labelledby="ig-benefits-title">
                <header class="ig-section-heading"><span class="ig-eyebrow">{{ $copy['benefits']['eyebrow'] }}</span><h2 id="ig-benefits-title">{{ $copy['benefits']['title'] }}</h2><p>{{ $copy['benefits']['body'] }}</p></header>
                <div class="ig-benefit-grid">@foreach($copy['benefits']['items'] as $benefit)<article class="ig-benefit"><h3>{{ $benefit['title'] }}</h3><p>{{ $benefit['body'] }}</p></article>@endforeach</div>
            </section>
            @if(!empty($copy['workflows']['items']))
            <section class="ig-workflows" aria-labelledby="ig-workflows-title">
                <header class="ig-section-heading"><span class="ig-eyebrow">{{ $copy['workflows']['eyebrow'] }}</span><h2 id="ig-workflows-title">{{ $copy['workflows']['title'] }}</h2></header>
                <div class="ig-workflow-grid">@foreach($copy['workflows']['items'] as $workflow)<article class="ig-workflow"><span>{{ $workflow['time'] }}</span><h3>{{ $workflow['title'] }}</h3><p>{{ $workflow['body'] }}</p></article>@endforeach</div>
            </section>
            @endif
            <section class="ig-closing"><h2>{{ $copy['closing']['title'] }} <span>{{ $copy['closing']['highlight'] }}</span></h2><p>{{ $copy['closing']['body'] }}</p></section>
        </div>
    </div>
    <script id="marketing-{{ $solutionKey }}-props" type="application/json" @cspNonce>{!! json_encode($solutionPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
@endsection
