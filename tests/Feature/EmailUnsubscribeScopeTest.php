<?php

namespace Tests\Feature;

use App\Mail\ReachAutomationMail;
use App\Mail\ReachCampaignMail;
use App\Models\EmailSuppression;
use App\Services\EmailRecipientComplianceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * An unsubscribe link in a campaign email opts the address out of campaign
 * (bulk) mail. It must not stop the password resets, sign-in codes and
 * receipts the person still needs to use their account.
 */
class EmailUnsubscribeScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'array');
        config()->set('mail.from.address', 'no-reply@gyms.software');
        config()->set('mail.from.name', 'Gyms Software');
        app(MailManager::class)->forgetMailers();
    }

    private function unsubscribe(string $email): void
    {
        $url = URL::temporarySignedRoute('email.unsubscribe', now()->addHour(), [
            'email' => $email,
            'scope' => 'gym',
            'campaign' => 'campaign-uuid',
        ]);

        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertNoContent();
    }

    private function sentCount(): int
    {
        return app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages()->count();
    }

    #[Test]
    public function account_email_still_reaches_someone_who_unsubscribed_from_a_campaign(): void
    {
        $this->unsubscribe('member@example.com');

        Mail::raw('Use this link to reset your password.', function ($message): void {
            $message->to('member@example.com')->subject('Reset your password');
        });

        $this->assertSame(1, $this->sentCount());
    }

    #[Test]
    public function campaign_email_is_still_blocked_after_unsubscribing(): void
    {
        $this->unsubscribe('member@example.com');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('member@example.com');

        Mail::to('member@example.com')->send(new ReachCampaignMail(
            subjectLine: 'Spring offer',
            htmlContent: '<p>Half price PT.</p>',
            unsubscribeUrl: 'https://example.test/unsubscribe',
        ));
    }

    #[Test]
    public function reach_automation_email_is_still_blocked_after_unsubscribing(): void
    {
        $this->unsubscribe('member@example.com');

        $this->expectException(TransportException::class);

        Mail::to('member@example.com')->send(new ReachAutomationMail('We miss you', '<p>Come back</p>'));
    }

    #[Test]
    public function a_hard_bounce_still_blocks_every_email(): void
    {
        app(EmailRecipientComplianceService::class)
            ->suppress('bounced@example.com', EmailSuppression::REASON_BOUNCE, 'test');

        $this->expectException(TransportException::class);

        Mail::raw('Use this link to reset your password.', function ($message): void {
            $message->to('bounced@example.com')->subject('Reset your password');
        });
    }

    #[Test]
    public function unsubscribing_does_not_downgrade_an_earlier_complaint(): void
    {
        app(EmailRecipientComplianceService::class)
            ->suppress('complained@example.com', EmailSuppression::REASON_COMPLAINT, 'test');

        $this->unsubscribe('complained@example.com');

        $this->assertDatabaseHas('email_suppressions', [
            'email' => 'complained@example.com',
            'reason' => EmailSuppression::REASON_COMPLAINT,
        ]);

        $this->expectException(TransportException::class);

        Mail::raw('Account update.', function ($message): void {
            $message->to('complained@example.com')->subject('Account update');
        });
    }

    #[Test]
    public function the_unsubscribe_page_says_what_stops_and_what_still_arrives(): void
    {
        $url = URL::temporarySignedRoute('email.unsubscribe', now()->addHour(), [
            'email' => 'member@example.com',
        ]);

        // The page that asks and the page shown afterwards both say it.
        foreach ([$this->get($url), $this->post($url, ['confirm' => '1'])] as $page) {
            $page
                ->assertOk()
                ->assertSee('marketing emails')
                // The block is per address, so every gym's Reach email stops.
                ->assertSee('every gym that uses Gyms Software')
                // Reach automation emails are blocked too (see the test above).
                ->assertSee('welcome, renewal and membership-ending emails')
                ->assertSee('receipts, password resets and sign-in codes')
                // It no longer claims all "emails about your account" still arrive.
                ->assertDontSee('emails about your account');
        }
    }
}
