# Setup Payments Integrations Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Add a Setup Payments flow in Settings > Integrations that lets gyms choose country-supported Stripe, country-supported GoCardless, and always-available cash at reception payment operations.

**Architecture:** Add a small country eligibility helper under `App\Support\Payments`, then add integrations-owned GET/PUT routes on `SettingsController`. The setup screen saves to the existing normalized `payments.providers` and `payments.surfaces` gym settings, so existing payment availability checks, website checkout, kiosk registration, and POS cash finalization keep working.

**Tech Stack:** Laravel controllers, Blade views, PHPUnit feature/unit tests, existing `PaymentSurface`, `PaymentMethodAvailabilityService`, `Gym` JSON settings.

---

### Task 1: Country Eligibility Helper

**Files:**
- Create: `app/Support/Payments/PaymentProviderCountryEligibility.php`
- Test: `tests/Unit/PaymentProviderCountryEligibilityTest.php`

**Step 1: Write the failing test**

Create `tests/Unit/PaymentProviderCountryEligibilityTest.php` with tests for:

```php
public function test_stripe_and_gocardless_are_available_for_gb(): void
{
    $eligibility = new PaymentProviderCountryEligibility();

    $this->assertTrue($eligibility->stripeSupported('GB'));
    $this->assertTrue($eligibility->goCardlessSupported('GB'));
}

public function test_cash_is_always_available_even_when_country_is_missing_or_unsupported(): void
{
    $eligibility = new PaymentProviderCountryEligibility();

    $this->assertTrue($eligibility->cashAtReceptionSupported(null));
    $this->assertTrue($eligibility->cashAtReceptionSupported('ZZ'));
    $this->assertFalse($eligibility->stripeSupported(null));
    $this->assertFalse($eligibility->goCardlessSupported('ZZ'));
}

public function test_country_names_and_common_aliases_normalize_to_iso_codes(): void
{
    $eligibility = new PaymentProviderCountryEligibility();

    $this->assertSame('GB', $eligibility->normalizeCountryCode('United Kingdom'));
    $this->assertSame('US', $eligibility->normalizeCountryCode('usa'));
    $this->assertSame('IE', $eligibility->normalizeCountryCode('Republic of Ireland'));
}
```

**Step 2: Run test to verify it fails**

Run: `vendor\bin\phpunit --no-coverage tests/Unit/PaymentProviderCountryEligibilityTest.php`

Expected: FAIL because `PaymentProviderCountryEligibility` does not exist.

**Step 3: Write minimal implementation**

Create `PaymentProviderCountryEligibility` with:

- `normalizeCountryCode(?string $country): ?string`
- `stripeSupported(?string $country): bool`
- `goCardlessSupported(?string $country): bool`
- `cashAtReceptionSupported(?string $country): bool`

Use explicit ISO-3166 alpha-2 lists from official provider availability pages checked on 2026-05-13:

- Stripe global availability: `AU, AT, BE, BR, BG, CA, HR, CY, CZ, DK, EE, FI, FR, DE, GI, GR, HK, HU, IN, ID, IE, IT, JP, LV, LI, LT, LU, MY, MT, MX, NL, NZ, NO, PL, PT, RO, SG, SK, SI, ES, SE, CH, TH, AE, GB, US`
- GoCardless business onboarding countries: `AT, AU, BE, BG, CA, HR, CY, CZ, DK, FI, FR, DE, HU, IT, LU, MT, NL, NZ, NO, PL, PT, IE, RO, SK, SI, ZA, ES, SE, CH, GB, US`

Keep country aliases intentionally small: `UK`, `UNITED KINGDOM`, `GREAT BRITAIN`, `USA`, `UNITED STATES`, `REPUBLIC OF IRELAND`, and `IRELAND`.

**Step 4: Run test to verify it passes**

Run: `vendor\bin\phpunit --no-coverage tests/Unit/PaymentProviderCountryEligibilityTest.php`

Expected: PASS.

**Step 5: Commit**

```bash
git add app/Support/Payments/PaymentProviderCountryEligibility.php tests/Unit/PaymentProviderCountryEligibilityTest.php
git commit -m "Add payment provider country eligibility"
```

### Task 2: Setup Payments Routes and Controller

**Files:**
- Modify: `routes/web.php`
- Modify: `app/Http/Controllers/SettingsController.php`
- Test: `tests/Feature/Settings/PaymentSetupSettingsTest.php`

**Step 1: Write the failing tests**

Create `tests/Feature/Settings/PaymentSetupSettingsTest.php` with tests that:

- Assert saving cash-only disables Stripe/GoCardless providers, clears remote methods, clears kiosk card/GoCardless methods, and enables `payments.surfaces.kiosk_registration.pay_at_reception`.
- Assert posting Stripe/GoCardless for unsupported `ZZ` rejects with validation errors and does not enable those providers.

Use real owner/gym models and inspect `$gym->fresh()->settings`.

**Step 2: Run test to verify it fails**

Run: `vendor\bin\phpunit --no-coverage tests/Feature/Settings/PaymentSetupSettingsTest.php`

Expected: FAIL because routes and methods do not exist.

**Step 3: Add routes**

In the existing settings route group, add:

```php
Route::get('/integrations/payments', [SettingsController::class, 'editPaymentSetup'])
    ->name('integrations.payments');
Route::put('/integrations/payments', [SettingsController::class, 'updatePaymentSetup'])
    ->name('integrations.payments.update');
```

These route names should resolve as `settings.integrations.payments` and `settings.integrations.payments.update` inside the current `settings.` name group.

**Step 4: Add controller methods**

Inject/use `PaymentProviderCountryEligibility`.

`editPaymentSetup()` should:

- Require `canManageGym()`.
- Load the gym.
- Resolve `$countryCode = $eligibility->normalizeCountryCode($gym->country)`.
- Build provider option data for Stripe, GoCardless, and Cash at reception.
- Pass current enabled state from existing settings.
- Return `settings.integrations.payments`.

`updatePaymentSetup()` should:

- Require `canManageGym()`.
- Validate `methods` as an array of `stripe`, `gocardless`, `cash_at_reception`.
- Force `cash_at_reception` on if no online method is selected.
- Reject `stripe` or `gocardless` if country unsupported.
- Save normalized settings:

```php
data_set($settings, 'payments.providers.stripe.enabled', $stripeEnabled);
data_set($settings, 'payments.providers.gocardless.enabled', $goCardlessEnabled);
data_set($settings, 'integrations.stripe.enabled', $stripeEnabled);
data_set($settings, 'integrations.gocardless.enabled', $goCardlessEnabled);
data_set($settings, 'payments.surfaces.public_website.methods', $remoteMethods);
data_set($settings, 'payments.surfaces.member_portal.methods', $remoteMethods);
data_set($settings, 'payments.surfaces.kiosk_registration.methods', $kioskMethods);
data_set($settings, 'payments.surfaces.kiosk_registration.phone_handoff.gocardless', $goCardlessEnabled);
data_set($settings, 'payments.surfaces.kiosk_registration.pay_at_reception', $cashEnabled);
```

Use `card_present` for the kiosk method when Stripe is enabled and `gocardless_handoff` when GoCardless is enabled.

**Step 5: Run test to verify it passes**

Run: `vendor\bin\phpunit --no-coverage tests/Feature/Settings/PaymentSetupSettingsTest.php`

Expected: PASS.

**Step 6: Commit**

```bash
git add routes/web.php app/Http/Controllers/SettingsController.php tests/Feature/Settings/PaymentSetupSettingsTest.php
git commit -m "Add setup payments settings flow"
```

### Task 3: Setup Payments Blade UI

**Files:**
- Create: `resources/views/settings/integrations/payments.blade.php`
- Modify: `resources/views/settings/integrations.blade.php`
- Test: `tests/Feature/Settings/PaymentSetupSettingsTest.php`

**Step 1: Write the failing test**

Extend `PaymentSetupSettingsTest` to assert:

```php
$response->assertSeeText('Setup Payments');
$response->assertSee(route('settings.integrations.payments'), false);
```

on the integrations page.

Also assert the setup page contains:

- `Stripe`
- `GoCardless`
- `Cash at reception`
- Disabled/unsupported copy when country is unsupported.
- GB shows Stripe, GoCardless, and Cash at reception.
- Unsupported countries still show cash at reception.

**Step 2: Run test to verify it fails**

Run: `vendor\bin\phpunit --no-coverage tests/Feature/Settings/PaymentSetupSettingsTest.php`

Expected: FAIL because the button/view is missing.

**Step 3: Implement the view**

Create a focused settings page using existing layout/classes:

- Header: Setup Payments.
- Short country summary.
- Form with checkbox rows for each option.
- Stripe/GoCardless checkboxes disabled when unsupported.
- Cash at reception checkbox always enabled and checked by default.
- Save button.
- Link back to Integrations.

Modify `settings/integrations.blade.php` to add a Setup Payments button in the Payment Methods header block.

**Step 4: Run test to verify it passes**

Run: `vendor\bin\phpunit --no-coverage tests/Feature/Settings/PaymentSetupSettingsTest.php`

Expected: PASS.

**Step 5: Commit**

```bash
git add resources/views/settings/integrations/payments.blade.php resources/views/settings/integrations.blade.php tests/Feature/Settings/PaymentSetupSettingsTest.php
git commit -m "Add setup payments integrations UI"
```

### Task 4: Availability Service Cash-Only Regression

**Files:**
- Modify: `tests/Unit/PaymentMethodAvailabilityServiceTest.php`

**Step 1: Write the failing or regression test**

Add a test that builds a gym with:

```php
'payments' => [
    'providers' => [
        'stripe' => ['enabled' => false],
        'gocardless' => ['enabled' => false],
    ],
    'surfaces' => [
        'public_website' => ['methods' => []],
        'member_portal' => ['methods' => []],
        'kiosk_registration' => [
            'methods' => [],
            'phone_handoff' => ['gocardless' => false],
            'pay_at_reception' => true,
        ],
    ],
],
```

Assert:

```php
$this->assertTrue($service->methodIsAvailable($gym, PaymentSurface::KIOSK_REGISTRATION, 'pay_at_reception'));
$this->assertFalse($service->methodIsAvailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'stripe'));
$this->assertFalse($service->methodIsAvailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'gocardless'));
```

**Step 2: Run test**

Run: `vendor\bin\phpunit --no-coverage tests/Unit/PaymentMethodAvailabilityServiceTest.php`

Expected: PASS if existing service already supports this; if it fails, make the smallest fix in `PaymentMethodAvailabilityService`.

**Step 3: Commit**

```bash
git add tests/Unit/PaymentMethodAvailabilityServiceTest.php app/Support/Payments/PaymentMethodAvailabilityService.php
git commit -m "Cover cash-only payment availability"
```

### Task 5: Full Verification

**Files:**
- No production files unless failures reveal a bug.

**Step 1: Run focused tests**

Run:

```bash
vendor\bin\phpunit --no-coverage tests/Unit/PaymentProviderCountryEligibilityTest.php tests/Unit/PaymentMethodAvailabilityServiceTest.php tests/Feature/Settings/PaymentSetupSettingsTest.php tests/Feature/KioskPayAtReceptionRecallFlowTest.php
```

Expected: PASS.

**Step 2: Run related existing feature tests**

Run:

```bash
vendor\bin\phpunit --no-coverage tests/Feature/Settings/PaymentIntegrationSurfaceTest.php tests/Feature/KioskRegistrationPaymentMethodControlsTest.php tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php
```

Expected: PASS.

**Step 3: Inspect working tree**

Run: `git status --short`

Expected: only unrelated pre-existing untracked files, if any.

**Step 4: Final commit if needed**

If verification required small fixes, commit them with a focused message.
