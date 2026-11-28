# Flex and Premium favicons

Goal: publish each gym's existing logo as its favicon on flexfitnessgym.uk and premiumfitness.one.

Design: add an optional `website.seo.favicon_path` directory to the tenant layout and SEO component. This directory supplies PNG icons and a matching web manifest; absent or blank values retain the platform defaults. Keep assets in tenant-specific, dated storage directories. Preserve existing logo artwork when resizing and padding to square sizes.

- [x] Add and run regression coverage for tenant icon and manifest URLs, other-gym isolation, and blank fallback.
- [x] Connect the optional favicon directory in the two Blade views and run the targeted SEO tests in a disposable database.
- [x] Produce 16, 32, 180, 192 and 512 px PNGs and tenant manifests from the existing public logos; inspect the outputs.
- [x] Confirm owning node and tenant identities; back up views and the favicon setting; apply only the tested view diff and target-tenant assets/settings.
- [x] Verify homepage, facilities, memberships and contact pages plus every advertised asset on both public domains; record results.

Files: `resources/views/components/seo-meta.blade.php`, `resources/views/tenant/templates/layout.blade.php`, `tests/Feature/TenantWebsiteSeoTest.php`, `output/tenant-favicons/`.

Verification: `php artisan test --no-coverage --compact tests/Feature/TenantWebsiteSeoTest.php tests/Feature/PublicSeoMetaTagsTest.php` with `DB_DATABASE=gym_favicons_test`; inspect favicon dimensions and live hashes. No frontend bundle change is required.

Results: 8 tests / 188 assertions passed; targeted Pint and diff whitespace checks passed. Read-only code review found two deployment safeguards to improve, both resolved and reviewed. Both deployments succeeded with identity preflight, private backups, view hash guards and transactional settings verification. Public checks passed for 5 URLs and 6 assets per domain, including every icon's dimensions and SHA-256 and the manifests' names and icon paths. Shared platform icon files remain unchanged.
