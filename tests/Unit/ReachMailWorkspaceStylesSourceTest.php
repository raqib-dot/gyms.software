<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ReachMailWorkspaceStylesSourceTest extends TestCase
{
    public function test_reach_mail_workspace_has_scoped_responsive_and_dark_mode_styles(): void
    {
        $css = file_get_contents(dirname(__DIR__, 2) . '/resources/css/app.css') ?: '';

        foreach (['.reach-mail-shell', '.reach-mail-dark', '.reach-mail-list', '.reach-mail-compose', '.reach-mail-folders', '@media (max-width: 1024px)'] as $selector) {
            $this->assertStringContainsString($selector, $css);
        }
    }
}
