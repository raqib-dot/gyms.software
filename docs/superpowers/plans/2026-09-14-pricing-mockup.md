# Pricing mockup implementation

The supplied mockup is the approved visual direction: a pale blue background with diagonal ribbons, a split hero with dashboard preview, three-column plan cards, a highlighted popular tier, a compact comparison panel, two-column FAQ and a dark photographic closing banner. Preserve the live catalogue and trial terms unless the user requests the illustrative values.

## Implementation

- [x] Add a React payload to the existing pricing view, using its resolved catalogue prices, annual prices, localized copy, feature rows, signup availability and URLs. Retain server-rendered content as a fallback.
- [x] Build a focused pricing React entry, page components and scoped CSS. Use the existing shared navigation, footer and waitlist. Default to light while respecting the saved theme.
- [x] Make billing selection, unavailable annual plans, currency selection and FAQ disclosure accessible. Keep every published package available and preserve feature entitlements.
- [x] Verify catalogue serialization and existing pricing/localization tests, run the production build, and inspect desktop/mobile rendering and interactions in a browser.

## Files

`resources/js/marketing-pricing/` owns the React page. `resources/css/marketing-pricing.css` owns its styles. `resources/views/marketing/partials/pricing-react-props.blade.php` adapts existing server data. `resources/views/plans.blade.php` mounts React and keeps the existing fallback. Register the entry in `vite.config.js`; keep copy in `lang/*/pricing-page.php`.

## Verification

Run focused PHPUnit pricing tests, a production Vite build, and a browser check at desktop and narrow mobile widths. Verify annual/monthly switching, unavailable annual prices, custom/contact tiers, FAQ keyboard operation, theme switching, currency links, signup/waitlist behavior, and no page-level horizontal overflow.

Verified: production build passes; 7 focused PHP tests pass; browser checks pass for billing, FAQs, theme, navigation, translated copy, unavailable annual plans, sales tiers, waitlist and layout bounds at 320/390/768/1024/1440px. All six existing plans and paid trial terms are preserved.
