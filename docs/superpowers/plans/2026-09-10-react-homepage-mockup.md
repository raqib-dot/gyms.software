# React homepage mockup implementation plan

**Goal:** Implement the user's supplied homepage mockup in React beneath the existing marketing navigation.

**Architecture:** Keep the Laravel route, SEO metadata and navigation partial. Pass localized URLs, public package data and signup availability to a dedicated Vite React entry. Scope the new stylesheet to the homepage. Use a locally saved background recreated from the reference with the built-in image-generation tool and reuse the existing trainer photo and partner logos.

**Tech stack:** Laravel Blade, React 19, Vite, CSS, SVG, Playwright.

## Design and constraints

The supplied mockup is the approved visual specification: pale blue flowing background, bold black and blue hero, floating dashboard and phone, four benefits, six product previews, operator photograph, pricing cards, partner strip, trial callout and footer. Keep the top menu's markup, controls and shared CSS unchanged. Retain actual package prices and signup availability. Illustrative dashboard figures are demo content. Layout must fit 320px through desktop widths. Preserve existing unrelated workspace changes.

## Implementation

- [x] Capture the existing navigation and add browser verification for the new page, responsive overflow, real links and menu controls.
- [x] Add `resources/js/marketing-home/index.jsx`, `HomePage.jsx`, `ProductPreviews.jsx`, and `resources/css/marketing-home.css`.
- [x] Add `public/images/homepage-ribbons.png` with soft blue ribbons, contour lines, dots and soft spheres.
- [x] Replace the body content in `resources/views/welcome.blade.php`, retaining metadata and navigation, with a React root and safe JSON payload. Keep a useful server-rendered fallback until React mounts.
- [x] Register the dedicated entry in `vite.config.js`. Use server-driven package and signup data and locale-aware links.
- [x] Build assets, run relevant existing PHP tests safely, and verify the page at desktop, tablet and mobile sizes in Playwright. Inspect screenshots and fix issues.
- [x] Review the final diff and report the implementation and verification results.

## Verification commands

`npm run build`

`node tools/playwright/verify-homepage-mockup.mjs http://127.0.0.1:8010`

`php vendor/bin/phpunit --no-coverage tests/Feature/HomepageReactPayloadTest.php tests/Feature/WelcomePricingPackagesSyncTest.php tests/Feature/MarketingUiKitBigBangTest.php`

The browser check must confirm no runtime errors, loaded images, six feature cards, real destination links, responsive content without clipping, and working existing mobile menu and theme controls. The PHP tests must cover the package data and the server-rendered fallback.

## Final verification

- Production build completed successfully.
- Nine PHP tests passed, with 106 assertions.
- Playwright passed at 320, 390, 640, 680, 768, 1024, 1440 and 1920 px.
- Verified loaded images, destinations, existing menu/theme controls, no-JavaScript footer, closed registration, larger package prices and an empty catalog.
- Desktop, tablet and mobile screenshots are in `storage/app/homepage-mockup-review/`.
- Review findings resolved: CTA contrast, fallback footer links/colors and tablet arrow overflow.
- Navigation partial, shared styles, backend pricing configuration and unrelated pre-existing changes remain untouched.

## Background asset provenance

Final asset: `public/images/homepage-ribbons.png` (724 × 2172, 1.45 MB). Generated using the built-in image-generation tool, from the user-supplied mockup. The original generated file remains in the Codex generated-images directory.

Prompt:

> Use case: precise-object-edit. Asset type: full-height website BACKGROUND ART ONLY, tall portrait 1:3 aspect ratio. Input image is the user's website design reference. Extract/recreate ONLY its beautiful flowing pale ice-blue and white abstract background, preserving the same soft luminous curved silky ribbons sweeping diagonally from the left and right edges all the way down the tall canvas, fine parallel white contour lines on some wave edges, small white dot-grid patches near the side edges, occasional translucent pearly spheres and tiny white glows. The goal is a clean background plate to put live React website content over. REMOVE EVERY foreground item completely: all text, logos, navigation, buttons, dashboard devices, cards, panels, trainer photograph, footer text, handwritten annotation. Fill the removed areas naturally with the continuous same abstract blue and white ribbon artwork. Preserve the reference's gentle 3D frosted/glassy shading, soft gradients and airy icy-blue palette, with brighter nearly-white center regions for readable page content. No dark colors, no typography, no icons, no website mockup, no rectangles or empty cards. Produce only the continuous decorative backdrop, full bleed, high quality, ideally 1440 by 4320 pixels or closest tall 1:3 portrait format.
