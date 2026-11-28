<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class PublicMobileLayoutCssTest extends TestCase
{
    private function fixture(string $path): string
    {
        $contents = file_get_contents(dirname(__DIR__, 2) . '/' . ltrim($path, '/'));

        $this->assertIsString($contents);

        return $contents;
    }

    public function test_shared_marketing_pages_have_small_screen_layout_rules(): void
    {
        $css = $this->fixture('resources/views/marketing/partials/page-styles.blade.php');

        $this->assertMatchesRegularExpression(
            '/@media \(max-width: 640px\)\s*\{.*'
            . 'body\[data-marketing="true"\] \.gs-section\s*\{\s*padding: 64px 0;.*'
            . 'body\[data-marketing="true"\] \.gs-h1\s*\{[^}]*font-size: clamp\(2\.35rem, 10\.5vw, 3\.25rem\);.*'
            . 'body\[data-marketing="true"\] \.gs-hero-actions\s*\{[^}]*flex-direction: column;.*'
            . 'body\[data-marketing="true"\] \.gs-hero-actions \.gs-btn\s*\{[^}]*width: 100%;.*'
            . 'body\[data-marketing="true"\] \.sol-metric\s*\{[^}]*width: 100%;'
            . '/s',
            $css
        );
    }

    public function test_marketing_navigation_has_compact_mobile_cta_and_header_rules(): void
    {
        $navigation = $this->fixture('resources/views/marketing/partials/navigation.blade.php');
        $appCss = $this->fixture('resources/css/app.css');

        $this->assertStringContainsString('<span class="sm:hidden">{{ $shellText(\'Start Trial\') }}</span>', $navigation);
        $this->assertStringContainsString('<span class="hidden sm:inline">{{ $shellText(\'Start 14-Day Trial\') }}</span>', $navigation);

        $this->assertMatchesRegularExpression(
            '/@media \(max-width: 640px\)\s*\{.*'
            . '\.mk-shell #marketing-language-switcher\s*\{[^}]*display: none;.*'
            . '\.mk-shell \.marketing-logo\s*\{[^}]*height: 2\.45rem;.*'
            . '\.mk-shell nav \.btn-primary\s*\{[^}]*min-height: 2\.5rem;'
            . '/s',
            $appCss
        );
    }

    public function test_mobile_menu_panel_is_sized_to_the_screen_not_to_its_contents(): void
    {
        $appCss = $this->fixture('resources/css/app.css');

        $this->assertSame(
            1,
            preg_match('/\.mk-nav-drawer \{(.*?)\}/s', $appCss, $match),
            'Expected a .mk-nav-drawer rule in app.css.'
        );

        // Older iOS Safari drops the inset shorthand, and a fixed panel with auto
        // offsets falls back to its place in the document — the menu then renders
        // at content size over the page instead of covering the screen.
        $this->assertStringContainsString('position: fixed', $match[1]);
        $this->assertStringContainsString('width: 100%', $match[1]);
        $this->assertStringContainsString('height: 100%', $match[1]);
    }

    public function test_pricing_uses_shared_marketing_hero(): void
    {
        $pricing = $this->fixture('resources/views/plans.blade.php');

        // Pricing page now uses the shared mk-subhero hero component whose
        // responsive/light-mode rules live in app.css (no page-level overrides).
        $this->assertStringContainsString('mk-subhero mk-section', $pricing);
        $this->assertStringContainsString('mk-page', $pricing);
    }

    public function test_homepage_has_extra_small_phone_layout_rules(): void
    {
        $homepage = $this->fixture('resources/views/marketing/partials/home-page-styles.blade.php');

        $this->assertMatchesRegularExpression(
            '/@media \(max-width: 520px\)\s*\{.*'
            . '\.gs-hero-grid > \*\s*\{[^}]*min-width: 0;.*'
            . '\.gs-dashboard-inner\s*\{[^}]*min-height: 0;.*'
            . '\.gs-hero-actions\s*\{[^}]*flex-direction: column;.*'
            . '\.gs-hero-actions \.gs-btn\s*\{[^}]*width: 100%;.*'
            . '\.gs-trust\s*\{[^}]*align-items: flex-start;'
            . '/s',
            $homepage
        );
    }

    public function test_skip_link_stays_out_of_the_flow(): void
    {
        $appCss = $this->fixture('resources/css/app.css');

        // .mk-shell .btn-primary sets position: relative and outranks Tailwind's
        // .sr-only, which left the skip link in the flow and pushed <main> down 24px.
        $this->assertMatchesRegularExpression(
            '/\.mk-shell \.sr-only:not\(:focus\)\s*\{[^}]*position: absolute;/s',
            $appCss
        );
    }

    public function test_legal_heroes_clear_the_fixed_nav_on_small_screens(): void
    {
        $appCss = $this->fixture('resources/css/app.css');

        // The nav is fixed and 79px tall on a phone, but .mk-section drops these
        // heroes to 64px of padding, so their first line landed under it.
        $this->assertMatchesRegularExpression(
            '/@media \(max-width: 980px\)\s*\{.*'
            . '\.mk-shell \.mk-zebra-dark\.mk-section\s*\{[^}]*padding-top: 120px;[^}]*padding-bottom: 32px;.*'
            . '\.mk-shell \.mk-zebra-light\.mk-section\s*\{[^}]*padding-top: 24px;'
            . '/s',
            $appCss
        );
    }

    public function test_legal_pages_have_a_phone_type_scale(): void
    {
        $appCss = $this->fixture('resources/css/app.css');

        $this->assertMatchesRegularExpression(
            '/@media \(max-width: 640px\)\s*\{.*'
            . '\.mk-shell \.mk-zebra-dark h1\s*\{[^}]*font-size: clamp\(1\.95rem, 8\.6vw, 2\.25rem\);'
            . '/s',
            $appCss
        );
    }

    public function test_contact_page_stacks_and_keeps_fields_unzoomable_on_a_phone(): void
    {
        $css = $this->fixture('resources/css/contact-page.css');

        // The form and the details card stack, and so does the location band.
        $this->assertMatchesRegularExpression(
            '/@media \(max-width: 1180px\)\s*\{.*'
            . '\.cp-channels\s*\{[^}]*grid-template-columns: repeat\(2, minmax\(0, 1fr\)\);.*'
            . '\.cp-main-grid,\s*\.cp-location\s*\{[^}]*grid-template-columns: minmax\(0, 1fr\);'
            . '/s',
            $css
        );

        // Below 980px the hero's thread and enquiry types go one above the other.
        $this->assertMatchesRegularExpression(
            '/@media \(max-width: 980px\)\s*\{.*'
            . '\.cp-hero-panel\s*\{[^}]*grid-template-columns: minmax\(0, 1fr\);'
            . '/s',
            $css
        );

        // Under 640px the paired fields go single column and the inputs hit
        // 16px, below which iOS zooms the whole page in on focus.
        $this->assertMatchesRegularExpression(
            '/@media \(max-width: 640px\)\s*\{.*'
            . '\.cp-field-row\s*\{[^}]*grid-template-columns: minmax\(0, 1fr\);.*'
            . '\.cp-input\s*\{[^}]*font-size: 16px;'
            . '/s',
            $css
        );
    }

    public function test_contact_page_follows_the_marketing_theme_switch(): void
    {
        $css = $this->fixture('resources/css/contact-page.css');

        // The old contact page hard-coded black and white and ignored the
        // Dark | Light toggle. It must not go back to that.
        $this->assertStringContainsString('body.gs-light .cp-input', $css);
        $this->assertDoesNotMatchRegularExpression('/^\s*\.mk-zebra/m', $css);

        $contact = $this->fixture('resources/views/legal/contact.blade.php');
        $this->assertStringNotContainsString('mk-zebra', $contact);
    }

    public function test_legal_hero_actions_stack_before_the_sm_breakpoint(): void
    {
        foreach (['privacy', 'terms', 'acceptable-use'] as $page) {
            $this->assertStringContainsString(
                'flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between',
                $this->fixture("resources/views/legal/{$page}.blade.php"),
                "{$page} hero must stack its heading and back link on a phone"
            );
        }
    }
}
