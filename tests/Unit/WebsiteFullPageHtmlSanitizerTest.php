<?php

namespace Tests\Unit;

use App\Support\Website\WebsiteFullPageHtmlSanitizer;
use PHPUnit\Framework\TestCase;

class WebsiteFullPageHtmlSanitizerTest extends TestCase
{
    public function test_repeated_saves_preserve_document_language_text_and_static_icons(): void
    {
        $sanitizer = new WebsiteFullPageHtmlSanitizer;
        $html = '<!DOCTYPE html><html lang="en" dir="ltr"><head><meta charset="utf-8"><title>Owner gym</title></head><body class="bg-black"><h1>Let’s train — £30</h1><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 6h16"></path><circle cx="12" cy="12" r="4"></circle></svg></body></html>';

        for ($save = 0; $save < 3; $save++) {
            $html = $sanitizer->sanitize($html);
            $this->assertStringContainsString('lang="en"', $html);
            $this->assertStringContainsString('dir="ltr"', $html);
            $this->assertStringContainsString('<svg', $html);
            $this->assertMatchesRegularExpression('/viewbox="0 0 24 24"/i', $html);
            $this->assertStringContainsString('<path d="M4 6h16"', $html);
            $this->assertStringContainsString('Let’s train — £30', html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
    }

    public function test_static_svg_support_does_not_allow_active_or_embedded_content(): void
    {
        $html = (new WebsiteFullPageHtmlSanitizer)->sanitize('<svg onload="attack()"><script>attack()</script><foreignObject><div>unsafe embedded HTML</div></foreignObject><a href="javascript:attack()"><text>unsafe link</text></a><use href="https://evil.example/icon.svg#x"></use><animate attributeName="href" values="javascript:attack()"></animate><path d="M4 6h16" onclick="attack()" fill="url(https://evil.example/x)"></path></svg>');

        $this->assertStringContainsString('<path d="M4 6h16"', $html);
        foreach (['attack', 'foreign', 'unsafe', '<use', '<animate', 'evil.example'] as $unsafe) {
            $this->assertStringNotContainsString($unsafe, $html);
        }
    }

    public function test_editor_only_styles_are_not_published(): void
    {
        $html = (new WebsiteFullPageHtmlSanitizer)->sanitize('<!DOCTYPE html><html><head><style id="__fpe_styles__">img{display:block}p:hover{outline:1px dashed}</style><style>.owner{color:red}</style></head><body><p class="owner">Keep my edit</p></body></html>');

        $this->assertStringNotContainsString('__fpe_styles__', $html);
        $this->assertStringNotContainsString('dashed', $html);
        $this->assertStringContainsString('.owner{color:red}', $html);
        $this->assertStringContainsString('Keep my edit', $html);
    }
}
