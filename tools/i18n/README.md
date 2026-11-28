# Marketing translations

The homepage, all nine resource pages (including Customer Stories), features overview, nine feature pages, solutions overview, nine solution pages, pricing and contact use complete Laravel catalogs in all 17 configured locales, including Arabic. The page layouts and sample data stay in React and Blade.

## Catalogs

- `*-feature.php`, `*-solutions.php`, `features-index.php`: page copy and metadata.
- `marketing-ui.php`: text and accessibility labels in React previews.
- `marketing-shell.php`: shared navigation, footer and the solutions overview fallback.
- `pricing-page.php`: pricing copy, comparison labels, FAQs and billing cadence labels.
- `marketing-waitlist.php`: registration availability and dialog copy.
- `contact-page.php`: contact page copy, metadata, accessibility labels, form states and server validation.
- `home-page.php`: homepage sections, product previews, billing labels, metadata and the server-rendered fallback.
- `resources-page.php`: resource index, about, help center, downloads, blog index and three articles, including metadata and download validation.
- `customers-page.php`: Customer Stories and its illustrative dashboard, workflow examples and metadata.

`marketing.partials.ui-translations` safely serializes the active locale into JSON. The React `t()` helper resolves display text and named placeholders without translating control values, anchor IDs, component props or member names. Features and solutions get the full UI dictionary; contact gets its contact and waitlist dictionaries; the homepage gets its home, shell and waitlist dictionaries; other pages that use the waitlist get only the small dialog dictionary. No external translation service is called at runtime.

Translate whole phrases where word order matters. When a heading uses a highlighted span, review both fragments together. Keep structural keys, URLs, brands, numbers and `:named` placeholders unchanged. Administrator-authored pricing descriptions and closure messages remain custom content.

## Updating catalogs

Edit the English source and each locale together. `marketing-catalogs.php export` can create temporary translation batches under ignored `storage/app/marketing-translations`. It deduplicates source strings and retains stable IDs while its local manifest exists. Save translations as `<locale>/batch-NNN.json`, then run `php tools/i18n/marketing-catalogs.php write <locale>`. The writer refuses missing translations or mismatched placeholders. Format generated PHP with Pint before committing.

The checked-in PHP files are the deployable catalogs; temporary batch files are not required by the application.

Contact, home, Customer Stories and resource catalogs are maintained directly in their `lang/<locale>` files, separately from the marketing batch exporter. Preserve the English dictionary keys and placeholders in all 17 copies. Resource prose uses `:open_1:` / `:close_1:` tokens for view-owned markup: preserve nesting and keep link labels inside their tags. Standalone tags such as line breaks have only an opening token. Translated prose is escaped before those static tags are inserted. The contact controller preserves submission identifiers and stored enquiry subjects.

## Verification

```sh
php -d memory_limit=512M vendor/bin/phpunit --no-coverage --filter='MarketingTranslationCoverageTest|MarketingShellLocalizationTest|MarketingLocaleNavigationTest|PricingPageLocalizationTest|RegistrationWaitlistLocalizationTest|ContactPageLocalizationTest'
node --test tests/js/marketing-translations.test.mjs
npm run build
node tools/playwright/verify-marketing-translations.mjs http://127.0.0.1:8013
node tools/playwright/verify-marketing-locales.mjs http://127.0.0.1:8013
node tools/playwright/verify-contact-translations.mjs http://127.0.0.1:8013
php vendor/bin/phpunit --no-coverage --filter='HomePageLocalizationTest|ResourcePageLocalizationTest|CustomerPageLocalizationTest|PublicPageCatalogIntegrityTest|ArabicMarketingLocaleTest|DownloadPageLocalizationTest'
node --test tests/js/home-translations.test.mjs
node tools/playwright/verify-home-resources-translations.mjs http://127.0.0.1:8017
```

The browser translation check compares rendered headings, sections, shared navigation, footer and SEO descriptions with the catalogs, detects untranslated preview passages, and checks narrow layouts and no-JavaScript fallbacks. Its optional third argument is a comma-separated locale list.

`verify-marketing-interactions.mjs BASE LOCALES CLOSED_SIGNUP_BASE` checks pricing cadence, unchanged USD prices, CRM filters and message previews, class booking previews, and translated waitlist validation. Supply a local closed-registration fixture for the final URL; the script blocks any submission or payment request. It does not change application settings.

Database-backed tests using `RefreshDatabase` must run against a disposable test database, never the application's database. The focused catalog tests above do not use that trait.

The contact browser check covers all 17 locales, desktop/mobile layouts, metadata, validation, server failures, success messages, expired-session language switching and the no-JavaScript form. It intercepts all submissions with fixtures; it never creates enquiries or sends emails.
