# All marketing pages polish

**Goal:** Apply consistent typography, text spacing and responsive containment across home, solutions, features, pricing, customers, resources, contact and all three legal pages.

**Design:** Keep the existing blue accent, Plus Jakarta Sans and light/dark themes. Align secondary hero typography with the homepage, improve card copy and list spacing, keep reading widths comfortable, and give legal content the same theme-aware shell. Wide comparison tables retain contained horizontal scrolling and a persistent feature label. Preserve existing legal wording, product data and contact behavior.

- [x] Inspect all public routes and capture baseline screenshots. The expanded browser check reproduces homepage device overflow at 1024px.
- [x] Refine shared typography, feature/customer/resource cards, responsive previews and comparison-table readability. Preserve existing page gutters; fix the tablet preview and use pinned feature/group labels with viewport-aware plan widths.
- [x] Polish contact form spacing and legal reading layouts; use the shared marketing footer on legal pages. Improve light-theme accent text contrast throughout the public pages.
- [x] Check all ten pages in both themes at nine viewport widths, plus French pricing. Verify contact validation without submitting data, feature anchors, customer workflow links, navigation and pricing controls. Review screenshots and run the production build and focused existing tests.

Validation: production build passed; 25 PHP tests / 177 assertions passed; 198 route/theme/viewport checks passed; 24 additional comparison checks verified pinned headings and fully visible final-plan cells in English and French. Independent review findings about the final pricing column and light-theme legal links were fixed and rechecked. Customer pills now link to the four existing workflow sections instead of presenting nonfunctional filters.

Pre-existing StripeTerminalService.php and contact-style removals in app.css remain separate. Concurrent CI/deployment edits were also left untouched. This polish introduces no backend or dependency changes.

Typography follow-up: the four homepage outcomes used 12px semibold labels with 17.76px line height. They now use dedicated 16px regular body copy with 28.8px line height and subtle 0.01em tracking. Separate cards have 24px desktop gutters, icons above the text, larger padding, and four/two/one-column layouts. Comparable marketing descriptions use the same open rhythm, and card headings use a lighter weight. Product-preview labels are outside these prose selectors. Verified the production build, 25 PHP tests / 177 assertions, 198 responsive checks, and 16 focused outcome-grid checks; reviewed dark/light desktop and mobile screenshots and received a clean independent review.
