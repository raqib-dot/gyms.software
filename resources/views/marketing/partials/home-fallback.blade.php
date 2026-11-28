{{-- Remains useful for crawlers and visitors while the React bundle loads, or when JavaScript is unavailable. --}}
<div class="hp-home">
    <main class="hp-container">
        <section class="hp-hero" aria-labelledby="home-fallback-title">
            <span class="hp-hero-eyebrow">{{ $homeText('All-in-one gym management software') }}</span>
            <h1 id="home-fallback-title">{{ $homeHeroTitle }} <span>{{ $homeHeroHighlight }}</span></h1>
            <p>{{ $homeText('All the tools you need to manage members, take payments, schedule classes and grow your gym — in one connected platform.') }}</p>
            <div class="hp-actions">
                {{-- Opens the waitlist form (resources/js/app.js), like the React page's button. The form needs JavaScript, so without it the contact page takes their details. --}}
                <x-registration-waitlist-button />
            </div>
        </section>
        <section class="hp-platform">
            <div class="hp-section-heading">
                <h2>{{ $homeText('Every part of your gym.') }}<br /><span class="hp-blue">{{ $homeText('One connected platform.') }}</span></h2>
                <p>{{ $homeText('Member management, access control, billing, classes, marketing and reports — all working together.') }}</p>
            </div>
            <div class="hp-feature-grid">
                @foreach(['Owner Dashboard', 'Member CRM & Leads', 'Access Control & Photo Verification', 'Billing & Direct Debit', 'Classes & Scheduling', 'Email & SMS Marketing'] as $module)
                    <article class="hp-feature-card"><h3><a href="{{ $featuresLocalizedUrl }}">{{ $homeText($module) }}</a></h3></article>
                @endforeach
            </div>
        </section>
        @if($homePricingPackages->isNotEmpty())
            <section class="hp-pricing" aria-label="{{ $homeText('Plans and pricing') }}">
                <div class="hp-section-heading"><h2>{{ $homeText('A plan for the gym you run.') }}</h2></div>
                <div class="hp-pricing-grid">
                    @foreach($homePricingPackages as $package)
                        @php
                            [$symbol, $price] = $formatHomePackagePrice($package);
                            $key = trim((string) ($package->id ?: $package->code));
                            $packageSignupUrl = $key !== '' ? route('register', ['package' => $key]) : route('register');
                        @endphp
                        <article class="hp-plan">
                            <h3>{{ $package->name }}</h3><p>{{ $package->description ?: $homeText('Flexible tools for your gym.') }}</p>
                            <div class="hp-price" aria-label="{{ $homeText(':price per month', ['price' => $symbol.$price]) }}"><span>{{ $symbol }}</span>{{ $price }}<small>{{ $homeText('/month') }}</small></div>
                            <x-signup-cta :href="$packageSignupUrl" class="hp-plan-cta" waitlist-class="hp-plan-waitlist">{{ $homeText('Start on :plan', ['plan' => $package->name]) }}</x-signup-cta>
                            <h4>{{ $homeText('Feature breakdown') }}</h4>
                            <dl>
                                <div><dt>{{ $homeText('Members') }}</dt><dd>{{ $formatHomePackageLimit($package->limit('max_members'), 'members') }}</dd></div>
                                <div><dt>{{ $homeText('Locations') }}</dt><dd>{{ $formatHomePackageLimit($package->limit('max_gyms'), 'gyms') }}</dd></div>
                                <div><dt>{{ $homeText('Classes') }}</dt><dd>{{ $package->hasFeature('classes') ? $formatHomePackageLimit($package->limit('max_classes'), 'classes') : $homeText('Add-on ready') }}</dd></div>
                                <div><dt>{{ $homeText('Kiosk access') }}</dt><dd>{{ $homeText($package->hasFeature('kiosk') ? 'Included' : 'Available add-on') }}</dd></div>
                                <div><dt>{{ $homeText('Reports') }}</dt><dd>{{ $homeText($package->hasFeature('reports') ? 'Included' : 'Core reports') }}</dd></div>
                            </dl>
                        </article>
                    @endforeach
                </div>
            </section>
        @endif
        <section class="hp-trial">
            <div class="hp-trial-card"><h2><span class="hp-blue">{{ $homeText('Try the full platform for two weeks.') }}</span></h2><p>{{ $homeText('Plug in turnstile sign-in, billing, classes, marketing and the branded member app.') }}</p><div class="hp-actions">
                {{-- A demo is booked through the contact page, not the paid signup, so it works whether or not signups are open. --}}
                @php($homeSignups = app(\App\Services\SignupAvailabilityService::class))
                <x-registration-waitlist-button :label="$homeSignups->isOpen() ? null : $homeSignups->closedMessage()" />
                <a href="{{ $contactLocalizedUrl }}" class="hp-button hp-button-white">{{ $homeText('Book live demo') }}</a>
            </div></div>
        </section>
    </main>
    @include('marketing.partials.footer')
</div>
