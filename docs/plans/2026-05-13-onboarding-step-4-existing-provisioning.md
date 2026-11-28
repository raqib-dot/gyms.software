# Onboarding Step 4 Existing Provisioning Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Make owner onboarding Step 4 complete automatically when platform domain/email inbox provisioning already exists.

**Architecture:** Add a small reconciliation method inside `OwnerOnboardingController` that derives Step 4 completion from `Gym` fields and settings. Call it when rendering onboarding and before provisioning Step 4, so existing resources skip Cloudflare/Mailcow calls.

**Tech Stack:** Laravel controller, Blade view state, PHPUnit feature tests, Mockery.

---

### Task 1: Add Failing Tests

**Files:**
- Modify: `tests/Feature/OwnerOnboardingDomainEmailStepTest.php`

**Step 1: Add render auto-complete test**

Create a gym with:

- `subdomain = already`
- `custom_domain = theirgym.com`
- `settings.mail.managed_sender.status = provisioned`
- `settings.mail.managed_sender.address = alreadygym@gyms.software`
- `settings.mail.managed_sender.local_part = alreadygym`
- `settings.mailcow.provisioning.status = provisioned`
- `settings.mailcow.provisioning.reply_mailbox = hello@theirgym.com`
- `settings.mailcow.provisioning.catch_all_alias.goto = hello@theirgym.com`

Act as an onboarding owner and `GET route('owner.onboarding.show')`. Assert the response is OK, the saved badge appears, and the database has `owner_onboarding_wizard.domain_email.completed = true`.

**Step 2: Add submit skip-provisioning test**

Use the same provisioned gym. Bind a `TenantProvisioningService` mock that should not receive `provision`. Submit `POST route('owner.onboarding.step', ['step' => 'domain-email'])` with matching values. Assert redirect success and completed wizard state.

**Step 3: Run tests red**

Run:

```bash
vendor\bin\phpunit --no-coverage --filter "already_provisioned" tests\Feature\OwnerOnboardingDomainEmailStepTest.php
```

Expected: FAIL because Step 4 is not auto-completed and the submit path still calls provisioners.

### Task 2: Implement Existing Provisioning Detection

**Files:**
- Modify: `app/Http/Controllers/OwnerOnboardingController.php`

**Step 1: Add helper method**

Add a private method that accepts `Gym $gym` and current wizard array, checks the existing provisioning state, and returns `[array $wizard, bool $completed]`.

Required existing state:

- non-empty `subdomain`
- `mail.managed_sender.status === provisioned`
- non-empty `mail.managed_sender.address`
- if `custom_domain` is present, `mailcow.provisioning.status === provisioned` and a non-empty `reply_mailbox` or `catch_all_alias.goto`

When complete, write `domain_email.completed`, `subdomain`, `hostname`, `sender_email`, optional `catch_all_mailbox`, and `completed_at`.

**Step 2: Call helper on render**

In `show()`, call the helper after `wizardState($gym)`. If it changes completion, persist the wizard before passing it to the view.

**Step 3: Call helper before Step 4 validation/provisioning**

In `storeStep()` for `domain-email`, call the helper before validation and before duplicate checks/provisioning. If it returns completed, persist and redirect success without calling external provisioners.

### Task 3: Verify

**Files:**
- Test: `tests/Feature/OwnerOnboardingDomainEmailStepTest.php`
- Test: `tests/Feature/MailcowProvisioningServiceTest.php`

**Step 1: Run focused tests**

```bash
vendor\bin\phpunit --no-coverage tests\Feature\OwnerOnboardingDomainEmailStepTest.php tests\Feature\MailcowProvisioningServiceTest.php
```

Expected: all pass.

**Step 2: Run syntax and whitespace checks**

```bash
php -l app\Http\Controllers\OwnerOnboardingController.php
php -l tests\Feature\OwnerOnboardingDomainEmailStepTest.php
git diff --check
```

Expected: no syntax errors or whitespace errors.

**Step 3: Commit and push**

```bash
git add app\Http\Controllers\OwnerOnboardingController.php tests\Feature\OwnerOnboardingDomainEmailStepTest.php docs\plans\2026-05-13-onboarding-step-4-existing-provisioning-design.md docs\plans\2026-05-13-onboarding-step-4-existing-provisioning.md
git commit -m "Pass onboarding email step when already provisioned"
git push origin master
```
