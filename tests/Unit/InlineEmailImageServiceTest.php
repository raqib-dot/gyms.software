<?php

namespace Tests\Unit;

use App\Services\InlineEmailImageService;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class InlineEmailImageServiceTest extends TestCase
{
    public static function quotedImageAttributes(): array
    {
        return [
            'double-quoted source' => ['"', 'img', 'src'],
            'single-quoted source' => ["'", 'img', 'src'],
            'double-quoted background' => ['"', 'table', 'background'],
            'single-quoted background' => ["'", 'table', 'background'],
        ];
    }

    #[DataProvider('quotedImageAttributes')]
    public function test_embedded_images_preserve_quoted_attributes_and_are_related_mime_parts(string $quote, string $tag, string $attribute): void
    {
        config()->set('app.url', 'https://gyms.software');
        $html = '<'.$tag.' '.$attribute.'='.$quote.'https://gyms.software/images/logo-white.png'.$quote.' width="108">';
        $email = (new Email)->from('sender@example.test')->to('recipient@example.test')
            ->subject('Inline image')->html($html);

        app(InlineEmailImageService::class)->embedHostedImages($email);

        $document = new \DOMDocument;
        @$document->loadHTML($email->getHtmlBody());
        $element = $document->getElementsByTagName($tag)->item(0);
        $this->assertSame('cid:'.$email->getAttachments()[0]->getContentId(), $element->getAttribute($attribute));
        $this->assertSame('108', $element->getAttribute('width'));
        $this->assertStringContainsString($attribute.'='.$quote.'cid:'.$email->getAttachments()[0]->getContentId().$quote, $email->getHtmlBody());
        $this->assertSame('related', $email->getBody()->getMediaSubtype());
    }

    public function test_it_embeds_bundled_platform_images_inside_email_html(): void
    {
        $service = app(InlineEmailImageService::class);
        $imageUrl = rtrim((string) config('app.url', 'http://localhost'), '/') . '/images/logo-black.png';

        $email = (new Email())->html(
            '<html><body><img src="' . $imageUrl . '" alt="Platform logo"></body></html>'
        );

        $service->embedHostedImages($email);

        $attachments = $email->getAttachments();
        $this->assertCount(1, $attachments);
        $this->assertTrue($attachments[0]->hasContentId());
        $this->assertSame('image/png', $attachments[0]->getContentType());
        $this->assertStringContainsString('cid:' . $attachments[0]->getContentId(), (string) $email->getHtmlBody());
        $this->assertStringNotContainsString($imageUrl, (string) $email->getHtmlBody());
    }

    public function test_it_embeds_storage_images_and_reuses_one_inline_attachment_for_duplicates(): void
    {
        $service = app(InlineEmailImageService::class);
        $logoPath = public_path('storage/email-assets/gym-logo.png');

        if (!is_dir(dirname($logoPath))) {
            mkdir(dirname($logoPath), 0777, true);
        }

        file_put_contents($logoPath, 'fake-image-content');

        $logoUrl = rtrim((string) config('app.url', 'http://localhost'), '/') . '/storage/email-assets/gym-logo.png';
        $email = (new Email())->html(
            '<html><body><img src="' . e($logoUrl) . '" alt="Gym logo"><img src="' . e($logoUrl) . '" alt="Gym logo repeat"></body></html>'
        );

        $service->embedHostedImages($email);

        $attachments = $email->getAttachments();
        $this->assertCount(1, $attachments);
        $this->assertTrue($attachments[0]->hasContentId());
        $this->assertSame('image/png', $attachments[0]->getContentType());
        $this->assertSame(2, substr_count((string) $email->getHtmlBody(), 'cid:' . $attachments[0]->getContentId()));
        $this->assertStringNotContainsString($logoUrl, (string) $email->getHtmlBody());

        @unlink($logoPath);
    }
}
