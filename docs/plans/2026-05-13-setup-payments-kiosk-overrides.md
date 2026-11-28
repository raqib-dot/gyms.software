# Setup Payments Kiosk Overrides Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Ensure Setup Payments controls the payment methods shown and accepted by both React and legacy JavaScript kiosks.

**Architecture:** Keep `KioskController::registrationPaymentProviderAvailabilityForGym()` as the single availability resolver for kiosk registration. Update its helper inputs so normalized Setup Payments settings override legacy terminal payment settings, then make the React kiosk consume the same `paymentOptions.registration` payload that the Blade kiosk already uses.

**Tech Stack:** Laravel feature tests with PHPUnit, Blade kiosk views, React 19 kiosk bundle with Vite, TypeScript/TSX.

---

### Task 1: Backend Tests For Setup Payments Authority

**Files:**
- Modify: `tests/Feature/KioskRegistrationPaymentMethodControlsTest.php`

**Step 1: Write the failing tests**

Add tests that create a registration kiosk terminal with conflicting legacy settings and normalized Setup Payments settings:

```php
/** @test */
public function setup_payments_controls_registration_payment_options_for_legacy_and_react_kiosks(): void
{
    $this->withoutVite();
    config(['services.stripe.secret' => 'sk_test_registration']);

    $gym = $this->createGymWithRegistrationKioskPackage([
        'payments' => [
            'providers' => [
                'stripe' => ['enabled' => true],
                'gocardless' => ['enabled' => true],
            ],
            'surfaces' => [
                'kiosk_registration' => [
                    'methods' => ['card_present', 'gocardless_handoff'],
                    'pay_at_reception' => true,
                ],
            ],
        ],
        'integrations' => [
            'stripe' => [
                'enabled' => true,
                'account_id' => 'acct_setup_payments',
            ],
        ],
    ]);
    $this->connectStripe($gym, 'acct_setup_payments');
    $this->connectGoCardless($gym);

    MembershipPlan::factory()->create([
        'gym_id' => $gym->id,
        'is_active' => true,
        'is_visible' => true,
        'price' => 20,
        'currency' => 'GBP',
    ]);

    $link = KioskLink::factory()->create([
        'gym_id' => $gym->id,
        'type' => KioskLink::TYPE_REGISTRATION,
        'settings' => [
            'enabled' => true,
            'registration_payment_methods' => [],
            'registration_pay_at_reception' => false,
        ],
    ]);

    $response = $this->get('/kiosk/' . $link->token() . '/register');

    $response->assertOk();
    $response->assertSeeText('Card payment');
    $response->assertSeeText('Send GoCardless payment setup to member phone');
    $response->assertSeeText('Pay at reception');
    $response->assertSee('"card_present_enabled":true', false);
    $response->assertSee('"gocardless_handoff_enabled":true', false);
    $response->assertSee('"pay_at_reception_enabled":true', false);
}
```

Add a second test proving the API accepts pay-at-reception and card sessions from Setup Payments even when terminal settings disable them. Add a third inverse test proving terminal settings cannot re-enable card or cash when Setup Payments disables them.

**Step 2: Run the focused tests to verify failure**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\KioskRegistrationPaymentMethodControlsTest.php --filter setup_payments`

Expected: FAIL because `registrationPaymentMethodsForGym()` and `registrationPayAtReceptionForGym()` still prefer legacy kiosk terminal settings.

---

### Task 2: Backend Availability Implementation

**Files:**
- Modify: `app/Http/Controllers/KioskController.php:1423-1445`

**Step 1: Implement minimal resolver changes**

Update `registrationPaymentMethodsForGym()` to prefer normalized Setup Payments:

```php
$configuredMethods = data_get($gym->settings, 'payments.surfaces.kiosk_registration.methods');

if (is_array($configuredMethods)) {
    return $this->normalizeRegistrationPaymentMethods($configuredMethods);
}
```

Update `registrationPayAtReceptionForGym()` to prefer normalized Setup Payments:

```php
$configuredPayAtReception = data_get($gym->settings, 'payments.surfaces.kiosk_registration.pay_at_reception');

if ($configuredPayAtReception !== null) {
    return (bool) $configuredPayAtReception;
}
```

Leave the existing kiosk-setting fallback in place after those checks.

**Step 2: Run the focused backend tests**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\KioskRegistrationPaymentMethodControlsTest.php`

Expected: PASS.

**Step 3: Commit backend test and implementation**

Run:

```bash
git add app/Http/Controllers/KioskController.php tests/Feature/KioskRegistrationPaymentMethodControlsTest.php
git commit -m "Make setup payments override kiosk terminal methods"
```

---

### Task 3: React Kiosk Payment Controls

**Files:**
- Modify: `resources/js/kiosk/index.tsx:1709-1890`

**Step 1: Add local payment option flags**

Inside `MemberRegistration`, derive registration payment options from the payload:

```ts
const registrationPaymentOptions = payload.paymentOptions?.registration || {};
const cardPaymentEnabled = Boolean(registrationPaymentOptions.card_present_enabled || registrationPaymentOptions.stripe_enabled);
const payAtReceptionEnabled = registrationPaymentOptions.pay_at_reception_enabled !== false;
const hasPaidPlan = selectedPlanPrice > 0;
```

**Step 2: Guard card sessions and cash submission**

Update `startPaymentSession()` so card checkout is only attempted when `cardPaymentEnabled` is true. Update the submit body so `pay_at_reception` is only true when `hasPaidPlan && payAtReceptionEnabled`.

Before submitting a paid plan with no cash option, return a clear status message instead of posting a registration request that the server will reject:

```ts
if (hasPaidPlan && !payAtReceptionEnabled) {
    setStatus({ tone: 'error', message: 'Payment is not available at reception for this membership.' });
    setBusy(false);
    return;
}
```

**Step 3: Render controls from Setup Payments flags**

Only show `Start card payment` when `hasPaidPlan && cardPaymentEnabled`.

Keep `Register member` available for free plans and for paid plans when `payAtReceptionEnabled` is true. Disable it for paid plans when no reception payment is allowed.

**Step 4: Build the frontend bundle**

Run: `npm run build`

Expected: Vite builds successfully.

**Step 5: Commit React changes**

Run:

```bash
git add resources/js/kiosk/index.tsx public/build
git commit -m "Respect setup payments in React kiosk registration"
```

---

### Task 4: Full Verification And Push

**Files:**
- No direct edits expected.

**Step 1: Run focused tests**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\KioskRegistrationPaymentMethodControlsTest.php`

Expected: PASS.

**Step 2: Run frontend build**

Run: `npm run build`

Expected: PASS.

**Step 3: Review git status and history**

Run: `git status --short --branch`

Expected: clean branch ahead of `master` with the design, plan, backend, and React commits.

**Step 4: Integrate to master**

Run:

```bash
git checkout master
git pull --ff-only origin master
git merge --ff-only codex/setup-payments-kiosk-overrides
git push origin master
```

Expected: push succeeds to `origin/master`.
