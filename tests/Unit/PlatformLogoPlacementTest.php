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
            // The kiosk shell is a white gradient, so its brand mark takes the
            // blue wordmark — it falls back to it when a gym has uploaded no
            // logo of its own. That covers the client-side fallback, the
            // server-side kiosk.gym.logo fallback, and the lock screen's
            // "Powered by" pill.
            'resources/js/kiosk/index.tsx',
            'app/Http/Controllers/KioskController.php',
            'resources/views/kiosk/secret.blade.php',
        ] as $relativePath) {
            $source = file_get_contents(base_path($relativePath));

            $this->assertIsString($source, "Unable to read {$relativePath}");
            $this->assertStringContainsString('images/logo-blue.png', $source, $relativePath);
            $this->assertStringNotContainsString('logo-black.png', $source, $relativePath);
        }
    }

    #[Test]
    public function dark_and_blue_platform_surfaces_use_the_white_logo(): void
    {
        // The kiosk used to belong here, on the dark check-in blade. That blade
        // is gone and the React kiosk renders on the light shell, so it sits in
        // the blue-logo list below instead.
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
        $this->assertStringContainsString('marketing-logo-blue', $view);
        $this->assertStringContainsString('marketing-logo-white', $view);
        $this->assertStringContainsString("asset('images/logo-blue.png')", $view);
        $this->assertStringContainsString("asset('images/logo-white.png')", $view);
        $this->assertDoesNotMatchRegularExpression(
            '/\.marketing-logo-(?:blue|white)\s*\{[^}]*filter:/s',
            $css,
        );
    }

    #[Test]
    public function platform_sources_do_not_reference_black_or_gym_software_pro_logo_assets(): void
    {
        $roots = [app_path(), resource_path('views'), resource_path('js')];
        $pattern = '/gymsoftwarepro(?:-white|-black)?\.png|logo-black\.png/';

        foreach ($roots as $root) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

            foreach ($files as $file) {
                if (! $file->isFile() || ! in_array($file->getExtension(), ['php', 'js', 'jsx', 'ts', 'tsx'], true)) {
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
