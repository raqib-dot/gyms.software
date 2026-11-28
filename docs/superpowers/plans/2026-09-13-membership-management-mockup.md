# Membership management public page

The supplied mockup is the approved design. Implement it in the existing React marketing entry, inside the shared public navigation/footer. Keep all styling under `mm-page`, use native React/SVG product previews, and retain light/dark themes and mobile layouts. No changes to tenant membership screens.

1. Add a route regression test for `/features/membership-management-software` and localized equivalents. Keep existing route names as the canonical destination, and redirect the former shorter URLs so public links and the sitemap resolve to the requested slug.
2. Replace the generic membership page with dedicated React composition and reusable product previews. Reproduce the hero, eight tiles, plan table, entitlements/freezes/reminders cards, example memberships, benefits and trial banner. Use anchors for feature navigation and working public contact/signup actions. Keep example data clearly illustrative. Use verified billing intervals and avoid unsupported customer outcome claims.
3. Update server-rendered copy and fallback through the existing Blade payload. Include the catalogue currency trial price. Preserve signup-closed waitlist handling, canonical/hreflang metadata and English fallback for untranslated locales.
4. Build production assets, run the focused PHP route/view tests, and review browser screenshots at desktop and mobile widths in both themes. Check console errors, overflow, section links, plan filtering, trial actions, no-JavaScript fallback and legacy redirects.

Files: `routes/web.php`; `lang/en/membership-management-feature.php`; `resources/views/marketing/features/membership-management.blade.php`; `resources/views/marketing/solution-page.blade.php` (optional payload extension); `resources/js/marketing-feature-membership-management/{index,MembershipManagementPage,MembershipPreviews}.jsx`; `resources/css/marketing-membership-management.css`; `tests/Feature/MembershipManagementFeaturePageTest.php`; `tools/playwright/verify-membership-marketing.mjs`.

Verification completed: production build; 12 PHP tests / 110 assertions for the membership page and three other public pages; 12 browser viewport/theme combinations, plan filtering, date selector, anchors, localized routes, legacy redirects and no-JavaScript fallback. No browser runtime errors or horizontal overflow.

Commands: `php artisan test --no-coverage --compact --filter='MembershipManagementFeaturePageTest|GymSolutionsPageTest|YogaSolutionsPageTest|MartialArtsSolutionsPageTest'`; `npm run build`; `node tools/playwright/verify-membership-marketing.mjs http://127.0.0.1:8011`.

Local preview uses the existing local admin node registry UUID as a process environment override. No database or saved environment changes are required. Screenshots and browser report are in `storage/app/membership-marketing-review/`.
