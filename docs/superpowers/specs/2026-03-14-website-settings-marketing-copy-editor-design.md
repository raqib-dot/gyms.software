# Website Settings Marketing Copy Editor Design

## Goal

Expand `/settings/website` so gym owners can edit all template-authored marketing copy for each public page, manage page-relevant images from the same page editor, and switch theme from the main header instead of the overview body.

## Scope Boundary

- Editable:
  - template-authored marketing headings
  - supporting paragraphs
  - CTA labels
  - other template-authored copy blocks that currently live directly in Blade templates
- Not editable in this feature:
  - live membership plan names and descriptions
  - live class names, descriptions, and schedules
  - contact record fields sourced from the gym profile

These system-driven fields remain derived from tenant data and are not moved into manual content management.

## Approved Behavior

- Each public page stays accessible through explicit page tabs in the `Content` workspace.
- Every page tab becomes a complete page editor for that page's marketing copy.
- Where no saved override exists, fields are prefilled from the template's current built-in copy so owners can edit from a sensible baseline.
- Page-specific image changes are available directly inside the page editor using the existing gallery workflow.
- `Change theme` moves into the main website settings header.
- The global `Media` workspace remains available for advanced slot management, but the common page workflow should not require leaving the active page editor.

## UX Shape

### Header

- Keep the compact settings header and add `Change theme` beside the existing header actions.
- Remove the theme switch trigger from the overview body so the page starts with editing, not theme comparison.

### Content Workspace

- Keep page tabs for:
  - `Home`
  - `Classes`
  - `Memberships`
  - `Contact`
- Inside each page tab, render:
  - a `Copy` section for editable marketing fields
  - an `Images` section for the hero/support slots relevant to that page
- On desktop, this remains a compact, editor-like layout.
- On mobile, the same content stays stacked but still scoped to the selected page tab.

### Image Controls

- Each page editor shows the page’s relevant image slots:
  - hero
  - supporting slot where the template uses one
- Changing those images should reuse the existing media gallery and staged upload behavior.
- The common workflow becomes “edit this page’s text and imagery together”.

## Data Model

Use a registry-driven content model instead of hardcoding fields directly in the settings form and templates.

### Registry Responsibilities

A new website template copy registry should define:

- page key
- section key
- field key
- field label
- field type
- help text when useful
- templates it applies to
- default template-authored copy

This registry becomes the shared source of truth for:

- what the settings UI renders
- how defaults are prefilled
- how tenant website pages resolve saved overrides versus built-in copy

### Storage

Continue storing overrides under `website.content`, but expand beyond `hero`.

Examples:

- `website.content.home.hero.heading`
- `website.content.home.story.title`
- `website.content.home.story.copy`
- `website.content.classes.editorial.title`
- `website.content.memberships.editorial.copy`
- `website.content.contact.editorial.title`

The exact keys should mirror the registry to keep the form, validation, and rendering aligned.

## Rendering Rules

Public website rendering should resolve marketing copy in this order:

1. saved override from `website.content`
2. registry default template copy

Operational data sections continue to resolve from existing tenant data sources.

This keeps templates stable while allowing owners to fully customize authored marketing copy without replacing dynamic business data.

## Validation

Expand website settings validation to accept the registry-backed copy fields and keep type-specific rules:

- heading-like fields: shorter string limits
- paragraph-like fields: longer string limits
- CTA labels: shorter action-oriented limits

Validation should be registry-aware so new template-authored fields do not require duplicating rules across multiple layers.

## Testing

Add coverage for:

- content editor rendering the expanded registry-backed fields
- theme switch control appearing in the header
- page-local image controls surfacing inside the page editor
- persistence of additional marketing-copy overrides
- tenant page rendering showing saved marketing-copy overrides on representative templates

## Risks And Guardrails

- The templates currently contain a lot of hardcoded authored copy. Moving that into a registry must stay disciplined so only marketing copy is extracted.
- Do not move system-driven data blocks into editable content fields.
- Keep page-local image controls as a layer on top of the existing media system rather than inventing a second image flow.
- Prefer introducing a dedicated registry unit over adding more ad hoc conditionals to Blade views and view models.
