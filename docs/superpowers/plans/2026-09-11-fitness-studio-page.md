# Fitness studio page implementation plan

**Goal:** Build `/en/solutions/fitness-studio-management-software` using the user-supplied mockup as the approved design.

**Architecture:** Reuse the Laravel public shell, locale-aware solution payload and fallback, and React studio preview components. Keep the fitness layout and styles scoped to this page. Use generated studio photography, real navigation destinations, and existing signup availability.

**Design:** Pale blue background, blue highlighted headings, dashboard and booking phone hero, six feature cards, four alternating feature panels, membership cards, four benefits, three studio workflow cards, compact capability strip and photographic closing CTA. Keep example prices and product data labelled. Use factual studio workflows in place of unverified customer endorsements and performance claims.

- [x] Add route, navigation and signup-state coverage; confirm the new route is initially absent.
- [x] Create localized page copy, Blade wrapper, React page and preview data, scoped CSS and compressed photos.
- [x] Connect localized routes, sitemap, solution overview, shared navigation and Vite entry.
- [x] Run the focused solution/navigation PHP tests and production build; inspect desktop/mobile, dark mode, links, and browser errors.

Work directly in the user's existing local checkout so port 8010 serves the result. Preserve existing untracked assets and leave changes uncommitted.

## Verification

- Final production build passed (20.02 seconds). Three WebP photos total approximately 293 KB.
- Focused PHPUnit suite: 20 tests, 198 assertions, passing with `--no-coverage`; includes all six solution pages and the shared mega menu.
- The broader 32-test navigation run had one unrelated existing failure: `MarketingNavigationPagesTest::marketing_home_primary_ctas_start_registration` expects an old homepage CTA class/text at line 217. The homepage template and that test were not modified.
- Browser layout checks passed at 320, 390, 540, 768, 820, 900, 1024 and 1366 pixels in both themes, with no horizontal overflow. Reviewed desktop sections and mobile hero/membership screenshots.
- Verified all photos load, feature anchors exist and scroll below the fixed header, the mobile Solutions menu includes Fitness Studio, and Book live demo opens the contact page.
- Language switching preserves the fitness route and localized canonical/contact URLs; untranslated page copy follows the existing English fallback.
- Independent review resolved two findings: removed an unsupported automated class-reminder promise and restored the single-column no-JavaScript fallback styles. Reviewer confirmed no remaining findings.
