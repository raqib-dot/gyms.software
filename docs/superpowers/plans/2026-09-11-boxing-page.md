# Boxing solution page implementation plan

**Goal:** Implement the supplied mockup at `/solutions/boxing-gym-management-software` and link it in the footer and Solutions mega menu.

**Architecture:** Follow the existing Laravel localized solution routes, shared public shell, JSON copy payload, React mount and no-JavaScript fallback. Add isolated boxing page components and styles. Preserve the existing working-tree changes.

**Design:** Use the supplied mockup as the approved design: pale blue background, blue highlighted headings, dashboard and booking phone, seven feature links, four alternating feature panels, membership examples, four benefits, three illustrative stories, metric strip and photographic closing CTA. Use generated boxing photography with HTML overlays. Label sample product data, prices and supplied example stories. Match the existing signup/waitlist, language and theme behavior.

- [x] Add route, navigation, rendered content and signup state coverage and confirm failure before implementation.
- [x] Add boxing copy, React page and interactive previews, scoped CSS and Blade wrapper. Build responsive layouts from the supplied composition.
- [x] Wire canonical/localized routes, sitemap, shared footer/menu and Vite entry. Connect demo, signup/waitlist, feature, phone and plan actions.
- [x] Generate and optimize three boxing photos and document the prompts.
- [x] Run focused PHP tests and production build. Check desktop/mobile, light/dark, interactive controls, destinations, locale and no-JavaScript fallback in the browser.

Work in the existing local checkout so the running server on port 8010 serves the implementation. Leave changes uncommitted for review.

## Verification

- Production build passed in 18.01 seconds.
- All eight solution pages and shared mega menu: 26 PHP tests, 258 assertions passed.
- Browser checks passed at 320, 390, 540, 768, 860, 861, 1024 and 1366 pixels in light and dark themes, with no horizontal overflow or duplicate IDs.
- Verified chart period changes, timetable filters, dashboard View all, feature anchors, phone and membership destinations, demo links, signup/waitlist modal, footer and desktop/mobile Solutions links, locale redirect, sitemap, French canonical/contact URLs and no-JavaScript fallback.
- Reviewed desktop and mobile screenshots. Independent review identified an occluded View all link, which was fixed by reserving space beside the phone. Reviewer confirmed the fix; regression clicks cover all 16 layouts. No remaining review findings.
- Screenshots, layout report and build log: `storage/app/boxing-page-review/`.
- Three boxing photos total 259,638 bytes. Built-in ImageGen outputs are saved as project WebP assets under `public/images/solutions/boxing/`; the full prompts and asset descriptions are in that folder's `README.md`.
- Existing unrelated working-tree changes were preserved. Changes remain uncommitted.

## Follow-up: homepage typography and width

The requested alignment uses the homepage's 1440px maximum container, responsive gutters, Plus Jakarta Sans headings, responsive hero font sizes, 18px desktop hero copy, and 16px buttons/body copy. Cards and footer text use the homepage's reading scale. Narrow feature cards stack to keep words intact, and the closing photo stacks below its copy on small screens.

Computed container width and hero heading/body/button typography match the homepage at 14 viewport widths from 320px to 2000px. The follow-up production build passed in 16.85 seconds. Comparison script and updated visual checks are under `storage/app/boxing-page-review/`.
