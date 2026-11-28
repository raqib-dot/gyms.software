@php
    $resourceCopy = __('resources-page.text');
    $resourceText = static function (string $text, array $replace = []) use ($resourceCopy): string {
        $translated = is_array($resourceCopy) ? ($resourceCopy[$text] ?? $text) : $text;
        return strtr($translated, array_combine(array_map(static fn ($key) => ':'.$key, array_keys($replace)), array_values($replace)));
    };

    $localeResolver = app(\App\Services\LocaleResolver::class);
    $currentLocaleSegment = $localeResolver->toUrlSegment(app()->getLocale());
    $fallbackLocaleSegment = $localeResolver->toUrlSegment((string) config('localization.fallback_locale', 'en'));
    $canonicalUrl = route('resources.downloads.localized', ['locale' => $currentLocaleSegment]);
    $helpUrl = route('resources.help-center.localized', ['locale' => $currentLocaleSegment]);
    $contactUrl = route('contact.localized', ['locale' => $currentLocaleSegment]);
    $alternateUrls = [];
    foreach ($localeResolver->supportedLocales() as $seoLocale) {
        $alternateUrls[$localeResolver->toHreflang($seoLocale)] = route('resources.downloads.localized', [
            'locale' => $localeResolver->toUrlSegment($seoLocale),
        ]);
    }
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <x-seo-meta
        :title="$resourceText('Kiosk app downloads | Gyms Software')"
        :description="$resourceText('Download the latest Android APKs for Gyms Software check-in, check-out, registration, classes and point-of-sale kiosks.')"
        :keywords="__('public-seo.keywords.downloads')"
        image="images/og/downloads.jpg"
        :image-alt="$resourceText('Gyms Software kiosk tablets with an APK download symbol and padlock')"
        :noindex="true"
        :url="$canonicalUrl"
        :alternates="$alternateUrls"
        :x-default="route('resources.downloads.localized', ['locale' => $fallbackLocaleSegment])"
    />
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800" rel="stylesheet">
    @include('marketing.partials.page-styles')
    @include('marketing.partials.resource-styles')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style @cspNonce>
        .mk-downloads .downloads-hero { padding-bottom: 32px; }
        .mk-downloads .downloads-hero h1 { max-width: 900px; }
        .mk-downloads .downloads-hero .mk-lede { max-width: 700px; }
        .mk-downloads .downloads-catalog { padding-top: 24px; }
        .mk-downloads .download-gate { max-width: 620px; padding: 32px; border: 1px solid var(--gs-border); border-radius: 20px; background: var(--gs-surface-strong); }
        .mk-downloads .download-gate h2 { margin: 0 0 14px; font-size: 24px; color: var(--gs-text); }
        .mk-downloads .download-gate p { margin: 0 0 22px; font-size: 15px; line-height: 1.7; color: var(--gs-muted); }
        .mk-downloads .download-gate label { display: block; margin-bottom: 10px; color: var(--gs-text); font-size: 14px; font-weight: 700; }
        .mk-downloads .download-gate input { width: 100%; min-height: 48px; padding: 10px 14px; border: 1px solid var(--gs-border); border-radius: 10px; background: var(--gs-bg); color: var(--gs-text); }
        .mk-downloads .download-gate input:focus-visible { outline: 3px solid var(--gs-accent-2); outline-offset: 3px; }
        .mk-downloads .download-gate button { margin-top: 20px; }
        .mk-downloads main button:focus-visible { outline: 3px solid var(--gs-accent-2); outline-offset: 4px; }
        .mk-downloads .download-gate .download-error { margin: 12px 0 0; color: #fda4af; }
        .gs-light.mk-downloads .download-gate .download-error { color: #b91c1c; }
        .mk-downloads .download-access-bar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; margin-bottom: 24px; }
        .mk-downloads .download-access-bar p { margin: 0; color: var(--gs-muted); font-size: 14px; }
        .mk-downloads .download-unavailable { display: flex; justify-content: center; align-items: center; min-height: 48px; margin-top: auto; padding: 12px; border: 1px solid var(--gs-border); border-radius: 10px; color: var(--gs-muted); font-size: 14px; }
        .mk-downloads .downloads-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 24px; }
        .mk-downloads .download-card { display: flex; flex-direction: column; gap: 24px; min-width: 0; padding: 28px; border: 1px solid var(--gs-border); border-radius: 20px; background: var(--gs-surface-strong); }
        .mk-downloads .download-card-header { display: flex; align-items: center; gap: 14px; }
        .mk-downloads .download-card-header .mk-icon-tile { flex-shrink: 0; margin: 0; }
        .mk-downloads .download-card h2 { margin: 0; color: var(--gs-text); font-size: 22px; font-weight: 800; }
        .mk-downloads .download-card p { margin: 0; color: var(--gs-muted); font-size: 15px; line-height: 1.7; }
        .mk-downloads .download-facts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; margin: 0; }
        .mk-downloads .download-facts dt { color: var(--gs-muted); font-size: 12px; margin-bottom: 5px; }
        .mk-downloads .download-facts dd { margin: 0; color: var(--gs-text); font-size: 14px; font-weight: 700; overflow-wrap: anywhere; }
        .mk-downloads .download-notes { padding-top: 18px; border-top: 1px solid var(--gs-border); }
        .mk-downloads .download-notes h3 { margin: 0 0 8px; color: var(--gs-text); font-size: 14px; font-weight: 700; }
        .mk-downloads .download-notes p { white-space: pre-line; overflow-wrap: anywhere; }
        .mk-downloads .download-button { margin-top: auto; width: 100%; min-height: 48px; white-space: normal; text-align: center; }
        .mk-downloads .download-setup { display: grid; grid-template-columns: 1fr 1.4fr; gap: 48px; padding: 40px; border: 1px solid var(--gs-border); border-radius: 24px; background: var(--gs-surface); }
        .mk-downloads .download-setup h2 { margin: 0 0 16px; color: var(--gs-text); font-size: 28px; font-weight: 800; }
        .mk-downloads .download-setup .mk-eyebrow { margin-bottom: 16px; }
        .mk-downloads .download-setup p { margin: 0 0 16px; color: var(--gs-muted); font-size: 15px; line-height: 1.7; }
        .mk-downloads .download-setup ol { list-style: decimal; padding-left: 22px; margin: 0; }
        .mk-downloads .download-setup li { padding: 0 0 18px 10px; color: var(--gs-muted); font-size: 15px; line-height: 1.7; }
        .mk-downloads .download-setup li:last-child { padding-bottom: 0; }
        .mk-downloads .download-setup li::marker { color: var(--gs-accent-2); font-weight: 800; }
        .mk-downloads .download-setup strong { color: var(--gs-text); }
        .mk-downloads .download-setup a { color: var(--gs-accent-2); text-decoration: underline; text-underline-offset: 3px; }
        @media (max-width: 1000px) {
            .mk-downloads .downloads-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .mk-downloads .download-setup { grid-template-columns: 1fr; gap: 24px; }
        }
        @media (max-width: 640px) {
            .mk-downloads .downloads-grid { grid-template-columns: 1fr; }
            .mk-downloads :is(.download-card, .download-gate, .download-setup) { padding: 24px; }
        }
    </style>
</head>
<body class="gs-page mk-shell mk-resources mk-downloads antialiased font-sans" data-marketing="true">
    @include('marketing.partials.navigation')
    <main class="mk-page">
        <section class="mk-subhero mk-section downloads-hero">
            <div class="mk-container">
                <span class="mk-eyebrow">{{ $resourceText('Resources · Android apps') }}</span>
                <h1>{!! strtr(e($resourceText('Kiosk app :open_1:downloads:close_1:')), [':open_1:' => '<span class="mk-gradient">', ':close_1:' => '</span>']) !!}</h1>
                <p class="mk-lede">{{ $resourceText('Set up your Android tablets with Gyms Software. Download the app that matches each kiosk, then pair it with your gym\'s terminal.') }}</p>
            </div>
        </section>
        <section class="mk-section downloads-catalog" aria-label="{{ $resourceText('Available kiosk apps') }}">
            <div class="mk-container">
                @if(!$unlocked)
                    <div class="download-gate">
                        @if($passwordConfigured)
                            <h2>{{ $resourceText('Enter the download password') }}</h2>
                            <p>{{ $resourceText('Use the shared password provided by your administrator to access the kiosk apps. Access lasts up to eight hours in this browser.') }}</p>
                            <form method="POST" action="{{ route('resources.downloads.unlock.localized', ['locale' => $currentLocaleSegment]) }}">
                                @csrf
                                <label for="kiosk-download-password">{{ $resourceText('Download password') }}</label>
                                <input id="kiosk-download-password" type="password" name="password" required maxlength="72" autocomplete="current-password" @error('password') aria-invalid="true" aria-describedby="download-password-error" @enderror>
                                @error('password')<p id="download-password-error" class="download-error" role="alert">{{ $message }}</p>@enderror
                                <button type="submit" class="mk-btn mk-btn-primary">{{ $resourceText('Unlock downloads') }}</button>
                            </form>
                        @else
                            <h2>{{ $resourceText('Download access is being set up') }}</h2>
                            <p>{{ $resourceText('An administrator needs to set the shared download password before this area can be opened. Contact our team if you need help getting access.') }}</p>
                            <a href="{{ $contactUrl }}" class="mk-btn mk-btn-secondary">{{ $resourceText('Contact us') }}</a>
                        @endif
                    </div>
                @else
                    <div class="download-access-bar">
                        <p>{{ $resourceText('Downloads unlocked · Choose the app for your kiosk') }}</p>
                        <form method="POST" action="{{ route('resources.downloads.lock.localized', ['locale' => $currentLocaleSegment]) }}">
                            @csrf
                            <button type="submit" class="mk-btn mk-btn-secondary">{{ $resourceText('Lock downloads') }}</button>
                        </form>
                    </div>
                    <div class="downloads-grid">
                        @foreach($kiosks as $kiosk)
                            @php($release = $kiosk['release'])
                            <article class="download-card">
                                <div class="download-card-header">
                                    <span class="mk-icon-tile">@include('marketing.partials.navigation-icon', ['icon' => 'phone'])</span>
                                    <h2>{{ $kiosk['appName'] }}</h2>
                                </div>
                                <p>{{ $resourceText($kiosk['description']) }}</p>
                                @if($release)
                                <dl class="download-facts">
                                    <div><dt>{{ $resourceText('Version') }}</dt><dd>{{ $release['versionName'] }}</dd></div>
                                    <div><dt>{{ $resourceText('File size') }}</dt><dd>{{ $release['size'] }}</dd></div>
                                    <div><dt>{{ $resourceText('File type') }}</dt><dd>{{ $resourceText('Android APK') }}</dd></div>
                                    @if(!empty($release['minAndroidVersion']))
                                        <div><dt>{{ $resourceText('Requires') }}</dt><dd>{{ $resourceText('Android :version or newer', ['version' => $release['minAndroidVersion']]) }}</dd></div>
                                    @endif
                                    @if(!empty($release['publishedAt']))
                                        <div><dt>{{ $resourceText('Published') }}</dt><dd>{{ \Illuminate\Support\Carbon::parse($release['publishedAt'])->locale(app()->getLocale())->translatedFormat('j M Y') }}</dd></div>
                                    @endif
                                </dl>
                                @if(!empty($release['releaseNotes']))
                                    <div class="download-notes"><h3>{{ $resourceText('Release notes') }}</h3><p>{{ $release['releaseNotes'] }}</p></div>
                                @endif
                                <a class="mk-btn mk-btn-primary download-button" data-apk-download href="{{ route('resources.downloads.latest', ['type' => $kiosk['type']]) }}">
                                    @include('marketing.partials.navigation-icon', ['icon' => 'download'])
                                    {{ $resourceText('Download :app APK', ['app' => $release['appName']]) }}
                                </a>
                                @else
                                    <span class="download-unavailable">{{ $resourceText('Not yet available') }}</span>
                                @endif
                            </article>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>
        @if($unlocked)
        <section class="mk-section" aria-labelledby="install-heading">
            <div class="mk-container">
                <div class="download-setup">
                    <div>
                        <span class="mk-eyebrow">{{ $resourceText('Getting started') }}</span>
                        <h2 id="install-heading">{{ $resourceText('Install and connect your kiosk') }}</h2>
                        <p>{{ $resourceText('To use a kiosk app, you need a Gyms Software account with the relevant kiosk feature enabled.') }}</p>
                        <p>{!! strtr(e($resourceText('Need a hand? Visit the :open_1:Help Center:close_1: or :open_2:contact our team:close_2:.')), [':open_1:' => '<a href="'.e($helpUrl).'">', ':close_1:' => '</a>', ':open_2:' => '<a href="'.e($contactUrl).'">', ':close_2:' => '</a>']) !!}</p>
                    </div>
                    <ol>
                        <li>{!! strtr(e($resourceText(':open_1:Download your app.:close_1: Open this page on the Android tablet and choose the app for its terminal type.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>']) !!}</li>
                        <li>{!! strtr(e($resourceText(':open_1:Install the APK.:close_1: Open the downloaded file. If Android asks, allow your browser to install this app, then follow the installation prompts.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>']) !!}</li>
                        <li>{!! strtr(e($resourceText(':open_1:Open the kiosk app.:close_1: The app will show a three-word pairing code.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>']) !!}</li>
                        <li>{!! strtr(e($resourceText(':open_1:Connect it to your gym.:close_1: Sign in to your gym dashboard, open the Terminals page and enter the pairing code for the matching terminal.')), [':open_1:' => '<strong>', ':close_1:' => '</strong>']) !!}</li>
                    </ol>
                </div>
            </div>
        </section>
        @endif
    </main>
    @include('marketing.partials.footer')
</body>
</html>
