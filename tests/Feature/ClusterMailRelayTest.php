<?php

namespace Tests\Feature;

use App\Mail\ReachConversationReplyMail;
use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\EmailLog;
use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;
use Tests\TestCase;

class ClusterMailRelayTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function client_node_mail_is_relayed_to_admin_internal_endpoint(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', 'client-node-uuid');
        config()->set('cluster.admin_url', 'https://admin.example');
        config()->set('cluster.admin_node_uuid', 'admin-node-uuid');

        $this->seedClientNode('client-node-uuid');
        $this->seedAdminNode('admin-node-uuid');

        config()->set('mail.default', 'cluster_relay');
        config()->set('mail.from.address', 'no-reply@example.com');
        config()->set('mail.from.name', 'Gyms Software');

        app(MailManager::class)->forgetMailers();

        Http::fake([
            'https://admin.example/api/internal/mail/relay*' => Http::response([
                'success' => true,
                'message_id' => 'relay-message-id',
            ], 200),
        ]);

        Mail::raw('Relay body content', function ($message): void {
            $message->to('member@example.com')->subject('Relay subject');
        });

        Http::assertSent(function (HttpClientRequest $request): bool {
            if (!str_starts_with($request->url(), 'https://admin.example/api/internal/mail/relay')) {
                return false;
            }

            $payload = $request->data();
            $sender = (string) ($payload['envelope']['sender'] ?? '');
            $recipients = (array) ($payload['envelope']['recipients'] ?? []);
            $rawMime = (string) ($payload['raw_mime_base64'] ?? '');
            $textBody = (string) ($payload['message']['text_body'] ?? '');

            return $request->hasHeader('X-Cluster-Node-Id', 'client-node-uuid')
                && $sender === 'no-reply@example.com'
                && in_array('member@example.com', $recipients, true)
                && ($rawMime !== '' || $textBody === 'Relay body content');
        });
    }

    #[Test]
    public function client_node_mail_relay_does_not_fall_back_to_admin_origin_when_public_admin_surface_returns_502(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', 'client-node-uuid');
        config()->set('cluster.admin_url', 'https://admin.example');
        config()->set('cluster.admin_node_uuid', 'admin-node-uuid');
        config()->set('mail.default', 'cluster_relay');
        config()->set('mail.from.address', 'no-reply@example.com');
        config()->set('mail.from.name', 'Gyms Software');

        $this->seedClientNode('client-node-uuid');
        $this->seedAdminNode('admin-node-uuid');

        app(MailManager::class)->forgetMailers();

        Http::fake([
            'https://admin.example/api/internal/mail/relay*' => Http::response('bad gateway', 502),
        ]);

        try {
            Mail::raw('Relay body content', function ($message): void {
                $message->to('member@example.com')->subject('Relay subject');
            });
            $this->fail('Expected TransportException when admin endpoint returns HTTP 502.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('Cluster mail relay failed (502)', $e->getMessage());
        }

        Http::assertSent(fn (HttpClientRequest $request): bool => str_starts_with($request->url(), 'https://admin.example/api/internal/mail/relay'));
        Http::assertNotSent(function (HttpClientRequest $request): bool {
            return !str_starts_with($request->url(), 'https://admin.example/api/internal/mail/relay');
        });
    }

    #[Test]
    public function a_relay_the_admin_node_may_have_acted_on_is_posted_once_only(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', 'client-node-uuid');
        config()->set('cluster.admin_url', 'https://admin.example');
        config()->set('cluster.admin_node_uuid', 'admin-node-uuid');
        config()->set('mail.default', 'cluster_relay');
        config()->set('mail.from.address', 'no-reply@example.com');
        config()->set('mail.from.name', 'Gyms Software');

        $this->seedClientNode('client-node-uuid');
        $this->seedAdminNode('admin-node-uuid');

        app(MailManager::class)->forgetMailers();

        // The admin node took the request and may already have sent the
        // email when the connection dropped. A second POST would send the
        // member the same email again.
        $posts = 0;
        Http::fake([
            'https://admin.example/api/internal/mail/relay*' => function () use (&$posts): never {
                $posts++;

                throw new ConnectionException('cURL error 52: Empty reply from server');
            },
        ]);

        try {
            Mail::raw('Relay body content', function ($message): void {
                $message->to('member@example.com')->subject('Relay subject');
            });
            $this->fail('Expected TransportException when the admin node drops the connection.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('cURL error 52', $e->getMessage());
        }

        $this->assertSame(1, $posts);
    }

    #[Test]
    public function a_relay_answered_with_a_proxy_error_page_is_posted_once_only(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', 'client-node-uuid');
        config()->set('cluster.admin_url', 'https://admin.example');
        config()->set('cluster.admin_node_uuid', 'admin-node-uuid');
        config()->set('mail.default', 'cluster_relay');
        config()->set('mail.from.address', 'no-reply@example.com');
        config()->set('mail.from.name', 'Gyms Software');

        $this->seedClientNode('client-node-uuid');
        $this->seedAdminNode('admin-node-uuid');

        app(MailManager::class)->forgetMailers();

        // A proxy in front of the admin node can answer 502 or 504 while the
        // admin node is still sending the email.
        Http::fake([
            'https://admin.example/api/internal/mail/relay*' => Http::response('bad gateway', 502),
        ]);

        try {
            Mail::raw('Relay body content', function ($message): void {
                $message->to('member@example.com')->subject('Relay subject');
            });
            $this->fail('Expected TransportException when admin endpoint returns HTTP 502.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('Cluster mail relay failed (502)', $e->getMessage());
        }

        Http::assertSentCount(1);
    }

    #[Test]
    public function client_node_mail_relay_retries_using_registered_admin_node_url_when_configured_admin_url_is_stale(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', 'client-node-uuid');
        config()->set('cluster.admin_url', 'https://stale-admin.example');
        config()->set('cluster.admin_node_uuid', 'admin-node-uuid');
        config()->set('mail.default', 'cluster_relay');
        config()->set('mail.from.address', 'no-reply@example.com');
        config()->set('mail.from.name', 'Gyms Software');

        $this->seedClientNode('client-node-uuid');
        $this->seedAdminNode('admin-node-uuid');

        app(MailManager::class)->forgetMailers();

        Http::fake([
            'https://admin.example/api/internal/mail/relay*' => Http::response([
                'success' => true,
                'message_id' => 'relay-admin-url-fallback-id',
            ], 200),
        ]);

        Mail::raw('Relay body content', function ($message): void {
            $message->to('member@example.com')->subject('Relay subject');
        });

        Http::assertSentCount(1);

        Http::assertSent(function (HttpClientRequest $request): bool {
            return str_starts_with($request->url(), 'https://admin.example/api/internal/mail/relay')
                && $request->hasHeader('X-Cluster-Node-Id', 'client-node-uuid');
        });
    }

    #[Test]
    public function client_node_mail_relay_assigns_a_subject_fallback_when_the_original_message_has_no_subject(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', 'client-node-uuid');
        config()->set('cluster.admin_url', 'https://admin.example');
        config()->set('cluster.admin_node_uuid', 'admin-node-uuid');
        config()->set('mail.default', 'cluster_relay');
        config()->set('mail.from.address', 'no-reply@example.com');
        config()->set('mail.from.name', 'Gyms Software');

        $this->seedClientNode('client-node-uuid');
        $this->seedAdminNode('admin-node-uuid');

        app(MailManager::class)->forgetMailers();

        Http::fake([
            'https://admin.example/api/internal/mail/relay*' => Http::response([
                'success' => true,
                'message_id' => 'relay-message-id',
            ], 200),
        ]);

        Mail::html('<p>Relay body content</p>', function ($message): void {
            $message->to('member@example.com');
        });

        Http::assertSent(function (HttpClientRequest $request): bool {
            if (!str_starts_with($request->url(), 'https://admin.example/api/internal/mail/relay')) {
                return false;
            }

            return ($request['message']['subject'] ?? null) === 'Update from Gyms Software';
        });
    }

    #[Test]
    public function client_node_reach_conversation_reply_mail_relay_includes_the_reply_subject_in_the_structured_payload(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', 'client-node-uuid');
        config()->set('cluster.admin_url', 'https://admin.example');
        config()->set('cluster.admin_node_uuid', 'admin-node-uuid');
        config()->set('mail.default', 'cluster_relay');
        config()->set('mail.from.address', 'noreply@example.com');
        config()->set('mail.from.name', 'i4i Gym');

        $this->seedClientNode('client-node-uuid');
        $this->seedAdminNode('admin-node-uuid');

        app(MailManager::class)->forgetMailers();

        Http::fake([
            'https://admin.example/api/internal/mail/relay*' => Http::response([
                'success' => true,
                'message_id' => 'relay-message-id',
            ], 200),
        ]);

        $mailable = new ReachConversationReplyMail(
            'Re: My Membership',
            '<p>Reply body</p>',
            'Reply body'
        );

        $mailable->replyTo('alias@example.com');
        $mailable->withSymfonyMessage(function (Email $message): void {
            $message->getHeaders()->addTextHeader('X-Test', '1');
        });

        Mail::to('member@example.com')->send($mailable);

        Http::assertSent(function (HttpClientRequest $request): bool {
            if (! str_starts_with($request->url(), 'https://admin.example/api/internal/mail/relay')) {
                return false;
            }

            return (string) ($request['message']['subject'] ?? '') === 'Re: My Membership'
                && (string) ($request['message']['reply_to'][0]['email'] ?? '') === 'alias@example.com';
        });
    }

    #[Test]
    public function client_node_mail_with_an_embedded_image_still_relays_its_subject_and_addresses(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', 'client-node-uuid');
        config()->set('cluster.admin_url', 'https://admin.example');
        config()->set('cluster.admin_node_uuid', 'admin-node-uuid');
        config()->set('mail.default', 'cluster_relay');
        config()->set('mail.from.address', 'no-reply@example.com');
        config()->set('mail.from.name', 'Gyms Software');

        $this->seedClientNode('client-node-uuid');
        $this->seedAdminNode('admin-node-uuid');

        app(MailManager::class)->forgetMailers();

        Http::fake([
            'https://admin.example/api/internal/mail/relay*' => Http::response([
                'success' => true,
                'message_id' => 'relay-message-id',
            ], 200),
        ]);

        // The branded layout embeds the logo, which makes the email one with
        // an attachment. It goes as raw MIME, but Mail History on the admin
        // node still needs the subject and addresses.
        Mail::html('<p>Your code is 123456</p>', function ($message): void {
            $message->to('member@example.com', 'Mia Member')->subject('Your verification code');
            $message->embedData('logo-bytes', 'logo.png', 'image/png');
        });

        Http::assertSent(function (HttpClientRequest $request): bool {
            if (! str_starts_with($request->url(), 'https://admin.example/api/internal/mail/relay')) {
                return false;
            }

            $payload = $request->data();

            return (string) ($payload['raw_mime_base64'] ?? '') !== ''
                && ($payload['message']['subject'] ?? null) === 'Your verification code'
                && ($payload['message']['from'][0]['email'] ?? null) === 'no-reply@example.com'
                && ($payload['message']['from'][0]['name'] ?? null) === 'Gyms Software'
                && ($payload['message']['to'][0]['email'] ?? null) === 'member@example.com'
                && ($payload['message']['to'][0]['name'] ?? null) === 'Mia Member'
                && ($payload['message']['html_body'] ?? null) === null
                && ($payload['message']['text_body'] ?? null) === null
                && ($payload['context']['email_type'] ?? null) === EmailLog::TYPE_OTP;
        });
    }

    #[Test]
    public function client_node_mail_relay_fails_when_admin_node_registry_is_missing(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', 'client-node-uuid');
        config()->set('cluster.admin_node_uuid', null);
        config()->set('cluster.admin_url', 'https://stale-admin.example');
        config()->set('mail.default', 'cluster_relay');
        config()->set('mail.from.address', 'no-reply@example.com');
        config()->set('mail.from.name', 'Gyms Software');

        $this->seedClientNode('client-node-uuid');

        app(MailManager::class)->forgetMailers();

        Http::fake();

        try {
            Mail::raw('Relay body content', function ($message): void {
                $message->to('member@example.com')->subject('Relay subject');
            });
            $this->fail('Expected TransportException when no admin node is registered.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('no admin node is registered in server_nodes', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function admin_mail_relay_endpoint_sends_with_local_mailer(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'array');
        config()->set('mail.mailers.cluster_relay.admin_mailer', 'array');

        app(MailManager::class)->forgetMailers();

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $email = (new Email())
            ->from('relay-sender@example.com')
            ->to('relay-recipient@example.com')
            ->subject('Cluster relay test')
            ->text('Relay test body');

        $response = $this->postJson('/api/internal/mail/relay', [
            'raw_mime_base64' => base64_encode($email->toString()),
            'envelope' => [
                'sender' => 'relay-sender@example.com',
                'recipients' => ['relay-recipient@example.com'],
            ],
        ]);

        $response->assertOk();
        $response->assertJson(['success' => true]);

        $arrayTransport = app(MailManager::class)->mailer('array')->getSymfonyTransport();
        $messages = $arrayTransport->messages();
        $this->assertCount(1, $messages);

        $sent = $messages->first();
        $this->assertSame('relay-sender@example.com', $sent->getEnvelope()->getSender()->getAddress());
        $this->assertSame('relay-recipient@example.com', $sent->getEnvelope()->getRecipients()[0]->getAddress());

        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'relay-recipient@example.com',
            'sender_email' => 'relay-sender@example.com',
            'source_type' => EmailLog::SOURCE_RELAY,
            'status' => EmailLog::STATUS_SENT,
        ]);
    }

    #[Test]
    public function admin_mail_relay_endpoint_logs_the_subject_and_delivered_addresses_of_a_raw_mime_email(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'array');
        config()->set('mail.mailers.cluster_relay.admin_mailer', 'array');

        app(MailManager::class)->forgetMailers();

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        // An earlier bounce stops mail to this address.
        EmailLog::query()->create([
            'recipient_email' => 'relay-bounced@example.com',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'subject' => 'Previous relay delivery failure',
            'status' => EmailLog::STATUS_BOUNCED,
            'sent_at' => now()->subMinute(),
        ]);

        $email = (new Email())
            ->from('relay-sender@example.com')
            ->to('relay-recipient@example.com', 'relay-bounced@example.com')
            ->subject('Payment received')
            ->html('<p>Thanks for your payment.</p>')
            ->attach('logo-bytes', 'logo.png', 'image/png');

        $response = $this->postJson('/api/internal/mail/relay', [
            'raw_mime_base64' => base64_encode($email->toString()),
            'envelope' => [
                'sender' => 'relay-sender@example.com',
                'recipients' => ['relay-recipient@example.com', 'relay-bounced@example.com'],
            ],
            'message' => [
                'subject' => 'Payment received',
                'from' => [['email' => 'relay-sender@example.com', 'name' => 'Iron Gym']],
                'to' => [
                    ['email' => 'relay-recipient@example.com', 'name' => 'Rita Recipient'],
                    ['email' => 'relay-bounced@example.com', 'name' => null],
                ],
                'cc' => [],
                'bcc' => [],
                'reply_to' => [],
                'html_body' => null,
                'text_body' => null,
            ],
        ]);

        $response->assertOk();
        $response->assertJson(['success' => true]);

        $arrayTransport = app(MailManager::class)->mailer('array')->getSymfonyTransport();
        $messages = $arrayTransport->messages();
        $this->assertCount(1, $messages);
        $this->assertCount(1, $messages->first()->getEnvelope()->getRecipients());

        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'relay-recipient@example.com',
            'recipient_name' => 'Rita Recipient',
            'recipient_type' => 'to',
            'sender_email' => 'relay-sender@example.com',
            'sender_name' => 'Iron Gym',
            'subject' => 'Payment received',
            'source_type' => EmailLog::SOURCE_RELAY,
            'status' => EmailLog::STATUS_SENT,
        ]);
        // The bounced address was left off the envelope, so it must not show
        // in Mail History as sent.
        $this->assertDatabaseMissing('email_logs', [
            'recipient_email' => 'relay-bounced@example.com',
            'status' => EmailLog::STATUS_SENT,
        ]);
    }

    #[Test]
    public function admin_mail_relay_endpoint_does_not_link_context_ids_that_do_not_exist_locally(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'array');
        config()->set('mail.mailers.cluster_relay.admin_mailer', 'array');

        app(MailManager::class)->forgetMailers();

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $email = (new Email())
            ->from('relay-sender@example.com')
            ->to('relay-recipient@example.com')
            ->subject('Cluster relay foreign ids')
            ->text('Relay test body');

        // A client node relays with gym_id/user_id from ITS database; those
        // rows don't exist on the admin node and must not be linked (the
        // insert used to hit the email_logs user FK and 500 the relay).
        $response = $this->postJson('/api/internal/mail/relay', [
            'raw_mime_base64' => base64_encode($email->toString()),
            'envelope' => [
                'sender' => 'relay-sender@example.com',
                'recipients' => ['relay-recipient@example.com'],
            ],
            'context' => [
                'gym_id' => 424242,
                'user_id' => 424243,
            ],
        ]);

        $response->assertOk();
        $response->assertJson(['success' => true]);

        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'relay-recipient@example.com',
            'gym_id' => null,
            'user_id' => null,
            'source_type' => EmailLog::SOURCE_RELAY,
            'status' => EmailLog::STATUS_SENT,
        ]);
    }

    #[Test]
    public function admin_mail_relay_endpoint_can_fall_back_to_a_structured_email_message(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'email_only');
        config()->set('mail.mailers.cluster_relay.admin_mailer', 'email_only');
        config()->set('mail.mailers.email_only', [
            'transport' => 'email_only',
        ]);

        Mail::extend('email_only', function (): ClusterMailRelayEmailOnlyTransport {
            return new ClusterMailRelayEmailOnlyTransport();
        });

        app(MailManager::class)->forgetMailers();

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $email = (new Email())
            ->from('relay-sender@example.com')
            ->to('relay-recipient@example.com')
            ->subject('Cluster relay structured fallback')
            ->html('<p>Relay <strong>HTML</strong> body</p>')
            ->text('Relay text body');

        $response = $this->postJson('/api/internal/mail/relay', [
            'raw_mime_base64' => base64_encode($email->toString()),
            'envelope' => [
                'sender' => 'relay-sender@example.com',
                'recipients' => ['relay-recipient@example.com'],
            ],
            'message' => [
                'subject' => 'Cluster relay structured fallback',
                'from' => [['email' => 'relay-sender@example.com', 'name' => null]],
                'to' => [['email' => 'relay-recipient@example.com', 'name' => null]],
                'cc' => [],
                'bcc' => [],
                'reply_to' => [],
                'html_body' => '<p>Relay <strong>HTML</strong> body</p>',
                'text_body' => 'Relay text body',
            ],
        ]);

        $response->assertOk();
        $response->assertJson(['success' => true]);

        /** @var ClusterMailRelayEmailOnlyTransport $transport */
        $transport = app(MailManager::class)->mailer('email_only')->getSymfonyTransport();
        $messages = $transport->messages();

        $this->assertCount(1, $messages);
        $this->assertSame(Email::class, $transport->lastOriginalMessageClass());
        $this->assertSame('Cluster relay structured fallback', $messages->first()->getOriginalMessage()->getSubject());
    }

    #[Test]
    public function admin_mail_relay_endpoint_assigns_a_subject_fallback_when_structured_payload_subject_is_blank(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'email_only');
        config()->set('mail.mailers.cluster_relay.admin_mailer', 'email_only');
        config()->set('mail.mailers.email_only', [
            'transport' => 'email_only',
        ]);

        Mail::extend('email_only', function (): ClusterMailRelayEmailOnlyTransport {
            return new ClusterMailRelayEmailOnlyTransport();
        });

        app(MailManager::class)->forgetMailers();

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $response = $this->postJson('/api/internal/mail/relay', [
            'envelope' => [
                'sender' => 'noreply@example.com',
                'recipients' => ['relay-recipient@example.com'],
            ],
            'message' => [
                'subject' => '',
                'from' => [['email' => 'noreply@example.com', 'name' => 'i4i Gym']],
                'to' => [['email' => 'relay-recipient@example.com', 'name' => null]],
                'cc' => [],
                'bcc' => [],
                'reply_to' => [],
                'html_body' => '<p>Relay <strong>HTML</strong> body</p>',
                'text_body' => 'Relay text body',
            ],
        ]);

        $response->assertOk();
        $response->assertJson(['success' => true]);

        /** @var ClusterMailRelayEmailOnlyTransport $transport */
        $transport = app(MailManager::class)->mailer('email_only')->getSymfonyTransport();
        $messages = $transport->messages();

        $this->assertCount(1, $messages);
        $this->assertSame('Update from i4i Gym', $messages->first()->getOriginalMessage()->getSubject());
    }

    #[Test]
    public function admin_mail_relay_endpoint_normalizes_smtp_envelope_sender_to_authenticated_username(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'smtp_strict');
        config()->set('mail.mailers.cluster_relay.admin_mailer', 'smtp_strict');
        config()->set('mail.mailers.smtp_strict', [
            'transport' => 'smtp_strict',
            'username' => 'noreply@gyms.software',
        ]);

        Mail::extend('smtp_strict', function (array $config = []): ClusterMailRelayStrictSenderTransport {
            return new ClusterMailRelayStrictSenderTransport((string) ($config['username'] ?? ''));
        });

        app(MailManager::class)->forgetMailers();

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $email = (new Email())
            ->from('no-reply@gyms.software')
            ->to('relay-recipient@example.com')
            ->subject('Cluster relay smtp sender normalization')
            ->text('Relay test body');

        $response = $this->postJson('/api/internal/mail/relay', [
            'raw_mime_base64' => base64_encode($email->toString()),
            'envelope' => [
                'sender' => 'no-reply@gyms.software',
                'recipients' => ['relay-recipient@example.com'],
            ],
            'message' => [
                'subject' => 'Cluster relay smtp sender normalization',
                'from' => [['email' => 'no-reply@gyms.software', 'name' => null]],
                'to' => [['email' => 'relay-recipient@example.com', 'name' => null]],
                'text_body' => 'Relay test body',
            ],
        ]);

        $response->assertOk();
        $response->assertJson(['success' => true]);

        /** @var ClusterMailRelayStrictSenderTransport $transport */
        $transport = app(MailManager::class)->mailer('smtp_strict')->getSymfonyTransport();
        $messages = $transport->messages();

        $this->assertCount(1, $messages);

        $sent = $messages->first();
        $this->assertSame('noreply@gyms.software', $sent->getEnvelope()->getSender()->getAddress());
        $this->assertSame('noreply@gyms.software', $sent->getOriginalMessage()->getFrom()[0]->getAddress());
        $this->assertSame('no-reply@gyms.software', $sent->getOriginalMessage()->getReplyTo()[0]->getAddress());
    }

    #[Test]
    public function admin_mail_relay_endpoint_does_not_set_placeholder_reply_to_when_requested_sender_is_example_domain(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'smtp_strict');
        config()->set('mail.mailers.cluster_relay.admin_mailer', 'smtp_strict');
        config()->set('mail.mailers.smtp_strict', [
            'transport' => 'smtp_strict',
            'username' => 'noreply@gyms.software',
        ]);

        Mail::extend('smtp_strict', function (array $config = []): ClusterMailRelayStrictSenderTransport {
            return new ClusterMailRelayStrictSenderTransport((string) ($config['username'] ?? ''));
        });

        app(MailManager::class)->forgetMailers();

        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $email = (new Email())
            ->from('hello@example.com')
            ->to('relay-recipient@example.com')
            ->subject('Cluster relay placeholder reply-to suppression')
            ->text('Relay test body');

        $response = $this->postJson('/api/internal/mail/relay', [
            'raw_mime_base64' => base64_encode($email->toString()),
            'envelope' => [
                'sender' => 'hello@example.com',
                'recipients' => ['relay-recipient@example.com'],
            ],
            'message' => [
                'subject' => 'Cluster relay placeholder reply-to suppression',
                'from' => [['email' => 'hello@example.com', 'name' => null]],
                'to' => [['email' => 'relay-recipient@example.com', 'name' => null]],
                'text_body' => 'Relay test body',
            ],
        ]);

        $response->assertOk();
        $response->assertJson(['success' => true]);

        /** @var ClusterMailRelayStrictSenderTransport $transport */
        $transport = app(MailManager::class)->mailer('smtp_strict')->getSymfonyTransport();
        $messages = $transport->messages();

        $this->assertCount(1, $messages);

        $sent = $messages->first();
        $this->assertSame('noreply@gyms.software', $sent->getEnvelope()->getSender()->getAddress());
        $this->assertSame('noreply@gyms.software', $sent->getOriginalMessage()->getFrom()[0]->getAddress());
        $this->assertCount(0, $sent->getOriginalMessage()->getReplyTo());
    }

    private function seedClientNode(string $uuid): void
    {
        ServerNode::query()->create([
            'uuid' => $uuid,
            'name' => 'Client Node',
            'url' => 'https://client.example',
            'region' => 'lon1',
            'api_token_hash' => bcrypt('client-node-token'),
            'api_token_encrypted' => encrypt('client-node-token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
    }

    private function seedAdminNode(string $uuid): void
    {
        ServerNode::query()->create([
            'uuid' => $uuid,
            'name' => 'Admin Node',
            'url' => 'https://admin.example',
            'region' => 'lon1',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
    }
}

class ClusterMailRelayEmailOnlyTransport extends AbstractTransport
{
    /** @var array<int, SentMessage> */
    private array $messages = [];

    protected function doSend(SentMessage $message): void
    {
        if (!$message->getOriginalMessage() instanceof Message) {
            throw new TransportException('Structured message required.');
        }

        $this->messages[] = $message;
    }

    /**
     * @return \Illuminate\Support\Collection<int, SentMessage>
     */
    public function messages()
    {
        return collect($this->messages);
    }

    public function lastOriginalMessageClass(): ?string
    {
        $last = end($this->messages);

        return $last instanceof SentMessage ? $last->getOriginalMessage()::class : null;
    }

    public function __toString(): string
    {
        return 'email_only';
    }
}

class ClusterMailRelayStrictSenderTransport extends AbstractTransport
{
    /** @var array<int, SentMessage> */
    private array $messages = [];

    public function __construct(
        private readonly string $expectedSender,
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $expected = strtolower(trim($this->expectedSender));
        $sender = $message->getEnvelope()->getSender();
        $actual = strtolower(trim((string) ($sender?->getAddress() ?? '')));

        if ($expected === '' || $actual !== $expected) {
            throw new TransportException("Expected sender {$expected} but got {$actual}");
        }

        $this->messages[] = $message;
    }

    /**
     * @return \Illuminate\Support\Collection<int, SentMessage>
     */
    public function messages()
    {
        return collect($this->messages);
    }

    public function __toString(): string
    {
        return 'smtp_strict';
    }
}
