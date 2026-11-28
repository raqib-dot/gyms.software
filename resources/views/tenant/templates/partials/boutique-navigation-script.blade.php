<script @cspNonce>
    (() => {
        const header = document.querySelector('[data-boutique-nav="storefront"]');
        const menuToggle = document.querySelector('[data-boutique-menu-toggle]');
        const menu = document.getElementById('boutique-mobile-menu');
        const hamburgerIcon = menuToggle?.querySelector('[data-boutique-hamburger-icon]');
        const closeButton = menu?.querySelector('[data-boutique-menu-close]');
        const mobileLinks = menu?.querySelectorAll('[data-boutique-nav-link^="mobile-"]');
        const actionLinks = menu?.querySelectorAll('[data-boutique-mobile-cta], [data-boutique-mobile-login-link]');
        const closeMenu = () => {
            menu.classList.add('hidden');
            menuToggle?.setAttribute('aria-expanded', 'false');
            menuToggle?.setAttribute('aria-label', 'Open navigation menu');
            hamburgerIcon?.classList.remove('hidden');
            document.documentElement.style.overflow = '';
        };

        if (!header || !menuToggle || !menu) return;

        const setMenuState = (isOpen) => {
            menu.classList.toggle('hidden', !isOpen);
            menuToggle.setAttribute('aria-expanded', String(isOpen));
            menuToggle.setAttribute('aria-label', isOpen ? 'Close navigation menu' : 'Open navigation menu');
            document.documentElement.style.overflow = isOpen ? 'hidden' : '';
        };

        menuToggle.addEventListener('click', () => {
            setMenuState(menu.classList.contains('hidden'));
        });

        closeButton?.addEventListener('click', () => setMenuState(false));

        mobileLinks?.forEach((link) => {
            link.addEventListener('click', () => setMenuState(false));
        });

        if (actionLinks?.length) {
            actionLinks.forEach((link) => {
                link.addEventListener('click', () => setMenuState(false));
            });
        }

        window.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !menu.classList.contains('hidden')) {
                closeMenu();
            }
        });

        const onScroll = () => {
            header.classList.toggle('is-scrolled', window.scrollY > 12);
        };
        onScroll();
        window.addEventListener('scroll', onScroll, { passive: true });
        window.addEventListener('resize', () => {
            if (window.innerWidth >= 1280) {
                closeMenu();
            }
        });
    })();
</script>
