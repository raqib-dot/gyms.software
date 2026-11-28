# Implementation Plan: UI Kit Marketing Pages Big Bang

**Branch**: `002-ui-kit-marketing-big-bang` | **Date**: 2026-05-21 | **Spec**: `specs/002-ui-kit-marketing-big-bang/spec.md`
**Input**: Feature specification from `specs/002-ui-kit-marketing-big-bang/spec.md`

## Summary

Implement the private marketing UI kit across all public marketing pages in one focused session. Recreate the UI kit patterns in production Blade and CSS while preserving Laravel routing, localization, SEO metadata, auth-aware navigation, backend pricing data, and existing marketing tests.

## Technical Context

**Language/Version**: PHP 8.2, Laravel 12, Blade, JavaScript, CSS, Vite
**Primary Dependencies**: Laravel views, localized routes, existing marketing partials, Vite build, PHPUnit
**Storage**: Existing database and settings only; no schema changes
**Testing**: PHPUnit feature/unit tests, `tools/check_views.php`, `php artisan view:clear`, `npm run build`, browser visual smoke checks
**Target Platform**: Public marketing web pages on the master/admin surface
**Project Type**: Laravel web app with Blade-rendered public pages
**Performance Goals**: Keep pages static/Blade-first, no new heavy runtime dependency, no production import from UI kit demo React
**Constraints**: One implementation session, private UI kit remains private, dirty worktree must be preserved, pricing stays backend-driven, localized routes stay intact
**Scale/Scope**: Homepage, features, solutions, customers, resources, pricing, shared marketing navigation, shared marketing style partials, footer treatment, screenshot evidence

## Constitution Check

*GATE: Must pass before production edits.*

- **Clean Code Discipline**: PASS. Use existing Blade partials and CSS locations; do not create a broad component framework for one marketing pass.
- **Delightful User Experience**: PASS. Visual parity must improve clarity, hierarchy, mobile scanning, and CTA discoverability.
- **Modern, Sleek Design**: PASS. The private UI kit is the source of truth for marketing surfaces.
- **Testing & Reliability**: PASS. Existing marketing, pricing, locale, and CSS tests must continue passing, with browser evidence added.
- **Performance & Smoothness**: PASS. Keep animations CSS-only and avoid importing standalone React demo code.

## Project Structure

### Documentation

```text
specs/002-ui-kit-marketing-big-bang/
|-- spec.md
|-- plan.md
|-- research.md
|-- quickstart.md
|-- contracts/
|   `-- marketing-routes.md
|-- checklists/
|   `-- marketing-parity.md
`-- tasks.md

docs/plans/
|-- 2026-05-21-ui-kit-marketing-pages-big-bang-design.md
`-- 2026-05-21-ui-kit-marketing-pages-big-bang.md
```

### Private Reference Source

```text
resources/design-system/ui_kits/marketing/
|-- index.html
|-- TopNav.jsx
|-- Hero.jsx
|-- OutcomesStrip.jsx
|-- PlatformCards.jsx
|-- IntegrationStrip.jsx
|-- TouchpointsSection.jsx
|-- FinalCTA.jsx
|-- features.html
|-- solutions.html
|-- customers.html
|-- resources.html
|-- pricing.html
|-- marketing.css
|-- pages.css
|-- mk-chrome.js
|-- mk-i18n.js
`-- mk-i18n-pages.js
```

### Production Source Targets

```text
resources/views/
|-- welcome.blade.php
|-- plans.blade.php
|-- marketing/
|   |-- features.blade.php
|   |-- solutions.blade.php
|   |-- customers.blade.php
|   |-- resources.blade.php
|   |-- infrastructure-page.blade.php
|   `-- partials/
|       |-- navigation.blade.php
|       |-- page-styles.blade.php
|       `-- home-page-styles.blade.php
`-- layouts/partials/footer.blade.php

resources/css/
`-- app.css

tests/
|-- Feature/
|   |-- MarketingNavigationPagesTest.php
|   |-- PlansPagePresentationTest.php
|   |-- WelcomePricingPackagesSyncTest.php
|   `-- MarketingUiKitBigBangTest.php
`-- Unit/
    |-- MarketingThemeToggleCssTest.php
    |-- MarketingLightModeBackgroundCssTest.php
    `-- PublicMobileLayoutCssTest.php
```

**Structure Decision**: Keep the existing Blade-first production structure. Add a focused guardrail test if needed, update existing marketing partials, and record evidence in the Spec Kit checklist.

## Big Bang Execution Strategy

This is one implementation session, not one blind edit. The session should move through five checkpoints:

1. Foundation and guardrails.
2. Homepage UI kit parity.
3. Subpage UI kit parity.
4. Pricing UI kit parity.
5. Evidence, verification, and cleanup.

Do not commit or hand off halfway unless the user interrupts the session. If safety commits are desired, make WIP commits that can be squashed after final verification.

## Phase 0: Foundation And Guardrails

- Read all marketing UI kit references and current production marketing files.
- Create or update `tests/Feature/MarketingUiKitBigBangTest.php` with assertions for required production markers.
- Run the focused test and confirm it fails for any missing markers in a clean implementation baseline; if existing work already passes, keep it as a regression guard.
- Confirm no public `design-system` route or static copy exists.

## Phase 1: Shared Marketing Chrome

- Align `resources/views/marketing/partials/navigation.blade.php` with `TopNav.jsx` and `mk-chrome.js`.
- Align shared typography, button, card, page shell, theme toggle, language selector, and footer styling in `resources/views/marketing/partials/page-styles.blade.php`, `resources/views/marketing/partials/home-page-styles.blade.php`, and `resources/css/app.css`.
- Preserve existing route helpers, auth-aware states, local storage theme behavior, and localized URL generation.

## Phase 2: Homepage

- Update `resources/views/welcome.blade.php` to match the UI kit sequence:
  hero, outcomes strip, platform cards, integration strip, touchpoints, final CTA, footer.
- Keep schema.org JSON-LD, SEO component usage, package data, signup CTAs, gym login links, and localized route helpers.
- Do not import UI kit JSX or CDN scripts.

## Phase 3: Subpages

- Update `features.blade.php`, `solutions.blade.php`, `customers.blade.php`, and `resources.blade.php` to match their UI kit HTML references and `pages.css`.
- Keep existing copy where it is more production-specific, but place it into the UI kit card families.
- Standardize duplicated footers only where it reduces obvious duplication and does not disturb SEO or routes.

## Phase 4: Pricing

- Update `resources/views/plans.blade.php` to match `pricing.html` while keeping backend-driven package and add-on values.
- Preserve the billing switch, package grid, feature comparison table, add-ons, enterprise card, FAQ, localized pricing routes, and `/plans` redirect tests.
- Keep data attributes used by existing tests, such as `data-pricing-mockup`, `data-plan-column`, and `data-feature-row`.

## Phase 5: Browser Evidence And Final Verification

- Capture screenshots under `screenshots/design-parity/`.
- Update `specs/002-ui-kit-marketing-big-bang/checklists/marketing-parity.md` from `Pending` to `Matched` or `Variant Accepted`.
- Run all verification commands listed in `quickstart.md`.
- Review `git status --short` and confirm changes are limited to the marketing big-bang plan and intended production/test files.

## Complexity Tracking

No constitution violations expected.

| Violation | Why Needed | Simpler Alternative Rejected Because |
|-----------|------------|-------------------------------------|
| N/A | N/A | N/A |
