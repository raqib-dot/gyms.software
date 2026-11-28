# Current Platform Design Parity Implementation Plan

> Superseded on 2026-05-21 by `docs/plans/2026-05-21-exact-platform-design-parity-redo.md` and the rewritten `specs/003-current-platform-design-parity/` exact-redo plan.

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Audit the current platform against `resources/design-system/`, keep what already matches, and redo every live UI surface that does not match the design files exactly.

**Architecture:** Use the new Spec Kit feature in `specs/003-current-platform-design-parity/` as the source of execution truth. Start with inventory and audit, then make small surface-specific edits only for rows marked `Redo required`.

**Tech Stack:** Laravel Blade, React/TypeScript/JavaScript, CSS, Vite, PHPUnit, browser screenshots.

---

## Task 1: Confirm Current Inventory

**Files:**
- Read: `resources/design-system/**/*`
- Read: `resources/views/**/*.blade.php`
- Read: `resources/js/**/*.{js,jsx,ts,tsx}`
- Read: `resources/css/app.css`
- Modify: `specs/003-current-platform-design-parity/checklists/current-platform-parity.md`

**Step 1: Run inventory commands**

```powershell
rg --files resources/design-system | Measure-Object
rg --files resources/views | Where-Object { $_ -match '\.blade\.php$' } | Measure-Object
rg --files resources/js | Where-Object { $_ -match '\.(js|jsx|ts|tsx)$' } | Measure-Object
```

Expected: 156 design references, 326 Blade files, 37 JS/TS files unless the repo has changed.

**Step 2: Update checklist**

Record changed counts or confirmed counts in `specs/003-current-platform-design-parity/checklists/current-platform-parity.md`.

## Task 2: Reclassify Existing Evidence

**Files:**
- Read: `specs/001-design-system-adoption/card-parity-checklist.md`
- Modify: `specs/003-current-platform-design-parity/checklists/current-platform-parity.md`

**Step 1: Search old evidence**

```powershell
rg -n "Variant Accepted|N/A|representative|source coverage|Phase H planning|Blocked|Pending" specs/001-design-system-adoption/card-parity-checklist.md
```

**Step 2: Mark recheck rows**

Every old accepted variant, representative row, source-only row, or browser row without a screenshot becomes `Likely OK - recheck` or `Audit required` in the new checklist.

## Task 3: Add Private Boundary Tests

**Files:**
- Create or modify: `tests/Feature/CurrentPlatformDesignParityReferenceBoundaryTest.php`
- Create or modify: `tests/Feature/CurrentPlatformDesignParityInventoryTest.php`

**Step 1: Write failing tests**

Add tests that scan production paths and fail if live views, JS, public assets, or routes import/expose `resources/design-system/`.

**Step 2: Run tests**

```powershell
vendor\bin\phpunit --configuration phpunit.xml tests\Feature\CurrentPlatformDesignParityReferenceBoundaryTest.php --no-coverage
```

Expected: PASS if the current boundary is intact; FAIL with exact offending path if not.

## Task 4: Audit Shared Foundation

**Files:**
- Modify if redo required: `resources/css/app.css`
- Modify if redo required: `resources/views/layouts/app.blade.php`
- Modify if redo required: `resources/views/layouts/kiosk.blade.php`
- Modify if redo required: `resources/views/layouts/public.blade.php`
- Modify if redo required: `resources/views/layouts/partials/sidebar.blade.php`
- Modify if redo required: `resources/views/layouts/partials/header.blade.php`
- Modify if redo required: `resources/views/components/**/*.blade.php`
- Modify if redo required: `resources/views/partials/**/*.blade.php`

**Step 1: Compare to references**

Use `resources/design-system/colors_and_type.css`, `DESIGN.md`, and `preview/*.html`.

**Step 2: Redo only failures**

Patch only rows marked `Redo required`.

**Step 3: Verify**

```powershell
npm run build
```

## Task 5: Audit And Redo Marketing/Public/Tenant

**Files:**
- Modify if redo required: `resources/views/welcome.blade.php`
- Modify if redo required: `resources/views/plans.blade.php`
- Modify if redo required: `resources/views/marketing/**/*.blade.php`
- Modify if redo required: `resources/views/legal/*.blade.php`
- Modify if redo required: `resources/views/sitemap/index.blade.php`
- Modify if redo required: `resources/views/tenant/**/*.blade.php`
- Modify if redo required: `resources/views/components/tenant/website/*.blade.php`

**Step 1: Audit routes**

Compare `/`, `/features`, `/solutions`, `/customers`, `/resources`, `/pricing`, localized pricing, legal/sitemap, and tenant routes against marketing design references.

**Step 2: Redo failures**

Patch mismatched cards, nav, hero, CTA, pricing, tenant template, and responsive surfaces.

**Step 3: Verify**

```powershell
php tools\check_views.php
php artisan view:clear
npm run build
```

## Task 6: Audit And Redo App/Admin

**Files:**
- Modify if redo required: `resources/js/dashboard-modern.jsx`
- Modify if redo required: `resources/js/monitoring-station.jsx`
- Modify if redo required: `resources/js/reach-conversations/**/*.ts*`
- Modify if redo required: `resources/views/dashboard/*.blade.php`
- Modify if redo required: `resources/views/admin/**/*.blade.php`
- Modify if redo required: `resources/views/members/**/*.blade.php`
- Modify if redo required: `resources/views/memberships/**/*.blade.php`
- Modify if redo required: `resources/views/classes/**/*.blade.php`
- Modify if redo required: `resources/views/payments/**/*.blade.php`
- Modify if redo required: `resources/views/reports/**/*.blade.php`
- Modify if redo required: `resources/views/reach/**/*.blade.php`
- Modify if redo required: `resources/views/settings/**/*.blade.php`
- Modify if redo required: `resources/views/addons/**/*.blade.php`

**Step 1: Audit authenticated routes**

Compare shell, cards, tables, filters, charts, status pills, quick actions, and empty states against dashboard references.

**Step 2: Redo failures**

Patch by route family to avoid mixing admin, dashboard, Reach, and settings changes.

**Step 3: Verify**

```powershell
npm run build
php tools\check_views.php
```

## Task 7: Audit And Redo Kiosk/POS

**Files:**
- Modify if redo required: `resources/views/layouts/kiosk.blade.php`
- Modify if redo required: `resources/views/kiosk/**/*.blade.php`
- Modify if redo required: `resources/js/kiosk/index.tsx`
- Modify if redo required: `resources/views/pos/receipt.blade.php`

**Step 1: Audit tablet flows**

Compare kiosk homepage, PIN, fingerprint, registration, renewal, success, feedback, POS, and receipt against kiosk references.

**Step 2: Redo failures**

Preserve PIN, QR, fingerprint, registration, renewal, inactivity, and POS state machines.

**Step 3: Verify**

```powershell
npm run build
vendor\bin\phpunit --configuration phpunit.xml tests\Feature\KioskReactMemberRegistrationMockupTest.php --do-not-fail-on-warning --do-not-fail-on-phpunit-warning --do-not-fail-on-deprecation --do-not-fail-on-phpunit-deprecation --no-coverage
```

## Task 8: Audit And Redo Auth/Support/Emails

**Files:**
- Modify if redo required: `resources/views/auth/**/*.blade.php`
- Modify if redo required: `resources/views/onboarding/**/*.blade.php`
- Modify if redo required: `resources/views/profile/**/*.blade.php`
- Modify if redo required: `resources/views/member-portal/**/*.blade.php`
- Modify if redo required: `resources/views/gym/support/**/*.blade.php`
- Modify if redo required: `resources/views/support-tickets/**/*.blade.php`
- Modify if redo required: `resources/views/feedback/**/*.blade.php`
- Modify if redo required: `resources/views/emails/**/*.blade.php`
- Modify if redo required: `resources/views/billing/invoice-pdf.blade.php`

**Step 1: Audit surfaces**

Compare auth states, onboarding/profile, member/support/help, and email/PDF templates against the closest design references.

**Step 2: Redo failures**

Preserve CSRF, redirects, validation, 2FA, Turnstile, onboarding gates, member routing, and email/PDF safety.

**Step 3: Verify**

```powershell
php tools\check_views.php
npm run build
```

## Task 9: Final Closure

**Files:**
- Modify: `specs/003-current-platform-design-parity/checklists/current-platform-parity.md`
- Add/update screenshots: `screenshots/design-parity/*`

**Step 1: Close checklist**

No row may remain `Audit required`, `Likely OK - recheck`, or `Redo required`.

**Step 2: Run final verification**

```powershell
php tools\check_views.php
php artisan view:clear
npm run build
rg "resources/design-system|design-system/ui_kits" resources/views resources/js public routes
git diff --check
```

Expected: all checks pass, and private design-system references are not exposed in live production paths.
