<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class MarketingThemeToggleCssTest extends TestCase
{
    public function test_marketing_theme_toggle_active_state_matches_body_mk_shell_pages(): void
    {
        $css = file_get_contents(dirname(__DIR__, 2) . '/resources/css/app.css');

        $this->assertIsString($css);
        $this->assertMatchesRegularExpression(
            '/body:not\(\.gs-light\)\.mk-shell\s+\[data-theme-choice="dark"\],\s*'
            . 'body:not\(\.gs-light\)\s+\.mk-shell\s+\[data-theme-choice="dark"\],\s*'
            . 'body\.gs-light\.mk-shell\s+\[data-theme-choice="light"\],\s*'
            . 'body\.gs-light\s+\.mk-shell\s+\[data-theme-choice="light"\]\s*\{[^}]*'
            . 'background:\s*var\(--gs-accent,\s*var\(--mk-brand-blue\)\);[^}]*'
            . 'color:\s*#ffffff;[^}]*'
            . 'box-shadow:\s*0 10px 24px rgba\(var\(--mk-brand-blue-rgb\), 0\.34\);'
            . '/s',
            $css
        );
    }

    public function test_marketing_language_selector_keeps_light_control_colours_in_dark_mode(): void
    {
        $css = file_get_contents(dirname(__DIR__, 2) . '/resources/css/app.css');

        $this->assertIsString($css);
        $this->assertMatchesRegularExpression(
            '/body:not\(\.gs-light\)\.mk-shell\s+#marketing-language-switcher,\s*'
            . 'body:not\(\.gs-light\)\.mk-shell\s+#marketing-language-switcher option,\s*'
            . 'body:not\(\.gs-light\)\s+\.mk-shell\s+#marketing-language-switcher,\s*'
            . 'body:not\(\.gs-light\)\s+\.mk-shell\s+#marketing-language-switcher option\s*\{[^}]*'
            . 'color-scheme:\s*light;[^}]*'
            . 'color:\s*#0f172a;[^}]*'
            . 'background-color:\s*rgba\(255,\s*255,\s*255,\s*0\.94\);[^}]*'
            . 'font-family:\s*"Plus Jakarta Sans",\s*"Apple Color Emoji",\s*"Segoe UI Emoji",\s*"Noto Color Emoji",\s*Inter,\s*sans-serif;[^}]*'
            . 'font-variant-emoji:\s*emoji;'
            . '/s',
            $css
        );
    }
}
