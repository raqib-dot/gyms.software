<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AdminReachTemplateController;
use App\Mail\ReachCampaignMail;
use App\Services\InlineEmailImageService;
use App\Services\ReachEmailPersonalization;
use App\Services\ReachEmailTemplateLibrary;
use Illuminate\Events\Dispatcher;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Transport\ArrayTransport;
use Tests\TestCase;
use ZBateson\MailMimeParser\MailMimeParser;

class GymInvitationEmailPresentationTest extends TestCase
{
    public function test_invitation_delivers_the_platform_logo_and_preserves_personalised_links(): void
    {
        config()->set('app.url', 'https://gyms.software');
        $inviteUrl = 'https://gyms.software/register/invite/test-token';
        $unsubscribeUrl = 'https://gyms.software/email/unsubscribe?email=owner%40example.test&signature=test';
        $html = ReachEmailPersonalization::renderHtml(ReachEmailTemplateLibrary::gymInvitationTemplate()['html'], [
            ...AdminReachTemplateController::buildPreviewTokens(),
            'owner_full_name' => 'Jamie <Rivers>',
            'gym_name' => 'Iron & Oak',
            'platform_name' => 'Gyms Software',
            'invite_email' => 'owner@example.test',
            'invite_expires_at' => 'October 16, 2026',
            'invite_url' => $inviteUrl,
            'year' => '2026',
        ]);

        $events = new Dispatcher;
        $events->listen(MessageSending::class, function (MessageSending $event): void {
            app(InlineEmailImageService::class)->embedHostedImages($event->message);
        });
        $mailer = new Mailer('invitation-test', app('view'), new ArrayTransport, $events);
        $mailer->alwaysFrom('hello@gyms.software', 'Gyms Software');
        $sent = $mailer->send((new ReachCampaignMail('Your invitation', $html, $unsubscribeUrl))->to('owner@example.test'));
        $email = $sent->getSymfonySentMessage()->getOriginalMessage();

        // Inspect the actual MIME handed to the transport, not just the pre-send HTML.
        $parsed = (new MailMimeParser)->parse($sent->getSymfonySentMessage()->toString(), false);
        $this->assertSame('multipart/related', $parsed->getContentType());
        $document = new \DOMDocument;
        @$document->loadHTML($parsed->getHtmlContent());
        $images = $document->getElementsByTagName('img');
        $this->assertCount(2, $images);
        $inlineIds = [];
        foreach ($parsed->getAllAttachmentParts() as $part) {
            $this->assertSame('inline', $part->getContentDisposition());
            $inlineIds[] = 'cid:'.$part->getContentId();
        }
        $this->assertCount(2, $inlineIds);
        foreach ($images as $image) {
            $this->assertContains($image->getAttribute('src'), $inlineIds);
            $this->assertSame('Gyms Software', $image->getAttribute('alt'));
        }

        $this->assertStringContainsString('alt="Gyms Software"', $email->getHtmlBody());
        $this->assertStringContainsString('src="cid:', $email->getHtmlBody());
        $this->assertCount(2, $email->getAttachments());
        $this->assertSame(file_get_contents(public_path('images/logo-white.png')), $email->getAttachments()[0]->getBody());
        $this->assertSame(file_get_contents(public_path('images/logo-black.png')), $email->getAttachments()[1]->getBody());
        $this->assertSame('inline', $email->getAttachments()[0]->getDisposition());
        $this->assertSame('inline', $email->getAttachments()[1]->getDisposition());
        $this->assertStringContainsString('Jamie &lt;Rivers&gt;', $email->getHtmlBody());
        $this->assertStringContainsString('Iron &amp; Oak', $email->getHtmlBody());
        $this->assertStringNotContainsString('{{', $email->getHtmlBody());
        $this->assertSame(2, substr_count($email->getHtmlBody(), 'href="'.$inviteUrl.'"'));
        $this->assertStringContainsString('October 16, 2026', $email->getHtmlBody());
        $this->assertStringContainsString(htmlspecialchars($unsubscribeUrl, ENT_QUOTES), $email->getHtmlBody());
        $this->assertSame('<'.$unsubscribeUrl.'>', $email->getHeaders()->get('List-Unsubscribe')->getBodyAsString());
    }
}
