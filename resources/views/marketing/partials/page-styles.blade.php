{{-- Shared design system for all public marketing pages.
     Extracted from welcome.blade.php so headings, body text,
     eyebrows, and buttons stay consistent across the site.
     Theme-aware: respects gs-light / dark toggle from the nav. --}}
<style>
    :root {
        color-scheme: dark;
        --gs-bg: #030712;
        --gs-bg-soft: #07111f;
        --gs-surface: rgba(10, 18, 32, 0.76);
        --gs-surface-strong: #0b1220;
        --gs-text: #f8fafc;
        --gs-muted: #a7b0c0;
        --gs-faint: #64748b;
        --gs-border: rgba(255, 255, 255, 0.1);
        --gs-accent: #006bff;
        --gs-accent-2: #65a9ff;
        --gs-good: #22c55e;
        --gs-risk: #fb7185;
        --gs-shadow: 0 30px 90px rgba(0, 21, 56, 0.5);
    }

    body.gs-light {
        color-scheme: light;
        --gs-bg: #f8fafc;
        --gs-bg-soft: #eef5ff;
        --gs-surface: rgba(255, 255, 255, 0.82);
        --gs-surface-strong: #ffffff;
        --gs-text: #050816;
        --gs-muted: #475569;
        --gs-faint: #64748b;
        --gs-accent-2: #005bd6;
        --gs-border: rgba(15, 23, 42, 0.11);
        --gs-shadow: 0 28px 70px rgba(15, 23, 42, 0.13);
    }

    body {
        margin: 0;
        background: var(--gs-bg);
        color: var(--gs-text);
        font-family: "Plus Jakarta Sans", Inter, sans-serif;
        transition: background-color 240ms ease, color 240ms ease;
    }

    body::before {
        content: "";
        position: fixed;
        inset: 0;
        pointer-events: none;
        z-index: -2;
        background:
            radial-gradient(circle at 78% 9%, rgba(0, 107, 255, 0.28), transparent 31rem),
            radial-gradient(circle at 16% 17%, rgba(101, 169, 255, 0.13), transparent 29rem),
            linear-gradient(180deg, var(--gs-bg), var(--gs-bg-soft) 47%, var(--gs-bg));
    }

    body.gs-light[data-marketing="true"]::before {
        background:
            linear-gradient(115deg, rgba(255, 255, 255, 0.88) 0%, rgba(232, 243, 255, 0.60) 36%, rgba(255, 255, 255, 0.88) 76%),
            radial-gradient(ellipse 92rem 46rem at 92% 8%, rgba(0, 107, 255, 0.32), transparent 68%),
            radial-gradient(ellipse 70rem 36rem at -6% 24%, rgba(101, 169, 255, 0.24), transparent 66%),
            radial-gradient(ellipse 72rem 34rem at 64% 112%, rgba(116, 71, 255, 0.13), transparent 70%),
            linear-gradient(180deg, #f8fbff 0%, #eaf4ff 42%, #f8fbff 100%);
    }

    body.gs-light[data-marketing="true"]::after {
        content: "";
        position: fixed;
        inset: 0;
        pointer-events: none;
        z-index: -1;
        background:
            repeating-linear-gradient(115deg, rgba(0, 107, 255, 0.06) 0 1px, transparent 1px 26px),
            linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.72), transparent);
        opacity: 0.42;
        mask-image: linear-gradient(180deg, rgba(0, 0, 0, 0.85), rgba(0, 0, 0, 0.28) 55%, rgba(0, 0, 0, 0.7));
    }

    .gs-page * {
        box-sizing: border-box;
    }

    .gs-page {
        font-family: "Plus Jakarta Sans", Inter, sans-serif;
    }

    .gs-container {
        width: min(1400px, calc(100% - 40px));
        margin: 0 auto;
    }

    .gs-section {
        padding: 96px 0;
    }

    .gs-hero {
        padding: 160px 0 58px;
        overflow: hidden;
    }

    .gs-eyebrow {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        width: fit-content;
        border: 1px solid rgba(0, 107, 255, 0.4);
        border-radius: 999px;
        padding: 7px 11px;
        color: var(--gs-accent-2);
        background: rgba(0, 107, 255, 0.09);
        font-size: 11px;
        font-weight: 900;
        letter-spacing: 0.08em;
        text-transform: uppercase;
    }

    .gs-eyebrow::before {
        content: "";
        width: 7px;
        height: 7px;
        border-radius: 999px;
        background: var(--gs-accent);
        box-shadow: 0 0 22px var(--gs-accent);
    }

    .gs-h1,
    .gs-h2,
    .gs-h3 {
        margin: 0;
        color: var(--gs-text);
        font-family: "Plus Jakarta Sans", Inter, sans-serif;
        letter-spacing: 0;
        line-height: 0.98;
    }

    .gs-h1 {
        margin-top: 24px;
        font-size: clamp(46px, 6vw, 88px);
        font-weight: 800;
    }

    .gs-h2 {
        font-size: clamp(34px, 4vw, 58px);
        font-weight: 800;
    }

    .gs-h3 {
        font-size: 22px;
        font-weight: 800;
        line-height: 1.15;
    }

    .gs-gradient-text {
        color: transparent;
        background: linear-gradient(110deg, #ffffff, #60a5fa 42%, #006bff);
        -webkit-background-clip: text;
        background-clip: text;
    }

    body.gs-light .gs-gradient-text {
        background: linear-gradient(110deg, #050816, #006bff 46%, #7447ff);
        -webkit-background-clip: text;
        background-clip: text;
    }

    .gs-lede {
        max-width: 660px;
        margin: 24px 0 0;
        color: var(--gs-muted);
        font-size: clamp(17px, 1.7vw, 21px);
        line-height: 1.65;
    }

    .gs-hero-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 14px;
        margin-top: 32px;
    }

    .gs-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 9px;
        min-height: 46px;
        border-radius: 10px;
        border: 1px solid transparent;
        padding: 0 18px;
        font-size: 14px;
        font-weight: 800;
        text-decoration: none;
        transition: transform 180ms ease, border-color 180ms ease, background 180ms ease, box-shadow 180ms ease;
        white-space: nowrap;
    }

    .gs-btn:hover {
        transform: translateY(-1px);
    }

    .gs-btn-primary {
        color: #ffffff;
        background: linear-gradient(135deg, var(--gs-accent), #1684ff);
        box-shadow: 0 18px 42px rgba(0, 107, 255, 0.32);
    }

    .gs-btn-secondary {
        color: var(--gs-text);
        border-color: var(--gs-border);
        background: var(--gs-surface);
    }

    .gs-trust {
        display: flex;
        align-items: center;
        gap: 14px;
        margin-top: 28px;
        color: var(--gs-muted);
        font-size: 13px;
        font-weight: 700;
    }

    .gs-avatars {
        display: flex;
    }

    .gs-avatar {
        width: 34px;
        height: 34px;
        border-radius: 999px;
        border: 2px solid var(--gs-bg);
        margin-left: -8px;
        background: linear-gradient(135deg, #e0f2fe, #fef3c7);
        display: grid;
        place-items: center;
        color: #172033;
        font-size: 11px;
        font-weight: 900;
    }

    .gs-avatar:first-child {
        margin-left: 0;
    }

    /* ===========================================================
       Theme-aware overrides for marketing pages
       LIGHT mode: blue-tinted body (#f8fafc), bg-white sections
       transparent so body shows through, cards stay white.
       DARK mode: dark body, sections + cards swap to dark surfaces.
       =========================================================== */

    /* Body backdrop overrides — let var(--gs-bg) drive */
    body.gs-page,
    body[data-marketing="true"] {
        background: var(--gs-bg);
        color: var(--gs-text);
    }

    /* Sections previously hard-coded to bg-white pick up the body bg
       so the blue-tinted light surface shows through */
    body[data-marketing="true"] .gs-page section.bg-white,
    body[data-marketing="true"] section.bg-white {
        background: transparent;
    }

    /* Slate-50 sections become the soft secondary surface */
    body[data-marketing="true"] section.bg-slate-50 {
        background: var(--gs-bg-soft);
    }

    body.gs-light[data-marketing="true"] section.bg-slate-50 {
        background:
            radial-gradient(ellipse 58rem 26rem at 12% 0%, rgba(0, 107, 255, 0.10), transparent 70%),
            radial-gradient(ellipse 48rem 22rem at 88% 100%, rgba(101, 169, 255, 0.13), transparent 72%),
            linear-gradient(180deg, rgba(239, 247, 255, 0.92), rgba(248, 251, 255, 0.84));
    }

    /* Footer matches the body bg */
    body[data-marketing="true"] footer.bg-white {
        background: transparent;
    }
    body.gs-light[data-marketing="true"] footer.bg-white {
        background:
            linear-gradient(180deg, rgba(248, 251, 255, 0), rgba(232, 244, 255, 0.72));
    }
    body[data-marketing="true"] footer.border-t {
        border-color: var(--gs-border);
    }

    /* Dark-mode-only overrides — kick in when gs-light is OFF */
    body:not(.gs-light)[data-marketing="true"] .pricing-card,
    body:not(.gs-light)[data-marketing="true"] .pricing-addon-card,
    body:not(.gs-light)[data-marketing="true"] .sol-card,
    body:not(.gs-light)[data-marketing="true"] .sol-pain-row,
    body:not(.gs-light)[data-marketing="true"] .feat-card,
    body:not(.gs-light)[data-marketing="true"] .feat-pillar,
    body:not(.gs-light)[data-marketing="true"] .cust-case,
    body:not(.gs-light)[data-marketing="true"] .cust-testimonial,
    body:not(.gs-light)[data-marketing="true"] .cust-logo,
    body:not(.gs-light)[data-marketing="true"] .res-card,
    body:not(.gs-light)[data-marketing="true"] .res-featured {
        background: var(--gs-surface-strong);
        color: var(--gs-text);
        border-color: var(--gs-border);
    }

    body:not(.gs-light)[data-marketing="true"] .res-section-nav {
        background: rgba(11, 18, 32, 0.92);
        border-bottom-color: var(--gs-border);
    }

    body:not(.gs-light)[data-marketing="true"] .pricing-table thead th,
    body:not(.gs-light)[data-marketing="true"] .pricing-table tbody td {
        color: var(--gs-text);
    }

    body:not(.gs-light)[data-marketing="true"] .pricing-table tbody tr td[colspan] {
        background: var(--gs-bg-soft);
        color: var(--gs-accent-2);
    }

    body:not(.gs-light)[data-marketing="true"] .pricing-faq summary {
        color: var(--gs-text);
    }
    body:not(.gs-light)[data-marketing="true"] .pricing-faq p {
        color: var(--gs-muted);
    }

    /* Tailwind text-slate-* utilities → theme variables in dark mode */
    body:not(.gs-light)[data-marketing="true"] .text-slate-950,
    body:not(.gs-light)[data-marketing="true"] .text-slate-900,
    body:not(.gs-light)[data-marketing="true"] .text-slate-800 {
        color: var(--gs-text);
    }
    body:not(.gs-light)[data-marketing="true"] .text-slate-700,
    body:not(.gs-light)[data-marketing="true"] .text-slate-600 {
        color: var(--gs-muted);
    }
    body:not(.gs-light)[data-marketing="true"] .text-slate-500,
    body:not(.gs-light)[data-marketing="true"] .text-slate-400 {
        color: var(--gs-faint);
    }

    /* Borders */
    body:not(.gs-light)[data-marketing="true"] .border-slate-200,
    body:not(.gs-light)[data-marketing="true"] .border-slate-100 {
        border-color: var(--gs-border);
    }

    /* ===========================================================
       Element-level dark-mode overrides for page-specific classes.
       Each entry covers an element used across solutions / features /
       customers / resources / pricing whose hardcoded colors needed
       a paired dark variant.
       =========================================================== */

    /* Solutions: persona metric pill, flow steps, before/after rows */
    body:not(.gs-light)[data-marketing="true"] .sol-metric {
        background: linear-gradient(135deg, rgba(37, 99, 235, 0.16), rgba(56, 189, 248, 0.16));
        border-color: rgba(96, 165, 250, 0.25);
    }
    body:not(.gs-light)[data-marketing="true"] .sol-metric-value {
        color: var(--gs-text);
    }
    body:not(.gs-light)[data-marketing="true"] .sol-metric-label {
        color: var(--gs-muted);
    }
    body:not(.gs-light)[data-marketing="true"] .sol-pain-before {
        color: var(--gs-faint);
    }
    body:not(.gs-light)[data-marketing="true"] .sol-pain-after {
        color: var(--gs-text);
    }

    /* Features: category quick-nav links, pillars, icon badges */
    body:not(.gs-light)[data-marketing="true"] .feat-catnav a {
        background: rgba(255, 255, 255, 0.04);
        border-color: var(--gs-border);
    }
    body:not(.gs-light)[data-marketing="true"] .feat-catnav a:hover {
        background: rgba(59, 130, 246, 0.18);
        border-color: rgba(147, 197, 253, 0.4);
    }

    /* Customers: logo wall, stat cards, testimonials, quote mark */
    body:not(.gs-light)[data-marketing="true"] .cust-logo {
        color: var(--gs-muted);
    }
    body:not(.gs-light)[data-marketing="true"] .cust-logo:hover {
        color: var(--gs-accent-2);
        border-color: rgba(196, 181, 253, 0.45);
    }
    body:not(.gs-light)[data-marketing="true"] .cust-stat {
        background: linear-gradient(135deg, rgba(13, 22, 40, 0.92), rgba(30, 27, 75, 0.92));
        border-color: rgba(196, 181, 253, 0.18);
    }
    body:not(.gs-light)[data-marketing="true"] .cust-quote-mark {
        color: rgba(196, 181, 253, 0.35);
    }
    body:not(.gs-light)[data-marketing="true"] .cust-case blockquote.bg-slate-50 {
        background: var(--gs-bg-soft);
        color: var(--gs-muted);
    }

    /* Resources: featured card, time pills, sticky in-page nav */
    body:not(.gs-light)[data-marketing="true"] .res-featured {
        background:
            radial-gradient(600px 400px at 100% 0%, rgba(37, 99, 235, 0.18), transparent 65%),
            linear-gradient(135deg, var(--gs-surface-strong) 0%, rgba(16, 185, 129, 0.06) 100%);
        border-color: rgba(16, 185, 129, 0.3);
    }
    body:not(.gs-light)[data-marketing="true"] .res-card-time {
        color: var(--gs-faint);
    }
    body:not(.gs-light)[data-marketing="true"] .res-section-nav-link {
        color: var(--gs-muted);
    }
    body:not(.gs-light)[data-marketing="true"] .res-section-nav-link:hover {
        color: var(--gs-accent-2);
        border-bottom-color: var(--gs-accent);
    }

    /* Dark CTA bands (bg-slate-950 sections) — give a subtle gradient
       so they stay visually distinct from the dark body */
    body:not(.gs-light)[data-marketing="true"] section.bg-slate-950 {
        background:
            radial-gradient(600px 300px at 50% 0%, rgba(37, 99, 235, 0.18), transparent 70%),
            linear-gradient(135deg, #060c1a 0%, #0b1220 100%);
        border-top: 1px solid var(--gs-border);
    }

    /* Pricing: billing toggle + addon section text */
    body:not(.gs-light)[data-marketing="true"] .pricing-billing-switch {
        color: var(--gs-text);
    }
    body:not(.gs-light)[data-marketing="true"] .pricing-billing-switch [data-billing-label] {
        color: var(--gs-muted);
    }

    /* Footers across all marketing pages */
    body:not(.gs-light)[data-marketing="true"] footer .text-slate-500 {
        color: var(--gs-muted);
    }
    body:not(.gs-light)[data-marketing="true"] footer a:hover {
        color: var(--gs-accent-2);
    }

    /* Generic Tailwind utilities that show up in cards and banners */
    body:not(.gs-light)[data-marketing="true"] .bg-slate-50:not(section):not(footer) {
        background: var(--gs-bg-soft);
    }

    /* Light-mode polish: keep the dark CTA bands visually anchored
       on the blue-tinted page background */
    body.gs-light[data-marketing="true"] section.bg-slate-950 {
        background:
            radial-gradient(700px 320px at 50% 0%, rgba(37, 99, 235, 0.4), transparent 70%),
            linear-gradient(135deg, #050118 0%, #0b1120 60%, #14063b 100%);
    }

    /* Headings inside the dark CTA bands stay white even in light mode —
       otherwise gs-h* picks up var(--gs-text) and camouflages on the
       dark gradient above. */
    body.gs-light[data-marketing="true"] section.bg-slate-950 .gs-h1,
    body.gs-light[data-marketing="true"] section.bg-slate-950 .gs-h2,
    body.gs-light[data-marketing="true"] section.bg-slate-950 .gs-h3 {
        color: #ffffff;
    }

    /* ===========================================================
       Light-mode HERO bg matches the home page's blue body gradient.
       In dark mode each hero keeps its bespoke dark gradient.
       =========================================================== */

    body.gs-light[data-marketing="true"] .sol-hero,
    body.gs-light[data-marketing="true"] .feat-hero,
    body.gs-light[data-marketing="true"] .cust-hero,
    body.gs-light[data-marketing="true"] .res-hero,
    body.gs-light[data-marketing="true"] .pricing-hero,
    body.gs-light[data-marketing="true"] .infrastructure-hero {
        --mk-hero-light-sfx: linear-gradient(135deg, transparent, transparent);
        background:
            var(--mk-hero-light-sfx),
            radial-gradient(ellipse 72rem 36rem at 82% 0%, rgba(0, 107, 255, 0.22), transparent 68%),
            radial-gradient(ellipse 58rem 30rem at 10% 18%, rgba(101, 169, 255, 0.18), transparent 68%),
            linear-gradient(180deg, rgba(248, 251, 255, 0.98), rgba(232, 244, 255, 0.88) 52%, rgba(248, 251, 255, 0.96));
        color: var(--gs-text);
    }

    body.gs-light[data-marketing="true"] .sol-hero {
        --mk-hero-light-sfx:
            repeating-linear-gradient(135deg, rgba(0, 107, 255, 0.13) 0 1px, transparent 1px 18px),
            linear-gradient(100deg, rgba(0, 107, 255, 0.08), transparent 42%, rgba(14, 165, 233, 0.10));
    }

    body.gs-light[data-marketing="true"] .feat-hero {
        --mk-hero-light-sfx:
            repeating-linear-gradient(90deg, rgba(37, 99, 235, 0.09) 0 1px, transparent 1px 42px),
            repeating-linear-gradient(0deg, rgba(14, 165, 233, 0.07) 0 1px, transparent 1px 42px),
            linear-gradient(135deg, rgba(255, 255, 255, 0.38), transparent);
    }

    body.gs-light[data-marketing="true"] .cust-hero {
        --mk-hero-light-sfx:
            radial-gradient(ellipse 52rem 28rem at 22% 20%, rgba(124, 58, 237, 0.16), transparent 68%),
            linear-gradient(125deg, rgba(0, 107, 255, 0.08), rgba(255, 255, 255, 0.26) 45%, rgba(99, 102, 241, 0.10));
    }

    body.gs-light[data-marketing="true"] .res-hero {
        --mk-hero-light-sfx:
            repeating-linear-gradient(140deg, rgba(14, 165, 233, 0.12) 0 1px, transparent 1px 22px),
            radial-gradient(ellipse 44rem 24rem at 76% 18%, rgba(16, 185, 129, 0.12), transparent 68%);
    }

    body.gs-light[data-marketing="true"] .pricing-hero {
        --mk-hero-light-sfx:
            radial-gradient(ellipse 74rem 30rem at 50% 4%, rgba(0, 107, 255, 0.24), transparent 70%),
            linear-gradient(90deg, rgba(37, 99, 235, 0.12), rgba(255, 255, 255, 0.16) 52%, rgba(116, 71, 255, 0.10));
    }

    body.gs-light[data-marketing="true"] .infrastructure-hero {
        --mk-hero-light-sfx:
            repeating-linear-gradient(90deg, rgba(0, 107, 255, 0.08) 0 1px, transparent 1px 34px),
            linear-gradient(135deg, rgba(14, 165, 233, 0.12), transparent 58%);
    }

    /* Pricing + infrastructure keep the stock image visible in light mode
       beneath the blue flare layers. */
    body.gs-light[data-marketing="true"] .pricing-hero,
    body.gs-light[data-marketing="true"] .infrastructure-hero {
        background-image:
            var(--mk-hero-light-sfx),
            linear-gradient(90deg, rgba(248, 251, 255, 0.98) 0%, rgba(232, 244, 255, 0.84) 46%, rgba(248, 251, 255, 0.34) 100%),
            radial-gradient(ellipse 72rem 36rem at 82% 0%, rgba(0, 107, 255, 0.22), transparent 68%),
            radial-gradient(ellipse 58rem 30rem at 10% 18%, rgba(101, 169, 255, 0.18), transparent 68%),
            url('{{ asset('assets/images/trainers/personal-trainer-coaching-04.jpg') }}');
        background-position: center, center, center, center, center right;
        background-repeat: repeat, no-repeat, no-repeat, no-repeat, no-repeat;
        background-size: auto, auto, auto, auto, cover;
    }

    /* Text inside light heroes: flip white → dark, slate-200/300 → muted */
    body.gs-light[data-marketing="true"] .sol-hero .text-white,
    body.gs-light[data-marketing="true"] .feat-hero .text-white,
    body.gs-light[data-marketing="true"] .cust-hero .text-white,
    body.gs-light[data-marketing="true"] .res-hero .text-white,
    body.gs-light[data-marketing="true"] .pricing-hero .text-white,
    body.gs-light[data-marketing="true"] .infrastructure-hero .text-white {
        color: var(--gs-text);
    }
    body.gs-light[data-marketing="true"] .sol-hero .text-slate-200,
    body.gs-light[data-marketing="true"] .feat-hero .text-slate-200,
    body.gs-light[data-marketing="true"] .cust-hero .text-slate-200,
    body.gs-light[data-marketing="true"] .cust-hero .text-slate-300,
    body.gs-light[data-marketing="true"] .res-hero .text-slate-200,
    body.gs-light[data-marketing="true"] .pricing-hero .text-slate-200,
    body.gs-light[data-marketing="true"] .infrastructure-hero .text-slate-200 {
        color: var(--gs-muted);
    }

    /* Hero accent labels (blue-200, emerald-200, purple-200) → vibrant blue */
    body.gs-light[data-marketing="true"] .sol-hero .text-blue-200,
    body.gs-light[data-marketing="true"] .feat-hero .text-blue-200,
    body.gs-light[data-marketing="true"] .res-hero .text-emerald-200,
    body.gs-light[data-marketing="true"] .res-hero .text-emerald-300,
    body.gs-light[data-marketing="true"] .cust-hero .text-purple-200 {
        color: var(--gs-accent);
    }

    /* Hero translucent tiles / blur cards: lift opacity + flip border */
    body.gs-light[data-marketing="true"] .sol-hero .bg-white\/8,
    body.gs-light[data-marketing="true"] .feat-hero .bg-white\/6,
    body.gs-light[data-marketing="true"] .res-hero .bg-white\/8,
    body.gs-light[data-marketing="true"] .cust-hero .bg-white\/8,
    body.gs-light[data-marketing="true"] .feat-hero .feat-catnav a {
        background: rgba(255, 255, 255, 0.78);
    }

    body.gs-light[data-marketing="true"] .sol-hero .border-white\/12,
    body.gs-light[data-marketing="true"] .feat-hero .border-white\/10,
    body.gs-light[data-marketing="true"] .res-hero .border-white\/12,
    body.gs-light[data-marketing="true"] .cust-hero .border-white\/12 {
        border-color: rgba(15, 23, 42, 0.12);
    }

    /* Hero outline/secondary CTAs that used border-white/35 + text-white
       — convert them to a slate outline button on light hero */
    body.gs-light[data-marketing="true"] .sol-hero a.border-white\/35,
    body.gs-light[data-marketing="true"] .feat-hero a.border-white\/35,
    body.gs-light[data-marketing="true"] .cust-hero a.border-white\/35,
    body.gs-light[data-marketing="true"] .res-hero a.border-white\/35,
    body.gs-light[data-marketing="true"] .pricing-hero a.border-white\/35,
    body.gs-light[data-marketing="true"] .infrastructure-hero a.border-white\/35 {
        border-color: rgba(15, 23, 42, 0.18);
        color: var(--gs-text);
    }
    body.gs-light[data-marketing="true"] .sol-hero a.border-white\/35:hover,
    body.gs-light[data-marketing="true"] .feat-hero a.border-white\/35:hover,
    body.gs-light[data-marketing="true"] .cust-hero a.border-white\/35:hover,
    body.gs-light[data-marketing="true"] .res-hero a.border-white\/35:hover,
    body.gs-light[data-marketing="true"] .pricing-hero a.border-white\/35:hover,
    body.gs-light[data-marketing="true"] .infrastructure-hero a.border-white\/35:hover {
        background: rgba(15, 23, 42, 0.05);
        border-color: var(--gs-accent);
    }

    /* Pricing hero check tick row at the bottom of the hero */
    body.gs-light[data-marketing="true"] .pricing-hero .text-white\/86,
    body.gs-light[data-marketing="true"] .pricing-hero .text-white\/80 {
        color: var(--gs-muted);
    }

    /* ===========================================================
       Light-mode NAVIGATION (non-scrolled state):
       use the blue logo + dark text so the header is visible on
       the light blue hero background. Scrolled state already
       reads dark on the glassy white surface.
       =========================================================== */

    body.gs-light nav:not(.is-scrolled) .mk-nav-link {
        color: rgba(15, 23, 42, 0.78);
    }

    body.gs-light nav:not(.is-scrolled) .mk-nav-link:hover {
        color: #0f172a;
    }

    body.gs-light nav:not(.is-scrolled) .mk-nav-login {
        border-color: rgba(0, 107, 255, 0.28);
        color: #005fdd;
        background: rgba(255, 255, 255, 0.72);
    }

    body.gs-light nav:not(.is-scrolled) .mk-nav-login:hover {
        border-color: rgba(0, 107, 255, 0.55);
        color: #003db5;
        background: rgba(255, 255, 255, 0.92);
    }

    @media (max-width: 640px) {
        body[data-marketing="true"] .gs-container {
            width: min(100% - 28px, 1400px);
        }

        body[data-marketing="true"] .gs-section {
            padding: 64px 0;
        }

        body[data-marketing="true"] .sol-hero,
        body[data-marketing="true"] .feat-hero,
        body[data-marketing="true"] .cust-hero,
        body[data-marketing="true"] .res-hero,
        body[data-marketing="true"] .pricing-hero {
            padding-top: 5.5rem;
        }

        body[data-marketing="true"] .sol-hero > div,
        body[data-marketing="true"] .feat-hero > div,
        body[data-marketing="true"] .cust-hero > div,
        body[data-marketing="true"] .res-hero > div,
        body[data-marketing="true"] .pricing-hero > div {
            min-height: 0;
            padding-top: 4.5rem;
            padding-bottom: 3.75rem;
        }

        body[data-marketing="true"] .gs-h1 {
            margin-top: 1rem;
            font-size: clamp(2.35rem, 10.5vw, 3.25rem);
            line-height: 1.12;
        }

        body[data-marketing="true"] .gs-h2 {
            font-size: clamp(2rem, 8.5vw, 2.65rem);
            line-height: 1.15;
        }

        body[data-marketing="true"] .gs-h3 {
            font-size: 1.12rem;
            line-height: 1.2;
        }

        body[data-marketing="true"] .gs-lede {
            margin-top: 1rem;
            font-size: 1rem;
            line-height: 1.75;
        }

        body[data-marketing="true"] .gs-eyebrow {
            max-width: 100%;
            white-space: normal;
        }

        body[data-marketing="true"] .gs-hero-actions {
            flex-direction: column;
            align-items: stretch;
            gap: 0.75rem;
            margin-top: 1.5rem;
        }

        body[data-marketing="true"] .gs-hero-actions .gs-btn {
            width: 100%;
            min-height: 3.1rem;
            white-space: normal;
            text-align: center;
        }

        body[data-marketing="true"] :is(.sol-card, .feat-card, .feat-pillar, .cust-case, .cust-testimonial, .res-card, .res-featured) {
            border-radius: 1rem;
            padding: 1.25rem;
        }

        body[data-marketing="true"] .sol-metric {
            width: 100%;
            padding: 0.85rem 1rem;
            text-align: left;
        }

        body[data-marketing="true"] .sol-metric-value {
            font-size: 1.55rem;
        }

        body[data-marketing="true"] .cust-quote-mark {
            font-size: 4.5rem;
        }

        body[data-marketing="true"] .cust-stat {
            border-radius: 1rem;
            padding: 1.35rem;
        }

        body[data-marketing="true"] .cust-stat-value {
            font-size: 2.35rem;
        }

        body[data-marketing="true"] footer > div {
            align-items: flex-start;
            text-align: left;
        }

        body[data-marketing="true"] footer a.inline-flex {
            align-items: flex-start;
        }
    }

    /* ===========================================================
       Feature detail pages (marketing/feature-page.blade.php).
       All classes prefixed fp-. Theme-aware via the gs-* variables:
       dark by default, light handled through the variable swap plus
       a few explicit body.gs-light overrides below.
       =========================================================== */

    .fp-hero {
        padding: 160px 0 58px;
        overflow: hidden;
    }

    body.gs-light[data-marketing="true"] .fp-hero {
        background:
            repeating-linear-gradient(90deg, rgba(37, 99, 235, 0.09) 0 1px, transparent 1px 42px),
            repeating-linear-gradient(0deg, rgba(14, 165, 233, 0.07) 0 1px, transparent 1px 42px),
            radial-gradient(ellipse 72rem 36rem at 82% 0%, rgba(0, 107, 255, 0.22), transparent 68%),
            radial-gradient(ellipse 58rem 30rem at 10% 18%, rgba(101, 169, 255, 0.18), transparent 68%),
            linear-gradient(180deg, rgba(248, 251, 255, 0.98), rgba(232, 244, 255, 0.88) 52%, rgba(248, 251, 255, 0.96));
    }

    .fp-breadcrumbs {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 10px;
        margin-bottom: 34px;
        color: var(--gs-faint);
        font-size: 13px;
        font-weight: 700;
    }

    .fp-breadcrumbs a {
        color: var(--gs-muted);
        text-decoration: none;
        transition: color 180ms ease;
    }

    .fp-breadcrumbs a:hover {
        color: var(--gs-accent-2);
    }

    .fp-hero-copy {
        max-width: 860px;
    }

    .fp-hero-copy .mk-eyebrow {
        margin-bottom: 22px;
    }

    .fp-hero-title {
        margin: 0;
        color: var(--gs-text);
        font-size: clamp(42px, 5.4vw, 76px);
        font-weight: 800;
        line-height: 1.08;
        letter-spacing: -0.025em;
    }

    /* Fast facts strip */
    .fp-stats-section {
        padding-top: 0;
        padding-bottom: 48px;
    }

    .fp-stats-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
        gap: 18px;
    }

    .fp-stat {
        display: grid;
        gap: 6px;
        border: 1px solid var(--gs-border);
        border-radius: 18px;
        padding: 24px 22px;
        background: var(--gs-surface);
        backdrop-filter: blur(20px);
    }

    body:not(.gs-light)[data-marketing="true"] .fp-stat {
        background: var(--gs-surface-strong);
    }

    .fp-stat-value {
        color: var(--gs-text);
        font-size: clamp(28px, 3vw, 40px);
        font-weight: 800;
        line-height: 1.05;
        letter-spacing: -0.02em;
    }

    .fp-stat-label {
        color: var(--gs-muted);
        font-size: 13px;
        font-weight: 700;
        line-height: 1.45;
    }

    /* Capability sections */
    .fp-capability {
        padding: 72px 0;
    }

    .fp-capability-grid {
        display: grid;
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
        align-items: center;
        gap: 56px;
    }

    .fp-capability-grid:not(:has(.fp-capability-media)) {
        grid-template-columns: minmax(0, 760px);
    }

    .fp-capability-grid-flip .fp-capability-copy {
        order: 2;
    }

    .fp-capability-grid-flip .fp-capability-media {
        order: 1;
    }

    .fp-capability-copy .mk-eyebrow {
        margin-bottom: 18px;
    }

    .fp-capability-title {
        font-size: clamp(28px, 3.2vw, 44px);
    }

    .fp-capability-body {
        margin: 20px 0 0;
        color: var(--gs-muted);
        font-size: 16.5px;
        line-height: 1.7;
    }

    .fp-checklist {
        display: grid;
        gap: 12px;
        margin: 26px 0 0;
        padding: 0;
        list-style: none;
    }

    .fp-checklist li {
        display: flex;
        align-items: flex-start;
        gap: 10px;
        color: var(--gs-text);
        font-size: 14.5px;
        font-weight: 600;
        line-height: 1.6;
    }

    .fp-checklist li svg {
        flex-shrink: 0;
        margin-top: 3px;
        color: var(--gs-accent-2);
    }

    .fp-capability-media {
        margin: 0;
    }

    .fp-capability-media img {
        display: block;
        width: 100%;
        height: auto;
        border: 1px solid var(--gs-border);
        border-radius: 22px;
        box-shadow: var(--gs-shadow);
    }

    /* Workflow strip */
    .fp-workflow-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 18px;
        margin: 0;
        padding: 0;
        list-style: none;
        counter-reset: fp-step;
    }

    .fp-workflow-step {
        position: relative;
        border: 1px solid var(--gs-border);
        border-radius: 18px;
        padding: 24px 22px;
        background: var(--gs-surface);
        backdrop-filter: blur(20px);
    }

    body:not(.gs-light)[data-marketing="true"] .fp-workflow-step {
        background: var(--gs-surface-strong);
    }

    .fp-workflow-number {
        display: grid;
        place-items: center;
        width: 34px;
        height: 34px;
        border-radius: 10px;
        color: #ffffff;
        background: linear-gradient(135deg, var(--gs-accent), var(--gs-accent-2));
        font-size: 14px;
        font-weight: 900;
    }

    .fp-workflow-time {
        display: block;
        margin-top: 14px;
        color: var(--gs-accent-2);
        font-size: 11px;
        font-weight: 900;
        letter-spacing: 0.08em;
        text-transform: uppercase;
    }

    .fp-workflow-step h3 {
        margin: 12px 0 0;
        color: var(--gs-text);
        font-size: 17px;
        font-weight: 800;
        line-height: 1.25;
    }

    .fp-workflow-step p {
        margin: 8px 0 0;
        color: var(--gs-muted);
        font-size: 13.5px;
        line-height: 1.6;
    }

    /* Integrations chips */
    .fp-integrations-section {
        padding-top: 0;
        padding-bottom: 48px;
    }

    .fp-integrations {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 16px;
    }

    .fp-integrations-label {
        color: var(--gs-muted);
        font-size: 13px;
        font-weight: 800;
        letter-spacing: 0.06em;
        text-transform: uppercase;
    }

    .fp-integrations-chips {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
    }

    .fp-chip {
        display: inline-flex;
        align-items: center;
        border: 1px solid var(--gs-border);
        border-radius: 999px;
        padding: 8px 14px;
        background: var(--gs-surface);
        color: var(--gs-text);
        font-size: 13px;
        font-weight: 700;
        white-space: nowrap;
    }

    body:not(.gs-light)[data-marketing="true"] .fp-chip {
        background: rgba(255, 255, 255, 0.04);
    }

    /* FAQ */
    .fp-faq-list {
        display: grid;
        gap: 14px;
        max-width: 820px;
        margin: 0 auto;
    }

    .fp-faq {
        border: 1px solid var(--gs-border);
        border-radius: 16px;
        padding: 20px 22px;
        background: var(--gs-surface);
        backdrop-filter: blur(20px);
    }

    body:not(.gs-light)[data-marketing="true"] .fp-faq {
        background: var(--gs-surface-strong);
    }

    .fp-faq summary {
        cursor: pointer;
        color: var(--gs-text);
        font-size: 15.5px;
        font-weight: 800;
        line-height: 1.45;
        list-style: none;
    }

    .fp-faq summary::-webkit-details-marker {
        display: none;
    }

    .fp-faq summary::after {
        content: "+";
        float: right;
        margin-left: 14px;
        color: var(--gs-accent-2);
        font-weight: 900;
    }

    .fp-faq[open] summary::after {
        content: "–";
    }

    .fp-faq p {
        margin: 14px 0 0;
        color: var(--gs-muted);
        font-size: 14.5px;
        line-height: 1.7;
    }

    /* Related features */
    .fp-related-section {
        padding-top: 48px;
    }

    .fp-related-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
        gap: 18px;
    }

    .fp-related-card {
        position: relative;
        display: grid;
        gap: 12px;
        align-content: start;
        border: 1px solid var(--gs-border);
        border-radius: 18px;
        padding: 24px 22px;
        background: var(--gs-surface);
        backdrop-filter: blur(20px);
        text-decoration: none;
        transition: transform 180ms ease, border-color 180ms ease;
    }

    body:not(.gs-light)[data-marketing="true"] .fp-related-card {
        background: var(--gs-surface-strong);
    }

    .fp-related-card:hover {
        transform: translateY(-2px);
        border-color: rgba(0, 107, 255, 0.45);
    }

    .fp-related-title {
        color: var(--gs-text);
        font-size: 16px;
        font-weight: 800;
        line-height: 1.3;
    }

    .fp-related-teaser {
        color: var(--gs-muted);
        font-size: 13px;
        line-height: 1.55;
    }

    .fp-related-arrow {
        position: absolute;
        top: 22px;
        right: 20px;
        color: var(--gs-faint);
        transition: color 180ms ease, transform 180ms ease;
    }

    .fp-related-card:hover .fp-related-arrow {
        color: var(--gs-accent-2);
        transform: translateX(3px);
    }

    @media (max-width: 640px) {
        body[data-marketing="true"] .fp-hero {
            padding-top: 7rem;
            padding-bottom: 3rem;
        }

        body[data-marketing="true"] .fp-hero-title {
            font-size: clamp(2.2rem, 10vw, 3rem);
            line-height: 1.14;
        }

        body[data-marketing="true"] .fp-capability {
            padding: 48px 0;
        }

        body[data-marketing="true"] .fp-capability-grid {
            grid-template-columns: minmax(0, 1fr);
            gap: 28px;
        }

        body[data-marketing="true"] .fp-capability-grid-flip .fp-capability-copy {
            order: 1;
        }

        body[data-marketing="true"] .fp-capability-grid-flip .fp-capability-media {
            order: 2;
        }

        body[data-marketing="true"] .fp-stat,
        body[data-marketing="true"] .fp-workflow-step,
        body[data-marketing="true"] .fp-faq,
        body[data-marketing="true"] .fp-related-card {
            border-radius: 1rem;
            padding: 1.25rem;
        }

        body[data-marketing="true"] .fp-capability-media img {
            border-radius: 1rem;
        }
    }

    /* Features index: links to feature detail pages */
    body[data-marketing="true"] .feat-pillar-v2 h3 a {
        color: inherit;
        text-decoration: none;
    }

    body[data-marketing="true"] .feat-pillar-v2 h3 a:hover {
        color: #65a9ff;
    }

    body[data-marketing="true"] .feat-pillar-v2 .ig-text-link {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        min-height: 44px;
        margin-top: 14px;
        color: #65a9ff;
        font-size: 12px;
        font-weight: 800;
        text-decoration: none;
    }

    body[data-marketing="true"] .feat-pillar-v2 .ig-text-link:hover {
        text-decoration: underline;
    }

    body.gs-light[data-marketing="true"] .feat-pillar-v2 h3 a:hover,
    body.gs-light[data-marketing="true"] .feat-pillar-v2 .ig-text-link {
        color: #2563eb;
    }
</style>
@include('marketing.partials.typography-styles')
