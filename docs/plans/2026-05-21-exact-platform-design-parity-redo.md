# Exact Platform Design Parity Redo Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Redo every browser-rendered production page so it matches the exact private design reference under `resources/design-system/`.

**Architecture:** Use `specs/003-current-platform-design-parity/` as the execution source of truth. Work in route-family slices, starting with the known pricing mismatch, and close each slice only with exact screenshots, focused tests, build/view checks, and checklist updates.

**Tech Stack:** Laravel Blade, React 19, TypeScript/JavaScript, CSS, Vite, PHPUnit, browser screenshots.

---

### Task 1: Reset Spec Kit To Exact Redo

**Files:**
- Modify: `specs/003-current-platform-design-parity/spec.md`
- Modify: `specs/003-current-platform-design-parity/plan.md`
- Modify: `specs/003-current-platform-design-parity/tasks.md`
- Modify: `specs/003-current-platform-design-parity/checklists/current-platform-parity.md`
- Modify: `specs/003-current-platform-design-parity/data-model.md`
- Modify: `specs/003-current-platform-design-parity/research.md`
- Modify: `specs/003-current-platform-design-parity/quickstart.md`
- Modify: `specs/003-current-platform-design-parity/contracts/design-parity-audit.md`

**Steps:**

1. Rewrite the spec to forbid ordinary browser-page variants.
2. Rewrite the implementation plan with pricing as the first redo.
3. Replace completed task checkboxes with a fresh unchecked exact-redo task list.
4. Rewrite the checklist so browser rows are `Redo required` or `Audit required`.
5. Run `rg -n "Variant accepted with reason" specs\003-current-platform-design-parity`.
6. Commit with `docs: reset design parity plan for exact redo`.

### Task 2: Pricing Exact Redo

**Files:**
- Modify: `resources/views/plans.blade.php`
- Modify: `resources/views/marketing/partials/navigation.blade.php` if nav mismatch is visible
- Modify: `resources/views/marketing/partials/page-styles.blade.php` if shared pricing CSS must move there
- Modify: `resources/css/app.css` if production lacks exact `pr-*` primitives
- Test: focused pricing/marketing tests

**Steps:**

1. Compare `resources/design-system/ui_kits/marketing/pricing.html` to `resources/views/plans.blade.php`.
2. Replace production `pricing-hero` with exact `mk-subhero`.
3. Replace production plan cards with exact `pr-tier` cards.
4. Replace production billing switch with exact `pr-billing-toggle`.
5. Replace production comparison table with exact `pr-table`.
6. Replace production FAQ with exact `pr-faq`.
7. Replace final CTA with exact `mk-final-card`.
8. Map live packages/prices into the exact `pr-tier` structure.
9. Run `php tools\check_views.php`.
10. Run `npm run build`.
11. Capture exact pricing screenshots.
12. Update checklist row `MKT-003`.
13. Commit with `feat: match pricing page to exact design`.

### Task 3: Public Marketing Exact Redo

**Files:**
- Modify: `resources/views/welcome.blade.php`
- Modify: `resources/views/marketing/features.blade.php`
- Modify: `resources/views/marketing/solutions.blade.php`
- Modify: `resources/views/marketing/customers.blade.php`
- Modify: `resources/views/marketing/resources.blade.php`
- Modify: `resources/views/marketing/infrastructure-page.blade.php`
- Modify: marketing partials/styles as required
- Test: `tests/Feature/MarketingUiKitBigBangTest.php`

**Steps:**

1. Redo homepage against `index.html` and marketing JSX components.
2. Redo features against `features.html`.
3. Redo solutions against `solutions.html`.
4. Redo customers against `customers.html`.
5. Redo resources against `resources.html`.
6. Resolve infrastructure page exact mapping.
7. Capture exact desktop/tablet/mobile/light screenshots.
8. Run marketing tests and build/view checks.
9. Update rows `MKT-001` and `MKT-002`.
10. Commit with `feat: match marketing pages to exact designs`.

### Task 4: Public Content And Tenant Exact Redo

**Files:**
- Modify: `resources/views/legal/*.blade.php`
- Modify: `resources/views/sitemap/index.blade.php`
- Modify: `resources/views/tenant/**/*.blade.php`
- Modify: `resources/views/components/tenant/website/*.blade.php`

**Steps:**

1. Redo legal and sitemap pages to exact marketing content-card patterns.
2. Redo tenant navigation, hero, membership, schedule, gallery, checkout, and footer components.
3. Capture exact public and tenant screenshots.
4. Run tenant/public route smoke checks, build, and view checks.
5. Update rows `PUB-001` and `TEN-001`.
6. Commit with `feat: match public and tenant pages to exact designs`.

### Task 5: Dashboard And Admin Exact Redo

**Files:**
- Modify: `resources/views/layouts/app.blade.php`
- Modify: `resources/views/layouts/partials/*.blade.php`
- Modify: `resources/js/dashboard-modern.jsx`
- Modify: `resources/js/monitoring-station.jsx`
- Modify: owner dashboard Blade page families
- Modify: `resources/js/reach-conversations/**/*.ts*`
- Modify: `resources/views/admin/**/*.blade.php`

**Steps:**

1. Redo shell/sidebar/topbar against dashboard shell references.
2. Redo dashboard home widgets against dashboard component references.
3. Redo monitoring station.
4. Redo owner page families: members, plans, classes, payments, reports, settings, hardware, Reach, staff, help/support.
5. Redo representative admin pages to exact dashboard form/table/modal/status families.
6. Run focused dashboard/admin/Reach tests.
7. Capture exact dashboard/admin screenshots.
8. Update rows `APP-001`, `APP-002`, `APP-003`, and `ADM-001`.
9. Commit with `feat: match dashboard and admin pages to exact designs`.

### Task 6: Kiosk And POS Exact Redo

**Files:**
- Modify: `resources/views/layouts/kiosk.blade.php`
- Modify: `resources/views/kiosk/**/*.blade.php`
- Modify: `resources/js/kiosk/index.tsx`
- Modify: `resources/views/pos/receipt.blade.php`
- Test: `tests/Feature/KioskReactMemberRegistrationMockupTest.php`

**Steps:**

1. Redo kiosk shell/header/sign-in grid.
2. Redo PIN, fingerprint, registration, renewal, success, and feedback states.
3. Redo POS terminal and receipt.
4. Preserve hardware/state-machine behavior.
5. Run kiosk/POS tests and build/view checks.
6. Capture exact tablet and receipt screenshots.
7. Update rows `KSK-001` and `POS-001`.
8. Commit with `feat: match kiosk and POS pages to exact designs`.

### Task 7: Auth And Secondary Exact Redo

**Files:**
- Modify: `resources/views/auth/**/*.blade.php`
- Modify: `resources/views/onboarding/**/*.blade.php`
- Modify: `resources/views/profile/**/*.blade.php`
- Modify: `resources/views/member-portal/**/*.blade.php`
- Modify: `resources/views/gym/support/**/*.blade.php`
- Modify: `resources/views/support-tickets/**/*.blade.php`
- Modify: `resources/views/feedback/**/*.blade.php`

**Steps:**

1. Redo admin and tenant login against auth UI files.
2. Redo supporting auth states.
3. Redo onboarding/profile/member/support/help flows.
4. Run focused auth/member/support/help tests.
5. Capture exact screenshots.
6. Update rows `AUT-001`, `ONB-001`, `MEM-001`, and `HLP-001`.
7. Commit with `feat: match auth and secondary pages to exact designs`.

### Task 8: Email/PDF And Final Verification

**Files:**
- Modify: `resources/views/emails/**/*.blade.php`
- Modify: `resources/views/billing/invoice-pdf.blade.php`
- Modify: `specs/003-current-platform-design-parity/checklists/current-platform-parity.md`

**Steps:**

1. Redo email templates to renderer-safe exact hierarchy.
2. Redo invoice PDF to renderer-safe exact hierarchy.
3. Render representative email/PDF artifacts.
4. Classify every private reference file in `REF-001`.
5. Run final verification from `quickstart.md`.
6. Search checklist for forbidden open statuses.
7. Commit with `feat: complete exact platform design parity`.
