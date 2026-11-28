# Password-protected kiosk downloads

**Goal:** Offer all five kiosk APK downloads behind one shared password, managed by software administrators.

**Design:** Keep the Resources menu link. The public route displays a password gate and only loads the catalog after unlocking. All file URLs require the same session grant. Store only a password hash in the existing settings table; an eight-hour grant is tied to the current hash so a password change revokes existing grants. Apply CSRF validation, five attempts per minute per IP, and private/no-store responses. Exclude Downloads from the sitemap and mark it noindex.

**Files:** Add `KioskDownloadAccess` service and scoped access middleware. Extend `PublicKioskAppDownloadController`, the marketing Downloads template, admin kiosk release controller/template, and routes. Keep existing authenticated owner/admin APK access. Show all five terminal cards and use stable latest-version links for published builds; label unavailable builds clearly.

## Implementation

- [x] Write and run failing tests for password gating, every kiosk download, missing/draft releases, attempt limits, expiry, locking, password rotation and admin authorization.
- [x] Implement the shared password workflow and administrator password form.
- [x] Populate all kiosk cards and stable download links; connect the existing local release APKs after verification without remote publication.
- [x] Verify both themes, phone/tablet/desktop layout, successful downloads, authentication failures and direct URL protection; review the final diff.

## Initial password

No default password. Until a software administrator saves a password in **Admin → Settings → Kiosk App**, the Downloads area remains locked.

## Results

- 34 focused PHP tests / 347 assertions passed, including existing owner/admin download workflows. Command: `php -d memory_limit=512M vendor/bin/phpunit --no-coverage --filter 'PublicKioskDownloadsTest|KioskAppDownloadCenterTest|MarketingResourcesPagesTest|SitemapAndRobotsTest'`.
- 12 browser layout/contrast checks passed: password gate and unlocked catalog at 390, 820 and 1440 pixels in light/dark themes.
- Browser flow verified CSRF rejection, incorrect-password handling, unlocking, all five real APK downloads against SHA-256 hashes of the compiled releases, locking, direct-link rejection and unlocking without JavaScript.
- Independent security review identified the bcrypt 72-byte limit with Unicode passwords. Added byte-aware save validation and unlock rejection, observed both regression tests fail before the fix, then pass. Reviewer confirmed no remaining findings.
- PHP formatting, syntax, 185 literal view references and whitespace checks passed.
- Imported all five version 1.0.1 release APKs into the local catalog with `php artisan kiosk:publish-app --local --build-type=release --min-android=5.0`. Verified local database host and absence of client nodes before import. No remote publication.
- Temporary browser QA password was removed after verification; the area is locked pending the administrator's chosen password. APK files remain on private storage and are not included in git.
