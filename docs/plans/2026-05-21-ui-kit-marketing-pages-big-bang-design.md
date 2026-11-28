# UI Kit Marketing Pages Big Bang Design

## Context

The repo already has Spec Kit scaffolding under `.specify/` and a broad design-system adoption track at `specs/001-design-system-adoption/`. This design creates a narrower marketing-only track at `specs/002-ui-kit-marketing-big-bang/` so one implementation session can focus on public buyer-facing pages without reopening dashboard, kiosk, or auth work.

## Approaches Considered

### Recommended: Marketing-only big bang with checkpoints

Implement homepage, marketing subpages, pricing, shared navigation, shared styles, and evidence in one session. Keep internal checkpoints after foundation, homepage, subpages, pricing, and verification.

This matches the user's requested execution style while keeping the work inspectable.

### Alternative: Page-by-page incremental release

Ship homepage first, then each subpage. This has lower immediate risk, but it leaves a mixed marketing journey and does not match the requested big-bang session.

### Alternative: Foundation-only prep

Only build shared CSS and navigation, then defer page bodies. This is useful if the UI kit references are not ready, but they are present and already mapped in the repo.

## Design

The implementation recreates the private marketing UI kit in production Blade and CSS. `resources/design-system/` remains a private reference and is not imported, copied to `public/`, or served by routes. The live production pages preserve Laravel route helpers, localized SEO metadata, auth-aware navigation, backend pricing data, and existing tests.

The one-session order is:

1. Add or confirm guardrail tests.
2. Align shared marketing chrome and style tokens.
3. Align the homepage sequence.
4. Align features, solutions, customers, and resources.
5. Align pricing while preserving backend package data.
6. Capture screenshots and update the marketing parity checklist.
7. Run final automated verification.

## Files

Spec Kit artifacts:

- `specs/002-ui-kit-marketing-big-bang/spec.md`
- `specs/002-ui-kit-marketing-big-bang/plan.md`
- `specs/002-ui-kit-marketing-big-bang/tasks.md`
- `specs/002-ui-kit-marketing-big-bang/research.md`
- `specs/002-ui-kit-marketing-big-bang/quickstart.md`
- `specs/002-ui-kit-marketing-big-bang/contracts/marketing-routes.md`
- `specs/002-ui-kit-marketing-big-bang/checklists/marketing-parity.md`

Production files for implementation:

- `resources/views/welcome.blade.php`
- `resources/views/plans.blade.php`
- `resources/views/marketing/features.blade.php`
- `resources/views/marketing/solutions.blade.php`
- `resources/views/marketing/customers.blade.php`
- `resources/views/marketing/resources.blade.php`
- `resources/views/marketing/infrastructure-page.blade.php`
- `resources/views/marketing/partials/navigation.blade.php`
- `resources/views/marketing/partials/page-styles.blade.php`
- `resources/views/marketing/partials/home-page-styles.blade.php`
- `resources/css/app.css`
- `tests/Feature/MarketingUiKitBigBangTest.php`

## Approval Basis

The broader `specs/001-design-system-adoption/spec.md` is already marked approved for full production adoption. This design narrows that approved direction to a marketing-only big-bang execution plan.
