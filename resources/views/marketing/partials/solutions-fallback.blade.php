@php
    $shellCopy = __('marketing-shell.text');
    $shellText = static fn (string $text): string => is_array($shellCopy) ? ($shellCopy[$text] ?? $text) : $text;
@endphp

{{-- No-JS / SEO fallback for the React solutions page. Rendered inside
     #marketing-solutions-fallback and removed once React mounts.
     Expects: $personas, $benefits, $demoChecklist, $marketingGymLogos,
     $contactLocalizedUrl, $signupUrl, $currentLocaleSegment. --}}

<section class="mk-section sol-hero-v2">
    <div class="mk-container">
        <div class="sol-hero-grid">
            <div class="sol-hero-copy">
                <span class="mk-eyebrow">{{ $shellText('Solutions for every fitness business') }}</span>
                <h1 class="sol-hero-title">{{ $shellText('Software solutions for') }} <span class="mk-gradient">{{ $shellText('every fitness business.') }}</span></h1>
                <p class="mk-lede">{{ $shellText('Whether you run a gym, studio, PT business or multi-location brand, gyms.software gives you the tools to grow, manage and delight your members — all in one powerful platform.') }}</p>
                <div class="mk-hero-actions">
                    <a href="#personas" class="mk-btn mk-btn-primary">{{ $shellText('Explore solutions') }}</a>
                    <a href="{{ $contactLocalizedUrl }}" class="mk-btn mk-btn-secondary">{{ $shellText('Book a demo') }}</a>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="mk-section sol-personas-section" id="personas">
    <div class="mk-container">
        <div class="sol-persona-grid-v2">
            @foreach($personas as $p)
                <article class="sol-persona-v2" id="solution-{{ $p['id'] }}">
                    <div class="sol-persona-content">
                        <div class="mk-icon-tile">@include('partials.icons.' . $p['icon'])</div>
                        <h3>{{ $p['title'] }}</h3>
                        <p>{{ $p['pitch'] }}</p>
                        <ul>
                            @foreach($p['bullets'] as $b)
                                <li>
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                                    <span>{{ $b }}</span>
                                </li>
                            @endforeach
                        </ul>
                        <a href="{{ $p['cta_url'] }}" class="sol-persona-cta">{{ $shellText('View solution') }}</a>
                    </div>
                    <div class="sol-persona-photo" role="img" aria-label="{{ $p['image_alt'] }}" style="background-image:url('{{ $p['image'] }}')"></div>
                </article>
            @endforeach
        </div>
    </div>
</section>

<section class="mk-section sol-benefits-section" style="padding-top:0">
    <div class="mk-container">
        <div class="mk-section-head">
            <span class="mk-eyebrow">{{ $shellText('Why gyms choose gyms.software') }}</span>
        </div>

        <div class="sol-benefits-grid">
            @foreach($benefits as $b)
                <div class="sol-benefit">
                    <span class="sol-benefit-icon">@include('partials.icons.' . $b['icon'])</span>
                    <h3>{{ $b['title'] }}</h3>
                    <p>{{ $b['body'] }}</p>
                </div>
            @endforeach
        </div>
    </div>
</section>

<section class="mk-section sol-demo-section">
    <div class="mk-container">
        <div class="sol-demo-card">
            <div class="sol-demo-copy">
                <span class="mk-eyebrow">{{ $shellText('See it in action') }}</span>
                <h2 class="mk-h2">{{ $shellText('A platform that fits') }} <span class="mk-gradient">{{ $shellText('your world.') }}</span></h2>
                <p>{{ $shellText('Take a live walkthrough of gyms.software and see how it can work for your business.') }}</p>
                <ul class="sol-demo-list">
                    @foreach($demoChecklist as $item)
                        <li>
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                            <span>{{ $item }}</span>
                        </li>
                    @endforeach
                </ul>
                <div class="sol-demo-actions">
                    <a href="{{ $contactLocalizedUrl }}" class="mk-btn mk-btn-primary">{{ $shellText('Book live demo') }}</a>
                    <x-signup-cta :href="$signupUrl" class="mk-btn mk-btn-secondary">{{ $shellText('Start 14-day trial') }}</x-signup-cta>
                </div>
            </div>
        </div>
    </div>
</section>

@if($marketingGymLogos->isNotEmpty())
<section class="mk-section sol-trust-section" style="padding-top:0">
    <div class="mk-container">
        <p class="sol-trust-label">{{ $shellText('Gyms running on gyms.software') }}</p>
        <div class="sol-trust-logos">
            @foreach($marketingGymLogos as $gym)
                @if($gym->public_logo_url)
                    <img src="{{ $gym->public_logo_url }}" alt="{{ $gym->name }}" class="sol-trust-logo-img" loading="lazy" decoding="async">
                @endif
            @endforeach
        </div>
    </div>
</section>
@endif

<section class="mk-section" id="trial">
    <div class="mk-container">
        <div class="mk-final-card sol-final-card">
            <h2 class="mk-h2">{{ $shellText('Ready to find your') }} <span class="mk-gradient">{{ $shellText('perfect solution?') }}</span></h2>
            <p>{{ $shellText('Join thousands of fitness businesses already growing with gyms.software.') }}</p>
            <div class="sol-cta-actions">
                <a href="{{ $contactLocalizedUrl }}" class="mk-btn mk-btn-primary mk-btn-lg">{{ $shellText('Book live demo') }}</a>
            </div>
        </div>
    </div>
</section>
