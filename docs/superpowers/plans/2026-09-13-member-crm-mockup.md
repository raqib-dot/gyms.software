# Member CRM mockup implementation

**Goal:** Implement the supplied 05:12 Member CRM mockup at the existing localized and unprefixed feature URLs.

**Architecture:** Dedicated React page, scoped `crm-` CSS and small SVG icons; retain the public shell, existing routes and Blade fallback. Build dashboard/profile/table/composer/mobile previews as HTML and React. Use fictional example data, the existing local sample portrait and initial avatars. Preserve the user's earlier request for clear wording.

**Constraints:** No backend CRM changes, real member data, or real outbound messages. Reuse existing demo, trial/waitlist and related feature URLs. Show real supported capabilities: member details/notes, attendance, expiring memberships, payment problems, email/SMS (SMS add-on), CSV lists and entry credentials. Keep the shared header/footer and other completed pages intact.

- [x] Add regression checks for localized links, readable fallback and closed-registration handling.
- [x] Build the hero dashboard, six feature links, profile tabs/editing example, inactivity filters, follow-up categories, message draft example and two mobile previews.
- [x] Match the pale blue ribbons, compact alternating sections, benefits, six-step process and closing CTA; support light/dark and mobile layouts.
- [x] Verify production build, PHP tests, real browser interaction and keyboard behavior, links, both themes, narrow screens, loaded images and fallback.
- [x] Review the completed changes and screenshots; resolve actionable findings.

## Verification

- Production build passed.
- Focused PHP suite: 13 tests, 108 assertions passed, including shared navigation and the previous feature pages.
- Playwright: 12 combinations of light/dark theme and 320–1920px viewport widths; profile edits, keyboard tabs, attendance filters, follow-up selection, local message drafts, URLs, images and no-JavaScript fallback passed.
- Reviewed desktop, mobile and dark-mode screenshots in storage/app/member-crm-review.
- Review findings resolved: stronger muted-text contrast and correct localized fallback section links. Preview actions made no mutating network requests.
