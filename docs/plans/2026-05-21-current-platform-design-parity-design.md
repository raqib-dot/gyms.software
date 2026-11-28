# Current Platform Design Parity Design

> Superseded on 2026-05-21 by `docs/plans/2026-05-21-exact-platform-design-parity-redo-design.md` and the rewritten `specs/003-current-platform-design-parity/` exact-redo plan.

## Purpose

Create a fresh replacement Spec Kit plan that audits the current platform against the private design files in `resources/design-system/`, identifies what is already OK, and defines redo work for anything that does not match exactly.

## Design Source Of Truth

The canonical design references are:

- `resources/design-system/DESIGN.md`
- `resources/design-system/README.md`
- `resources/design-system/colors_and_type.css`
- `resources/design-system/preview/*.html`
- `resources/design-system/ui_kits/**/*`
- `resources/design-system/assets/**/*`
- `resources/design-system/scraps/**/*`

These files are private references. Production must not expose them through routes, public assets, or Vite bundles.

## Architecture

Use a single platform-wide Spec Kit feature: `specs/003-current-platform-design-parity/`.

The feature starts with an audit instead of a rewrite. The audit reads all design references and all current production UI files, then assigns each surface a status:

- `Matched`
- `Likely OK - recheck`
- `Redo required`
- `Variant accepted with reason`
- `Reference only`
- `Blocked`

Existing evidence from `specs/001-design-system-adoption/` is useful but not final. Old `Variant Accepted`, `N/A screenshot`, representative, or source-only rows must be rechecked before they count.

## Surface Coverage

The plan covers:

- Marketing, pricing, localized pricing, legal, sitemap, and tenant websites.
- Owner dashboard, admin console, Reach, settings, members, classes, payments, reports, add-ons, hardware, and shared app shell.
- Kiosk, POS, feedback, and receipt surfaces.
- Auth, onboarding, profile, member portal, support, emails, and billing PDFs.
- Shared CSS, layouts, components, partials, icons, and production support scripts.

## Redo Rules

Redo a surface when:

- A generic card remains where a design-system card family exists.
- A card group fails uniformity for count, height, type, state, or order.
- Radius, spacing, border, shadow, icon, typography, background, or responsive behavior differs from the reference.
- Existing evidence is stale, missing, representative-only, or source-only for a browser-rendered surface.
- An old `Variant Accepted` row does not have a current production constraint.

## Evidence

Rows close only with current evidence:

- Screenshot under `screenshots/design-parity/`.
- Route/browser smoke notes.
- Build/view/test output.
- Source assertion for non-route files.
- Explicit variant reason when exact content parity would break live behavior.

## Approval

The user approved the fresh replacement direction on 2026-05-21 and asked to make sure all files are checked against the design files, with OK versus redo clearly separated.
