@extends('tenant.templates.layout')

@section('content')
    <section class="hero-card">
        <div>
            <p class="eyebrow">{{ $website['hero']['eyebrow'] }}</p>
            <h1>{{ $website['hero']['heading'] }}</h1>
            <p class="lede">{{ $website['hero']['subheading'] }}</p>

            <div class="hero-actions">
                <a class="button button-primary" href="#discover">{{ $website['hero']['cta_label'] }}</a>
                @if ($website['gym']['phone'] !== '')
                    <a class="button button-secondary" href="tel:{{ preg_replace('/\s+/', '', $website['gym']['phone']) }}">{{ $website['gym']['phone'] }}</a>
                @elseif ($website['gym']['email'] !== '')
                    <a class="button button-secondary" href="mailto:{{ $website['gym']['email'] }}">{{ $website['gym']['email'] }}</a>
                @endif
            </div>
        </div>

        <div class="meta">
            <div class="meta-item">
                <span class="meta-label">{{ __('website.ui.gym') }}</span>
                <strong>{{ $website['gym']['name'] }}</strong>
            </div>
            <div class="meta-item">
                <span class="meta-label">{{ __('website.ui.style') }}</span>
                <strong>{{ $template['name'] }}</strong>
            </div>
            <div class="meta-item">
                <span class="meta-label">{{ __('website.ui.public_pages') }}</span>
                <strong>{{ implode(' / ', $template['supported_pages']) }}</strong>
            </div>
        </div>
    </section>

    <section class="content-grid" id="discover">
        <article class="panel">
            <p class="section-label">{{ __('website.ui.why_members_choose_us') }}</p>
            <h2>{{ $template['headline'] }}</h2>
            <p class="lede">{{ $template['supporting'] }}</p>

            <div class="highlights">
                @foreach ($website['highlights'] as $highlight)
                    <div class="highlight">{{ $highlight }}</div>
                @endforeach
            </div>

            @if ($website['availability']['has_public_memberships'])
                <div class="highlights" style="margin-top: 1.25rem;">
                    <p class="section-label">{{ __('website.pages.memberships') }}</p>
                    @foreach ($website['plans'] as $plan)
                        @php
                            $paymentTerms = collect((array) ($plan['payment_terms'] ?? []))
                                ->map(fn (mixed $term): string => trim((string) $term))
                                ->filter()
                                ->values()
                                ->all();
                        @endphp
                        <div class="highlight">
                            <strong>{{ $plan['name'] }}</strong>
                            <div>{{ $plan['price'] }} / {{ $plan['billing'] }}</div>
                            @if ($plan['description'] !== '')
                                <div>{{ $plan['description'] }}</div>
                            @endif
                            @if ($paymentTerms !== [])
                                <div>{{ $paymentTerms[0] }}</div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif

            @if ($website['availability']['has_public_classes'])
                <div class="highlights" style="margin-top: 1.25rem;">
                    <p class="section-label">{{ __('website.ui.featured_classes') }}</p>
                    @foreach ($website['classes'] as $class)
                        <div class="highlight">
                            <strong>{{ $class['name'] }}</strong>
                            <div>{{ $class['duration'] }}</div>
                            @if ($class['description'] !== '')
                                <div>{{ $class['description'] }}</div>
                            @endif
                            @if ($class['next_session'])
                                <div>{{ __('website.ui.next_session') }} {{ $class['next_session'] }}</div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </article>

        <aside class="panel">
            <p class="section-label">{{ __('website.pages.contact') }}</p>
            <div class="contact-list">
                @if ($website['gym']['email'] !== '')
                    <div class="contact-item">
                        <strong>{{ __('website.ui.email') }}</strong>
                        <span>{{ $website['gym']['email'] }}</span>
                    </div>
                @endif

                @if ($website['gym']['phone'] !== '')
                    <div class="contact-item">
                        <strong>{{ __('website.ui.phone') }}</strong>
                        <span>{{ $website['gym']['phone'] }}</span>
                    </div>
                @endif

                @if ($website['gym']['full_address'] !== '')
                    <div class="contact-item">
                        <strong>{{ __('website.ui.address') }}</strong>
                        <span>{{ $website['gym']['full_address'] }}</span>
                    </div>
                @endif
            </div>
        </aside>
    </section>

@endsection
