# Custom Catch-All Email Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Let a gym choose the mailbox local part used as the catch-all destination when provisioning Mailcow for its custom domain.

**Architecture:** Extend the existing owner onboarding domain/email step to accept an optional `catch_all_local_part` value. Pass that value into `MailcowProvisioningService::provisionTenantDomain`, where tenant-domain provisioning already creates the mailbox and catch-all alias metadata.

**Tech Stack:** Laravel controllers, Blade views, Mailcow provisioning service, HTTP fakes, PHPUnit feature tests.

---

### Task 1: Add Failing Owner Onboarding Test

**Files:**
- Modify: `tests/Feature/OwnerOnboardingDomainEmailStepTest.php`

**Step 1: Write the failing test**

Add a test proving that an onboarding owner with `custom_domain = theirgym.com` can submit `catch_all_local_part = hello` on the `domain-email` step and Mailcow receives:

- `add/mailbox` with `local_part = hello` and `domain = theirgym.com`
- `add/alias` with `address = @theirgym.com` and `goto = hello@theirgym.com`

Assert `gym.settings.mailcow.provisioning.reply_mailbox` and `catch_all_alias.goto` are both `hello@theirgym.com`.

**Step 2: Run test to verify it fails**

Run:

```bash
vendor\bin\phpunit --no-coverage --filter "test_step_four_provisions_custom_domain_catch_all_inbox" tests\Feature\OwnerOnboardingDomainEmailStepTest.php
```

Expected: FAIL because the request value is ignored and Mailcow still points catch-all to `reply@theirgym.com`.

### Task 2: Implement Service Support

**Files:**
- Modify: `app/Services/MailcowProvisioningService.php`

**Step 1: Add an optional parameter**

Change `provisionTenantDomain(Gym $gym)` and `ensureTenantDomain(Gym $gym)` to accept `?string $catchAllLocalPart = null`.

**Step 2: Normalize and use the local part**

Inside `ensureDomainProvisioned`, compute the target local part from the optional value. If blank, fall back to `replyLocalPart()`. Include that target local part in the mailbox list and set:

```php
'reply_mailbox' => $catchAllLocalPart.'@'.$domain,
'catch_all_alias' => [
    'address' => '@'.$domain,
    'goto' => $catchAllLocalPart.'@'.$domain,
],
```

**Step 3: Run the focused service tests**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\MailcowProvisioningServiceTest.php
```

Expected: existing default `reply@domain` assertions still pass.

### Task 3: Wire Owner Onboarding UI and Controller

**Files:**
- Modify: `app/Http/Controllers/OwnerOnboardingController.php`
- Modify: `resources/views/onboarding/wizard.blade.php`

**Step 1: Add request validation**

In the `domain-email` step, accept:

```php
'catch_all_local_part' => [
    'nullable',
    'string',
    'max:60',
    'regex:/^[A-Za-z0-9]+$/',
],
```

**Step 2: Pass it into provisioning**

After managed sender provisioning succeeds, call:

```php
app(MailcowProvisioningService::class)->provisionTenantDomain($gym->fresh(), $catchAllLocalPart);
```

Only call this when the gym has a custom domain. If provisioning fails, return to onboarding with the Mailcow error.

**Step 3: Persist wizard summary**

Store `domain_email.catch_all_mailbox` from the provisioning result when present.

**Step 4: Add the Blade field**

Show a `catch_all_local_part` input in step 4 when `$gym->custom_domain` is set. Default the value from existing `mailcow.provisioning.reply_mailbox` or `reply`.

### Task 4: Verify and Commit

**Files:**
- Test: `tests/Feature/OwnerOnboardingDomainEmailStepTest.php`
- Test: `tests/Feature/MailcowProvisioningServiceTest.php`

**Step 1: Run targeted tests**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\OwnerOnboardingDomainEmailStepTest.php tests\Feature\MailcowProvisioningServiceTest.php
```

Expected: all tests pass.

**Step 2: Run syntax and whitespace checks**

Run:

```bash
php -l app\Http\Controllers\OwnerOnboardingController.php
php -l app\Services\MailcowProvisioningService.php
php -l tests\Feature\OwnerOnboardingDomainEmailStepTest.php
git diff --check
```

Expected: no syntax errors and no whitespace errors.

**Step 3: Commit**

```bash
git add app\Http\Controllers\OwnerOnboardingController.php app\Services\MailcowProvisioningService.php resources\views\onboarding\wizard.blade.php tests\Feature\OwnerOnboardingDomainEmailStepTest.php docs\plans\2026-05-13-custom-catch-all-email-design.md docs\plans\2026-05-13-custom-catch-all-email.md
git commit -m "Add custom Mailcow catch-all inbox"
```
