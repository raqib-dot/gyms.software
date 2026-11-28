# Billing and payments mockup implementation

**Goal:** Apply the supplied billing and payments mockup to the existing public feature page.

**Architecture:** Preserve the Laravel route, localized payload, public navigation/footer, signup availability and no-JavaScript fallback. Replace the generic React page with a dedicated composition, small code-based product illustrations and scoped CSS. The attached mockup is the approved design; implementation stays in the current workspace with existing changes preserved.

**Constraints:** Use the existing product facts for Stripe, GoCardless, one-off PayPal, cash, retries, access rules, member billing and invoices. Keep the 14-day trial wording; do not advertise a free trial. Product previews use illustrative data and never charge a payment or connect a real account. Support mobile, tablet, desktop, dark mode and keyboard-accessible navigation. No backend billing changes or new dependencies.

- [x] Implement the split hero, billing dashboard, six anchor cards and flowing blue background.
- [x] Build payment-account, dark recovery-rule, member phone/invoices, front-desk payment/receipt and ledger sections.
- [x] Add four benefit cards, six workflow steps and the closing trial/demo actions.
- [x] Verify production build, targeted marketing tests, anchor and CTA behavior, waitlist, localized routes and fallback. Inspect screenshots in both themes at representative screen sizes.

Files: `resources/js/marketing-feature-billing-and-payments/BillingAndPaymentsPage.jsx`, `BillingUi.jsx`, `BillingPreviews.jsx`, `index.jsx`, `resources/css/marketing-billing-payments.css`, `resources/views/marketing/features/billing-and-payments.blade.php`, `lang/en/billing-and-payments-feature.php`, `tools/playwright/verify-billing-payments.mjs`.

Validation commands: `npm run build`; existing marketing PHPUnit tests with `--no-coverage`; `node tools/playwright/verify-billing-payments.mjs` against the existing local preview server on port 8013.

Results: full production build passed; 13 targeted marketing PHP tests passed with 108 assertions; Playwright passed 12 viewport/theme combinations, anchors, trial/demo destinations, closed-signup dialog, localized routes and no-JavaScript fallback. Additional inspection found no internal preview overflow at 320, 390, 640, 768, 1024 and 1440 pixels. Light/dark desktop and mobile screenshots were inspected. Independent focused code review found no actionable issues. No backend payment configuration or production routing changes were made.

Screenshots and browser report: `storage/app/billing-payments-review/`. Uses the existing local-only preview router on port 8013 because the development database does not have a registered master host.

Follow-up: matched the homepage width by using the shared `--marketing-container` token and removing billing-specific responsive width overrides. Browser measurements confirmed identical content widths and left/right edges at 320, 390, 768, 1024, 1440, 1920 and 2560 pixels. Hero spacing reserves room for the decorative note within the wider layout.
