# React Reach Automations Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Replace software-admin and gym-owner Reach Automations pages with a shared React implementation matching the supplied light/dark mockups.

**Architecture:** Laravel controllers remain responsible for authorization, persistence, and normalized JSON payloads. Blade views become mount shells only. React owns the full page UI, local filtering, workflow edits, and hidden-form submission to the existing update routes.

**Tech Stack:** Laravel Blade/controllers, React 19, Vite, lucide-react, scoped CSS, PHPUnit feature/source tests.

---

### Task 1: Add Failing Page Shell Tests

**Files:**
- Create: `tests/Feature/ReachAutomationsReactPageTest.php`

**Step 1: Write failing tests**

Assert the admin page includes `admin-reach-automations-root`, `reach-automations-props`, the React entry marker, and admin payload strings.

Assert the owner page includes the same React root/props, owner scope strings, owner automation rows, and update/template routes.

**Step 2: Run tests to verify failure**

Run: `php artisan test tests/Feature/ReachAutomationsReactPageTest.php`

Expected: FAIL because the current views still render Blade tables and no React mount exists.

### Task 2: Add Failing Source Test

**Files:**
- Create: `tests/Unit/ReachAutomationsReactSourceTest.php`

**Step 1: Write failing source assertions**

Require `resources/js/reach-automations/index.jsx`, `resources/css/reach-automations.css`, major component names, mount function, dark styles, and mockup class hooks.

**Step 2: Run test to verify failure**

Run: `php artisan test tests/Unit/ReachAutomationsReactSourceTest.php`

Expected: FAIL because the React/CSS files do not exist yet.

### Task 3: Build Controller Payloads

**Files:**
- Modify: `app/Http/Controllers/Admin/AdminReachAutomationController.php`
- Modify: `app/Http/Controllers/Reach/AutomationController.php`

**Step 1: Add normalized payload methods**

For each controller, build `reachAutomationsPayload` with `scope`, `routes`, `csrfToken`, `metrics`, `tabs`, `workflows`, `templates`, `recentActivity`, `pagination`, and `flash`.

**Step 2: Preserve existing persistence**

Keep `update()` methods accepting the current field names.

**Step 3: Run feature tests**

Run: `php artisan test tests/Feature/ReachAutomationsReactPageTest.php`

Expected: still FAIL until views are replaced.

### Task 4: Replace Blade Views With Mount Shells

**Files:**
- Modify: `resources/views/admin/reach/automations/index.blade.php`
- Modify: `resources/views/reach/automations/index.blade.php`

**Step 1: Replace content**

Each view pushes `@vite('resources/js/reach-automations/index.jsx')`, renders `#reach-automations-root`, and writes the JSON payload into `#reach-automations-props`.

**Step 2: Run feature tests**

Run: `php artisan test tests/Feature/ReachAutomationsReactPageTest.php`

Expected: PASS for shell/payload tests once controller payloads are present.

### Task 5: Implement React Page

**Files:**
- Create: `resources/js/reach-automations/index.jsx`
- Modify: `resources/js/app.js`
- Modify: `vite.config.js`

**Step 1: Create React entry**

Implement `mountReachAutomations`, payload parsing, `ReachAutomationsPage`, metric cards, tabs, toolbar, workflows table, recent activity, hidden save form, and notice behavior.

**Step 2: Wire Vite/app bootstrap**

Add the entry to Vite inputs and optional lazy mount in `app.js`.

**Step 3: Run source test**

Run: `php artisan test tests/Unit/ReachAutomationsReactSourceTest.php`

Expected: PASS once components and mount hooks exist.

### Task 6: Implement CSS Mockup Parity

**Files:**
- Create: `resources/css/reach-automations.css`

**Step 1: Style light mode**

Add scoped page background, header, metric cards, tabs, table, buttons, badges, pagination, and recent activity matching the light mockup.

**Step 2: Style dark mode**

Add `html.dark` overrides for the same component surface.

**Step 3: Run source/build checks**

Run: `php artisan test tests/Unit/ReachAutomationsReactSourceTest.php`

Expected: PASS.

### Task 7: Final Verification

**Files:**
- Verify all touched files.

**Step 1: Run focused tests**

Run: `php artisan test tests/Feature/ReachAutomationsReactPageTest.php tests/Unit/ReachAutomationsReactSourceTest.php`

Expected: PASS.

**Step 2: Build assets**

Run: `npm run build`

Expected: PASS.

**Step 3: Browser check**

Open the relevant Automations page in the in-app browser and verify light/dark rendering if a local authenticated route is available.
