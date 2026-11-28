# Staff management mockup implementation

**Goal:** Implement the supplied design on the existing staff management feature route.

**Architecture:** Keep the Laravel route, localized payload, public navigation/footer and no-JavaScript fallback. Replace the generic React page with a dedicated composition, small illustrative product previews and page-scoped CSS. The supplied mockup is the approved visual design. Work in the current workspace while preserving the existing feature-page changes.

**Constraints:** Preserve existing product facts, localized links and registration/waitlist behavior. Use responsive, accessible HTML for previews, local artwork for the staff cutout, and both light and dark themes. Do not change staff administration or introduce backend features. Illustrative dashboards do not submit real staff changes.

- [x] Implement the hero, staff cutout, roster, floating metrics, wave background and six anchor cards.
- [x] Add alternating roles, invitations, coach, activity, security and team scheduling sections with product previews.
- [x] Add four benefits, six workflow steps and the two-action closing banner.
- [x] Verify production build and existing marketing tests; check responsive layouts, anchors, CTA destinations, localization, waitlist and fallback in a browser.

Files: `resources/js/marketing-feature-staff-management/StaffManagementPage.jsx`, `StaffPreviews.jsx`, `StaffIcons.jsx`, `index.jsx`, `resources/css/marketing-staff-management.css`, `resources/views/marketing/features/staff-management.blade.php`, `lang/en/staff-management-feature.php`, `public/images/features/staff-management/`.

Verification: `npm run build`; targeted marketing PHPUnit tests; Playwright checks at 320, 390, 768, 1024, 1440 and 1920 pixels in light and dark themes, plus screenshot inspection.

Results: full production build passed; 11 targeted PHP tests passed with 89 assertions; Playwright passed all 12 viewport/theme combinations, feature-card containment, working anchors and CTA destinations, closed-registration dialog opening/closing, English/French routes and the no-JavaScript fallback. No runtime errors or broken images. Desktop and mobile screenshots were inspected and an independent focused code review found no actionable issues. Staff artwork is an approximately 200 KB local JPEG; product previews reuse it for small portraits.

Local review: `storage/app/staff-preview-router.php` provides a temporary loopback preview at port 8013 because this local database lacks its registered master host. This is an ignored review helper; production host resolution and application routes were not changed.
