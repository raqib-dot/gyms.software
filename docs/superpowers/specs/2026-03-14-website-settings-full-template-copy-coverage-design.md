# Website Settings Full Template Copy Coverage Design

## Goal

Close the remaining gap between the public website and `/settings/website` by making the rest of the template-authored marketing copy editable, including site-chrome text, hero chip lists, and the remaining hardcoded section labels and bullet copy. At the same time, make the primary save action obvious on the settings page.

## Scope

Editable in this increment:
- public nav sublabel such as `Yoga website`
- footer tagline text such as `Train with intent.`
- hero chips on `Home`, `Classes`, `Memberships`, and `Contact`
- remaining template-authored section eyebrows and short highlight/bullet strings that still live directly in Blade templates
- an explicit desktop `Save changes` action in the website settings header

Not in scope:
- dynamic page labels like `Home`, `Classes`, `Memberships`, `Contact`
- membership plan names, class names, schedules, gym profile contact data
- platform-owned `Powered by gyms.software` copy

## Data Model

Keep using `website.content`, but extend it with two additional patterns.

### Sitewide copy

Add a `site` branch for cross-page template chrome:
- `website.content.site.nav.label`
- `website.content.site.footer.tagline`

### Page-level arrays

Support editable short lists for page chrome and highlight rows:
- `website.content.home.hero.chips[]`
- `website.content.classes.hero.chips[]`
- `website.content.memberships.hero.chips[]`
- `website.content.contact.hero.chips[]`
- section-specific `points[]` arrays where the template renders a fixed authored list

String fields continue to use the existing nested content structure.

## Settings UI

### Overview

Add a compact `Site chrome` card with:
- site label
- footer tagline

This is the right place because those fields are global, not page-specific.

### Content tab

Keep the current page tabs, but expand each page editor with:
- `Hero chips` as three short text inputs
- missing section eyebrows
- highlight bullet inputs where the template still renders authored list items

Saved values remain real values. Empty values continue to fall back to theme defaults, with placeholders showing the current theme language.

## Public Rendering

### Shared components

- `nav.blade.php` should use `website.content.site.nav.label` with fallback to `<template name> website`
- `footer.blade.php` should use `website.content.site.footer.tagline` with fallback to the existing tagline
- `hero.blade.php` already supports chip arrays, so templates only need to pass registry-backed arrays instead of hardcoded literals

### Template pages

For each family and page, replace the remaining hardcoded authored copy with `data_get($website['content'], ...)` lookups.

This specifically includes:
- hero chips
- section eyebrows that are still plain string literals
- authored highlight/bullet rows that are still inline arrays

## Save UX

The settings header needs a visible primary action on desktop.

Changes:
- make `Save changes` always visible in the website settings header on desktop
- keep the mobile sticky bottom save bar
- add a stable selector for tests so this does not regress again

## Validation

Expand request validation to accept:
- `content.site.*.*` strings
- `content.*.*.chips` arrays
- `content.*.*.chips.*` strings
- `content.*.*.points` arrays
- `content.*.*.points.*` strings

Use shorter max lengths for chips and labels than long-form copy.

## Testing

Add coverage for:
- settings page rendering site-chrome and hero-chip inputs
- persistence of `site.nav.label`, `site.footer.tagline`, and hero chip arrays
- public Yoga home rendering saved nav label, chip overrides, and footer tagline
- visible header save action on settings page
