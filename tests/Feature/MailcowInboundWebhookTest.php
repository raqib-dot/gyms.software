<?php

namespace Tests\Feature;

use App\Jobs\ProcessReachInboundEmailJob;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MailcowInboundWebhookTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function valid_signed_mailcow_inbound_requests_are_queued_for_processing(): void
    {
        Bus::fake();
        config()->set('cluster.node_role', 'admin');

        Setting::set('mail.inbound_provider', 'mailcow');
        Setting::set('mail.mailcow.inbound.platform_domain', 'reply.gyms.software');
        Setting::set('mail.mailcow.inbound.mx_host', 'mail.gyms.software');
        Setting::set('mail.mailcow.inbound.webhook_secret', 'mailcow-secret', 'encrypted');

        $rawMime = implode("\r\n", [
            'Message-ID: <mailcow-message-123@example.com>',
            'From: Member <member@example.com>',
            'To: Reply <reply@reply.gyms.software>',
            'Subject: Mailcow inbound test',
            '',
            'Hello from Mailcow.',
        ]);

        $payload = [
            'provider_message_id' => 'mailcow-message-123',
            'raw_mime_base64' => base64_encode($rawMime),
            'mail' => [
                'source' => 'member@example.com',
                'destination' => ['reply@reply.gyms.software'],
            ],
        ];

        $headers = $this->mailcowSignatureHeaders('/api/internal/mailcow/inbound', $payload, 'mailcow-secret');

        $response = $this->withHeaders($headers)->postJson('/api/internal/mailcow/inbound', $payload);

        $response->assertOk()->assertJson([
            'success' => true,
            'queued' => true,
        ]);

        Bus::assertDispatched(ProcessReachInboundEmailJob::class);

        $this->assertDatabaseHas('reach_conversation_ingress_events', [
            'provider_message_id' => 'mailcow-message-123',
            'scope' => 'platform',
            'route_status' => 'active',
            'recipient_email' => 'reply@reply.gyms.software',
            'bucket' => 'local-mailcow',
        ]);
    }

    #[Test]
    public function mailcow_inbound_requests_are_rejected_when_webhook_secret_is_missing(): void
    {
        Bus::fake();

        $payload = [
            'provider_message_id' => 'mailcow-message-disabled',
            'raw_mime_base64' => base64_encode("Subject: Disabled\r\n\r\nNo route."),
            'mail' => [
                'destination' => ['reply@reply.gyma.com'],
            ],
        ];

        $headers = $this->mailcowSignatureHeaders('/api/internal/mailcow/inbound', $payload, 'mailcow-secret');

        $response = $this->withHeaders($headers)->postJson('/api/internal/mailcow/inbound', $payload);

        $response->assertStatus(503)->assertJson([
            'success' => false,
        ]);

        Bus::assertNotDispatched(ProcessReachInboundEmailJob::class);
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array<string,string>
     */
    private function mailcowSignatureHeaders(string $path, array $payload, string $secret): array
    {
        $timestamp = (string) time();
        $body = json_encode($payload);
        $bodyHash = hash('sha256', (string) $body);
        $signature = hash_hmac('sha256', 'POST.'.$path.'.'.$bodyHash.'.'.$timestamp, $secret);

        return [
            'X-Mailcow-Inbound-Timestamp' => $timestamp,
            'X-Mailcow-Inbound-Signature' => $signature,
        ];
    }
}
