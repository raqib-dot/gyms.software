# Hardware Cart Orders Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Build a functional `/hardware` cart that creates admin-node hardware orders and shows gym owner order history pulled from the admin node.

**Architecture:** The admin node is the source of truth for hardware products, orders, and order history. Client gym nodes submit orders and fetch history through signed internal API calls, while admin nodes read/write locally. The owner UI uses server-rendered Blade plus small progressive JavaScript for cart ergonomics.

**Tech Stack:** Laravel, Blade, Eloquent models/migrations, PHPUnit feature tests, signed internal cluster requests through `ServerConnector`.

---

### Task 1: Central Order Schema And Models

**Files:**
- Create: `database/migrations/2026_04_25_000000_create_shop_orders_tables.php`
- Create: `app/Models/ShopOrder.php`
- Create: `app/Models/ShopOrderItem.php`
- Modify: `app/Models/Gym.php`
- Modify: `app/Models/User.php`
- Modify: `app/Models/ShopProduct.php`
- Test: `tests/Feature/Addons/HardwareCartTest.php`

**Steps:**
1. Write a failing feature test that posts a cart to `/hardware/orders` and expects a `shop_orders` row plus item snapshots.
2. Run the test and verify it fails because the route/schema/model do not exist.
3. Add `shop_orders` and `shop_order_items` with central admin-node identity fields: gym id/uuid/name, owner id/uuid/name/email, currency, subtotal, status, customer/admin notes.
4. Add Eloquent models and relationships.
5. Run the feature test and keep it red until the submit flow exists.

### Task 2: Order Service And Internal API

**Files:**
- Create: `app/Services/HardwareOrderService.php`
- Modify: `app/Http/Controllers/Internal/ClusterController.php`
- Modify: `routes/internal.php`
- Test: `tests/Feature/Addons/HardwareCartTest.php`

**Steps:**
1. Write tests for client-node submission using `ServerConnector::toAdmin()` and for order-history fetch from admin.
2. Add service methods to create local admin-node orders, submit remote orders, and load owner history.
3. Add internal routes: `POST /api/internal/shop/hardware/orders` and `GET /api/internal/shop/hardware/orders`.
4. Add serializers for order history and order creation responses.
5. Run the targeted tests.

### Task 3: Owner Cart Routes And UI

**Files:**
- Modify: `app/Http/Controllers/Addons/HardwareController.php`
- Modify: `routes/web.php`
- Modify: `resources/views/addons/hardware.blade.php`
- Modify: `resources/views/addons/partials/hardware-product-card.blade.php`
- Test: `tests/Feature/Addons/HardwareCartTest.php`

**Steps:**
1. Write tests that `/hardware` renders add-to-cart controls and owner order history.
2. Add `POST /hardware/orders` under the existing owner middleware.
3. Render product cards with cart buttons and a sticky cart panel.
4. Add JavaScript to manage quantities in the browser, serialize cart lines into hidden inputs, and submit to Laravel.
5. Render order history from admin-node data.
6. Run hardware cart and existing shop access tests.

### Task 4: Admin Order Processing

**Files:**
- Modify: `app/Http/Controllers/Admin/AdminShopOrderController.php`
- Modify: `resources/views/admin/shop/orders/index.blade.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/Admin/AdminShopOrderTest.php`

**Steps:**
1. Write a failing admin test for viewing orders and updating status/admin notes.
2. Load orders with items at `/admin/shop/orders`.
3. Add `PUT /admin/shop/orders/{shopOrder}` to update status and admin notes.
4. Replace the placeholder view with order list/detail rows and processing controls.
5. Run admin order tests.

### Task 5: Verification

**Files:**
- All touched files.

**Steps:**
1. Run targeted feature tests:
   - `.\vendor\bin\phpunit.bat tests\Feature\Addons\HardwareCartTest.php --no-coverage`
   - `.\vendor\bin\phpunit.bat tests\Feature\Addons\ShopAddonAccessTest.php --no-coverage`
   - `.\vendor\bin\phpunit.bat tests\Feature\Admin\AdminShopOrderTest.php --no-coverage`
   - `.\vendor\bin\phpunit.bat tests\Feature\Admin\AdminShopHardwareTest.php --no-coverage`
2. Run PHP syntax checks on changed PHP files.
3. Run route checks for `/hardware`, `/hardware/orders`, `/admin/shop/orders`, and internal shop order endpoints.
4. Run `git diff --check`.
