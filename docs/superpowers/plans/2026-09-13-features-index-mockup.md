# Main features page React implementation

The supplied mockup is the approved design. Implement it in the current workspace, preserving the existing localized routes, feature anchors, navigation, footer, SEO and trial pricing currency. Use the homepage's shared content width and responsive heading sizes.

Architecture: move the existing feature copy into `lang/en/features-index.php`; build the hero, feature menu, numbered cards and closing offer in `resources/js/marketing-features-index/`; load scoped `resources/css/marketing-features-index.css` through a new Vite entry. Keep a complete Blade fallback generated from the same payload. Reuse the existing registration waitlist behavior and shared marketing background. No new dependencies or bitmap artwork are needed.

- [x] Verify localized destination links, escaped JSON, trial pricing and closed-registration behavior with focused PHP tests.
- [x] Implement the split hero and four-column menu with 11 feature tiles and one trial tile; retain the paid 14-day trial terms.
- [x] Implement the two-column feature grid, wide multi-location card, blue icon circles and closing offer with decorative rings.
- [x] Check the production build, desktop/mobile in both themes, anchors, navigation, waitlist, localized URLs and no-JavaScript fallback.

The nine feature detail pages retain their named route links. Email/SMS marketing and POS use clearly labelled contact links because they have no dedicated public detail pages. The mockup's “no credit card required” and monthly price wording are replaced with the existing paid-trial terms. Shared header and footer remain intact.

Validation: `php vendor/phpunit/phpunit/phpunit --no-coverage tests/Feature/FeaturesIndexPageTest.php tests/Feature/MarketingMegaMenuTest.php tests/Feature/MarketingHeaderNavigationTest.php`; `npm run build`; `node tools/playwright/verify-features-index.mjs` against port 8013.

Results: production build passed; six focused PHP tests passed (57 assertions), plus the existing pricing-currency comparison passed (five assertions). Browser checks passed all 16 viewport/theme combinations from 320px to 2560px, with identical homepage container widths and heading sizes. All 11 anchors, feature destinations, deep links, three waitlist controls, localized routes and the complete fallback were verified. Desktop, mobile and closing-panel screenshots were inspected under `storage/app/features-index-review/`.

Independent review found small light-mode text needed stronger contrast. Feature links and eyebrow text now use a separate blue with 5.45:1 contrast on white and 4.85:1 on the eyebrow background. Dark-mode colors were preserved and verified after the final build. No new packages, backend behavior, shared navigation or footer changes were needed.
