# Exact Platform Design Parity Quickstart

Use this quickstart during implementation and final verification.

## 1. Confirm Branch And Inventories

```powershell
git branch --show-current
git status --short
rg --files resources/design-system | Measure-Object
rg --files resources/views | Where-Object { $_ -match '\.blade\.php$' } | Measure-Object
rg --files resources/js | Where-Object { $_ -match '\.(js|jsx|ts|tsx)$' } | Measure-Object
```

Expected:

- Branch: `003-current-platform-design-parity`
- Design references: currently 156
- Blade files: currently 327 (333 before the classic kiosk blades went; 325 after, plus the admin kiosk-app release page and the gym Downloads page)
- JS/TS files: currently 846 (kiosk/icons.ts for the kiosk's own icon chunk, and kiosk-app-downloads/index.jsx for the Downloads page)

## 2. Read The Exact Design Sources

```powershell
Get-Content -Raw resources\design-system\DESIGN.md
Get-Content -Raw resources\design-system\README.md
Get-Content -Raw resources\design-system\colors_and_type.css
Get-Content -Raw resources\design-system\ui_kits\marketing\pricing.html
```

Add more UI-kit files as each route family is implemented.

## 3. Confirm Private Reference Boundary

```powershell
rg "resources/design-system|design-system/ui_kits" resources/views resources/js public routes
vendor\bin\phpunit --configuration phpunit.xml tests\Feature\CurrentPlatformDesignParityReferenceBoundaryTest.php --no-coverage
```

Expected: no live production imports or public exposure.

## 4. Create Exact Evidence Folder

```powershell
New-Item -ItemType Directory -Force screenshots\design-parity\exact
```

Existing screenshots under `screenshots/design-parity/` are before/baseline evidence only.

## 5. Implement Pricing First

Reference:

```text
resources/design-system/ui_kits/marketing/pricing.html
```

Production:

```text
resources/views/plans.blade.php
resources/views/marketing/partials/navigation.blade.php
resources/views/marketing/partials/page-styles.blade.php
resources/css/app.css
resources/js/app.js
```

Routes:

- `/pricing`
- `/en/pricing`
- `/fr/pricing`

Required exact screenshots:

- `screenshots/design-parity/exact/marketing-pricing-desktop.png`
- `screenshots/design-parity/exact/marketing-pricing-mobile.png`
- `screenshots/design-parity/exact/marketing-pricing-light.png`
- `screenshots/design-parity/exact/marketing-pricing-fr-desktop.png`

## 6. Run Slice Verification After Each Redo

```powershell
php tools\check_views.php
php artisan view:clear
npm run build
git diff --check
```

Also run focused PHPUnit tests for the touched route family.

## 7. Required Route Families

Public marketing:

- `/`
- `/features`
- `/solutions`
- `/customers`
- `/resources`
- `/pricing`
- `/en/pricing`
- `/fr/pricing`
- legal routes
- sitemap route

Tenant/public:

- canonical locale-prefixed tenant homepage routes
- tenant memberships
- tenant schedule/classes
- tenant gallery
- tenant checkout

Owner/admin:

- dashboard home
- monitoring
- members
- membership plans
- classes
- schedule
- trainers
- payments
- reports
- settings
- hardware/orders
- campaigns
- conversations
- SMS/templates
- staff
- support/help
- representative admin index/show/create/edit/report pages

Kiosk/POS:

- kiosk homepage
- PIN
- fingerprint
- registration Step 1
- registration address Step 2
- renewal/plans
- success
- feedback
- POS terminal
- receipt

Auth/secondary:

- admin login
- tenant login
- forgot/reset/expired password
- staff invitation
- awaiting approval
- verify email
- 2FA challenge/setup/recovery
- onboarding
- profile
- member portal
- support tickets
- help centre
- emails
- invoice PDF

## 8. Final Verification

```powershell
php tools\check_views.php
php artisan view:clear
npm run build
rg "resources/design-system|design-system/ui_kits" resources/views resources/js public routes
vendor\bin\phpunit --configuration phpunit.xml tests\Feature\CurrentPlatformDesignParityReferenceBoundaryTest.php tests\Feature\CurrentPlatformDesignParityInventoryTest.php --no-coverage
git diff --check
git status --short
```

Final audit-matrix search:

```powershell
Select-String -Path specs\003-current-platform-design-parity\checklists\current-platform-parity.md -Pattern '^\| .* \| (Audit required|Redo required|Likely OK - recheck|Variant accepted with reason) \|'
```

Expected:

- No ordinary browser row is still open.
- No ordinary browser row closes as a variant.
- Exact screenshots exist under `screenshots/design-parity/exact/`.
- Build, view, source-boundary, and focused tests pass.
