# Independent gyms solution page

Implement the supplied mockup as a React page at `/en/solutions/gyms`, within the existing Laravel marketing shell. Preserve the airy blue design, dashboard and phone composition, six feature cards, alternating product sections, owner benefits and closing statement. Use generated gym photos, the existing dumbbell image and illustrative UI with clearly labelled sample data. Replace unsupported customer quotes and numeric outcome claims with practical owner workflows.

1. Add focused PHP coverage for the named localized route, shared mega menu/footer destination, a single trial CTA, signup closure message and safe JSON serialization. Use service doubles and view rendering to avoid changing the development database.
2. Register localized and unprefixed routes, include the page in the sitemap, and update the shared footer navigation source (also used by desktop/mobile mega menus and the React homepage). Link the independent-gym card on the solutions overview.
3. Add a page-specific Blade view, shared English copy, React entry and components, scoped responsive CSS and Vite entry. Reuse `SignupAvailabilityService` for both React props and server-rendered fallback. Suppress the header trial action on this page so it has one signup button. Keep all signup billing behaviour unchanged.
4. Build assets and run the focused PHP tests plus existing navigation/payload coverage. Run browser checks against a local preview for rendering, image loading, both signup states, escaped maintenance content, keyboard navigation, theme switching and layout at 320–1440px. Inspect desktop and mobile screenshots.

The requested label is “Start free trial”; the existing signup uses a paid trial. A clarification has been sent, and billing changes are outside this page's scope. Do not add unverified free-trial terms.

## Verification

- `npm run build`: passed. Existing homepage ribbon asset warnings remain unrelated to this page.
- `php artisan test --no-coverage --compact tests/Feature/GymSolutionsPageTest.php tests/Feature/MarketingMegaMenuTest.php tests/Feature/HomepageReactPayloadTest.php`: 9 tests passed, 94 assertions.
- `node tools/playwright/verify-gyms-solution.mjs http://127.0.0.1:8010`: 36 layout combinations passed, covering 9 viewport widths × 2 themes × 2 signup states. Also verified escaped maintenance copy, keyboard signup activation, desktop/mobile navigation, footer destination, feature targets, no-JS and unavailable-bundle fallback, French route and sitemap.
- Independent read-only code review: no actionable findings. Screenshots and the browser report are under `storage/app/gyms-page-review/`.
- Saved signup settings and billing were not modified. Changes are local and have not been deployed.
