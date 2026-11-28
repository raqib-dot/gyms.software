# Awaiting Onboarding Dashboard Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Rebuild the software-admin Awaiting Onboarding page as a light/dark React dashboard matching the provided mockups.

**Architecture:** Keep Laravel in charge of queue membership, filtering, pagination, and URLs, then pass a structured JSON payload into a page-local React app. Use page-local CSS variables and `data-theme` to match both mockups without disturbing other admin pages.

**Tech Stack:** Laravel Blade/controllers, PHP feature/unit tests, React 19, Vite, lucide-react, CSS.

---

### Task 1: Add React Bootstrap Tests

**Files:**
- Modify: `tests/Feature/AdminGymsReactTest.php`
- Create: `tests/Unit/AdminAwaitingOnboardingReactSourceTest.php`

**Step 1: Write the failing tests**

Add a feature test that creates an approved gym owner awaiting onboarding and asserts:

- `id="admin-awaiting-onboarding-root"` is rendered.
- `id="admin-awaiting-onboarding-props"` is rendered.
- `data-admin-awaiting-onboarding-entry="resources/js/admin-awaiting-onboarding/index.jsx"` is rendered.
- The JSON payload includes `metrics`, `checklistHealth`, `attentionItems`, `table.rows`, and the gym/owner names.
- The legacy Blade table class is not rendered.

Add a unit/source test that reads `resources/js/admin-awaiting-onboarding/index.jsx` and `resources/css/admin-awaiting-onboarding.css`, asserting they contain `data-theme`, `theme:changed`, `gym-software-theme`, `[data-theme="light"]`, and `[data-theme="dark"]`.

**Step 2: Run tests to verify failure**

Run:

```bash
php artisan test tests/Feature/AdminGymsReactTest.php --filter=awaiting_onboarding
php artisan test tests/Unit/AdminAwaitingOnboardingReactSourceTest.php
```

Expected: fail because the React root/source files do not exist yet.

### Task 2: Build Controller Payload

**Files:**
- Modify: `app/Http/Controllers/Admin/AdminGymController.php`
- Modify: `resources/views/admin/gyms/awaiting-onboarding.blade.php`

**Step 1: Implement the minimal payload**

Update `awaitingOnboarding()` to accept `per_page`, retain search, paginate with query strings, and build `$adminAwaitingOnboardingPayload`.

Replace the Blade table with:

```blade
<div
    id="admin-awaiting-onboarding-root"
    data-admin-awaiting-onboarding-entry="resources/js/admin-awaiting-onboarding/index.jsx"
></div>

<script type="application/json" id="admin-awaiting-onboarding-props">
    @json($adminAwaitingOnboardingPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
</script>
```

**Step 2: Add helper methods**

Add helpers for:

- `buildAdminAwaitingOnboardingPayload`
- row formatting
- onboarding progress steps
- metrics and sparklines
- checklist health
- close-to-completion
- attention items
- common blockers
- funnel
- recent activity
- pagination URLs

**Step 3: Run tests**

Run:

```bash
php artisan test tests/Feature/AdminGymsReactTest.php --filter=awaiting_onboarding
```

Expected: feature test passes once the payload and Blade root are present.

### Task 3: Build React Page

**Files:**
- Create: `resources/js/admin-awaiting-onboarding/index.jsx`
- Modify: `resources/js/app.js`

**Step 1: Implement React components**

Create compact components for:

- `PageHeader`
- `MetricCard`
- `FiltersBar`
- `GymsTable`
- `ChecklistHealth`
- `NextUp`
- `AttentionPanel`
- `QuickActions`
- `RecentActivity`
- `OnboardingFunnel`
- `CommonBlockers`

Use lucide icons for controls and status markers.

**Step 2: Wire mount function**

Export `mountAdminAwaitingOnboarding(mountNode)` and dynamically import it from `resources/js/app.js` when `admin-awaiting-onboarding-root` exists.

**Step 3: Run tests**

Run:

```bash
php artisan test tests/Unit/AdminAwaitingOnboardingReactSourceTest.php
```

Expected: source test passes.

### Task 4: Match Light And Dark Mockups

**Files:**
- Create: `resources/css/admin-awaiting-onboarding.css`

**Step 1: Add page-local shell overrides**

Scope styles through `body:has(#admin-awaiting-onboarding-root)` and `.admin-awaiting-onboarding-react[data-theme="..."]`.

**Step 2: Add responsive layout CSS**

Implement:

- Desktop dashboard grid: main content plus right rail.
- Scrollable dense table with stable columns.
- KPI cards and lower analytics panels.
- Mobile stacking with no text overflow.

**Step 3: Run build**

Run:

```bash
npm run build
```

Expected: Vite build exits 0.

### Task 5: Browser Verification

**Files:**
- No source edits expected unless visual issues are found.

**Step 1: Start or reuse local server**

Use the existing Laravel dev server at `http://127.0.0.1:8000` if active.

**Step 2: Verify page in browser**

Open `/admin/gyms/awaiting-onboarding`, inspect light and dark modes, and capture screenshots for desktop and mobile. Check:

- Page is not blank.
- Sidebar and topbar remain aligned.
- Main layout matches the mockup structure.
- Dark and light mode both apply.
- Table text and controls do not overlap.
- Row action links point to the expected admin routes.

**Step 3: Run final targeted tests**

Run:

```bash
php artisan test tests/Feature/AdminGymsReactTest.php --filter=awaiting_onboarding
php artisan test tests/Feature/AdminGymServerAssignmentAwaitingApprovalTest.php
php artisan test tests/Unit/AdminAwaitingOnboardingReactSourceTest.php
npm run build
```

Expected: all commands exit 0.
