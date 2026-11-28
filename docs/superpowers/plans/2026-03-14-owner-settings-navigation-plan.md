# Owner Settings Navigation Implementation Plan

> **For agentic workers:** REQUIRED: Use superpowers:subagent-driven-development (if subagents available) or superpowers:executing-plans to implement this plan. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Remove duplicate gym owner destination cards from `/settings` and move the same entry points into the owner sidebar sections that match the requested navigation model.

**Architecture:** Keep the change inside the existing Blade navigation surfaces. Add one focused feature test in the current sidebar navigation test file, verify it fails, then make the minimal sidebar and settings-hub edits needed to satisfy the new owner information architecture.

**Tech Stack:** Laravel Blade, PHPUnit feature tests

---

## File Map

- Modify: `tests/Feature/SidebarNavigationVisibilityTest.php`
  - add owner assertions for sidebar placement and removed `/settings` cards
- Modify: `resources/views/layouts/partials/sidebar.blade.php`
  - add owner `Website` and `Staff` links in the requested sections
- Modify: `resources/views/settings/index.blade.php`
  - remove duplicate owner cards for `Website`, `Terminals`, `Staff`, and `POS Terminal`

## Chunk 1: Test First

### Task 1: Add failing owner navigation assertions

**Files:**
- Modify: `tests/Feature/SidebarNavigationVisibilityTest.php`

- [ ] **Step 1: Write the failing test**

Add assertions that the owner experience shows:
- `Website` in the sidebar
- `Staff` in the sidebar

And that `/settings` does not show:
- `Website`
- `Terminals`
- `Staff`
- `POS Terminal`

- [ ] **Step 2: Run the focused test to verify failure**

Run:
```bash
vendor\bin\phpunit --no-coverage tests\Feature\SidebarNavigationVisibilityTest.php
```

Expected:
- fail because the current owner settings hub still renders the removed cards

## Chunk 2: Minimal Blade Changes

### Task 2: Update the owner sidebar

**Files:**
- Modify: `resources/views/layouts/partials/sidebar.blade.php`

- [ ] **Step 1: Add `Staff` under owner `Members`**

- [ ] **Step 2: Add `Website` under owner `Communication`**

- [ ] **Step 3: Keep existing owner feature gating intact**

### Task 3: Remove duplicate owner settings cards

**Files:**
- Modify: `resources/views/settings/index.blade.php`

- [ ] **Step 1: Remove the `Website` card**

- [ ] **Step 2: Remove the `Terminals` card**

- [ ] **Step 3: Remove the `Staff` card**

- [ ] **Step 4: Remove the `POS Terminal` card**

## Chunk 3: Verify

### Task 4: Run focused verification

**Files:**
- Modify: `tests/Feature/SidebarNavigationVisibilityTest.php`

- [ ] **Step 1: Run the focused feature test**

Run:
```bash
vendor\bin\phpunit --no-coverage tests\Feature\SidebarNavigationVisibilityTest.php
```

Expected:
- all tests pass

- [ ] **Step 2: Review the diff**

Run:
```bash
git diff -- tests/Feature/SidebarNavigationVisibilityTest.php resources/views/layouts/partials/sidebar.blade.php resources/views/settings/index.blade.php docs/superpowers/specs/2026-03-14-owner-settings-navigation-design.md docs/superpowers/plans/2026-03-14-owner-settings-navigation-plan.md
```

Expected:
- diff is limited to the requested owner navigation change
