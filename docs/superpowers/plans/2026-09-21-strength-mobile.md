# Strength template mobile fixes

Goal: repair the mobile navigation on flexfitnessgym.uk and improve phone spacing while preserving the Strength & Conditioning design.

The live 390px viewport reproduces a 115px menu panel: the fixed overlay is a child of a header with backdrop-filter. The source also emits a UTF-8 BOM above that header. Mobile heroes have excessive top padding, and the fixed home CTA needs reserved footer space.

- [x] Add a rendered-DOM regression test: menu outside header, accessible dialog, no rendered BOM. Confirmed failure before fixing and success afterward. Used a disposable MySQL database because existing migrations contain MySQL-specific syntax.
- [x] Move the overlay alongside the header; add viewport sizing, safe-area padding, focus containment/return, Escape dismissal and desktop breakpoint cleanup.
- [x] Reduce phone logo and hero spacing, allow long headings to wrap, reserve space below the homepage footer, and keep mobile selectors comfortably readable.
- [x] Run tenant website tests, Blade checks and production build. Inspect local rendered home, memberships, facilities and contact pages at 320px, 390px, 768px and desktop; verify menu scrolling, closing, links and rotation.

Implementation stays in the existing Blade components and templates. No dependency or data changes are needed. Live deployment status must be reported separately from local verification.

## Verification

- 33 tenant website PHP tests passed (1,909 assertions), covering rendering, content overrides, card layering, SEO and asset policy. The temporary preview-rendering test also passed.
- Five existing JavaScript template/width checks and the view-reference check passed. Production Vite build passed; git diff whitespace check passed.
- Browser inspection at 320, 390, 768 and 1280px: home, memberships, facilities and contact have no overflowing text or controls. No browser console errors on the verified preview.
- The menu fills an 844px phone viewport; at 844x390 landscape it scrolls to accommodate all controls. Escape, close button, focus wrapping/return, navigation links and desktop resize cleanup were verified.
- Review identified anchor overlap after restoring sticky navigation. Section offsets now follow the measured header height; Contact's location target starts below the header. Footer clears the fixed CTA.
- Global CSP lint reports an existing missing nonce on the JSON data script at resources/views/settings/website.blade.php:58, unchanged by this work. The changed menu script retains its nonce. The i18n command only checks committed diffs, so its no-op output is not treated as validation of this working tree.
- Changes remain local and have not been deployed to flexfitnessgym.uk.
