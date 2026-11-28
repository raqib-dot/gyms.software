@php
    $shellCopy = __('marketing-shell.text');
    $shellText = static fn (string $text): string => is_array($shellCopy) ? ($shellCopy[$text] ?? $text) : $text;
    $localeResolver = app(\App\Services\LocaleResolver::class);
    $currentLocaleSegment = $localeResolver->toUrlSegment(app()->getLocale());
    $marketingRootUrl = rtrim((string) config('app.url'), '/');
    $marketingLocalizedUrl = static function (string $path, string $routeName, array $parameters = []) use ($marketingRootUrl): string {
        if ($marketingRootUrl !== '') {
            return $marketingRootUrl.'/'.ltrim($path, '/');
        }

        return route($routeName, $parameters);
    };
    $homeLocalizedUrl = $marketingLocalizedUrl($currentLocaleSegment, 'home.localized', ['locale' => $currentLocaleSegment]);
    $contactLocalizedUrl = $marketingLocalizedUrl($currentLocaleSegment.'/contact', 'contact.localized', ['locale' => $currentLocaleSegment]);
    $signupUrl = route('register');
    $solutionsLocalizedUrl = $marketingLocalizedUrl($currentLocaleSegment.'/solutions', 'solutions.localized', ['locale' => $currentLocaleSegment]);
    $featuresLocalizedUrl = $marketingLocalizedUrl($currentLocaleSegment.'/features', 'features.localized', ['locale' => $currentLocaleSegment]);
    $pricingLocalizedUrl = $marketingLocalizedUrl($currentLocaleSegment.'/pricing', 'pricing.localized', ['locale' => $currentLocaleSegment]);
    $customersLocalizedUrl = $marketingLocalizedUrl($currentLocaleSegment.'/customers', 'customers.localized', ['locale' => $currentLocaleSegment]);
    $resourcesLocalizedUrl = $marketingLocalizedUrl($currentLocaleSegment.'/resources', 'resources.localized', ['locale' => $currentLocaleSegment]);
    $marketingNavUser = auth()->user();
    $showOwnerDashboardButton = $marketingNavUser
        && method_exists($marketingNavUser, 'isGymOwner')
        && $marketingNavUser->isGymOwner();
    $activeNav = $activeNav ?? '';

    // The drawer marks the page you are on. Matching on the URL keeps it working
    // wherever the partial is included, without every page having to pass a flag.
    $currentMarketingUrl = rtrim(url()->current(), '/');
    $isCurrentMarketingUrl = static fn (string $url): bool => rtrim($url, '/') === $currentMarketingUrl;
    $primaryNavLinks = [
        ['key' => 'home', 'url' => $homeLocalizedUrl, 'label' => 'HOME'],
        ['key' => 'solutions', 'url' => $solutionsLocalizedUrl, 'label' => 'SOLUTIONS'],
        ['key' => 'platform', 'url' => '/#', 'label' => 'PLATFORM'],
        ['key' => 'pricing', 'url' => $pricingLocalizedUrl, 'label' => 'PRICING'],
        ['key' => 'resources', 'url' => $resourcesLocalizedUrl, 'label' => 'RESOURCES'],
    ];
    $headerMenus = \App\Support\Marketing\HeaderNavigation::menus($currentLocaleSegment);
@endphp

@include('marketing.partials.navigation-styles')
@include('marketing.partials.logo-variant-styles')

{{--
    No Alpine here: the CSP has no 'unsafe-eval', so every Alpine expression throws
    and the links stay hidden. The nav is plain markup + CSS, driven by the nonce'd
    script at the bottom of this file.
--}}
<nav class="mk-nav" aria-label="{{ $shellText('Primary navigation') }}" data-mk-nav>
    <div class="mk-container">
        <div class="mk-nav-row">

            <a class="mk-nav-logo" href="{{ $homeLocalizedUrl }}" aria-label="{{ $shellText('Home') }}">
                <img src="{{ asset('images/logo-black.png') }}?v={{ filemtime(public_path('images/logo-black.png')) }}" alt="Gyms Software" class="marketing-logo" data-logo-variant="black">
                <img src="{{ asset('images/logo-blue.png') }}?v={{ filemtime(public_path('images/logo-blue.png')) }}" alt="" aria-hidden="true" class="marketing-logo" data-logo-variant="blue">
                <img src="{{ asset('images/logo-white.png') }}?v={{ filemtime(public_path('images/logo-white.png')) }}" alt="" aria-hidden="true" class="marketing-logo" data-logo-variant="white">
            </a>

            <div class="mk-nav-links">
                @foreach($primaryNavLinks as $navLink)
                    @if(isset($headerMenus[$navLink['key']]))
                        @php($menu = $headerMenus[$navLink['key']])
                        <details class="mk-nav-disclosure" name="mk-desktop-navigation" data-mk-desktop-menu="{{ $navLink['key'] }}">
                            <summary class="mk-nav-link mk-nav-trigger{{ $activeNav === $navLink['key'] ? ' is-active' : '' }}" id="mk-menu-trigger-{{ $navLink['key'] }}" aria-controls="mk-mega-{{ $navLink['key'] }}">{{ $shellText($navLink['label']) }}<span class="mk-menu-chevron" aria-hidden="true"></span></summary>
                            <div class="mk-mega" id="mk-mega-{{ $navLink['key'] }}" aria-labelledby="mk-menu-trigger-{{ $navLink['key'] }}">
                                <div class="mk-mega-pages">
                                    <div class="mk-mega-heading"><span>{{ $shellText($menu['title']) }}</span><a href="{{ $menu['overviewUrl'] }}">{{ $shellText($menu['overviewLabel']) }} <span aria-hidden="true">↗</span></a></div>
                                    <div class="mk-mega-groups{{ count($menu['groups']) > 1 ? ' mk-mega-groups-split' : '' }}">
                                        @foreach($menu['groups'] as $group)
                                            <div class="mk-mega-group">
                                                @if(count($menu['groups']) > 1)<h3>{{ $shellText($group['title']) }}</h3>@endif
                                                <ul class="mk-mega-links">
                                                    @foreach($group['links'] as $link)
                                                        <li><a href="{{ $link['href'] }}" class="mk-mega-link" data-mk-page-link="{{ $link['label'] }}"><span class="mk-mega-icon">@include('marketing.partials.navigation-icon', ['icon' => $link['icon']])</span><span><strong>{{ $shellText($link['label']) }}</strong><small>{{ $shellText($link['description']) }}</small></span><span class="mk-mega-arrow" aria-hidden="true">›</span></a></li>
                                                    @endforeach
                                                </ul>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                                @php($feature = $menu['feature'])
                                <aside class="mk-mega-feature">
                                    <span class="mk-mega-eyebrow">{{ $shellText($feature['eyebrow']) }}</span>
                                    <h3>{{ $shellText($feature['headingTop']) }}<br><span>{{ $shellText($feature['headingAccent']) }}</span></h3>
                                    <p>{{ $shellText($feature['body']) }}</p>
                                    <div class="mk-mega-feature-icons" aria-hidden="true">@foreach($feature['icons'] as $featureIcon)<span class="mk-mega-icon">@include('marketing.partials.navigation-icon', ['icon' => $featureIcon])</span>@endforeach</div>
                                    @if($feature['ctaLabel'])
                                        <a class="mk-mega-cta" href="{{ $menu['overviewUrl'] }}">{{ $shellText($feature['ctaLabel']) }} <span aria-hidden="true">→</span></a>
                                    @elseif($showOwnerDashboardButton)
                                        <a class="mk-mega-cta" href="{{ route('dashboard') }}">{{ $shellText('Open dashboard') }} <span aria-hidden="true">→</span></a>
                                    @else
                                        <x-signup-cta :href="$signupUrl" class="mk-mega-cta">{{ $shellText('Book a demo') }} <span aria-hidden="true">→</span></x-signup-cta>
                                    @endif
                                </aside>
                            </div>
                        </details>
                    @else
                        <a href="{{ $navLink['url'] }}" class="mk-nav-link{{ $activeNav === $navLink['key'] ? ' is-active' : '' }}">{{ $shellText($navLink['label']) }}</a>
                    @endif
                @endforeach
            </div>

            <div class="mk-nav-actions">
                <div class="gs-theme-toggle" aria-label="{{ $shellText('Theme switcher') }}">
                    <button type="button" data-theme-choice="dark">{{ $shellText('Dark') }}</button>
                    <button type="button" data-theme-choice="light">{{ $shellText('Light') }}</button>
                </div>
                @include('marketing.partials.language-switcher', ['switcherId' => 'marketing-language-switcher'])
                @once
                    {{-- Public language navigation must work even after the page's session expires. --}}
                    <script @cspNonce>
                        if (!window.__marketingLanguageNavigationBound) {
                            window.__marketingLanguageNavigationBound = true;
                            document.addEventListener('change', function (event) {
                                var select = event.target;
                                if (!(select instanceof HTMLSelectElement) || !select.hasAttribute('data-language-navigation')) return;
                                var href = select.selectedOptions[0]?.dataset.localeUrl;
                                if (!href) return;
                                var target = new URL(href, window.location.origin);
                                if (target.origin !== window.location.origin) return;
                                target.hash = window.location.hash;
                                window.location.assign(target.href);
                            });
                        }
                    </script>
                @endonce
                @if($showOwnerDashboardButton)
                    <a href="{{ route('dashboard') }}" class="mk-btn mk-btn-primary bg-blue-600" style="min-height:38px;padding:0 14px;font-size:13px" data-owner-dashboard-link>{{ __('marketing.nav.dashboard') }}</a>
                @else
                    @guest
                        @if($marketingNavigationDemo ?? false)
                            <a href="{{ $contactLocalizedUrl }}" class="mk-btn mk-btn-primary mk-nav-demo" style="min-height:38px;padding:0 18px;font-size:13px">{{ $shellText('Book demo') }}</a>
                        @else
                        <a href="{{ route('gym.login') }}" class="mk-btn mk-btn-secondary mk-nav-login" style="min-height:38px;padding:0 14px;font-size:13px">{{ __('marketing.nav.login') }}</a>
                        @if(!($hideNavigationSignup ?? false) && app(\App\Services\SignupAvailabilityService::class)->isOpen())
                            <a href="{{ $signupUrl }}" class="mk-btn mk-btn-primary" style="min-height:38px;padding:0 14px;font-size:13px">
                                <span class="hidden sm:inline">{{ $shellText('Start 14-Day Trial') }}</span>
                                <span class="sm:hidden">{{ $shellText('Start Trial') }}</span>
                            </a>
                        @endif
                        @endif
                    @endguest
                @endif
                <button
                    type="button"
                    class="mk-btn mk-btn-secondary mk-nav-burger"
                    aria-label="{{ $shellText('Open menu') }}"
                    aria-controls="mk-nav-drawer"
                    aria-expanded="false"
                    data-mk-nav-toggle
                >
                    <span class="relative block" style="width:20px;height:16px" aria-hidden="true">
                        <span class="absolute left-0 top-0 h-0.5 w-5 rounded-full bg-current"></span>
                        <span class="absolute left-0 top-1.5 h-0.5 w-5 rounded-full bg-current"></span>
                        <span class="absolute left-0 bottom-0 h-0.5 w-5 rounded-full bg-current"></span>
                    </span>
                </button>
            </div>
        </div>
    </div>
</nav>

{{--
    The drawer is a sibling of the bar, not a child of it. Once the page scrolls,
    the bar takes a backdrop-filter, and a filtered element becomes the containing
    block for its fixed-position descendants: nested inside, the drawer was sized to
    the 78px bar instead of the viewport, so the panel painted only behind the bar
    while the links spilled down the page over the hero.
--}}
<div class="mk-nav-drawer" id="mk-nav-drawer" role="dialog" aria-modal="true" aria-label="{{ $shellText('Navigation menu') }}" data-mk-nav-drawer>
    <div class="mk-container mk-nav-drawer-inner">
        <div class="mk-nav-drawer-head">
            <a href="{{ $homeLocalizedUrl }}" aria-label="{{ $shellText('Home') }}" data-mk-nav-close>
                {{-- The panel takes the page background, so the logo has to follow the
                     theme: the white one disappeared against the light panel. One image
                     whose src the theme script swaps, rather than two the stylesheet
                     hides — the sizing is inline, so a node still serving the previous
                     stylesheet cannot render it full-bleed. --}}
                <img
                    src="{{ asset('images/logo-white.png') }}?v={{ filemtime(public_path('images/logo-white.png')) }}"
                    alt="Gyms Software"
                    class="mk-nav-drawer-logo"
                    style="height:36px;width:auto;display:block"
                    data-themed-logo
                    data-logo-dark="{{ asset('images/logo-white.png') }}?v={{ filemtime(public_path('images/logo-white.png')) }}"
                    data-logo-light="{{ asset('images/logo-black.png') }}?v={{ filemtime(public_path('images/logo-black.png')) }}"
                >
            </a>
            <button
                type="button"
                class="mk-nav-drawer-close"
                aria-label="{{ $shellText('Close menu') }}"
                data-mk-nav-close
            >
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>

        <div class="mk-nav-drawer-links">
            @foreach($primaryNavLinks as $drawerLink)
                @php($isCurrentDrawerLink = $isCurrentMarketingUrl($drawerLink['url']))
                @if(isset($headerMenus[$drawerLink['key']]))
                    @php($menu = $headerMenus[$drawerLink['key']])
                    <details class="mk-mobile-disclosure" name="mk-mobile-navigation" data-mk-mobile-menu="{{ $drawerLink['key'] }}">
                        <summary class="mk-nav-drawer-link{{ $isCurrentDrawerLink ? ' is-active' : '' }}" aria-controls="mk-mobile-pages-{{ $drawerLink['key'] }}">{{ $shellText($drawerLink['label']) }}</summary>
                        <div class="mk-mobile-pages" id="mk-mobile-pages-{{ $drawerLink['key'] }}">
                            @foreach($menu['groups'] as $group)
                                @if(count($menu['groups']) > 1)<h3>{{ $shellText($group['title']) }}</h3>@endif
                                <ul>
                                    @foreach($group['links'] as $link)
                                        <li><a href="{{ $link['href'] }}" data-mk-page-link="{{ $link['label'] }}" data-mk-nav-close><span class="mk-mega-icon">@include('marketing.partials.navigation-icon', ['icon' => $link['icon']])</span><span>{{ $shellText($link['label']) }}</span></a></li>
                                    @endforeach
                                </ul>
                            @endforeach
                            <a class="mk-mobile-overview" href="{{ $menu['overviewUrl'] }}" data-mk-nav-close>{{ $shellText($menu['overviewLabel']) }} <span aria-hidden="true">→</span></a>
                        </div>
                    </details>
                @else
                <a
                    href="{{ $drawerLink['url'] }}"
                    class="mk-nav-drawer-link{{ $isCurrentDrawerLink ? ' is-active' : '' }}"
                    @if($isCurrentDrawerLink) aria-current="page" @endif
                    data-mk-nav-close
                >{{ $shellText($drawerLink['label']) }}</a>
                @endif
            @endforeach
            @if($showOwnerDashboardButton)
                <a href="{{ route('dashboard') }}" class="mk-nav-drawer-link" style="background:rgba(37,99,235,0.12);border-color:rgba(96,165,250,0.3)" data-owner-dashboard-link data-mk-nav-close>{{ __('marketing.nav.dashboard') }}</a>
            @else
                @guest
                    <a href="{{ route('gym.login') }}" class="mk-nav-drawer-link" data-mk-nav-close>{{ __('marketing.nav.login') }}</a>
                @endguest
            @endif
        </div>

        <div class="mk-nav-drawer-foot">
            <div class="gs-theme-toggle" style="width:fit-content" aria-label="{{ $shellText('Theme switcher') }}">
                <button type="button" data-theme-choice="dark">{{ $shellText('Dark') }}</button>
                <button type="button" data-theme-choice="light">{{ $shellText('Light') }}</button>
            </div>
            {{-- The bar's own language control is hidden at this width, so the drawer carries it. --}}
            @include('marketing.partials.language-switcher', [
                'switcherId' => 'marketing-drawer-language-switcher',
                'formClass' => 'mk-nav-drawer-lang-form',
            ])
        </div>
    </div>
</div>

{{-- Every marketing page includes the navigation, so the registration waitlist form's settings come with it. --}}
@include('marketing.partials.registration-waitlist')

<script @cspNonce>
    (() => {
        const nav = document.querySelector('[data-mk-nav]');

        if (!nav) {
            return;
        }

        // Only a scroll change crossfades the logo. The first call, page loads and theme
        // switches swap it instantly: fading those showed two logos overlapping.
        let logoCanFade = false;
        let logoFadeTimer = 0;
        const applyScrolled = () => {
            const scrolled = window.pageYOffset > 40;

            if (scrolled === nav.classList.contains('is-scrolled')) {
                return;
            }

            if (logoCanFade) {
                nav.classList.add('is-logo-fading');
                window.clearTimeout(logoFadeTimer);
                logoFadeTimer = window.setTimeout(() => nav.classList.remove('is-logo-fading'), 400);
            }

            nav.classList.toggle('is-scrolled', scrolled);
        };

        applyScrolled();
        logoCanFade = true;
        window.addEventListener('scroll', applyScrolled, { passive: true });

        const desktopMenus = [...nav.querySelectorAll('[data-mk-desktop-menu]')];
        const desktopViewport = window.matchMedia('(min-width: 1180px)');
        const syncDesktopMenus = () => {
            nav.classList.toggle('has-open-menu', desktopMenus.some(menu => menu.open));
            desktopMenus.forEach(menu => menu.querySelector('summary').setAttribute('aria-expanded', String(menu.open)));
        };
        const closeDesktopMenus = (restoreFocus = false) => {
            const openMenu = desktopMenus.find(menu => menu.open);
            desktopMenus.forEach(menu => { menu.open = false; });
            syncDesktopMenus();
            if (restoreFocus && openMenu) openMenu.querySelector('summary').focus();
        };
        desktopMenus.forEach(menu => {
            menu.addEventListener('toggle', () => {
                if (menu.open) desktopMenus.forEach(other => { if (other !== menu) other.open = false; });
                syncDesktopMenus();
            });
            menu.querySelector('summary').addEventListener('keydown', event => {
                if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
                event.preventDefault();
                menu.open = true;
                const links = [...menu.querySelectorAll('.mk-mega a')];
                (event.key === 'ArrowDown' ? links[0] : links.at(-1))?.focus();
            });
        });
        syncDesktopMenus();
        document.addEventListener('pointerdown', event => {
            if (!nav.contains(event.target)) closeDesktopMenus();
        });
        nav.addEventListener('click', event => {
            if (event.target.closest('a')) closeDesktopMenus();
        });
        nav.addEventListener('focusout', event => {
            // Close only when focus moves to something outside the nav, as when
            // tabbing away. A click on the panel's empty space, or on a link in
            // Safari and Firefox on Mac (which don't focus links on click), moves
            // focus to nothing; closing then hid the link before the click landed.
            // Clicks outside the nav are handled by the pointerdown listener above.
            if (event.relatedTarget && !nav.contains(event.relatedTarget)) closeDesktopMenus();
        });

        // The drawer lives outside the nav now, so look it up on the document.
        const drawer = document.querySelector('[data-mk-nav-drawer]');
        const toggle = nav.querySelector('[data-mk-nav-toggle]');

        if (!drawer || !toggle) {
            return;
        }

        const mobileMenus = [...drawer.querySelectorAll('[data-mk-mobile-menu]')];
        mobileMenus.forEach(menu => {
            menu.addEventListener('toggle', () => {
                if (menu.open) mobileMenus.forEach(other => { if (other !== menu) other.open = false; });
                mobileMenus.forEach(item => item.querySelector('summary').setAttribute('aria-expanded', String(item.open)));
            });
        });
        const setDrawerOpen = (open, restoreFocus = true) => {
            drawer.classList.toggle('is-open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            document.body.classList.toggle('mk-nav-drawer-open', open);
            if (open) {
                closeDesktopMenus();
                drawer.querySelector('.mk-nav-drawer-close').focus();
            } else {
                mobileMenus.forEach(menu => { menu.open = false; });
                if (restoreFocus) toggle.focus();
            }
        };

        toggle.addEventListener('click', () => setDrawerOpen(true));

        // Closing covers the backdrop itself, the close button, and every drawer
        // link — a link that only scrolls the page would otherwise leave the
        // overlay covering what it just jumped to.
        drawer.addEventListener('click', (event) => {
            if (event.target === drawer || event.target.closest('[data-mk-nav-close]')) {
                setDrawerOpen(false);
            }
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                if (drawer.classList.contains('is-open')) setDrawerOpen(false);
                else closeDesktopMenus(true);
            }
            if (event.key === 'Tab' && drawer.classList.contains('is-open')) {
                const focusable = [...drawer.querySelectorAll('a, button, select, summary')].filter(element => element.getClientRects().length);
                const first = focusable[0];
                const last = focusable.at(-1);
                if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault();
                    last?.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first?.focus();
                }
            }
        });
        desktopViewport.addEventListener('change', () => {
            closeDesktopMenus();
            if (drawer.classList.contains('is-open')) setDrawerOpen(false, false);
        });
    })();
</script>

<script @cspNonce>
    (() => {
        const body = document.body;
        const savedTheme = window.localStorage.getItem('gym-software-home-theme');

        if (savedTheme === 'light') {
            body.classList.add('gs-light');
            body.setAttribute('data-theme', 'light');
        } else if (savedTheme === 'dark') {
            body.classList.remove('gs-light');
            body.setAttribute('data-theme', 'dark');
        } else if (body.getAttribute('data-theme') === 'light') {
            body.classList.add('gs-light');
        }

        const activeTheme = body.getAttribute('data-theme') || 'dark';

        // The drawer paints on the page background, so its logo follows the theme.
        const applyThemedLogos = (theme) => {
            document.querySelectorAll('[data-themed-logo]').forEach((image) => {
                const source = image.getAttribute(theme === 'light' ? 'data-logo-light' : 'data-logo-dark');

                if (source) {
                    image.setAttribute('src', source);
                }
            });
        };

        applyThemedLogos(activeTheme);

        document.querySelectorAll('[data-theme-choice]').forEach((button) => {
            button.classList.toggle('is-active', button.getAttribute('data-theme-choice') === activeTheme);

            button.addEventListener('click', () => {
                const theme = button.getAttribute('data-theme-choice');
                body.classList.toggle('gs-light', theme === 'light');
                body.setAttribute('data-theme', theme);
                window.localStorage.setItem('gym-software-home-theme', theme);
                applyThemedLogos(theme);
                document.querySelectorAll('[data-theme-choice]').forEach((btn) => {
                    btn.classList.toggle('is-active', btn.getAttribute('data-theme-choice') === theme);
                });
            });
        });
    })();
</script>
