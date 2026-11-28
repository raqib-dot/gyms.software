# Member Portal Mobile Navigation And Wallet Placeholder Implementation Plan

> **For agentic workers:** REQUIRED: Use superpowers:subagent-driven-development (if subagents available) or superpowers:executing-plans to implement this plan. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Improve `/member/*` mobile navigation and add QR wallet/settings placeholders without requiring live wallet credentials.

**Architecture:** Keep the existing Blade-first member portal structure, add mobile navigation behavior to the shared layout, and extend the dashboard payload/UI with wallet placeholder metadata. Use config-driven flags so live wallet URLs can be wired later without UI rewrites.

**Tech Stack:** Laravel 12, Blade templates, PHPUnit feature/unit tests, lightweight vanilla JS.

---

### Task 1: Add Failing Coverage For Mobile Nav And Wallet Placeholders

**Files:**
- Modify: `tests/Feature/MemberPortalDashboardTest.php`
- Modify: `tests/Unit/MemberPortalViewModelBuilderTest.php`

- [ ] **Step 1: Write the failing feature expectations**
Add assertions for:
- mobile menu toggle hook in member layout
- QR tap/enlarge hooks on dashboard
- Apple/Google wallet placeholder labels and data hooks

- [ ] **Step 2: Run feature tests to verify failure**
Run: `php artisan test tests/Feature/MemberPortalDashboardTest.php`
Expected: FAIL because new hooks/labels do not yet exist.

- [ ] **Step 3: Write the failing unit expectations**
Add assertions for new wallet/settings payload structure from `MemberPortalViewModelBuilder`.

- [ ] **Step 4: Run unit tests to verify failure**
Run: `php artisan test tests/Unit/MemberPortalViewModelBuilderTest.php`
Expected: FAIL because payload keys do not yet exist.

### Task 2: Implement Mobile Navigation In Shared Member Layout

**Files:**
- Modify: `resources/views/member-portal/layout.blade.php`

- [ ] **Step 1: Add mobile menu button + overlay/sidebar hooks**
Introduce header menu toggle button and mobile-only close controls for sidebar.

- [ ] **Step 2: Add responsive CSS**
Convert sidebar to off-canvas drawer on mobile while preserving desktop layout.

- [ ] **Step 3: Add minimal JS behavior**
Handle open/close on tap, overlay click, and `Escape`.

- [ ] **Step 4: Re-run feature test**
Run: `php artisan test tests/Feature/MemberPortalDashboardTest.php`
Expected: nav-related assertions now pass (wallet assertions may still fail).

### Task 3: Implement QR Tap Modal And Wallet/Settings Placeholders

**Files:**
- Modify: `config/services.php`
- Modify: `app/Support/MemberPortal/MemberPortalViewModelBuilder.php`
- Modify: `resources/views/member-portal/dashboard.blade.php`

- [ ] **Step 1: Add config defaults for wallet placeholder providers**
Create config entries for Apple/Google wallet enablement and pass URLs (default disabled).

- [ ] **Step 2: Extend dashboard payload**
Expose wallet providers + settings placeholder flags in builder output.

- [ ] **Step 3: Update dashboard UI**
Make QR card tappable, add enlarge modal, and render wallet/settings placeholder actions.

- [ ] **Step 4: Add/adjust dashboard JS hooks**
Support QR modal open/close while preserving PIN show/hide behavior.

- [ ] **Step 5: Re-run focused tests**
Run:
- `php artisan test tests/Unit/MemberPortalViewModelBuilderTest.php`
- `php artisan test tests/Feature/MemberPortalDashboardTest.php`
Expected: both PASS.

### Task 4: Final Verification

**Files:**
- No additional file edits expected

- [ ] **Step 1: Run all member portal feature tests**
Run: `php artisan test tests/Feature/MemberPortal`

- [ ] **Step 2: Run related member portal feature tests**
Run:
- `php artisan test tests/Feature/MemberPortalDashboardTest.php tests/Feature/MemberPortalAccessTest.php tests/Feature/MemberPortalHistoryPagesTest.php`

- [ ] **Step 3: Confirm changed files**
Run: `git status --short`
Expected: only intended member portal/config/test files changed.
