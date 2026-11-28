<?php

namespace Tests\Feature;

use App\Mail\KioskRegistrationOtpMail;
use App\Mail\ReachCampaignMail;
use App\Models\EmailLog;
use App\Models\EmailSuppression;
use App\Models\Gym;
use App\Models\User;
use App\Services\AdminReachAudienceResolver;
use App\Services\ReachAudienceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class EmailRecipientComplianceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function outbound_mail_is_blocked_for_a_previously_bounced_recipient(): void
    {
        $this->configureArrayMailer();

        EmailLog::query()->create([
            'recipient_email' => 'bounced@example.com',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'subject' => 'Previous delivery failure',
            'status' => EmailLog::STATUS_BOUNCED,
            'sent_at' => now()->subMinute(),
        ]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('bounced@example.com');

        Mail::raw('This should not leave the platform.', function ($message): void {
            $message->to('bounced@example.com')->subject('Account update');
        });
    }

    #[Test]
    public function normal_outbound_mail_is_blocked_for_known_unverified_users(): void
    {
        $this->configureArrayMailer();

        User::factory()->unverified()->create([
            'email' => 'unverified.member@example.com',
        ]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('unverified.member@example.com');

        Mail::raw('Normal account update.', function ($message): void {
            $message->to('unverified.member@example.com')->subject('Membership update');
        });
    }

    #[Test]
    public function verification_code_mail_can_still_be_sent_to_an_unverified_user(): void
    {
        $this->configureArrayMailer();

        $gym = Gym::factory()->create();
        User::factory()->unverified()->create([
            'gym_id' => $gym->id,
            'email' => 'pending.member@example.com',
        ]);

        Mail::to('pending.member@example.com')->send(new KioskRegistrationOtpMail(
            gym: $gym,
            otpCode: '123456',
            expiresInMinutes: 10,
        ));

        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'pending.member@example.com',
            'email_type' => EmailLog::TYPE_OTP,
            'status' => EmailLog::STATUS_SENT,
        ]);
    }

    #[Test]
    public function admin_mail_relay_rejects_payload_when_all_recipients_are_suppressed(): void
    {
        $this->configureArrayMailer();
        config()->set('mail.mailers.cluster_relay.admin_mailer', 'array');

        EmailLog::query()->create([
            'recipient_email' => 'relay-bounced@example.com',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'subject' => 'Previous relay delivery failure',
            'status' => EmailLog::STATUS_BOUNCED,
            'sent_at' => now()->subMinute(),
        ]);

        $response = $this->withoutMiddleware(\App\Http\Middleware\ValidateInternalApiRequest::class)
            ->postJson('/api/internal/mail/relay', [
                'envelope' => [
                    'sender' => 'no-reply@gyms.software',
                    'recipients' => ['relay-bounced@example.com'],
                ],
                'message' => [
                    'subject' => 'Cluster relay blocked',
                    'from' => [['email' => 'no-reply@gyms.software', 'name' => null]],
                    'to' => [['email' => 'relay-bounced@example.com', 'name' => null]],
                    'text_body' => 'This relay should be blocked before send.',
                ],
            ]);

        $response->assertStatus(422);
        $response->assertJson([
            'success' => false,
        ]);
        $response->assertJsonPath('blocked_recipients.0.email', 'relay-bounced@example.com');

        $arrayTransport = app(MailManager::class)->mailer('array')->getSymfonyTransport();
        $this->assertCount(0, $arrayTransport->messages());
    }

    #[Test]
    public function signed_unsubscribe_link_suppresses_future_email_to_that_recipient(): void
    {
        $this->configureArrayMailer();

        $url = URL::temporarySignedRoute('email.unsubscribe', now()->addHour(), [
            'email' => 'member@example.com',
            'scope' => 'gym',
            'campaign' => 'campaign-uuid',
        ]);

        // Opening the link only asks. The button on that page posts back to
        // the same signed link, and that is what unsubscribes.
        $page = $this->get($url)->assertOk();

        $this->assertSame(1, preg_match('/<form method="post" action="([^"]+)"/', $page->getContent(), $form));

        $this->post(html_entity_decode($form[1]), ['confirm' => '1'])
            ->assertOk()
            ->assertSee('You have been unsubscribed');

        $this->assertDatabaseHas('email_suppressions', [
            'email' => 'member@example.com',
            'reason' => EmailSuppression::REASON_UNSUBSCRIBE,
            'source' => 'unsubscribe_link',
        ]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('member@example.com');

        // An unsubscribe stops campaign mail; account email still goes out
        // (covered in EmailUnsubscribeScopeTest).
        Mail::to('member@example.com')->send(new ReachCampaignMail(
            subjectLine: 'Campaign follow-up',
            htmlContent: '<p>This recipient opted out.</p>',
            unsubscribeUrl: $url,
        ));
    }

    #[Test]
    public function opening_the_unsubscribe_link_does_not_unsubscribe_the_address(): void
    {
        // Mail filters fetch every link in an email before the person sees
        // it. That fetch must not opt the address out of anything.
        $url = URL::temporarySignedRoute('email.unsubscribe', now()->addHour(), [
            'email' => 'scanned@example.com',
            'scope' => 'gym',
            'campaign' => 'campaign-uuid',
        ]);

        $this->get($url)
            ->assertOk()
            ->assertSee('scanned@example.com')
            ->assertDontSee('You have been unsubscribed');

        $this->assertDatabaseMissing('email_suppressions', [
            'email' => 'scanned@example.com',
        ]);
    }

    #[Test]
    public function one_click_unsubscribe_post_suppresses_without_csrf_token(): void
    {
        $this->configureArrayMailer();

        $url = URL::temporarySignedRoute('email.unsubscribe', now()->addHour(), [
            'email' => 'one-click@example.com',
            'scope' => 'platform',
        ]);

        $this->post($url, [
            'List-Unsubscribe' => 'One-Click',
        ])->assertNoContent();

        $this->assertDatabaseHas('email_suppressions', [
            'email' => 'one-click@example.com',
            'reason' => EmailSuppression::REASON_UNSUBSCRIBE,
            'source' => 'unsubscribe_link',
        ]);
    }

    #[Test]
    public function reach_campaign_mail_includes_visible_and_header_unsubscribe_links(): void
    {
        $this->configureArrayMailer();

        $unsubscribeUrl = URL::temporarySignedRoute('email.unsubscribe', now()->addHour(), [
            'email' => 'campaign-recipient@example.com',
        ]);

        Mail::to('campaign-recipient@example.com')->send(new ReachCampaignMail(
            subjectLine: 'Gym update',
            htmlContent: '<p>Latest member update.</p>',
            unsubscribeUrl: $unsubscribeUrl,
        ));

        $sent = app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages()->first();
        $message = $sent->getOriginalMessage();

        $this->assertInstanceOf(Email::class, $message);
        $this->assertStringContainsString(e($unsubscribeUrl), $message->getHtmlBody());
        $this->assertStringContainsString($unsubscribeUrl, $message->getHeaders()->get('List-Unsubscribe')->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $message->getHeaders()->get('List-Unsubscribe-Post')->getBodyAsString());
    }

    #[Test]
    public function reach_member_audiences_exclude_unverified_email_addresses_before_queueing(): void
    {
        $gym = Gym::factory()->create();
        app()->instance('current_gym', $gym);

        User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'verified-member@example.com',
            'email_verified_at' => now(),
        ]);

        User::factory()->member()->unverified()->create([
            'gym_id' => $gym->id,
            'email' => 'unverified-member@example.com',
        ]);

        $emails = [];
        app(ReachAudienceResolver::class)->chunkMembers('all_members', function ($users) use (&$emails): void {
            $emails = array_merge($emails, $users->pluck('email')->all());
        });

        $this->assertContains('verified-member@example.com', $emails);
        $this->assertNotContains('unverified-member@example.com', $emails);
    }

    #[Test]
    public function admin_reach_audiences_exclude_unverified_owner_email_addresses_before_queueing(): void
    {
        $gym = Gym::factory()->create();

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'verified-owner@example.com',
            'email_verified_at' => now(),
            'approved_at' => now(),
        ]);

        User::factory()->gymOwner()->unverified()->create([
            'gym_id' => $gym->id,
            'email' => 'unverified-owner@example.com',
            'approved_at' => now(),
        ]);

        $emails = [];
        app(AdminReachAudienceResolver::class)->chunkGymOwners('all_gym_owners', function ($users) use (&$emails): void {
            $emails = array_merge($emails, $users->pluck('email')->all());
        });

        $this->assertContains('verified-owner@example.com', $emails);
        $this->assertNotContains('unverified-owner@example.com', $emails);
    }

    private function configureArrayMailer(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'array');
        config()->set('mail.from.address', 'no-reply@gyms.software');
        config()->set('mail.from.name', 'Gyms Software');
        app(MailManager::class)->forgetMailers();
    }
}
