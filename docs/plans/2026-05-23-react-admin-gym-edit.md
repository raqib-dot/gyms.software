# React Admin Gym Edit Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Replace `/admin/gyms/{gym}/edit` with a React-coded edit page that matches the provided light and dark mockups while preserving existing Laravel update and action routes.

**Architecture:** Laravel will continue to own data loading, validation, saving, provisioning, and redirects. The Blade edit view becomes a minimal React mount plus JSON payload. React renders the full edit form and submits standard HTML forms to existing controller actions.

**Tech Stack:** Laravel Blade/PHP, Vite, React 19, lucide-react, CSS variables with `html.dark`, PHPUnit feature tests, `npm run build`.

---

### Task 1: Add Failing Feature Test For React Edit Page

**Files:**
- Modify: `tests/Feature/AdminGymsReactTest.php`

**Step 1: Write the failing test**

Add a test named `test_edit_gym_page_bootstraps_react_payload` that:

- Creates a software admin.
- Creates a package and a gym named `Premium Fitness`.
- Requests `route('admin.gyms.edit', $gym)`.
- Asserts `id="admin-gym-edit-root"`.
- Asserts `id="admin-gym-edit-props"`.
- Asserts `data-admin-gym-edit-entry="resources/js/admin-gym-edit/index.jsx"`.
- Asserts the payload includes `Premium Fitness`, `hello@premiumfitness.one`, `premiumfitness`, `admin.gyms.update`, and `admin.gyms.destroy` route URLs.
- Asserts the legacy text `x-data="gymPublicLoginRoutingForm` is absent.

**Step 2: Run test to verify it fails**

Run:

```bash
php artisan test tests/Feature/AdminGymsReactTest.php --filter=edit_gym_page_bootstraps_react_payload
```

Expected: FAIL because the Blade view still renders the legacy edit form and no React mount exists.

### Task 2: Build Controller Payload And Blade Mount

**Files:**
- Modify: `app/Http/Controllers/Admin/AdminGymController.php`
- Replace: `resources/views/admin/gyms/edit.blade.php`

**Step 1: Implement payload builder**

Add a private `buildAdminGymEditPayload(...)` method near `buildAdminGymsPayload`. Use data already prepared by `edit()` and keep derived values simple.

The payload must include:

- `csrf`
- `routes`
- `errors`
- `gym`
- `domain`
- `services`
- `linkedGyms`
- `settings`
- `billing`
- `options`

**Step 2: Update `edit()`**

Build `$adminGymEditPayload` from the existing local variables and return `view('admin.gyms.edit', compact('adminGymEditPayload'))`.

**Step 3: Replace Blade content**

Replace the old form with:

```blade
@extends('layouts.app')

@section('title', 'Edit Gym')

@section('content')
    <div id="admin-gym-edit-root" data-admin-gym-edit-entry="resources/js/admin-gym-edit/index.jsx"></div>

    <script type="application/json" id="admin-gym-edit-props">
        @json($adminGymEditPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">Edit Gym</h1>
            <p class="app-page-sub">JavaScript is required to edit gyms from this view.</p>
        </div>
    </noscript>
@endsection
```

**Step 4: Run test**

Run:

```bash
php artisan test tests/Feature/AdminGymsReactTest.php --filter=edit_gym_page_bootstraps_react_payload
```

Expected: PASS once the mount and payload are present.

### Task 3: Add React Edit Page Entry

**Files:**
- Create: `resources/js/admin-gym-edit/index.jsx`
- Modify: `resources/js/app.js`

**Step 1: Create React components**

Implement:

- `AdminGymEditPage`
- `SectionTabs`
- `Panel`
- `Field`
- `ToggleField`
- `BasicInformationPanel`
- `DomainPanel`
- `AccessServicesPanel`
- `AddressPanel`
- `LinkedGymsPanel`
- `SettingsPanel`
- `BillingPanel`
- `DangerBar`

Use real `name` attributes matching the existing update route:

- `name`, `email`, `phone`, `website`, `description`
- `subdomain`, `custom_domain`
- `address_line_1`, `address_line_2`, `city`, `postcode`, `country`, `tenant_database`
- `linked_gym_ids[]`, `share_dataset`
- `timezone`, `currency`, `member_import_enabled`, `is_active`
- `gym_package_id`, `gym_network_package_id`, `subscription_status`, `trial_ends_at`

**Step 2: Add app mount**

In `resources/js/app.js`, add `initAdminGymEdit()` that imports `./admin-gym-edit/index.jsx` when `admin-gym-edit-root` exists.

**Step 3: Run targeted test**

Run:

```bash
php artisan test tests/Feature/AdminGymsReactTest.php
```

Expected: PASS.

### Task 4: Add Mockup-Parity CSS

**Files:**
- Create: `resources/css/admin-gym-edit.css`
- Modify: `resources/js/admin-gym-edit/index.jsx`

**Step 1: Import CSS from React entry**

Add:

```js
import '../../css/admin-gym-edit.css';
```

**Step 2: Style page**

Use CSS variables for:

- Light background, text, panel, borders, muted copy, blue, green, red.
- Dark background and card colors matching the dark mockup.

Use responsive grids:

- Main card grid: three columns on wide screens.
- Billing and action bar full width.
- Collapse to two columns, then one column on smaller screens.

Use lucide icons for tabs, headers, buttons, copy action, delete, and save.

**Step 3: Run build**

Run:

```bash
npm run build
```

Expected: Vite build exits 0.

### Task 5: Visual And Interaction Verification

**Files:**
- No code changes expected unless verification exposes an issue.

**Step 1: Start app server if needed**

Use the existing project dev workflow. If a server is already running, reuse it.

**Step 2: Browser verify**

Open a seeded or existing `/admin/gyms/{gym}/edit` page in light and dark mode.

Check:

- Page uses React mount.
- Cards match the provided light/dark layouts.
- Text does not overlap at desktop and mobile widths.
- Save form includes expected field names.
- Delete/cancel/back/view actions point to expected routes.

**Step 3: Final verification**

Run:

```bash
php artisan test tests/Feature/AdminGymsReactTest.php
npm run build
```

Expected: both commands exit 0.
