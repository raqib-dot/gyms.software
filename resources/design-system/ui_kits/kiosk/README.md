# Kiosk UI Kit — gyms.software

Member-facing check-in surface designed for a wall-mounted tablet at the gym's front desk. Recreates the structure of `resources/views/kiosk/check-in.blade.php` and related Blade templates.

## Surface
- Big white tiles on a white-or-blue background — touch targets ≥ 130px.
- The brand blue is reserved for the primary "Fingerprint" path — it's the fastest happy-path.
- All copy is **sentence case, member-friendly** ("Place your finger on the reader", not "Initiate biometric authentication").

## Components

- `KioskHeader.jsx` — gym logo, location, current time, language pill
- `SignInGrid.jsx` — 4-up large tiles: Fingerprint, QR, PIN, Guest
- `FingerprintPrompt.jsx` — pulsing scanner panel
- `PinPad.jsx` — 4-digit PIN entry with on-screen number pad
- `WelcomeBack.jsx` — success state with member name + plan
- `FeedbackPrompt.jsx` — post-check-in 1-tap rating

## Click-thru
Start on the sign-in grid → tap Fingerprint or PIN → land on Welcome Back → tap a rating to see Feedback acknowledgement. Back button returns to the grid.
