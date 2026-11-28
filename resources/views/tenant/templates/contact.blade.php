@extends('tenant.templates.layout')

@section('content')
    <section class="hero-frame subpage-hero">
        <div class="subpage-copy">
            <span class="pill eyebrow-pill">{{ __('website.pages.contact') }}</span>
            <p class="eyebrow">{{ $website['hero']['eyebrow'] }}</p>
            <h1 class="display display-roomy">{{ $website['content']['contact']['hero']['heading'] }}</h1>
            <p class="lede">{{ $website['content']['contact']['hero']['subheading'] }}</p>

            <div class="button-row">
                @if ($website['gym']['phone'] !== '')
                    <a class="button button-primary" href="tel:{{ preg_replace('/\s+/', '', $website['gym']['phone']) }}">{{ $website['gym']['phone'] }}</a>
                @endif
                <a class="button button-secondary" href="#contact-enquiry-form">{{ __('website.ui.send_enquiry') }}</a>
            </div>
        </div>

        <div class="media-shell media-tall">
            <img src="{{ $website['content']['contact']['hero']['media_url'] }}" alt="{{ $template['name'] }} contact presentation">
            <div class="media-overlay"></div>
            <div class="floating-note">
                <strong>{{ __('website.ui.find_us') }}</strong>
                @if ($website['gym']['full_address'] !== '')
                    <span>{{ $website['gym']['full_address'] }}</span>
                @else
                    <span>{{ __('website.ui.contact_details_soon') }}</span>
                @endif
            </div>
        </div>
    </section>

    <section class="subpage-grid">
        <article class="section-card">
            <p class="section-label">{{ __('website.ui.details') }}</p>
            <div class="contact-list">
                @if ($website['gym']['phone'] !== '')
                    <div class="contact-card">
                        <h3>{{ __('website.ui.phone') }}</h3>
                        <p>{{ $website['gym']['phone'] }}</p>
                    </div>
                @endif

                @if ($website['gym']['website'] !== '')
                    <div class="contact-card">
                        <h3>{{ __('website.ui.website') }}</h3>
                        <p>{{ $website['gym']['website'] }}</p>
                    </div>
                @endif

                @if ($website['gym']['full_address'] !== '')
                    <div class="contact-card">
                        <h3>{{ __('website.ui.address') }}</h3>
                        <p>{{ $website['gym']['full_address'] }}</p>
                    </div>
                @endif

                @include('tenant.templates.partials.contact-enquiry-form')
            </div>
        </article>

        <aside class="section-card stack">
            <div>
                <p class="section-label">{{ __('website.ui.opening_hours') }}</p>
                <h2 class="section-title">{{ __('website.ui.before_first_visit_title') }}</h2>
                <p class="section-copy">{{ __('website.ui.before_first_visit_copy') }}</p>
            </div>

            <div class="hours-list">
                @foreach ($website['gym']['opening_hours'] as $row)
                    <div class="contact-card">
                        <h3>{{ $row['day'] }}</h3>
                        <p>{{ $row['hours'] }}</p>
                    </div>
                @endforeach
            </div>
        </aside>
    </section>
@endsection
