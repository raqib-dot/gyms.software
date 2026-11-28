{{-- The same copy, links and registration rules remain usable without JavaScript. --}}
<div class="fx-page">
    <div class="fx-grid-motif" aria-hidden="true"></div>
    <div class="fx-container">
        <section class="fx-hero" aria-labelledby="fx-hero-title">
            <div class="fx-hero-copy">
                <span class="fx-eyebrow"><span aria-hidden="true"></span>{{ $copy['eyebrow'] }}</span>
                <h1 id="fx-hero-title">{{ $copy['hero']['title'] }} <span>{{ $copy['hero']['highlight'] }}</span></h1>
                <p>{{ $copy['hero']['body'] }}</p>
                <div class="fx-actions">
                    @if($featuresPayload['signup']['open'])
                        <a class="fx-button fx-button-primary" href="{{ $signupUrl }}">{{ $copy['trialLabel'] }} <span aria-hidden="true">→</span></a>
                    @else
                        <x-registration-waitlist-button class="fx-button fx-button-primary" :label="$featuresPayload['signup']['closedMessage']" />
                    @endif
                    <a class="fx-button fx-button-secondary" href="{{ $pricingLocalizedUrl }}">{{ $copy['pricingLabel'] }}</a>
                </div>
                <ul class="fx-trust">@foreach($copy['hero']['notes'] as $note)<li><span class="fx-tick" aria-hidden="true">✓</span>{{ $note }}</li>@endforeach</ul>
            </div>
            <div class="fx-menu-wrap">
                <nav class="fx-menu" aria-label="{{ $copy['featuresLabel'] }}">
                    @foreach($featureCategories as $category)
                        <a class="fx-menu-tile" href="#feat-{{ $category['slug'] }}"><span class="fx-icon-tile" aria-hidden="true">@include('partials.icons.'.$category['icon'])</span><span>{{ $category['title'] }}</span></a>
                    @endforeach
                    <a class="fx-menu-tile fx-trial-tile" href="{{ $featuresPayload['signup']['open'] ? $signupUrl : $contactLocalizedUrl }}" @if(!$featuresPayload['signup']['open']) data-registration-waitlist aria-haspopup="dialog" @endif>
                        <span class="fx-trial-price">{{ $trialCommitmentLabel }}</span><span class="fx-trial-term">{{ $copy['trialTerm'] }}</span><span class="fx-trial-action">{{ $featuresPayload['signup']['open'] ? $copy['trialTileAction'] : $featuresPayload['signup']['closedMessage'] }}</span>
                    </a>
                </nav>
            </div>
        </section>
        <section class="fx-cards" aria-label="{{ $copy['featuresLabel'] }}">
            @foreach($featureCategories as $index => $category)
                <article class="fx-card{{ $category['slug'] === 'multi-location' ? ' fx-card-wide' : '' }}" id="feat-{{ $category['slug'] }}" aria-labelledby="fx-{{ $category['slug'] }}-title">
                    <span class="fx-icon-tile" aria-hidden="true">@include('partials.icons.'.$category['icon'])</span>
                    <div class="fx-card-copy"><h2 id="fx-{{ $category['slug'] }}-title">{{ $index + 1 }}. {{ $category['title'] }}</h2><p>{{ $category['description'] }}</p></div>
                    <ul class="fx-checklist">@foreach($category['bullets'] as $bullet)<li><span class="fx-tick" aria-hidden="true">✓</span><span>{{ $bullet }}</span></li>@endforeach</ul>
                    <a class="fx-feature-link" href="{{ $category['href'] }}" aria-label="{{ $category['linkLabel'] }}: {{ $category['title'] }}">{{ $category['linkLabel'] }} <span aria-hidden="true">→</span></a>
                </article>
            @endforeach
        </section>
        <section class="fx-closing" id="trial" aria-labelledby="fx-closing-title">
            <div class="fx-closing-copy"><span class="fx-eyebrow"><span aria-hidden="true"></span>{{ $copy['closing']['eyebrow'] }}</span><h2 id="fx-closing-title">{{ $copy['closing']['title'] }} <span>{{ $trialCommitmentLabel }}.</span></h2><p>{{ $trialCommitmentLabel }} {{ $copy['closing']['body'] }}</p>
                @if($featuresPayload['signup']['open'])
                    <a class="fx-button fx-button-primary" href="{{ $signupUrl }}">{{ $copy['trialLabel'] }} <span aria-hidden="true">→</span></a>
                @else
                    <x-registration-waitlist-button class="fx-button fx-button-primary" :label="$featuresPayload['signup']['closedMessage']" />
                @endif
            </div>
        </section>
    </div>
</div>
