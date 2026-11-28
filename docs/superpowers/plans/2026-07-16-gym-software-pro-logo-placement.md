# Gyms Software Pro Logo Placement Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Use the blue Gyms Software Pro logo on light or neutral platform surfaces and the white logo on dark or blue platform surfaces across public, authentication, and backend pages.

**Architecture:** Keep direct asset references because the platform renders branding through Blade, React, email, and PDF consumers. Add a source-level regression test covering the cross-surface asset contract, replace black and legacy platform fallbacks with the blue asset, and render explicit blue/white images for the theme-aware marketing navigation instead of recoloring one image with CSS.

**Tech Stack:** Laravel 12, Blade, PHPUnit, Alpine.js, Tailwind CSS, Vite

## Global Constraints

- `public/images/gymsoftwarepro.png` is used on light or neutral backgrounds.
- `public/images/gymsoftwarepro-white.png` is used on dark backgrounds and blue backgrounds.
- `public/images/gymsoftwarepro-black.png` is not used by platform-owned pages.
- Legacy platform logo assets are not used as fallbacks.
- Tenant-uploaded gym logos and customer media remain unchanged and continue to take precedence.
- Do not edit the supplied image bytes.
- Do not redesign page layout, typography, spacing, or themes.
- Do not introduce CSS filters or runtime background-colour detection.

---

### Task 1: Lock the cross-surface logo contract with a failing regression test

**Files:**
- Create: `tests/Unit/PlatformLogoPlacementTest.php`

**Interfaces:**
- Consumes: platform-owned source files under `app`, `resources/views`, and `resources/js`.
- Produces: PHPUnit coverage for allowed asset paths, explicit theme variants, and preserved tenant-logo precedence.

- [ ] **Step 1: Create the source-level regression test**

```php
<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PlatformLogoPlacementTest extends TestCase
{
    #[Test]
    public function light_and_neutral_platform_surfaces_use_the_blue_logo(): void
    {
        foreach ([
            'resources/views/auth/tenant-login.blade.php',
            'resources/views/layouts/partials/sidebar.blade.php',
            'resources/views/layouts/partials/footer.blade.php',
            'resources/views/maintenance.blade.php',
            'resources/views/marketing/infrastructure-page.blade.php',
            'resources/views/tenant/holding.blade.php',
            'resources/views/components/tenant/website/footer.blade.php',
            'app/Services/BillingInvoicePdfService.php',
        ] as $relativePath) {
            $source = file_get_contents(base_path($relativePath));

            $this->assertIsString($source, "Unable to read {$relativePath}");
            $this->assertStringContainsString('images/gymsoftwarepro.png', $source, $relativePath);
            $this->assertStringNotContainsString('gymsoftwarepro-black.png', $source, $relativePath);
        }
    }

    #[Test]
    public function dark_and_blue_platform_surfaces_use_the_white_logo(): void
    {
        foreach ([
            'resources/views/kiosk/check-in.blade.php',
            'resources/views/member-portal/layout.blade.php',
            'resources/views/emails/gym-owner-registration-otp.blade.php',
            'resources/views/marketing/partials/navigation.blade.php',
        ] as $relativePath) {
            $source = file_get_contents(base_path($relativePath));

            $this->assertIsString($source, "Unable to read {$relativePath}");
            $this->assertStringContainsString('images/gymsoftwarepro-white.png', $source, $relativePath);
        }
    }

    #[Test]
    public function marketing_navigation_uses_explicit_variants_without_recolouring_filters(): void
    {
        $view = file_get_contents(resource_path('views/marketing/partials/navigation.blade.php'));
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertIsString($view);
        $this->assertIsString($css);
        $this->assertStringContainsString('marketing-logo-blue', $view);
        $this->assertStringContainsString('marketing-logo-white', $view);
        $this->assertStringContainsString("asset('images/gymsoftwarepro.png')", $view);
        $this->assertStringContainsString("asset('images/gymsoftwarepro-white.png')", $view);
        $this->assertDoesNotMatchRegularExpression(
            '/\.marketing-logo-(?:blue|white)\s*\{[^}]*filter:/s',
            $css,
        );
    }

    #[Test]
    public function platform_sources_do_not_reference_black_or_legacy_logo_assets(): void
    {
        $roots = [app_path(), resource_path('views'), resource_path('js')];
        $pattern = '/gymsoftwarepro-black\.png|images\/(?:gymsoftware-logo|logo-(?:white|black|blue)|logo)\.png/';

        foreach ($roots as $root) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

            foreach ($files as $file) {
                if (! $file->isFile() || ! in_array($file->getExtension(), ['php', 'blade.php', 'js', 'jsx', 'ts', 'tsx'], true)) {
                    continue;
                }

                $source = file_get_contents($file->getPathname());
                $this->assertIsString($source);
                $this->assertDoesNotMatchRegularExpression($pattern, $source, $file->getPathname());
            }
        }
    }

    #[Test]
    public function tenant_logo_precedence_remains_in_the_auth_and_backend_shells(): void
    {
        $tenantLogin = file_get_contents(resource_path('views/auth/tenant-login.blade.php'));
        $sidebar = file_get_contents(resource_path('views/layouts/partials/sidebar.blade.php'));

        $this->assertStringContainsString('$brandingGym?->public_logo_url', $tenantLogin);
        $this->assertStringContainsString('$sidebarGym?->logo_url', $sidebar);
    }
}
```

- [ ] **Step 2: Run the test and verify the current black/legacy references fail**

Run:

```powershell
php artisan test tests/Unit/PlatformLogoPlacementTest.php
```

Expected: FAIL in `light_and_neutral_platform_surfaces_use_the_blue_logo`, `marketing_navigation_uses_explicit_variants_without_recolouring_filters`, and `platform_sources_do_not_reference_black_or_legacy_logo_assets` because current source still uses `gymsoftwarepro-black.png`, `images/logo.png`, and CSS recolouring.

- [ ] **Step 3: Commit the failing regression test**

```powershell
git add -- tests/Unit/PlatformLogoPlacementTest.php
git commit -m "test: define platform logo placement contract"
```

---

### Task 2: Use the blue logo on light and neutral platform surfaces

**Files:**
- Modify: `resources/views/auth/tenant-login.blade.php:15`
- Modify: `resources/views/layouts/partials/sidebar.blade.php:41-46`
- Modify: `resources/views/layouts/partials/footer.blade.php:31`
- Modify: `resources/views/maintenance.blade.php:14`
- Modify: `resources/views/marketing/infrastructure-page.blade.php:219`
- Modify: `resources/views/tenant/holding.blade.php:11`
- Modify: `resources/views/components/tenant/website/footer.blade.php:13-14,223-224`
- Modify: `app/Services/BillingInvoicePdfService.php:821`

**Interfaces:**
- Consumes: `public/images/gymsoftwarepro.png` through Laravel `asset()` and `public_path()` helpers.
- Produces: blue platform branding on every fixed light or neutral surface while preserving `$brandingGym?->public_logo_url` and `$sidebarGym?->logo_url` branches.

- [ ] **Step 1: Replace fixed light-surface black references with the blue asset**

Apply this exact mapping in the auth, footer, maintenance, infrastructure, holding, and PDF files listed above:

```text
images/gymsoftwarepro-black.png -> images/gymsoftwarepro.png
```

Do not alter any conditional branch that reads a tenant logo URL.

- [ ] **Step 2: Remove the backend sidebar legacy fallback**

Replace the sidebar's two-stage `images/logo.png` fallback block with:

```php
$defaultLogoRelativePath = 'images/gymsoftwarepro.png';
$defaultLogoAbsolutePath = public_path($defaultLogoRelativePath);
```

Keep the existing `$sidebarGym?->logo_url` branch unchanged so tenant branding still wins for gym owners.

- [ ] **Step 3: Rename the tenant website footer's light-surface variable**

Replace:

```php
$platformLogoBlackUrl = $platformLogoUrlFor('images/gymsoftwarepro-black.png');
```

with:

```php
$platformLogoBlueUrl = $platformLogoUrlFor('images/gymsoftwarepro.png');
```

At the light footer consumer, replace `$platformLogoBlackUrl` with `$platformLogoBlueUrl`. Leave both dark-footer `$platformLogoWhiteUrl` consumers unchanged.

- [ ] **Step 4: Run the fixed-surface regression test**

Run:

```powershell
php artisan test tests/Unit/PlatformLogoPlacementTest.php --filter=light_and_neutral_platform_surfaces_use_the_blue_logo
```

Expected: PASS (1 test).

- [ ] **Step 5: Commit the fixed-surface mappings**

```powershell
git add -- app/Services/BillingInvoicePdfService.php resources/views/auth/tenant-login.blade.php resources/views/layouts/partials/sidebar.blade.php resources/views/layouts/partials/footer.blade.php resources/views/maintenance.blade.php resources/views/marketing/infrastructure-page.blade.php resources/views/tenant/holding.blade.php resources/views/components/tenant/website/footer.blade.php
git commit -m "fix: use blue logo on light platform surfaces"
```

---

### Task 3: Use explicit blue and white assets in theme-aware marketing navigation

**Files:**
- Modify: `resources/views/marketing/partials/navigation.blade.php:36-38`
- Modify: `resources/css/app.css:2027-2046,3788-3799`

**Interfaces:**
- Consumes: `body.gs-light` and `nav.is-scrolled`, the existing theme and scroll state markers.
- Produces: `.marketing-logo-blue` and `.marketing-logo-white` image variants whose visibility follows the navigation background without recolouring filters.

- [ ] **Step 1: Render both supplied variants in the desktop navigation logo link**

Replace the single desktop navigation image with:

```blade
<img src="{{ asset('images/gymsoftwarepro.png') }}" alt="Gyms Software Pro" class="marketing-logo marketing-logo-blue">
<img src="{{ asset('images/gymsoftwarepro-white.png') }}" alt="" aria-hidden="true" class="marketing-logo marketing-logo-white">
```

Keep the mobile drawer's existing white logo because the drawer background is dark.

- [ ] **Step 2: Replace filter-based logo CSS with visibility rules**

Remove every production `filter` declaration from `.marketing-logo-blue` and `.marketing-logo-white`. After the shared `.marketing-logo` sizing rules, use:

```css
.mk-nav .marketing-logo-blue {
    display: none;
}

.mk-nav .marketing-logo-white {
    display: block;
}

.mk-nav.is-scrolled .marketing-logo-blue,
body.gs-light .mk-nav:not(.is-scrolled) .marketing-logo-blue {
    display: block;
}

.mk-nav.is-scrolled .marketing-logo-white,
body.gs-light .mk-nav:not(.is-scrolled) .marketing-logo-white {
    display: none;
}
```

Remove the obsolete light-mode logo filter overrides from `resources/css/app.css`, `resources/views/marketing/partials/page-styles.blade.php`, and `resources/views/marketing/partials/home-page-styles.blade.php`.

- [ ] **Step 3: Run the marketing-navigation regression test**

Run:

```powershell
php artisan test tests/Unit/PlatformLogoPlacementTest.php --filter=marketing_navigation_uses_explicit_variants_without_recolouring_filters
```

Expected: PASS (1 test).

- [ ] **Step 4: Commit the theme-aware navigation change**

```powershell
git add -- resources/views/marketing/partials/navigation.blade.php resources/css/app.css resources/views/marketing/partials/page-styles.blade.php resources/views/marketing/partials/home-page-styles.blade.php
git commit -m "fix: switch marketing logos by background"
```

---

### Task 4: Verify the complete public, auth, and backend rollout

**Files:**
- Verify: `tests/Unit/PlatformLogoPlacementTest.php`
- Verify: all files modified in Tasks 2 and 3

**Interfaces:**
- Consumes: the completed logo mappings and existing Laravel/Vite test suites.
- Produces: fresh test, static-analysis, and production-build evidence for the rollout.

- [ ] **Step 1: Run the complete logo-placement regression test**

```powershell
php artisan test tests/Unit/PlatformLogoPlacementTest.php
```

Expected: PASS (5 tests).

- [ ] **Step 2: Run relevant existing feature tests**

```powershell
php artisan test tests/Feature/SidebarNavigationVisibilityTest.php tests/Feature/TenantHostRoutingTest.php tests/Feature/MaintenanceModeAllowlistTest.php tests/Feature/MarketingNavigationPagesTest.php tests/Feature/OtpEmailLogoTest.php tests/Feature/GymLogoFallbackTest.php
```

Expected: PASS with no failures.

- [ ] **Step 3: Run JavaScript tests and the production build**

```powershell
npm run test:ci
```

Expected: Node tests pass and `vite build` exits with code 0.

- [ ] **Step 4: Confirm forbidden references are absent from production sources**

```powershell
rg -n -U "gymsoftwarepro-black\.png|images/(gymsoftware-logo|logo-(white|black|blue)|logo)\.png|marketing-logo-(blue|white)[^{]*\{[^}]*filter:" app resources/views resources/js resources/css
```

Expected: no matches.

- [ ] **Step 5: Confirm the two approved assets have the expected consumers**

```powershell
rg -n "gymsoftwarepro(-white)?\.png" app resources/views resources/js tests
```

Expected: blue-logo references appear on light/neutral and fallback surfaces; white-logo references appear on dark/blue surfaces; tenant logo URL branches remain present.

- [ ] **Step 6: Check the final diff**

```powershell
git diff --check
git status --short
```

Expected: no whitespace errors and only the approved plan, test, source, and style files are changed.

- [ ] **Step 7: Commit any final test-only adjustments**

If verification required a correction to the regression test, stage only that file and commit it:

```powershell
git add -- tests/Unit/PlatformLogoPlacementTest.php
git commit -m "test: complete logo placement coverage"
```
