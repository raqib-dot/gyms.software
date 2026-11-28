# Public page localization design

## Goal

Every gyms.software visitor should receive the public marketing site in a supported language appropriate to their country, then continue browsing in that language. This applies only to the gyms.software public site. Logged-in product screens, super-admin screens, kiosks, and customer gym websites remain outside this change.

## Page scope

The localized public surface comprises:

- the homepage;
- pricing and the add-on catalogue;
- the platform features index and every feature detail page;
- the solutions index and every solution detail page;
- resources, including the resources landing page, help centre, downloads page, blog index, public articles, and about page.

Public legal, contact, login, registration, and authenticated pages are not added to this project. Existing localization on those pages remains in place.

## Selected approach

Use server-side locale resolution and locale-prefixed routes. This follows the existing Laravel translation catalogue and `LocaleResolver` architecture.

Two alternatives were rejected:

1. Client-side translation after the English page loads would flash English content, weaken accessibility and SEO, and duplicate routing logic in JavaScript.
2. Rendering translated text on unprefixed URLs would show the right language, but the URL, canonical metadata, navigation state, and shareability would remain ambiguous.

For an unprefixed GET request in scope, the server resolves the locale and redirects to the equivalent locale-prefixed route. An explicit locale prefix always wins. The language switcher changes the prefix and records the visitor's explicit choice. Internal links retain the active prefix.

## Locale resolution

The public site uses the existing precedence:

1. locale in the route;
2. an explicit visitor choice stored in the session or cookie;
3. a trusted Cloudflare country mapping;
4. the browser `Accept-Language` header;
5. English fallback.

Automatic country and browser guesses are not persisted. The locale prefix reached by the visitor carries the choice while browsing, and a manual language selection is persisted. This avoids locking a travelling visitor or VPN user into an earlier automatic guess.

Only supported locales may enter a localized route. Unsupported countries or languages use English. Missing individual translation keys also fall back to the English catalogue rather than breaking the page.

## Translation catalogues

The English catalogues remain the structural source of truth. Each of the 16 other supported locales must have the same keys for every catalogue used by an in-scope page:

- `home-page.php`;
- `pricing-page.php`;
- `features-index.php` and all `*-feature.php` files;
- all `*-solutions.php` files;
- `resources-page.php` and any resource-specific catalogue introduced to remove inline English;
- shared marketing shell and UI catalogues used by those pages.

Product names, plan names, currency codes, prices, URLs, technical identifiers, and proper nouns remain unchanged. Visible prose, metadata, accessibility labels, buttons, form labels, validation messages shown on these pages, and structured-data descriptions are localized.

## Routing and navigation

Every in-scope unprefixed route has one deterministic localized counterpart. Redirects preserve safe query parameters such as a pricing currency selection and discard no fragment client-side behavior. POST and download endpoints keep their existing security and authorization behavior; only the GET pages and the URLs emitted by their forms and links become locale-aware.

The header, footer, cards, breadcrumbs, calls to action, and resource links always point to the active locale. Switching language stays on the equivalent page when that route exists and otherwise goes to the localized homepage.

## SEO and document behavior

Each localized page renders:

- the correct `<html lang>` value and right-to-left direction for Arabic;
- a canonical URL for its own locale-prefixed route;
- `hreflang` alternatives for every supported locale plus `x-default`;
- localized title, description, Open Graph text, and structured-data descriptions;
- a locale-preserving sitemap entry.

Unprefixed public URLs remain compatible entry points but redirect to a localized canonical URL.

## Error handling

An invalid locale prefix returns the existing not-found response and must not be treated as an arbitrary page slug. A missing translation key falls back to English and is detected by catalogue-parity tests. Country detection is accepted only from a trusted Cloudflare request. Redirects must not accept an external destination.

## Verification

Automated coverage will verify:

- every in-scope unprefixed GET redirects to the country-resolved prefixed equivalent;
- explicit visitor choices override country and browser detection;
- every localized GET route returns successfully for all 17 supported locales;
- all locale catalogues have exact key parity with English and contain no blank values;
- representative non-English pages do not leak the corresponding English source strings;
- internal navigation, forms, canonical links, `hreflang`, sitemap entries, document language, and Arabic direction stay localized;
- pricing amounts, plan names, add-on keys, and currency selections are unchanged by translation.

Browser checks will cover desktop and mobile navigation across the homepage, pricing, a feature page, a solution page, and a resource page in left-to-right and right-to-left locales.

## Release boundary

The change will be implemented from the current production branch in an isolated worktree. Deployment will use the existing production workflow only after focused localization tests, the relevant regression suite, the frontend build, and browser checks pass.
