# SMS Alpha Sender ID Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Add Twilio alphanumeric sender ID support with per-country registration tracking, gym configuration, admin review tooling, and Messaging Service-based outbound sending.

**Architecture:** Store platform country support in a separate catalog, store gym alpha sender configuration plus per-country registration state in tenant data, route outbound sends through Twilio Messaging Services, and keep phone-number fallback for unsupported or unapproved destinations.

**Tech Stack:** Laravel, Blade, PHPUnit, Twilio PHP SDK, tenant storage models

---

### Task 1: Add failing tests for sender routing

**Files:**
- Modify: `tests/Feature/Sms/SendTest.php`
- Modify: `tests/Feature/Sms/MemberPhoneVerificationTest.php`

**Step 1: Write the failing tests**

- Add a test proving member SMS uses `messagingServiceSid` when present.
- Add a test proving OTP SMS uses `messagingServiceSid` when present.
- Add assertions for expected sender mode metadata.

**Step 2: Run test to verify it fails**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Sms\\SendTest.php tests\\Feature\\Sms\\MemberPhoneVerificationTest.php`

Expected: FAIL because current code still calls `sendSms($from, $to, $body)`.

**Step 3: Write minimal implementation**

- Refactor Twilio sending so outbound SMS can use a Messaging Service SID.
- Update send services to pass Messaging Service context.

**Step 4: Run test to verify it passes**

Run the same command and confirm the new sender-routing tests pass.

### Task 2: Add failing tests for alpha sender data model and requests

**Files:**
- Create: `tests/Feature/Sms/AlphaSenderSettingsTest.php`
- Create: `tests/Feature/Admin/AdminSmsAlphaSenderRegistrationsTest.php`

**Step 1: Write the failing tests**

- Gym owner can save an alpha sender ID on the SMS addon page.
- Gym owner can request registration for preregistration countries.
- Admin can review and approve or reject requests.

**Step 2: Run test to verify it fails**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Sms\\AlphaSenderSettingsTest.php tests\\Feature\\Admin\\AdminSmsAlphaSenderRegistrationsTest.php`

Expected: FAIL because tables, routes, and controllers do not exist yet.

**Step 3: Write minimal implementation**

- Add migrations, models, routes, and controller actions for alpha sender settings and registrations.

**Step 4: Run test to verify it passes**

Run the same command and confirm all new workflow tests pass.

### Task 3: Add platform country catalog and seed data

**Files:**
- Create: `app/Models/SmsAlphaSenderCountry.php`
- Create: `database/migrations/<timestamp>_create_sms_alpha_sender_countries_table.php`
- Create: `database/seeders/SmsAlphaSenderCountrySeeder.php`

**Step 1: Write the failing test**

- Add a test that required countries and unsupported countries are available in the catalog.

**Step 2: Run test to verify it fails**

Expected: FAIL because the table and seed do not exist.

**Step 3: Write minimal implementation**

- Add the catalog table and seed it from the approved list.

**Step 4: Run test to verify it passes**

- Re-run the catalog test and confirm expected rows exist.

### Task 4: Implement Twilio alpha sender sync

**Files:**
- Modify: `app/Services/TwilioService.php`
- Create: `app/Services/SmsAlphaSenderService.php`

**Step 1: Write the failing test**

- Add tests for creating the default alpha sender and a destination alpha sender when a registration is approved.

**Step 2: Run test to verify it fails**

Expected: FAIL because there is no sync service or Twilio API wrapper for alpha senders.

**Step 3: Write minimal implementation**

- Add Twilio service helpers for alpha sender CRUD.
- Add orchestration service for addon sync.

**Step 4: Run test to verify it passes**

- Confirm default and destination sync tests pass.

### Task 5: Build owner UI

**Files:**
- Modify: `app/Http/Controllers/Addons/SmsController.php`
- Modify: `resources/views/addons/sms/index.blade.php`
- Create: `resources/views/addons/sms/partials/alpha-sender.blade.php`

**Step 1: Write the failing test**

- Add feature coverage that the SMS addon screen shows alpha sender configuration and country statuses.

**Step 2: Run test to verify it fails**

Expected: FAIL because no UI is rendered for this feature.

**Step 3: Write minimal implementation**

- Add controller data loading and the new Blade partial.

**Step 4: Run test to verify it passes**

- Confirm the UI test passes.

### Task 6: Build admin UI

**Files:**
- Modify: `routes/web.php`
- Modify: `app/Http/Controllers/Admin/AdminSmsPackagesController.php`
- Modify: `resources/views/admin/sms-packages/index.blade.php`
- Create: `resources/views/admin/sms-packages/alpha-sender-countries.blade.php`
- Create: `resources/views/admin/sms-packages/alpha-sender-registrations.blade.php`

**Step 1: Write the failing test**

- Add feature tests that admin SMS packages exposes the new country and registration pages.

**Step 2: Run test to verify it fails**

Expected: FAIL because routes and views are missing.

**Step 3: Write minimal implementation**

- Add routes, controller methods, counts, and Blade pages.

**Step 4: Run test to verify it passes**

- Confirm the admin page tests pass.

### Task 7: Extend message status handling

**Files:**
- Modify: `app/Http/Controllers/Webhooks/TwilioWebhookController.php`
- Modify: `app/Services/SmsAddonService.php`
- Modify: `app/Models/SmsMessage.php`
- Create: `tests/Feature/Sms/TwilioStatusWebhookTest.php`

**Step 1: Write the failing test**

- Add a webhook test proving Twilio error code and message are stored.

**Step 2: Run test to verify it fails**

Expected: FAIL because current status webhook only stores message status.

**Step 3: Write minimal implementation**

- Add error fields and persist them on webhook status callbacks.

**Step 4: Run test to verify it passes**

- Confirm the webhook test passes.

### Task 8: Run focused verification

**Files:**
- Modify: any touched files as needed

**Step 1: Run focused SMS test suite**

Run:

`vendor\\bin\\phpunit --no-coverage tests\\Feature\\Sms\\SendTest.php tests\\Feature\\Sms\\MemberPhoneVerificationTest.php tests\\Feature\\Sms\\AlphaSenderSettingsTest.php tests\\Feature\\Sms\\TwilioStatusWebhookTest.php tests\\Feature\\Admin\\AdminSmsAlphaSenderRegistrationsTest.php`

Expected: PASS

**Step 2: Run targeted admin regression tests**

Run:

`vendor\\bin\\phpunit --no-coverage tests\\Feature\\Admin\\AdminSmsPackagesAccessTest.php`

Expected: PASS

**Step 3: Refactor lightly if needed**

- Remove duplication.
- Keep all tests green.
