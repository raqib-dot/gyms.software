# Recurring Package Add-ons Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Add recurring monthly add-ons for extra kiosks, POS on Basic/Starter, advanced kiosk access methods, and branded Android + iOS apps while keeping billing tied to the gym's existing package subscription.

**Architecture:** Keep package JSON as the source of included entitlements, then layer active gym add-ons on top when resolving effective limits and features. Store add-ons in a generic `gym_package_addons` table and create/update Stripe subscription items on the same subscription as the main package. Reuse the existing Stripe billing and SMS add-on patterns instead of introducing a separate billing system.

**Tech Stack:** Laravel, Eloquent, Stripe PHP SDK, Blade/Tailwind, PHPUnit, Laravel Pint.

---

### Task 1: Add Package Add-on Storage

**Files:**
- Create: `database/migrations/2026_05_08_000000_create_gym_package_addons_table.php`
- Create: `app/Models/GymPackageAddon.php`
- Modify: `app/Models/Gym.php`
- Test: `tests/Feature/PackageAddonStorageTest.php`

**Step 1: Write the failing storage test**

Create a test that proves a gym can resolve active add-on quantity by key:

```php
public function test_gym_resolves_active_package_addon_quantity(): void
{
    $gym = Gym::factory()->create();

    GymPackageAddon::query()->create([
        'gym_id' => $gym->id,
        'key' => 'extra_kiosk',
        'status' => 'active',
        'quantity' => 3,
        'unit_amount_pence' => 2900,
        'currency' => 'GBP',
        'stripe_price_id' => 'price_extra_kiosk',
        'stripe_subscription_item_id' => 'si_extra_kiosk',
    ]);

    $this->assertSame(3, $gym->fresh()->packageAddonQuantity('extra_kiosk'));
    $this->assertTrue($gym->fresh()->hasActivePackageAddon('extra_kiosk'));
}
```

Run: `vendor\bin\phpunit --no-coverage tests\Feature\PackageAddonStorageTest.php`

Expected: FAIL because `GymPackageAddon` and helper methods do not exist.

**Step 2: Create the migration**

Create `gym_package_addons` with:

- `id`
- `gym_id` unsigned big integer, indexed
- `key` string, 80
- `status` string, 40, default `inactive`
- `quantity` unsigned integer, default 1
- `unit_amount_pence` unsigned integer, default 0
- `currency` char 3, default `GBP`
- `stripe_price_id` nullable string
- `stripe_subscription_item_id` nullable string
- `last_error` nullable text
- `metadata` nullable json
- `activated_at` nullable timestamp
- `cancelled_at` nullable timestamp
- timestamps
- unique index on `gym_id`, `key`

**Step 3: Create the model**

`GymPackageAddon` should:

- use `HasFactory` and `BelongsToGym`
- set fillable fields from the migration
- cast `metadata` to array and timestamps to datetime
- disable tenant dataset scoping with `useTenantDatasetScope(): false`, matching shared billing rows
- expose `isActive(): bool`

**Step 4: Add Gym helpers**

Add:

```php
public function packageAddons(): HasMany
public function activePackageAddon(string $key): ?GymPackageAddon
public function hasActivePackageAddon(string $key): bool
public function packageAddonQuantity(string $key): int
```

Only `status === active` and `quantity > 0` should count.

**Step 5: Run the test**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\PackageAddonStorageTest.php`

Expected: PASS.

**Step 6: Commit**

```bash
git add database/migrations/2026_05_08_000000_create_gym_package_addons_table.php app/Models/GymPackageAddon.php app/Models/Gym.php tests/Feature/PackageAddonStorageTest.php
git commit -m "feat: add package addon storage"
```

### Task 2: Add Add-on Configuration

**Files:**
- Create: `app/Services/PackageAddonConfigService.php`
- Modify: `app/Http/Controllers/Admin/AdminBillingController.php`
- Modify: `resources/views/admin/billing/index.blade.php`
- Modify: `routes/internal.php`
- Modify: `app/Http/Controllers/Internal/ClusterController.php`
- Test: `tests/Feature/AdminPackageAddonConfigTest.php`

**Step 1: Write failing admin config tests**

Test that software admin billing settings save:

- `services.package_addons.extra_kiosk.stripe_price_id`
- `services.package_addons.extra_kiosk.unit_amount_pence`
- `services.package_addons.pos.stripe_price_id`
- `services.package_addons.pos.unit_amount_pence`
- `services.package_addons.advanced_access_methods.stripe_price_id`
- `services.package_addons.advanced_access_methods.unit_amount_pence`
- `services.package_addons.branded_app.stripe_price_id`
- `services.package_addons.branded_app.unit_amount_pence`

Expected defaults:

- extra kiosk: `2900`
- POS: `9900`
- advanced access methods: configurable, default `0`
- branded Android + iOS app: `14900`

Run: `vendor\bin\phpunit --no-coverage tests\Feature\AdminPackageAddonConfigTest.php`

Expected: FAIL because settings are not saved.

**Step 2: Implement `PackageAddonConfigService`**

Expose constants:

```php
public const EXTRA_KIOSK = 'extra_kiosk';
public const POS = 'pos';
public const ADVANCED_ACCESS_METHODS = 'advanced_access_methods';
public const BRANDED_APP = 'branded_app';
```

Expose methods:

```php
public function resolveConfig(): array
public function addon(string $key): ?array
public function configuredStripePriceId(string $key): string
public function unitAmountPence(string $key): int
public function packageCodeIncludesPos(?string $packageCode): bool
public function packageCodeCanBuyPos(?string $packageCode): bool
```

Rules:

- POS add-on eligible package codes: `basic`, `starter`.
- POS included package codes: `growth`, `scale`, `business`, `pro`.
- Extra kiosk is eligible on any active paid package with kiosk access.
- Advanced access methods is eligible when QR/Fingerprint/RFID are not already included by package.
- Branded Android + iOS App is eligible on any active paid package.

For client nodes, resolve config from a new admin endpoint and cache it into `Setting`, using the same pattern as `StripeBillingConfigService`.

**Step 3: Add admin UI fields**

Add a "Recurring package add-ons" section to `resources/views/admin/billing/index.blade.php`.

Fields:

- Extra kiosk Stripe Price ID
- Extra kiosk amount in pence
- POS Stripe Price ID
- POS amount in pence
- Advanced Access Methods Stripe Price ID
- Advanced Access Methods amount in pence
- Branded Android + iOS App Stripe Price ID
- Branded Android + iOS App amount in pence

Use existing billing form styling.

**Step 4: Save admin settings**

Extend `AdminBillingController@update` validation and save settings through `Setting::set`. Amounts should be integers with minimum 0, Stripe Price IDs nullable strings.

**Step 5: Add internal config endpoint**

Add route:

```php
Route::get('/config/package-addons', [ClusterController::class, 'packageAddonConfig']);
```

Add `ClusterController@packageAddonConfig` that only serves from the admin node and returns normalized config.

**Step 6: Run the tests**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\AdminPackageAddonConfigTest.php
vendor\bin\pint --test app/Services/PackageAddonConfigService.php app/Http/Controllers/Admin/AdminBillingController.php app/Http/Controllers/Internal/ClusterController.php tests/Feature/AdminPackageAddonConfigTest.php
```

Expected: PASS.

**Step 7: Commit**

```bash
git add app/Services/PackageAddonConfigService.php app/Http/Controllers/Admin/AdminBillingController.php resources/views/admin/billing/index.blade.php routes/internal.php app/Http/Controllers/Internal/ClusterController.php tests/Feature/AdminPackageAddonConfigTest.php
git commit -m "feat: configure recurring package addons"
```

### Task 3: Add Stripe Subscription Item Billing

**Files:**
- Create: `app/Services/PackageAddonBillingService.php`
- Test: `tests/Unit/PackageAddonBillingServiceTest.php`

**Step 1: Write failing Stripe service tests**

Cover:

- enabling POS creates one Stripe subscription item with quantity 1
- enabling extra kiosk creates one Stripe subscription item with requested quantity
- enabling Branded Android + iOS App creates one Stripe subscription item with quantity 1
- updating extra kiosk quantity updates the existing Stripe subscription item
- disabling an add-on deletes the Stripe subscription item
- missing Stripe subscription throws a clear exception
- missing Stripe price ID throws a clear exception

Use Mockery aliases for `Stripe\SubscriptionItem`.

Expected create payload:

```php
[
    'subscription' => 'sub_123',
    'price' => 'price_extra_kiosk',
    'quantity' => 2,
    'proration_behavior' => 'always_invoice',
    'payment_behavior' => 'error_if_incomplete',
    'metadata' => [
        'gym_id' => (string) $gym->id,
        'addon' => 'extra_kiosk',
    ],
]
```

Run: `vendor\bin\phpunit --no-coverage tests\Unit\PackageAddonBillingServiceTest.php`

Expected: FAIL because service does not exist.

**Step 2: Implement the service**

Constructor dependencies:

- `StripeBillingConfigService`
- `PackageAddonConfigService`

Methods:

```php
public function enable(Gym $gym, string $key, int $quantity = 1): GymPackageAddon
public function updateQuantity(Gym $gym, string $key, int $quantity): GymPackageAddon
public function disable(Gym $gym, string $key): void
```

Validation:

- Stripe billing enabled.
- Stripe secret present.
- Gym has `stripe_subscription_id`.
- Add-on config has a Stripe Price ID.
- Quantity is at least 1 for enable/update.
- POS, advanced access methods, and branded app force quantity 1.

Behavior:

- If an active row has `stripe_subscription_item_id`, update the Stripe item.
- Otherwise create a new subscription item.
- Save local row only after Stripe succeeds.
- On Stripe failure, store `last_error` if a row already exists, but do not grant active access.

**Step 3: Run service tests**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Unit\PackageAddonBillingServiceTest.php
vendor\bin\pint --test app/Services/PackageAddonBillingService.php tests/Unit/PackageAddonBillingServiceTest.php
```

Expected: PASS.

**Step 4: Commit**

```bash
git add app/Services/PackageAddonBillingService.php tests/Unit/PackageAddonBillingServiceTest.php
git commit -m "feat: bill package addons through stripe"
```

### Task 4: Resolve Effective Package Entitlements

**Files:**
- Modify: `app/Models/Gym.php`
- Modify: `app/Models/GymPackage.php`
- Modify: `app/Http/Controllers/SettingsController.php`
- Test: `tests/Feature/PackageAddonEntitlementsTest.php`

**Step 1: Write failing entitlement tests**

Create packages for `basic`, `starter`, and `growth`.

Assert:

- Basic without POS add-on cannot use POS.
- Basic with active POS add-on can use POS and has one POS license.
- Growth can use POS without POS add-on.
- Extra kiosk add-on increases total non-POS kiosk capacity.
- PIN is enabled whenever kiosk access exists.
- Advanced access methods add-on enables QR, Fingerprint, and RFID entitlement.

Run: `vendor\bin\phpunit --no-coverage tests\Feature\PackageAddonEntitlementsTest.php`

Expected: FAIL because effective add-on entitlements are not included.

**Step 2: Update package feature fallback**

In `GymPackage::hasFeature`:

- Keep `kiosk_pin` true when any kiosk terminal family is enabled.
- Resolve `kiosk_qr_code` from explicit package feature first.
- Resolve `fingerprint` from explicit package feature or existing PLUS package flags.
- Add `kiosk_rfid` as an explicit package feature.

Do not default QR/RFID to true just because a kiosk exists.

**Step 3: Add Gym effective feature helpers**

In `Gym::hasFeature`, layer add-ons over package features:

- `epos` and `kiosk_pos_enabled`: true when package includes POS or active `pos` add-on exists.
- `kiosk_qr_code`: true when package feature is true or active `advanced_access_methods` add-on exists.
- `fingerprint`: true when package feature is true or active `advanced_access_methods` add-on exists.
- `kiosk_rfid`: true when package feature is true or active `advanced_access_methods` add-on exists.
- `kiosk_pin`: true when kiosk access exists.

**Step 4: Add POS effective license logic**

In `Gym::kioskLicenseLimit(KioskLink::TYPE_POS)`:

- Return package POS limit for Growth and above.
- Return 1 for Basic/Starter when active POS add-on exists.
- Return 0 otherwise.

**Step 5: Add shared extra kiosk overflow logic**

Keep existing per-terminal family package limits. Add helper methods:

```php
public function extraKioskAddonQuantity(): int
public function activeNonPosKioskLinksCount(): int
public function includedNonPosKioskLicenseLimit(): ?int
public function effectiveNonPosKioskLicenseLimit(): ?int
```

Update `canIssueKioskLink` for non-POS kiosk types:

1. Allow if the type is enabled and its package family limit has unused capacity.
2. Otherwise allow only if total active non-POS kiosk links are below included total plus extra kiosk add-on quantity.

Extra kiosk add-ons should not enable terminal families that are disabled by package.

**Step 6: Update SettingsController method validation**

Allow `rfid` in kiosk settings validation arrays, but only persist it when `Gym::hasFeature('kiosk_rfid')` is true.

**Step 7: Run entitlement tests**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\PackageAddonEntitlementsTest.php
vendor\bin\pint --test app/Models/Gym.php app/Models/GymPackage.php app/Http/Controllers/SettingsController.php tests/Feature/PackageAddonEntitlementsTest.php
```

Expected: PASS.

**Step 8: Commit**

```bash
git add app/Models/Gym.php app/Models/GymPackage.php app/Http/Controllers/SettingsController.php tests/Feature/PackageAddonEntitlementsTest.php
git commit -m "feat: resolve package addon entitlements"
```

### Task 5: Add Billing Add-on Routes and UI

**Files:**
- Create: `app/Http/Controllers/Billing/PackageAddonController.php`
- Modify: `routes/web.php`
- Modify: `app/Http/Controllers/SettingsController.php`
- Modify: `resources/views/settings/billing.blade.php`
- Test: `tests/Feature/BillingPackageAddonsTest.php`

**Step 1: Write failing billing UI tests**

Cover:

- Basic package shows POS add-on card.
- Starter package shows POS add-on card.
- Growth package does not show paid POS add-on card and shows POS included.
- Extra kiosk add-on quantity form appears for packages with kiosk access.
- Branded Android + iOS App add-on card appears for active paid packages.
- Buttons are disabled when Stripe price IDs are missing.

Run: `vendor\bin\phpunit --no-coverage tests\Feature\BillingPackageAddonsTest.php`

Expected: FAIL.

**Step 2: Add routes**

Inside the authenticated settings billing route group:

```php
Route::post('/billing/addons/{addonKey}', [PackageAddonController::class, 'enable'])->name('billing.addons.enable');
Route::patch('/billing/addons/{addonKey}', [PackageAddonController::class, 'update'])->name('billing.addons.update');
Route::delete('/billing/addons/{addonKey}', [PackageAddonController::class, 'disable'])->name('billing.addons.disable');
```

**Step 3: Implement controller**

Actions:

- `enable(Request $request, string $addonKey)`
- `update(Request $request, string $addonKey)`
- `disable(Request $request, string $addonKey)`

Rules:

- Require `canManageGym`.
- Validate add-on key against `PackageAddonConfigService` constants.
- Validate quantity for `extra_kiosk`; force quantity 1 for POS and advanced access methods.
- Validate quantity for `extra_kiosk`; force quantity 1 for POS, advanced access methods, and branded app.
- Use `PackageAddonBillingService`.
- Redirect back with success or clear error.

**Step 4: Add add-on view model**

In `SettingsController@billing`, pass:

- `$packageAddonRows`
- `$activePackageAddons`

Each row should include key, title, price label, eligibility, active status, quantity, configured Stripe status, and action URLs.

**Step 5: Render billing add-on cards**

Add an "Add-ons" section to `settings.billing` near package usage.

Cards:

- Extra Kiosks: quantity stepper, GBP 29/month/kiosk.
- POS Terminal: shown as paid add-on only for Basic/Starter; shown as included for Growth+.
- Advanced Access Methods: QR, Fingerprint, RFID bundle.
- Branded Android + iOS App: GBP 149/month add-on.

**Step 6: Run tests**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\BillingPackageAddonsTest.php
vendor\bin\pint --test app/Http/Controllers/Billing/PackageAddonController.php app/Http/Controllers/SettingsController.php tests/Feature/BillingPackageAddonsTest.php
```

Expected: PASS.

**Step 7: Commit**

```bash
git add app/Http/Controllers/Billing/PackageAddonController.php routes/web.php app/Http/Controllers/SettingsController.php resources/views/settings/billing.blade.php tests/Feature/BillingPackageAddonsTest.php
git commit -m "feat: manage recurring addons from billing"
```

### Task 6: Update Package Admin Included Features

**Files:**
- Modify: `app/Http/Controllers/Admin/AdminGymPackageController.php`
- Modify: `resources/views/admin/packages/partials/form.blade.php`
- Test: `tests/Feature/AdminGymPackageAccessMethodsTest.php`

**Step 1: Write failing admin package tests**

Cover:

- PIN is stored true when any kiosk terminal family is enabled.
- QR can be included or excluded independently.
- Fingerprint can be included or excluded independently.
- RFID can be included or excluded independently.
- POS can still be included directly for Growth+ packages.

Run: `vendor\bin\phpunit --no-coverage tests\Feature\AdminGymPackageAccessMethodsTest.php`

Expected: FAIL for RFID and independent method flags.

**Step 2: Update validation**

Allow:

- `features.kiosk_qr_code`
- `features.fingerprint`
- `features.kiosk_rfid`

Do not accept a mutable `features.kiosk_pin` value from the form; derive it from kiosk access.

**Step 3: Update normalization**

When saving package features:

- `kiosk_pin` = any non-POS kiosk terminal enabled.
- `kiosk_qr_code` = submitted QR checkbox.
- `fingerprint` = submitted fingerprint checkbox or any PLUS slot enabled.
- `kiosk_rfid` = submitted RFID checkbox.
- `epos` = POS terminal enabled.

**Step 4: Update form**

Add an "Included access methods" block:

- PIN: included automatically when kiosk access is enabled, disabled/readonly display.
- QR Code: checkbox.
- Fingerprint: checkbox with note that PLUS terminal mode still controls fingerprint-capable licenses.
- RFID: checkbox.

**Step 5: Run tests**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\AdminGymPackageAccessMethodsTest.php
vendor\bin\pint --test app/Http/Controllers/Admin/AdminGymPackageController.php tests/Feature/AdminGymPackageAccessMethodsTest.php
```

Expected: PASS.

**Step 6: Commit**

```bash
git add app/Http/Controllers/Admin/AdminGymPackageController.php resources/views/admin/packages/partials/form.blade.php tests/Feature/AdminGymPackageAccessMethodsTest.php
git commit -m "feat: configure included access methods"
```

### Task 7: Clean Up Redundant POS Add-on on Plan Changes

**Files:**
- Modify: `app/Http/Controllers/SubscriptionController.php`
- Modify: `app/Services/PackageAddonBillingService.php`
- Test: `tests/Feature/SubscriptionPackageAddonCleanupTest.php`

**Step 1: Write failing cleanup tests**

Cover:

- Starter with active POS add-on upgrading to Growth removes the POS subscription item.
- Growth switching to Starter with active POS usage is blocked unless POS add-on is enabled in the same flow.
- Extra kiosk add-ons remain untouched during package changes.

Run: `vendor\bin\phpunit --no-coverage tests\Feature\SubscriptionPackageAddonCleanupTest.php`

Expected: FAIL.

**Step 2: Add cleanup method**

Add:

```php
public function removeAddonsIncludedByPackage(Gym $gym, GymPackage $package): void
```

For now this removes only POS when the target package includes POS.

**Step 3: Call cleanup after successful package switch**

In `switchExistingSubscriptionToPackage`, after the base package subscription update succeeds and before returning success:

- call cleanup
- if cleanup fails, log and return an error that explains support should resolve billing before continuing

**Step 4: Downgrade safety**

If target package is Basic/Starter, active POS terminals exist, and POS add-on is not active, return a clear error:

`This plan requires the POS add-on to keep using POS terminals. Enable the POS add-on or revoke POS terminals before switching.`

**Step 5: Run tests**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\SubscriptionPackageAddonCleanupTest.php
vendor\bin\pint --test app/Http/Controllers/SubscriptionController.php app/Services/PackageAddonBillingService.php tests/Feature/SubscriptionPackageAddonCleanupTest.php
```

Expected: PASS.

**Step 6: Commit**

```bash
git add app/Http/Controllers/SubscriptionController.php app/Services/PackageAddonBillingService.php tests/Feature/SubscriptionPackageAddonCleanupTest.php
git commit -m "feat: sync addons during plan changes"
```

### Task 8: Update Kiosk and Pricing Presentation

**Files:**
- Modify: `resources/views/settings/kiosk-links.blade.php`
- Modify: `resources/views/settings/kiosk.blade.php`
- Modify: `resources/views/auth/register-packages.blade.php`
- Modify: `resources/views/plans.blade.php`
- Test: `tests/Feature/KioskAddonPresentationTest.php`
- Test: `tests/Feature/PlansPagePresentationTest.php`
- Test: `tests/Feature/RegistrationWizardCheckoutStripeUrlsTest.php`

**Step 1: Write failing presentation tests**

Cover:

- Kiosk method labels include RFID when entitlement exists.
- Billing/register package cards mention extra kiosks at GBP 29/month/kiosk.
- POS copy says add-on for Basic/Starter and included from Growth upward.
- Advanced Access Methods copy says QR + Fingerprint + RFID.
- Branded Android + iOS App copy says add-on for GBP 149/month.

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\KioskAddonPresentationTest.php
vendor\bin\phpunit --no-coverage tests\Feature\PlansPagePresentationTest.php --filter pricing_page_shows_updated_additional_kiosk_monthly_cost
vendor\bin\phpunit --no-coverage tests\Feature\RegistrationWizardCheckoutStripeUrlsTest.php --filter package_picker
```

Expected: FAIL for the new RFID/add-on copy assertions.

**Step 2: Update method labels**

Add:

```php
'rfid' => 'RFID',
```

to settings kiosk method labels.

**Step 3: Update public/register copy**

Ensure:

- Basic and Starter POS = `Add-on - GBP 99/month`.
- Growth, Scale, Business, Pro POS = included.
- Additional kiosks = `GBP 29/month/kiosk`.
- Advanced Access Methods = `QR + Fingerprint + RFID`.
- Branded Android + iOS App = `GBP 149/month`.

Avoid changing unrelated layout in `register-packages.blade.php`; it already has uncommitted edits in the working tree, so merge carefully.

**Step 4: Run tests**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\KioskAddonPresentationTest.php
vendor\bin\phpunit --no-coverage tests\Feature\PlansPagePresentationTest.php
vendor\bin\phpunit --no-coverage tests\Feature\RegistrationWizardCheckoutStripeUrlsTest.php --filter package_picker
vendor\bin\pint --test tests\Feature\KioskAddonPresentationTest.php tests\Feature\PlansPagePresentationTest.php tests\Feature\RegistrationWizardCheckoutStripeUrlsTest.php
```

Expected: PASS.

**Step 5: Commit**

```bash
git add resources/views/settings/kiosk-links.blade.php resources/views/settings/kiosk.blade.php resources/views/auth/register-packages.blade.php resources/views/plans.blade.php tests/Feature/KioskAddonPresentationTest.php tests/Feature/PlansPagePresentationTest.php tests/Feature/RegistrationWizardCheckoutStripeUrlsTest.php
git commit -m "feat: present recurring package addons"
```

### Task 9: Final Verification

**Files:**
- No code changes.

**Step 1: Run focused test suite**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\PackageAddonStorageTest.php tests\Feature\AdminPackageAddonConfigTest.php tests\Unit\PackageAddonBillingServiceTest.php tests\Feature\PackageAddonEntitlementsTest.php tests\Feature\BillingPackageAddonsTest.php tests\Feature\AdminGymPackageAccessMethodsTest.php tests\Feature\SubscriptionPackageAddonCleanupTest.php tests\Feature\KioskAddonPresentationTest.php
```

Expected: PASS.

**Step 2: Run formatting check**

Run:

```bash
vendor\bin\pint --test app/Models/Gym.php app/Models/GymPackage.php app/Models/GymPackageAddon.php app/Services/PackageAddonConfigService.php app/Services/PackageAddonBillingService.php app/Http/Controllers/Billing/PackageAddonController.php app/Http/Controllers/Admin/AdminBillingController.php app/Http/Controllers/Admin/AdminGymPackageController.php app/Http/Controllers/SettingsController.php app/Http/Controllers/SubscriptionController.php app/Http/Controllers/Internal/ClusterController.php
```

Expected: PASS.

**Step 3: Run diff whitespace check**

Run: `git diff --check`

Expected: no output.

**Step 4: Manual checks**

In browser:

- Admin Billing page shows add-on Stripe Price ID settings.
- Gym Billing page shows add-ons based on package.
- Basic/Starter can enable POS if configured.
- Growth+ shows POS included and no paid POS add-on.
- Extra kiosk quantity updates monthly recurring quantity.
- Kiosk license issuing respects base package plus extra kiosk capacity.

**Step 5: Commit any final fixes**

```bash
git status --short
git add <changed files>
git commit -m "test: verify recurring package addons"
```
