# Instant PIN Check-In Implementation Plan

**Goal:** Make kiosk PIN check-in feel instant by showing success as soon as the server confirms access, while uploading the webcam audit photo in the background.

**Architecture:** Keep server-side PIN validation and check-in creation unchanged. Update the kiosk client so successful PIN responses queue the existing webcam capture asynchronously instead of awaiting it before showing success. Remove the small React kiosk auto-submit delay for parity.

**Tech Stack:** Laravel Blade inline JavaScript, React/TypeScript kiosk shell, PHPUnit source-level regression tests.

---

### Task 1: Regression Test

**Files:**
- Modify: `tests/Feature/KioskMissingPhotoCaptureScreenScriptTest.php`

**Step 1:** Add a test that extracts the `submitPin()` function from `resources/views/kiosk/check-in.blade.php`.

**Step 2:** Assert the function calls `queueCheckInAuditPhoto(checkInId);`, then calls `showSuccess(data);`, and no longer awaits `captureAndAttachCheckInPhoto(checkInId);`.

**Step 3:** Run `vendor/bin/phpunit --no-coverage tests/Feature/KioskMissingPhotoCaptureScreenScriptTest.php` and verify it fails before implementation.

### Task 2: Blade Kiosk Fast PIN Success

**Files:**
- Modify: `resources/views/kiosk/check-in.blade.php`

**Step 1:** Add a small `queueCheckInAuditPhoto(checkInId)` helper that calls `captureAndAttachCheckInPhoto(checkInId).catch(...)`.

**Step 2:** Replace the successful PIN path's awaited photo capture with the background helper before `showSuccess(data)`.

**Step 3:** Keep failed PIN audit capture behavior intact.

### Task 3: React Kiosk PIN Auto Submit

**Files:**
- Modify: `resources/js/kiosk/index.tsx`

**Step 1:** Replace the 80ms timer in the check-in PIN auto-submit effect with immediate `void submit('pin');`.

**Step 2:** Keep the duplicate-submit guard using `lastAutoSubmittedPinRef`.

### Task 4: Verification

Run:

```bash
vendor/bin/phpunit --no-coverage tests/Feature/KioskMissingPhotoCaptureScreenScriptTest.php
vendor/bin/pint --test tests/Feature/KioskMissingPhotoCaptureScreenScriptTest.php
git diff --check
```
