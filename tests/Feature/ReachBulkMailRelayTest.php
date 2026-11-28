<?php

namespace Tests\Feature;

use App\Exceptions\EmailDeliveryBlockedException;
use App\Http\Middleware\ValidateInternalApiRequest;
use App\Mail\ReachAutomationMail;
use App\Mail\ReachCampaignMail;
use App\Models\EmailSuppression;
use App\Models\ServerNode;
use App\Services\EmailRecipientComplianceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * An unsubscribe stops Reach email (campaigns and automations) whether the
 * email is sent on the node itself or relayed through the admin node.
 */
class ReachBulkMailRelayTest extends TestCase
{
    use RefreshDatabase;

    private function useClientRelay(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', 'client-node-uuid');
        config()->set('cluster.admin_url', 'https://admin.example');
        config()->set('cluster.admin_node_uuid', 'admin-node-uuid');

        foreach (['client-node-uuid' => false, 'admin-node-uuid' => true] as $uuid => $isAdmin) {
            ServerNode::query()->create([
                'uuid' => $uuid,
                'name' => $isAdmin ? 'Admin Node' : 'Client Node',
                'url' => $isAdmin ? 'https://admin.example' : 'https://client.example',
                'region' => 'lon1',
                'api_token_hash' => bcrypt($uuid.'-token'),
                'api_token_encrypted' => encrypt($uuid.'-token'),
                'is_admin_node' => $isAdmin,
                'is_default_assignment' => false,
                'status' => 'active',
                'health_status' => 'healthy',
            ]);
        }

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
    }

    /**
     * The "bulk" flag of the one relay request sent.
     */
    private function relayedBulkFlag(): mixed
    {
        $flags = Http::recorded()
            ->filter(fn (array $pair): bool => str_starts_with($pair[0]->url(), 'https://admin.example/api/internal/mail/relay'))
            ->map(fn (array $pair): mixed => data_get($pair[0]->data(), 'context.bulk', 'missing'))
            ->values();

        $this->assertCount(1, $flags);

        return $flags->first();
    }

    #[Test]
    public function a_relayed_reach_automation_email_is_flagged_as_bulk(): void
    {
        $this->useClientRelay();

        Mail::to('member@example.com')->send(new ReachAutomationMail('Your membership has ended', '<p>We hope to see you again.</p>'));

        $this->assertTrue($this->relayedBulkFlag());
    }

    #[Test]
    public function a_relayed_reach_campaign_without_an_unsubscribe_link_is_flagged_as_bulk(): void
    {
        $this->useClientRelay();

        Mail::to('member@example.com')->send(new ReachCampaignMail('Spring offer', '<p>Half price PT.</p>'));

        $this->assertTrue($this->relayedBulkFlag());
    }

    #[Test]
    public function a_relayed_account_email_is_not_flagged_as_bulk(): void
    {
        $this->useClientRelay();

        Mail::raw('Use this link to reset your password.', function ($message): void {
            $message->to('member@example.com')->subject('Reset your password');
        });

        $this->assertFalse($this->relayedBulkFlag());
    }

    private function postRelay(array $context): \Illuminate\Testing\TestResponse
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'array');
        config()->set('mail.mailers.cluster_relay.admin_mailer', 'array');
        app(MailManager::class)->forgetMailers();
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $email = (new Email())
            ->from('relay-sender@example.com')
            ->to('member@example.com')
            ->subject('Relayed email')
            ->text('Relayed body');

        return $this->postJson('/api/internal/mail/relay', array_filter([
            'raw_mime_base64' => base64_encode($email->toString()),
            'envelope' => [
                'sender' => 'relay-sender@example.com',
                'recipients' => ['member@example.com'],
            ],
            'context' => $context,
        ], fn ($value) => $value !== []));
    }

    #[Test]
    public function the_admin_node_blocks_relayed_mail_from_an_older_client_that_sends_no_bulk_flag(): void
    {
        app(EmailRecipientComplianceService::class)
            ->suppress('member@example.com', EmailSuppression::REASON_UNSUBSCRIBE, 'test');

        $this->postRelay(['source_type' => 'relay', 'email_type' => 'transactional'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    #[Test]
    public function the_admin_node_still_delivers_relayed_account_email_to_someone_who_unsubscribed(): void
    {
        app(EmailRecipientComplianceService::class)
            ->suppress('member@example.com', EmailSuppression::REASON_UNSUBSCRIBE, 'test');

        $this->postRelay(['source_type' => 'relay', 'email_type' => 'transactional', 'bulk' => false])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    #[Test]
    public function a_relayed_reach_campaign_sends_its_unsubscribe_headers_to_the_admin_node(): void
    {
        $this->useClientRelay();

        Mail::to('member@example.com')->send(new ReachCampaignMail(
            'Spring offer',
            '<p>Half price PT.</p>',
            'https://gym.example/unsubscribe?sig=abc',
        ));

        $relayed = Http::recorded()
            ->filter(fn (array $pair): bool => str_starts_with($pair[0]->url(), 'https://admin.example/api/internal/mail/relay'))
            ->map(fn (array $pair): array => collect((array) data_get($pair[0]->data(), 'message.headers', []))
                ->mapWithKeys(fn (array $header): array => [$header['name'] => $header['value']])
                ->all())
            ->values();

        $this->assertCount(1, $relayed);
        $this->assertSame('<https://gym.example/unsubscribe?sig=abc>', $relayed[0]['List-Unsubscribe'] ?? null);
        $this->assertSame('List-Unsubscribe=One-Click', $relayed[0]['List-Unsubscribe-Post'] ?? null);
    }

    #[Test]
    public function the_admin_node_keeps_relayed_unsubscribe_headers_and_drops_unknown_ones(): void
    {
        // Gmail and Yahoo want List-Unsubscribe on bulk mail. The structured
        // relay rebuilds the email, so the admin node has to put it back.
        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'array');
        config()->set('mail.mailers.cluster_relay.admin_mailer', 'array');
        app(MailManager::class)->forgetMailers();
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $this->postJson('/api/internal/mail/relay', [
            'envelope' => [
                'sender' => 'relay-sender@example.com',
                'recipients' => ['member@example.com'],
            ],
            'message' => [
                'from' => [['email' => 'relay-sender@example.com', 'name' => 'Gym']],
                'to' => [['email' => 'member@example.com', 'name' => null]],
                'subject' => 'Spring offer',
                'html_body' => '<p>Half price PT.</p>',
                'headers' => [
                    ['name' => 'List-Unsubscribe', 'value' => '<https://gym.example/unsubscribe?sig=abc>'],
                    ['name' => 'List-Unsubscribe-Post', 'value' => 'List-Unsubscribe=One-Click'],
                    ['name' => 'Bcc', 'value' => 'someone-else@example.com'],
                    ['name' => 'X-Anything', 'value' => "one\r\nBcc: sneaky@example.com"],
                    'not-a-header',
                ],
            ],
            'context' => ['source_type' => 'relay', 'bulk' => true],
        ])->assertOk()->assertJsonPath('success', true);

        $messages = app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        /** @var Email $sent */
        $sent = $messages->first()->getOriginalMessage();
        $headers = $sent->getHeaders();

        $this->assertSame('<https://gym.example/unsubscribe?sig=abc>', $headers->getHeaderBody('List-Unsubscribe'));
        $this->assertSame('List-Unsubscribe=One-Click', $headers->getHeaderBody('List-Unsubscribe-Post'));
        $this->assertSame([], $sent->getBcc());
        $this->assertFalse($headers->has('X-Anything'));
        $this->assertSame(['member@example.com'], array_map(
            fn ($address): string => $address->getAddress(),
            $messages->first()->getEnvelope()->getRecipients(),
        ));
    }

    #[Test]
    public function the_admin_node_blocks_relayed_bulk_mail_to_someone_who_unsubscribed(): void
    {
        app(EmailRecipientComplianceService::class)
            ->suppress('member@example.com', EmailSuppression::REASON_UNSUBSCRIBE, 'test');

        $this->postRelay(['source_type' => 'relay', 'bulk' => true])
            ->assertStatus(422);
    }

    #[Test]
    public function a_relay_the_admin_node_refuses_for_blocked_addresses_is_reported_as_blocked(): void
    {
        // Registered before useClientRelay(), so this answer wins. A campaign
        // send gives up at once on a blocked address instead of retrying.
        Http::fake([
            'https://admin.example/api/internal/mail/relay*' => Http::response([
                'success' => false,
                'message' => 'All recipients are suppressed or unverified.',
                'blocked_recipients' => [['email' => 'member@example.com', 'reason' => 'suppressed']],
            ], 422),
        ]);
        $this->useClientRelay();

        try {
            Mail::to('member@example.com')->send(new ReachCampaignMail('Spring offer', '<p>Half price PT.</p>'));
            $this->fail('The refused relay should have thrown.');
        } catch (EmailDeliveryBlockedException $e) {
            $this->assertStringContainsString('All recipients are suppressed or unverified.', $e->getMessage());
        }
    }

    #[Test]
    public function a_relay_the_admin_node_fails_to_send_is_not_reported_as_blocked(): void
    {
        // A mail server fault on the admin node may clear up, so a campaign
        // send tries this one again.
        Http::fake([
            'https://admin.example/api/internal/mail/relay*' => Http::response([
                'success' => false,
                'message' => 'Admin mail send failed: Connection timed out.',
            ], 502),
        ]);
        $this->useClientRelay();

        try {
            Mail::to('member@example.com')->send(new ReachCampaignMail('Spring offer', '<p>Half price PT.</p>'));
            $this->fail('The failed relay should have thrown.');
        } catch (TransportException $e) {
            $this->assertNotInstanceOf(EmailDeliveryBlockedException::class, $e);
        }
    }
}
