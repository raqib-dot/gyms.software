<?php

namespace Tests\Feature;

use App\Jobs\SendReachEmailCampaignRecipientJob;
use App\Models\EmailSuppression;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ReachConversation;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailCampaignRecipient;
use App\Models\Setting;
use App\Models\User;
use App\Services\DnsRecordInspector;
use App\Services\EmailNotificationSettingsService;
use App\Services\EmailRecipientComplianceService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * One Reach campaign email to one recipient: who it says it is from, and
 * what happens when the mail server fails.
 */
class ReachCampaignRecipientSendTest extends TestCase
{
    use RefreshDatabase;

    private ?AbstractTransport $transport = null;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('mail.from.address', 'platform@gyms.software');
        config()->set('mail.from.name', 'Gyms Software');
    }

    protected function tearDown(): void
    {
        TenantContext::clearCurrentGym();

        parent::tearDown();
    }

    /**
     * A mail server that fails the first $failures sends, then works.
     */
    private function useFlakyMailServer(int $failures): void
    {
        $this->transport = new class($failures) extends AbstractTransport
        {
            /** @var array<int, Email> */
            public array $sent = [];

            public function __construct(public int $failuresLeft)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                if ($this->failuresLeft > 0) {
                    $this->failuresLeft--;

                    throw new TransportException('Connection to the mail server timed out.');
                }

                $this->sent[] = $message->getOriginalMessage();
            }

            public function __toString(): string
            {
                return 'flaky';
            }
        };

        $transport = $this->transport;
        Mail::extend('flaky', fn () => $transport);
        config()->set('mail.mailers.flaky', ['transport' => 'flaky']);
        config()->set('mail.default', 'flaky');
        app(MailManager::class)->forgetMailers();
    }

    /**
     * A gym owner whose gym has its own mailbox and public email address.
     */
    private function owner(): User
    {
        $gym = Gym::factory()->create([
            'name' => 'Owner Gym',
            'email' => 'frontdesk@ownergym.test',
            'settings' => [
                'mail' => [
                    'managed_sender' => [
                        'status' => 'provisioned',
                        'address' => 'ownergym@gyms.software',
                    ],
                ],
            ],
        ]);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner@ownergym.test',
            'email_verified_at' => now(),
        ]);
    }

    /**
     * @return array{0: ReachEmailCampaign, 1: ReachEmailCampaignRecipient}
     */
    private function platformCampaignTo(User $owner, bool $repliesEnabled = false): array
    {
        $campaign = ReachEmailCampaign::query()->withoutGlobalScope('gym')->create([
            'gym_id' => null,
            'name' => 'Platform news',
            'segment_key' => 'all_gym_owners',
            'subject' => 'Platform news',
            'html' => '<p>New reports are live.</p>',
            'is_marketing' => false,
            'replies_enabled' => $repliesEnabled,
            'status' => 'queued',
            'queued_at' => now(),
        ]);

        $recipient = ReachEmailCampaignRecipient::query()->withoutGlobalScope('gym')->create([
            'gym_id' => null,
            'reach_email_campaign_id' => $campaign->id,
            'user_id' => $owner->id,
            'email' => $owner->email,
            'status' => 'pending',
        ]);

        return [$campaign, $recipient];
    }

    private function freshCampaign(ReachEmailCampaign $campaign): ReachEmailCampaign
    {
        return ReachEmailCampaign::query()->withoutGlobalScopes()->findOrFail($campaign->id);
    }

    private function freshRecipient(ReachEmailCampaignRecipient $recipient): ReachEmailCampaignRecipient
    {
        return ReachEmailCampaignRecipient::query()->withoutGlobalScopes()->findOrFail($recipient->id);
    }

    #[Test]
    public function a_platform_campaign_to_an_owner_comes_from_the_platform_not_their_gym(): void
    {
        $this->useFlakyMailServer(0);
        [, $recipient] = $this->platformCampaignTo($this->owner());

        (new SendReachEmailCampaignRecipientJob(null, $recipient->id))->handle();

        $this->assertCount(1, $this->transport->sent);
        $email = $this->transport->sent[0];

        $this->assertSame('platform@gyms.software', $email->getFrom()[0]->getAddress());
        $this->assertSame('Gyms Software', $email->getFrom()[0]->getName());
        $this->assertSame('platform@gyms.software', $email->getReplyTo()[0]->getAddress());
    }

    #[Test]
    public function replies_to_a_platform_campaign_never_go_to_the_owners_own_gym_address(): void
    {
        // With no platform reply inbox, replies used to go to the owner's own
        // gym email, so the owner was writing to themselves.
        Setting::set('mail.mailcow.inbound.platform_domain', '');
        $this->useFlakyMailServer(0);
        [, $recipient] = $this->platformCampaignTo($this->owner(), repliesEnabled: true);

        (new SendReachEmailCampaignRecipientJob(null, $recipient->id))->handle();

        $this->assertCount(1, $this->transport->sent);
        $replyTo = array_map(fn ($address): string => $address->getAddress(), $this->transport->sent[0]->getReplyTo());

        $this->assertSame(['platform@gyms.software'], $replyTo);
    }

    #[Test]
    public function a_send_that_fails_once_is_sent_on_the_next_try(): void
    {
        $this->useFlakyMailServer(1);
        [$campaign, $recipient] = $this->platformCampaignTo($this->owner());

        try {
            (new SendReachEmailCampaignRecipientJob(null, $recipient->id))->handle();
            $this->fail('The first try should have thrown so the queue retries it.');
        } catch (TransportException) {
            // The queue retries the job after its backoff.
        }

        $this->assertSame('pending', $this->freshRecipient($recipient)->status);
        $this->assertSame('queued', $this->freshCampaign($campaign)->status);

        (new SendReachEmailCampaignRecipientJob(null, $recipient->id))->handle();

        $this->assertCount(1, $this->transport->sent);
        $this->assertSame('sent', $this->freshRecipient($recipient)->status);
        $this->assertNull($this->freshRecipient($recipient)->error_message);
        $this->assertSame('sent', $this->freshCampaign($campaign)->status);
        $this->assertNotNull($this->freshCampaign($campaign)->sent_at);
    }

    #[Test]
    public function a_relay_that_timed_out_waiting_for_the_admin_node_is_not_sent_again(): void
    {
        // A client node's relay reached the admin node, which may have sent
        // the email, but its answer did not come back in time.
        $timeout = 'cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received';
        $this->useFlakyMailServer(0);
        Event::listen(MessageSending::class, function () use ($timeout): void {
            throw new TransportException('Cluster mail relay request failed: '.$timeout, 0, new ConnectionException($timeout));
        });
        [$campaign, $recipient] = $this->platformCampaignTo($this->owner());

        // Not handed back to the queue.
        (new SendReachEmailCampaignRecipientJob(null, $recipient->id))->handle();

        $recipient = $this->freshRecipient($recipient);
        $this->assertSame('sent', $recipient->status);
        $this->assertStringContainsString('may have gone out', (string) $recipient->error_message);
        $this->assertSame('sent', $this->freshCampaign($campaign)->status);
    }

    #[Test]
    public function the_job_outlives_the_relay_timeout_so_a_timed_out_relay_is_seen(): void
    {
        // The worker kills a job at its timeout. If that came before the
        // relay gave up (its timeout plus up to 10 s to connect), the
        // recipient stayed pending and the email was sent again later.
        $job = new SendReachEmailCampaignRecipientJob(null, 1);

        $this->assertGreaterThan((int) config('mail.mailers.cluster_relay.timeout') + 10, $job->timeout);
        $this->assertLessThan((int) config('queue.connections.database.retry_after'), $job->timeout);
    }

    #[Test]
    public function a_relay_that_could_not_connect_is_tried_again(): void
    {
        // Nothing reached the admin node, so nothing was sent.
        $neverConnected = 'cURL error 28: Connection timed out after 10001 milliseconds';
        $this->useFlakyMailServer(0);
        Event::listen(MessageSending::class, function () use ($neverConnected): void {
            throw new TransportException('Cluster mail relay request failed: '.$neverConnected, 0, new ConnectionException($neverConnected));
        });
        [, $recipient] = $this->platformCampaignTo($this->owner());

        try {
            (new SendReachEmailCampaignRecipientJob(null, $recipient->id))->handle();
            $this->fail('A relay that never connected should be handed back to the queue.');
        } catch (TransportException) {
            // Expected.
        }

        $this->assertSame('pending', $this->freshRecipient($recipient)->status);
    }

    #[Test]
    public function when_every_try_fails_the_recipient_is_marked_failed_and_the_campaign_finishes(): void
    {
        [$campaign, $recipient] = $this->platformCampaignTo($this->owner());

        (new SendReachEmailCampaignRecipientJob(null, $recipient->id))
            ->failed(new TransportException('Connection to the mail server timed out.'));

        $recipient = $this->freshRecipient($recipient);
        $this->assertSame('failed', $recipient->status);
        $this->assertSame('Connection to the mail server timed out.', $recipient->error_message);

        $campaign = $this->freshCampaign($campaign);
        $this->assertSame('sent', $campaign->status);
        $this->assertNotNull($campaign->sent_at);
    }

    #[Test]
    public function a_platform_campaign_finishes_when_an_owners_gym_has_been_deleted(): void
    {
        // The skip used to leave the recipient pending, so the campaign sat
        // on "queued" for good and could not be deleted either.
        $this->useFlakyMailServer(0);
        $owner = $this->owner();
        [$campaign, $recipient] = $this->platformCampaignTo($owner);
        $owner->gym->delete();

        (new SendReachEmailCampaignRecipientJob(null, $recipient->id))->handle();

        $this->assertCount(0, $this->transport->sent);

        $recipient = $this->freshRecipient($recipient);
        $this->assertSame('skipped', $recipient->status);
        $this->assertSame('Not sent: this gym owner or their gym has been deleted.', $recipient->error_message);

        $campaign = $this->freshCampaign($campaign);
        $this->assertSame('sent', $campaign->status);
        $this->assertNotNull($campaign->sent_at);
    }

    #[Test]
    public function a_gym_campaign_finishes_when_the_gym_loses_reach_before_it_sends(): void
    {
        $this->useFlakyMailServer(0);
        $package = GymPackage::query()->create([
            'code' => 'no-reach',
            'name' => 'No Reach',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['reach_enabled' => false, 'reach' => false],
        ]);
        $gym = Gym::factory()->create(['gym_package_id' => $package->id]);
        $campaign = ReachEmailCampaign::query()->withoutGlobalScope('gym')->create([
            'gym_id' => $gym->id,
            'name' => 'Spring offer',
            'segment_key' => 'all_members',
            'subject' => 'Spring offer',
            'html' => '<p>Half price PT.</p>',
            'status' => 'queued',
            'queued_at' => now(),
        ]);
        $recipient = ReachEmailCampaignRecipient::query()->withoutGlobalScope('gym')->create([
            'gym_id' => $gym->id,
            'reach_email_campaign_id' => $campaign->id,
            'email' => 'member@example.test',
            'status' => 'pending',
        ]);

        (new SendReachEmailCampaignRecipientJob($gym->id, $recipient->id))->handle();

        $this->assertCount(0, $this->transport->sent);
        $this->assertSame('skipped', $this->freshRecipient($recipient)->status);
        $this->assertSame('sent', $this->freshCampaign($campaign)->status);
    }

    #[Test]
    public function a_gym_campaign_finishes_after_its_last_recipient_fails_with_no_gym_context(): void
    {
        $gym = Gym::factory()->create();
        $campaign = ReachEmailCampaign::query()->withoutGlobalScope('gym')->create([
            'gym_id' => $gym->id,
            'name' => 'Spring offer',
            'segment_key' => 'all_members',
            'subject' => 'Spring offer',
            'html' => '<p>Half price PT.</p>',
            'status' => 'queued',
            'queued_at' => now(),
        ]);
        $sent = ReachEmailCampaignRecipient::query()->withoutGlobalScope('gym')->create([
            'gym_id' => $gym->id,
            'reach_email_campaign_id' => $campaign->id,
            'email' => 'sent@example.test',
            'status' => 'sent',
            'sent_at' => now(),
        ]);
        $failing = ReachEmailCampaignRecipient::query()->withoutGlobalScope('gym')->create([
            'gym_id' => $gym->id,
            'reach_email_campaign_id' => $campaign->id,
            'email' => 'failing@example.test',
            'status' => 'pending',
        ]);

        TenantContext::clearCurrentGym();

        (new SendReachEmailCampaignRecipientJob($gym->id, $failing->id))->failed(new TransportException('Mailbox unavailable'));

        // A gym on its own database is looked up there, not centrally.
        $this->assertSame($gym->id, app()->bound('current_gym') ? app('current_gym') : null);
        $this->assertSame('failed', $this->freshRecipient($failing)->status);
        $this->assertSame('sent', $this->freshRecipient($sent)->status);
        $this->assertSame('sent', $this->freshCampaign($campaign)->status);
    }

    #[Test]
    public function an_error_after_the_email_went_out_does_not_send_it_again(): void
    {
        // Mail::send() runs the "sent" listeners (usage count, mail history,
        // Reach inbox copy) after the mail server has taken the email. If one
        // of them fails, a retry would send the same email a second time.
        $this->useFlakyMailServer(0);
        [$campaign, $recipient] = $this->platformCampaignTo($this->owner());

        $listenerFailed = false;
        Event::listen(MessageSent::class, function () use (&$listenerFailed): void {
            if (! $listenerFailed) {
                $listenerFailed = true;

                throw new RuntimeException('Could not write the email history.');
            }
        });

        (new SendReachEmailCampaignRecipientJob(null, $recipient->id))->handle();

        // The queue would try again only if handle() had thrown. Run it again
        // anyway, as a retry would.
        (new SendReachEmailCampaignRecipientJob(null, $recipient->id))->handle();

        $this->assertTrue($listenerFailed);
        $this->assertCount(1, $this->transport->sent);

        $recipient = $this->freshRecipient($recipient);
        $this->assertNotSame('pending', $recipient->status);
        $this->assertSame('Could not write the email history.', $recipient->error_message);
        $this->assertSame('sent', $this->freshCampaign($campaign)->status);
    }

    #[Test]
    public function an_unsubscribed_address_is_failed_at_once_and_not_tried_again(): void
    {
        // A retry would be blocked the same way, and a platform campaign with
        // replies on opens a new inbox thread on every try.
        $this->useFlakyMailServer(0);
        $owner = $this->owner();
        app(EmailRecipientComplianceService::class)
            ->suppress($owner->email, EmailSuppression::REASON_UNSUBSCRIBE, 'test');
        [$campaign, $recipient] = $this->platformCampaignTo($owner);

        (new SendReachEmailCampaignRecipientJob(null, $recipient->id))->handle();

        $this->assertCount(0, $this->transport->sent);

        $recipient = $this->freshRecipient($recipient);
        $this->assertSame('failed', $recipient->status);
        $this->assertStringContainsString('Email delivery blocked', (string) $recipient->error_message);

        $campaign = $this->freshCampaign($campaign);
        $this->assertSame('sent', $campaign->status);
        $this->assertNotNull($campaign->sent_at);
    }

    #[Test]
    public function a_campaign_email_dropped_by_a_switched_off_category_is_not_recorded_as_sent(): void
    {
        // The mailer drops the email without an error, so the recipient used
        // to be saved as sent although nothing went out.
        $this->useFlakyMailServer(0);
        $this->mock(DnsRecordInspector::class)->shouldReceive('inspect')->andReturn([]);
        app(EmailNotificationSettingsService::class)->setEnabled('marketing_emails', false);
        [$campaign, $recipient] = $this->platformCampaignTo($this->owner(), repliesEnabled: true);

        (new SendReachEmailCampaignRecipientJob(null, $recipient->id))->handle();

        $this->assertCount(0, $this->transport->sent);

        $recipient = $this->freshRecipient($recipient);
        $this->assertSame('skipped', $recipient->status);
        $this->assertNull($recipient->sent_at);
        $this->assertSame('Not sent: Gyms Software has paused this type of email.', $recipient->error_message);

        // No sent message in the Reach inbox for an email that never left.
        $this->assertSame(0, ReachConversation::query()->withoutGlobalScopes()->count());

        // The campaign still finishes, so it can be edited or deleted.
        $this->assertSame('sent', $this->freshCampaign($campaign)->status);
    }

    #[Test]
    public function a_campaign_email_dropped_while_all_outgoing_email_is_off_is_not_recorded_as_sent(): void
    {
        $this->useFlakyMailServer(0);
        app(EmailNotificationSettingsService::class)->setOutboundDisabled(true);
        [, $recipient] = $this->platformCampaignTo($this->owner());

        (new SendReachEmailCampaignRecipientJob(null, $recipient->id))->handle();

        $this->assertCount(0, $this->transport->sent);

        $recipient = $this->freshRecipient($recipient);
        $this->assertSame('skipped', $recipient->status);
        $this->assertNull($recipient->sent_at);
        $this->assertSame('Not sent: Gyms Software has paused all outgoing email.', $recipient->error_message);
    }

    #[Test]
    public function a_status_save_that_fails_once_after_sending_is_saved_on_the_second_go(): void
    {
        $this->useFlakyMailServer(0);
        [$campaign, $recipient] = $this->platformCampaignTo($this->owner());
        $this->failSavingSentStatus(times: 1);

        (new SendReachEmailCampaignRecipientJob(null, $recipient->id))->handle();

        $this->assertCount(1, $this->transport->sent);
        $this->assertSame('sent', $this->freshRecipient($recipient)->status);
        $this->assertSame('sent', $this->freshCampaign($campaign)->status);
    }

    #[Test]
    public function a_status_save_that_keeps_failing_after_sending_is_logged_and_not_retried(): void
    {
        $this->useFlakyMailServer(0);
        [$campaign, $recipient] = $this->platformCampaignTo($this->owner());
        $this->failSavingSentStatus(times: 2);
        Log::spy();

        // It must not throw: the queue would retry, find the recipient still
        // pending and send the email again.
        (new SendReachEmailCampaignRecipientJob(null, $recipient->id))->handle();

        $this->assertCount(1, $this->transport->sent);
        $this->assertSame('pending', $this->freshRecipient($recipient)->status);
        $this->assertSame('queued', $this->freshCampaign($campaign)->status);

        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'Set this recipient to sent by hand')
                && $context['recipient_id'] === $recipient->id
                && $context['campaign_id'] === $campaign->id)
            ->once();
    }

    /**
     * Make saving a recipient as "sent" fail the next $times times, as a
     * deadlock or a dropped database connection would.
     */
    private function failSavingSentStatus(int $times): void
    {
        $failuresLeft = $times;

        ReachEmailCampaignRecipient::updating(function (ReachEmailCampaignRecipient $recipient) use (&$failuresLeft): void {
            if ($recipient->status === 'sent' && $failuresLeft > 0) {
                $failuresLeft--;

                throw new RuntimeException('Deadlock found when trying to get lock.');
            }
        });
    }
}
