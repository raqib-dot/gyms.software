# Research: UI Kit Marketing Pages Big Bang

## Decision 1: Use A Focused Marketing-Only Spec Kit Track

**Decision**: Create `specs/002-ui-kit-marketing-big-bang/` instead of extending `specs/001-design-system-adoption/`.

**Rationale**: The existing `001-design-system-adoption` track covers marketing, dashboard, kiosk, and auth. The user asked for marketing pages in one big-bang session, so a focused feature keeps execution scope readable and prevents accidental dashboard/kiosk/auth work.

**Alternatives considered**:

- Extend `001-design-system-adoption`: rejected because it is broad and already contains many completed cross-surface tasks.
- Create only a docs plan: rejected because the user explicitly asked for Spec Kit.

## Decision 2: Recreate UI Kit Patterns In Production Blade And CSS

**Decision**: Keep `resources/design-system/` private and recreate visual patterns in `resources/views` and production CSS.

**Rationale**: The marketing UI kit uses standalone React, HTML, and demo chrome. Production pages need Laravel routes, localized URLs, SEO metadata, package data, auth-aware navigation, and existing form/link behavior.

**Alternatives considered**:

- Import UI kit JSX directly: rejected because it would pull demo code into production and break live Blade data.
- Copy generated HTML wholesale: rejected because it risks losing routes, localization, SEO, and dynamic pricing behavior.

## Decision 3: Big Bang Means One Implementation Session With Internal Checkpoints

**Decision**: Execute all marketing surfaces in one focused session, but keep checkpoints after foundation, homepage, subpages, pricing, and evidence.

**Rationale**: A single marketing release avoids half-migrated buyer journeys. Checkpoints keep the session from becoming blind bulk editing.

**Alternatives considered**:

- Page-by-page delivery: lower risk, but not what the user requested.
- Foundation-only prep: useful if implementation capacity is unclear, but it would leave the visible pages inconsistent.

## Decision 4: Evidence Is Part Of The Definition Of Done

**Decision**: The plan requires route smoke checks and screenshots under `screenshots/design-parity/`.

**Rationale**: Visual parity cannot be proven by unit tests alone. Browser evidence catches overlap, overflow, theme contrast, and first-viewport layout mistakes.

## Existing Tests To Preserve

- `tests/Feature/MarketingNavigationPagesTest.php`
- `tests/Feature/PlansPagePresentationTest.php`
- `tests/Feature/WelcomePricingPackagesSyncTest.php`
- `tests/Feature/LocaleSelectionTest.php`
- `tests/Unit/MarketingThemeToggleCssTest.php`
- `tests/Unit/MarketingLightModeBackgroundCssTest.php`
- `tests/Unit/PublicMobileLayoutCssTest.php`

## Reference Files

- `resources/design-system/ui_kits/marketing/index.html`
- `resources/design-system/ui_kits/marketing/TopNav.jsx`
- `resources/design-system/ui_kits/marketing/Hero.jsx`
- `resources/design-system/ui_kits/marketing/OutcomesStrip.jsx`
- `resources/design-system/ui_kits/marketing/PlatformCards.jsx`
- `resources/design-system/ui_kits/marketing/IntegrationStrip.jsx`
- `resources/design-system/ui_kits/marketing/TouchpointsSection.jsx`
- `resources/design-system/ui_kits/marketing/FinalCTA.jsx`
- `resources/design-system/ui_kits/marketing/features.html`
- `resources/design-system/ui_kits/marketing/solutions.html`
- `resources/design-system/ui_kits/marketing/customers.html`
- `resources/design-system/ui_kits/marketing/resources.html`
- `resources/design-system/ui_kits/marketing/pricing.html`
- `resources/design-system/ui_kits/marketing/marketing.css`
- `resources/design-system/ui_kits/marketing/pages.css`
- `resources/design-system/ui_kits/marketing/mk-chrome.js`
- `resources/design-system/ui_kits/marketing/mk-i18n.js`
- `resources/design-system/ui_kits/marketing/mk-i18n-pages.js`
- Related marketing scraps under `resources/design-system/scraps/`
