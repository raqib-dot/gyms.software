<?php

namespace Tests\Feature;

use App\Contracts\ForcesPlatformMailSender;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Contracts\Mail\Factory;
use Illuminate\Events\Dispatcher;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class NotificationEmailPresentationTest extends TestCase
{
    private ?MailChannel $channel = null;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('app.url', 'https://gyms.software');
        config()->set('app.name', 'Gyms Software');
        Storage::fake('local');
    }

    public function test_gym_notification_has_current_design_logo_content_and_plaintext(): void
    {
        $gym = $this->gym();
        $email = $this->deliver(new PresentationGymNotice($gym), $this->member($gym));
        $html = $email->getHtmlBody();

        $this->assertStringContainsString('class="email-shell"', $html);
        $this->assertStringContainsString('bgcolor="#10233f"', $html);
        $this->assertStringContainsString('alt="Flex Fitness Gym"', $html);
        $this->assertStringContainsString('src="cid:', $html);
        $this->assertStringContainsString('href="https://flex.example.test/"', $html);
        $this->assertStringContainsString('£5.00', $html);
        $this->assertStringContainsString('RCP-0004', $html);
        $this->assertStringContainsString('href="https://flex.example.test/member/billing/payments/29/receipt"', $html);
        $this->assertStringContainsString('<strong>Paid</strong>', $html);
        $this->assertStringContainsString('href="https://flex.example.test/help"', $html);
        $this->assertStringNotContainsString('All-in-one gym management software.', $html);
        $this->assertStringContainsString('£5.00', $email->getTextBody());
        $this->assertStringContainsString('RCP-0004', $email->getTextBody());
        $this->assertStringNotContainsString('cid:', $email->getTextBody());
        $attachments = $email->getAttachments();
        $this->assertCount(2, $attachments);
        $this->assertSame('inline', $attachments[0]->getDisposition());
        $this->assertSame(file_get_contents(public_path('images/logo-blue.png')), $attachments[0]->getBody());
        $this->assertSame('receipt.pdf', $attachments[1]->getFilename());
        $this->assertSame('%PDF-receipt', $attachments[1]->getBody());
    }

    public function test_platform_mail_to_a_gym_owner_keeps_platform_branding(): void
    {
        $gym = $this->gym();
        app()->instance('current_gym_model', $gym);
        $email = $this->deliver(new PresentationPlatformNotice($gym), $this->member($gym));
        $html = $email->getHtmlBody();

        $this->assertStringContainsString('class="email-shell"', $html);
        $this->assertStringContainsString('alt="Gyms Software"', $html);
        $this->assertStringContainsString('href="https://gyms.software"', $html);
        $this->assertStringNotContainsString('alt="Flex Fitness Gym"', $html);
        $this->assertSame(file_get_contents(public_path('images/logo-white.png')), $email->getAttachments()[0]->getBody());
    }

    public function test_logo_is_chosen_from_the_message_gym_not_ambient_tenant_or_recipient(): void
    {
        $gym = $this->gym();
        $other = (new Gym)->forceFill(['id' => 8, 'name' => 'Other Gym', 'slug' => 'other']);
        app()->instance('current_gym_model', $other);

        $html = $this->deliver(new PresentationGymNotice($gym), $this->member($other))->getHtmlBody();

        $this->assertStringContainsString('alt="Flex Fitness Gym"', $html);
        $this->assertStringNotContainsString('Other Gym', $html);
    }

    public function test_recipient_gym_brands_notifications_without_a_gym_on_the_notification(): void
    {
        $gym = $this->gym();
        $email = $this->deliver(new PresentationGymNotice(null), $this->member($gym));

        $this->assertStringContainsString('alt="Flex Fitness Gym"', $email->getHtmlBody());
    }

    public function test_gym_without_logo_uses_its_name_without_a_platform_logo(): void
    {
        $gym = $this->gym();
        $gym->logo_path = null;
        $email = $this->deliver(new PresentationGymNotice($gym), $this->member($gym));

        $this->assertStringContainsString('Flex Fitness Gym</span>', $email->getHtmlBody());
        $this->assertStringNotContainsString('<img', $email->getHtmlBody());
        $this->assertCount(1, $email->getAttachments());
    }

    public function test_light_gym_logo_is_preferred_on_the_dark_header(): void
    {
        $gym = $this->gym();
        $gym->logo_light_path = 'gyms/7/logo-light.png';
        Storage::disk('local')->put($gym->logo_light_path, file_get_contents(public_path('images/logo-white.png')));
        $email = $this->deliver(new PresentationGymNotice($gym), $this->member($gym));

        $this->assertSame(file_get_contents(public_path('images/logo-white.png')), $email->getAttachments()[0]->getBody());
    }

    public function test_one_mail_channel_does_not_reuse_the_previous_gym_branding(): void
    {
        $gym = $this->gym();
        $this->deliver(new PresentationGymNotice($gym), $this->member($gym));
        $other = (new Gym)->forceFill(['id' => 8, 'name' => 'Other Gym', 'slug' => 'other']);
        $email = $this->deliver(new PresentationGymNotice($other), $this->member($other));

        $this->assertStringContainsString('Other Gym</span>', $email->getHtmlBody());
        $this->assertStringNotContainsString('Flex Fitness Gym', $email->getHtmlBody());
    }

    public function test_notification_heading_and_lines_escape_untrusted_text(): void
    {
        $gym = $this->gym();
        $notice = new class($gym) extends PresentationGymNotice
        {
            public function toMail(object $notifiable): MailMessage
            {
                return parent::toMail($notifiable)
                    ->subject('Receipt from <b>My Gym</b> & Co')
                    ->line('<script>alert(1)</script>');
            }
        };
        $html = $this->deliver($notice, $this->member($gym))->getHtmlBody();

        $this->assertStringContainsString('Receipt from &lt;b&gt;My Gym&lt;/b&gt; &amp; Co', $html);
        $this->assertStringNotContainsString('<b>My Gym</b>', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function test_real_platform_billing_notice_uses_the_platform_logo(): void
    {
        $gym = $this->gym();
        $failure = new \App\Models\StripePaymentFailure([
            'gym_id' => $gym->id,
            'currency' => 'EUR',
            'amount_due_minor' => 2500,
            'failure_message' => 'Your card was declined.',
        ]);
        $email = $this->deliver(new \App\Notifications\PlatformBillingFailedNotification($failure), $this->member($gym));

        $this->assertStringContainsString('alt="Gyms Software"', $email->getHtmlBody());
        $this->assertStringContainsString('€25.00', $email->getHtmlBody());
        $this->assertStringContainsString('Your card was declined.', $email->getHtmlBody());
        $this->assertStringNotContainsString('Flex Fitness Gym', $email->getHtmlBody());
    }

    public function test_plaintext_preserves_punctuation_and_literal_angle_brackets(): void
    {
        $gym = $this->gym();
        $notice = new class($gym) extends PresentationGymNotice
        {
            public function toMail(object $notifiable): MailMessage
            {
                return parent::toMail($notifiable)
                    ->subject("Sam's receipt from Iron & Oak")
                    ->greeting("Hello O'Connor,")
                    ->line('Reference: ABC <123>')
                    ->line(new \Illuminate\Support\HtmlString('<strong>Paid &amp; received</strong>'))
                    ->action('View & download', 'https://flex.example.test/receipt?id=1&download=1')
                    ->salutation('Iron & Oak');
            }
        };
        $text = $this->deliver($notice, $this->member($gym))->getTextBody();

        $this->assertStringContainsString("Sam's receipt from Iron & Oak", $text);
        $this->assertStringContainsString("Hello O'Connor,", $text);
        $this->assertStringContainsString('Reference: ABC <123>', $text);
        $this->assertStringContainsString('Paid & received', $text);
        $this->assertStringContainsString('View & download: https://flex.example.test/receipt?id=1&download=1', $text);
        $this->assertStringNotContainsString('&amp;', $text);
        $this->assertStringNotContainsString('<strong>', $text);
    }

    private function gym(): Gym
    {
        $gym = (new Gym)->forceFill([
            'id' => 7,
            'name' => 'Flex Fitness Gym',
            'slug' => 'flex',
            'custom_domain' => 'flex.example.test',
            'custom_domain_live_host' => 'flex.example.test',
            'logo_path' => 'gyms/7/logo.png',
        ]);
        Storage::disk('local')->put($gym->logo_path, file_get_contents(public_path('images/logo-blue.png')));

        return $gym;
    }

    private function member(Gym $gym): User
    {
        return (new User)->forceFill(['email' => 'member@example.test', 'first_name' => 'Raqib', 'gym_id' => $gym->id])
            ->setRelation('gym', $gym);
    }

    private function deliver(Notification $notification, User $member): Email
    {
        $mailer = new Mailer('presentation-test', app('view'), new ArrayTransport, new Dispatcher);
        $mailer->alwaysFrom('noreply@gyms.software', 'Gyms Software');
        $factory = Mockery::mock(Factory::class);
        $factory->shouldReceive('mailer')->andReturn($mailer);
        $this->app->instance(Factory::class, $factory);

        $this->channel ??= app(MailChannel::class);

        return $this->channel->send($member, $notification)->getSymfonySentMessage()->getOriginalMessage();
    }
}

class PresentationGymNotice extends Notification
{
    public function __construct(protected ?Gym $gym) {}

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your receipt')
            ->greeting('Hello Raqib,')
            ->line('Thank you. We have received your payment of £5.00.')
            ->line('Receipt: RCP-0004')
            ->line('**Paid** by card. [Help](https://flex.example.test/help)')
            ->action('View your receipt', 'https://flex.example.test/member/billing/payments/29/receipt')
            ->attachData('%PDF-receipt', 'receipt.pdf', ['mime' => 'application/pdf']);
    }
}

class PresentationPlatformNotice extends PresentationGymNotice implements ForcesPlatformMailSender {}
