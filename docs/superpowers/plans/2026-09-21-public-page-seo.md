# Public page SEO implementation plan

**Goal:** Give every public marketing page useful metadata aimed at gym owners, with a homepage title that leads with gym management software.

**Architecture:** Keep the existing Blade SEO component, canonical links, social images and language alternatives. Use the existing translation catalogs for page titles and descriptions. Add a small `public-seo` catalog per language for homepage metadata and the missing feature/solution/download keywords; bind it explicitly in the corresponding views.

**Constraints:** Preserve existing user changes, application and tenant metadata, pricing substitutions, translated content, and download-page noindex protection. Do not claim search volume or ranking improvements. Keep legal and editorial metadata faithful to their contents.

- [x] Add localized homepage metadata and page-specific keywords for all feature, solution and download pages.
- [x] Refine English titles and descriptions across the public page catalog, keeping existing translation keys stable; remove SaaS from customer-facing keyword values.
- [x] Render every public marketing page and check unique titles/descriptions, nonempty keywords, canonical URLs, social metadata and language alternates. Check localized homepage/feature metadata and download noindex.
- [x] Run relevant existing localization/SEO checks and inspect the final diff.

## Verification

- 44 focused rendering, SEO, social-image, pricing and localization tests passed (287,018 assertions).
- The coverage test renders all 34 indexable public pages and checks homepage metadata in all 17 supported languages. Download keywords and noindex are checked in every language.
- View references and Blade localization checks passed; read-only code review found no important issues.
- Broader database-backed route tests could not complete using the isolated SQLite database because an existing migration uses MySQL-only `ALTER TABLE ... MODIFY` syntax. No application database was migrated or reset.
- This is a source-code change; publishing and search-engine recrawling are separate steps.
