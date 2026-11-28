# Marketing Parity Checklist: UI Kit Marketing Pages Big Bang

**Purpose**: Track UI kit reference parity, screenshots, and route evidence for the one-session marketing implementation.
**Created**: 2026-05-21
**Feature**: `specs/002-ui-kit-marketing-big-bang/spec.md`

## Global Checks

- [x] MK001 `resources/design-system/` is not exposed by route, public path, symlink, or Vite import.
- [x] MK002 Marketing navigation order is Solutions, Features, Pricing, Customers, Resources.
- [x] MK003 Theme toggle updates `gs-light`, `data-theme`, local storage, and active button styling.
- [x] MK004 Guest nav links to gym login and registration.
- [x] MK005 Authenticated owner nav replaces login and signup with a dashboard CTA.
- [x] MK006 No marketing route has horizontal overflow at 390px.
- [x] MK007 No first-viewport hero text overlaps nav, media, or the next section.
- [x] MK008 All screenshot evidence is saved under `screenshots/design-parity/`.

## Reference Mapping

| Production target | Static reference | Screenshot evidence | Viewport | Status | Notes |
|-------------------|------------------|---------------------|----------|--------|-------|
| `resources/views/marketing/partials/navigation.blade.php` | `resources/design-system/ui_kits/marketing/TopNav.jsx`; `mk-chrome.js` | `screenshots/design-parity/marketing-home-desktop.png` | 1440x900 | Passed | Floating nav, theme, language, login/signup/dashboard CTA verified; French pricing nav fits at 1440px. |
| `resources/views/welcome.blade.php` hero | `Hero.jsx`; `index.html` | `screenshots/design-parity/marketing-home-desktop.png`; `marketing-home-mobile.png` | 1440x900; 390x844 | Passed | Hero, lede, CTA, trust strip, and dashboard frame verified. |
| `resources/views/welcome.blade.php` outcomes | `OutcomesStrip.jsx` | `screenshots/design-parity/marketing-home-desktop.png` | 1440x900 | Passed | Four metric tiles below hero verified. |
| `resources/views/welcome.blade.php` platform cards | `PlatformCards.jsx` | `screenshots/design-parity/marketing-home-desktop.png`; `marketing-home-tablet.png` | 1440x900; 1024x768 | Passed | Owner dashboard, CRM, kiosk, billing, classes, and marketing modules verified. |
| `resources/views/welcome.blade.php` integration strip | `IntegrationStrip.jsx` | `screenshots/design-parity/marketing-home-desktop.png` | 1440x900 | Passed | Partner capsule treatment verified. |
| `resources/views/welcome.blade.php` touchpoints | `TouchpointsSection.jsx` | `screenshots/design-parity/marketing-home-desktop.png` | 1440x900 | Passed | Image card, overlay metric, and feature rows verified. |
| `resources/views/welcome.blade.php` final CTA and footer | `FinalCTA.jsx` | `screenshots/design-parity/marketing-home-desktop.png`; `marketing-home-light.png` | 1440x900 | Passed | CTA card, sitemap footer, and light-mode treatment verified. |
| `resources/views/marketing/features.blade.php` | `features.html`; `pages.css` | `screenshots/design-parity/marketing-features-desktop.png`; `marketing-features-mobile.png` | 1440x900; 390x844 | Passed | Feature grid and page hero verified. |
| `resources/views/marketing/solutions.blade.php` | `solutions.html`; `pages.css` | `screenshots/design-parity/marketing-solutions-desktop.png`; `marketing-solutions-mobile.png` | 1440x900; 390x844 | Passed | Persona and solution card system verified. |
| `resources/views/marketing/customers.blade.php` | `customers.html`; `pages.css` | `screenshots/design-parity/marketing-customers-desktop.png`; `marketing-customers-mobile.png` | 1440x900; 390x844 | Passed | Proof, metrics, and testimonials verified. |
| `resources/views/marketing/resources.blade.php` | `resources.html`; `pages.css` | `screenshots/design-parity/marketing-resources-desktop.png`; `marketing-resources-mobile.png` | 1440x900; 390x844 | Passed | Resource cards and categories verified. |
| `resources/views/plans.blade.php` | `pricing.html`; `pages.css`; `mk-i18n-pages.js` | `screenshots/design-parity/marketing-pricing-desktop.png`; `marketing-pricing-mobile.png`; `marketing-pricing-light.png`; `marketing-pricing-fr-desktop.png` | 1440x900; 390x844 | Passed | Live pricing cards, table, add-ons, FAQ, and French route verified. |

## Verification

- [x] MK009 `php tools/check_views.php` passes.
- [x] MK010 `php artisan test --filter=MarketingNavigationPagesTest` passes.
- [x] MK011 `php artisan test --filter=PlansPagePresentationTest` passes.
- [x] MK012 `php artisan test --filter=WelcomePricingPackagesSyncTest` passes.
- [x] MK013 `php artisan test --filter=LocaleSelectionTest` passes.
- [x] MK014 `php artisan test --filter=MarketingThemeToggleCssTest` passes.
- [x] MK015 `php artisan test --filter=MarketingLightModeBackgroundCssTest` passes.
- [x] MK016 `php artisan test --filter=PublicMobileLayoutCssTest` passes.
- [x] MK017 `php artisan view:clear` passes.
- [x] MK018 `npm run build` passes.
- [x] MK019 `git diff --check` passes.
- [x] MK020 Browser smoke checks all marketing routes and evidence screenshots.

## Browser Evidence Summary

- Routes checked: `/en`, `/en/features`, `/en/solutions`, `/en/customers`, `/en/resources`, `/en/pricing`, and `/fr/pricing`.
- Viewports checked: 1440x900 desktop, 1024x768 tablet for homepage, and 390x844 mobile.
- Browser checks reported no horizontal overflow, no visible text clipping, and visible nav/hero surfaces for every captured route.
- Screenshots were captured after the final nav fit adjustment and saved under `screenshots/design-parity/`.
