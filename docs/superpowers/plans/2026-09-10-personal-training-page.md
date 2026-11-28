# Personal training solution page implementation plan

Build `/en/solutions/personal-trainer-software` from the supplied mockup using the shared React solution layout and Blade fallback. Keep the dashboard and phone, six feature cards, alternating client list / bookings / engagement / packages sections, benefits and closing studio photo.

1. Add focused failing PHP coverage for route, localized navigation, searchable copy, one trial CTA and escaped Maintenance message.
2. Add PT-specific copy, React previews and scoped CSS. Use existing booking capacities, trainer scheduling, session notes and membership allowances as the basis for claims. Label preview figures and package prices as illustrative. Replace unverified testimonials and statistics with practical workflows.
3. Connect localized and unprefixed routes, canonical/hreflang metadata, sitemap, mega menu, mobile menu, footer and solutions overview. Preserve all existing gym/yoga work and signup/billing rules.
4. Build assets, run focused PHP coverage, verify mobile/tablet/desktop in both themes and signup states, inspect screenshots and request independent code review.

No deployment, billing changes or saved Maintenance settings changes are required.

## Verification

- Production asset build passed (15.42 seconds).
- Focused PHP suite passed: 15 tests, 152 assertions covering the PT, yoga and gym pages, shared navigation and homepage payload.
- Browser verification passed: 36 PT layout combinations across nine widths, both themes and both signup states. Also checked escaped Maintenance text, keyboard signup, desktop/mobile menus, footer, feature links, no-JS and failed-bundle fallback, localized route and sitemap.
- Separate browser checks confirmed the solutions overview link, canonical URL and unprefixed redirect.
- Desktop and mobile screenshots inspected, including the client table, pricing cards and closing photo. Independent code review found no actionable issues.
- Artwork and prompts are documented in `public/images/solutions/personal-training/README.md`. Changes remain local.
