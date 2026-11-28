<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PlatformLogoPlacementTest extends TestCase
{
    #[Test]
    public function light_and_neutral_platform_surfaces_use_the_black_logo(): void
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
            // The kiosk shell is a white gradient, so its brand mark takes the
            // black wordmark — it falls back to it when a gym has uploaded no
            // logo of its own. That covers the client-side fallback, the
            // server-side kiosk.gym.logo fallback, and the lock screen's
            // "Powered by" pill.
            'resources/js/kiosk/index.tsx',
            'app/Http/Controllers/KioskController.php',
            'resources/views/kiosk/secret.blade.php',
        ] as $relativePath) {
            $source = file_get_contents(base_path($relativePath));

            $this->assertIsString($source, "Unable to read {$relativePath}");
            $this->assertStringContainsString('images/logo-black.png', $source, $relativePath);
            $this->assertStringNotContainsString('logo-blue.png', $source, $relativePath);
        }
    }

    #[Test]
    public function dark_and_blue_platform_surfaces_use_the_white_logo(): void
    {
        // The kiosk used to belong here, on the dark check-in blade. That blade
        // is gone and the React kiosk renders on the light shell, so it sits in
        // the black-logo list below instead.
        foreach ([
            'resources/views/emails/gym-owner-registration-otp.blade.php',
            'resources/views/marketing/partials/navigation.blade.php',
        ] as $relativePath) {
            $source = file_get_contents(base_path($relativePath));

            $this->assertIsString($source, "Unable to read {$relativePath}");
            $this->assertStringContainsString('images/logo-white.png', $source, $relativePath);
        }
    }

    #[Test]
    public function marketing_navigation_uses_explicit_variants_without_recolouring_filters(): void
    {
        $view = file_get_contents(resource_path('views/marketing/partials/navigation.blade.php'));
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertIsString($view);
        $this->assertIsString($css);
        $this->assertStringContainsString('marketing-logo-black', $view);
        $this->assertStringContainsString('marketing-logo-blue', $view);
        $this->assertStringContainsString('marketing-logo-white', $view);
        $this->assertStringContainsString("asset('images/logo-black.png')", $view);
        $this->assertStringContainsString("asset('images/logo-blue.png')", $view);
        $this->assertStringContainsString("asset('images/logo-white.png')", $view);
        // Variant visibility ships inline with the nav markup, so a node serving an
        // older build cannot show two logos stacked.
        $navStyles = file_get_contents(resource_path('views/marketing/partials/navigation-styles.blade.php'));
        $this->assertIsString($navStyles);
        $this->assertStringContainsString("@include('marketing.partials.navigation-styles')", $view);
        $this->assertMatchesRegularExpression(
            '/\.mk-nav \.marketing-logo-black,\s*\.mk-nav \.marketing-logo-blue \{ display: none; \}/',
            $navStyles,
        );
        $this->assertStringContainsString('.mk-nav.is-scrolled .marketing-logo-blue', $navStyles);
        $this->assertStringContainsString('body.gs-light .mk-nav:not(.is-scrolled) .marketing-logo-black', $navStyles);
        $this->assertDoesNotMatchRegularExpression('/marketing-logo-(?:black|blue|white)/', $css);

        foreach ([$css, $navStyles] as $styles) {
            $this->assertDoesNotMatchRegularExpression(
                '/\.marketing-logo-(?:black|blue|white)\s*\{[^}]*filter:/s',
                $styles,
            );
        }
    }

    #[Test]
    public function platform_sources_use_the_black_logo_without_legacy_logo_assets(): void
    {
        $roots = [app_path(), resource_path('views'), resource_path('js')];
        $legacyLogoPattern = '/gymsoftwarepro(?:-white|-black)?\.png/';
        $blueLogoPattern = '/logo-blue\.png/';

        foreach ($roots as $root) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

            foreach ($files as $file) {
                if (! $file->isFile() || ! in_array($file->getExtension(), ['php', 'js', 'jsx', 'ts', 'tsx'], true)) {
                    continue;
                }

                $source = file_get_contents($file->getPathname());
                $this->assertIsString($source);
                $this->assertDoesNotMatchRegularExpression($legacyLogoPattern, $source, $file->getPathname());

                if ($file->getPathname() !== resource_path('views/marketing/partials/navigation.blade.php')) {
                    $this->assertDoesNotMatchRegularExpression($blueLogoPattern, $source, $file->getPathname());
                }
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
