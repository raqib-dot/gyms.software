# React Admin Dashboard Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Render `/dashboard` for software admins with a React dashboard that matches the provided mockups while staying inside the existing Laravel shell.

**Architecture:** Laravel remains responsible for auth, route protection, sidebar/topbar layout, and data bootstrapping. A Vite React entry mounts into `resources/views/dashboard/admin.blade.php` and renders dashboard components from a JSON payload created by `DashboardController::softwareAdminDashboard()`.

**Tech Stack:** Laravel Blade, PHP feature tests, Vite, React 19, Recharts, Tailwind/CSS.

---

### Task 1: Add the Failing Feature Test

**Files:**
- Create: `tests/Feature/AdminDashboardReactTest.php`

**Step 1: Write the failing test**

Assert that a software admin visiting `route('dashboard')` sees:

- `admin-dashboard-root`
- `admin-dashboard-props`
- `resources/js/admin-dashboard/index.jsx`
- a gym route URL such as `route('admin.gyms.index')`
- a seeded gym name in the JSON payload

**Step 2: Run the test to verify it fails**

Run: `php artisan test tests/Feature/AdminDashboardReactTest.php`

Expected: FAIL because the Blade view does not yet include the React root or entry.

### Task 2: Bootstrap the React Entry

**Files:**
- Modify: `vite.config.js`
- Modify: `resources/views/dashboard/admin.blade.php`
- Create: `resources/js/admin-dashboard/index.jsx`
- Create: `resources/js/admin-dashboard/AdminDashboard.jsx`
- Create: `resources/js/admin-dashboard/adminDashboardData.js`

**Step 1: Implement minimal mounting**

Add `resources/js/admin-dashboard/index.jsx` to Vite inputs. Replace the dashboard Blade body with a root element and JSON payload script. Mount React from the entry and render a minimal dashboard heading from payload data.

**Step 2: Run the feature test**

Run: `php artisan test tests/Feature/AdminDashboardReactTest.php`

Expected: PASS.

### Task 3: Build the Mockup Dashboard Components

**Files:**
- Modify: `resources/js/admin-dashboard/AdminDashboard.jsx`
- Modify: `resources/js/admin-dashboard/adminDashboardData.js`
- Create: `resources/css/admin-dashboard.css`
- Modify: `resources/css/app.css`

**Step 1: Add focused tests if data formatting becomes conditional**

If helper logic formats money, percentages, statuses, or initials, cover those helpers with a small JS test before implementation.

**Step 2: Implement components**

Create metric cards, growth chart, registered gyms table, health card, billing card, activity feed, top gyms card, support tickets card, and quick actions. Keep component data local and deterministic, mixing real Laravel counts with derived demo values where backend aggregates do not yet exist.

**Step 3: Wire styles**

Import admin dashboard CSS through `resources/css/app.css`. Scope selectors under `.admin-dashboard-react` so the styles do not leak into older Blade pages.

### Task 4: Verify Build and Browser Rendering

**Files:**
- No production files unless verification reveals layout defects.

**Step 1: Run backend and frontend checks**

Run:

```bash
php artisan test tests/Feature/AdminDashboardReactTest.php
npm run build
```

Expected: both exit 0.

**Step 2: Browser verify**

Start the Laravel/Vite environment already used by this project, open `/dashboard` as a software admin, and capture desktop screenshots in light and dark mode. Fix obvious overflow, blank chart, or unreadable text issues.

### Task 5: Commit the React Dashboard

**Files:**
- Stage all files changed for this feature.

**Step 1: Review diff**

Run: `git diff --stat`

**Step 2: Commit**

Run:

```bash
git add docs/plans/2026-05-23-react-admin-dashboard-design.md docs/plans/2026-05-23-react-admin-dashboard.md tests/Feature/AdminDashboardReactTest.php vite.config.js resources/views/dashboard/admin.blade.php resources/js/admin-dashboard resources/css/app.css resources/css/admin-dashboard.css
git commit -m "Add React admin dashboard shell"
```
