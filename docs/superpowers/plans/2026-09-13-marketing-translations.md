# Marketing translations implementation plan

**Goal:** Translate every features and solutions page, their overview pages, and pricing into all 16 configured locales.

**Architecture:** Keep the approved React and Blade layouts. Supply real locale files for the existing page-copy namespaces, extract remaining visible React/Blade strings into translation catalogs, and resolve translations before rendering. No translation service runs in the visitor's browser or on page requests. Preserve route identifiers, CSS classes, brands, monetary amounts and placeholders.

**Tech stack:** Laravel language catalogs, Blade, React, Node tests, PHPUnit and Playwright.

## Tasks

- [x] Complete a source inventory for all 21 routes and their shared navigation, calls to action, preview labels, metadata and pricing states.
- [x] Extract pricing literals into `lang/en/pricing-page.php` and translate the existing pricing template without changing billing calculations.
- [x] Extract React preview/index literals into `lang/en/marketing-ui.php`; resolve through a small translator supplied with the active locale catalog by the public layout.
- [x] Extract shared header/footer and solutions overview Blade copy into `lang/en/marketing-shell.php`.
- [x] Add complete locale catalogs for all 15 non-English locales, including the 19 existing feature/solution copy files and the new UI catalogs. Preserve every structural key and placeholder.
- [x] Validate missing keys, placeholder parity, structural identifiers and accidental English fallbacks across every locale.
- [x] Build assets and test all 21 pages in all 16 locales; inspect representative long-text and Asian-language layouts, pricing controls, language switches and page metadata.
- [x] Review the final diff and resolve functional or translation issues before reporting completion.

## Verification

Run targeted PHP catalog and navigation tests without destructive application-database migrations. Run focused Node translation tests and the production Vite build. Browser checks must read rendered headings and text, not only the HTML language attribute. Exercise monthly/annual pricing and narrow screens, verify localized SEO descriptions, and preserve the session-independent language navigation from the preceding fix.

Completed verification:

- 336 rendered localized pages, 64 mobile layouts and 9 no-JavaScript fallbacks passed.
- 368 marketing URLs and all 16 expired-session language switches passed, including mobile and no-JavaScript navigation.
- 20 interaction checks passed across Thai, French, German, Japanese and Hindi, covering pricing cadence, unchanged prices, waitlist validation, CRM filters/messages and class booking previews.
- 58 targeted page/navigation tests passed; the final catalog and Blade detector group passed 47 tests with 218,788 assertions. Five focused React tests passed.
- Disposable-database checks passed: 19 locale tests and 29 signup/waitlist/SEO tests. Each temporary database was removed after its run.
- Production Vite build, PHP formatting, view-reference checks, Blade translation checks, CSP nonce checks and whitespace checks passed.
- Reviewed desktop German, Thai and Malay screenshots and a Japanese mobile screenshot. German, French and Malay headers retained their height without overlap or overflow at 390, 1024, 1180, 1280 and 1440 pixels.

## Scope constraints

The user explicitly requested completion of existing page translations; implementation proceeds with the current approved page design. Do not commit or push until requested. Existing unrelated working-tree changes are retained.
