# Cloud access control mockup implementation plan

**Goal:** Implement the supplied design in React at `/features/cloud-access-control`.

**Architecture:** Retain the Laravel marketing shell, localized routes, serialized copy, signup availability and non-JavaScript fallback. Replace the generic access-control page with dedicated, scoped React components and CSS. The supplied mockup is the approved visual direction.

**Tech stack:** Laravel Blade/PHP, React 19, Vite, scoped CSS, Playwright.

## Constraints

- Preserve existing uncommitted work and shared navigation/footer behavior.
- Follow the mockup's pale blue ribbons, compact white cards, blue icons, dashboard/phone hero, eight feature links, entry table, methods/rules, photo review, occupancy, business cards and closing offer.
- Reuse the existing gym check-in photograph. Render interface illustrations in React and label example data.
- Preserve actual product behavior: photos are reviewed against registered photos; do not claim automatic facial matching or invent customer endorsements or measured results.
- Preserve signup/waitlist behavior, localized links, theme support and usable mobile layouts.

## Tasks

- [x] Add route/payload regression coverage; run it before route changes.
- [x] Make the requested URL canonical and redirect the legacy path for unprefixed and localized routes.
- [x] Add marketing copy, image payload and locale-aware trial price.
- [x] Implement `AccessControlPage.jsx`, `AccessPreviews.jsx`, `AccessIcons.jsx`, and `marketing-access-control.css`.
- [x] Build the frontend and run route/payload tests.
- [x] Verify browser rendering at 320, 390, 768, 1024, 1440 and 1920 pixels, in light and dark themes. Check example controls, links, fallback and console errors; save desktop/mobile screenshots.
- [x] Review the final diff and report the finished page.

## Verification

- Production Vite build passes.
- Nine focused PHP feature/navigation tests pass (73 assertions).
- Playwright verifies controls, keyboard switches, all 12 viewport/theme combinations, visible content bounds, 18 existing feature/solution destinations, localized URLs, legacy redirects and no-JavaScript fallback without browser errors.
- Desktop and mobile screenshots reviewed in `storage/app/cloud-access-control-review/`.
- Independent read-only code review found no important integration issues.
- Follow-up request completed: existing feature pages now have direct localized links in the shared desktop/mobile menus and footer. Existing solution links retained.
