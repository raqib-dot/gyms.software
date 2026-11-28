# Marketing typography and width

The homepage is the user's reference. Apply its maximum content width (1440px), desktop gutters (32px per side), mobile gutters (18px per side below 640px), font families and responsive heading scale across the public marketing shell. Keep policy paragraphs at a comfortable reading measure within the shared outer container.

Use a shared, public-shell-scoped CSS file so Blade pages, React pages, navigation, footer and no-JavaScript fallbacks consume the same dimensions. Match hero copy at 18px desktop / 17px mobile; use 16px body copy, 22px card headings, 16px actions and 12–14px supporting labels. Keep illustrative device/table UI independently sized. Give solution cards fewer columns to fit the larger type. Preserve photos, background artwork, routes and signup behaviour.

- [x] Add resources/css/marketing-layout.css with shared dimensions and typography, imported by app.css.
- [x] Check all public page containers and hero typography against the homepage at mobile, tablet, desktop and wide desktop widths; check nested overflow and long headings.
- [x] Build and run existing homepage, solution and public layout verification. Inspect representative screenshots in both themes, including policy text and forms.

Work directly in the current preview workspace, preserving existing uncommitted changes. Do not change saved settings, submit messages, commit or deploy.

Validation completed: production build; homepage verification at eight widths; wellness verification with 36 layout/signup/navigation checks; public layout verification with 384 route/theme/viewport checks (15 English routes plus French pricing, 12 widths, both themes), pricing controls, sticky comparison labels, FAQ, feature/customer anchors and local contact validation. After enlarging real figure captions to 14px, all five solution pages passed 90 additional layout checks at nine widths in both themes. Screenshots in storage/app/marketing-type-review cover a wide solution hero, mobile layout, tablet dark theme, contact form and policy text. Read-only review identified remaining contact and solutions typography gaps, which were addressed. Removed the pricing FAQ's inline outer width limit. git diff --check passed.

Final visual adjustment: reserve the rotated phone's full width beside the enlarged hero caption. All five pages passed 45 text-rectangle checks verifying captions do not intersect the phone at nine widths (including 540/541px phone breakpoint), with no caption or document overflow. Final production build passed after this adjustment.
