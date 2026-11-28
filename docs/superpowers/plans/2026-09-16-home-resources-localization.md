# Homepage and resource localization implementation plan

**Goal:** Render the homepage and every resource page in all configured languages, adding Arabic and right-to-left presentation.

**Architecture:** Preserve the existing page layouts and Laravel locale routing. Extract page copy into committed language catalogs, resolve Blade copy on the server and supply React with the current locale dictionary. Keep identifiers, external links, prices and custom administrator content intact. Translation services must never run during a page request.

**Tech stack:** Laravel, Blade, React, PHP catalogs, PHPUnit, Node tests and Playwright.

## Work

- [x] Reproduce untranslated homepage and resource text with regression tests.
- [x] Translate homepage sections, previews, pricing labels, fallback and metadata through `home-page.text`.
- [x] Translate the resource index, Customer Stories, about, help center, downloads, blog index and all three articles through resource catalogs.
- [x] Register Arabic in locale configuration and verify direct links, selector options and locale normalization.
- [x] Supply complete locale catalogs with matching keys and placeholders, including existing Arabic marketing navigation and page catalogs.
- [x] Add Arabic document direction and targeted layout adjustments; retain readable numerical and technical content.
- [x] Run focused PHP and React regression checks, build assets, check rendered pages across all languages and inspect Arabic desktop/mobile layouts.
- [x] Review changes, fix material findings and document verification results.

## Verification

Use focused tests without `RefreshDatabase` against the existing environment. Any database migration tests must use a disposable database. Check rendered body text and metadata, not only language attributes. Exercise the home billing switch, resource navigation, and language changes on nested articles. Include no-JavaScript fallbacks and horizontal-overflow checks. Do not commit or deploy as part of this request.

### Results

- Focused PHPUnit suite: 45 tests, 288,170 assertions passed, without database refreshes.
- JavaScript translation and rendered-homepage checks: 8 tests passed.
- Production assets: `npm run build` passed.
- Browser coverage: 170 localized page checks passed (10 pages across all 17 locales), with additional mobile overflow, Arabic language-switch and no-JavaScript checks.
- Billing controls: English, Arabic, French, German and Japanese passed monthly/annual switching, missing-annual-price fallback and mobile/desktop layout checks using browser fixtures.
- Visually inspected Arabic homepage and pricing layouts at mobile and desktop widths.
- Catalog checks cover complete keys, interpolation placeholders, preserved plan names, safe rich-text tokens and untranslated long English passages. Review corrected Arabic terminology, Korean figures, German copy and several malformed translated rich-text spans.
- PHP formatting, the working-diff Blade text check and `git diff --check` passed. The repository-wide Blade checker scans committed historical changes, so its unrelated historical findings were evaluated separately from this working diff.

Embedded text inside existing dashboard screenshots and custom administrator-authored content remain as supplied. Legal privacy/terms documents are outside the homepage/resources scope. No commit or deployment was performed.
