# Marketing share images

Thirty-four page-specific 1200 × 630 JPEGs cover the homepage and every destination in the Platform, Solutions and Resources menus, plus all three blog articles. Localized routes share the English artwork. The shared SEO component supplies absolute, versioned URLs, JPEG dimensions and matching Twitter images.

## Resources illustrations

The 13 cards in `tools/og/resource-pages.mjs` use the built-in imagegen tool and the Downloads artwork as the blue-and-white illustration reference. Their wordmarks use the current black `gyms.software` logo, with the blue domain footer retained. The complete prompt set for the 12 companion images is saved in `tools/og/resource-image-prompts.json`. The illustrations are conceptual: they contain no customer data, prices, invented testimonials or performance claims. Article dates reflect their existing titles. The FAQs menu item links to `/pricing#faq`, so it shares `pricing.jpg` with Pricing.

| Page | Asset |
| --- | --- |
| Resources overview | `resources.jpg` |
| Help Center | `help-center.jpg` |
| Blog | `blog.jpg` |
| Customer Stories | `customers.jpg` |
| Downloads | `downloads.jpg` |
| About | `about.jpg` |
| Pricing and FAQs | `pricing.jpg` |
| Contact | `contact.jpg` |
| Privacy Policy | `privacy.jpg` |
| Terms | `terms.jpg` |
| UK fitness market article | `blog-uk-fitness-market.jpg` |
| Member retention article | `blog-member-retention.jpg` |
| UK membership prices article | `blog-membership-prices.jpg` |

Export generated sources as 1200 × 630 JPEGs at quality 90, keep each file below 500 KB, and inspect the exported artwork. The capture generator deliberately excludes these 13 images so routine regeneration preserves them. Metadata uses a descriptive image alt on each page.

## Screenshot-based cards

The remaining 21 images combine the black gyms.software logo, page-specific headlines and captures of public previews. Product interfaces contain the illustrative/sample content already shown on those pages. The features overview substitutes an evergreen platform label for its live trial-price tile.

To regenerate after changing a page's design, start the local application with production assets built, then run from the repository root:

```powershell
node tools/og/generate.mjs http://127.0.0.1:8013
node tools/playwright/verify-marketing-social-images.mjs http://127.0.0.1:8013
php vendor/phpunit/phpunit/phpunit --no-coverage tests/Feature/MarketingSocialImagesTest.php
```

Pass one or more screenshot-based slugs from `tools/og/pages.mjs` to regenerate selected cards. Requests for illustrated Resources slugs are rejected before any file is written. Add `--reuse` to reuse the local intermediate captures when only adjusting share-card typography or copy. The renderer uses the same Plus Jakarta Sans font service as the public website and requires it to load. It does not modify the live pages.

The browser verification command checks all 34 cards across unprefixed, English and French routes: image responses, dimensions, file size, unique artwork, cache versions and matching Open Graph/Twitter metadata. It also verifies the exact image descriptions on Resources pages.

`tools/og/card-template.mjs` controls the common composition. `tools/og/prepare-page.mjs` adapts full-width pricing/resources grids for capture. Intermediate captures, the contact sheet and validation report go to ignored `storage/app/marketing-social-images/`. These static JPEGs are committed public assets; no browser, rendering service or extra package is needed to serve them. No application build is needed for metadata-only changes.
