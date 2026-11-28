<style>
    [data-template-key="strength"] main [id] {
        scroll-margin-top: calc(var(--strength-header-height, 88px) + 1rem);
    }

    [data-strength-mobile-menu] {
        width: 100%;
        height: 100%;
        height: 100dvh;
        overscroll-behavior: contain;
        padding-top: max(1rem, env(safe-area-inset-top));
        padding-right: max(1rem, env(safe-area-inset-right));
        padding-bottom: max(1.25rem, env(safe-area-inset-bottom));
        padding-left: max(1rem, env(safe-area-inset-left));
    }

    [data-strength-mobile-menu] a {
        overflow-wrap: anywhere;
    }

    [data-strength-contact-options] a > span:last-child {
        min-width: 0;
        overflow-wrap: anywhere;
    }

    @media (max-width: 1023px) {
        [data-strength-has-join-bar] {
            padding-bottom: calc(6rem + env(safe-area-inset-bottom));
        }
    }

    @media (max-width: 639px) {
        [data-strength-brand-logo="image"] {
            max-width: 120px;
        }

        [data-strength-brand-logo="image"] img {
            max-height: 64px !important;
        }

        [data-strength-premium-hero],
        [data-strength-memberships-hero],
        [data-strength-hero-content] {
            min-height: 0;
        }

        [data-strength-hero-content] {
            padding-top: 3rem;
            padding-bottom: 3rem;
        }

        [data-strength-cinema="contact"] [data-strength-hero-content] {
            padding-bottom: 5rem;
        }

        [data-template-key="strength"] main h1 {
            font-size: clamp(2rem, 9.6vw, 3.5rem);
            line-height: 1.04;
            overflow-wrap: anywhere;
        }

        [data-strength-hero-content] > div {
            min-width: 0;
        }

        [data-strength-hero-proof] {
            margin-top: 2rem;
            gap: 1rem;
        }

        [data-strength-atmosphere-gallery] h2 {
            font-size: clamp(1.75rem, 8vw, 2.6rem);
            line-height: 1.08;
            overflow-wrap: anywhere;
        }

        [data-strength-premium-footer] a {
            min-height: 44px;
            display: inline-flex;
            align-items: center;
            overflow-wrap: anywhere;
        }
    }
</style>
