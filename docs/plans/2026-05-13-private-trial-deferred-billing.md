# Private Trial Deferred Billing Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Allow software admins to pick an existing Gyms Software package for a gym, grant access immediately, defer first billing by six months, and let Stripe generate monthly invoices after that. If a saved card exists, Stripe should charge automatically; otherwise Stripe should issue an invoice due in seven days.

**Architecture:** Add a small Laravel service that owns deferred platform subscription setup. The admin gym billing UI calls the service through a dedicated route/action. The service validates the existing package, resolves or creates the Stripe customer, chooses automatic vs manual collection from stored payment method availability, creates or updates the Stripe subscription with a deferred `trial_end`, then persists the gym package and billing audit state.

**Tech Stack:** Laravel/PHP, Stripe PHP SDK, Eloquent JSON settings, Blade admin UI, PHPUnit feature tests with Mockery Stripe aliases.

---

### Task 1: Service Contract And Automatic Collection Test

**Files:**
- Add: `app/Services/PrivateTrialDeferredBillingService.php`
- Add: `tests/Feature/AdminPrivateTrialDeferredBillingTest.php`

**Step 1: Write the failing test**

Create a software admin, a gym, its owner, and an existing active monthly `GymPackage` with `stripe_price_id`. Store:

- `gyms.stripe_customer_id = cus_private_trial_card`
- `users.stripe_payment_method_id = pm_private_trial_card`

Mock:

- `StripeBillingConfigService::resolveConfig()` with billing enabled and a secret.
- `Stripe\PaymentMethod::retrieve()` and `Stripe\PaymentMethod::update()` if the implementation prepares the payment method.
- `Stripe\Subscription::create()` to assert the payload contains:
  - `customer = cus_private_trial_card`
  - `default_payment_method = pm_private_trial_card`
  - `collection_method = charge_automatically`
  - no `days_until_due`
  - `trial_end` equal to the submitted/default six month billing start timestamp
  - first item price equal to the selected package `stripe_price_id`

Call the new service method directly:

```php
$service->grant($gym, $package, now()->addMonthsNoOverflow(6), $admin);
```

Assert the gym is updated with `gym_package_id`, `subscription_status = trial`, `trial_ends_at`, `subscription_ends_at`, `stripe_subscription_id`, and `settings.billing.private_trial.collection_method = charge_automatically`.

**Step 2: Run the test to verify it fails**

Run: `php artisan test --filter=AdminPrivateTrialDeferredBillingTest`

Expected: FAIL because the service does not exist.

**Step 3: Implement the minimal service**

Create `PrivateTrialDeferredBillingService` with:

- `grant(Gym $gym, GymPackage $package, CarbonInterface $billingStartsAt, User $admin, int $invoiceDueDays = 7): array`
- validation for future billing date and non-empty `stripe_price_id`
- Stripe config resolution via `StripeBillingConfigService`
- stored payment method resolution from owner `stripe_payment_method_id`, then `settings.onboarding.initial_payment.payment_method_id`
- existing customer reuse from `gyms.stripe_customer_id`
- `StripeSubscription::create()` for gyms without a subscription
- local gym update and `settings.billing.private_trial` audit snapshot
- `GymBillingSyncService::syncToAdmin($gym->fresh())`

**Step 4: Run the test to verify it passes**

Run: `php artisan test --filter=AdminPrivateTrialDeferredBillingTest`

Expected: PASS.

### Task 2: Manual Invoice Path Without Card

**Files:**
- Modify: `tests/Feature/AdminPrivateTrialDeferredBillingTest.php`
- Modify: `app/Services/PrivateTrialDeferredBillingService.php`

**Step 1: Write the failing test**

Create a gym without `stripe_customer_id` and without owner/local payment method details. Mock `Stripe\Customer::create()` and assert it receives gym email/name metadata. Mock `Stripe\Subscription::create()` and assert the payload contains:

- `customer = cus_private_trial_invoice`
- `collection_method = send_invoice`
- `days_until_due = 7`
- no `default_payment_method`
- `trial_end` set to six months ahead
- selected package price

Assert the persisted audit snapshot records `collection_method = send_invoice` and `invoice_due_days = 7`.

**Step 2: Run the test to verify it fails**

Run: `php artisan test --filter=AdminPrivateTrialDeferredBillingTest`

Expected: FAIL until the service can create a customer and build a manual invoice subscription.

**Step 3: Implement manual invoice support**

Extend the service to:

- create a Stripe customer when none exists
- use `send_invoice` and `days_until_due` when no payment method is found
- avoid payment method preparation in manual invoice mode
- persist the created `stripe_customer_id`

**Step 4: Run the test to verify it passes**

Run: `php artisan test --filter=AdminPrivateTrialDeferredBillingTest`

Expected: PASS.

### Task 3: Existing Subscription Update Path

**Files:**
- Modify: `tests/Feature/AdminPrivateTrialDeferredBillingTest.php`
- Modify: `app/Services/PrivateTrialDeferredBillingService.php`

**Step 1: Write the failing test**

Create a gym with `stripe_subscription_id = sub_existing_private_trial`. Mock `Stripe\Subscription::retrieve()` with expanded `items`, returning a base item id. Mock `Stripe\Subscription::update()` and assert the payload:

- updates the base item price to the selected package price
- sets `cancel_at_period_end = false`
- sets `trial_end` to the deferred billing start timestamp
- sets `proration_behavior = none`
- sets the correct collection method and invoice due behavior

Assert the local package, trial dates, and audit snapshot update.

**Step 2: Run the test to verify it fails**

Run: `php artisan test --filter=AdminPrivateTrialDeferredBillingTest`

Expected: FAIL until update support exists.

**Step 3: Implement subscription update support**

Add a private `createOrUpdateSubscription()` branch:

- retrieve existing subscription with `expand => ['items']`
- resolve the base subscription item id from the first item or matching package metadata
- update price, collection method, due behavior, trial end, and metadata
- clear cancellation fields

**Step 4: Run the test to verify it passes**

Run: `php artisan test --filter=AdminPrivateTrialDeferredBillingTest`

Expected: PASS.

### Task 4: Admin Route, Controller Action, And UI

**Files:**
- Modify: `routes/web.php`
- Modify: `app/Http/Controllers/Admin/AdminGymController.php`
- Modify: `resources/views/admin/gyms/edit.blade.php`
- Modify: `resources/views/admin/gyms/show.blade.php`
- Modify: `tests/Feature/AdminPrivateTrialDeferredBillingTest.php`

**Step 1: Write failing feature tests**

Add tests that assert:

- the admin gym edit page shows a private trial/deferred billing panel
- posting to `admin.gyms.private-trial-billing.store` calls the service and redirects back with success
- non-admin users cannot post to the route
- invalid packages or past billing dates return validation errors

**Step 2: Add the route**

In the admin gyms route group add:

```php
Route::post('/{gym}/private-trial-billing', [AdminGymController::class, 'storePrivateTrialBilling'])
    ->name('private-trial-billing.store');
```

Place it with the other gym-specific POST actions before the edit/update routes.

**Step 3: Add the controller action**

Add `storePrivateTrialBilling()` to `AdminGymController`:

- call `authorizeAdmin($request)`
- validate `package_id` and optional `billing_starts_at`
- default `billing_starts_at` to `now()->addMonthsNoOverflow(6)`
- resolve an active existing `GymPackage`
- call `PrivateTrialDeferredBillingService::grant(...)`
- redirect back with success/error flash

Pass a default private trial billing date to the edit view.

**Step 4: Add the admin UI**

In the `Subscription & Billing` section of `resources/views/admin/gyms/edit.blade.php`, add a compact panel that:

- selects an existing package
- shows/edits the billing start date defaulted six months ahead
- states the generated invoices are due in seven days when no saved card exists
- posts to the new route
- displays the current `settings.billing.private_trial` snapshot if present

In `resources/views/admin/gyms/show.blade.php`, add a billing summary line for private trial/deferred billing when the snapshot exists.

**Step 5: Run the feature tests**

Run: `php artisan test --filter=AdminPrivateTrialDeferredBillingTest`

Expected: PASS.

### Task 5: Regression Verification

**Files:**
- Existing billing and onboarding tests.

**Step 1: Run focused package billing tests**

Run:

```bash
php artisan test --filter=AdminPrivateTrialDeferredBillingTest
php artisan test tests/Feature/OwnerOnboardingStripeSubscriptionProvisioningTest.php tests/Feature/TrialPlanFlowTest.php
```

Expected: PASS.

**Step 2: Review changed files**

Run:

```bash
git diff --check
git status --short
```

Expected: no whitespace errors; only intended files changed.

**Step 3: Commit implementation**

Commit with:

```bash
git add app/Services/PrivateTrialDeferredBillingService.php app/Http/Controllers/Admin/AdminGymController.php routes/web.php resources/views/admin/gyms/edit.blade.php resources/views/admin/gyms/show.blade.php tests/Feature/AdminPrivateTrialDeferredBillingTest.php
git commit -m "Add private trial deferred billing"
```
