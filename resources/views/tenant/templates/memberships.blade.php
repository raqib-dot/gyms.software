@extends('tenant.templates.layout')

@section('content')
    @php
        $publicPaymentMethodLabels = collect((array) data_get($website, 'availability.public_payment_methods', []))
            ->filter(fn (mixed $method): bool => is_array($method) && filled($method['label'] ?? null))
            ->map(fn (array $method): string => (string) $method['label'])
            ->unique()
            ->values()
            ->all();
    @endphp
    <section class="hero-frame subpage-hero">
        <div class="subpage-copy">
            <span class="pill eyebrow-pill">{{ __('website.pages.memberships') }}</span>
            <p class="eyebrow">{{ $website['hero']['eyebrow'] }}</p>
            <h1 class="display display-roomy">{{ $website['content']['memberships']['hero']['heading'] }}</h1>
            <p class="lede">{{ $website['content']['memberships']['hero']['subheading'] }}</p>

            <div class="stat-grid">
                <div class="stat-card">
                    <span class="stat-label">{{ __('website.ui.membership_plans') }}</span>
                    <span class="stat-value">{{ count($website['plans']) }}</span>
                </div>
                <div class="stat-card">
                    <span class="stat-label">{{ __('website.ui.template') }}</span>
                    <span class="stat-value">{{ $template['name'] }}</span>
                </div>
                <div class="stat-card">
                    <span class="stat-label">{{ __('website.ui.enquiries') }}</span>
                    <span class="stat-value">{{ $website['gym']['email'] !== '' ? $website['gym']['email'] : $website['gym']['phone'] }}</span>
                </div>
            </div>
        </div>

        <div class="media-shell media-tall">
            <img src="{{ $website['content']['memberships']['hero']['media_url'] }}" alt="{{ $template['name'] }} memberships presentation">
            <div class="media-overlay"></div>
            <div class="media-badge">
                <strong>{{ __('website.ui.member_ready') }}</strong>
                <span>{{ __('website.ui.plan_compare_confidence') }}</span>
            </div>
        </div>
    </section>

    <section class="subpage-grid">
        <article class="section-card">
            <p class="section-label">{{ __('website.ui.membership_plans') }}</p>
            <div class="list-grid">
                @foreach ($website['plans'] as $plan)
                    @php
                        $featureHighlights = collect((array) ($plan['feature_highlights'] ?? []))
                            ->map(fn (mixed $feature): string => trim((string) $feature))
                            ->filter()
                            ->values()
                            ->all();
                        $paymentTerms = collect((array) ($plan['payment_terms'] ?? []))
                            ->map(fn (mixed $term): string => trim((string) $term))
                            ->filter()
                            ->values()
                            ->all();
                        $planAudience = (string) data_get($plan, 'audience', 'anyone');
                    @endphp
                    <div class="list-card">
                        <h3>{{ $plan['name'] }}</h3>
                        <div class="plan-price">
                            {{ $plan['price'] }}
                            @if ($plan['billing'] !== '')
                                <span>/ {{ $plan['billing'] }}</span>
                            @endif
                        </div>

                        @if ($plan['badge'] !== '')
                            <div class="pill-row" style="margin-top: 0.8rem;">
                                <span class="pill">{{ $plan['badge'] }}</span>
                            </div>
                        @endif

                        @if ($planAudience !== 'anyone')
                            <div class="pill-row" style="margin-top: 0.8rem;">
                                <span class="pill">{{ __('website.ui.plan_audience_'.$planAudience) }}</span>
                            </div>
                        @endif

                        @if ($plan['description'] !== '')
                            <p>{{ $plan['description'] }}</p>
                        @endif

                        @if ($featureHighlights !== [])
                            <div style="margin-top: 0.8rem;">
                                <p class="section-label" style="margin-bottom: 0.35rem;">{{ __('website.ui.plan_features') }}</p>
                                <ul style="display: grid; gap: 0.25rem; margin: 0; padding-left: 1rem;">
                                    @foreach ($featureHighlights as $feature)
                                        <li>{{ $feature }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @if ($paymentTerms !== [])
                            <div style="margin-top: 0.8rem;">
                                <p class="section-label" style="margin-bottom: 0.35rem;">{{ __('website.ui.payment_terms') }}</p>
                                <ul style="display: grid; gap: 0.25rem; margin: 0; padding-left: 1rem;">
                                    @foreach ($paymentTerms as $term)
                                        <li>{{ $term }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @if (!empty($plan['checkout_path']))
                            <div class="pill-row" style="margin-top: 1rem;">
                                <a href="{{ $plan['checkout_path'] }}" class="pill" style="text-decoration: none;">{{ __('website.ui.join_this_plan') }}</a>
                                @foreach ($publicPaymentMethodLabels as $methodLabel)
                                    <span class="pill">{{ __('website.ui.method_available', ['method' => $methodLabel]) }}</span>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </article>

        <aside class="section-card stack">
            <div>
                <p class="section-label">{{ __('website.ui.positioning') }}</p>
                <h2 class="section-title">{{ $template['headline'] }}</h2>
                <p class="section-copy">{{ $template['supporting'] }}</p>
            </div>

            <div class="stack">
                @foreach ($template['gallery_tags'] as $tag)
                    <div class="mini-card">
                        <strong class="mini-label">{{ $tag }}</strong>
                        <p>{{ __('website.ui.plan_benefits_quickly') }}</p>
                    </div>
                @endforeach
            </div>
        </aside>
    </section>
@endsection
