# Design System Mockup Parity Design

## Goal

Adopt the private Gyms Software Design System into production screens with visual parity against the imported static mockups and reference UI kits. This design document defines what "matches the mockup" means before implementation starts.

## Approved Scope

The approved scope is full production adoption:

- Marketing homepage and marketing subpages.
- Owner app shell, dashboard cards, and monitoring station cards.
- Kiosk sign-in, PIN, fingerprint, registration, renewal, plans, assistance, and success cards.
- Auth login screens.

This is not a public design-system browser. The reference library remains private under `resources/design-system/`.

## Source Of Truth

Production must use these files as the visual source of truth:

- `resources/design-system/DESIGN.md`
- `resources/design-system/SKILL.md`
- `resources/design-system/colors_and_type.css`
- `resources/design-system/preview/*.html`
- `resources/design-system/ui_kits/marketing/*`
- `resources/design-system/ui_kits/dashboard/*`
- `resources/design-system/ui_kits/kiosk/*`
- `resources/design-system/ui_kits/auth/*`
- `resources/design-system/scraps/*.jpg`
- `resources/design-system/assets/screenshots/*`

The static references may be opened locally for comparison, but production must not expose `/design-system/` as a public route or public static path.

## Production Architecture

### Token Layer

Shared design tokens belong in `resources/css/app.css` unless a page-specific Blade partial is the existing local pattern. Tokens should cover:

- dark and light surfaces
- brand blue, cyan, green, and semantic states
- border opacity
- glass backgrounds
- radius scale
- elevation and glow
- type scale and labels
- motion timing

### Card Families

Production should implement reusable card families instead of one-off card CSS:

- Marketing platform card.
- Marketing feature/media card.
- Marketing CTA card.
- Dashboard app card.
- Dashboard metric card.
- Dashboard table/list row.
- Kiosk touch card.
- Kiosk biometric card.
- Kiosk form panel.
- Kiosk modal/renewal card.
- Auth login card.

If the static reference includes a card or feature that production needs but does not currently have, create the production card or feature using the closest card family.

### Blade Integration

Marketing and auth screens should keep Laravel Blade data, routes, SEO, forms, CSRF, validation, and localization intact. Styling should move through shared classes or existing partials:

- `resources/views/welcome.blade.php`
- `resources/views/marketing/partials/page-styles.blade.php`
- `resources/views/marketing/partials/home-page-styles.blade.php`
- `resources/views/marketing/partials/navigation.blade.php`
- `resources/views/layouts/public.blade.php`
- `resources/views/auth/*.blade.php`

### React Integration

Dashboard and kiosk screens should recreate the static card language in production React while preserving live state and behavior:

- `resources/js/dashboard-modern.jsx`
- `resources/js/monitoring-station.jsx`
- `resources/js/kiosk/index.tsx`

Shared React card primitives may be introduced if they reduce duplication across production entrypoints. Static demo components from `resources/design-system/` must not be imported directly into the production bundle.

## Visual Matching Contract

A card is not accepted until it matches the nearest static reference across:

- layout and hierarchy
- background and glass/gradient treatment
- border color, opacity, and width
- radius
- shadow, glow, and elevation
- icon tile shape, size, color, and placement
- label, heading, body, metric, and pill typography
- inner panel spacing
- hover, active, focus, loading, and empty states
- responsive behavior
- light and dark versions where applicable

Every adopted card must map to one of:

- an exact static reference pattern
- a documented production variant derived from a static card family

Generic cards are not acceptable where the static kit has a matching pattern.

## Surface Requirements

### Marketing

The homepage platform section must match the static six-module mockup:

- Owner Dashboard
- Member CRM & Leads
- Kiosk & Access Control
- Billing & Direct Debit
- Classes & Scheduling
- Marketing & Retention

The Member CRM & Leads card must use:

- New Members
- Renewals Due
- Enquiries
- Total Members

The touchpoints section must match the static media-card mockup, including the image card, overlay metric card, icon rows, and bottom outcomes strip.

### Dashboard

The owner app must align the shell, topbar, sidebar, metric cards, chart cards, activity cards, class cards, payment cards, member/list cards, quick actions, and monitoring cards with the dashboard UI kit. Live data must remain live.

### Kiosk

Kiosk cards must stay touch-first and Android-tablet friendly. PIN and sign-in controls should keep at least 72px touch targets, and registration actions should keep at least 56px touch targets. Step 2 Address must not show member photo or fingerprint scan.

### Auth

Auth cards must match the static auth references while preserving CSRF, validation, redirects, password reset links, and session behavior.

## Evidence Requirements

Each implementation slice must produce visual evidence:

- reference file or image path
- production screenshot path
- viewport used
- status: Pending, Matched, Variant Accepted, or Blocked
- notes for any intentional production difference

Suggested screenshot output:

- `screenshots/design-parity/marketing-home-desktop.png`
- `screenshots/design-parity/marketing-home-light.png`
- `screenshots/design-parity/dashboard-desktop.png`
- `screenshots/design-parity/kiosk-registration-step-2-tablet.png`
- `screenshots/design-parity/auth-gym-login-mobile.png`

## Verification

Implementation must run these checks before completion:

```powershell
php tools\check_views.php
php artisan view:clear
npm run build
git diff --check
```

Browser checks must cover:

- public marketing pages
- owner dashboard
- monitoring station
- kiosk homepage
- kiosk PIN entry
- kiosk registration Step 1
- kiosk registration Step 2 Address
- renewal required and plans flows
- sign-in success
- admin login
- gym login

Android kiosk screenshots are required for kiosk-facing visual changes when the Android kiosk app or webview experience is affected.
