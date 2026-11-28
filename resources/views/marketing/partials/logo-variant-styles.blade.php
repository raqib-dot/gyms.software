{{--
    Which platform logo variant shows in the marketing nav and footer.

    These rules ship inline with the markup, not in app.css. When a deploy updated
    the Blade but left the previous build in place, the old stylesheet showed two
    logos stacked. Variants are picked by data-logo-variant rather than a class, so
    rules from an older build that target .marketing-logo-* cannot match them.

    Nav: dark → white, light → black; once scrolled, both crossfade to blue.
    Footer: dark → white, light → black.
--}}
@once
<style>
    .mk-nav .mk-nav-logo { display: grid; }
    .mk-nav .mk-nav-logo > [data-logo-variant] {
        grid-area: 1 / 1;
        display: block;
        opacity: 0;
        visibility: hidden;
    }
    /* The nav script sets is-logo-fading only while the scrolled state changes, so
       page loads and theme switches swap the logo instantly instead of overlapping two. */
    .mk-nav.is-logo-fading .mk-nav-logo > [data-logo-variant] {
        transition: opacity 240ms ease, visibility 0s linear 240ms;
    }
    body:not(.gs-light) .mk-nav:not(.is-scrolled) .mk-nav-logo > [data-logo-variant="white"],
    body.gs-light .mk-nav:not(.is-scrolled) .mk-nav-logo > [data-logo-variant="black"],
    .mk-nav.is-scrolled .mk-nav-logo > [data-logo-variant="blue"] {
        opacity: 1;
        visibility: visible;
        transition-delay: 0s;
    }
    @media (prefers-reduced-motion: reduce) {
        .mk-nav.is-logo-fading .mk-nav-logo > [data-logo-variant] { transition: none; }
    }

    .mk-footer-brand [data-logo-variant="black"],
    body.gs-light .mk-footer-brand [data-logo-variant="white"] { display: none; }
    body.gs-light .mk-footer-brand [data-logo-variant="black"] { display: block; }
</style>
@endonce
