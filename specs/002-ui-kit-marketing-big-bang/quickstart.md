# Quickstart: UI Kit Marketing Pages Big Bang

Run these commands from the repository root.

## 1. Inspect Current State

```powershell
git status --short
rg --files resources/design-system/ui_kits/marketing
rg --files resources/views/marketing resources/views -g "*.blade.php" | rg "welcome|plans|marketing"
```

Expected:

- Dirty files may exist. Preserve unrelated user work.
- Marketing UI kit reference files are present.
- Production marketing targets are present.

## 2. Run Guardrail Tests Before Editing

```powershell
php artisan test --filter=MarketingNavigationPagesTest
php artisan test --filter=PlansPagePresentationTest
php artisan test --filter=WelcomePricingPackagesSyncTest
php artisan test --filter=LocaleSelectionTest
php artisan test --filter=MarketingThemeToggleCssTest
php artisan test --filter=MarketingLightModeBackgroundCssTest
php artisan test --filter=PublicMobileLayoutCssTest
```

Expected:

- Existing tests pass before changes, or any pre-existing failure is recorded before production edits.

## 3. Implement In One Session

Follow `specs/002-ui-kit-marketing-big-bang/tasks.md` in order:

1. Foundation and guardrails.
2. Shared marketing chrome.
3. Homepage.
4. Subpages.
5. Pricing.
6. Browser evidence.
7. Final verification.

## 4. Run Final Automated Verification

```powershell
php tools/check_views.php
php artisan test --filter=MarketingNavigationPagesTest
php artisan test --filter=PlansPagePresentationTest
php artisan test --filter=WelcomePricingPackagesSyncTest
php artisan test --filter=LocaleSelectionTest
php artisan test --filter=MarketingThemeToggleCssTest
php artisan test --filter=MarketingLightModeBackgroundCssTest
php artisan test --filter=PublicMobileLayoutCssTest
php artisan view:clear
npm run build
git diff --check
```

Expected:

- Every command exits 0.

## 5. Run Browser Smoke Checks

Start the local app if it is not already running:

```powershell
php artisan serve --host=127.0.0.1 --port=8000
npm run dev
```

Open and screenshot:

- `http://127.0.0.1:8000/`
- `http://127.0.0.1:8000/en`
- `http://127.0.0.1:8000/features`
- `http://127.0.0.1:8000/solutions`
- `http://127.0.0.1:8000/customers`
- `http://127.0.0.1:8000/resources`
- `http://127.0.0.1:8000/pricing`
- `http://127.0.0.1:8000/fr/pricing`

Capture at:

- Desktop: `1440x900`
- Tablet: `1024x768`
- Mobile: `390x844`
- Light mode for homepage and pricing

Save evidence under:

```text
screenshots/design-parity/
```

## 6. Confirm Private Reference Boundary

```powershell
Test-Path public/design-system
rg "resources/design-system|design-system/ui_kits" resources/views resources/js public routes
```

Expected:

- `Test-Path public/design-system` returns `False`.
- `rg` finds no public imports or route exposure. Documentation-only references are acceptable outside live production paths.
