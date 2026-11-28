# Complete UI Mockup Parity Task List Implementation Plan

> Superseded for exact page matching on 2026-05-21 by `docs/plans/2026-05-21-exact-platform-design-parity-redo.md` and the rewritten `specs/003-current-platform-design-parity/` plan.

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Compare every private UI mockup/reference in `resources/design-system/` against production UI surfaces and execute a complete task list that brings production into visual parity.

**Architecture:** Treat `resources/design-system/` as the private visual source of truth and recreate its patterns in production Blade, React, and CSS. Work from foundations to public marketing, owner dashboard, kiosk, auth, and final screenshot evidence, preserving all existing production data, routing, forms, permissions, billing, and kiosk hardware behavior.

**Tech Stack:** Laravel Blade, React, TypeScript/JavaScript, CSS, Vite, PHPUnit, browser visual smoke checks, Android kiosk screenshots where kiosk surfaces change.

---

## Implementation Progress

Last updated: 2026-05-21.

| Section | Status | Evidence |
|---------|--------|----------|
| Phase A001: Private reference boundary | Completed | `resources/design-system/index.html` exists, `public/design-system` is absent, and `rg "design-system" routes public resources/views resources/js` returned no public references. |
| Phase A002: Every reference inventory | Completed | Reference and production inventory tables are complete; the per-reference closure index in `specs/001-design-system-adoption/card-parity-checklist.md` maps all 156 private references to production evidence or reference-only notes. |
| Phase A003: Screenshot evidence structure | Completed | `screenshots/design-parity/.gitkeep` created and `Test-Path screenshots/design-parity` verifies the folder exists. |
| Phase A004: Production token layer | Completed | Shared production design-system tokens are present in `resources/css/app.css`; `npm run build` exits 0. |
| Phase A005: Production card families | Completed | Shared marketing, dashboard, kiosk, and auth card aliases are present in `resources/css/app.css`; `npm run build` exits 0. |
| Phase B: Marketing mockups | Completed | Homepage platform cards, touchpoints, outcomes strip, final CTA, refined responsive navigation, marketing subpage card-family pass, screenshot evidence, and route smoke notes are recorded in the parity checklist. |
| Phase C: Dashboard/app mockups | Completed | Owner app shell, sidebar, topbar, dashboard widgets, payment/member cards, monitoring station card family, screenshot evidence, and route smoke notes are recorded in the parity checklist. |
| Phase D: Kiosk mockups | Completed | Kiosk shell, React stage, sign-in method tiles, PIN keypad, fingerprint prompt, registration Step 1, address-only Step 2, renewal/plans, staff/security guidance cards, and success screen implementation are present in `resources/views/layouts/kiosk.blade.php`, `resources/views/kiosk/partials/react-shell.blade.php`, `resources/js/kiosk/index.tsx`, and `resources/css/app.css`; 1920x1080 Android-tablet screenshots and browser walkthrough evidence are recorded in the parity checklist. |
| Phase E: Auth mockups | Completed | Admin login, tenant staff/member login, password reset, verify email, two-factor challenge, approval waiting, and invitation-expired screens now use the static-inspired auth card family; auth/2FA PHPUnit verification passes and admin plus tenant gym login screenshots are recorded at desktop and mobile widths. |
| Phase H: Complete production coverage matrix | Completed | The matrix covers all 326 Blade files and all 37 JS/TS UI/support files; representative production evidence is recorded in `specs/001-design-system-adoption/card-parity-checklist.md` and `screenshots/design-parity/`. |

## Compared Mockup Inventory

| Reference group | Count | Purpose |
|-----------------|-------|---------|
| `resources/design-system/ui_kits/marketing/` | 21 | Public marketing pages, nav, hero, platform cards, touchpoints, outcomes, CTA, pricing, language behavior |
| `resources/design-system/ui_kits/dashboard/` | 42 | Owner/admin shell, dashboard widgets, members, classes, payments, plans, orders, hardware, campaigns, conversations, SMS, staff, trainers, monitoring |
| `resources/design-system/ui_kits/kiosk/` | 9 | Tablet kiosk header, sign-in grid, fingerprint prompt, PIN pad, registration, welcome back, feedback |
| `resources/design-system/ui_kits/auth/` | 3 | Admin login, gym login, auth styling |
| `resources/design-system/preview/` | 25 | Tokens and reusable primitives: colors, type, spacing, buttons, badges, inputs, cards, rows, metrics, kiosk tiles |
| `resources/design-system/scraps/` | 31 | Static visual mockup images for home, features, pricing, solutions, dashboard, monitoring, kiosk registration, auth, languages |
| `resources/design-system/assets/screenshots/` | 11 | Product screenshots for dashboard, kiosk, POS, reports, failed payments, schedules |
| `resources/design-system/assets/imagery/` and `assets/logo/` | 9 | Brand imagery and logo assets used as source references, not public imports |
| `resources/design-system/` root files | 5 | Private landing page, design docs, implementation notes, and token CSS |

Total private reference inventory: 156 files.

## Production UI Inventory To Plan

Every production UI page group below is assigned in Phase H and the coverage matrix. Counts are from the current `resources/views` and `resources/js` tree.

| Production group | Count | Coverage task |
|------------------|-------|---------------|
| Root Blade pages | 3 | H001 |
| `resources/views/addons/` | 15 | H009 |
| `resources/views/admin/` | 67 | H003, H004, C009 |
| `resources/views/auth/` | 16 | E001-E003 |
| `resources/views/billing/` | 1 | H010 |
| `resources/views/classes/` | 8 | C005, C006 |
| `resources/views/components/` | 22 | H002, H011 |
| `resources/views/dashboard/` | 4 | C001-C003 |
| `resources/views/emails/` | 23 | H010 |
| `resources/views/feedback/` | 2 | H007 |
| `resources/views/gym/` | 4 | C007, H007 |
| `resources/views/kiosk/` | 12 | D001-D008 |
| `resources/views/layouts/` | 7 | C001, D001, E001, H011 |
| `resources/views/legal/` | 4 | H001 |
| `resources/views/marketing/` | 8 | B001-B013 |
| `resources/views/member-portal/` | 12 | H006 |
| `resources/views/members/` | 5 | C004 |
| `resources/views/memberships/` | 4 | C008 |
| `resources/views/onboarding/` | 1 | H007 |
| `resources/views/partials/` | 9 | H011 |
| `resources/views/payments/` | 2 | C007, H010 |
| `resources/views/pos/` | 1 | D008, H010 |
| `resources/views/profile/` | 1 | H007 |
| `resources/views/reach/` | 12 | C010, H008 |
| `resources/views/reports/` | 5 | C011 |
| `resources/views/settings/` | 25 | H005 |
| `resources/views/sitemap/` | 1 | H001 |
| `resources/views/support-tickets/` | 3 | H007 |
| `resources/views/tenant/` | 41 | H002 |
| `resources/js` root support scripts | 9 | H013 |
| `resources/js/kiosk/` | 2 | D001-D008, H013 |
| `resources/js/reach-conversations/` | 18 | H008 |
| `resources/js/settings/` | 1 | H005, H013 |

Total planned production UI inventory: 326 Blade files and 37 JavaScript/TypeScript UI or support files.

## Comparison Summary

### Foundation

The mockups use a strict token language: Plus Jakarta Sans, one brand blue, dark marketing aura, light marketing aura, white app surface, coarse radius scale, glass marketing cards, app cards, kiosk touch cards, and auth panels. Production has styles spread across `resources/css/app.css`, marketing partials, Blade utility classes, and React local classes. The foundation task is to create production-safe tokens and card families before changing screens.

### Marketing

The marketing mockups cover the main homepage, feature pages, solution pages, customer proof pages, resources, pricing, header, hero, platform cards, integrations, touchpoints, outcomes, CTA, footer, language variants, and light/dark variants. Production target files exist for the homepage and most marketing subpages, but pricing is not a first-class production marketing view in the current target list and needs route/view confirmation before adoption.

### Dashboard And Owner App

The dashboard mockups cover far more than the current high-level plan: app shell, sidebar, topbar, dashboard widgets, members, classes, schedule, payments, plans, orders, hardware, campaigns, conversations, SMS, staff, templates, trainers, monitoring, quick actions, tables, and empty states. Production has matching or adjacent surfaces across `resources/views/dashboard`, `resources/views/members`, `resources/views/classes`, `resources/views/payments`, `resources/views/memberships`, `resources/views/reach`, `resources/views/addons`, `resources/views/admin/shop`, `resources/js/dashboard-modern.jsx`, and `resources/js/monitoring-station.jsx`.

### Kiosk

The kiosk mockups cover the tablet shell, sign-in grid, fingerprint, PIN, registration, welcome back, and feedback. Production has a larger live flow in `resources/js/kiosk/index.tsx`, plus Blade fallbacks and POS terminal screens. The task list must preserve scanner readiness, PIN responsiveness, renewal behavior, registration timeouts, and Android tablet sizing.

### Auth

The auth mockups only cover admin and gym login, but production has multiple auth-related screens. The direct parity scope is login, tenant login, invitation acceptance, reset/forgot password, verify email, approval waiting, and two-factor screens using the same auth card family.

## Complete Task List

### Phase A: Foundation And Evidence Setup

#### Task A001: Lock Private Reference Boundary

**Files:**
- Read: `resources/design-system/README.md`
- Read: `resources/design-system/DESIGN.md`
- Read: `resources/design-system/SKILL.md`
- Modify: `specs/001-design-system-adoption/card-parity-checklist.md`

**Work:**
- Confirm `resources/design-system/` remains private.
- Add a checklist row requiring `/design-system/` to return 404 or not be routed publicly.
- Record that static demo components must not be imported into production Vite bundles.

**Verify:**
- Run `rg "design-system" routes public resources/views resources/js`.
- Expected: no public route or public static copy exposes the private reference.

#### Task A002: Inventory Every Reference Mockup

**Files:**
- Read: `resources/design-system/ui_kits/**`
- Read: `resources/design-system/preview/**`
- Read: `resources/design-system/scraps/**`
- Read: `resources/design-system/assets/screenshots/**`
- Modify: `specs/001-design-system-adoption/card-parity-checklist.md`

**Work:**
- Add every UI kit HTML/JSX file to the checklist or mark it as a token/reference-only file.
- Add every scrap and product screenshot as a reference image where it maps to a production surface.
- Mark orphan references as `Reference only` with notes instead of silently ignoring them.

**Verify:**
- Run `rg --files resources/design-system`.
- Expected: every output path is either mapped, reference-only, or intentionally out of scope.

#### Task A003: Create Screenshot Evidence Structure

**Files:**
- Create: `screenshots/design-parity/.gitkeep`
- Modify: `specs/001-design-system-adoption/card-parity-checklist.md`

**Work:**
- Create the screenshot evidence folder.
- Reserve screenshot names for desktop, tablet, mobile, light mode, dark mode, and Android kiosk checks.

**Verify:**
- Run `Test-Path screenshots/design-parity`.
- Expected: `True`.

#### Task A004: Build Production Token Layer

**Files:**
- Read: `resources/design-system/colors_and_type.css`
- Read: `resources/design-system/preview/colors-dark-surfaces.html`
- Read: `resources/design-system/preview/colors-light-surfaces.html`
- Read: `resources/design-system/preview/spacing-radii.html`
- Read: `resources/design-system/preview/spacing-elevation.html`
- Modify: `resources/css/app.css`

**Work:**
- Add production tokens for marketing dark/light surfaces, app surfaces, kiosk surfaces, auth surfaces, typography, spacing, radius, shadow, border, focus, hover, and motion.
- Keep tokens scoped enough to avoid breaking existing Tailwind utility behavior.

**Verify:**
- Run `npm run build`.
- Expected: Vite exits 0.

#### Task A005: Build Production Card Families

**Files:**
- Modify: `resources/css/app.css`
- Modify if needed: `resources/views/marketing/partials/page-styles.blade.php`
- Modify if needed: `resources/views/marketing/partials/home-page-styles.blade.php`

**Work:**
- Add production card families for marketing glass cards, marketing platform cards, app cards, dashboard metric cards, table/list rows, kiosk touch cards, kiosk biometric cards, kiosk form panels, auth cards, status pills, badges, buttons, and inputs.

**Verify:**
- Run `npm run build`.
- Expected: Vite exits 0.

### Phase B: Marketing Mockups

#### Task B001: Adopt Marketing Header And Navigation

**Reference mockups:**
- `resources/design-system/ui_kits/marketing/TopNav.jsx`
- `resources/design-system/ui_kits/marketing/index.html`
- `resources/design-system/scraps/home-es-fresh.jpg`

**Production files:**
- Modify: `resources/views/marketing/partials/navigation.blade.php`
- Modify if needed: `resources/views/marketing/partials/page-styles.blade.php`

**Work:**
- Match floating glass nav, centered max-width, responsive hamburger, active state, dashboard button, join button, language control, light/dark state, and spacing.
- Preserve existing URLs, auth-aware dashboard links, language behavior, and mobile menu behavior.

**Verify:**
- Browser-check desktop, 1180px breakpoint, tablet, and mobile.

#### Task B002: Adopt Homepage Hero

**Reference mockups:**
- `resources/design-system/ui_kits/marketing/Hero.jsx`
- `resources/design-system/ui_kits/marketing/index.html`
- `resources/design-system/assets/screenshots/dashboard-hero.png`

**Production files:**
- Modify: `resources/views/welcome.blade.php`
- Modify: `resources/views/marketing/partials/home-page-styles.blade.php`

**Work:**
- Match eyebrow, display headline scale, lede, dual CTAs, trust/social proof strip, product screenshot/laptop frame, aura, and light variant.
- Preserve current approved business copy unless the mockup needs shorter layout-specific wording.

**Verify:**
- Capture `screenshots/design-parity/marketing-hero-desktop.png`, `marketing-hero-light.png`, `marketing-hero-mobile.png`.

#### Task B003: Adopt Homepage Platform Modules

**Reference mockups:**
- `resources/design-system/ui_kits/marketing/PlatformCards.jsx`
- `resources/design-system/scraps/home-es-fresh.jpg`

**Production files:**
- Modify: `resources/views/welcome.blade.php`
- Modify: `resources/views/marketing/partials/home-page-styles.blade.php`

**Work:**
- Create six production cards: Owner Dashboard, Member CRM & Leads, Kiosk & Access Control, Billing & Direct Debit, Classes & Scheduling, Marketing & Retention.
- Add inner mini-panels, chart lines, list rows, active pills, campaign rows, and metrics matching the mockup.
- Ensure Member CRM labels are New Members, Renewals Due, Enquiries, Total Members.

**Verify:**
- Capture desktop and light-mode screenshots.
- Confirm no generic card remains in this section.

#### Task B004: Adopt Integration Strip

**Reference mockups:**
- `resources/design-system/ui_kits/marketing/IntegrationStrip.jsx`
- `resources/design-system/preview/components-integration-strip.html`

**Production files:**
- Modify: `resources/views/welcome.blade.php`
- Modify if needed: `resources/views/marketing/partials/home-page-styles.blade.php`

**Work:**
- Match glass capsule, partner/platform logo row, icon tile treatment, spacing, and hover states.
- Use production-relevant integrations only.

**Verify:**
- Browser-check desktop and mobile wrapping.

#### Task B005: Adopt Touchpoints Section

**Reference mockups:**
- `resources/design-system/ui_kits/marketing/TouchpointsSection.jsx`
- `resources/design-system/scraps/feat-preview.jpg`
- `resources/design-system/scraps/feat2.jpg`
- `resources/design-system/scraps/01-feat3.jpg`
- `resources/design-system/scraps/02-feat3.jpg`

**Production files:**
- Modify: `resources/views/welcome.blade.php`
- Modify: `resources/views/marketing/partials/home-page-styles.blade.php`

**Work:**
- Match the image card, photo overlay, monthly metric chip, icon feature rows, and headline block from the "Built for how gyms actually operate" mockup.
- Use real approved imagery from `resources/design-system/assets/imagery/` or existing public assets.

**Verify:**
- Capture desktop, tablet, and mobile screenshots.

#### Task B006: Adopt Outcomes Strip

**Reference mockups:**
- `resources/design-system/ui_kits/marketing/OutcomesStrip.jsx`
- `resources/design-system/preview/components-metrics-dark.html`

**Production files:**
- Modify: `resources/views/welcome.blade.php`
- Modify if needed: `resources/views/marketing/partials/home-page-styles.blade.php`

**Work:**
- Match four outcome cells, icon tile treatment, dividers, text hierarchy, and responsive stacking.

**Verify:**
- Confirm all four cells remain equal height.

#### Task B007: Adopt Final CTA And Footer

**Reference mockups:**
- `resources/design-system/ui_kits/marketing/FinalCTA.jsx`
- `resources/design-system/ui_kits/marketing/index.html`

**Production files:**
- Modify: `resources/views/welcome.blade.php`
- Modify if needed: `resources/views/layouts/partials/footer.blade.php`

**Work:**
- Match oversized CTA card, blue glow, one primary CTA, supporting copy, footer sitemap, locale control, and legal text style.

**Verify:**
- Browser-check dark and light modes.

#### Task B008: Adopt Features Page

**Reference mockups:**
- `resources/design-system/ui_kits/marketing/features.html`
- `resources/design-system/scraps/01-feat3.jpg`
- `resources/design-system/scraps/02-feat3.jpg`

**Production files:**
- Modify: `resources/views/marketing/features.blade.php`
- Modify: `resources/views/marketing/partials/page-styles.blade.php`

**Work:**
- Match section header, feature grids, proof cards, screenshot cards, badges, and CTA rhythm.

**Verify:**
- Run `php tools/check_views.php`.
- Capture desktop/tablet/mobile screenshots.

#### Task B009: Adopt Solutions Page

**Reference mockups:**
- `resources/design-system/ui_kits/marketing/solutions.html`
- `resources/design-system/scraps/sol-preview.jpg`
- `resources/design-system/scraps/sol-es.jpg`

**Production files:**
- Modify: `resources/views/marketing/solutions.blade.php`

**Work:**
- Match solution cards, segmented use-case panels, image/screenshot treatment, and CTA blocks.

**Verify:**
- Browser-check desktop/tablet/mobile.

#### Task B010: Adopt Customers Page

**Reference mockups:**
- `resources/design-system/ui_kits/marketing/customers.html`

**Production files:**
- Modify: `resources/views/marketing/customers.blade.php`

**Work:**
- Match customer proof cards, stats, quote cards, logo/proof rows, and case-study tiles.

**Verify:**
- Confirm card grids have height parity.

#### Task B011: Adopt Resources Page

**Reference mockups:**
- `resources/design-system/ui_kits/marketing/resources.html`

**Production files:**
- Modify: `resources/views/marketing/resources.blade.php`

**Work:**
- Match resource card grid, featured resource card, filter/tag controls, and CTA.

**Verify:**
- Confirm resource links and routes remain correct.

#### Task B012: Confirm Pricing Mockup Scope

**Reference mockups:**
- `resources/design-system/ui_kits/marketing/pricing.html`
- `resources/design-system/scraps/pricing-preview.jpg`
- `resources/design-system/scraps/price-top.jpg`
- `resources/design-system/scraps/price2.jpg`
- `resources/design-system/scraps/01-pricing-lang.jpg`
- `resources/design-system/scraps/02-pricing-lang.jpg`
- `resources/design-system/scraps/pricing-lang2.jpg`

**Production files:**
- Inspect: `routes/web.php`
- Inspect: `resources/views/marketing/`
- Modify if route exists: pricing Blade view

**Work:**
- Determine whether production has a public pricing page or if pricing is represented by trial/package pages.
- If a pricing view exists, adopt the pricing cards and language selector mockups.
- If no pricing view exists, mark pricing as `Blocked - route/view required` in the checklist.

**Verify:**
- Checklist has a clear status and no silent omission.

#### Task B013: Adopt Marketing Language Variants

**Reference mockups:**
- `resources/design-system/scraps/lang-de.jpg`
- `resources/design-system/scraps/lang-fr.jpg`
- `resources/design-system/scraps/lang-it.jpg`
- `resources/design-system/ui_kits/marketing/mk-i18n.js`
- `resources/design-system/ui_kits/marketing/mk-i18n-pages.js`

**Production files:**
- Inspect/modify marketing language controls and translation strings.

**Work:**
- Confirm language selector layout matches mockups.
- Confirm translated text does not overflow cards at desktop and mobile widths.

**Verify:**
- Capture language variant screenshots if production supports switching locally.

### Phase C: Dashboard And Owner App Mockups

#### Task C001: Adopt App Shell

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/dashboard.css`
- `resources/design-system/ui_kits/dashboard/Sidebar.jsx`
- `resources/design-system/ui_kits/dashboard/Topbar.jsx`
- `resources/design-system/ui_kits/dashboard/index.html`

**Production files:**
- Modify: `resources/views/layouts/app.blade.php`
- Modify: `resources/views/layouts/partials/sidebar.blade.php`
- Modify: `resources/views/layouts/partials/header.blade.php`
- Modify: `resources/css/app.css`

**Work:**
- Match clean white app surface, fixed sidebar, grouped nav dividers, active nav row, badges, topbar search, locale, notifications, quick add, user menu, and responsive behavior.

**Verify:**
- Browser-check owner and admin roles where possible.

#### Task C002: Adopt Dashboard Home Widgets

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/MetricCards.jsx`
- `resources/design-system/ui_kits/dashboard/RevenueChart.jsx`
- `resources/design-system/ui_kits/dashboard/ActivityFeed.jsx`
- `resources/design-system/ui_kits/dashboard/UpcomingClasses.jsx`
- `resources/design-system/ui_kits/dashboard/RecentPayments.jsx`
- `resources/design-system/ui_kits/dashboard/QuickActions.jsx`
- `resources/design-system/ui_kits/dashboard/ActionList.jsx`
- `resources/design-system/scraps/dash-new.jpg`
- `resources/design-system/assets/screenshots/dashboard-main.png`

**Production files:**
- Modify: `resources/js/dashboard-modern.jsx`
- Modify if needed: `resources/views/dashboard/index.blade.php`

**Work:**
- Match metric strip, quick actions, revenue card, activity feed, class panel, payment panel, busiest times, signal board, loading, empty, and error cards.
- Keep live payload data and route links.

**Verify:**
- Run `npm run build`.
- Capture dashboard desktop/tablet screenshots.

#### Task C003: Adopt Monitoring Station

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/MonitoringStation.jsx`
- `resources/design-system/ui_kits/dashboard/monitoring.html`
- `resources/design-system/scraps/mon-1.jpg`

**Production files:**
- Modify: `resources/js/monitoring-station.jsx`
- Modify if needed: `resources/views/dashboard/monitoring.blade.php`

**Work:**
- Match live banner, in-gym count, kiosk health, integrations, now-playing/session card, check-in stream, alerts, and hourly chart.
- Preserve live events, polling, filters, and resync action.

**Verify:**
- Run `npm run build`.
- Capture monitoring desktop/tablet screenshots.

#### Task C004: Adopt Members Pages

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/members.html`
- `resources/design-system/ui_kits/dashboard/MembersPage.jsx`
- `resources/design-system/ui_kits/dashboard/MemberTable.jsx`

**Production files:**
- Modify: `resources/views/members/index.blade.php`
- Modify: `resources/views/members/show.blade.php`
- Modify: `resources/views/members/create.blade.php`
- Modify: `resources/views/members/edit.blade.php`
- Modify if relevant: `resources/views/members/import.blade.php`

**Work:**
- Match list/table cards, avatar rows, status badges, plan chips, filters, search, action buttons, profile cards, and form input blocks.

**Verify:**
- Run `php tools/check_views.php`.
- Browser-check index/show/create/edit.

#### Task C005: Adopt Classes And Schedule Pages

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/classes.html`
- `resources/design-system/ui_kits/dashboard/ClassesPage.jsx`
- `resources/design-system/ui_kits/dashboard/schedule.html`
- `resources/design-system/ui_kits/dashboard/SchedulePage.jsx`
- `resources/design-system/assets/screenshots/classes-schedule.jpg`
- `resources/design-system/scraps/sched.jpg`

**Production files:**
- Modify: `resources/views/classes/index.blade.php`
- Modify: `resources/views/classes/schedule.blade.php`
- Modify: `resources/views/classes/show.blade.php`
- Modify: `resources/views/classes/create.blade.php`
- Modify: `resources/views/classes/edit.blade.php`
- Modify: `resources/views/classes/create-schedule.blade.php`
- Modify: `resources/views/classes/show-schedule.blade.php`

**Work:**
- Match class cards, timetable rows, capacity pills, booking states, trainer chips, schedule board, and form cards.

**Verify:**
- Browser-check classes list and schedule at desktop/tablet.

#### Task C006: Adopt Trainers And Staff Pages

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/trainers.html`
- `resources/design-system/ui_kits/dashboard/TrainersPage.jsx`
- `resources/design-system/ui_kits/dashboard/staff.html`
- `resources/design-system/ui_kits/dashboard/StaffPage.jsx`
- `resources/design-system/scraps/trainer-render.jpg`

**Production files:**
- Modify: `resources/views/classes/trainers.blade.php`
- Modify: `resources/views/settings/staff.blade.php`

**Work:**
- Match people cards, role badges, availability/status rows, invite panels, and action buttons.

**Verify:**
- Confirm repeated people cards have uniform height and actions.

#### Task C007: Adopt Payments Pages

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/payments.html`
- `resources/design-system/ui_kits/dashboard/PaymentsPage.jsx`
- `resources/design-system/ui_kits/dashboard/RecentPayments.jsx`
- `resources/design-system/assets/screenshots/payments-failed.jpg`

**Production files:**
- Modify: `resources/views/payments/index.blade.php`
- Modify: `resources/views/payments/show.blade.php`
- Modify: `resources/views/gym/payments/gocardless-members/index.blade.php`
- Modify: `resources/views/gym/payments/gocardless-members/show.blade.php`

**Work:**
- Match payment metric cards, failed payment recovery cards, tables, status pills, detail panels, and action rows.
- Preserve Stripe/GoCardless local setup info messages.

**Verify:**
- Browser-check configured and unconfigured local billing states.

#### Task C008: Adopt Plans And Membership Pages

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/plans.html`
- `resources/design-system/ui_kits/dashboard/PlansPage.jsx`
- `resources/design-system/scraps/plans.jpg`

**Production files:**
- Modify: `resources/views/memberships/index.blade.php`
- Modify: `resources/views/memberships/plans.blade.php`
- Modify: `resources/views/memberships/create.blade.php`
- Modify: `resources/views/memberships/show.blade.php`
- Modify if relevant: `resources/views/plans.blade.php`

**Work:**
- Match plan cards, feature lists, price panels, active/current badges, renewal states, and uniform card heights.

**Verify:**
- Confirm plan selection/renewal flows still use correct selected plan data.

#### Task C009: Adopt Orders, Hardware, And POS Admin Pages

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/orders.html`
- `resources/design-system/ui_kits/dashboard/OrdersPage.jsx`
- `resources/design-system/ui_kits/dashboard/hardware.html`
- `resources/design-system/ui_kits/dashboard/HardwarePage.jsx`
- `resources/design-system/assets/screenshots/pos-retail.jpg`

**Production files:**
- Modify: `resources/views/addons/hardware.blade.php`
- Modify: `resources/views/addons/hardware-cart.blade.php`
- Modify: `resources/views/addons/partials/hardware-product-card.blade.php`
- Modify: `resources/views/admin/shop/hardware/index.blade.php`
- Modify: `resources/views/admin/shop/hardware/_product-card.blade.php`
- Modify: `resources/views/admin/shop/orders/index.blade.php`

**Work:**
- Match product cards, order cards, cart panels, price chips, stock states, and hardware shop layout.

**Verify:**
- Browser-check product grid, cart, and admin order table.

#### Task C010: Adopt Campaigns, Conversations, SMS, And Templates

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/campaigns.html`
- `resources/design-system/ui_kits/dashboard/CampaignsPage.jsx`
- `resources/design-system/ui_kits/dashboard/conversations.html`
- `resources/design-system/ui_kits/dashboard/ConversationsPage.jsx`
- `resources/design-system/ui_kits/dashboard/sms.html`
- `resources/design-system/ui_kits/dashboard/SmsPage.jsx`
- `resources/design-system/ui_kits/dashboard/templates.html`
- `resources/design-system/ui_kits/dashboard/TemplatesPage.jsx`
- `resources/design-system/scraps/conv.jpg`

**Production files:**
- Modify: `resources/views/reach/campaigns/index.blade.php`
- Modify: `resources/views/reach/campaigns/create.blade.php`
- Modify: `resources/views/reach/campaigns/edit.blade.php`
- Modify: `resources/views/reach/conversations/index.blade.php`
- Modify: `resources/views/reach/conversations/_workspace.blade.php`
- Modify: `resources/views/reach/sms/index.blade.php`
- Modify: `resources/views/reach/templates/index.blade.php`
- Modify: `resources/views/reach/templates/create.blade.php`
- Modify: `resources/views/reach/templates/edit.blade.php`

**Work:**
- Match inbox/conversation layout, campaign cards, SMS composer cards, template cards, status badges, thread rows, and empty states.

**Verify:**
- Browser-check list, editor, and conversation workspace.

#### Task C011: Adopt Reports Pages

**Reference mockups:**
- `resources/design-system/assets/screenshots/reports-attendance.jpg`
- `resources/design-system/preview/components-metrics-dark.html`
- `resources/design-system/preview/components-table-row.html`

**Production files:**
- Modify: `resources/views/reports/index.blade.php`
- Modify: `resources/views/reports/attendance.blade.php`
- Modify: `resources/views/reports/revenue.blade.php`
- Modify: `resources/views/reports/classes.blade.php`
- Modify: `resources/views/reports/memberships.blade.php`

**Work:**
- Match report metric cards, chart panels, filter controls, table rows, and export/action buttons using the app card family.

**Verify:**
- Browser-check report pages at desktop/tablet.

### Phase D: Kiosk Mockups

#### Task D001: Adopt Kiosk Header And Shell

**Reference mockups:**
- `resources/design-system/ui_kits/kiosk/KioskHeader.jsx`
- `resources/design-system/ui_kits/kiosk/kiosk.css`
- `resources/design-system/assets/screenshots/kiosk-signin.jpg`

**Production files:**
- Modify: `resources/views/layouts/kiosk.blade.php`
- Modify: `resources/views/kiosk/partials/react-shell.blade.php`
- Modify: `resources/js/kiosk/index.tsx`

**Work:**
- Match tablet shell, logo/gym header, time/language pill, home/back controls, dark premium background, and usable width.

**Verify:**
- Capture Android or tablet screenshot.

#### Task D002: Adopt Sign-In Grid

**Reference mockups:**
- `resources/design-system/ui_kits/kiosk/SignInGrid.jsx`
- `resources/design-system/assets/screenshots/kiosk-signin.jpg`

**Production files:**
- Modify: `resources/js/kiosk/index.tsx`

**Work:**
- Match Fingerprint, QR, PIN, Guest/registration tiles, icons, spacing, active states, and 72px+ touch targets.

**Verify:**
- Tap every tile on tablet/mobile viewport.

#### Task D003: Adopt Fingerprint Flow

**Reference mockups:**
- `resources/design-system/ui_kits/kiosk/FingerprintPrompt.jsx`
- `resources/design-system/assets/screenshots/kiosk-fingerprint.jpg`

**Production files:**
- Modify: `resources/js/kiosk/index.tsx`

**Work:**
- Match scanner prompt, ready state, scanning state, raise-finger state, fail state, and success path.
- Preserve 1.2s initialization behavior and real scanner readiness checks where available.

**Verify:**
- Simulate success/failure and check no unexpected beep on no-image failure.

#### Task D004: Adopt PIN Flow

**Reference mockups:**
- `resources/design-system/ui_kits/kiosk/PinPad.jsx`
- `resources/design-system/assets/screenshots/kiosk-checkin.png`

**Production files:**
- Modify: `resources/js/kiosk/index.tsx`

**Work:**
- Match PIN card, dots, keypad, delete, clear, submit, touch feedback, z-index, and timeout messaging.
- Preserve pointer handlers, keyboard support, and 10-second idle redirect behavior.

**Verify:**
- Tap digits quickly, clear, delete, submit, repeat on tablet viewport.

#### Task D005: Adopt Registration Flow

**Reference mockups:**
- `resources/design-system/ui_kits/kiosk/Registration.jsx`
- `resources/design-system/scraps/kiosk-reg.jpg`
- `resources/design-system/scraps/01-kiosk-reg2.jpg`
- `resources/design-system/scraps/02-kiosk-reg2.jpg`

**Production files:**
- Modify: `resources/js/kiosk/index.tsx`
- Modify if needed: `resources/views/kiosk/member-register.blade.php`
- Modify if needed: `resources/views/kiosk/registration.blade.php`

**Work:**
- Match Step 1 photo/fingerprint form, Step 2 Address without photo/fingerprint, Step 3 Emergency, Step 4 Confirm, email-confirmation success state, privacy messaging, and staff assistance.
- Preserve 13-second inactivity reset and pin/QR email behavior.

**Verify:**
- Run `vendor\bin\phpunit --configuration phpunit.xml tests\Feature\KioskReactMemberRegistrationMockupTest.php --do-not-fail-on-warning --do-not-fail-on-phpunit-warning --do-not-fail-on-deprecation --do-not-fail-on-phpunit-deprecation --no-coverage`.

#### Task D006: Adopt Renewal And Plans Flow

**Reference mockups:**
- `resources/design-system/ui_kits/kiosk/*.jsx`
- User renewal/plans mockups already captured in project screenshots

**Production files:**
- Modify: `resources/js/kiosk/index.tsx`

**Work:**
- Match renewal required card, show/hide plans, selected plan chip, cash-only blue pay-at-reception state, and selected plan persistence.
- Preserve POS payment activation by paid amount, not stale kiosk-selected plan.

**Verify:**
- Test weekly to yearly reselection and POS activation receipt path.

#### Task D007: Adopt Welcome Back And Feedback

**Reference mockups:**
- `resources/design-system/ui_kits/kiosk/WelcomeBack.jsx`
- `resources/design-system/ui_kits/kiosk/index.html`

**Production files:**
- Modify: `resources/js/kiosk/index.tsx`
- Modify if needed: `resources/views/kiosk/feedback.blade.php`

**Work:**
- Match sign-in success card, member details, check-in time, access status, membership plan, feedback prompt, and return-to-home timing.

**Verify:**
- Complete sign-in path and confirm home reset.

#### Task D008: Adopt Kiosk POS And Receipts

**Reference mockups:**
- `resources/design-system/assets/screenshots/kiosk-pos.png`
- `resources/design-system/assets/screenshots/pos-retail.jpg`

**Production files:**
- Modify: `resources/views/kiosk/pos-terminal.blade.php`
- Modify: `resources/views/pos/receipt.blade.php`

**Work:**
- Match POS product grid, cart, payment modal, success modal, and receipt presentation where practical.
- Preserve hardware/payment integration behavior.

**Verify:**
- Run POS sale flow in local test mode where available.

### Phase E: Auth Mockups

#### Task E001: Adopt Admin Login

**Reference mockups:**
- `resources/design-system/ui_kits/auth/admin-login.html`
- `resources/design-system/scraps/admin-login.jpg`

**Production files:**
- Modify: `resources/views/auth/login.blade.php`
- Modify: `resources/views/layouts/public.blade.php`

**Work:**
- Match auth background, brand panel, card, fields, buttons, helper links, validation, and responsive layout.

**Verify:**
- Submit invalid login and confirm error styling.

#### Task E002: Adopt Gym/Tenant Login

**Reference mockups:**
- `resources/design-system/ui_kits/auth/gym-login.html`
- `resources/design-system/scraps/gym-login.jpg`

**Production files:**
- Modify: `resources/views/auth/tenant-login.blade.php`
- Modify if relevant: `resources/views/auth/gym-owner-handoff.blade.php`

**Work:**
- Match gym-branded login card, tenant context, form controls, helper links, and mobile layout.

**Verify:**
- Check tenant host login and localhost login.

#### Task E003: Adopt Supporting Auth Screens

**Reference mockups:**
- `resources/design-system/ui_kits/auth/auth.css`
- `resources/design-system/preview/components-inputs.html`
- `resources/design-system/preview/components-buttons.html`

**Production files:**
- Modify: `resources/views/auth/forgot-password.blade.php`
- Modify: `resources/views/auth/reset-password.blade.php`
- Modify: `resources/views/auth/reset-password-expired.blade.php`
- Modify: `resources/views/auth/verify-email.blade.php`
- Modify: `resources/views/auth/register-awaiting-approval.blade.php`
- Modify: `resources/views/auth/staff-invitation-accept.blade.php`
- Modify: `resources/views/auth/staff-invitation-expired.blade.php`
- Modify: `resources/views/auth/two-factor-challenge.blade.php`
- Modify: `resources/views/auth/two-factor/show.blade.php`
- Modify: `resources/views/auth/two-factor/recovery-codes.blade.php`

**Work:**
- Apply auth card, form, validation, help text, QR/2FA, and action button styling consistently.

**Verify:**
- Run `php tools/check_views.php`.

### Phase F: Component Preview Parity

#### Task F001: Adopt Button, Badge, Input, And Nav Primitives

**Reference mockups:**
- `resources/design-system/preview/components-buttons.html`
- `resources/design-system/preview/components-buttons-app.html`
- `resources/design-system/preview/components-badges.html`
- `resources/design-system/preview/components-inputs.html`
- `resources/design-system/preview/components-nav-link.html`

**Production files:**
- Modify: `resources/css/app.css`
- Modify production Blade/React call sites touched by other phases.

**Work:**
- Replace mismatched button, badge, input, and nav styles with tokenized production classes.

**Verify:**
- Browser-check focus, hover, disabled, loading, and active states.

#### Task F002: Adopt Card, Metric, Table Row, And Kiosk Tile Primitives

**Reference mockups:**
- `resources/design-system/preview/components-card-glass.html`
- `resources/design-system/preview/components-metrics-dark.html`
- `resources/design-system/preview/components-table-row.html`
- `resources/design-system/preview/components-kiosk-tiles.html`

**Production files:**
- Modify: `resources/css/app.css`
- Modify production Blade/React call sites touched by other phases.

**Work:**
- Ensure each production repeating group uses the right card family and uniformity rules.

**Verify:**
- Confirm no mixed card species in the same repeating group.

#### Task F003: Adopt Brand, Type, Spacing, And Imagery Rules

**Reference mockups:**
- `resources/design-system/preview/brand-logo.html`
- `resources/design-system/preview/brand-imagery.html`
- `resources/design-system/preview/brand-aura.html`
- `resources/design-system/preview/type-display.html`
- `resources/design-system/preview/type-body.html`
- `resources/design-system/preview/type-eyebrow-gradient.html`
- `resources/design-system/preview/type-labels-numbers.html`
- `resources/design-system/preview/spacing-scale.html`
- `resources/design-system/preview/spacing-radii.html`
- `resources/design-system/preview/spacing-elevation.html`

**Production files:**
- Modify: `resources/css/app.css`
- Modify relevant Blade/React surfaces touched by other phases.

**Work:**
- Normalize logo usage, auras, typography, spacing, radii, elevation, and image treatment.

**Verify:**
- Compare screenshots for inconsistent spacing, oversized text, wrong radius, or non-approved imagery.

### Phase G: Verification And Commit Gates

#### Task G001: Full Static And Build Verification

**Files:**
- Read all changed files.

**Work:**
- Run all build/view checks.

**Verify:**
```powershell
php tools\check_views.php
php artisan view:clear
npm run build
git diff --check
```

Expected: all exit 0.

#### Task G002: Route And Privacy Verification

**Files:**
- Inspect: `routes/web.php`
- Inspect: `public/`
- Inspect: `resources/design-system/`

**Work:**
- Confirm `resources/design-system/` remains private.
- Confirm production pages render through normal Laravel routes.

**Verify:**
- `/design-system/` is not publicly available.

#### Task G003: Visual Screenshot Matrix

**Files:**
- Modify: `specs/001-design-system-adoption/card-parity-checklist.md`
- Create/update: `screenshots/design-parity/*`

**Work:**
- Capture screenshots for every changed production surface.
- Record reference path, production screenshot path, viewport, status, and notes.

**Required screenshots:**
- Marketing: home dark, home light, features, solutions, customers, resources, pricing if available.
- Dashboard: shell, dashboard, monitoring, members, classes, schedule, payments, plans, hardware/orders, campaigns, conversations, SMS/templates, staff/trainers, reports.
- Kiosk: home, PIN, fingerprint, registration Step 1, registration Step 2 Address, renewal/plans, success, feedback, POS.
- Auth: admin login, gym login, forgot/reset, verify, invitation, two-factor.

#### Task G004: Final Scope Review

**Files:**
- Inspect git diff.

**Work:**
- Ensure no unrelated work is included.
- Ensure kiosk behavior changes, if any, are deliberate and tested.
- Ensure no static demo code is imported directly.

**Verify:**
```powershell
git status --short
git diff --stat
```

Expected: only approved design-system adoption files and screenshot evidence are changed.

### Phase H: All Production Page Coverage

This phase exists to make sure every production UI page is planned, even when the private design-system mockups provide only a family pattern rather than a one-to-one screen.

#### Task H001: Cover Root, Public Utility, Legal, And Sitemap Pages

**Reference mockups:**
- `resources/design-system/ui_kits/marketing/index.html`
- `resources/design-system/ui_kits/marketing/TopNav.jsx`
- `resources/design-system/ui_kits/marketing/FinalCTA.jsx`
- `resources/design-system/preview/components-card-glass.html`

**Production files:**
- Modify if needed: `resources/views/welcome.blade.php`
- Modify: `resources/views/plans.blade.php`
- Modify: `resources/views/maintenance.blade.php`
- Modify: `resources/views/legal/acceptable-use.blade.php`
- Modify: `resources/views/legal/contact.blade.php`
- Modify: `resources/views/legal/privacy.blade.php`
- Modify: `resources/views/legal/terms.blade.php`
- Modify: `resources/views/sitemap/index.blade.php`

**Work:**
- Apply marketing public-page chrome, section headers, glass content cards, legal prose cards, CTA/footer treatment, and mobile-safe spacing.
- Preserve legal copy, sitemap links, maintenance messaging, and current routes.

**Verify:**
- Browser-check each public page at desktop and mobile widths.

#### Task H002: Cover Tenant Website Templates

**Reference mockups:**
- `resources/design-system/ui_kits/marketing/Hero.jsx`
- `resources/design-system/ui_kits/marketing/TouchpointsSection.jsx`
- `resources/design-system/ui_kits/marketing/PlatformCards.jsx`
- `resources/design-system/preview/brand-imagery.html`
- `resources/design-system/preview/components-card-glass.html`

**Production files:**
- Modify: `resources/views/tenant/holding.blade.php`
- Modify: `resources/views/tenant/templates/layout.blade.php`
- Modify: `resources/views/tenant/templates/home.blade.php`
- Modify: `resources/views/tenant/templates/classes.blade.php`
- Modify: `resources/views/tenant/templates/contact.blade.php`
- Modify: `resources/views/tenant/templates/memberships.blade.php`
- Modify: `resources/views/tenant/templates/membership-checkout.blade.php`
- Modify: `resources/views/tenant/templates/membership-checkout-return.blade.php`
- Modify: `resources/views/tenant/templates/partials/contact-enquiry-form.blade.php`
- Modify: `resources/views/tenant/templates/boutique/*.blade.php`
- Modify: `resources/views/tenant/templates/combat/*.blade.php`
- Modify: `resources/views/tenant/templates/functional/*.blade.php`
- Modify: `resources/views/tenant/templates/strength/*.blade.php`
- Modify: `resources/views/tenant/templates/wellness/*.blade.php`
- Modify: `resources/views/tenant/templates/yoga/*.blade.php`
- Modify: `resources/views/components/tenant/website/*.blade.php`

**Work:**
- Apply the marketing card family to tenant website hero, nav, footer, media cards, membership cards, schedule boards, custom sections, contact forms, and checkout panels.
- Preserve per-template brand differences while keeping the same typography, radius, spacing, card uniformity, and mobile rhythm.
- Keep strength and conditioning premium uplift intact.

**Verify:**
- Browser-check default, strength, boutique, combat, functional, wellness, and yoga templates.
- Confirm memberships and checkout still post to existing routes.

#### Task H003: Cover Admin Console Core Pages

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/dashboard.css`
- `resources/design-system/ui_kits/dashboard/Sidebar.jsx`
- `resources/design-system/ui_kits/dashboard/Topbar.jsx`
- `resources/design-system/ui_kits/dashboard/MemberTable.jsx`
- `resources/design-system/preview/components-table-row.html`

**Production files:**
- Modify: `resources/views/admin/gyms/*.blade.php`
- Modify: `resources/views/admin/users/*.blade.php`
- Modify: `resources/views/admin/packages/*.blade.php`
- Modify: `resources/views/admin/packages/partials/form.blade.php`
- Modify: `resources/views/admin/settings/*.blade.php`
- Modify: `resources/views/admin/addons/index.blade.php`
- Modify: `resources/views/admin/email-packages/index.blade.php`
- Modify: `resources/views/admin/cluster-sync-jobs/index.blade.php`
- Modify: `resources/views/admin/login-attempts/*.blade.php`
- Modify: `resources/views/admin/mail-history/*.blade.php`
- Modify: `resources/views/admin/mail-queue/index.blade.php`
- Modify: `resources/views/admin/servers/*.blade.php`
- Modify: `resources/views/admin/support-tickets/*.blade.php`

**Work:**
- Apply app shell cards, table rows, filters, detail panels, forms, empty states, status pills, provisioning panels, and action buttons.
- Preserve admin permissions, destructive actions, imports, onboarding states, server launch flows, mail history, and support workflows.

**Verify:**
- Browser-check index/create/edit/show pages for each admin group where routes are available.

#### Task H004: Cover Admin Billing, Reports, Reach, And SMS Package Pages

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/payments.html`
- `resources/design-system/ui_kits/dashboard/campaigns.html`
- `resources/design-system/ui_kits/dashboard/sms.html`
- `resources/design-system/assets/screenshots/reports-attendance.jpg`
- `resources/design-system/preview/components-metrics-dark.html`

**Production files:**
- Modify: `resources/views/admin/billing/*.blade.php`
- Modify: `resources/views/admin/reports/*.blade.php`
- Modify: `resources/views/admin/reach/automations/index.blade.php`
- Modify: `resources/views/admin/reach/campaigns/*.blade.php`
- Modify: `resources/views/admin/reach/conversations/index.blade.php`
- Modify: `resources/views/admin/reach/push/index.blade.php`
- Modify: `resources/views/admin/reach/send-email/index.blade.php`
- Modify: `resources/views/admin/reach/sms/index.blade.php`
- Modify: `resources/views/admin/reach/templates/*.blade.php`
- Modify: `resources/views/admin/sms-packages/*.blade.php`

**Work:**
- Apply app card, campaign, SMS, report, payment, table, and status patterns.
- Preserve billing/provider setup states, webhook configuration, alpha sender flows, top-up pricing, package management, and admin reach workflows.

**Verify:**
- Browser-check billing/reports/reach/SMS admin pages and configured/unconfigured states.

#### Task H005: Cover Owner Settings And Integrations Pages

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/dashboard.css`
- `resources/design-system/ui_kits/dashboard/hardware.html`
- `resources/design-system/ui_kits/dashboard/payments.html`
- `resources/design-system/preview/components-inputs.html`
- `resources/design-system/preview/components-badges.html`

**Production files:**
- Modify: `resources/views/settings/index.blade.php`
- Modify: `resources/views/settings/gym.blade.php`
- Modify: `resources/views/settings/billing.blade.php`
- Modify: `resources/views/settings/database-cleanup.blade.php`
- Modify: `resources/views/settings/integrations.blade.php`
- Modify: `resources/views/settings/kiosk.blade.php`
- Modify: `resources/views/settings/kiosk-links.blade.php`
- Modify: `resources/views/settings/notifications.blade.php`
- Modify: `resources/views/settings/staff.blade.php`
- Modify: `resources/views/settings/website.blade.php`
- Modify: `resources/views/settings/integrations/*.blade.php`
- Modify: `resources/views/settings/partials/*.blade.php`

**Work:**
- Apply app card shells, setup panels, integration health cards, DNS tables, form controls, website workspace tabs, media studio, template switch modal, terminal licensing panel, and Mailcow inbox/outbox settings.
- Preserve local setup info messages, payment integration behavior, Mailcow provisioning, and website editor workflows.

**Verify:**
- Browser-check settings sections and integration configured/unconfigured states.

#### Task H006: Cover Member Portal Pages

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/dashboard.css`
- `resources/design-system/preview/components-card-glass.html`
- `resources/design-system/preview/components-table-row.html`
- `resources/design-system/preview/components-buttons-app.html`

**Production files:**
- Modify: `resources/views/member-portal/layout.blade.php`
- Modify: `resources/views/member-portal/partials/nav.blade.php`
- Modify: `resources/views/member-portal/dashboard.blade.php`
- Modify: `resources/views/member-portal/profile.blade.php`
- Modify: `resources/views/member-portal/change-password.blade.php`
- Modify: `resources/views/member-portal/bookings.blade.php`
- Modify: `resources/views/member-portal/visits.blade.php`
- Modify: `resources/views/member-portal/billing.blade.php`
- Modify: `resources/views/member-portal/billing-setup.blade.php`
- Modify: `resources/views/member-portal/support/*.blade.php`

**Work:**
- Apply member-safe app cards, nav, profile panels, bookings tables, visit rows, billing setup cards, support case cards, form controls, and empty states.
- Keep member privacy and billing setup flows intact.

**Verify:**
- Browser-check member portal pages in desktop and mobile widths.

#### Task H007: Cover Support, Feedback, Profile, And Onboarding Pages

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/ActionList.jsx`
- `resources/design-system/ui_kits/dashboard/conversations.html`
- `resources/design-system/preview/components-card-glass.html`
- `resources/design-system/preview/components-nav-link.html`

**Production files:**
- Modify: `resources/views/support-tickets/*.blade.php`
- Modify: `resources/views/gym/support/member-cases/*.blade.php`
- Modify: `resources/views/feedback/*.blade.php`
- Modify: `resources/views/profile/index.blade.php`
- Modify: `resources/views/onboarding/wizard.blade.php`

**Work:**
- Apply app cards, support thread rows, feedback detail cards, onboarding step cards, and profile form controls.
- Preserve ticket replies, feedback moderation, and onboarding state.

**Verify:**
- Browser-check support, feedback, profile, and onboarding routes.

#### Task H008: Cover Reach Conversation React Workspace

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/conversations.html`
- `resources/design-system/ui_kits/dashboard/ConversationsPage.jsx`
- `resources/design-system/scraps/conv.jpg`

**Production files:**
- Modify: `resources/js/reach-conversations/index.tsx`
- Modify: `resources/js/reach-conversations/workspace.tsx`
- Modify: `resources/js/reach-conversations/components/*.tsx`
- Modify if needed: `resources/js/reach-conversations/hooks/*.ts`
- Modify if needed: `resources/views/reach/conversations/_workspace.blade.php`

**Work:**
- Apply conversation list, thread pane, toolbar, message card, empty state, skeleton, and reply composer mockup patterns.
- Preserve live conversation data, reply sending, auto-resize, filters, and windowing behavior.

**Verify:**
- Run `npm run build`.
- Browser-check the conversations workspace and empty/loading states.

#### Task H009: Cover Add-Ons And Hardware Pages

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/hardware.html`
- `resources/design-system/ui_kits/dashboard/HardwarePage.jsx`
- `resources/design-system/ui_kits/dashboard/orders.html`
- `resources/design-system/assets/screenshots/pos-retail.jpg`

**Production files:**
- Modify: `resources/views/addons/email.blade.php`
- Modify: `resources/views/addons/hardware.blade.php`
- Modify: `resources/views/addons/hardware-cart.blade.php`
- Modify: `resources/views/addons/partials/*.blade.php`
- Modify: `resources/views/addons/sms/*.blade.php`
- Modify: `resources/views/addons/sms/partials/*.blade.php`

**Work:**
- Apply hardware product cards, cart panels, SMS package cards, onboarding panels, number search cards, alpha sender panels, and status states.
- Preserve ordering, cart, SMS top-up, number search, and alpha sender behavior.

**Verify:**
- Browser-check hardware, cart, email, SMS index/pricing/top-up/thread, and partial states.

#### Task H010: Cover Payments, Billing PDF, POS Receipt, And Email Templates

**Reference mockups:**
- `resources/design-system/ui_kits/dashboard/payments.html`
- `resources/design-system/assets/screenshots/payments-failed.jpg`
- `resources/design-system/assets/screenshots/pos-retail.jpg`
- `resources/design-system/assets/screenshots/kiosk-pos.png`
- `resources/design-system/preview/type-body.html`

**Production files:**
- Modify: `resources/views/payments/*.blade.php`
- Modify: `resources/views/billing/invoice-pdf.blade.php`
- Modify: `resources/views/pos/receipt.blade.php`
- Modify: `resources/views/emails/**/*.blade.php`

**Work:**
- Apply payment and receipt visual hierarchy where browser/PDF-safe.
- Keep email templates email-client safe: use typography, spacing, and hierarchy from the design system without relying on unsupported glass/blur CSS.
- Preserve QR/PIN email privacy behavior, receipts, invoices, reset links, OTPs, support replies, Mailcow-related emails, and cluster alerts.

**Verify:**
- Render representative emails/PDF/receipt if existing preview tools are available.

#### Task H011: Cover Layouts, Components, Icons, And Partials

**Reference mockups:**
- `resources/design-system/preview/components-buttons.html`
- `resources/design-system/preview/components-buttons-app.html`
- `resources/design-system/preview/components-inputs.html`
- `resources/design-system/preview/components-nav-link.html`
- `resources/design-system/preview/components-table-row.html`

**Production files:**
- Modify: `resources/views/layouts/*.blade.php`
- Modify: `resources/views/layouts/partials/*.blade.php`
- Modify: `resources/views/components/*.blade.php`
- Modify: `resources/views/components/dashboard/*.blade.php`
- Modify: `resources/views/partials/**/*.blade.php`

**Work:**
- Align shared layouts, buttons, inputs, language switcher, SEO/meta wrappers, dashboard stat/chart/live-feed/alerts cards, DNS table partial, flash messages, footer, and icon partials.
- Preserve component APIs and slots.

**Verify:**
- Run `php tools\check_views.php`.

#### Task H012: Mark Non-Page Reference And Support Files

**Reference mockups:**
- All `resources/design-system/**`

**Production files:**
- Modify: `specs/001-design-system-adoption/card-parity-checklist.md`

**Work:**
- Mark design-system source files, scripts, CSS-only references, icon helpers, email raw text templates, and JS utility files as `Reference only` or `Support file covered by parent task`.
- This prevents false gaps while keeping the comparison honest.

**Verify:**
- Checklist has no unclassified reference path and no unplanned production UI directory.

#### Task H013: Cover Production JavaScript Support Scripts

**Reference mockups:**
- `resources/design-system/preview/components-buttons.html`
- `resources/design-system/preview/components-nav-link.html`
- `resources/design-system/ui_kits/kiosk/kiosk.css`
- `resources/design-system/ui_kits/dashboard/Topbar.jsx`

**Production files:**
- Modify if needed: `resources/js/app.js`
- Modify if needed: `resources/js/bootstrap.js`
- Modify if needed: `resources/js/theme.js`
- Modify if needed: `resources/js/sidebar-shell.js`
- Modify if needed: `resources/js/webauthn-helper.js`
- Modify if needed: `resources/js/kiosk-qr.js`
- Modify if needed: `resources/js/kiosk-sounds.js`
- Modify if needed: `resources/js/kiosk/accessMethodDefaults.js`
- Modify if needed: `resources/js/settings/website-media-studio.js`
- Covered by H008: `resources/js/reach-conversations/**/*.ts*`

**Work:**
- Confirm support scripts do not inject UI that conflicts with the adopted mockup card, nav, theme, sidebar, kiosk, QR, sound, WebAuthn, media-studio, or conversations patterns.
- Update script-controlled class names only where needed to target the new production card and state classes.
- Preserve existing behavior, event binding, accessibility, keyboard support, kiosk hardware hooks, WebAuthn helpers, QR scanning, sounds, sidebar toggles, theme switching, and website media-studio interactions.

**Verify:**
- Run `npm run build`.
- Browser-check the affected UI: theme toggle, sidebar, WebAuthn paths where available, kiosk QR/PIN/fingerprint flows, website media studio, and conversations workspace.

## Complete Production Page Coverage Matrix

| Production area | Files covered | Assigned tasks | Reference family |
|-----------------|---------------|----------------|------------------|
| Root public pages | `resources/views/welcome.blade.php`, `resources/views/plans.blade.php`, `resources/views/maintenance.blade.php` | B002-B007, H001 | Marketing |
| Marketing pages | `resources/views/marketing/**/*.blade.php` | B001-B013 | Marketing |
| Legal and sitemap pages | `resources/views/legal/*.blade.php`, `resources/views/sitemap/index.blade.php` | H001 | Marketing content cards |
| Tenant websites | `resources/views/tenant/**/*.blade.php`, `resources/views/components/tenant/website/*.blade.php` | H002 | Marketing and tenant website cards |
| App shell and shared layouts | `resources/views/layouts/**/*.blade.php`, `resources/views/components/**/*.blade.php`, `resources/views/partials/**/*.blade.php` | C001, H011 | App shell and primitives |
| Dashboard pages | `resources/views/dashboard/*.blade.php`, `resources/js/dashboard-modern.jsx`, `resources/js/monitoring-station.jsx` | C001-C003 | Dashboard |
| Members and memberships | `resources/views/members/**/*.blade.php`, `resources/views/memberships/**/*.blade.php` | C004, C008 | Dashboard members/plans |
| Classes, schedule, trainers | `resources/views/classes/**/*.blade.php` | C005-C006 | Dashboard classes/schedule/trainers |
| Payments and billing | `resources/views/payments/**/*.blade.php`, `resources/views/gym/payments/**/*.blade.php`, `resources/views/billing/invoice-pdf.blade.php` | C007, H010 | Dashboard payments |
| Reports | `resources/views/reports/**/*.blade.php`, `resources/views/admin/reports/**/*.blade.php` | C011, H004 | Reports/app cards |
| Reach owner pages | `resources/views/reach/**/*.blade.php`, `resources/js/reach-conversations/**/*.ts*` | C010, H008 | Conversations/campaigns/SMS |
| Reach admin pages | `resources/views/admin/reach/**/*.blade.php` | H004 | Admin reach |
| Settings and integrations | `resources/views/settings/**/*.blade.php` | H005 | App settings/integrations |
| Admin console | `resources/views/admin/**/*.blade.php` | H003-H004, C009 | Dashboard/admin app |
| Add-ons and hardware | `resources/views/addons/**/*.blade.php`, `resources/views/admin/shop/**/*.blade.php` | C009, H009 | Hardware/orders |
| Kiosk and POS | `resources/views/kiosk/**/*.blade.php`, `resources/views/layouts/kiosk.blade.php`, `resources/js/kiosk/index.tsx`, `resources/views/pos/receipt.blade.php` | D001-D008, H010 | Kiosk/POS |
| Auth and 2FA | `resources/views/auth/**/*.blade.php`, `resources/views/layouts/public.blade.php` | E001-E003 | Auth |
| Member portal | `resources/views/member-portal/**/*.blade.php` | H006 | Member-safe app cards |
| Support and feedback | `resources/views/support-tickets/**/*.blade.php`, `resources/views/gym/support/**/*.blade.php`, `resources/views/feedback/**/*.blade.php` | H007 | App support/conversations |
| Profile and onboarding | `resources/views/profile/**/*.blade.php`, `resources/views/onboarding/**/*.blade.php` | H007 | App forms/cards |
| Emails and notifications | `resources/views/emails/**/*.blade.php` | H010 | Email-safe type and spacing |
| Production JS support scripts | `resources/js/app.js`, `resources/js/bootstrap.js`, `resources/js/theme.js`, `resources/js/sidebar-shell.js`, `resources/js/webauthn-helper.js`, `resources/js/kiosk-qr.js`, `resources/js/kiosk-sounds.js`, `resources/js/kiosk/accessMethodDefaults.js`, `resources/js/settings/website-media-studio.js` | H013 | Behavior-safe state classes |
