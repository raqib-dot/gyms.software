# React Kiosk PIN Overlay Implementation Plan

**Goal:** Move React sign-in kiosk PIN entry into a focused overlay opened from the PIN sign-in option.

**Architecture:** Keep the existing PIN validation, auto-submit, and success/error API flow in `AccessScreen`. Add a small `PinEntryOverlay` component around the existing `PinPad`, wire the Galaxy sign-in PIN method card to open it, and close the overlay on successful/renewal/photo-capture outcomes while leaving it open for validation errors.

**Tech Stack:** React 19, TypeScript, Vite, Laravel PHPUnit source-level tests.

---

### Task 1: Regression Test

**Files:**
- Modify: `tests/Feature/KioskReactShellTest.php`

Add a source-level test asserting the React kiosk bundle contains `PinEntryOverlay`, `data-kiosk-pin-overlay`, `role="dialog"`, and opens the PIN overlay from the Galaxy PIN method option.

### Task 2: Overlay Component

**Files:**
- Modify: `resources/js/kiosk/index.tsx`

Add `PinEntryOverlay` using the existing `PinPad`, `PrimaryButton`, and `StatusPanel` components.

### Task 3: Galaxy Sign-In Wiring

**Files:**
- Modify: `resources/js/kiosk/index.tsx`

Track `pinOverlayOpen` in `AccessScreen`, pass open/close handlers to `GalaxyCheckInScreen`, open the overlay when the PIN method card is selected, and close it after successful non-error outcomes.

### Task 4: Verification

Run:

```bash
vendor/bin/phpunit --no-coverage tests/Feature/KioskReactShellTest.php
npm run build
vendor/bin/pint --test tests/Feature/KioskReactShellTest.php
git diff --check
```
