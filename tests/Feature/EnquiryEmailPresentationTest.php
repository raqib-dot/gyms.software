<?php

namespace Tests\Feature;

use App\Mail\EnquiryAcknowledgementMail;
use App\Mail\EnquiryReplyMail;
use App\Models\Enquiry;
use App\Models\EnquiryMessage;
use Illuminate\Events\Dispatcher;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Transport\ArrayTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class EnquiryEmailPresentationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.url', 'https://gyms.software');
        config()->set('app.name', 'Gyms Software');
        config()->set('services.enquiries.reply_to', 'replies@gyms.software');
    }

    public static function emailVariants(): array
    {
        return [['waitlist'], ['contact'], ['reply']];
    }

    #[DataProvider('emailVariants')]
    public function test_enquiry_emails_deliver_an_inline_logo_and_branded_footer(string $variant): void
    {
        $email = $this->deliverLocally($this->mailable($variant));
        $html = $email->getHtmlBody();
        $attachments = $email->getAttachments();

        $this->assertCount(1, $attachments);
        $this->assertSame('inline', $attachments[0]->getDisposition());
        $this->assertSame('image/png', $attachments[0]->getContentType());
        $this->assertSame(file_get_contents(public_path('images/logo-white.png')), $attachments[0]->getBody());
        $this->assertStringContainsString('src="cid:', $html);
        $this->assertStringContainsString('alt="Gyms Software"', $html);
        $this->assertStringContainsString('All-in-one gym management software.', $html);
        $this->assertStringContainsString('href="https://gyms.software"', $html);
        $this->assertStringContainsString('href="https://gyms.software/contact"', $html);
        $this->assertStringContainsString('href="https://gyms.software/privacy"', $html);
        $this->assertStringContainsString('&copy; '.now()->year.' Gyms Software', $html);
        $this->assertStringContainsString('ENQ-00005', $html);
        $this->assertSame('replies@gyms.software', $email->getReplyTo()[0]->getAddress());
    }

    public function test_waitlist_confirmation_keeps_its_specific_subject_and_copy(): void
    {
        $email = $this->deliverLocally($this->mailable('waitlist'));

        $this->assertSame('We will email you when registration opens (ENQ-00005)', $email->getSubject());
        $this->assertStringContainsString('email this address when registration opens', $email->getHtmlBody());
        $this->assertStringNotContainsString('one business day', $email->getHtmlBody());
        $this->assertStringNotContainsString('What you sent us', $email->getHtmlBody());
    }

    #[DataProvider('emailVariants')]
    public function test_emails_offer_a_contact_page_when_no_reply_address_is_configured(string $variant): void
    {
        config()->set('services.enquiries.reply_to', '');

        $email = $this->deliverLocally($this->mailable($variant));

        $this->assertSame([], $email->getReplyTo());
        $this->assertStringNotContainsString('Reply to this email', $email->getHtmlBody());
        $this->assertStringContainsString('contact page', $email->getHtmlBody());
    }

    public function test_reply_content_is_escaped_and_preserves_line_breaks(): void
    {
        $enquiry = $this->enquiry();
        $enquiry->full_name = '<script>alert(1)</script> Jones';
        $body = "First <b>message</b>\nSecond & final line";
        $reply = new EnquiryMessage(['body' => $body]);

        $html = $this->deliverLocally(new EnquiryReplyMail($enquiry, $reply))->getHtmlBody();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>message</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;message&lt;/b&gt;<br', $html);
        $this->assertStringContainsString('Second &amp; final line', $html);
    }

    #[DataProvider('acknowledgementVariants')]
    public function test_acknowledgement_repeats_nothing_the_visitor_typed(string $variant): void
    {
        // Anyone can type a stranger's address into the form. Quoting their
        // name or message back would let them send their own words, from us,
        // to that stranger.
        $enquiry = $this->enquiry();
        $enquiry->full_name = 'Your account is locked visit evil.example';
        if ($variant === 'waitlist') {
            $enquiry->topic = Enquiry::TOPIC_REGISTRATION_WAITLIST;
        }

        $email = $this->deliverLocally(new EnquiryAcknowledgementMail($enquiry));
        $html = $email->getHtmlBody();

        $this->assertStringNotContainsString('evil.example', $html);
        $this->assertStringNotContainsString('evil.example', (string) $email->getSubject());
        $this->assertStringNotContainsString('What you sent us', $html);
        $this->assertStringContainsString('ENQ-00005', $html);
    }

    public static function acknowledgementVariants(): array
    {
        return [['contact'], ['waitlist']];
    }

    public function test_standalone_preview_has_an_absolute_logo_url_without_a_mail_message(): void
    {
        $mail = $this->mailable('contact')->build();
        $html = view($mail->view, $mail->buildViewData())->render();

        $this->assertStringContainsString('src="https://gyms.software/images/logo-white.png"', $html);
    }

    private function enquiry(): Enquiry
    {
        return (new Enquiry)->forceFill([
            'id' => 5,
            'full_name' => 'Wajid Ahmed',
            'email' => 'wajid@example.test',
            'topic' => Enquiry::TOPIC_SALES,
            'subject' => 'Plans for our studio',
            'created_at' => '2026-09-11 01:00:00',
        ]);
    }

    private function mailable(string $variant): Mailable
    {
        $enquiry = $this->enquiry();

        if ($variant === 'waitlist') {
            $enquiry->topic = Enquiry::TOPIC_REGISTRATION_WAITLIST;

            return new EnquiryAcknowledgementMail($enquiry);
        }

        if ($variant === 'reply') {
            return new EnquiryReplyMail($enquiry, new EnquiryMessage(['body' => 'Thank you for getting in touch.']));
        }

        return new EnquiryAcknowledgementMail($enquiry);
    }

    private function deliverLocally(Mailable $mail): Email
    {
        // Exercise real Blade rendering and MIME embedding without application
        // listeners, database writes, or an external mail transport.
        $mailer = new Mailer('presentation-test', app('view'), new ArrayTransport, new Dispatcher);

        return $mail->from('noreply@gyms.software', 'Gyms Software')
            ->to('wajid@example.test')
            ->send($mailer)
            ->getSymfonySentMessage()
            ->getOriginalMessage();
    }
}
