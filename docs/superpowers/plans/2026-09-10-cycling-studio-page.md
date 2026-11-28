# Indoor cycling studio page implementation plan

Build `/en/solutions/cycling-studio-software` from the supplied mockup, using the existing React solution layout and Blade fallback. Keep the dashboard and ride confirmation phone, six feature cards, alternating timetable / booking / rider communications / membership sections, benefits and closing spin-class photograph.

1. Add focused failing PHP tests for localized route/navigation, searchable rider-focused copy, one trial CTA and escaped Maintenance text.
2. Add cycling copy, dedicated React previews and scoped responsive styles. Use the supported class timetable, capacity/waitlists, instructors, recurring memberships, booking allowances and drop-in payments. Label all illustrative data/prices. Replace invented testimonials and outcome percentages with useful studio workflows.
3. Add the localized route and unprefixed redirect, metadata/sitemap, shared desktop/mobile/footer destinations and solutions overview link. Generate three cycling photographs and record asset provenance.
4. Build assets, run the focused solution-page/navigation tests, verify nine viewport widths in both themes and signup states, inspect screenshots and request independent code review.

Retain the other solution pages and existing billing rules. Do not change stored signup settings or deploy.

## Verification

- Production build passed (18.89 seconds on the final run).
- Focused PHP suite passed: 18 tests, 181 assertions covering all four solution pages, shared navigation and homepage payload.
- Browser verification passed after the final spacing changes: 36 combinations across nine widths, both themes and both signup states. Verified one trial link, escaped Maintenance text, keyboard navigation, desktop/mobile menus, footer, feature destinations, fallback rendering, localized URL, canonical URL, locale-preserving redirect and sitemap.
- The overview link was exercised separately. Desktop/mobile screenshots were inspected, including the timetable, memberships, closing image and 320px dashboard. Ride counts have space beside the phone preview.
- Independent code review found no actionable issues. Image prompts and provenance are in `public/images/solutions/cycling/README.md`.
- Changes remain local; existing billing and saved Maintenance settings are unchanged.
