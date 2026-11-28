# UI Kit Marketing Pages Big Bang Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Implement the private marketing UI kit across all public marketing pages in one focused big-bang session.

**Architecture:** Treat `resources/design-system/ui_kits/marketing/` as the private visual source of truth. Recreate its patterns in production Blade and CSS while preserving Laravel routing, localization, SEO metadata, auth-aware navigation, backend pricing data, and existing marketing tests.

**Tech Stack:** Laravel 12, PHP 8.2, Blade, CSS, Vite, PHPUnit, browser screenshot smoke checks.

---

## Spec Kit Source

Use these Spec Kit files as the implementation source of truth:

- `specs/002-ui-kit-marketing-big-bang/spec.md`
- `specs/002-ui-kit-marketing-big-bang/plan.md`
- `specs/002-ui-kit-marketing-big-bang/tasks.md`
- `specs/002-ui-kit-marketing-big-bang/quickstart.md`
- `specs/002-ui-kit-marketing-big-bang/checklists/marketing-parity.md`

## Big Bang Rule

This is one implementation session. Work through all marketing surfaces before final handoff:

1. Guardrails.
2. Shared chrome.
3. Homepage.
4. Subpages.
5. Pricing.
6. Evidence.
7. Final verification.

Use checkpoints, but do not treat any single page as shipped until the whole marketing journey is verified.

## Task 1: Guardrail Test

**Files:**

- Create: `tests/Feature/MarketingUiKitBigBangTest.php`
- Read: `resources/design-system/ui_kits/marketing/*.html`
- Read: `resources/design-system/ui_kits/marketing/*.jsx`
- Read: `resources/views/welcome.blade.php`
- Read: `resources/views/plans.blade.php`
- Read: `resources/views/marketing/*.blade.php`

**Step 1: Write the guardrail test**

Use the skeleton in `specs/002-ui-kit-marketing-big-bang/tasks.md`.

**Step 2: Run the guardrail test**

Run:

```powershell
php artisan test --filter=MarketingUiKitBigBangTest
```

Expected: FAIL if required UI kit markers are not present yet. If the current dirty working tree already satisfies the assertions, record that it is acting as a regression test.

## Task 2: Shared Chrome And Styles

**Files:**

- Modify: `resources/views/marketing/partials/navigation.blade.php`
- Modify: `resources/views/marketing/partials/page-styles.blade.php`
- Modify: `resources/views/marketing/partials/home-page-styles.blade.php`
- Modify if needed: `resources/css/app.css`
- Reference: `resources/design-system/ui_kits/marketing/TopNav.jsx`
- Reference: `resources/design-system/ui_kits/marketing/mk-chrome.js`
- Reference: `resources/design-system/ui_kits/marketing/marketing.css`
- Reference: `resources/design-system/ui_kits/marketing/pages.css`

**Step 1: Align navigation**

Match floating glass nav, page order, active states, mobile treatment, theme toggle, language selector, guest login, trial CTA, and authenticated dashboard CTA.

**Step 2: Align shared styles**

Add or consolidate UI kit tokens for page shell, typography, glass cards, buttons, pills, footer, theme states, and mobile breakpoints.

**Step 3: Verify**

Run:

```powershell
php artisan test --filter=MarketingNavigationPagesTest
php artisan test --filter=MarketingThemeToggleCssTest
```

Expected: PASS.

## Task 3: Homepage

**Files:**

- Modify: `resources/views/welcome.blade.php`
- Modify if needed: `resources/views/marketing/partials/home-page-styles.blade.php`
- Reference: `Hero.jsx`, `OutcomesStrip.jsx`, `PlatformCards.jsx`, `IntegrationStrip.jsx`, `TouchpointsSection.jsx`, `FinalCTA.jsx`

**Step 1: Align sections**

Implement the UI kit order: hero, outcomes strip, platform cards, integration strip, touchpoints, final CTA, footer.

**Step 2: Preserve production behavior**

Keep SEO metadata, JSON-LD, localized URLs, package data, signup routes, gym login routes, and theme behavior.

**Step 3: Verify**

Run:

```powershell
php artisan test --filter=WelcomePricingPackagesSyncTest
php artisan test --filter=PublicMobileLayoutCssTest
```

Expected: PASS.

## Task 4: Marketing Subpages

**Files:**

- Modify: `resources/views/marketing/features.blade.php`
- Modify: `resources/views/marketing/solutions.blade.php`
- Modify: `resources/views/marketing/customers.blade.php`
- Modify: `resources/views/marketing/resources.blade.php`
- Modify if needed: `resources/views/marketing/infrastructure-page.blade.php`
- Reference: `features.html`, `solutions.html`, `customers.html`, `resources.html`, `pages.css`

**Step 1: Align page heroes and cards**

Move each page onto the UI kit page shell and card families while preserving production-specific copy.

**Step 2: Verify routes and nav**

Run:

```powershell
php artisan test --filter=MarketingNavigationPagesTest
```

Expected: PASS.

## Task 5: Pricing

**Files:**

- Modify: `resources/views/plans.blade.php`
- Reference: `resources/design-system/ui_kits/marketing/pricing.html`
- Reference: `resources/design-system/ui_kits/marketing/mk-i18n-pages.js`

**Step 1: Align pricing UI**

Match the UI kit pricing hero, cards, comparison table surface, add-on cards, enterprise CTA, FAQ, and footer.

**Step 2: Preserve backend data**

Keep backend package values, add-on pricing, `data-pricing-mockup`, `data-plan-column`, `data-feature-row`, localized pricing routes, and `/plans` redirect behavior.

**Step 3: Verify**

Run:

```powershell
php artisan test --filter=PlansPagePresentationTest
```

Expected: PASS.

## Task 6: Evidence

**Files:**

- Modify: `specs/002-ui-kit-marketing-big-bang/checklists/marketing-parity.md`
- Create or update screenshots under `screenshots/design-parity/`

**Step 1: Capture screenshots**

Capture homepage desktop, tablet, mobile, and light mode. Capture features, solutions, customers, resources desktop and mobile. Capture pricing desktop, mobile, light, and French localized pricing.

**Step 2: Update checklist**

Replace `Pending` rows with `Matched` or `Variant Accepted`, including screenshot paths and notes.

## Task 7: Final Verification

Run:

```powershell
php tools/check_views.php
php artisan test --filter=MarketingNavigationPagesTest
php artisan test --filter=PlansPagePresentationTest
php artisan test --filter=WelcomePricingPackagesSyncTest
php artisan test --filter=LocaleSelectionTest
php artisan test --filter=MarketingThemeToggleCssTest
php artisan test --filter=MarketingLightModeBackgroundCssTest
php artisan test --filter=PublicMobileLayoutCssTest
php artisan view:clear
npm run build
Test-Path public/design-system
rg "resources/design-system|design-system/ui_kits" resources/views resources/js public routes
git diff --check
git status --short
```

Expected:

- All PHP, PHPUnit, Vite, and diff checks pass.
- `Test-Path public/design-system` returns `False`.
- The `rg` command finds no live public import or route exposure.
- `git status --short` only includes intended plan, marketing, CSS, screenshot, and test files.

## Execution Handoff

Plan complete and saved to `docs/plans/2026-05-21-ui-kit-marketing-pages-big-bang.md`.

Recommended execution option: **Subagent-Driven (this session)** only if the user explicitly asks for parallel agents; otherwise execute locally in one focused session because shared marketing CSS is a conflict hotspot.
