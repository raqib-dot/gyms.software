# Branded mobile app mockup implementation

**Goal:** Rebuild the existing React feature page from the supplied 04:38 mockup while keeping the recently simplified wording.

**Architecture:** Keep the existing Laravel routes, localized payload, public navigation and no-JavaScript fallback. Replace the generic React layout with a dedicated page, reusable phone/tablet previews and scoped CSS. Use existing local photos. The branded iOS/Android monthly add-on is confirmed in `PackageAddonConfigService` and `BillingInvoicePdfService`; link enquiries to the existing contact page.

**Constraints:** Preserve other feature pages and existing route IDs. Keep readable text and light/dark themes. Trial wording must match the existing paid trial. Illustrative controls must not submit real member bookings or payments. Use current visit-history/member tools in the gym-routine section; do not invent an exercise-programming feature.

- [x] Add a focused PHP check for localized payload, app options, safe fallback and closed-registration handling.
- [x] Build the mockup hierarchy: hero/dashboard/two phones, platform labels, six shortcuts, six alternating cards, native add-on comparison, four benefits and final demo CTA.
- [x] Build isolated previews: account, class booking, payment tabs, visit history, joining plans and kiosk photograph. Label the examples; booking and plan controls change preview state only.
- [x] Update plain-language copy and local images in the Blade payload. Keep section anchors compatible with existing links.
- [x] Build Vite assets; run PHP checks and browser checks for routes, links, preview interaction, console errors, text clipping, responsive layouts and both themes. Inspect screenshots against the reference.

## Verification

- Production Vite build passed.
- 11 focused PHP tests passed (89 assertions), including registration closure, localization and shared navigation.
- `tools/playwright/verify-branded-mobile-app.mjs` passed: six widths from 320 to 1920 in both themes; preview interactions, keyboard focus, tab navigation, links, localized routes and no-JavaScript fallback.
- Preview labels and the last row of the activity calendar remain inside the cropped device frames.
- Independent review findings fixed: joining-preview focus restoration and small marketing text contrast. Link/badge/button contrast checked at 4.95:1 or higher on light backgrounds.
- Screenshots and browser report: `storage/app/branded-mobile-app-review`.
