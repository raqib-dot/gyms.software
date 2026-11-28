# Multi-location mockup implementation

The attached mockup is the approved design. Replace the generic multi-location React page with a dedicated composition while retaining the existing localized route, copy, feature anchors, shared navigation/footer and Blade fallback. Use the homepage's content width and responsive heading sizes.

- [x] Create reusable dark dashboard frames and location photography for the hero, linked network map, member access panel, location websites, platform monitoring and data protection previews.
- [x] Build six shortcut cards, five alternating feature panels, four benefits, six setup steps and a closing CTA with connected location portraits.
- [x] Preserve supported linked-member records, plan-based access, site branding, platform-team monitoring and deletion/move protection. Preview controls are illustrative, not interactive account controls.
- [x] Verify routes, escaped payloads, signup/waitlist actions, build, responsive light/dark layouts, image loading, anchors and fallback.

The existing trial and registration availability remain authoritative. The mockup's video action is replaced with a working demo link because this page has no video source. Location imagery is generated illustration, with the existing fictional member portrait and gym check-in photo reused. All assets live in the repository; no new packages or backend behavior.

Files: `resources/js/marketing-feature-multi-location/`, `resources/css/marketing-multi-location.css`, `resources/views/marketing/features/multi-location.blade.php`, `lang/en/multi-location-feature.php`, `public/images/features/multi-location/`, `tests/Feature/MultiLocationFeaturePageTest.php`, `tools/playwright/verify-multi-location.mjs`.

Validation: targeted PHP page and navigation tests with `--no-coverage`, `npm run build`, browser checks on port 8013 with screenshots in `storage/app/multi-location-review/`.


Completed validation:
- Production build passed.
- Multi-location page, mega menu and shared header tests passed: 5 tests, 47 assertions.
- Browser checks passed at 320, 390, 640, 768, 1024, 1440, 1920 and 2560 pixels in light and dark themes. Content widths and hero font size/line-height match the homepage exactly; no horizontal overflow or clipped reading text.
- Confirmed six shortcut anchors, trial/demo URLs, both closed-signup waitlist dialogs, deep links, locale routes, loaded images and no-JavaScript fallback.
- Reviewed desktop/mobile screenshots in `storage/app/multi-location-review/` and the browser report there.
- Independent review caught the gym-specific fingerprint restriction. The cross-location previews now use supported QR/PIN/front-desk options. Re-encoded the member image from 1.97 MB to 129 KB; corrected photo cropping and preview logo spacing during visual review.
