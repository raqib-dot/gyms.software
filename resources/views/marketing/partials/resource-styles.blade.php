{{-- Resource pages share the marketing theme, including their inline article styles. --}}
<style>
    body.mk-resources {
        --resource-good: #6ee7b7;
    }

    body.gs-light.mk-resources {
        --resource-good: #047857;
    }

    body.mk-resources .re-featured-eyebrow {
        color: var(--resource-good);
    }

    body.mk-resources main .mk-btn-primary {
        background: linear-gradient(135deg, #005bd6, #0064e8);
        color: #fff;
    }

    body.mk-resources main .mk-btn-primary:hover {
        background: #0053c4;
    }

    body.mk-resources main :is(a, summary):focus-visible {
        outline: 3px solid var(--gs-accent-2);
        outline-offset: 4px;
    }

    body.mk-resources .hc-faq summary:focus-visible {
        outline-offset: -4px;
    }

    /* The generic marketing nav rules also match in-page category navigation. */
    body.mk-resources .hc-search-nav {
        position: static;
        width: auto;
        padding: 0;
        border: 0;
        background: none;
        box-shadow: none;
        backdrop-filter: none;
    }

    body.mk-resources .hc-search-nav a {
        background: var(--gs-surface-strong);
    }

    body.mk-resources :is(.hc-card-head > div, .ab-card, .bl-card, .ap-stat) {
        min-width: 0;
    }

    body.mk-resources .bl-card-foot {
        flex-wrap: wrap;
    }

    body.mk-resources .ap-stat-value {
        overflow-wrap: anywhere;
    }

    @media (max-width: 480px) {
        body.mk-resources :is(.hc-card, .ab-card, .bl-card-body, .bl-featured-body, .bl-note, .ap-product, .ap-stat) {
            padding: 1.25rem;
        }

        body.mk-resources :is(.hc-cta-band, .ap-cta-band, .ab-stats-strip) {
            padding: 2rem 1.25rem;
        }
    }
</style>
