# Pricing currency AJAX implementation plan

**Goal:** Switch every pricing-page currency without a document navigation.

**Architecture:** Fetch the existing localized currency URL and read its inert `marketing-pricing-props` JSON. Keep the server's catalogue resolution, session preference, translations, annual prices, add-ons and trial calculations as the single source of truth. Replace React's payload atomically, retain billing selection and open FAQs, and update the current URL with `replaceState` after success.

**Tech stack:** Laravel Blade, React, Fetch/AbortController, Playwright.

## Constraints

- Preserve normal currency links for no-JavaScript and modified clicks.
- Keep current prices and selection until a complete response arrives.
- Cancel superseded requests and ignore their results.
- Preserve locale, unrelated query parameters and the fragment.
- Show a localized retry message on failure without navigating.
- Leave unrelated workspace changes intact.

## Work

- [x] Add a browser regression harness that mounts the actual pricing React page with deterministic server payloads. Verify all ten currencies, annual state, FAQ state, document identity, URL, rapid clicks, failed responses and retries.
- [x] Run the harness before implementing and confirm it catches document navigation.
- [x] Add a focused currency-loading hook and wire currency links, busy state and errors into the pricing page. Fetch same-origin HTML, validate the pricing payload, and update only from the latest request.
- [x] Add translated error copy to the pricing payload and a loading indicator to the existing currency styles.
- [x] Run the browser harness, existing pricing PHP checks, JavaScript checks and production build. Review the final diff.

## Verification results

- Browser regression passed for all ten currencies, annual/monthly prices, comparison and add-on prices, trial copy, signup URLs, open FAQs, errors/retries and stale responses. Review added passing regressions for restoring the displayed currency during a pending/failed request and retaining currency when changing language.
- Existing pricing PHP checks: 5 tests, 145 assertions passed. All 17 translated pricing files pass PHP syntax checks. View references and CSP checks passed.
- JavaScript suite: 363 passed, 2 existing failures in `tests/js/kiosk-rfid-sign-in.test.mjs`, asserting unchanged kiosk controller/service source patterns.
- Focused production Vite build of `resources/js/marketing-pricing/index.jsx` passed (33 modules). Full application builds stalled during CSS transformation and were stopped; this remains a verification limitation.
- Local Laravel browser smoke with the freshly built pricing bundle passed with one document navigation and no browser errors. Local catalogue data resolves currencies to USD; deterministic fixtures cover distinct responses for all ten currencies.
- No deployment performed.
