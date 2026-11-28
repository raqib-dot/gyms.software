# Onboarding Two-Step Flow Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Make owner onboarding complete after address and plans, with POS and domain/email removed from the onboarding page.

**Architecture:** Keep `OwnerOnboardingController::storeStep()` support for existing `pos` and `domain-email` posts, but change the wizard render and completion gate to count only address and plans. Remove the POS/domain-email cards and related Blade variables from `resources/views/onboarding/wizard.blade.php`.

**Tech Stack:** Laravel controller, Blade, PHPUnit feature tests, Mockery.

---

### Task 1: Write Failing Tests

**Files:**
- Modify: `tests/Feature/OwnerOnboardingDomainEmailStepTest.php`

**Step 1: Replace the old Step 4 render expectation**

Update the page-render test to assert the onboarding page:

- shows progress `0/2`
- shows address and plans sections
- does not show `3. Activate Sign-In POS`
- does not show `4. Setup Subdomain & Email Setup`
- does not include `subdomain_prefix`, `email_prefix`, or `catch_all_local_part` fields

**Step 2: Replace the custom-domain catch-all render expectation**

Update the custom-domain render test to assert onboarding does not ask for `catch_all_local_part` and does not display the custom-domain catch-all suffix.

**Step 3: Replace the old completion blocker expectation**

Change the completion test so a wizard with only `address.completed = true` and `plans.completed = true` can complete onboarding, redirects to the dashboard, and records `onboarding_completed_at`.

**Step 4: Run tests red**

```bash
vendor\bin\phpunit --no-coverage tests\Feature\OwnerOnboardingDomainEmailStepTest.php
```

Expected: FAIL because the page still renders steps 3 and 4, and completion still requires four steps.

### Task 2: Update Controller Completion Scope

**Files:**
- Modify: `app/Http/Controllers/OwnerOnboardingController.php`

**Step 1: Add required-step constants**

Add:

```php
private const REQUIRED_ONBOARDING_STEPS = [
    'address',
    'plans',
];
```

**Step 2: Stop reconciling domain/email on page render**

Remove the `completeDomainEmailStepFromExistingProvisioning()` call from `show()`.

**Step 3: Use two-step totals**

Pass `count(self::REQUIRED_ONBOARDING_STEPS)` as `totalSteps`.

**Step 4: Count only required steps**

Update `completedSteps()` to count only the required keys.

**Step 5: Gate completion against required step count**

Change the completion guard from hard-coded `4` to `count(self::REQUIRED_ONBOARDING_STEPS)`.

### Task 3: Remove POS and Domain/Email From Wizard UI

**Files:**
- Modify: `resources/views/onboarding/wizard.blade.php`

**Step 1: Remove unused variables**

Remove the POS/domain-email PHP variables that only support the deleted cards.

**Step 2: Remove the Step 3 and Step 4 sections**

Delete the POS card and the domain/email card from the page.

**Step 3: Keep finish button behavior tied to progress**

Leave the finish button condition using `stepsCompleted >= totalSteps`.

### Task 4: Verify

**Files:**
- Test: `tests/Feature/OwnerOnboardingDomainEmailStepTest.php`
- Test: related onboarding completion/provisioning files

**Step 1: Run focused tests**

```bash
vendor\bin\phpunit --no-coverage tests\Feature\OwnerOnboardingDomainEmailStepTest.php
```

Expected: all pass.

**Step 2: Run related onboarding tests**

```bash
vendor\bin\phpunit --no-coverage tests\Feature\OwnerOnboardingDomainEmailStepTest.php tests\Feature\OwnerOnboardingPendingNodeHandoffTest.php tests\Feature\OwnerOnboardingStripeSubscriptionProvisioningTest.php
```

Expected: all pass.

**Step 3: Run syntax and whitespace checks**

```bash
php -l app\Http\Controllers\OwnerOnboardingController.php
php -l resources\views\onboarding\wizard.blade.php
php -l tests\Feature\OwnerOnboardingDomainEmailStepTest.php
git diff --check
```

Expected: no syntax or whitespace errors.
