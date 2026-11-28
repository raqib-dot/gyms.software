# Marketing background refresh

The user requested higher-quality homepage and public-page backgrounds, retaining the existing blue visual style. Implement directly in the existing preview workspace; preserve the photos, phone mockups, copy, signup behaviour and unrelated changes.

## Design

Use scalable SVG ribbon artwork with dimensional gradients and fine contour lines. Keep the strongest colour near the sides, with a quieter centre for readable text. Provide coordinated light and dark variants. Size artwork by page width and repeat with transparent boundaries, rather than enlarging a small raster to cover the full document height. Use one shared public-shell backdrop, including the footer, and remove opaque page-level backgrounds that hide it. No animation or large image downloads.

## Implementation

- [x] Create light and dark SVG assets under resources/images/marketing, with no external references or filters.
- [x] Add shared background CSS scoped to body.gs-page.mk-shell[data-marketing="true"], imported by resources/css/app.css. Preserve tenant and authenticated app palettes.
- [x] Remove raster backgrounds from the homepage and flat gradient backgrounds from solution pages so the shared artwork shows through.
- [x] Build, inspect homepage and solution screenshots in both themes at mobile and desktop widths, and verify the background extends through long pages without seams or overflow.
- [x] Run the existing public background checks, homepage layout verification and representative solution verification. Check remaining solution routes through the public background matrix.

## Validation

Use tools/playwright/verify-marketing-background.mjs for all public routes plus the five solution pages. Its theme test should measure perceived brightness rather than reject a saturated blue solely because its blue channel is high. Use verify-homepage-mockup.mjs for homepage interaction/layout and verify-gyms-solution.mjs for signup and solution layout. Do not modify saved maintenance settings or submit forms.

Completed: production build; homepage verification across eight widths; wellness verification with 36 layout checks and signup/navigation coverage; background verification across 15 routes, two themes and two widths (60 full-page captures), including scrolled footer coverage and independent tenant palettes. Visually inspected desktop and mobile captures and refreshed the homepage in the in-app browser. Read-only review found no blocking issues. Logs and comparison images are in storage/app/background-refresh-review.
