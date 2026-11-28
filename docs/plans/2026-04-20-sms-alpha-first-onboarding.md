# SMS Alpha-First Onboarding Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Make supported Reach gyms provision and use SMS through alphanumeric sender IDs by default, while keeping phone-number purchase visible only for unsupported regions.

**Architecture:** Detect the gym's normalized country and Reach feature state in the SMS addon controller, branch the onboarding UI accordingly, add a Twilio Messaging Service-only provisioning path for supported Reach gyms, and relax outbound send requirements so an active Messaging Service can send without a purchased number. Keep inbound behavior tied to real numbers.

**Tech Stack:** Laravel, Blade, PHPUnit, Twilio PHP SDK, existing SMS addon services and models

---

### Task 1: Add failing onboarding visibility tests

**Files:**
- Modify: `tests/Feature/Addons/SmsAddonAccessTest.php`

**Step 1: Write the failing tests**

- Add a test where a Reach-enabled gym in a supported alpha region sees alpha-first onboarding and does not see `Buy a number`.
- Add a test where a gym in an unsupported region still sees `Buy a number`.
- Add a test where a supported-region gym without Reach still sees `Buy a number`.

**Step 2: Run test to verify it fails**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Addons\\SmsAddonAccessTest.php`

Expected: FAIL because the controller and view do not yet branch on alpha support plus Reach.

**Step 3: Write minimal implementation**

- Load normalized country support state in `SmsController@index()`.
- Pass booleans into the view.
- Update the onboarding partial selection in `resources/views/addons/sms/index.blade.php`.

**Step 4: Run test to verify it passes**

Run the same command and confirm the new onboarding visibility assertions pass.

**Step 5: Commit**

```bash
git add tests/Feature/Addons/SmsAddonAccessTest.php app/Http/Controllers/Addons/SmsController.php resources/views/addons/sms/index.blade.php
git commit -m "test: cover sms alpha-first onboarding visibility"
```

### Task 2: Add failing test for alpha-first provisioning

**Files:**
- Create: `tests/Feature/Sms/AlphaOnboardingProvisioningTest.php`
- Modify: `app/Services/TwilioService.php`
- Modify: `app/Http/Controllers/Addons/SmsController.php`

**Step 1: Write the failing test**

- Add a feature test that posts a new alpha-first provisioning action for a supported Reach gym.
- Assert the addon becomes active, stores a Messaging Service SID, and has no phone number or Stripe number subscription item.

**Step 2: Run test to verify it fails**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Sms\\AlphaOnboardingProvisioningTest.php`

Expected: FAIL because there is no owner route or Twilio helper for Messaging Service-only provisioning.

**Step 3: Write minimal implementation**

- Add a Twilio helper to create a Messaging Service without purchasing a number.
- Add a new owner controller action and route to provision an alpha-ready addon.
- Persist the active addon with `twilio_messaging_service_sid` and blank phone-number fields.

**Step 4: Run test to verify it passes**

Run the same command and confirm provisioning passes.

**Step 5: Commit**

```bash
git add tests/Feature/Sms/AlphaOnboardingProvisioningTest.php app/Services/TwilioService.php app/Http/Controllers/Addons/SmsController.php routes/web.php
git commit -m "feat: add alpha-first sms addon provisioning"
```

### Task 3: Add failing tests for Messaging Service-only outbound sends

**Files:**
- Modify: `tests/Feature/Sms/SendTest.php`
- Modify: `tests/Feature/Sms/MemberPhoneVerificationTest.php`
- Modify: `app/Models/GymSmsAddon.php`
- Modify: `app/Services/SmsAddonService.php`
- Modify: `app/Services/MemberPhoneVerificationService.php`

**Step 1: Write the failing tests**

- Add a test proving member SMS succeeds when the addon has a Messaging Service SID but no phone number.
- Add a test proving OTP SMS succeeds when the addon has a Messaging Service SID but no phone number.

**Step 2: Run test to verify it fails**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Sms\\SendTest.php tests\\Feature\\Sms\\MemberPhoneVerificationTest.php`

Expected: FAIL with `No active SMS number configured.` because current services still require `hasNumber()`.

**Step 3: Write minimal implementation**

- Update addon send-capability checks so Messaging Service-only addons can send.
- Change service guards in `SmsAddonService` and `MemberPhoneVerificationService` to accept an active Messaging Service SID.
- Preserve message logging, using an empty or nullable `from_number` when the send is Messaging Service-only.

**Step 4: Run test to verify it passes**

Run the same command and confirm the new Messaging Service-only tests pass.

**Step 5: Commit**

```bash
git add tests/Feature/Sms/SendTest.php tests/Feature/Sms/MemberPhoneVerificationTest.php app/Models/GymSmsAddon.php app/Services/SmsAddonService.php app/Services/MemberPhoneVerificationService.php
git commit -m "feat: allow sms sending through messaging-service-only addons"
```

### Task 4: Add failing UI test for active addon without number

**Files:**
- Modify: `tests/Feature/Addons/SmsAddonAccessTest.php`
- Modify: `resources/views/addons/sms/partials/active.blade.php`

**Step 1: Write the failing test**

- Add a feature test proving an active addon with no number renders cleanly and explains the outbound-only limitation.

**Step 2: Run test to verify it fails**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Addons\\SmsAddonAccessTest.php`

Expected: FAIL because the active view currently assumes `twilio_phone_number` always exists and labels the setup as an SMS line.

**Step 3: Write minimal implementation**

- Update the active partial wording from `Active SMS line` to neutral setup wording.
- Render a friendly fallback when there is no purchased number.
- Add explanatory copy about replies and inbound `STOP` requiring a number.

**Step 4: Run test to verify it passes**

Run the same command and confirm the active-addon UI test passes.

**Step 5: Commit**

```bash
git add tests/Feature/Addons/SmsAddonAccessTest.php resources/views/addons/sms/partials/active.blade.php
git commit -m "feat: support alpha-first active sms addon ui"
```

### Task 5: Normalize gym country for alpha support checks

**Files:**
- Modify: `app/Services/SmsAlphaSenderCatalog.php`
- Modify: `app/Http/Controllers/Addons/SmsController.php`
- Test: `tests/Feature/Addons/SmsAddonAccessTest.php`

**Step 1: Write the failing test**

- Add coverage for gyms stored as `GB` and gyms stored as `United Kingdom`, both resolving to the supported alpha path.

**Step 2: Run test to verify it fails**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Addons\\SmsAddonAccessTest.php`

Expected: FAIL because the current controller does not normalize gym country against the alpha catalog.

**Step 3: Write minimal implementation**

- Add a reusable country-normalization helper in `SmsAlphaSenderCatalog`.
- Use it in `SmsController@index()` and the new alpha provisioning action.
- Fail safe to unsupported behavior if normalization does not resolve confidently.

**Step 4: Run test to verify it passes**

Run the same command and confirm normalization coverage passes.

**Step 5: Commit**

```bash
git add tests/Feature/Addons/SmsAddonAccessTest.php app/Services/SmsAlphaSenderCatalog.php app/Http/Controllers/Addons/SmsController.php
git commit -m "feat: normalize gym country for sms alpha support checks"
```

### Task 6: Run focused verification

**Files:**
- Modify: any touched files as needed

**Step 1: Run addon and SMS feature tests**

Run:

`vendor\\bin\\phpunit --no-coverage tests\\Feature\\Addons\\SmsAddonAccessTest.php tests\\Feature\\Sms\\AlphaOnboardingProvisioningTest.php tests\\Feature\\Sms\\SendTest.php tests\\Feature\\Sms\\MemberPhoneVerificationTest.php`

Expected: PASS

**Step 2: Run alpha sender workflow regression tests**

Run:

`vendor\\bin\\phpunit --no-coverage tests\\Feature\\Sms\\AlphaSenderSettingsTest.php tests\\Feature\\Admin\\AdminSmsAlphaSenderRegistrationsTest.php tests\\Feature\\Admin\\AdminSmsPackagesAccessTest.php`

Expected: PASS

**Step 3: Refactor lightly if needed**

- Remove duplication in controller/view branching.
- Keep behavior changes minimal.
- Re-run the focused tests if anything changes.

**Step 4: Commit**

```bash
git add app/Http/Controllers/Addons/SmsController.php app/Services/TwilioService.php app/Services/SmsAddonService.php app/Services/MemberPhoneVerificationService.php app/Services/SmsAlphaSenderCatalog.php app/Models/GymSmsAddon.php resources/views/addons/sms/index.blade.php resources/views/addons/sms/partials/active.blade.php resources/views/addons/sms/partials/no-number.blade.php resources/views/addons/sms/partials/alpha-sender.blade.php tests/Feature/Addons/SmsAddonAccessTest.php tests/Feature/Sms/AlphaOnboardingProvisioningTest.php tests/Feature/Sms/SendTest.php tests/Feature/Sms/MemberPhoneVerificationTest.php
git commit -m "feat: default supported reach gyms to sms alpha onboarding"
```
