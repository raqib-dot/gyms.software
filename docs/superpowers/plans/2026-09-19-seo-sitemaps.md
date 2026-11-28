# SEO sitemaps implementation plan

Goal: expose a sitemap index for gyms.software and section sitemaps for all
existing public marketing pages in the 17 supported languages.

Use Laravel controllers, Blade XML views, named routes, and LocaleResolver.
Keep a public route allowlist in `config/sitemap.php` so account, tenant,
download, checkout and redirect routes cannot be indexed accidentally.

Replace the existing single map at `/sitemap.xml` with an index, preserving the
robots.txt reference. Root-level `/sitemap-{section}.xml` files cover pages,
features, solutions, resources and blog posts. Sections make coverage and
Search Console reporting easier to maintain than splitting by language.
Retain reciprocal hreflang and x-default links. Omit lastmod until real content
modification dates exist, instead of inventing a new date on every request.

- [x] Add XML parsing tests for index discovery, complete route/locale coverage,
  uniqueness, language alternates, stable dates and host/section restrictions.
- [x] Run these tests against SQLite in memory to confirm the missing behavior.
- [x] Add `config/sitemap.php`, `app/Http/Controllers/SitemapController.php` and
  `resources/views/sitemap/urls.blade.php`; update the index view and replace
  the route closure with routes guarded by admin role and master host.
- [x] Update existing sitemap assertions to request their section maps.
- [x] Add `docs/seo-sitemaps.md` with submission and maintenance instructions.
- [x] Run focused sitemap/SEO/localization tests, PHP/Blade checks and review
  the diff. Leave unrelated changes intact; use an isolated test database.

Verification: the 13 focused sitemap and martial-arts page tests pass (42,924
assertions), as do PHP syntax, Pint for new PHP files, view-reference, targeted
Blade i18n and diff checks. Independent review found no remaining issues.
Broader SEO/localization suites were attempted but stop during database setup:
the pre-existing `2025_12_14_000003_expand_users_country_column` migration uses
MySQL-only `ALTER TABLE ... MODIFY`, which SQLite cannot execute. No production
database was migrated. Deployment and search-engine submission are not performed.
