# Email Consent Split Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Add separate transactional and marketing email consent controls anywhere the platform collects email addresses.

**Architecture:** Store consent in `users.notification_preferences` using a shared helper so account/member flows write consistent consent metadata. Require transactional consent for account, member, checkout, and kiosk registration flows; keep marketing optional and unchecked by default.

**Tech Stack:** Laravel, Blade, PHPUnit/Pest-compatible feature tests, existing `notification_preferences` JSON column.

---

### Task 1: Shared Consent Helper

**Files:**
- Create: `app/Support/EmailConsent.php`
- Test: `tests/Unit/EmailConsentTest.php`

**Steps:**
1. Write a failing unit test proving `EmailConsent::mergePreferences()` records `transactional_opt_in`, `marketing_opt_in`, `email_consent_source`, and `email_consent_collected_at` without deleting unrelated preferences.
2. Run `php artisan test tests/Unit/EmailConsentTest.php` and confirm failure.
3. Implement the helper with `mergePreferences(?array $existing, ?bool $transactional, ?bool $marketing, string $source): array`.
4. Re-run the unit test and confirm pass.

### Task 2: Public Website Checkout

**Files:**
- Modify: `app/Http/Requests/TenantWebsite/StartWebsiteMembershipCheckoutRequest.php`
- Modify: `app/Services/MembershipService.php`
- Modify: `app/Http/Controllers/TenantWebsite/WebsiteMembershipCheckoutController.php`
- Modify: `resources/views/tenant/templates/membership-checkout.blade.php`
- Modify: `resources/views/tenant/templates/boutique/membership-checkout.blade.php`
- Test: `tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php`

**Steps:**
1. Add failing feature coverage that checkout requires `transactional_consent` and stores both consent values in created member preferences.
2. Add request validation `transactional_consent => accepted`, keep `marketing_consent => nullable|boolean`.
3. Pass `transactional_consent` into `findOrCreatePublicWebsiteMember()` and write preferences via `EmailConsent`.
4. Add required transactional checkbox and optional marketing checkbox to both checkout templates.
5. Run targeted checkout tests.

### Task 3: Kiosk Registration

**Files:**
- Modify: `app/Http/Controllers/KioskController.php`
- Modify: `resources/views/kiosk/guest-register.blade.php`
- Modify: `resources/views/kiosk/member-register.blade.php`
- Test: existing kiosk registration tests, plus focused consent assertions where practical.

**Steps:**
1. Add failing kiosk registration test for missing `transactional_consent`.
2. Validate `transactional_consent` as accepted/boolean in registration endpoints.
3. Add transactional checkbox to kiosk registration UI and include it in JS payloads.
4. Store both preferences via `EmailConsent`.
5. Run focused kiosk tests.

### Task 4: Gym Signup And Admin Forms

**Files:**
- Modify: `resources/views/auth/register.blade.php`
- Modify relevant registration controller handling owner signup.
- Modify: `resources/views/admin/users/create.blade.php`
- Modify: `resources/views/members/create.blade.php`
- Modify relevant admin user/member controllers.

**Steps:**
1. Add accepted transactional validation to signup/create requests.
2. Add required transactional checkbox and optional marketing checkbox to create forms.
3. Store preferences via `EmailConsent` on created users/members.
4. Add or update feature tests for owner signup and admin member creation.

### Task 5: Contact Forms

**Files:**
- Modify: `resources/views/tenant/templates/partials/contact-enquiry-form.blade.php`
- Modify: `resources/views/tenant/templates/boutique/contact.blade.php`
- Modify contact/enquiry request/controller.

**Steps:**
1. Require transactional consent for enquiry follow-up.
2. Add optional marketing consent separately.
3. Include both values in the request and any stored/inbound conversation metadata available.
4. Run contact form tests or add one if missing.

### Task 6: Verification

**Commands:**
- `php artisan test tests/Unit/EmailConsentTest.php`
- targeted public checkout tests
- targeted kiosk registration tests
- targeted auth/admin/member tests
- `npm run build` if Blade/asset changes require it

**Expected:** All targeted tests pass, and forms show separate transactional and marketing checkboxes.
