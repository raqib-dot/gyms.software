# Exact Platform Design Parity Redo Design

## Goal

Redo the platform UI so production pages match the exact private design files in `resources/design-system/`, not broad design-family variants.

## Problem

The previous parity closure allowed "variant accepted" rows for normal browser pages. The pricing page exposed the flaw: production used a different hero, plan-card, table, FAQ, and add-on structure than `resources/design-system/ui_kits/marketing/pricing.html`, even though it shared some tokens and colors.

## Design Decision

Use the existing `specs/003-current-platform-design-parity/` feature as the single source of truth, but rewrite it as an exact-redo plan.

The new standard:

- Browser-rendered pages close only as `Matched`.
- Existing screenshots are baseline evidence only.
- Final screenshots are captured under `screenshots/design-parity/exact/`.
- `Variant accepted with reason` is not valid for ordinary browser pages.
- `Renderer-constrained match` is allowed only for email/PDF/receipt/hardware-specific constraints.
- Production data may stay live, but it must render inside the exact design structure.

## Architecture

Work by route family:

1. Reset spec/checklist/tasks to exact redo.
2. Fix shared tokens and primitives.
3. Redo pricing first.
4. Redo marketing pages.
5. Redo public/tenant pages.
6. Redo dashboard/admin/Reach/settings.
7. Redo kiosk/POS.
8. Redo auth/secondary flows.
9. Close email/PDF/reference-only rows.

Each slice updates production files, captures exact screenshots, runs focused checks, updates the checklist, and commits.

## Testing

Every slice runs:

- Focused PHPUnit tests for touched surfaces.
- `php tools\check_views.php`
- `php artisan view:clear`
- `npm run build`
- Private reference exposure search where relevant.
- Browser screenshots into `screenshots/design-parity/exact/`.
- `git diff --check`

## Acceptance

The work is complete only when no checklist row remains `Audit required`, `Redo required`, or an ordinary browser-page variant, and every matched row has exact evidence.
