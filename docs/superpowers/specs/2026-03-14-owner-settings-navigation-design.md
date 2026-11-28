# Owner Settings Navigation Design

**Goal:** Simplify the gym owner `/settings` hub by removing duplicate destination cards and exposing those destinations from the owner sidebar where they fit the information architecture.

## Approved Changes

- Remove `Website` from the owner `/settings` hub.
- Remove `Terminals` from the owner `/settings` hub.
- Remove `Staff` from the owner `/settings` hub.
- Remove `POS Terminal` from the owner `/settings` hub.
- Add `Website` to the owner sidebar under `Communication`.
- Add `Staff` to the owner sidebar under `Members`.

## Scope

- Only gym owner navigation is in scope.
- Existing routes, permissions, and feature flags stay unchanged.
- The existing owner sidebar `Terminals` section remains the terminal entry point.

## Technical Notes

- Update `resources/views/settings/index.blade.php` to remove the duplicate settings cards.
- Update `resources/views/layouts/partials/sidebar.blade.php` to add the moved owner links in the requested sections.
- Add a focused feature regression test that checks both the owner sidebar and the owner settings hub.

## Verification

- Owner sidebar shows `Website` in `Communication` when the website feature is enabled.
- Owner sidebar shows `Staff` in `Members`.
- Owner `/settings` no longer shows cards for `Website`, `Terminals`, `Staff`, or `POS Terminal`.
