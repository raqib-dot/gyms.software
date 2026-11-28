# Exact Design Parity Audit Contract

Every exact-redo row must satisfy this contract before it can close.

## Required Fields

| Field | Required | Description |
|-------|----------|-------------|
| `id` | Yes | Stable audit ID such as `MKT-003` or `KSK-001`. |
| `surface_family` | Yes | Marketing, pricing, dashboard, admin, kiosk, POS, auth, tenant, public, support, email/PDF, shared foundation, or reference-only. |
| `reference_paths` | Yes | Exact `resources/design-system/...` paths. |
| `production_paths` | Yes | Exact production paths, or `N/A` for reference-only rows. |
| `route_or_check` | Yes | Route, command, browser flow, source assertion, email render, or PDF render. |
| `viewport` | Yes | Desktop, tablet, mobile, light, dark, locale, Android tablet, receipt, email, PDF, source-only, or N/A. |
| `evidence_path` | Yes | `screenshots/design-parity/exact/...`, renderer artifact, command output, or `N/A` for reference-only rows. |
| `current_status` | Yes | One of the approved status values from `data-model.md`. |
| `redo_decision` | Yes | `Redo required`, `Recheck required`, `None`, `Blocked`, or `Reference only`. |
| `notes` | Yes | Exact mismatch, exact-match acceptance note, renderer constraint, or blocker. |

## Closing Status Gate

Rows may close only with one of:

- `Matched`
- `Renderer-constrained match`
- `Reference only`

Rows may not close with:

- `Audit required`
- `Redo required`
- `Blocked`

`Blocked` rows require a follow-up issue, fixture request, route decision, or product decision before final completion.

## Exact Match Rules

A browser-rendered production page is `Matched` only when the current rendering matches the relevant design files for:

- Page shell and section order.
- DOM/component structure where visible.
- Card, table, row, form, modal, nav, and CTA family.
- Internal card order and repeated item uniformity.
- Background, aura, or app surface treatment.
- Border thickness, opacity, and color.
- Radius scale.
- Shadow and glow.
- Spacing rhythm.
- Typography scale, line-height, weight, and color.
- Icon family, stroke, size, and container treatment.
- Hover, focus, active, disabled, empty, loading, success, warning, error, and selected states.
- Desktop, tablet, mobile, kiosk tablet, receipt, email, or PDF constraints as applicable.

## Data Mapping Rules

Production data may differ from static demo content only when production truth requires it. Allowed data changes:

- Live package names, prices, limits, add-ons, or billing labels.
- Localized copy.
- Tenant brand/name/content/images.
- User, member, class, payment, report, conversation, support, or admin fixture data.
- Legal/compliance copy.

Data changes do not permit structural or visual changes. The data must be rendered inside the exact design structure.

## Renderer Constraint Rules

`Renderer-constrained match` is allowed only for:

- Email-client-safe rendering.
- PDF rendering.
- Receipt/print-safe rendering.
- Hardware/state-machine UI where exact static behavior would break kiosk/POS flows.

The row must name the exact renderer or state-machine constraint and include renderer evidence.

## Forbidden Reasons

These are never acceptable closure reasons:

- "Close enough."
- "The previous checklist accepted it."
- "The page shares the same colors."
- "The route is hard to reach."
- "Covered by primitives."
- "Representative screenshot."
- "Source-only" for a normal browser-rendered page.

## Redo Contract

If a row is `Redo required`, record:

- The exact visual/structural mismatch.
- The exact files to edit.
- The exact design reference to match.
- The route and viewport to verify.
- The screenshot name to capture.
- The tests/build/source checks to run after the patch.
