# React Admin Add-ons Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Render `/admin/addons` as a React page matching the supplied add-ons mockups while preserving the existing Laravel settings save route and field names.

**Architecture:** Laravel keeps authorization, config resolution, validation, and persistence. A Vite React entry mounts into the existing Blade view, reads a JSON payload, manages local edits, and submits the existing `PUT /admin/addons` form contract.

**Tech Stack:** Laravel Blade, PHP feature tests, Vite, React 19, lucide-react, scoped CSS.

---

### Task 1: Add Failing Tests

**Files:**
- Modify: `tests/Feature/AdminPackageAddonConfigTest.php`

**Step 1: Write the failing test**

Update `test_software_admin_addons_page_shows_recurring_package_addon_price_fields` so it asserts the add-ons page includes:

- `id="admin-addons-root"`
- `id="admin-addons-props"`
- `data-admin-addons-entry="resources/js/admin-addons/index.jsx"`
- `"title":"Package Add-ons"`
- existing field names such as `extra_kiosk_stripe_price_id` and `branded_app_unit_amount_pence`

Add a new source-level test that reads `resources/js/admin-addons/index.jsx` and `resources/css/admin-addons.css`, asserting they contain key component/style names such as `AdminAddonsPage`, `AddonsTable`, `AddonSideRail`, `adm-addons-table`, and `html.dark .admin-addons-react`.

**Step 2: Run tests to verify failure**

Run: `php artisan test tests/Feature/AdminPackageAddonConfigTest.php --filter=addons_page`

Expected: FAIL because the React mount and source files do not exist yet.

### Task 2: Bootstrap Blade Payload and React Entry

**Files:**
- Modify: `app/Http/Controllers/Admin/AdminPackageAddonController.php`
- Modify: `resources/views/admin/addons/index.blade.php`
- Modify: `resources/js/app.js`
- Create: `resources/js/admin-addons/index.jsx`
- Create: `resources/css/admin-addons.css`

**Step 1: Implement minimal payload**

Add `adminAddonsPayload` to the controller response with `meta`, `routes`, `csrfToken`, and `addons`. Keep the existing `addons` variable temporarily if tests or fallback markup need it.

**Step 2: Replace Blade content with React host**

Render `admin-addons-root`, the JSON script `admin-addons-props`, and a noscript fallback. Keep `@vite('resources/js/admin-addons/index.jsx')` in the scripts stack.

**Step 3: Mount React from app bundle**

Add `initAdminAddons()` to `resources/js/app.js` so the page also mounts when loaded through the shared app bundle.

**Step 4: Implement minimal React and CSS**

Create `mountAdminAddons()`, `AdminAddonsPage`, and a small scoped CSS file that renders the title and a basic form with existing field names.

**Step 5: Run tests**

Run: `php artisan test tests/Feature/AdminPackageAddonConfigTest.php --filter=addons_page`

Expected: PASS for the updated page bootstrap/source tests.

### Task 3: Build Mockup UI and Preserve Settings Save

**Files:**
- Modify: `resources/js/admin-addons/index.jsx`
- Modify: `resources/css/admin-addons.css`

**Step 1: Expand React components**

Add metric cards, header actions, add-ons table, side rail panels, toast notices, and sticky save bar. Keep state local and deterministic.

**Step 2: Wire existing save contract**

Use a real form submission to `routes.update` with `_method=PUT`, `_token`, and all existing Stripe Price ID and unit amount fields. Editing price or Stripe ID in React updates the hidden form values.

**Step 3: Run targeted tests**

Run: `php artisan test tests/Feature/AdminPackageAddonConfigTest.php --filter=addons_page`

Expected: PASS.

### Task 4: Build and Browser Verify

**Files:**
- No production files unless verification reveals defects.

**Step 1: Run backend and frontend checks**

Run:

```bash
php artisan test tests/Feature/AdminPackageAddonConfigTest.php --filter=addons_page
npm run build
```

Expected: both exit 0.

**Step 2: Browser verify**

Open `/admin/addons` in the in-app browser, capture light and dark desktop views, and fix visible layout defects such as overflow, unreadable text, blank icons, or controls overlapping.
