# Implementation Plan: Production Design System Adoption

**Branch**: `001-design-system-adoption` | **Date**: 2026-05-21 | **Spec**: `specs/001-design-system-adoption/spec.md`
**Input**: Feature specification from `specs/001-design-system-adoption/spec.md`

## Summary

Adopt the imported non-public design system reference into production marketing, owner dashboard, kiosk, and auth surfaces. The static reference lives under `resources/design-system/` and must not be exposed as a public URL; production pages must match the static card systems and add missing cards or feature blocks where those references represent product capabilities that should appear in production.

This is a production visual adoption plan, not a second static import. Existing Laravel routes, Blade data, React behavior, kiosk hardware flows, auth flows, billing, email, and APIs must keep working.

The approved parity design lives in `docs/plans/2026-05-21-design-system-mockup-parity-design.md`. The execution plan lives in `docs/plans/2026-05-21-design-system-mockup-parity.md`.

## Technical Context

**Language/Version**: PHP/Laravel Blade, React/TypeScript/JavaScript, CSS, Vite
**Primary Dependencies**: Laravel views, React entrypoints, Vite build pipeline, existing app CSS
**Storage**: Existing database and APIs unchanged
**Testing**: `php tools\check_views.php`, `php artisan view:clear`, `npm run build`, browser smoke checks, Android kiosk visual checks where needed
**Target Platform**: Web app, owner dashboard, public marketing site, Android kiosk webview
**Project Type**: Laravel web app with Blade and React frontends
**Performance Goals**: Keep marketing pages fast, keep kiosk interactions immediate, keep dashboard rendering smooth with live data
**Constraints**: Do not expose the static reference under `public/` or a public route; do not import demo static components directly if that would break production data or behavior; preserve kiosk touch targets and biometric workflows
**Scale/Scope**: Public marketing pages, dashboard shell/cards, kiosk React flow cards, auth screens

## Constitution Check

*GATE: Must pass before production edits.*

- **Clean Code Discipline**: PASS. Use shared tokens and reusable card classes/components rather than scattering more one-off card CSS.
- **Delightful User Experience**: PASS. The adoption must improve clarity, hierarchy, touch targets, and professional polish.
- **Modern, Sleek Design**: PASS. Static design-system cards are the source of truth for premium visual language.
- **Testing & Reliability**: PASS. Every surface needs build/view/browser checks; kiosk changes need tablet checks.
- **Performance & Smoothness**: PASS. Avoid heavy runtime effects. Keep animations subtle and CSS-driven.

## Project Structure

### Documentation

```text
specs/001-design-system-adoption/
|-- spec.md
|-- plan.md
`-- tasks.md
```

### Static Reference Source

```text
resources/design-system/
|-- index.html
|-- colors_and_type.css
|-- preview/
|-- assets/
`-- ui_kits/
    |-- marketing/
    |-- dashboard/
    |-- kiosk/
    `-- auth/
```

### Production Source Targets

```text
resources/views/
|-- welcome.blade.php
|-- marketing/
|   |-- features.blade.php
|   |-- solutions.blade.php
|   |-- customers.blade.php
|   |-- resources.blade.php
|   |-- infrastructure-page.blade.php
|   `-- partials/
|       |-- navigation.blade.php
|       `-- page-styles.blade.php
|-- layouts/
|   |-- app.blade.php
|   |-- kiosk.blade.php
|   |-- public.blade.php
|   `-- partials/
|       |-- sidebar.blade.php
|       `-- header.blade.php
|-- auth/
`-- kiosk/

resources/js/
|-- dashboard-modern.jsx
|-- monitoring-station.jsx
`-- kiosk/index.tsx

resources/css/
`-- app.css
```

**Structure Decision**: Keep the static reference in `resources/design-system/` as an internal repo reference only. Add production token/card styles in existing CSS and Blade/React targets so the app adopts the reference while preserving live behavior.

## Mockup Parity Architecture

### 1. Reference Inventory

Before production edits, audit these private references and add them to `specs/001-design-system-adoption/card-parity-checklist.md`:

- `resources/design-system/ui_kits/marketing/*`
- `resources/design-system/ui_kits/dashboard/*`
- `resources/design-system/ui_kits/kiosk/*`
- `resources/design-system/ui_kits/auth/*`
- `resources/design-system/preview/*.html`
- `resources/design-system/scraps/*.jpg`
- `resources/design-system/assets/screenshots/*`

Each production surface must map to a static HTML/JSX/CSS reference and, where useful, a screenshot or scrap image.

### 2. Production Token And Card Layer

Production token and card code may be added in:

- `resources/css/app.css` for global tokens, shared card families, dashboard/kiosk/auth primitives, and Vite-managed CSS.
- `resources/views/marketing/partials/page-styles.blade.php` for marketing-specific classes already scoped to marketing pages.
- `resources/views/marketing/partials/home-page-styles.blade.php` for homepage-only layout rules that would be noisy globally.
- `resources/js/dashboard-modern.jsx` and `resources/js/monitoring-station.jsx` for dashboard React card primitives if a shared module would add unnecessary indirection.
- `resources/js/kiosk/index.tsx` for kiosk-local card primitives because many kiosk flows share one entrypoint and must preserve tight behavior coupling.

Static demo components under `resources/design-system/` must not be imported directly into production bundles.

### 3. Surface Slices

Adopt visual parity in independently verifiable slices:

1. Marketing homepage platform, touchpoints, outcomes, and CTA cards.
2. Marketing subpage cards and header/navigation.
3. Owner dashboard shell, dashboard cards, and monitoring station.
4. Kiosk cards and flows.
5. Auth screens.

Each slice must create missing production cards or features when the static reference defines a relevant pattern that production lacks.

### 4. Screenshot Evidence

Use `screenshots/design-parity/` for evidence. Suggested names:

- `marketing-home-desktop.png`
- `marketing-home-light.png`
- `marketing-home-tablet.png`
- `marketing-home-mobile.png`
- `dashboard-desktop.png`
- `dashboard-tablet.png`
- `monitoring-desktop.png`
- `kiosk-home-tablet.png`
- `kiosk-pin-tablet.png`
- `kiosk-registration-step-1-tablet.png`
- `kiosk-registration-step-2-address-tablet.png`
- `kiosk-renewal-tablet.png`
- `kiosk-success-tablet.png`
- `auth-admin-desktop.png`
- `auth-gym-mobile.png`

The checklist must record the reference path, production screenshot path, viewport, status, and notes for accepted variants.

## View Analysis And Planned Changes

### 1. Static Design Reference

**Reference paths**:
- `resources/design-system/colors_and_type.css`
- `resources/design-system/preview/components-card-glass.html`
- `resources/design-system/preview/components-metrics-dark.html`
- `resources/design-system/preview/components-kiosk-tiles.html`
- `resources/design-system/ui_kits/*`

**Planned changes**:
- Do not modify the static kit unless a broken static asset/link is found.
- Use it as the visual source of truth.
- Use local file previews from `resources/design-system/` for side-by-side checks; do not add a public `/design-system/` route.

### 2. Marketing Homepage

**Production path**:
- `resources/views/welcome.blade.php`

**Static references**:
- `resources/design-system/ui_kits/marketing/index.html`
- `resources/design-system/ui_kits/marketing/PlatformCards.jsx`
- `resources/design-system/ui_kits/marketing/TouchpointsSection.jsx`
- `resources/design-system/ui_kits/marketing/OutcomesStrip.jsx`
- `resources/design-system/ui_kits/marketing/FinalCTA.jsx`

**Planned changes**:
- Replace any remaining generic platform/module cards with the static six-card layout.
- Ensure "Member CRM & Leads" uses New Members, Renewals Due, Enquiries, and Total Members.
- Add missing internal mini-panels, metric cards, list rows, status pills, chart blocks, and feature rows shown by the static reference.
- Keep the current professional copy improvements but place them in the static card structure.
- Ensure light version follows the same hierarchy, not a flattened alternate design.

### 3. Marketing Subpages

**Production paths**:
- `resources/views/marketing/features.blade.php`
- `resources/views/marketing/solutions.blade.php`
- `resources/views/marketing/customers.blade.php`
- `resources/views/marketing/resources.blade.php`
- `resources/views/marketing/infrastructure-page.blade.php`
- `resources/views/marketing/partials/navigation.blade.php`
- `resources/views/marketing/partials/page-styles.blade.php`

**Static references**:
- `resources/design-system/ui_kits/marketing/features.html`
- `resources/design-system/ui_kits/marketing/solutions.html`
- `resources/design-system/ui_kits/marketing/customers.html`
- `resources/design-system/ui_kits/marketing/resources.html`
- `resources/design-system/ui_kits/marketing/pricing.html`
- `resources/design-system/ui_kits/marketing/TopNav.jsx`

**Planned changes**:
- Extract shared card tokens into `page-styles.blade.php` or `resources/css/app.css`.
- Align subpage cards to the matching static page card system.
- Add missing feature, solution, customer proof, resource, and pricing cards where the production page currently has weaker content.
- Keep header/navigation refinements already requested, while matching the static navigation spacing and card-like control treatment.

### 4. Owner Dashboard Shell

**Production paths**:
- `resources/views/layouts/app.blade.php`
- `resources/views/layouts/partials/sidebar.blade.php`
- `resources/views/layouts/partials/header.blade.php`
- `resources/css/app.css`

**Static references**:
- `resources/design-system/ui_kits/dashboard/index.html`
- `resources/design-system/ui_kits/dashboard/Sidebar.jsx`
- `resources/design-system/ui_kits/dashboard/Topbar.jsx`
- `resources/design-system/ui_kits/dashboard/dashboard.css`

**Planned changes**:
- Align sidebar, topbar, nav links, page header surfaces, and owner controls with the static dashboard shell.
- Remove or reduce duplicate fallback styles only after verifying they are no longer needed.
- Keep auth, permissions, tenancy, and owner navigation intact.

### 5. React Dashboard And Monitoring Cards

**Production paths**:
- `resources/js/dashboard-modern.jsx`
- `resources/js/monitoring-station.jsx`

**Static references**:
- `resources/design-system/ui_kits/dashboard/MetricCards.jsx`
- `resources/design-system/ui_kits/dashboard/RevenueChart.jsx`
- `resources/design-system/ui_kits/dashboard/ActivityFeed.jsx`
- `resources/design-system/ui_kits/dashboard/UpcomingClasses.jsx`
- `resources/design-system/ui_kits/dashboard/RecentPayments.jsx`
- `resources/design-system/ui_kits/dashboard/MemberTable.jsx`
- `resources/design-system/ui_kits/dashboard/ActionList.jsx`
- `resources/design-system/ui_kits/dashboard/MonitoringStation.jsx`

**Planned changes**:
- Recreate card shells in production React using existing data props and state.
- Add missing cards that production should expose, such as activity, upcoming classes, recent payments, monitoring status, quick actions, and empty states.
- Keep existing API calls and permission checks.
- Avoid copying static demo data into production except as empty-state placeholders.

### 6. Kiosk React Flow

**Production paths**:
- `resources/views/layouts/kiosk.blade.php`
- `resources/views/kiosk/*.blade.php`
- `resources/views/kiosk/partials/react-shell.blade.php`
- `resources/js/kiosk/index.tsx`
- `resources/css/app.css`

**Static references**:
- `resources/design-system/ui_kits/kiosk/index.html`
- `resources/design-system/ui_kits/kiosk/SignInGrid.jsx`
- `resources/design-system/ui_kits/kiosk/PinPad.jsx`
- `resources/design-system/ui_kits/kiosk/FingerprintPrompt.jsx`
- `resources/design-system/ui_kits/kiosk/Registration.jsx`
- `resources/design-system/ui_kits/kiosk/WelcomeBack.jsx`
- `resources/design-system/ui_kits/kiosk/kiosk.css`

**Planned changes**:
- Align sign-in tiles, PIN card, QR/fingerprint prompts, registration panels, renewal modal cards, success states, security notes, and staff assistance cards with the static kiosk kit.
- Preserve the Step 2 address rule: no member photo and no fingerprint scan on Address step.
- Preserve PIN keypad responsiveness, inactivity redirects, fingerprint sequencing, and Android tablet usable width.
- Add missing guidance/status cards only where they support the existing kiosk flow.

### 7. Auth Screens

**Production paths**:
- `resources/views/auth/*.blade.php`
- `resources/views/layouts/public.blade.php`

**Static references**:
- `resources/design-system/ui_kits/auth/admin-login.html`
- `resources/design-system/ui_kits/auth/gym-login.html`
- `resources/design-system/ui_kits/auth/auth.css`

**Planned changes**:
- Align login cards, input wrappers, action buttons, helper text, error states, and backgrounds.
- Preserve CSRF, validation, redirects, and password reset behavior.

## Card Matching Rules

1. Start every surface by opening the nearest static reference.
2. Identify the card family: marketing glass card, dashboard app card, kiosk touch card, auth login card, metric card, list row card, feature tile, or CTA panel.
3. Match these properties before considering the card complete:
   - background and overlay treatment
   - border and border opacity
   - border radius
   - shadow/elevation
   - icon container shape and color
   - typography scale and label treatment
   - internal spacing and grid rhythm
   - hover/active/focus states
   - light/dark theme behavior where applicable
   - responsive breakpoints
4. If production needs a card not present in the static kit, create the closest variant from the same family and document the mapping in code comments only if the relationship is not obvious.
5. Do not ship a surface with a generic `card`, `panel`, or ad hoc utility class where a static design-system card family exists.

## New Code Rules

- Add new production card code when a static mockup has a feature production needs, such as missing metrics, status rows, inner panels, proof cards, action rows, or guidance cards.
- Prefer local production primitives over broad abstractions until at least two production surfaces need the same exact component.
- Keep demo data out of production. Use live data, existing copy, or explicit empty states.
- Keep kiosk hardware behavior separate from visual card extraction. Visual changes must not alter scanner, PIN, QR, renewal, timeout, or registration state machines unless a task explicitly requires behavior changes.
- Do not expose `resources/design-system/` through Laravel routes, symlinks, Vite public copies, or `public/design-system/`.

## Complexity Tracking

No constitution violations expected.

| Violation | Why Needed | Simpler Alternative Rejected Because |
|-----------|------------|-------------------------------------|
| N/A | N/A | N/A |

## Verification Plan

Run after production adoption tasks, not after this documentation-only planning step:

```powershell
php tools\check_views.php
php artisan view:clear
npm run build
```

Browser smoke checks:

- confirm `/design-system/` is not publicly served
- local file previews under `resources/design-system/`
- `/`
- `/features`
- `/solutions`
- `/customers`
- `/resources`
- owner dashboard home
- monitoring station
- kiosk homepage
- kiosk PIN entry
- kiosk registration Step 1
- kiosk registration Step 2 Address
- admin login
- gym login

Visual checks:

- Desktop marketing at 1440px with 1400px content area where applicable
- Tablet marketing around 1024px
- Mobile marketing around 390px
- Android kiosk at the tablet viewport used by wireless debugging
- Dashboard desktop and tablet widths
- Auth desktop and mobile widths

Documentation checks:

- `specs/001-design-system-adoption/card-parity-checklist.md` has no adopted production row left without evidence.
- Every accepted variant explains why exact parity would be inappropriate for production data or behavior.
- The final diff does not include public design-system exposure.
