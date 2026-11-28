# Feature Specification: Production Design System Adoption

**Feature Branch**: `001-design-system-adoption`
**Created**: 2026-05-21
**Status**: Approved for full production adoption
**Input**: User description: "make sure the cards match the static pages and any cards and features you need to create add them"
**Approval**: Full adoption option approved on 2026-05-21. The private static mockups and UI kits are the visual acceptance reference for production screens.

## User Scenarios & Testing

### User Story 1 - Marketing Pages Match The Static Brand System (Priority: P1)

Public visitors see marketing pages that feel like the imported static design system, with matching cards, feature sections, spacing, typography, imagery treatment, and light/dark variants.

**Why this priority**: The public site is the first trust signal for gym owners and must look like the same premium product shown in the reference static pages.

**Independent Test**: Open the homepage and marketing pages, compare them against `resources/design-system/ui_kits/marketing/*.html`, `resources/design-system/scraps/*.jpg`, and `resources/design-system/assets/screenshots/*`, then verify all production cards and feature blocks follow the static card system with screenshot evidence.

**Acceptance Scenarios**:

1. **Given** the homepage is opened on desktop, **When** the platform modules section is viewed, **Then** it shows the same six-card structure, icon treatment, card radius, borders, shadows, internal panels, and spacing as the marketing static reference.
2. **Given** the homepage is opened in light mode, **When** the platform section is viewed, **Then** the cards keep the same hierarchy and premium contrast without becoming flat or generic.
3. **Given** a static marketing page contains a feature card that production does not have, **When** that feature supports the page purpose, **Then** production adds the card or feature block rather than omitting it.
4. **Given** a marketing subpage is opened, **When** cards are compared to `features.html`, `solutions.html`, `customers.html`, `resources.html`, and `pricing.html`, **Then** no generic card styling remains where a matching static card pattern exists.

---

### User Story 2 - Owner Dashboard Uses The Dashboard Card System (Priority: P2)

Gym owners see dashboard pages with cards, tables, metric panels, charts, and action lists that match the imported dashboard static pages while preserving live data and existing workflows.

**Why this priority**: The owner app must look professional and consistent with the product being sold by the website.

**Independent Test**: Open the owner dashboard shell and key dashboard pages, then compare cards against `resources/design-system/ui_kits/dashboard/index.html`, dashboard page references, and dashboard screenshots with screenshot evidence.

**Acceptance Scenarios**:

1. **Given** the owner dashboard is opened, **When** metric, revenue, activity, classes, payment, and quick-action cards are displayed, **Then** they match the static dashboard card system.
2. **Given** production data is empty or loading, **When** dashboard cards render, **Then** the empty/loading states still use the same card shell, spacing, and typography.
3. **Given** a dashboard static page contains a relevant feature card missing from production, **When** the page purpose matches that feature, **Then** the missing production card is created and wired to existing data or a safe empty state.

---

### User Story 3 - Kiosk Cards Stay Touch-First And Match Static Kiosk Screens (Priority: P3)

Kiosk users see sign-in, PIN, fingerprint, registration, and success screens with cards that match the imported kiosk static pages while keeping all existing biometric, QR, PIN, renewal, and registration behavior.

**Why this priority**: Kiosk surfaces are high-touch and must feel reliable, premium, and consistent on Android tablets.

**Independent Test**: Open kiosk screens on tablet-sized viewports and compare visual structure against `resources/design-system/ui_kits/kiosk/index.html`, kiosk component references, and Android/tablet screenshots with screenshot evidence.

**Acceptance Scenarios**:

1. **Given** the kiosk homepage is opened, **When** sign-in tiles are displayed, **Then** tile cards match `SignInGrid.jsx` sizing, visual depth, icon placement, and touch target standards.
2. **Given** PIN entry is opened, **When** keypad cards and buttons are used, **Then** they retain the responsive touch behavior already fixed and match the static kiosk card treatment.
3. **Given** registration Step 1 or Step 2 is opened, **When** photo, fingerprint, address, and guidance panels are displayed, **Then** only the correct step-specific cards appear and they match the static kiosk layout language.
4. **Given** a kiosk static reference contains a missing success or guidance card relevant to production, **When** the matching flow exists, **Then** production adds the card without changing backend behavior.

---

### User Story 4 - Auth Screens Match The Static Auth Cards (Priority: P4)

Admins and gym owners see auth screens that use the same premium card shell, input styling, action hierarchy, and responsive behavior as the imported auth references.

**Why this priority**: Auth is lower volume than marketing and kiosk, but it should not feel disconnected from the product.

**Independent Test**: Open admin and gym login screens, then compare with `resources/design-system/ui_kits/auth/admin-login.html` and `gym-login.html`.

**Acceptance Scenarios**:

1. **Given** an auth screen is opened, **When** the login card is displayed, **Then** card styling, input blocks, buttons, helper links, and background match the static auth design.
2. **Given** validation errors appear, **When** the card re-renders, **Then** errors use the design-system semantic treatment without layout shift.

## Edge Cases

- Production pages may contain dynamic data, translations, or permission-based sections not present in the static references. These must keep behavior and data intact while adopting the closest matching static card pattern.
- If a static page includes demo-only content, production must replace the content with live data, existing copy, or an empty state while preserving the card structure.
- If a static card does not fit a production page purpose, it should not be added just for decoration.
- If a production card has a workflow-specific control not in the static kit, create a matching variant using the same tokens, radius, borders, shadows, icon style, and spacing.
- Light and dark surfaces must both be supported where the production page currently supports theme switching.
- Kiosk cards must preserve minimum touch target sizes and must not introduce overlays that block input.
- Existing SEO metadata, routes, localization, authentication, APIs, billing, biometric, and email flows must remain unchanged unless a card needs existing data surfaced differently.

## Requirements

### Functional Requirements

- **FR-001**: Production card components MUST visually match the relevant static pages in `resources/design-system/ui_kits/` for radius, border, shadow, typography, icon treatment, spacing, hover/active state, and responsive behavior.
- **FR-002**: Production pages MUST add missing cards and feature blocks from the static references when those cards support the page purpose and are needed for visual/content parity.
- **FR-003**: Production pages MUST NOT use a generic card style where a matching static design-system card exists.
- **FR-004**: The design-system reference MUST remain intact under `resources/design-system/` and MUST NOT be publicly browsable from `/design-system/` or any public static path.
- **FR-005**: Marketing pages MUST use a shared production styling layer instead of duplicating incompatible inline card styles across individual Blade views.
- **FR-006**: Dashboard React cards MUST preserve existing live data sources, permissions, links, and actions while adopting the dashboard static card shell.
- **FR-007**: Kiosk React cards MUST preserve existing biometric, PIN, QR, registration, renewal, inactivity timeout, and Android tablet behavior.
- **FR-008**: Auth screens MUST preserve existing validation, CSRF, redirect, and session behavior.
- **FR-009**: New card variants MUST be tokenized from the imported design system and must support dark and light surfaces where the host page supports them.
- **FR-010**: Every adopted surface MUST be checked at desktop, tablet, and mobile/kiosk widths before completion.
- **FR-011**: Every adopted surface MUST record a reference path, production screenshot path, viewport, status, and notes in `specs/001-design-system-adoption/card-parity-checklist.md`.
- **FR-012**: Static reference screenshots in `resources/design-system/scraps/` and `resources/design-system/assets/screenshots/` MUST be treated as acceptance references alongside the UI kit HTML/JSX files.
- **FR-013**: Production MAY introduce new card components, Blade partials, React helpers, or CSS classes when the static mockup requires a card or feature that does not currently exist.
- **FR-014**: Production MUST NOT import static demo components directly from `resources/design-system/` into the Vite app; visual patterns must be recreated in production code with live data.
- **FR-015**: Screenshot evidence MUST use a stable output location such as `screenshots/design-parity/` and must cover both dark and light variants where the production surface supports themes.

### Card Parity Inventory

#### Marketing Cards And Features

- **Reference files**:
  - `resources/design-system/ui_kits/marketing/PlatformCards.jsx`
  - `resources/design-system/ui_kits/marketing/OutcomesStrip.jsx`
  - `resources/design-system/ui_kits/marketing/TouchpointsSection.jsx`
  - `resources/design-system/ui_kits/marketing/FinalCTA.jsx`
  - `resources/design-system/ui_kits/marketing/features.html`
  - `resources/design-system/ui_kits/marketing/solutions.html`
  - `resources/design-system/ui_kits/marketing/customers.html`
  - `resources/design-system/ui_kits/marketing/resources.html`
  - `resources/design-system/ui_kits/marketing/pricing.html`
- **Production targets**:
  - `resources/views/welcome.blade.php`
  - `resources/views/marketing/features.blade.php`
  - `resources/views/marketing/solutions.blade.php`
  - `resources/views/marketing/customers.blade.php`
  - `resources/views/marketing/resources.blade.php`
  - `resources/views/marketing/infrastructure-page.blade.php`
  - `resources/views/marketing/partials/navigation.blade.php`
  - `resources/views/marketing/partials/page-styles.blade.php`
- **Required production cards/features to create or align**:
  - Owner Dashboard
  - Member CRM & Leads with New Members, Renewals Due, Enquiries, and Total Members
  - Kiosk & Access Control
  - Billing & Direct Debit
  - Classes & Scheduling
  - Marketing & Retention
  - Touchpoints image card with overlay metric card
  - Outcomes strip
  - Final CTA card
  - Subpage feature, solution, customer, resource, and pricing cards where those pages exist

#### Dashboard Cards And Features

- **Reference files**:
  - `resources/design-system/ui_kits/dashboard/MetricCards.jsx`
  - `resources/design-system/ui_kits/dashboard/RevenueChart.jsx`
  - `resources/design-system/ui_kits/dashboard/ActivityFeed.jsx`
  - `resources/design-system/ui_kits/dashboard/UpcomingClasses.jsx`
  - `resources/design-system/ui_kits/dashboard/RecentPayments.jsx`
  - `resources/design-system/ui_kits/dashboard/MemberTable.jsx`
  - `resources/design-system/ui_kits/dashboard/ActionList.jsx`
  - `resources/design-system/ui_kits/dashboard/QuickActions.jsx`
  - `resources/design-system/ui_kits/dashboard/MonitoringStation.jsx`
  - `resources/design-system/ui_kits/dashboard/payments.html`
  - `resources/design-system/ui_kits/dashboard/classes.html`
  - `resources/design-system/ui_kits/dashboard/members.html`
  - `resources/design-system/ui_kits/dashboard/conversations.html`
  - `resources/design-system/ui_kits/dashboard/campaigns.html`
  - `resources/design-system/ui_kits/dashboard/hardware.html`
  - `resources/design-system/ui_kits/dashboard/*.html`
- **Production targets**:
  - `resources/views/layouts/app.blade.php`
  - `resources/views/layouts/partials/sidebar.blade.php`
  - `resources/views/layouts/partials/header.blade.php`
  - `resources/js/dashboard-modern.jsx`
  - `resources/js/monitoring-station.jsx`
  - `resources/css/app.css`
- **Required production cards/features to create or align**:
  - Metric cards
  - Revenue chart card
  - Activity feed card
  - Upcoming classes card
  - Recent payments card
  - Member table row cards
  - Quick actions and action list cards
  - Monitoring station status cards
  - Empty/loading/error card states

#### Kiosk Cards And Features

- **Reference files**:
  - `resources/design-system/ui_kits/kiosk/SignInGrid.jsx`
  - `resources/design-system/ui_kits/kiosk/PinPad.jsx`
  - `resources/design-system/ui_kits/kiosk/FingerprintPrompt.jsx`
  - `resources/design-system/ui_kits/kiosk/Registration.jsx`
  - `resources/design-system/ui_kits/kiosk/WelcomeBack.jsx`
  - `resources/design-system/ui_kits/kiosk/kiosk.css`
- **Production targets**:
  - `resources/views/layouts/kiosk.blade.php`
  - `resources/views/kiosk/*.blade.php`
  - `resources/views/kiosk/partials/react-shell.blade.php`
  - `resources/js/kiosk/index.tsx`
  - `resources/css/app.css`
- **Required production cards/features to create or align**:
  - Sign-in method cards
  - PIN keypad card
  - Fingerprint prompt and scan-state cards
  - Registration form cards
  - Address guidance and address form cards
  - Renewal required and plans cards
  - Sign-in success card
  - Staff assistance and security note cards

#### Auth Cards And Features

- **Reference files**:
  - `resources/design-system/ui_kits/auth/admin-login.html`
  - `resources/design-system/ui_kits/auth/gym-login.html`
  - `resources/design-system/ui_kits/auth/auth.css`
- **Production targets**:
  - `resources/views/auth/*.blade.php`
  - `resources/views/layouts/public.blade.php`
- **Required production cards/features to create or align**:
  - Login card shell
  - Form input blocks
  - Primary action area
  - Validation and helper text states
  - Responsive background and brand lockup

## Key Entities

- **Design Token**: A CSS custom property or reusable style value for color, typography, radius, spacing, shadow, and motion.
- **Card Pattern**: A reusable surface style taken from the static pages, including layout, border, radius, shadow, background, icon treatment, and interaction state.
- **Feature Block**: A page-level section such as Platform Cards, Touchpoints, Outcomes Strip, dashboard metric grid, kiosk sign-in grid, or auth login panel.
- **Production Surface**: A Blade view, React entrypoint, or CSS file that renders the live marketing, dashboard, kiosk, or auth experience.
- **Static Reference**: A file under `resources/design-system/` used as the visual source of truth.

## Success Criteria

### Measurable Outcomes

- **SC-001**: Every production card in the adopted surfaces maps to a static reference pattern or a documented variant.
- **SC-002**: The homepage platform section contains all six static platform cards with matching card styling and responsive layout.
- **SC-003**: No production marketing page uses legacy generic card styling where a matching static card reference exists.
- **SC-004**: Dashboard cards preserve live data and actions while matching static dashboard cards across desktop and tablet widths.
- **SC-005**: Kiosk card surfaces remain touch-friendly on Android tablet widths and preserve all existing sign-in and registration behavior.
- **SC-006**: Auth screens pass validation and login flow checks while matching static auth card styling.
- **SC-007**: `npm run build`, `php artisan view:clear`, and browser smoke checks pass after adoption.
- **SC-008**: `specs/001-design-system-adoption/card-parity-checklist.md` contains a completed evidence row for every adopted card family and production surface.
- **SC-009**: `/design-system/` remains unavailable publicly after adoption while local private references under `resources/design-system/` remain intact.
