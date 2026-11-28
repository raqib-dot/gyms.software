# Shared marketing styles implementation plan

**Goal:** Give every public marketing page the same reading typography, reusable card/panel spacing, container alignment and footer.

**Cause:** Access control overrides the shared footer with 10–11px type and 1px link padding. The old feature typography sheet uses a separate scale and ID specificity. New feature styles independently set 11–16px copy, different line heights, page widths and card padding, including further mobile reductions.

**Approach:** Keep the existing page compositions, colours and illustrative product UI. Use marketing-layout.css for tokens, marketing-components.css for reusable reading and spacing roles (with adapters for existing class names), and app.css for the common footer. Remove competing declarations from page sheets rather than accumulating overrides. Scope all rules to data-marketing so tenant, owner and admin interfaces are unaffected. New pages can use the mk-* semantic classes directly.

**Alternatives considered:** A footer-only patch leaves the broader drift intact. Rebuilding every page around a new React component tree would unnecessarily change compositions and Blade fallbacks. Shared CSS roles provide consistent rendering in both.

**Scale:** Inter body 16px/1.65; lead 18px (17px mobile); supporting labels 14px; consistent heading and button roles. Cards use 28px padding (24px mobile), compact navigation cards 24px (20px mobile), panels 32px (24px mobile), grids 24px (20px mobile). Page layouts remain free to arrange previews independently.

**Existing work:** Preserve all pre-existing pricing translations, React implementation, Blade changes and Vite configuration. Only migrate common presentation rules in its stylesheet.

- [x] Add a browser regression check and reproduce the footer, typography and padding differences before changes.
- [x] Introduce common roles and tokens; remove obsolete feature typography overrides and page-level footer sizing.
- [x] Migrate feature, solution, homepage, pricing and supporting public-page reading/card styles.
- [x] Build assets, check all public routes in light/dark at desktop/tablet/mobile sizes and check translated and no-JavaScript pages.
- [x] Inspect screenshots of the reported pages; run relevant existing tests and review the final diff.

**Validation:** `npm run build`; `node tools/playwright/verify-marketing-consistency.mjs http://127.0.0.1:8000`; relevant marketing PHP tests. Browser assertions compare actual computed footer geometry, reading type, reusable padding and viewport overflow; preview text is deliberately excluded from reading assertions.

## Result and ownership

- `resources/css/marketing-layout.css` owns the shared font, spacing and container tokens.
- `resources/css/marketing-components.css` applies common reading, heading, card, panel and grid roles to existing page classes. New markup can use the `mk-body`, `mk-lead`, `mk-card`, `mk-tile`, `mk-panel`, `mk-grid` and `mk-stack` classes directly.
- `resources/css/marketing-footer.css` owns all public footer sizing and typography. Both the homepage React footer and the Blade footer now use these classes; page-specific compressed footer styles were removed.
- `marketing-feature-typography.css` now contains only preview accessibility and structural layout adjustments. Common reading styles no longer depend on the feature-page flag.
- Existing page styles retain colours, artwork, preview UI and page-specific composition. Approximately 900 competing declarations were migrated from page styles.

Review found and corrected the old solution flex-width calculation after grid gaps changed, a grouped dark-mode colour rule affected by footer cleanup, missing overview/supporting-page adapters, and billing workflow columns too narrow at 1024px.

## Verification results

- Production build passed. Existing unresolved static-image build notices remain.
- Browser regression: **186 checks passed** — 31 route/locale combinations at 390, 820 and 1440px, in light and dark themes. Checked computed reading typography, footer consistency, card/panel padding, solution rows, document overflow and clipped reading copy.
- Existing access-control and billing suites passed: interactions, links, waitlist, navigation, fallback rendering and 12 viewport/theme combinations each, including 320px and 1920px.
- All nine feature-page fallbacks passed with JavaScript disabled at 390px.
- Focused PHP checks passed: 10 tests, 73 assertions. Marketing translation JavaScript tests passed: 6 tests.
- Independent runtime review confirmed homepage colours and typography, overview/supporting/legal pages, footer matching and solution grid widths.
- The broader PHP marketing run encountered existing direct-view tests without `$errors` in the public layout and exhausted its default 128MB memory limit. The isolated checks above passed with 512MB; the entire PHP suite is not claimed as passing.

Rendered evidence and the full browser report are in `storage/app/marketing-consistency-review/`. The user’s pre-existing pricing implementation and translations were preserved.

## Pricing follow-up

The pricing-specific review found a remaining 1160px container override, custom navigation sizing, 12px plan headings and controls, 10–11px comparison text, and bespoke FAQ padding. These now use the shared container, card-heading, body/control, metadata, disclosure and table styles. Comparison cells use 16px text and 12px/16px padding; phones scroll the comparison inside its panel. Tablet plan grids use two columns. The outer pricing `<main>` now receives the same top/bottom spacing as feature-page wrappers, keeping the hero below the fixed header.

Verified with `verify-pricing-consistency.mjs`: 20 combinations (English/French, light/dark, 320/390/820/1440/1920px), including actual container widths, hero clearance, table scrolling, clipping, monthly/annual selection and FAQ disclosure. All passed. Production build passed; pricing payload tests passed (2 tests, 15 assertions); the no-JavaScript pricing comparison retained shared typography/padding. Both originally reported feature pages still pass their comparison check. Final pricing screenshots and computed-style results are in `storage/app/pricing-consistency-review/`.
