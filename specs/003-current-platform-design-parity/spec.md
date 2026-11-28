# Feature Specification: Exact Platform Design Parity Redo

**Feature Branch**: `003-current-platform-design-parity`
**Created**: 2026-05-21
**Rewritten**: 2026-05-21
**Status**: Approved for exact-design redo planning
**Input**: User correction: "redo all the pages to match the exact designs rewrite speckit plans"

## Scope

This feature supersedes the earlier "variant accepted" parity closure. The platform must be redone so every browser-rendered production surface matches the relevant private design file in `resources/design-system/` as exactly as production behavior allows.

The prior audit remains useful as discovery evidence only. It is not acceptance evidence. In particular, the pricing page mismatch proves that a page can share colors and broad family styling while still failing exact design parity.

Current inventory snapshot:

- `resources/design-system/`: 156 private reference files.
- `resources/views/`: 326 Blade files.
- `resources/js/`: 37 JavaScript/TypeScript UI or support files.
- `resources/css/app.css`: shared production styling layer.
- `screenshots/design-parity/`: prior evidence screenshots; these become before/baseline evidence until the exact-redo screenshots are captured.

## Exactness Standard

For browser-rendered routes, "exact" means the production surface must recreate the design reference's visible page structure, section order, layout density, card/table/component classes, typography scale, spacing rhythm, border/radius/shadow treatment, icon treatment, theme behavior, responsive breakpoints, and interaction states.

Production may keep live routes, forms, auth, tenancy, billing, seeded data, and localization, but those values must be rendered inside the exact design structure. A content difference is allowed only when replacing it would break production truth, legal/compliance copy, security flow, or a hardware/data state machine.

`Variant accepted with reason` is no longer valid for normal browser pages. It is restricted to:

- Email/PDF-safe rendering where browser CSS cannot be used.
- Hardware-specific kiosk/POS state timing where exact static markup would break behavior.
- Legal/compliance copy that must remain production-accurate.
- Tenant brand templates where the design reference defines a family and the tenant template supplies approved brand content.

## User Scenarios & Testing

### User Story 1 - Redo Public Marketing Pages To Exact UI Kit Output (Priority: P1)

Visitors see public marketing pages that match the marketing UI-kit pages and components, including pricing.

**Why this priority**: The user noticed that the pricing page was not the same as the UI. Public pages are the first impression and must be exact.

**Independent Test**: Compare `/`, `/features`, `/solutions`, `/customers`, `/resources`, `/pricing`, `/en/pricing`, and `/fr/pricing` against `resources/design-system/ui_kits/marketing/*` with fresh screenshots at desktop, tablet, mobile, and light/dark where supported.

**Acceptance Scenarios**:

1. **Given** `resources/design-system/ui_kits/marketing/pricing.html`, **When** `/pricing` renders, **Then** the page uses the same `mk-page`, `mk-subhero`, `pr-billing-toggle`, `pr-tier-grid`, `pr-tier`, `pr-table`, `pr-faq`, and final CTA structure, with live pricing data mapped into that structure only where required.
2. **Given** a marketing UI-kit page exists, **When** the equivalent production route renders, **Then** section order, card count, card type, spacing, and responsive layout match the design file.
3. **Given** production requires localized copy, **When** `/fr/pricing` renders, **Then** text may localize but the layout, component classes, and overflow behavior remain exact.

---

### User Story 2 - Redo Dashboard, Admin, Reach, And Settings Pages To Exact Dashboard UI Kit Output (Priority: P1)

Signed-in users see dashboard and admin surfaces that match the dashboard UI-kit pages, not just shared app-card approximations.

**Why this priority**: Owner and admin pages are dense operational tools. Consistency requires exact dashboard page-family adoption.

**Independent Test**: Compare authenticated dashboard home, monitoring, members, plans, classes, schedule, trainers, payments, reports, settings, hardware/orders, campaigns, conversations, SMS, templates, staff, support/help, and representative admin pages against `resources/design-system/ui_kits/dashboard/*`.

**Acceptance Scenarios**:

1. **Given** a dashboard UI-kit page exists for a route family, **When** the production route renders, **Then** the production route uses the same page shell, card families, table/list rows, filters, status pills, empty states, and responsive density.
2. **Given** an admin page has no dedicated static page, **When** it renders, **Then** it uses the closest exact dashboard app/table/form pattern and records the mapping.
3. **Given** live permissions or data hide content, **When** the page renders with fixtures, **Then** visible states still match the exact design family.

---

### User Story 3 - Redo Kiosk, POS, Feedback, And Receipt Pages To Exact Kiosk UI Kit Output (Priority: P1)

Tablet and POS users see kiosk flows that match the kiosk design files while preserving hardware behavior.

**Why this priority**: Kiosk flows are touch-first and high-risk; they must be visually exact and behaviorally stable.

**Independent Test**: Compare kiosk homepage, PIN, fingerprint, registration Step 1, registration address step, renewal/plans, success, feedback, POS terminal, and receipt against `resources/design-system/ui_kits/kiosk/*`, kiosk screenshots, and kiosk scraps.

**Acceptance Scenarios**:

1. **Given** the kiosk UI-kit sign-in grid, **When** the production kiosk homepage renders, **Then** the header, stage, method-card grid, action hierarchy, and tablet viewport match.
2. **Given** registration Step 2, **When** the address step renders, **Then** it matches the address-only design and does not show photo or fingerprint panels.
3. **Given** POS/receipt pages have print and transaction constraints, **When** they render, **Then** the POS tablet UI matches kiosk/POS references and receipt keeps print-safe exactness.

---

### User Story 4 - Redo Auth, Onboarding, Tenant, Member, Help, Legal, Email, And PDF Surfaces (Priority: P2)

Secondary surfaces match their exact auth, marketing, dashboard, tenant, or email-safe design references.

**Why this priority**: A platform-wide design pass fails if secondary flows keep old generic UI.

**Independent Test**: Compare auth login/supporting states, onboarding, profile, member portal, support, help centre, legal/sitemap, tenant websites, emails, and invoice PDFs against their mapped references with screenshot or renderer evidence.

**Acceptance Scenarios**:

1. **Given** `auth/admin-login.html`, `auth/gym-login.html`, and `auth.css`, **When** auth screens render, **Then** the production cards, inputs, helper copy layout, validation states, and responsive behavior match.
2. **Given** tenant website templates, **When** tenant routes render, **Then** the template-specific hero/card/nav/footer patterns match the mapped marketing/tenant design family.
3. **Given** email or PDF rendering, **When** representative artifacts render, **Then** they follow exact email/PDF-safe typography, spacing, button, card, totals, and status hierarchy without browser-only effects.

---

### User Story 5 - Ship With Proof And No Hidden Variants (Priority: P3)

The final implementation has screenshots, tests, and checklist rows proving exact parity.

**Why this priority**: The prior closure hid mismatches behind broad variant language. The replacement plan must make that impossible.

**Independent Test**: Run the quickstart final verification, inspect `screenshots/design-parity/exact/`, and confirm no production browser page remains `Variant accepted with reason`, `Audit required`, `Likely OK - recheck`, or `Redo required`.

**Acceptance Scenarios**:

1. **Given** a page is marked `Matched`, **When** its row is reviewed, **Then** it has an exact reference path, production path, route, viewport, screenshot, status, and notes.
2. **Given** a page cannot match exact static content, **When** its row closes, **Then** the notes name the exact production constraint and prove the visible structure still matches.
3. **Given** final verification runs, **When** source, build, PHPUnit, browser, and screenshot checks pass, **Then** the exact-redo plan can close.

## Requirements

### Functional Requirements

- **FR-001**: `resources/design-system/` MUST remain the private visual source of truth.
- **FR-002**: Production MUST NOT import static demo JSX, CSS, HTML, screenshots, scraps, or images directly from `resources/design-system/` into public routes or Vite bundles.
- **FR-003**: Every browser-rendered marketing page MUST match its exact marketing UI-kit file or component.
- **FR-004**: `/pricing`, `/en/pricing`, and `/fr/pricing` MUST be redone to match `resources/design-system/ui_kits/marketing/pricing.html` before any pricing row can close.
- **FR-005**: Every dashboard/owner/admin/Reach/settings page with a dashboard reference MUST match the exact dashboard UI-kit page or component family.
- **FR-006**: Every kiosk/POS browser surface MUST match the exact kiosk UI-kit structure while preserving PIN, QR, fingerprint, registration, renewal, feedback, POS, and receipt behavior.
- **FR-007**: Auth screens MUST match `auth/admin-login.html`, `auth/gym-login.html`, and `auth.css` for all login and supporting auth states.
- **FR-008**: Tenant, onboarding, profile, member, support, help, legal, sitemap, email, and PDF surfaces MUST be mapped to exact reference families and redone where they do not match.
- **FR-009**: `Variant accepted with reason` MUST NOT be used for ordinary browser page mismatches.
- **FR-010**: Existing screenshots in `screenshots/design-parity/` are baseline evidence only; final exact-redo screenshots MUST be captured under `screenshots/design-parity/exact/`.
- **FR-011**: Every exact-redo task MUST name the design reference, production files, route, viewport, screenshot name, verification command, and checklist row.
- **FR-012**: Exact-redo work MUST preserve production behavior: routes, forms, CSRF, Turnstile, auth, tenancy, localization, billing, package data, kiosk hardware sequencing, POS transactions, emails, and PDFs.
- **FR-013**: Final verification MUST include `php tools\check_views.php`, `php artisan view:clear`, `npm run build`, private-reference exposure search, focused PHPUnit tests, route screenshots, and `git diff --check`.

### Key Entities

- **Exact Design Reference**: A specific file or component under `resources/design-system/` used as the visual source of truth.
- **Production Page**: A route-rendered Blade/React/JS surface in the live app.
- **Exact Redo Row**: A checklist row that maps one route family to exact reference paths, production paths, screenshots, and status.
- **Allowed Constraint**: A documented production behavior that can change content but not visual structure.
- **Exact Evidence Artifact**: A screenshot, renderer output, test result, or command output proving exact parity.

## Success Criteria

- **SC-001**: All public marketing routes, including pricing, have exact screenshots under `screenshots/design-parity/exact/`.
- **SC-002**: All signed-in app/admin/Reach route families have exact screenshots or a fixture-blocked row with a concrete unblocker.
- **SC-003**: All kiosk/POS route states have exact tablet/receipt screenshots.
- **SC-004**: All auth/supporting user-flow pages have exact screenshots or renderer evidence.
- **SC-005**: No ordinary browser-rendered row closes as `Variant accepted with reason`.
- **SC-006**: No checklist row remains `Audit required`, `Likely OK - recheck`, or `Redo required` at final completion.
- **SC-007**: No production route or bundle exposes private design-system files.
- **SC-008**: Build, view, PHPUnit, browser smoke, screenshot review, and `git diff --check` pass after each redo slice and at final closeout.
