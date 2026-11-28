<?php

namespace Tests\Feature;

use App\Exceptions\EmailDeliveryBlockedException;
use App\Jobs\SendReachAutomationEmailJob;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\ReachAutomationSend;
use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailTemplate;
use App\Models\User;
use App\Services\EmailNotificationSettingsService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * A Reach automation email is sent once. A failure after the mail server
 * took it (a sent-mail listener, saving the row) must not send it again.
 */
class ReachAutomationEmailSendFailureTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private Membership $membership;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.default' => 'array']);

        $package = GymPackage::query()->create([
            'code' => 'reach-automation-failure',
            'name' => 'Reach Automation',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['reach_enabled' => true, 'reach' => true],
        ]);

        $this->gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'is_active' => true,
        ]);

        $template = ReachEmailTemplate::query()->withoutGlobalScopes()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Welcome',
            'subject' => 'Welcome to the gym',
            'html' => '<p>Hello</p>',
        ]);

        ReachAutomationSetting::query()->withoutGlobalScopes()->create([
            'gym_id' => $this->gym->id,
            'automation_key' => 'welcome_new_member',
            'enabled' => true,
            'reach_email_template_id' => $template->id,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'email_verified_at' => now(),
        ]);

        $this->membership = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
        ]);
    }

    protected function tearDown(): void
    {
        TenantContext::clearCurrentGym();

        parent::tearDown();
    }

    public function test_a_failure_after_the_email_went_out_does_not_send_it_again(): void
    {
        // A sent-mail listener fails, as LogOutgoingEmail did on a subject
        // longer than its column.
        Event::listen(MessageSent::class, function (): void {
            throw new \RuntimeException('Data too long for column subject');
        });

        // The first try must not throw: the queue would run it again.
        $this->runJob();
        // Even if the job does run again, it is not sent a second time.
        $this->runJob();

        $this->assertCount(1, $this->sentEmails());
        $send = ReachAutomationSend::query()->withoutGlobalScopes()->sole();
        $this->assertSame('sent', $send->status);
        $this->assertNotNull($send->sent_at);
    }

    public function test_a_mail_server_failure_is_tried_again_and_sent_once(): void
    {
        $refuseOnce = true;
        Event::listen(MessageSending::class, function () use (&$refuseOnce): void {
            if ($refuseOnce) {
                $refuseOnce = false;

                throw new TransportException('Connection to the mail server was refused.');
            }
        });

        try {
            $this->runJob();
            $this->fail('A mail server failure should be handed back to the queue to try again.');
        } catch (TransportException) {
            // Expected.
        }

        $this->assertSame('failed', ReachAutomationSend::query()->withoutGlobalScopes()->sole()->status);
        $this->assertCount(0, $this->sentEmails());

        $this->runJob();

        $this->assertCount(1, $this->sentEmails());
        $this->assertSame('sent', ReachAutomationSend::query()->withoutGlobalScopes()->sole()->status);
    }

    public function test_a_relay_that_timed_out_waiting_for_the_admin_node_is_not_sent_again(): void
    {
        // A client node's relay reached the admin node, which may have sent
        // the email, but its answer did not come back in time.
        $timeout = 'cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received';
        Event::listen(MessageSending::class, function () use ($timeout): void {
            throw new TransportException('Cluster mail relay request failed: '.$timeout, 0, new ConnectionException($timeout));
        });

        // Not handed back to the queue.
        $this->runJob();

        $send = ReachAutomationSend::query()->withoutGlobalScopes()->sole();
        $this->assertSame('sent', $send->status);
        $this->assertStringContainsString('may have gone out', (string) $send->error_message);
    }

    public function test_a_relay_that_could_not_connect_is_tried_again(): void
    {
        // Nothing reached the admin node, so nothing was sent.
        $neverConnected = 'cURL error 28: Connection timed out after 10001 milliseconds';
        Event::listen(MessageSending::class, function () use ($neverConnected): void {
            throw new TransportException('Cluster mail relay request failed: '.$neverConnected, 0, new ConnectionException($neverConnected));
        });

        try {
            $this->runJob();
            $this->fail('A relay that never connected should be handed back to the queue.');
        } catch (TransportException) {
            // Expected.
        }

        $this->assertSame('failed', ReachAutomationSend::query()->withoutGlobalScopes()->sole()->status);
    }

    public function test_a_blocked_email_is_recorded_failed_and_not_tried_again(): void
    {
        // An unsubscribed or suppressed address, or a gym over its monthly
        // allowance: every try would be blocked the same way.
        Event::listen(MessageSending::class, function (): void {
            throw new EmailDeliveryBlockedException('Every recipient is unsubscribed.');
        });

        // Not handed back to the queue.
        $this->runJob();

        $this->assertCount(0, $this->sentEmails());
        $send = ReachAutomationSend::query()->withoutGlobalScopes()->sole();
        $this->assertSame('failed', $send->status);
        $this->assertNull($send->sent_at);
        $this->assertStringContainsString('unsubscribed', (string) $send->error_message);
    }

    public function test_an_email_that_cannot_be_built_is_recorded_failed_and_not_tried_again(): void
    {
        // Found while the email is built, before anything goes out. It used
        // to be recorded as sent.
        User::query()->withoutGlobalScopes()->whereKey($this->membership->user_id)->update(['email' => 'jamie rivers@example']);

        $this->runJob();

        $this->assertCount(0, $this->sentEmails());
        $send = ReachAutomationSend::query()->withoutGlobalScopes()->sole();
        $this->assertSame('failed', $send->status);
        $this->assertNull($send->sent_at);
    }

    public function test_an_email_dropped_by_a_switched_off_category_is_not_recorded_as_sent(): void
    {
        // The mailer drops the email without an error. The row used to be
        // saved as sent, so the member never got it once the switch was back on.
        $switches = app(EmailNotificationSettingsService::class);
        $switches->setEnabled('marketing_emails', false);

        $this->runJob();

        $this->assertCount(0, $this->sentEmails());
        $send = ReachAutomationSend::query()->withoutGlobalScopes()->sole();
        $this->assertSame('failed', $send->status);
        $this->assertNull($send->sent_at);
        $this->assertSame('Gyms Software has paused this type of email.', $send->error_message);

        $switches->setEnabled('marketing_emails', true);
        $this->runJob();

        $this->assertCount(1, $this->sentEmails());
        $this->assertSame('sent', ReachAutomationSend::query()->withoutGlobalScopes()->sole()->status);
    }

    public function test_an_email_dropped_while_all_outgoing_email_is_off_is_not_recorded_as_sent(): void
    {
        app(EmailNotificationSettingsService::class)->setOutboundDisabled(true);

        $this->runJob();

        $this->assertCount(0, $this->sentEmails());
        $send = ReachAutomationSend::query()->withoutGlobalScopes()->sole();
        $this->assertSame('failed', $send->status);
        $this->assertNull($send->sent_at);
        $this->assertSame('Gyms Software has paused all outgoing email.', $send->error_message);
    }

    public function test_the_job_waits_between_a_few_tries(): void
    {
        $job = new SendReachAutomationEmailJob($this->gym->id, 'welcome_new_member', $this->membership->id);

        $this->assertSame(3, $job->tries);
        $this->assertSame(60, $job->backoff);
    }

    private function runJob(): void
    {
        try {
            (new SendReachAutomationEmailJob($this->gym->id, 'welcome_new_member', $this->membership->id))->handle();
        } finally {
            TenantContext::clearCurrentGym();
        }
    }

    private function sentEmails(): \Illuminate\Support\Collection
    {
        return collect(Mail::mailer('array')->getSymfonyTransport()->messages());
    }
}
