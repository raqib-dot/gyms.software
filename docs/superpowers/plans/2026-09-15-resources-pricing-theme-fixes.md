# Resources pricing and theme fixes

**Goal:** Match resource copy to the public USD pricing and make every resource page readable in both themes.

**Verified source:** https://gyms.software/en/pricing, retrieved 2026-09-15. Basic $69/month, Scale $249/month, Pro $469/month; 14-day trial $9.99; standard onboarding has no setup fee; larger migrations/custom infrastructure are scoped separately.

## Implementation

- [x] Capture the existing contrast failures with Playwright across the hub, Help Center, About, blog index and three articles.
- [x] Update product prices, trial Q&A, plan count and plan/add-on qualifications in the seven resource Blade views. Use explicit USD labels. Keep sourced industry data in its published currency and explain the distinction.
- [x] Replace fixed foreground/surface colours with the existing theme variables; let heroes use the shared marketing canvas. Make featured/CTA panels theme-aware. Check FAQ anchors, focus styles and phone wrapping.
- [x] Run existing resource/localized-route PHP tests with `--no-coverage`, build assets, and run desktop/mobile browser checks in both themes. Inspect screenshots and review the final diff.

## Verification

- Before changes: 42 failures across the 14 desktop page/theme checks (pricing and contrast).
- After changes: 42 page/theme/viewport combinations pass at 390, 820 and 1440 px, plus keyboard FAQ interaction, USD links and persisted dark mode on the French Help Center.
- Resource tests and localized resource route test: 10 tests, 89 assertions pass.
- Production build succeeds; existing warnings reference two unrelated image assets.
- Blade view-reference check passes (184 references).
- Independent review found a clipped FAQ focus outline; inset outline verified in the browser. No remaining review findings.
- Broader `MarketingNavigationPagesTest` rerun after the build: 6 errors in the unchanged public layout (`$errors` missing in direct view tests), and 3 failures from old homepage/solutions/navigation copy expectations. These are outside the resource changes; its localized resource route test passes.

## Editorial revision

The follow-up request rewrites all seven pages in plain English, including article titles, Q&As, descriptions, buttons and metadata. USD product prices remain unchanged. Source review corrected the HFA publication date to September 2025 (2024 performance), Leisure DB membership to 11.3 million, and the pricing article’s headline to identify its 2025 data. Unsupported historical retention and payment-failure claims were removed. Source labels now link to the relevant report pages.

The revised copy passes 10 resource/localized-route tests (89 assertions) and all 42 browser checks. FAQ structured data and the final source-link layout were also checked. Existing layout/theme fixes are retained.

**Scope:** Resource pages only. No billing changes or live deployment.
