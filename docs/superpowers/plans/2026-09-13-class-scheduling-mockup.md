# Class scheduling mockup implementation

**Goal:** Follow the supplied class scheduling and booking feature-page mockup on the existing public route.

**Architecture:** Retain the Laravel page, localized copy, shared navigation/footer and no-JavaScript fallback. Replace the generic React renderer with a dedicated page, small product-preview components and scoped CSS. The supplied mockup is the approved design; implement directly in the current workspace alongside the existing feature-page edits.

**Constraints:** Preserve existing product facts and the paid-trial/waitlist behavior. Keep page-level text readable, dark mode supported and layouts responsive. Product previews use illustrative data and local assets; they never submit bookings. No backend scheduling changes, new dependencies or unrelated file edits.

- [x] Build the split hero with a weekly timetable, six shortcuts and blue wave backdrop.
- [x] Build five alternating white sections with timetable, waiting-list, booking-rule, instructor and online-booking previews.
- [x] Add four benefit cards, five numbered workflow steps and the closing demo CTA.
- [x] Connect demo/trial links to existing destinations and retain registration availability handling.
- [x] Verify Vite build and existing marketing PHP tests, then check local routes, desktop/mobile layouts, both themes, section links, no-JavaScript fallback and preview interactions in Playwright. Inspect screenshots against the mockup.

Files: `resources/js/marketing-feature-class-scheduling/ClassSchedulingPage.jsx`, `SchedulePreviews.jsx`, `ScheduleIcons.jsx`, `index.jsx`, `resources/css/marketing-class-scheduling.css`, `resources/views/marketing/features/class-scheduling.blade.php`. Any copy adjustment remains in `lang/en/class-scheduling-feature.php` and preserves prior edits.

Verification: production Vite build passed; 11 existing marketing PHP tests passed (87 assertions); Playwright passed booking/cancellation and per-day state, anchors, localized routes, no-JavaScript fallback, and 12 viewport/theme combinations. Desktop and mobile screenshots were inspected, including the booking preview at 320px. Code review findings for booking contrast and matching visible/accessible button labels were fixed. No runtime errors or page overflow found.
