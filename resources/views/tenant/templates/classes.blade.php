@extends('tenant.templates.layout')

@section('content')
    <section class="hero-frame subpage-hero">
        <div class="subpage-copy">
            <span class="pill eyebrow-pill">{{ __('website.pages.classes') }}</span>
            <p class="eyebrow">{{ $website['hero']['eyebrow'] }}</p>
            <h1 class="display display-roomy">{{ $website['content']['classes']['hero']['heading'] }}</h1>
            <p class="lede">{{ $website['content']['classes']['hero']['subheading'] }}</p>

            <div class="stat-grid">
                <div class="stat-card">
                    <span class="stat-label">{{ __('website.ui.featured_classes') }}</span>
                    <span class="stat-value">{{ count($website['classes']) }}</span>
                </div>
                <div class="stat-card">
                    <span class="stat-label">{{ __('website.ui.template') }}</span>
                    <span class="stat-value">{{ $template['name'] }}</span>
                </div>
                <div class="stat-card">
                    <span class="stat-label">{{ __('website.pages.contact') }}</span>
                    <span class="stat-value">{{ $website['gym']['phone'] !== '' ? $website['gym']['phone'] : $website['gym']['email'] }}</span>
                </div>
            </div>
        </div>

        <div class="media-shell media-tall">
            <img src="{{ $website['content']['classes']['hero']['media_url'] }}" alt="{{ $template['name'] }} training environment">
            <div class="media-overlay"></div>
            <div class="floating-note">
                <strong>{{ __('website.ui.schedule_first') }}</strong>
                @if (!empty($website['classes'][0]['next_session']))
                    <span>{{ __('website.ui.next_featured_session') }} {{ $website['classes'][0]['next_session'] }}</span>
                @else
                    <span>{{ __('website.ui.fresh_classes_added') }}</span>
                @endif
            </div>
        </div>
    </section>

    <section class="subpage-grid">
        <article class="section-card">
            <p class="section-label">{{ __('website.ui.upcoming_sessions') }}</p>
            <div class="list-grid">
                @foreach ($website['classes'] as $class)
                    <div class="list-card">
                        <h3>{{ $class['name'] }}</h3>

                        @if ($class['description'] !== '')
                            <p>{{ $class['description'] }}</p>
                        @endif

                        <div class="list-meta">
                            @if ($class['duration'] !== '')
                                <span>{{ $class['duration'] }}</span>
                            @endif
                            @if ($class['next_session'])
                                <span>{{ __('website.ui.next_session') }} {{ $class['next_session'] }}</span>
                            @endif
                            @if ($class['location'] !== '')
                                <span>{{ $class['location'] }}</span>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </article>

        <aside class="section-card stack">
            <div>
                <p class="section-label">{{ __('website.ui.why_members_book_here') }}</p>
                <h2 class="section-title">{{ $template['headline'] }}</h2>
                <p class="section-copy">{{ $template['supporting'] }}</p>
            </div>

            <div class="stack">
                @foreach ($template['highlights'] as $highlight)
                    <div class="feature-card">
                        <h3>{{ $highlight }}</h3>
                        <p>{{ __('website.ui.class_scan_compare_book') }}</p>
                    </div>
                @endforeach
            </div>
        </aside>
    </section>
@endsection
