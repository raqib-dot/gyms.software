<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class MarketingLightModeBackgroundCssTest extends TestCase
{
    public function test_light_mode_marketing_pages_use_a_richer_full_page_backdrop(): void
    {
        $css = file_get_contents(dirname(__DIR__, 2) . '/resources/views/marketing/partials/page-styles.blade.php');

        $this->assertIsString($css);
        $this->assertMatchesRegularExpression(
            '/body\.gs-light\[data-marketing="true"\]::before\s*\{[^}]*'
            . 'radial-gradient\(ellipse 92rem 46rem at 92% 8%, rgba\(0, 107, 255, 0\.32\), transparent 68%\)[^}]*'
            . 'radial-gradient\(ellipse 70rem 36rem at -6% 24%, rgba\(101, 169, 255, 0\.24\), transparent 66%\)[^}]*'
            . 'linear-gradient\(180deg, #f8fbff 0%, #eaf4ff 42%, #f8fbff 100%\);'
            . '/s',
            $css
        );

        $this->assertMatchesRegularExpression(
            '/body\.gs-light\[data-marketing="true"\]::after\s*\{[^}]*'
            . 'repeating-linear-gradient\(115deg, rgba\(0, 107, 255, 0\.06\) 0 1px, transparent 1px 26px\)[^}]*'
            . 'opacity:\s*0\.42;'
            . '/s',
            $css
        );
    }

    public function test_each_light_mode_marketing_hero_has_unique_effects(): void
    {
        $css = file_get_contents(dirname(__DIR__, 2) . '/resources/views/marketing/partials/page-styles.blade.php');

        $this->assertIsString($css);

        foreach ([
            'sol-hero' => '135deg, rgba\(0, 107, 255, 0\.13\) 0 1px, transparent 1px 18px',
            'feat-hero' => '90deg, rgba\(37, 99, 235, 0\.09\) 0 1px, transparent 1px 42px',
            'cust-hero' => 'ellipse 52rem 28rem at 22% 20%, rgba\(124, 58, 237, 0\.16\), transparent 68%',
            'res-hero' => '140deg, rgba\(14, 165, 233, 0\.12\) 0 1px, transparent 1px 22px',
        ] as $heroClass => $uniqueLayer) {
            $this->assertMatchesRegularExpression(
                '/body\.gs-light\[data-marketing="true"\] \.' . $heroClass . '\s*\{[^}]*'
                . '--mk-hero-light-sfx:\s*[^;}]*' . $uniqueLayer . '/s',
                $css,
                "Expected {$heroClass} to define a unique light-mode background effect."
            );
        }
    }

    public function test_image_backed_marketing_heroes_keep_the_stock_image_layer_in_light_mode(): void
    {
        $css = file_get_contents(dirname(__DIR__, 2) . '/resources/views/marketing/partials/page-styles.blade.php');

        $this->assertIsString($css);
        $this->assertMatchesRegularExpression(
            '/body\.gs-light\[data-marketing="true"\] \.infrastructure-hero\s*\{[^}]*'
            . "url\\('\\{\\{ asset\\('assets\\/images\\/trainers\\/personal-trainer-coaching-04\\.jpg'\\) \\}\\}'\\)[^}]*"
            . 'background-size:\s*auto,\s*auto,\s*auto,\s*auto,\s*cover;'
            . '/s',
            $css
        );
    }

    public function test_exact_pricing_reference_css_lives_in_the_compiled_app_source(): void
    {
        $css = file_get_contents(dirname(__DIR__, 2) . '/resources/css/app.css');

        $this->assertIsString($css);

        foreach ([
            '.pr-billing-toggle',
            '.pr-save-pill',
            '.pr-tier-grid',
            '.pr-tier',
            '.pr-popular-badge',
            '.pr-table',
            '.pr-check',
            '.pr-dash',
            '.pr-faq',
            '.mk-final-card',
        ] as $selector) {
            $this->assertStringContainsString($selector, $css);
        }

        foreach ([
            '.pricing-hero',
            '.pricing-card',
            '.pricing-table',
            '.pricing-addon-section',
            '.pricing-billing-switch',
        ] as $legacySelector) {
            $this->assertStringNotContainsString($legacySelector, $css);
        }
    }

    public function test_marketing_page_image_assets_exist(): void
    {
        $root = dirname(__DIR__, 2);
        $viewPaths = [
            '/resources/views/marketing/partials/page-styles.blade.php',
            '/resources/views/marketing/partials/navigation.blade.php',
            '/resources/views/marketing/solutions.blade.php',
            '/resources/views/marketing/features.blade.php',
            '/resources/views/marketing/customers.blade.php',
            '/resources/views/marketing/resources.blade.php',
            '/resources/views/marketing/infrastructure-page.blade.php',
            '/resources/views/plans.blade.php',
        ];

        $assetPaths = [];

        foreach ($viewPaths as $viewPath) {
            $contents = file_get_contents($root . $viewPath);

            $this->assertIsString($contents);
            preg_match_all("/asset\\('([^']+\\.(?:png|jpe?g|webp|svg))'\\)/i", $contents, $matches);
            $assetPaths = array_merge($assetPaths, $matches[1]);
        }

        $assetPaths = array_values(array_unique($assetPaths));

        $this->assertNotEmpty($assetPaths);

        foreach ($assetPaths as $assetPath) {
            $this->assertFileExists($root . '/public/' . $assetPath, "Missing public image asset: {$assetPath}");
        }
    }
}
