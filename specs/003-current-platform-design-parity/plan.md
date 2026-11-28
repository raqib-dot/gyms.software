# Implementation Plan: Exact Platform Design Parity Redo

**Branch**: `003-current-platform-design-parity` | **Date**: 2026-05-21 | **Spec**: `specs/003-current-platform-design-parity/spec.md`
**Input**: User correction that all pages must match the exact design files, not accepted variants.

## Summary

Redo every production page so it matches the exact private design reference under `resources/design-system/`. The earlier audit is now treated as baseline discovery only. All ordinary browser pages start from `Redo required` or `Audit required` until a fresh exact screenshot proves the page matches.

The first explicit failure is `/pricing`: the live page currently uses a dynamic `pricing-hero`/`pricing-card` implementation, while the design reference uses `mk-page`, `mk-subhero`, `pr-billing-toggle`, `pr-tier-grid`, `pr-tier`, `pr-table`, `pr-faq`, and `mk-final-card`. Pricing must be redone before any final parity claim.

## Technical Context

**Language/Version**: PHP/Laravel Blade, React 19, TypeScript/JavaScript, CSS, Vite
**Primary Dependencies**: Laravel routes/views, Vite build pipeline, React kiosk/dashboard entrypoints, existing production route/auth/tenant/billing services
**Storage**: Existing database and seeded fixtures; no new business entities unless test fixtures require factories
**Testing**: PHPUnit, `php tools\check_views.php`, `php artisan view:clear`, `npm run build`, browser screenshots, private-reference source boundary tests, `git diff --check`
**Target Platform**: Public marketing, pricing, tenant sites, owner dashboard, admin console, Reach, settings, kiosk/POS, auth, onboarding, member/support/help, email/PDF
**Constraint**: Do not expose or import private design-system files into production bundles. Recreate the visual result in production code.

## Constitution Check

- **Clean Code Discipline**: PASS. Exactness is enforced through narrow surface slices and checklist rows.
- **Delightful User Experience**: PASS. The output follows the approved UI files instead of approximate variants.
- **Modern, Sleek Design**: PASS. The private design system is the sole visual authority.
- **Testing & Reliability**: PASS. Every slice requires tests/build and screenshot evidence.
- **Performance & Smoothness**: PASS. The redo must preserve existing production behavior and avoid unnecessary runtime weight.

## Exact Acceptance Rules

1. **Browser pages must match exact references**: section order, classes/components, layout, card count, spacing, radius, borders, shadow, typography, icon treatment, states, and breakpoints.
2. **Live data is mapped into the reference shape**: package names/prices, locale copy, tenant data, auth state, and permissions may vary only when production truth requires it.
3. **No ordinary browser-page variants**: "similar", "representative", "source-only", or "covered by primitives" cannot close a browser-rendered row.
4. **Private references stay private**: production may not import `resources/design-system/` files directly.
5. **Screenshots move to exact evidence**: final screenshots live under `screenshots/design-parity/exact/`; existing screenshots remain baseline/before evidence.

## Project Structure

```text
specs/003-current-platform-design-parity/
|-- spec.md
|-- plan.md
|-- research.md
|-- data-model.md
|-- quickstart.md
|-- tasks.md
|-- checklists/
|   `-- current-platform-parity.md
`-- contracts/
    `-- design-parity-audit.md
```

## Reference Source Map

```text
resources/design-system/
|-- DESIGN.md
|-- README.md
|-- colors_and_type.css
|-- preview/*.html
|-- ui_kits/marketing/*.html, *.css, *.js, *.jsx
|-- ui_kits/dashboard/*.html, *.css, *.jsx
|-- ui_kits/kiosk/*.html, *.css, *.jsx
|-- ui_kits/auth/*.html, auth.css
|-- scraps/*
`-- assets/*
```

## Production Target Map

```text
resources/css/app.css
resources/js/app.js
resources/js/dashboard-modern.jsx
resources/js/monitoring-station.jsx
resources/js/kiosk/index.tsx
resources/js/reach-conversations/**/*.ts*
resources/views/**/*.blade.php
```

## Phased Execution

### Phase 0: Reset The Spec Kit To Exact Redo

- Rewrite spec, plan, data model, contract, quickstart, checklist, and tasks so no completed variant closure remains.
- Preserve the existing guardrail tests, but treat visual page rows as open until exact screenshots exist.
- Create `screenshots/design-parity/exact/` for final evidence.

### Phase 1: Foundation And Shared Shell Exactness

- Reconcile `resources/css/app.css` with `colors_and_type.css` and `preview/*.html`.
- Ensure shared layout, nav, icon, button, input, badge, card, table, and shell primitives can reproduce the exact UI-kit classes without importing private files.
- Add or update source tests for exact class/structure markers where possible.

### Phase 2: Public Marketing And Pricing

- Redo `/pricing` first because it is a known mismatch.
- Then redo homepage, features, solutions, customers, resources, infrastructure, legal, sitemap, and public support pages.
- Capture exact desktop, tablet, mobile, light/dark, and locale screenshots.

### Phase 3: Dashboard, Owner App, Admin, Reach, Settings

- Redo dashboard home, monitoring, members, plans, classes, schedule, trainers, payments, reports, settings, hardware/orders, campaigns, conversations, SMS, templates, staff, support, help docs, and representative admin pages.
- Use dashboard UI-kit pages/components as exact references.
- Preserve all existing routes, actions, permissions, tables, filters, and dynamic states.

### Phase 4: Kiosk, POS, Feedback, Receipt

- Redo kiosk shell and all tablet states against kiosk UI-kit references.
- Preserve PIN, QR, fingerprint, registration, renewal, feedback, POS, receipt, scanner, sound, and timeout behavior.
- Capture Android-tablet and receipt screenshots.

### Phase 5: Auth, Onboarding, Tenant, Member, Email/PDF

- Redo admin login, tenant login, forgot/reset/verify/2FA/invitation/approval states against auth references.
- Redo onboarding, profile, member portal, tenant templates, support, help, legal, email, and invoice PDF against exact mapped families.
- Use renderer-safe exactness for emails/PDFs.

### Phase 6: Final Exact Verification

- Re-run all focused tests and source guards.
- Run build and view checks.
- Review every checklist row for forbidden statuses.
- Confirm exact screenshot coverage and clean diff.

## Redo Order

1. Pricing page.
2. Marketing shared nav/style and other marketing pages.
3. Foundation/shared classes.
4. Dashboard home and dashboard shell.
5. Dashboard page families and admin.
6. Kiosk/POS.
7. Auth and secondary flows.
8. Tenant/email/PDF/reference closure.

## Complexity Tracking

No constitution violations expected.

| Violation | Why Needed | Simpler Alternative Rejected Because |
|-----------|------------|-------------------------------------|
| N/A | N/A | N/A |
