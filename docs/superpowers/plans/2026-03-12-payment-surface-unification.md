# Payment Surface Unification Implementation Plan

> **For agentic workers:** REQUIRED: Use superpowers:subagent-driven-development (if subagents available) or superpowers:executing-plans to implement this plan. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Unify gym payment configuration across integrations, kiosk registration, member portal, and public website so payment methods are configured once and shown only on valid surfaces.

**Architecture:** Introduce a shared `PaymentMethodAvailabilityService` backed by normalized `settings.payments.*` values with compatibility reads from current `integrations.*` and kiosk settings. Refactor owner-facing settings pages and member-facing payment surfaces to consume that service rather than hardcoding provider logic in each controller.

**Tech Stack:** Laravel 12, Blade, PHPUnit, existing GoCardless billing core, existing kiosk registration flows, gym `settings` JSON, tenant/custom-domain routing

---

## Scope Check

This plan stays inside one subsystem: payment configuration and payment-surface availability. It intentionally does not implement live Stripe Terminal reader flows. It prepares for them by separating customer-present card methods from remote payment methods.

## File Structure

### Create

- `app/Support/Payments/PaymentMethodAvailabilityService.php`
  Central resolver for provider health, surface validity, interaction mode, and disabled reasons.

- `app/Support/Payments/PaymentSurface.php`
  Local enum-like constants or focused value object for supported surfaces.

- `tests/Unit/PaymentMethodAvailabilityServiceTest.php`
  Focused coverage for provider/surface rules and compatibility reads.

- `tests/Feature/Settings/PaymentIntegrationSurfaceTest.php`
  Coverage for `/settings/integrations` summary and provider cards.

- `tests/Feature/KioskGoCardlessHandoffTest.php`
  Coverage for kiosk registration handoff into GoCardless.

### Modify

- `app/Http/Controllers/SettingsController.php`
  Read/write normalized `settings.payments.*`, expose compact view models for integrations and kiosk pages, and stop duplicating provider rules.

- `app/Http/Controllers/KioskController.php`
  Replace raw registration provider checks with `PaymentMethodAvailabilityService`; add GoCardless kiosk handoff start flow.

- `app/Http/Controllers/TenantWebsite/WebsiteMembershipCheckoutController.php`
  Read remote payment availability from the shared service instead of checking GoCardless directly.

- `app/Http/Controllers/MemberPortal/MemberBillingController.php`
  Use the shared service to describe available member billing methods.

- `app/Support/MemberPortal/MemberPortalViewModelBuilder.php`
  Expose the new method/surface metadata to the member billing UI.

- `app/Support/Website/WebsiteViewModelBuilder.php`
  Expose public remote payment availability through the shared resolver.

- `resources/views/settings/integrations.blade.php`
  Redesign as compact payment provider cards plus secondary integrations section.

- `resources/views/settings/integrations/gocardless-connect.blade.php`
  Fit the new compact card layout.

- `resources/views/settings/kiosk-links.blade.php`
  Replace raw Stripe/PayPal registration toggles with:
  - card payment
  - GoCardless phone handoff
  - pay at reception

- `resources/views/member-portal/billing.blade.php`
  Show only valid remote methods and clearer method messaging.

- `resources/views/tenant/templates/membership-checkout.blade.php`
  Render payment messaging from the shared service.

- `routes/web.php`
  Add kiosk handoff routes if needed.

- `tests/Feature/KioskRegistrationPaymentMethodControlsTest.php`
  Update from raw provider toggles to the new kiosk payment model.

- `tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php`
  Assert public website payment visibility comes from the new shared rules.

- `tests/Feature/MemberPortal/MemberGoCardlessBillingTest.php`
  Assert remote member billing visibility comes from the new shared rules.

### Notes

- Keep compatibility reads so existing gyms do not lose payment availability after deploy.
- Do not expose PayPal on kiosk registration in this phase.
- GoCardless kiosk support is handoff-only in this phase.
- Customer-present card support should be modeled distinctly even if execution stays on the current path for now.

## Chunk 1: Shared Payment Availability Foundation

### Task 1: Add the shared availability service with compatibility reads

**Files:**
- Create: `app/Support/Payments/PaymentMethodAvailabilityService.php`
- Create: `app/Support/Payments/PaymentSurface.php`
- Create: `tests/Unit/PaymentMethodAvailabilityServiceTest.php`
- Modify: `app/Http/Controllers/SettingsController.php`

- [ ] **Step 1: Write the failing unit tests**

Add tests that prove:
- GoCardless is valid for `public_website`, `member_portal`, and kiosk handoff, but not direct kiosk execution
- PayPal is invalid for kiosk registration
- legacy `settings.integrations.stripe.enabled` and `settings.integrations.paypal.enabled` still drive availability when `settings.payments.*` is absent
- GoCardless health depends on a connected `GymPaymentConnection`

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Unit\\PaymentMethodAvailabilityServiceTest.php`

Expected: FAIL because the shared availability service does not exist yet.

- [ ] **Step 3: Implement the minimal resolver**

Implementation checklist:
- create surface constants for:
  - `public_website`
  - `member_portal`
  - `kiosk_registration`
  - `pos`
- expose methods such as:
  - `forGym(Gym $gym): array`
  - `forSurface(Gym $gym, string $surface): array`
  - `methodIsAvailable(Gym $gym, string $surface, string $method): bool`
  - `reasonUnavailable(Gym $gym, string $surface, string $method): ?string`
- normalize reads from:
  - `settings.payments.*`
  - fallback `settings.integrations.*`
  - fallback kiosk settings for registration methods
  - `GymPaymentConnection` for GoCardless health

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Unit\\PaymentMethodAvailabilityServiceTest.php`

Expected: PASS with compatibility reads working.

- [ ] **Step 5: Commit**

```bash
git add app/Support/Payments/PaymentMethodAvailabilityService.php app/Support/Payments/PaymentSurface.php app/Http/Controllers/SettingsController.php tests/Unit/PaymentMethodAvailabilityServiceTest.php
git commit -m "feat: add payment surface availability service"
```

### Task 2: Normalize settings view models around the new service

**Files:**
- Modify: `app/Http/Controllers/SettingsController.php`
- Test: `tests/Feature/Settings/PaymentIntegrationSurfaceTest.php`

- [ ] **Step 1: Write the failing feature tests**

Add tests that prove:
- `/settings/integrations` shows GoCardless as remote website/member/kiosk handoff
- `/settings/integrations` shows PayPal as remote-only
- `/settings/integrations` shows Stripe as customer-present card capable rather than kiosk remote checkout copy

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Settings\\PaymentIntegrationSurfaceTest.php`

Expected: FAIL because the page still uses the old flat integrations view model.

- [ ] **Step 3: Implement the controller-side payment cards view model**

Implementation checklist:
- add a dedicated payment card payload for GoCardless / Stripe / PayPal
- include:
  - status
  - health
  - supported surfaces
  - member experience copy
- keep biometric and other integrations separate

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Settings\\PaymentIntegrationSurfaceTest.php`

Expected: PASS for the new integrations view model.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/SettingsController.php tests/Feature/Settings/PaymentIntegrationSurfaceTest.php
git commit -m "feat: add payment integration surface view models"
```

## Chunk 2: Owner-Facing UI Refactor

### Task 3: Redesign `/settings/integrations` into compact payment cards

**Files:**
- Modify: `resources/views/settings/integrations.blade.php`
- Modify: `resources/views/settings/integrations/gocardless-connect.blade.php`
- Test: `tests/Feature/Settings/PaymentIntegrationSurfaceTest.php`

- [ ] **Step 1: Update feature tests for the new UI language**

Assert:
- `Payment Methods` section exists
- `Other Integrations` section exists
- payment cards show surface tags like `Public website`, `Member portal`, `Kiosk handoff`, `Customer-present`

- [ ] **Step 2: Run the tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Settings\\PaymentIntegrationSurfaceTest.php`

Expected: FAIL because the existing Blade still uses the old list layout.

- [ ] **Step 3: Implement the compact card UI**

Implementation checklist:
- payment cards at the top
- other integrations below
- preserve current GoCardless partner connect actions
- keep copy concise and surface-aware

- [ ] **Step 4: Run tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Settings\\PaymentIntegrationSurfaceTest.php`

Expected: PASS with the new UI.

- [ ] **Step 5: Commit**

```bash
git add resources/views/settings/integrations.blade.php resources/views/settings/integrations/gocardless-connect.blade.php tests/Feature/Settings/PaymentIntegrationSurfaceTest.php
git commit -m "feat: redesign payment integrations settings"
```

### Task 4: Refactor kiosk registration payment settings to match member experience

**Files:**
- Modify: `resources/views/settings/kiosk-links.blade.php`
- Modify: `app/Http/Controllers/SettingsController.php`
- Modify: `tests/Feature/KioskRegistrationPaymentMethodControlsTest.php`

- [ ] **Step 1: Write failing kiosk settings tests**

Add tests that prove:
- kiosk registration settings persist `card_present`, `gocardless_handoff`, and `pay_at_reception`
- PayPal is no longer offered as a kiosk registration payment option
- disabling GoCardless globally removes the handoff option

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\KioskRegistrationPaymentMethodControlsTest.php`

Expected: FAIL because kiosk settings still store raw Stripe/PayPal options.

- [ ] **Step 3: Implement the kiosk settings refactor**

Implementation checklist:
- store normalized kiosk registration settings under the new payment surface model
- preserve compatibility reads from existing kiosk settings
- update the form labels and disabled-state messaging

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\KioskRegistrationPaymentMethodControlsTest.php`

Expected: PASS for the new kiosk settings model.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/SettingsController.php resources/views/settings/kiosk-links.blade.php tests/Feature/KioskRegistrationPaymentMethodControlsTest.php
git commit -m "feat: refactor kiosk payment settings by surface"
```

## Chunk 3: Member-Facing Surface Wiring

### Task 5: Wire the public website and member portal to the shared availability rules

**Files:**
- Modify: `app/Http/Controllers/TenantWebsite/WebsiteMembershipCheckoutController.php`
- Modify: `app/Http/Controllers/MemberPortal/MemberBillingController.php`
- Modify: `app/Support/MemberPortal/MemberPortalViewModelBuilder.php`
- Modify: `app/Support/Website/WebsiteViewModelBuilder.php`
- Modify: `resources/views/tenant/templates/membership-checkout.blade.php`
- Modify: `resources/views/member-portal/billing.blade.php`
- Modify: `tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php`
- Modify: `tests/Feature/MemberPortal/MemberGoCardlessBillingTest.php`

- [ ] **Step 1: Write failing feature assertions**

Add coverage that:
- public website only shows methods valid for `public_website`
- member portal only shows methods valid for `member_portal`
- disabling GoCardless via the new settings model removes it from both remote surfaces

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\TenantWebsite\\PublicMembershipGoCardlessCheckoutTest.php tests\\Feature\\MemberPortal\\MemberGoCardlessBillingTest.php`

Expected: FAIL because those surfaces still hardcode direct GoCardless checks.

- [ ] **Step 3: Implement the shared-surface wiring**

Implementation checklist:
- inject/use `PaymentMethodAvailabilityService`
- update view models to expose method metadata instead of raw booleans
- update Blade copy to use normalized surface-aware language

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\TenantWebsite\\PublicMembershipGoCardlessCheckoutTest.php tests\\Feature\\MemberPortal\\MemberGoCardlessBillingTest.php`

Expected: PASS for the shared availability rules.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/TenantWebsite/WebsiteMembershipCheckoutController.php app/Http/Controllers/MemberPortal/MemberBillingController.php app/Support/MemberPortal/MemberPortalViewModelBuilder.php app/Support/Website/WebsiteViewModelBuilder.php resources/views/tenant/templates/membership-checkout.blade.php resources/views/member-portal/billing.blade.php tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php tests/Feature/MemberPortal/MemberGoCardlessBillingTest.php
git commit -m "feat: wire remote payment surfaces through availability service"
```

### Task 6: Add GoCardless phone handoff to kiosk registration

**Files:**
- Modify: `app/Http/Controllers/KioskController.php`
- Modify: `routes/web.php`
- Create: `tests/Feature/KioskGoCardlessHandoffTest.php`
- Modify: `tests/Feature/KioskRegistrationPaymentMethodControlsTest.php`

- [ ] **Step 1: Write the failing kiosk handoff tests**

Add tests that prove:
- a kiosk registration terminal can start a GoCardless handoff when enabled
- the handoff returns a member-device URL / QR payload instead of claiming direct kiosk execution
- kiosk handoff is rejected when GoCardless is disabled or unhealthy

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\KioskGoCardlessHandoffTest.php tests\\Feature\\KioskRegistrationPaymentMethodControlsTest.php`

Expected: FAIL because no kiosk GoCardless handoff path exists yet.

- [ ] **Step 3: Implement the handoff flow**

Implementation checklist:
- add a kiosk registration handoff endpoint
- create or reuse GoCardless billing intents through the shared billing core
- return member-device continuation data suitable for QR/link presentation
- keep the kiosk itself out of direct GoCardless execution

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\KioskGoCardlessHandoffTest.php tests\\Feature\\KioskRegistrationPaymentMethodControlsTest.php`

Expected: PASS for kiosk phone handoff behavior.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/KioskController.php routes/web.php tests/Feature/KioskGoCardlessHandoffTest.php tests/Feature/KioskRegistrationPaymentMethodControlsTest.php
git commit -m "feat: add kiosk gocardless handoff flow"
```

## Chunk 4: Final Verification

### Task 7: Run the cross-surface payment suite and fix regressions

**Files:**
- Verify all touched files

- [ ] **Step 1: Run the focused cross-surface suite**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Unit\PaymentMethodAvailabilityServiceTest.php tests\Feature\Settings\PaymentIntegrationSurfaceTest.php tests\Feature\KioskRegistrationPaymentMethodControlsTest.php tests\Feature\KioskGoCardlessHandoffTest.php tests\Feature\TenantWebsite\PublicMembershipGoCardlessCheckoutTest.php tests\Feature\MemberPortal\MemberGoCardlessBillingTest.php
```

Expected: PASS.

- [ ] **Step 2: Run the broader regression suite**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\Settings\GoCardlessConnectionTest.php tests\Feature\Webhooks\GoCardlessBillingWebhookTest.php tests\Feature\BillingJobsTest.php tests\Feature\MembershipRenewalViaPosTest.php tests\Feature\MembershipCreationTest.php tests\Feature\Gym\GoCardlessMembersConsoleTest.php
```

Expected: PASS with only existing deprecations.

- [ ] **Step 3: Commit**

```bash
git add .
git commit -m "test: finalize payment surface unification coverage"
```
