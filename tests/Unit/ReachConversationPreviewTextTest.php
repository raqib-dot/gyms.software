<?php

namespace Tests\Unit;

use App\Support\ReachConversationPreviewText;
use PHPUnit\Framework\TestCase;

class ReachConversationPreviewTextTest extends TestCase
{
    public function test_preview_uses_clean_body_text_before_marketing_html(): void
    {
        $preview = ReachConversationPreviewText::fromBodies(
            'Advance your AWS expertise with Training & Certification resources.',
            '<style>#outlook a { padding:0; }</style><p>Ignored HTML</p>'
        );

        $this->assertSame('Advance your AWS expertise with Training & Certification resources.', $preview);
    }

    public function test_preview_strips_email_head_styles_comments_and_css_blocks(): void
    {
        $preview = ReachConversationPreviewText::fromBodies('', <<<HTML
            <html>
                <head>
                    <style>
                        #outlook a { padding:0; }
                        body { margin:0; padding:0; }
                    </style>
                </head>
                <body>
                    <!-- preview comment -->
                    <div style="display:none; max-height:0; overflow:hidden;">Hidden preheader copy</div>
                    <p>Advance your AWS expertise with Training &amp; Certification resources.</p>
                </body>
            </html>
            HTML);

        $this->assertSame('Advance your AWS expertise with Training & Certification resources.', $preview);
        $this->assertStringNotContainsString('#outlook', (string) $preview);
        $this->assertStringNotContainsString('padding:0', (string) $preview);
    }

    public function test_preview_is_limited_to_email_list_length(): void
    {
        $preview = ReachConversationPreviewText::clean(str_repeat('Helpful message copy ', 20));

        $this->assertLessThanOrEqual(130, mb_strlen((string) $preview));
    }
}
