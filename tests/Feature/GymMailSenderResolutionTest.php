<?php

namespace Tests\Feature;

use App\Contracts\ForcesPlatformMailSender;
use App\Models\Gym;
use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class GymMailSenderResolutionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function gym_scoped_mail_uses_the_platform_sender(): void
    {
        config()->set('mail.default', 'array');
        config()->set('mail.from.address', 'platform@gyms.software');
        config()->set('mail.from.name', 'Gyms Software');

        $gym = Gym::factory()->create(['name' => 'Gym A']);

        app(MailManager::class)->forgetMailers();

        Mail::to('member@example.com')->send($this->gymScopedMailable($gym));

        $messages = app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        /** @var \Symfony\Component\Mailer\SentMessage $sent */
        $sent = $messages->first();
        /** @var \Symfony\Component\Mime\Email $original */
        $original = $sent->getOriginalMessage();

        $this->assertSame('platform@gyms.software', $original->getFrom()[0]->getAddress());
        $this->assertSame('Gyms Software', $original->getFrom()[0]->getName());
        $this->assertSame('platform@gyms.software', $original->getReplyTo()[0]->getAddress());
    }

    #[Test]
    public function gym_scoped_mail_uses_managed_platform_sender_when_configured(): void
    {
        config()->set('mail.default', 'array');
        config()->set('mail.from.address', 'platform@gyms.software');
        config()->set('mail.from.name', 'Gyms Software');

        $gym = Gym::factory()->create([
            'name' => 'SH Gym',
            'settings' => [
                'mail' => [
                    'managed_sender' => [
                        'status' => 'provisioned',
                        'address' => 'shgym@gyms.software',
                    ],
                ],
            ],
        ]);

        app(MailManager::class)->forgetMailers();

        Mail::to('member@example.com')->send($this->gymScopedMailable($gym));

        $messages = app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages();
        /** @var \Symfony\Component\Mailer\SentMessage $sent */
        $sent = $messages->first();
        /** @var \Symfony\Component\Mime\Email $original */
        $original = $sent->getOriginalMessage();

        $this->assertSame('shgym@gyms.software', $original->getFrom()[0]->getAddress());
        $this->assertSame('SH Gym', $original->getFrom()[0]->getName());
        $this->assertSame('shgym@gyms.software', $original->getReplyTo()[0]->getAddress());
    }

    #[Test]
    public function gym_scoped_mail_prefers_byod_mailcow_reply_mailbox_over_managed_sender(): void
    {
        config()->set('mail.default', 'array');
        config()->set('mail.from.address', 'platform@gyms.software');
        config()->set('mail.from.name', 'Gyms Software');

        $gym = Gym::factory()->create([
            'name' => 'Their Gym',
            'settings' => [
                'mail' => [
                    'managed_sender' => [
                        'status' => 'provisioned',
                        'address' => 'theirgym@gyms.software',
                    ],
                ],
                'mailcow' => [
                    'provisioning' => [
                        'status' => 'provisioned',
                        'reply_mailbox' => 'reply@theirgym.com',
                    ],
                ],
            ],
        ]);

        app(MailManager::class)->forgetMailers();

        Mail::to('member@example.com')->send($this->gymScopedMailable($gym));

        $messages = app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages();
        /** @var \Symfony\Component\Mailer\SentMessage $sent */
        $sent = $messages->first();
        /** @var \Symfony\Component\Mime\Email $original */
        $original = $sent->getOriginalMessage();

        $this->assertSame('reply@theirgym.com', $original->getFrom()[0]->getAddress());
        $this->assertSame('Their Gym', $original->getFrom()[0]->getName());
        $this->assertSame('reply@theirgym.com', $original->getReplyTo()[0]->getAddress());
    }

    #[Test]
    public function platform_only_mail_keeps_the_platform_sender_even_with_a_gym_context(): void
    {
        config()->set('mail.default', 'array');
        config()->set('mail.from.address', 'platform@gyms.software');
        config()->set('mail.from.name', 'Gyms Software');

        $gym = Gym::factory()->create();

        app(MailManager::class)->forgetMailers();

        Mail::to('member@example.com')->send($this->platformOnlyGymMailable($gym));

        $messages = app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages();
        /** @var \Symfony\Component\Mailer\SentMessage $sent */
        $sent = $messages->first();
        /** @var \Symfony\Component\Mime\Email $original */
        $original = $sent->getOriginalMessage();

        $this->assertSame('platform@gyms.software', $original->getFrom()[0]->getAddress());
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function platformToOwnerMail(): array
    {
        return [
            'support reply' => [\App\Notifications\SupportTicketRepliedNotification::class],
            'support status change' => [\App\Notifications\SupportTicketStatusChangedNotification::class],
            'platform billing failed' => [\App\Notifications\PlatformBillingFailedNotification::class],
            'stripe reconnect' => [\App\Notifications\StripeReconnectRequiredNotification::class],
            'enquiry acknowledgement' => [\App\Mail\EnquiryAcknowledgementMail::class],
            'enquiry reply' => [\App\Mail\EnquiryReplyMail::class],
        ];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('platformToOwnerMail')]
    public function mail_from_the_platform_to_gym_owners_is_marked_platform_only(string $class): void
    {
        // Without the marker the owner's own gym mailbox becomes the sender,
        // found from the recipient address, and replies land in their inbox.
        $this->assertTrue(is_subclass_of($class, ForcesPlatformMailSender::class), $class.' must go out from the platform.');
    }

    #[Test]
    public function a_support_ticket_update_to_an_owner_goes_out_from_the_platform_not_their_gym_mailbox(): void
    {
        config()->set('mail.default', 'array');
        config()->set('mail.from.address', 'platform@gyms.software');
        config()->set('mail.from.name', 'Gyms Software');

        [$gym, $owner] = $this->ownerWithGymMailbox();
        $ticket = (new \App\Models\SupportTicket)->forceFill([
            'id' => 41,
            'gym_id' => $gym->id,
            'subject' => 'Card reader offline',
            'notify_via_email' => true,
        ]);

        app(MailManager::class)->forgetMailers();

        $owner->notifyNow(
            new \App\Notifications\SupportTicketStatusChangedNotification($ticket, \App\Models\SupportTicket::STATUS_CLOSED),
            ['mail'],
        );

        $original = $this->onlySentEmail();

        $this->assertSame('platform@gyms.software', $original->getFrom()[0]->getAddress());
        $this->assertSame('Gyms Software', $original->getFrom()[0]->getName());
        $this->assertSame('platform@gyms.software', $original->getReplyTo()[0]->getAddress());
    }

    #[Test]
    public function a_shared_mailable_flagged_for_the_platform_ignores_the_owners_gym_mailbox(): void
    {
        config()->set('mail.default', 'array');
        config()->set('mail.from.address', 'platform@gyms.software');
        config()->set('mail.from.name', 'Gyms Software');

        [, $owner] = $this->ownerWithGymMailbox();

        app(MailManager::class)->forgetMailers();

        Mail::to($owner->email)->send(
            (new \App\Mail\ReachCampaignMail('Platform news', '<p>News</p>'))
                ->with(\App\Services\GymMailSenderResolver::FORCE_PLATFORM_DATA_KEY, true)
        );

        $original = $this->onlySentEmail();

        $this->assertSame('platform@gyms.software', $original->getFrom()[0]->getAddress());
        $this->assertSame('Gyms Software', $original->getFrom()[0]->getName());
        $this->assertSame('platform@gyms.software', $original->getReplyTo()[0]->getAddress());
    }

    #[Test]
    public function platform_sender_is_applied_before_cluster_relay_serializes_the_email(): void
    {
        $adminNode = ServerNode::query()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'Admin Node',
            'url' => 'https://admin.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $clientNode = ServerNode::query()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'name' => 'Client Node',
            'url' => 'https://client.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('client-token'),
            'api_token_encrypted' => encrypt('client-token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config([
            'cluster.node_role' => 'client',
            'cluster.node_id' => (string) $clientNode->uuid,
            'cluster.admin_url' => (string) $adminNode->url,
            'cluster.admin_node_uuid' => (string) $adminNode->uuid,
            'mail.default' => 'cluster_relay',
            'mail.from.address' => 'platform@gyms.software',
            'mail.from.name' => 'Gyms Software',
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $clientNode->id,
        ]);

        app(MailManager::class)->forgetMailers();

        Http::fake([
            'https://admin.example.test/api/internal/mail/relay*' => Http::response([
                'success' => true,
                'message_id' => 'relay-id',
            ], 200),
        ]);

        Mail::to('member@example.com')->send($this->gymScopedMailable($gym));

        Http::assertSent(function (HttpRequest $request): bool {
            if (! str_starts_with($request->url(), 'https://admin.example.test/api/internal/mail/relay')) {
                return false;
            }

            $payload = $request->data();
            $from = (array) data_get($payload, 'message.from', []);
            $replyTo = (array) data_get($payload, 'message.reply_to', []);

            return (string) data_get($payload, 'envelope.sender') === 'platform@gyms.software'
                && (string) data_get($from, '0.email') === 'platform@gyms.software'
                && (string) data_get($replyTo, '0.email') === 'platform@gyms.software';
        });
    }

    /**
     * A gym owner whose gym has its own provisioned mailbox, as onboarding
     * sets up.
     *
     * @return array{0: Gym, 1: \App\Models\User}
     */
    private function ownerWithGymMailbox(): array
    {
        $gym = Gym::factory()->create([
            'name' => 'Owner Gym',
            'settings' => [
                'mail' => [
                    'managed_sender' => [
                        'status' => 'provisioned',
                        'address' => 'ownergym@gyms.software',
                    ],
                ],
            ],
        ]);

        $owner = \App\Models\User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner@ownergym.test',
            'email_verified_at' => now(),
        ]);

        return [$gym, $owner];
    }

    private function onlySentEmail(): \Symfony\Component\Mime\Email
    {
        $messages = app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        /** @var \Symfony\Component\Mailer\SentMessage $sent */
        $sent = $messages->first();

        return $sent->getOriginalMessage();
    }

    private function gymScopedMailable(Gym $gym): Mailable
    {
        return new class($gym) extends Mailable
        {
            public function __construct(
                public Gym $gym,
            ) {}

            public function build(): self
            {
                return $this->subject('Gym scoped test')->html('<p>Test body</p>');
            }
        };
    }

    private function platformOnlyGymMailable(Gym $gym): Mailable
    {
        return new class($gym) extends Mailable implements ForcesPlatformMailSender
        {
            public function __construct(
                public Gym $gym,
            ) {}

            public function build(): self
            {
                return $this->subject('Platform only test')->html('<p>Platform body</p>');
            }
        };
    }
}
