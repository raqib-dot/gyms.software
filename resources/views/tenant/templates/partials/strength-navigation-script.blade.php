<script @cspNonce>
    (() => {
        const toggle = document.querySelector('[data-strength-menu-toggle]');
        const menu = document.getElementById('strength-mobile-menu');
        const close = document.querySelector('[data-strength-menu-close]');
        const hamburgerIcon = toggle?.querySelector('[data-strength-hamburger-icon]');
        const closeIcon = toggle?.querySelector('[data-strength-close-icon]');
        if (!toggle || !menu) return;
        const desktop = window.matchMedia('(min-width: 1180px)');
        const header = toggle.closest('header');
        const syncHeaderHeight = () => menu.parentElement.style.setProperty(
            '--strength-header-height', `${header.getBoundingClientRect().height}px`
        );
        syncHeaderHeight();
        if ('ResizeObserver' in window) new ResizeObserver(syncHeaderHeight).observe(header);
        let open = false;
        let previousFocus = null;
        let background = [];
        const setOpen = (isOpen, restoreFocus = true) => {
            if (isOpen === open) return;
            open = isOpen;
            if (isOpen) {
                previousFocus = document.activeElement;
                background = [...menu.parentElement.children]
                    .filter((element) => element !== menu && element.tagName !== 'SCRIPT')
                    .map((element) => [element, element.inert]);
                background.forEach(([element]) => { element.inert = true; });
            } else {
                background.forEach(([element, inert]) => { element.inert = inert; });
                background = [];
            }
            menu.classList.toggle('hidden', !isOpen);
            toggle.setAttribute('aria-expanded', String(isOpen));
            toggle.setAttribute('aria-label', isOpen ? 'Close navigation menu' : 'Open navigation menu');
            hamburgerIcon?.classList.toggle('hidden', isOpen);
            closeIcon?.classList.toggle('hidden', !isOpen);
            document.documentElement.classList.toggle('overflow-hidden', isOpen);
            document.body?.classList.toggle('overflow-hidden', isOpen);
            if (isOpen) {
                menu.scrollTop = 0;
                (close || menu).focus({ preventScroll: true });
            } else if (restoreFocus) {
                previousFocus?.focus({ preventScroll: true });
            }
        };
        toggle.addEventListener('click', () => setOpen(!open));
        close?.addEventListener('click', () => setOpen(false));
        menu.querySelectorAll('a').forEach((link) => link.addEventListener('click', () => setOpen(false)));
        document.addEventListener('keydown', (event) => {
            if (!open) return;
            if (event.key === 'Escape') {
                event.preventDefault();
                setOpen(false);
            }
            if (event.key === 'Tab') {
                const items = [...menu.querySelectorAll('a[href], button, select, [tabindex="0"]')]
                    .filter((element) => !element.disabled && element.getClientRects().length);
                const first = items[0];
                const last = items[items.length - 1];
                if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault();
                    last?.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first?.focus();
                }
            }
        });
        desktop.addEventListener('change', (event) => {
            if (event.matches) setOpen(false, false);
        });
    })();
</script>
