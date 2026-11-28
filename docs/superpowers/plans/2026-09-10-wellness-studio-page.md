# Wellness studio page implementation plan

Build `/en/solutions/wellness-studio-management-software` from the supplied mockup. Use the existing React solution layout and server fallback, with a session dashboard, booking phone, seven-session timetable, booking and client photos, membership cards, benefits, daily workflows and closing studio photo.

1. Add failing PHP coverage for localized route/navigation, one trial CTA, searchable wellness copy and safely escaped Maintenance message.
2. Share the existing cycling page's session, booking and membership preview components/styles with the new wellness page. Keep page-specific preview data in each page's wrapper and preserve cycling's appearance. Add wellness copy focused on supported class scheduling, instructors, locations, memberships, booking allowances and client communications. Label illustrative data/prices and avoid unverified testimonials or results.
3. Add wellness routes, localized metadata, sitemap, mega/mobile/footer/overview links and Vite entry. Generate three studio photos and document their prompts and provenance.
4. Build assets, run the focused PHP suite for all solution pages and shared navigation, verify wellness and cycling across nine widths, two themes and two signup states, inspect screenshots and request independent review.

Retain all earlier solution pages, existing billing and saved signup settings. Keep the work local.

## Verification

- Production asset build passed (19.25 seconds).
- Focused PHP suite passed: 21 tests, 210 assertions across all five solution pages, shared navigation and homepage payload.
- Wellness and cycling browser checks passed: 72 layout combinations across nine widths, both themes and both signup states. Verified escaped Maintenance text, a single keyboard-accessible trial link, desktop/mobile menus, footer, feature destinations, no-JS and failed-bundle fallbacks, localized routes, canonical URLs, locale-preserving redirects and sitemap entries.
- Exercised the wellness overview link separately. Reviewed desktop and mobile screenshots, including the 320px dashboard, session table, booking photo, memberships and closing image. Cycling's appearance was preserved by the shared extraction.
- Independent review found no actionable issues. Photos and generation prompts are documented in `public/images/solutions/wellness/README.md`.
- Changes remain local. No billing rules or saved signup settings changed.
