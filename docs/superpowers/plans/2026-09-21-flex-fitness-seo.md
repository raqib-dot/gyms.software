# Flex Fitness BYOD SEO

Goal: create and publish a 1200 x 630 Flex Fitness sharing image and Birmingham-focused homepage metadata for flexfitnessgym.uk.

Design: use the existing gold Flex logo, a black-and-gold equipment image, the site's existing training tagline, Birmingham and the domain. Store SEO values in this gym's existing website settings. The shared tenant layout reads optional per-page title, description and keywords, with a shared image and image alt text. Unconfigured gyms and pages retain their existing metadata.

- [x] Inspect the live site, logo and owning server; generate and optimise the image.
- [x] Verify a regression test fails for missing tenant SEO support; add the optional settings connection in the tenant layout and verify fallbacks and tenant isolation.
- [x] Back up the server layout and this tenant's current SEO settings. Upload the image, apply the tested layout change and merge only website.seo into the confirmed gym record.
- [x] Verify the public homepage metadata, a second page's image, and the public image's dimensions and response.

Files: resources/views/tenant/templates/layout.blade.php, tests/Feature/TenantWebsiteSeoTest.php, output/flex-fitness-seo/.

Verification: `php artisan test --no-coverage --compact tests/Feature/TenantWebsiteSeoTest.php tests/Feature/PublicSeoMetaTagsTest.php` passed 6 tests / 102 assertions. Targeted Pint passed. Independent review found no blockers. Live homepage and contact both returned HTTP 200; Open Graph and Twitter image URLs matched; served image SHA-256 matched the local final JPEG (1200 x 630, 191068 bytes).

Deployment: applied only the layout file on the owning Flex Fitness node and website.seo on gym UUID a000d27b-3613-4929-a59a-13ea14606aee. Backups are in the node's storage/app/private/flex-seo-20260921-01a0c5a6 directory. The repository includes the supporting template change, regression tests and final assets so subsequent source deployments retain the connection to saved SEO settings.

Follow-up: prepared output/flex-fitness-seo/llms.txt for flexfitnessgym.uk with verified business information and six checked links. It is an upload-ready artifact; it is not yet served at the public /llms.txt URL.
