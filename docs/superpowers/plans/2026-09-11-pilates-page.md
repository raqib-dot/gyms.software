# Pilates solution page implementation plan

**Goal:** Implement the supplied mockup at `/solutions/pilates-management-software` in React.

**Design:** The user-provided image is the approved design. Preserve its pale blue canvas, compact eight-card feature row, dashboard/phone hero, four alternating feature sections, three membership cards, benefits, studio stories and closing photograph. Retain the site's navigation, locale switching, dark theme and signup availability.

**Architecture:** A Laravel solution wrapper and English translation payload mount a dedicated Pilates React page. Page-specific CSS scopes layout changes. Reuse the existing preview frame, icon, check, photo and mounting components. Dashboard dates and timetable filters update sample data; links use existing contact, registration and feature routes. Product previews and class prices are illustrative. Copy for testimonials and outcomes comes from the supplied mockup.

**Files:** `lang/en/pilates-solutions.php`, `resources/views/marketing/pilates.blade.php`, `resources/js/marketing-pilates/{index,PilatesPage,ProductPreviews}.jsx`, `resources/css/marketing-pilates.css`, `public/images/solutions/pilates/`, `tests/Feature/PilatesSolutionsPageTest.php`, `tools/playwright/verify-pilates-solution.mjs`. Integrate with `routes/web.php`, `vite.config.js`, and `app/Support/Marketing/FooterNavigation.php`.

- [x] Add focused route, localized navigation, safe payload and signup state tests; run and confirm missing page fails.
- [x] Implement the copy, React page, responsive styles and sample product previews; add optimized studio photos.
- [x] Connect locale routes, sitemap, navigation and Vite entry.
- [x] Run focused PHP tests and production build; inspect desktop/mobile and dark theme; exercise timetable, chart selector, anchors and CTAs.

Work in the existing checkout so the local server serves the result. Preserve the user's other uncommitted work and leave changes uncommitted.

## Verification

- Production Vite build passed in 17.48 seconds. The three WebP images total 391,560 bytes.
- Focused PHPUnit tests passed: 23 tests, 228 assertions, covering all seven solution pages and the shared mega menu. New Pilates tests cover the raw redirect, locale routes/navigation, searchable fallback, canonical URL, single trial action, demo navigation and safe closed-signup payload.
- Playwright passed 16 layout checks: widths 320, 390, 540, 768, 860, 861, 1024 and 1366 in light and dark themes. No page/internal overflow or duplicate IDs.
- Exercised the timetable's 7/10/12-row filters, chart period selector, feature anchors, contact CTA, closed signup waitlist dialog, French locale/canonical/contact paths, and no-JavaScript fallback. No browser errors.
- Visually inspected desktop light/dark, mobile hero and membership panels. Screenshots and JSON report are in `storage/app/pilates-page-review/`.
- Independent review resolved control contrast: inactive filters 4.78:1, active filters 4.94:1, plan/phone buttons 4.89:1. Reviewer found no actionable regression in the optional Pilates-only header demo CTA.
- Shared navigation receives an optional `marketingNavigationDemo` flag from the Pilates wrapper. Other pages keep their existing guest/owner navigation.
- `git diff --check` passed for the scoped changes.

## Homepage sizing follow-up

The user requested the homepage font sizes and page width. Removed Pilates-specific width and reading-size overrides so the page inherits the shared marketing scale. Headings now use the homepage's Plus Jakarta Sans font, main content uses Inter, and the container follows the shared 1,440px maximum and responsive gutters. Feature cards use four columns on desktop, two on tablet and one on mobile to accommodate the larger type. Removed the forced hero line break and increased footer, story and metric labels to the homepage reading scale.

Browser measurements match the homepage exactly at 1920, 1366, 768 and 390 pixels for container width, hero, lead, section heading, feature heading, body and button sizes. The comparison is recorded in `storage/app/pilates-page-review/homepage-sizing.json`. Production build passed in 16.95 seconds; the existing 16 browser layout/theme checks and interaction checks passed, and desktop/mobile screenshots were visually inspected.
