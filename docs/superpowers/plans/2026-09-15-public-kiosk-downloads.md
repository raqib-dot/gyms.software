# Public kiosk downloads implementation plan

> The subsequent shared-password requirement is implemented in [Password-protected kiosk downloads](2026-09-15-protected-kiosk-downloads.md). That plan supersedes this page's original anonymous-access and sitemap behavior.

**Goal:** Add Downloads directly below FAQs in the public Resources menu, serving published Android kiosk APKs.

**Architecture:** Reuse `KioskAppReleaseService` and the existing admin upload/publish workflow. Add a public controller and a server-rendered marketing page at `/resources/downloads` and `/{locale}/resources/downloads`. A master-host download endpoint streams published APKs through the existing service. The owner download page stays available.

**Tech stack:** Laravel, Blade, existing marketing theme tokens, PHPUnit, Playwright.

## Work

- [x] Verify guest access, latest published release selection, real attachment responses, draft/missing-file rejection, empty state and menu order with focused feature tests.
- [x] Add public routes/controller/view. Show app name, description, version, size, optional Android requirement and release notes. Explain installation and pairing with a gym terminal. Use an honest empty state when no releases exist.
- [x] Add Downloads after FAQs in the shared header/mobile/footer navigation and Resources hub; include the localized page in the sitemap.
- [x] Run focused PHP tests and inspect the page, menu order, file downloads, responsive layout and light/dark contrast in a browser.

## Publishing

Use the existing **Admin → Kiosk App** release manager to upload and publish each terminal APK. The public page automatically lists the latest published version per terminal type. Do not publish drafts or add APK binaries to git as part of this change.

## Verification

- Public downloads, existing owner/admin downloads, Resources and sitemap tests: **27 tests, 203 assertions passed**. Run with `php -d memory_limit=512M vendor/bin/phpunit --no-coverage --filter 'PublicKioskDownloadsTest|KioskAppDownloadCenterTest|MarketingResourcesPagesTest|SitemapAndRobotsTest'`. The combined suite uses 136 MB, exceeding the local default of 128 MB.
- Marketing translation coverage: **2 tests passed**; Downloads labels and descriptions are translated in all 16 shell catalogs.
- Browser checks: **48 page/theme/viewport checks passed** across all eight Resources pages; **6 additional populated Downloads checks passed** with local-only fixtures for five terminal types. Desktop/mobile menu clicks and rendering without JavaScript passed. Preview fixtures are ignored files and are not application data.
- The browser contrast check now waits for CSS transitions to finish instead of sampling after a fixed delay, which could catch intermediate theme colors under load.
- PHP formatting, 185 literal view references and `git diff --check` passed. Independent code review returned no findings.
- No compiled assets changed; the page uses the existing marketing bundle and scoped inline styles.
