# Marketing social images implementation plan

**Goal:** Give all 23 requested marketing pages: homepage, pricing, resources, Platform/Features and Solutions distinct Open Graph and Twitter share images that reflect the approved site design.

**Design:** Static 1200 × 630 JPEG cards using the current blue/white branding, existing logo, page-specific title and a capture of that page's existing hero artwork. Keep text legible at social-preview size. Platform's overview is `/features`; there is no separate public `/platform` page. All localized versions share the English artwork, matching the current page copy fallback.

**Architecture:** A small checked-in page catalog and Playwright renderer produce static public assets. The shared solution/feature Blade view selects an image from its existing page key; the overview, homepage, pricing and resources views select their own images. The SEO component continues to provide absolute/versioned image URLs, dimensions, alt text and Twitter metadata.

**Constraints:** No new packages, no runtime screenshot endpoint, no changes to public layout or tenant metadata. Reuse existing approved artwork and product previews. Keep the work uncommitted until requested.

- [x] Add regression coverage for all page-specific images, localized metadata, dimensions and unrelated-page fallback; confirm it fails with the existing generic image.
- [x] Create the reproducible card renderer and page catalog, render all 20 JPEGs, and visually inspect contact sheets and individual samples.
- [x] Wire both overview views and the shared detail view to the new images, preserving existing SEO behavior.
- [x] Verify all pages and image responses through the local server, run targeted SEO/navigation tests, review the changes and document regeneration.

Files: `tools/og/`, `public/images/og/`, `resources/views/marketing/solution-page.blade.php`, `resources/views/marketing/features.blade.php`, `resources/views/marketing/solutions.blade.php`, `tests/Feature/MarketingSocialImagesTest.php`, `tools/playwright/verify-marketing-social-images.mjs`.


Completed validation:
- 20 distinct 1200 × 630 JPEGs, 73–99 KB each (1.71 MB total), visually checked as a contact sheet and at full size.
- Live server verification passed for 60 localized/unlocalized URLs, image responses, dimensions, matching OG/Twitter URLs and alt text, and cache-version parameters.
- PHP SEO/navigation suites passed: 7 tests, 480 assertions. Existing default and explicit custom-image behavior remains intact.
- Independent review findings resolved: font loading now requires actual loaded font faces; regression coverage matches the exact navigation destinations. Artwork captures isolate page visuals and include padding for phones/shadows.
- `git diff --check` passed. No production JavaScript/CSS changed, so no Vite rebuild was necessary.

Review artifacts: `storage/app/marketing-social-images/contact-sheet.png`, `contact-sheet.html` and `verification.json`. Regeneration instructions are in `public/images/og/README.md`.


Requested extension — homepage, pricing and resources:
- [x] Added `home.jpg`, `pricing.jpg` and `resources.jpg` using the same approved card design; wired the three existing Blade SEO components.
- [x] Homepage uses its dashboard/device visual. Pricing shows six plan descriptions without currency-specific prices; resources shows four evergreen next-step cards. Capture-only styles preserve the public page layout.
- [x] Renderer supports React and server-rendered sources. Document-coordinate screenshot clips now use full-page capture, fixing captures from sections below the viewport.
- [x] Expanded regression coverage: 23 image/page mappings across 69 HTTP routes. Final SEO suites passed: 4 tests, 508 assertions; browser metadata/image checks passed. All 23 assets remain under 100 KB each (1.98 MB total).
