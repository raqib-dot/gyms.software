# Website Settings Compact Admin Design

**Sub-project:** Gym owner website settings editing workflow

**Goal:** Replace the long scrolling `/settings/website` form with a compact, intuitive admin workspace that is tabbed on desktop and collapsed/stacked on mobile while preserving the current structured settings and media studio behavior.

## Validated Decisions

- Desktop uses a tabbed workspace.
- Mobile uses stacked collapsible sections.
- Primary sections are:
  - `Overview`
  - `Content`
  - `Media`
  - `Pages`
  - `Publish`
- The page should feel like an admin tool, not a marketing page.
- The media drawer remains the deep editing surface for choosing premade images and uploads.

## Current Problem

The current page is functionally complete but visually inefficient:

- major sections are stacked vertically with large card paddings
- template previews are oversized for an admin editing context
- content and media editing are mixed into a long document flow
- owners lose orientation after the first screen height
- the media studio dominates the page and causes excessive scroll

This makes routine edits slower than they need to be, especially when owners are only changing one thing.

## UX Direction

### Desktop

Desktop should become a compact workspace with three persistent anchors:

- a sticky header with:
  - page title
  - active gym
  - selected template/status summary
  - primary save action
- a sticky tab row for the five major sections
- one visible tab panel at a time

This keeps orientation fixed while reducing the apparent complexity of the form.

### Mobile

Mobile should use the same logical sections but present them as stacked accordions.

Rules:

- only one major section should be open by default
- `Overview` opens first
- `Content` page editors collapse individually
- `Media` page groups collapse individually
- a compact bottom action bar keeps `Save website settings` accessible

## Information Architecture

### Overview

Purpose: quick strategic setup.

Contains:

- compact template selection
- brand color inputs
- current publication status summary
- current page visibility summary
- quick stats such as active page count and selected template

The template picker should stay visually rich, but it must be denser and more comparable than the current tall gallery cards.

### Content

Purpose: copy editing only.

Desktop:

- internal page pills for `Home`, `Classes`, `Memberships`, `Contact`
- show one page editor at a time

Mobile:

- one collapsible card per page

Only hero copy stays here:

- heading
- subheading
- CTA label where applicable

### Media

Purpose: image assignment workflow.

Desktop:

- left column:
  - grouped slot list by page
  - compact rows with thumbnail, slot label, ratio, and current source
- right column:
  - active slot preview
  - quick actions
  - short helper guidance

Mobile:

- grouped slot lists under per-page accordions
- active slot summary shown inline above the list or immediately after selection

The existing media drawer remains unchanged in purpose:

- recommended
- catalog
- library
- upload

### Pages

Purpose: navigation visibility control.

Use dense toggle rows with:

- page label
- short explanation
- explicit badge such as `Visible` or `Hidden`

### Publish

Purpose: final visibility control.

Contains:

- `Draft` vs `Published`
- short explanation of live outcome
- current customer-facing state summary

## Visual Rules

- smaller card paddings
- less repeated helper copy
- tighter vertical rhythm
- stronger admin hierarchy
- keep premium styling, but favor speed and clarity over theatrical presentation

## Technical Shape

- Keep one route and one `<form>` submit.
- Keep the existing `websiteMediaStudio(...)` Alpine root and extend it with UI-state helpers.
- Break the current large Blade view into partials:
  - header
  - tabs
  - overview
  - content
  - media
  - pages
  - publish
  - media drawer
- Reuse the same section partials across desktop and mobile wrappers wherever reasonable.
- Avoid touching unrelated files outside the website settings feature surface.

## Testing

Add or update render-level tests to confirm:

- desktop tab labels are present
- mobile accordion labels are present
- the settings page still includes the media studio root and endpoints
- the page remains multipart and persists through the existing controller/request flow

Existing media studio behavior tests should continue to pass.
