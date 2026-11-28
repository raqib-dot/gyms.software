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
        foreach (['black', 'blue', 'white'] as $variant) {
            $this->assertStringContainsString("asset('images/logo-{$variant}.png')", $view);
            $this->assertStringContainsString("data-logo-variant=\"{$variant}\"", $view);
        }

        // Variant visibility ships inline with the markup, so a node serving an older
        // build cannot show two logos stacked. Old builds target .marketing-logo-*,
        // which the markup no longer carries.
        $logoStyles = file_get_contents(resource_path('views/marketing/partials/logo-variant-styles.blade.php'));
        $this->assertIsString($logoStyles);
        $this->assertStringContainsString("@include('marketing.partials.logo-variant-styles')", $view);
        $this->assertDoesNotMatchRegularExpression('/marketing-logo-(?:black|blue|white)/', $view);
        $this->assertDoesNotMatchRegularExpression('/marketing-logo-(?:black|blue|white)|data-logo-variant/', $css);

        // Dark starts white, light starts black, and both fade to blue once scrolled.
        $this->assertStringContainsString('body:not(.gs-light) .mk-nav:not(.is-scrolled) .mk-nav-logo > [data-logo-variant="white"]', $logoStyles);
        $this->assertStringContainsString('body.gs-light .mk-nav:not(.is-scrolled) .mk-nav-logo > [data-logo-variant="black"]', $logoStyles);
        $this->assertStringContainsString('.mk-nav.is-scrolled .mk-nav-logo > [data-logo-variant="blue"]', $logoStyles);
        // The fade runs only while the scrolled state changes, never on load or a theme switch.
        $this->assertMatchesRegularExpression(
            '/\.mk-nav\.is-logo-fading \.mk-nav-logo > \[data-logo-variant\] \{\s*transition:\s*opacity/',
            $logoStyles,
        );
        $this->assertDoesNotMatchRegularExpression(
            '/\.mk-nav \.mk-nav-logo > \[data-logo-variant\] \{[^}]*transition:/',
            $logoStyles,
        );
        $this->assertStringContainsString("nav.classList.add('is-logo-fading')", $view);

        $this->assertDoesNotMatchRegularExpression('/filter:/', $logoStyles);
        $this->assertDoesNotMatchRegularExpression('/\.marketing-logo[^{]*\{[^}]*filter:/s', $css);
    }

    #[Test]
    public function marketing_footers_show_the_white_logo_in_dark_mode_and_the_black_logo_in_light_mode(): void
    {
        $bladeFooter = file_get_contents(resource_path('views/marketing/partials/footer.blade.php'));
        $reactHome = file_get_contents(resource_path('js/marketing-home/HomePage.jsx'));
        $homeProps = file_get_contents(resource_path('views/marketing/partials/home-react-props.blade.php'));
        $logoStyles = file_get_contents(resource_path('views/marketing/partials/logo-variant-styles.blade.php'));

        $this->assertIsString($bladeFooter);
        $this->assertIsString($reactHome);
        $this->assertIsString($homeProps);
        $this->assertIsString($logoStyles);

        $this->assertStringContainsString("@include('marketing.partials.logo-variant-styles')", $bladeFooter);
        foreach (['black', 'white'] as $variant) {
            $this->assertStringContainsString("asset('images/logo-{$variant}.png')", $bladeFooter);
            $this->assertStringContainsString("data-logo-variant=\"{$variant}\"", $bladeFooter);
            $this->assertStringContainsString("data-logo-variant=\"{$variant}\"", $reactHome);
        }
        $this->assertStringContainsString('payload.images.logoWhite', $reactHome);
        $this->assertStringContainsString("'logoWhite' => asset('images/logo-white.png')", $homeProps);

        $this->assertStringContainsString('.mk-footer-brand [data-logo-variant="black"],', $logoStyles);
        $this->assertStringContainsString('body.gs-light .mk-footer-brand [data-logo-variant="white"] { display: none; }', $logoStyles);
        $this->assertStringContainsString('body.gs-light .mk-footer-brand [data-logo-variant="black"] { display: block; }', $logoStyles);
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
