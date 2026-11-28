# Marketing layout polish

**Goal:** Improve the main marketing page's typography and spacing, and keep content contained across the public marketing pages.

**Design:** Preserve the Plus Jakarta Sans typography, blue accent, dark/light themes, and existing content and product previews. Use calmer display sizes and readable paragraph spacing. Let grids shrink and wrap at their actual available width. Keep wide comparison tables scrollable within an accessible region.

**Scope:** Homepage and the shared marketing styles used by solutions, features, pricing, customers and resources. Preserve existing uncommitted changes in app.css and StripeTerminalService.php. No dependency changes.

- [x] Inspect the existing design system and reproduce layout issues in the local preview.
- [x] Adjust homepage heading scale, paragraph rhythm, section spacing and card layouts in the homepage styles and template.
- [x] Fix min-content overflow in shared marketing grids and device previews, stack phone pricing cards, and improve comparison table readability and keyboard scrolling.
- [x] Verify rendered content at 320, 390, 600, 768, 1024, 1280 and 1440 pixels, including light mode and a translated page. Review screenshots, exercise navigation and pricing controls, run relevant existing PHP checks and the frontend build.

Validation uses the rendered DOM and actual element bounds, including nested content clipping; a page-level horizontal-scroll check alone misses content hidden by section overflow.

**Results:** Production build passed. Focused PHP checks passed (25 tests, 177 assertions). Browser checks cover 98 combinations of route, theme and width, plus menu, billing-period, comparison-scroll and FAQ interactions. Independent code review identified implicit mobile row wrapping; rows now explicitly place badges below the label while retaining visible counts. Visual review also moved card breakpoints to prevent splitting labels and prices inside narrow previews.

**Repeat:** `node tools/playwright/verify-marketing-layout.mjs http://127.0.0.1:8010`. Reports and screenshots are written to `storage/app/marketing-layout-review/`.
