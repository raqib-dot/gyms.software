@once
<style>
    .mk-nav, .mk-nav-drawer {
        --mk-menu-bg: #061422;
        --mk-menu-surface: #0b2239;
        --mk-menu-border: #1c466b;
        --mk-menu-text: #edf5ff;
        --mk-menu-muted: #a9bfd6;
        --mk-menu-accent: #6ccaff;
        --mk-menu-hover: #102d48;
    }
    body.gs-light .mk-nav, body.gs-light .mk-nav-drawer {
        --mk-menu-bg: #fafdff;
        --mk-menu-surface: #eef6ff;
        --mk-menu-border: #c4dcf2;
        --mk-menu-text: #102439;
        --mk-menu-muted: #51667c;
        --mk-menu-accent: #0963c8;
        --mk-menu-hover: #eaf4ff;
    }
    /* The nav renders all three logo variants and shows one. These rules ship with
       that markup rather than in app.css: when a deploy updated the Blade but left the
       previous build in place, the old stylesheet showed two logos stacked. */
    .mk-nav .marketing-logo-black,
    .mk-nav .marketing-logo-blue { display: none; }
    .mk-nav .marketing-logo-white { display: block; }
    .mk-nav.is-scrolled .marketing-logo-blue,
    body.gs-light .mk-nav:not(.is-scrolled) .marketing-logo-black { display: block; }
    .mk-nav.is-scrolled .marketing-logo-white,
    body.gs-light .mk-nav:not(.is-scrolled) .marketing-logo-white { display: none; }
    .mk-nav .mk-nav-row { position: relative; }
    .mk-nav .mk-nav-links { gap: 12px; }
    .mk-nav .mk-nav-disclosure { position: static; }
    .mk-nav .mk-nav-trigger {
        display: flex; align-items: center; gap: 8px; min-height: 40px;
        padding: 8px; border: 1px solid transparent; border-radius: 10px;
        cursor: pointer; list-style: none; white-space: nowrap;
    }
    .mk-nav-trigger::-webkit-details-marker, .mk-mobile-disclosure > summary::-webkit-details-marker { display: none; }
    .mk-nav-trigger::marker, .mk-mobile-disclosure > summary::marker { content: ''; }
    .mk-menu-chevron { flex: none; width: 6px; height: 6px; border-right: 1.5px solid currentColor; border-bottom: 1.5px solid currentColor; transform: translateY(-2px) rotate(45deg); }
    .mk-nav .mk-nav-disclosure[open] > .mk-nav-trigger { opacity: 1; color: var(--mk-menu-text); border-color: var(--mk-menu-border); background: var(--mk-menu-surface); }
    .mk-nav-disclosure[open] .mk-menu-chevron { transform: translateY(2px) rotate(225deg); }
    .mk-nav .mk-nav-trigger.is-active::after { display: none; }
    .mk-nav.has-open-menu { background: var(--mk-menu-bg); border-color: var(--mk-menu-border); }
    .mk-nav .mk-mega {
        position: absolute; top: calc(100% + 9px); left: 50%; transform: translateX(-50%);
        display: grid; grid-template-columns: 218px minmax(0, 1fr); gap: 22px;
        width: min(940px, calc(100vw - 48px)); max-height: calc(100dvh - 106px); overflow-y: auto;
        padding: 22px; border: 1px solid var(--mk-menu-border); border-radius: 18px;
        background: var(--mk-menu-bg); color: var(--mk-menu-text);
        box-shadow: 0 24px 64px #0000004d, 0 0 0 1px #199cff0a;
        font-family: 'Inter', 'Segoe UI', sans-serif; letter-spacing: normal;
        overscroll-behavior: contain;
    }
    body.gs-light .mk-nav .mk-mega { box-shadow: 0 24px 60px #24466a26, 0 0 0 1px #ffffffc0; }
    .mk-nav-disclosure:not([open]) > .mk-mega { display: none; }
    .mk-mega-pages, .mk-mega-group, .mk-mega-link > span { min-width: 0; }
    .mk-mega-heading { display: flex; align-items: center; justify-content: space-between; gap: 15px; padding: 3px 7px 15px; border-bottom: 1px solid var(--mk-menu-border); margin-bottom: 9px; }
    .mk-mega-heading > span, .mk-mega-group > h3 { margin: 0; color: var(--mk-menu-accent); font-size: 11px; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; }
    .mk-mega-heading > a { font-size: 13px; font-weight: 500; color: var(--mk-menu-muted); text-decoration: none; }
    .mk-mega-heading > a:hover { color: var(--mk-menu-accent); }
    .mk-mega-links { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 2px 9px; list-style: none; padding: 0; margin: 0; }
    .mk-mega-link { display: flex; align-items: center; gap: 11px; min-height: 67px; padding: 10px 7px; border: 1px solid transparent; border-radius: 10px; color: var(--mk-menu-text); text-decoration: none; }
    .mk-mega-link:hover { color: var(--mk-menu-text); background: var(--mk-menu-hover); border-color: var(--mk-menu-border); }
    .mk-mega-link strong { display: block; font-size: 14px; font-weight: 600; line-height: 1.5; }
    .mk-mega-link small { display: block; margin-top: 3px; font-size: 13px; line-height: 1.6; font-weight: 400; color: var(--mk-menu-muted); }
    .mk-mega-icon { display: inline-flex; flex: 0 0 34px; width: 34px; height: 36px; align-items: center; justify-content: center; border: 1px solid var(--mk-menu-border); border-radius: 10px; color: var(--mk-menu-accent); background: var(--mk-menu-surface); }
    .mk-mega-arrow { margin-left: auto; font-size: 21px; color: var(--mk-menu-muted); }
    .mk-mega-groups-split { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
    .mk-mega-groups-split .mk-mega-links { grid-template-columns: 1fr; }
    .mk-mega-groups-split .mk-mega-group > h3 { padding: 9px 8px 4px; color: var(--mk-menu-muted); }
    .mk-mega-groups-split .mk-mega-group + .mk-mega-group { border-left: 1px solid var(--mk-menu-border); padding-left: 9px; }
    /* The card shows on the left but stays after the links in the markup, so Tab and screen readers reach the pages first. */
    .mk-mega-feature { order: -1; display: flex; flex-direction: column; padding: 21px 18px; border: 1px solid var(--mk-menu-border); border-radius: 13px; background: radial-gradient(ellipse at 0 100%, #087de026, transparent 75%), var(--mk-menu-surface); }
    .mk-mega-eyebrow { color: var(--mk-menu-accent); font-size: 10px; line-height: 1.6; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; }
    .mk-mega-feature h3 { margin: 18px 0 12px; color: var(--mk-menu-text); font-family: 'Plus Jakarta Sans', 'Inter', sans-serif; font-size: 24px; font-weight: 700; line-height: 1.3; letter-spacing: -.035em; }
    .mk-mega-feature h3 span { color: var(--mk-menu-accent); }
    .mk-mega-feature p { margin: 0; color: var(--mk-menu-muted); font-size: 14px; line-height: 1.8; }
    .mk-mega-feature-icons { display: flex; gap: 9px; margin: 22px 0; }
    .mk-mega-cta { display: flex; align-items: center; justify-content: center; gap: 12px; margin-top: auto; padding: 11px 10px; min-height: 44px; border: 1px solid #258bff; border-radius: 9px; background: #0864d9; color: #fff; font-size: 14px; line-height: 1.5; font-weight: 600; text-decoration: none; text-align: center; }
    a.mk-mega-cta:hover { color: #fff; background: #0755bc; }
    .mk-mega a:focus-visible, .mk-nav-trigger:focus-visible, .mk-mobile-pages a:focus-visible { outline: 2px solid var(--mk-menu-accent); outline-offset: 3px; }

    /* Keep the current drawer; its category rows disclose the same pages in place. */
    .mk-mobile-disclosure > summary { cursor: pointer; list-style: none; }
    .mk-mobile-disclosure[open] > summary { border-color: var(--mk-menu-border); background: var(--mk-menu-surface); color: var(--mk-menu-accent); }
    .mk-mobile-disclosure > summary::after { transform: translateY(-2px) rotate(135deg); opacity: .75; }
    .mk-mobile-disclosure[open] > summary::after { transform: translateY(2px) rotate(-45deg); }
    .mk-mobile-pages { padding: 10px 5px 14px; }
    .mk-mobile-pages ul { display: grid; gap: 2px; list-style: none; margin: 0; padding: 0; }
    .mk-mobile-pages li > a { display: flex; align-items: center; gap: 12px; min-height: 46px; padding: 8px 10px; border-radius: 10px; color: var(--mk-menu-text); font-size: 15px; line-height: 1.5; font-weight: 500; text-decoration: none; }
    .mk-mobile-pages li > a:hover { background: var(--mk-menu-hover); }
    .mk-mobile-pages .mk-mega-icon { flex-basis: 29px; width: 29px; height: 30px; border-radius: 8px; }
    .mk-mobile-pages .mk-mega-icon svg { width: 17px; height: 17px; }
    .mk-mobile-pages h3 { margin: 15px 10px 5px; color: var(--mk-menu-muted); font-size: 12px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; }
    .mk-mobile-overview { display: flex; align-items: center; gap: 10px; padding: 12px 10px; margin-top: 5px; min-height: 44px; color: var(--mk-menu-accent); font-size: 14px; font-weight: 600; text-decoration: none; }
    .mk-nav-drawer .mk-nav-drawer-head { position: sticky; top: 0; z-index: 2; background: var(--gs-bg); flex-shrink: 0; }
    .mk-nav-drawer-links { padding-bottom: 22px; }
    @media (min-width: 1180px) and (max-width: 1279px) {
        .mk-nav .mk-nav-links { gap: 5px; }
        .mk-nav .mk-nav-trigger { padding-inline: 5px; gap: 6px; }
    }
    @media (prefers-reduced-motion: no-preference) {
        .mk-nav-disclosure[open] > .mk-mega { animation: mk-mega-in 130ms ease-out; }
        @keyframes mk-mega-in { from { opacity: 0; margin-top: -5px; } to { opacity: 1; margin-top: 0; } }
    }
</style>
@endonce
