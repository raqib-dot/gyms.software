# Exact Platform Design Parity Data Model

This feature does not add application database entities. These records define the exact-redo audit model.

## ExactDesignReference

- **Path**: Exact path under `resources/design-system/`.
- **Reference type**: Token, documentation, preview, screenshot, scrap, marketing UI kit, dashboard UI kit, kiosk UI kit, auth UI kit, image, or logo.
- **Exact surface role**: Source of page structure, component structure, token values, visual evidence, imagery direction, or reference-only material.
- **Target surface family**: Marketing, pricing, dashboard, admin, kiosk, POS, auth, tenant, public content, support/help, email/PDF, shared foundation, or reference-only.

## ProductionPage

- **Path**: Exact Blade, JS/TS, CSS, component, layout, partial, or support-script path.
- **Route/render target**: Browser route, tenant host route, auth-gated route, kiosk route, receipt route, email renderer, PDF renderer, source-only file, or support-only file.
- **Design target**: One or more exact design references.
- **Behavior constraints**: Auth, tenancy, localization, package data, billing, CSRF, Turnstile, permissions, kiosk hardware, POS transaction state, email/PDF renderer, or legal copy.

## ExactRedoRow

- **ID**: Stable row ID such as `MKT-003`.
- **Surface family**: Marketing, pricing, dashboard, admin, kiosk, POS, auth, tenant, public, support, email/PDF, shared foundation, or reference-only.
- **Reference paths**: Exact design reference paths.
- **Production paths**: Exact production paths.
- **Route/check target**: Route, browser flow, command, test, source assertion, email render, or PDF render.
- **Viewport**: Desktop, tablet, mobile, light, dark, locale, Android tablet, receipt, email, PDF, source-only, or N/A.
- **Evidence path**: `screenshots/design-parity/exact/...`, renderer artifact, command output, or N/A for reference-only rows.
- **Status**: One of the approved status values.
- **Redo decision**: `Redo required`, `Recheck required`, `None`, `Blocked`, or `Reference only`.
- **Notes**: Exact mismatch, mapping decision, blocker, or renderer constraint.

## Status Values

- **Audit required**: Exact audit has not been performed.
- **Redo required**: The production surface is not exact, or no exact evidence exists.
- **Matched**: The production surface matches the exact reference with current evidence.
- **Renderer-constrained match**: Email, PDF, receipt, or hardware state matches as exactly as its renderer/behavior permits.
- **Reference only**: The private file has no direct live production target.
- **Blocked**: A missing fixture, route, account, asset, or product decision prevents exact verification.

## Forbidden Status For Browser Pages

`Variant accepted with reason` is not an approved closure status for ordinary browser-rendered pages in this rewritten plan.

## Redo Rule

A production page is redone when any of these are true:

- It has no fresh exact screenshot under `screenshots/design-parity/exact/`.
- It uses a production-specific structure where the design file defines a different structure.
- It differs in section order, class/component family, card count, card order, table structure, spacing, typography, radius, border, shadow, icon treatment, theme, state, or responsive behavior.
- It was previously accepted as representative, source-only, broad-family coverage, or variant accepted.
- It only matches tokens/colors but not the actual UI-kit page.

## Closure Rule

An exact-redo row can close only when:

- Reference paths and production paths are exact.
- The row is `Matched`, `Renderer-constrained match`, or `Reference only`.
- Evidence is current and stored under `screenshots/design-parity/exact/` for browser pages.
- Any renderer constraint names the exact production reason.
- Final verification commands pass for the slice.
