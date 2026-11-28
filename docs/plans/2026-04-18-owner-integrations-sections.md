# Owner Integrations Sections Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Restructure the gym owner integrations page into clearer sections with admin-style presentation, split email into separate inbound/outbound save surfaces, and keep all existing values and integration behavior intact.

**Architecture:** Reuse the current owner integrations controller data and existing settings keys. Keep the existing payment provider and SES persistence flows, but split the owner view into clearer section cards and use hidden passthrough fields so saving inbound or outbound email does not wipe the other SES values.

**Tech Stack:** Laravel, Blade, PHPUnit feature tests, existing owner settings routes/controllers

---

### Task 1: Lock the owner-surface expectations in tests

**Files:**
- Modify: `tests/Feature/Settings/PaymentIntegrationSurfaceTest.php`

**Step 1: Write the failing test**
- Add assertions for:
  - `Access Control Integrations`
  - `Biometric Service Engine`
  - `Email Integration`
  - `Inbound Emails`
  - `Outbound Emails`
  - continued visibility of `BYOD`

**Step 2: Run test to verify it fails**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Settings\PaymentIntegrationSurfaceTest.php`

Expected: FAIL because the old headings are still rendered.

**Step 3: Write minimal implementation**
- Update the owner integrations Blade and translations to render the approved headings and sections.

**Step 4: Run test to verify it passes**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Settings\PaymentIntegrationSurfaceTest.php`

Expected: PASS for the updated surface assertions.

### Task 2: Protect split SES saves

**Files:**
- Modify: `tests/Feature/Settings/GymSesIntegrationTest.php`
- Modify: `resources/views/settings/integrations.blade.php`

**Step 1: Write the failing test**
- Add a feature test proving an owner can submit the inbound form without losing outbound sender values.
- Add a feature test proving an owner can submit the outbound form without losing inbound mode values.

**Step 2: Run test to verify it fails**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Settings/GymSesIntegrationTest.php`

Expected: FAIL because the current page uses one combined SES form.

**Step 3: Write minimal implementation**
- Split the owner email UI into two forms.
- Keep the existing `settings.integrations.ses.update` route and controller.
- Pass the untouched SES fields as hidden inputs in each form so the single update action preserves the rest of the SES state.

**Step 4: Run test to verify it passes**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Settings/GymSesIntegrationTest.php`

Expected: PASS for the new split-form behavior.

### Task 3: Polish the owner integrations layout

**Files:**
- Modify: `resources/views/settings/integrations.blade.php`
- Modify: `lang/en/pages/settings_integrations.php`

**Step 1: Write the failing test**
- Extend the surface test to expect the new section labels and admin-style grouping.

**Step 2: Run test to verify it fails**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Settings\PaymentIntegrationSurfaceTest.php`

Expected: FAIL before the layout refresh is complete.

**Step 3: Write minimal implementation**
- Rebuild the owner page sections using the same visual language as the admin integrations page.
- Present Cloudflared tunnel details in cleaner summary rows/tiles.
- Keep BYOD and API access visible below the new access-control and email sections.

**Step 4: Run test to verify it passes**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Settings\PaymentIntegrationSurfaceTest.php`

Expected: PASS with the refreshed owner layout.

### Task 4: Verify the focused regression suite

**Files:**
- Modify as needed based on test outcomes

**Step 1: Run the focused suite**

Run:
- `vendor\bin\phpunit --no-coverage tests\Feature\Settings\PaymentIntegrationSurfaceTest.php`
- `vendor\bin\phpunit --no-coverage tests\Feature\Settings\GymSesIntegrationTest.php`
- `vendor\bin\phpunit --no-coverage --filter test_integrations_page_hides_legacy_raw_token_form_and_uses_partner_connect_copy tests\Feature\Settings\GoCardlessConnectionTest.php`

**Step 2: Fix regressions**
- Adjust the view/copy only where needed to preserve existing owner payment integration behavior.

**Step 3: Re-run the focused suite**
- Ensure all targeted tests pass cleanly.
