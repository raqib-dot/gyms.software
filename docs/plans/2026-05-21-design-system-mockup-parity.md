# Design System Mockup Parity Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Make production marketing, dashboard, kiosk, and auth screens match the private static design-system mockups, including creating missing production cards and features where the mockups define them.

**Architecture:** Keep `resources/design-system/` as the private reference source. Build production tokens and card families in the existing Laravel/Vite app, then adopt them surface by surface while preserving live data, forms, auth, tenancy, billing, biometric, and kiosk behavior. Use screenshot evidence and the Spec Kit card parity checklist as the acceptance gate for every slice.

**Tech Stack:** Laravel Blade, React, TypeScript/JavaScript, CSS, Vite, PHPUnit feature tests, browser visual smoke checks, Android kiosk screenshots where kiosk flows change.

---

### Task 1: Confirm Reference Inventory

**Files:**
- Read: `resources/design-system/DESIGN.md`
- Read: `resources/design-system/SKILL.md`
- Read: `resources/design-system/colors_and_type.css`
- Read: `resources/design-system/ui_kits/marketing/*`
- Read: `resources/design-system/ui_kits/dashboard/*`
- Read: `resources/design-system/ui_kits/kiosk/*`
- Read: `resources/design-system/ui_kits/auth/*`
- Modify: `specs/001-design-system-adoption/card-parity-checklist.md`

**Step 1: Count reference files**

Run:

```powershell
rg --files resources\design-system | Measure-Object
```

Expected: command returns the current imported reference count.

**Step 2: List all UI kit files**

Run:

```powershell
rg --files resources\design-system\ui_kits
```

Expected: marketing, dashboard, kiosk, and auth reference files are listed.

**Step 3: Update checklist references**

Add any missing static references to `specs/001-design-system-adoption/card-parity-checklist.md`, especially dashboard page references such as `payments.html`, `classes.html`, `members.html`, `monitoring.html`, `campaigns.html`, `conversations.html`, and `hardware.html`.

**Step 4: Verify checklist diff**

Run:

```powershell
git diff -- specs\001-design-system-adoption\card-parity-checklist.md
```

Expected: every production surface has a static reference, evidence fields, and a status field.

**Step 5: Commit**

```powershell
git add specs\001-design-system-adoption\card-parity-checklist.md
git commit -m "docs: inventory design system card parity"
```

### Task 2: Build Shared Production Token Layer

**Files:**
- Modify: `resources/css/app.css`
- Read: `resources/design-system/colors_and_type.css`
- Read: `resources/design-system/preview/colors-dark-surfaces.html`
- Read: `resources/design-system/preview/colors-light-surfaces.html`
- Read: `resources/design-system/preview/spacing-radii.html`
- Read: `resources/design-system/preview/spacing-elevation.html`

**Step 1: Add failing visual target notes**

Before editing CSS, add the token rows that need screenshot evidence to `specs/001-design-system-adoption/card-parity-checklist.md`.

**Step 2: Add CSS custom properties**

Add production custom properties in `resources/css/app.css` for surfaces, text, borders, brand blue, cyan, green, semantic colors, radii, shadows, and transitions. Use names that are specific enough to avoid clashing with existing utility classes.

**Step 3: Add base card families**

Add shared classes for:

- `.gs-marketing-card`
- `.gs-dashboard-card`
- `.gs-dashboard-metric`
- `.gs-kiosk-card`
- `.gs-kiosk-touch`
- `.gs-auth-card`

**Step 4: Run build**

Run:

```powershell
npm run build
```

Expected: Vite build exits 0. Existing CSS import-order warnings may remain, but no new errors should appear.

**Step 5: Commit**

```powershell
git add resources\css\app.css specs\001-design-system-adoption\card-parity-checklist.md
git commit -m "feat: add production design system card tokens"
```

### Task 3: Adopt Marketing Homepage Cards

**Files:**
- Modify: `resources/views/welcome.blade.php`
- Modify if needed: `resources/views/marketing/partials/home-page-styles.blade.php`
- Modify if needed: `resources/views/marketing/partials/page-styles.blade.php`
- Read: `resources/design-system/ui_kits/marketing/PlatformCards.jsx`
- Read: `resources/design-system/ui_kits/marketing/TouchpointsSection.jsx`
- Read: `resources/design-system/ui_kits/marketing/OutcomesStrip.jsx`
- Read: `resources/design-system/ui_kits/marketing/FinalCTA.jsx`

**Step 1: Capture current production screenshot**

Use the browser at desktop width and save a screenshot as:

```text
screenshots/design-parity/marketing-home-before-desktop.png
```

**Step 2: Replace platform cards**

Update the homepage section to include all six module cards with the static card structure:

- Owner Dashboard
- Member CRM & Leads
- Kiosk & Access Control
- Billing & Direct Debit
- Classes & Scheduling
- Marketing & Retention

**Step 3: Correct CRM labels**

Ensure the Member CRM & Leads card uses:

- New Members
- Renewals Due
- Enquiries
- Total Members

**Step 4: Adopt touchpoints section**

Match the static image card, overlay monthly metric, four icon feature rows, and bottom outcomes strip from the reference.

**Step 5: Adopt final CTA**

Match the static final CTA card and keep existing production links/forms.

**Step 6: Run view and build checks**

Run:

```powershell
php tools\check_views.php
php artisan view:clear
npm run build
```

Expected: all commands exit 0.

**Step 7: Capture screenshots**

Capture:

```text
screenshots/design-parity/marketing-home-desktop.png
screenshots/design-parity/marketing-home-light.png
screenshots/design-parity/marketing-home-tablet.png
screenshots/design-parity/marketing-home-mobile.png
```

**Step 8: Update checklist**

Mark homepage rows as `Matched`, `Variant Accepted`, or `Blocked` with screenshot paths.

**Step 9: Commit**

```powershell
git add resources\views\welcome.blade.php resources\views\marketing\partials\home-page-styles.blade.php resources\views\marketing\partials\page-styles.blade.php specs\001-design-system-adoption\card-parity-checklist.md screenshots\design-parity
git commit -m "feat: align homepage with design system cards"
```

### Task 4: Adopt Marketing Subpages And Header

**Files:**
- Modify: `resources/views/marketing/features.blade.php`
- Modify: `resources/views/marketing/solutions.blade.php`
- Modify: `resources/views/marketing/customers.blade.php`
- Modify: `resources/views/marketing/resources.blade.php`
- Modify: `resources/views/marketing/infrastructure-page.blade.php`
- Modify: `resources/views/marketing/partials/navigation.blade.php`
- Modify: `resources/views/marketing/partials/page-styles.blade.php`
- Read: `resources/design-system/ui_kits/marketing/features.html`
- Read: `resources/design-system/ui_kits/marketing/solutions.html`
- Read: `resources/design-system/ui_kits/marketing/customers.html`
- Read: `resources/design-system/ui_kits/marketing/resources.html`
- Read: `resources/design-system/ui_kits/marketing/pricing.html`
- Read: `resources/design-system/ui_kits/marketing/TopNav.jsx`

**Step 1: Update one subpage at a time**

For each page, map existing content to the nearest static card family, then add missing cards or proof blocks when the static reference includes a relevant feature.

**Step 2: Preserve routes and copy**

Keep production URLs, SEO metadata, CTAs, and existing user-facing business copy unless the static reference requires a clearer card label.

**Step 3: Verify after each page**

Run:

```powershell
php tools\check_views.php
```

Expected: Blade check exits 0 after each page.

**Step 4: Capture screenshots**

Capture desktop, tablet, and mobile screenshots for each changed page under `screenshots/design-parity/`.

**Step 5: Run final marketing checks**

Run:

```powershell
php artisan view:clear
npm run build
```

Expected: both commands exit 0.

**Step 6: Commit**

```powershell
git add resources\views\marketing specs\001-design-system-adoption\card-parity-checklist.md screenshots\design-parity
git commit -m "feat: align marketing pages with design system"
```

### Task 5: Adopt Owner Dashboard Shell And Cards

**Files:**
- Modify: `resources/views/layouts/app.blade.php`
- Modify: `resources/views/layouts/partials/sidebar.blade.php`
- Modify: `resources/views/layouts/partials/header.blade.php`
- Modify: `resources/js/dashboard-modern.jsx`
- Modify: `resources/js/monitoring-station.jsx`
- Modify if needed: `resources/css/app.css`
- Read: `resources/design-system/ui_kits/dashboard/dashboard.css`
- Read: `resources/design-system/ui_kits/dashboard/Sidebar.jsx`
- Read: `resources/design-system/ui_kits/dashboard/Topbar.jsx`
- Read: `resources/design-system/ui_kits/dashboard/MetricCards.jsx`
- Read: `resources/design-system/ui_kits/dashboard/RevenueChart.jsx`
- Read: `resources/design-system/ui_kits/dashboard/ActivityFeed.jsx`
- Read: `resources/design-system/ui_kits/dashboard/UpcomingClasses.jsx`
- Read: `resources/design-system/ui_kits/dashboard/RecentPayments.jsx`
- Read: `resources/design-system/ui_kits/dashboard/MemberTable.jsx`
- Read: `resources/design-system/ui_kits/dashboard/ActionList.jsx`
- Read: `resources/design-system/ui_kits/dashboard/MonitoringStation.jsx`

**Step 1: Capture before screenshots**

Capture dashboard and monitoring screenshots under:

```text
screenshots/design-parity/dashboard-before-desktop.png
screenshots/design-parity/monitoring-before-desktop.png
```

**Step 2: Align shell**

Update topbar, sidebar, nav active states, and shell surfaces to match the static dashboard kit while keeping owner routing and permissions.

**Step 3: Align dashboard cards**

Update metric, revenue, activity, classes, payments, member/list, and quick-action cards. Add missing production cards where the reference defines useful dashboard information and data is available or a safe empty state exists.

**Step 4: Align monitoring cards**

Update monitoring status cards, event cards, and empty states to match the static monitoring reference.

**Step 5: Preserve live data**

Confirm no static demo data replaces production props, API responses, permissions, or links.

**Step 6: Run build**

Run:

```powershell
npm run build
```

Expected: Vite build exits 0.

**Step 7: Capture screenshots**

Capture dashboard and monitoring desktop/tablet screenshots under `screenshots/design-parity/`.

**Step 8: Commit**

```powershell
git add resources\views\layouts resources\js\dashboard-modern.jsx resources\js\monitoring-station.jsx resources\css\app.css specs\001-design-system-adoption\card-parity-checklist.md screenshots\design-parity
git commit -m "feat: align owner dashboard with design system"
```

### Task 6: Adopt Kiosk Cards And Flows

**Files:**
- Modify: `resources/views/layouts/kiosk.blade.php`
- Modify if needed: `resources/views/kiosk/partials/react-shell.blade.php`
- Modify: `resources/js/kiosk/index.tsx`
- Modify if needed: `resources/css/app.css`
- Read: `resources/design-system/ui_kits/kiosk/kiosk.css`
- Read: `resources/design-system/ui_kits/kiosk/SignInGrid.jsx`
- Read: `resources/design-system/ui_kits/kiosk/PinPad.jsx`
- Read: `resources/design-system/ui_kits/kiosk/FingerprintPrompt.jsx`
- Read: `resources/design-system/ui_kits/kiosk/Registration.jsx`
- Read: `resources/design-system/ui_kits/kiosk/WelcomeBack.jsx`

**Step 1: Capture before screenshots**

Capture kiosk homepage, PIN, registration Step 1, registration Step 2, renewal, and success screens at tablet width where reachable.

**Step 2: Align sign-in and PIN cards**

Update sign-in method cards and PIN keypad surfaces while preserving pointer handlers, keyboard support, no-blocking overlays, and 72px touch targets.

**Step 3: Align fingerprint cards**

Update fingerprint prompt and scan state cards while preserving scanner initialization, scan sequencing, and "place finger" / "raise finger" flow.

**Step 4: Align registration cards**

Update Step 1 and Step 2 cards. Step 2 must remain Address only, with no member photo and no fingerprint scan.

**Step 5: Align renewal, plans, assistance, and success cards**

Update renewal required, show plans, pay-at-reception, staff assistance, security notes, and sign-in success cards using the nearest kiosk card family.

**Step 6: Run build and kiosk tests**

Run:

```powershell
npm run build
vendor\bin\phpunit --configuration phpunit.xml tests\Feature\KioskReactMemberRegistrationMockupTest.php --do-not-fail-on-warning --do-not-fail-on-phpunit-warning --do-not-fail-on-deprecation --do-not-fail-on-phpunit-deprecation --no-coverage
```

Expected: build exits 0 and the feature test passes.

**Step 7: Capture tablet screenshots**

Capture updated kiosk screenshots under `screenshots/design-parity/`. If the Android kiosk app or webview build changes and the user asks for installation, rebuild and install through wireless debugging.

**Step 8: Commit**

```powershell
git add resources\views\layouts\kiosk.blade.php resources\views\kiosk resources\js\kiosk\index.tsx resources\css\app.css specs\001-design-system-adoption\card-parity-checklist.md screenshots\design-parity
git commit -m "feat: align kiosk cards with design system"
```

### Task 7: Adopt Auth Screens

**Files:**
- Modify: `resources/views/layouts/public.blade.php`
- Modify: `resources/views/auth/*.blade.php`
- Modify if needed: `resources/css/app.css`
- Read: `resources/design-system/ui_kits/auth/admin-login.html`
- Read: `resources/design-system/ui_kits/auth/gym-login.html`
- Read: `resources/design-system/ui_kits/auth/auth.css`

**Step 1: Align auth layout**

Update the public auth shell background, brand lockup, and card surface to match `auth.css`.

**Step 2: Align forms**

Update login card, inputs, labels, helper text, buttons, validation messages, and links. Preserve CSRF, redirects, validation names, and password reset behavior.

**Step 3: Run view checks**

Run:

```powershell
php tools\check_views.php
php artisan view:clear
```

Expected: both commands exit 0.

**Step 4: Capture screenshots**

Capture admin login and gym login screenshots at desktop and mobile widths.

**Step 5: Commit**

```powershell
git add resources\views\layouts\public.blade.php resources\views\auth resources\css\app.css specs\001-design-system-adoption\card-parity-checklist.md screenshots\design-parity
git commit -m "feat: align auth screens with design system"
```

### Task 8: Final Verification

**Files:**
- Modify: `specs/001-design-system-adoption/card-parity-checklist.md`

**Step 1: Run full verification**

Run:

```powershell
php tools\check_views.php
php artisan view:clear
npm run build
git diff --check
```

Expected: all commands exit 0.

**Step 2: Smoke public/private routing**

Verify `/design-system/` is not publicly served, then open local static reference files directly from `resources/design-system/` only for visual comparison.

**Step 3: Complete checklist**

Every row in `specs/001-design-system-adoption/card-parity-checklist.md` must have:

- status
- reference path
- production screenshot path
- notes for any accepted variant

**Step 4: Review git status**

Run:

```powershell
git status --short
```

Expected: only files in the approved design-system adoption scope are changed.

**Step 5: Commit final checklist**

```powershell
git add specs\001-design-system-adoption\card-parity-checklist.md
git commit -m "docs: complete design system parity evidence"
```
