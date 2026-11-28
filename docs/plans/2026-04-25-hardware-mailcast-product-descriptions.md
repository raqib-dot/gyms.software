# Hardware Mailcast Product Descriptions Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Add Mailcast-powered rich product descriptions for hardware products.

**Architecture:** Add `description_html` and `description_editor_state_json` to `shop_products`. Admin product cards link to a dedicated editor page that uses the existing Mailcast editor partial. Owner hardware cards stay uniform and open a details modal rendered from admin-synced HTML.

**Tech Stack:** Laravel, Blade, Mailcast editor embed, PHPUnit feature tests.

---

### Task 1: Tests

**Files:**
- Modify: `tests/Feature/Admin/AdminShopHardwareTest.php`
- Modify: `tests/Feature/Addons/ShopAddonAccessTest.php`

**Steps:**
1. Add failing tests for saving rich description HTML/editor state.
2. Add failing tests for admin card editor links and owner details modal rendering.
3. Add failing tests for client-node catalog hydration of `description_html`.

### Task 2: Data Model And API

**Files:**
- Create: `database/migrations/2026_04_25_120000_add_rich_descriptions_to_shop_products_table.php`
- Modify: `app/Models/ShopProduct.php`
- Modify: `app/Http/Controllers/Admin/AdminShopHardwareController.php`
- Modify: `app/Services/HardwareCatalogService.php`
- Modify: `app/Http/Controllers/Internal/ClusterController.php`
- Modify: `app/Services/HardwareOrderService.php`

**Steps:**
1. Add nullable rich HTML and editor JSON columns.
2. Cast editor JSON to array and allow mass assignment.
3. Add admin routes/controller actions to edit and save product details.
4. Include rich HTML in internal catalog serialization/hydration and order snapshots.

### Task 3: Views

**Files:**
- Create: `resources/views/admin/shop/hardware/description.blade.php`
- Modify: `resources/views/admin/shop/hardware/_product-card.blade.php`
- Modify: `resources/views/reach/templates/partials/mailcast-script.blade.php`
- Modify: `resources/views/addons/hardware.blade.php`
- Modify: `resources/views/addons/partials/hardware-product-card.blade.php`
- Modify: `routes/web.php`

**Steps:**
1. Add the admin Mailcast editor page.
2. Link admin product cards to the editor page.
3. Let the shared Mailcast script be optional for product details fallback saves.
4. Add a hardware product details modal and uniform card button.

### Task 4: Verification

**Commands:**
- `php artisan test tests/Feature/Admin/AdminShopHardwareTest.php tests/Feature/Addons/ShopAddonAccessTest.php tests/Feature/Addons/HardwareCartTest.php`
- `npm run build`
- `git diff --check`
