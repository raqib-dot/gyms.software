<?php

namespace Tests\Feature;

use App\Jobs\ProcessReachInboundEmailJob;
use App\Models\ReachConversationIngressEvent;
use App\Models\Setting;
use App\Services\Pop3Client;
use App\Services\ReachInboundEmailIngestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FakePop3Client extends Pop3Client
{
    /** @var array<int,string> */
    public array $messages = [];

    /** @var array<int,int> */
    public array $deleted = [];

    /** @var array<int,string> */
    public array $logins = [];

    public bool $quitCalled = false;

    public function connect(string $host, int $port = 995, int $timeoutSeconds = 15): void
    {
    }

    public function login(string $username, string $password): void
    {
        $this->logins[] = $username;
    }

    public function listMessages(): array
    {
        return array_map(strlen(...), $this->messages);
    }

    public function retrieve(int $number): string
    {
        return $this->messages[$number];
    }

    public function delete(int $number): void
    {
        $this->deleted[] = $number;
    }

    public function quit(): void
    {
        $this->quitCalled = true;
    }
}

class PullMailcowInboundEmailCommandTest extends TestCase
{
    use RefreshDatabase;

    private function configurePlatformInbound(): void
    {
        config()->set('cluster.node_role', 'admin');

        Setting::set('mail.inbound_provider', 'mailcow');
        Setting::set('mail.mailcow.inbound.platform_domain', 'reply.gyms.software');
        Setting::set('mail.mailcow.inbound.mx_host', 'mail.gyms.software');
        Setting::set('mail.mailcow.inbound.platform_provisioning', [
            'status' => 'provisioned',
            'domain' => 'reply.gyms.software',
            'reply_mailbox' => 'reply@reply.gyms.software',
        ], 'json');
    }

    private function rawMime(string $messageId): string
    {
        return implode("\r\n", [
            "Message-ID: <{$messageId}@example.com>",
            'From: Member <member@example.com>',
            'To: Reply <reply@reply.gyms.software>',
            "Subject: Pulled inbound test {$messageId}",
            '',
            'Hello from the mailbox.',
        ]);
    }

    #[Test]
    public function it_pulls_mailbox_messages_into_ingress_events_and_deletes_them(): void
    {
        Bus::fake();
        $this->configurePlatformInbound();

        $client = new FakePop3Client;
        $client->messages = [
            1 => $this->rawMime('pulled-1'),
            2 => $this->rawMime('pulled-2'),
        ];
        $this->app->bind(Pop3Client::class, fn () => $client);

        $this->artisan('reach:pull-mailcow-inbound')
            ->expectsOutputToContain('Pulled 2 inbound message(s).')
            ->assertSuccessful();

        $this->assertSame(['reply@reply.gyms.software'], $client->logins);
        $this->assertSame([1, 2], $client->deleted);
        $this->assertTrue($client->quitCalled);

        $this->assertDatabaseCount('reach_conversation_ingress_events', 2);
        $this->assertDatabaseHas('reach_conversation_ingress_events', [
            'scope' => 'platform',
            'route_status' => 'active',
            'recipient_email' => 'reply@reply.gyms.software',
        ]);

        Bus::assertDispatchedTimes(ProcessReachInboundEmailJob::class, 2);
    }

    #[Test]
    public function it_pulls_nothing_when_the_platform_inbox_is_not_provisioned(): void
    {
        Bus::fake();
        config()->set('cluster.node_role', 'admin');
        Setting::set('mail.inbound_provider', 'mailcow');
        Setting::set('mail.mailcow.inbound.mx_host', 'mail.gyms.software');

        $client = new FakePop3Client;
        $client->messages = [1 => $this->rawMime('never-pulled')];
        $this->app->bind(Pop3Client::class, fn () => $client);

        $this->artisan('reach:pull-mailcow-inbound')
            ->expectsOutputToContain('Pulled 0 inbound message(s).')
            ->assertSuccessful();

        $this->assertSame([], $client->logins);
        $this->assertDatabaseCount('reach_conversation_ingress_events', 0);
        Bus::assertNotDispatched(ProcessReachInboundEmailJob::class);
    }

    #[Test]
    public function it_keeps_the_message_on_the_server_when_ingest_fails(): void
    {
        Bus::fake();
        $this->configurePlatformInbound();

        $client = new FakePop3Client;
        $client->messages = [1 => $this->rawMime('kept-on-failure')];
        $this->app->bind(Pop3Client::class, fn () => $client);
        $this->mock(\App\Services\ReachInboundEmailIngestService::class)
            ->shouldReceive('ingest')
            ->andThrow(new \RuntimeException('Storage unavailable.'));

        $this->artisan('reach:pull-mailcow-inbound')
            ->expectsOutputToContain('Pulled 0 inbound message(s).')
            ->assertSuccessful();

        $this->assertSame([], $client->deleted);
        $this->assertTrue($client->quitCalled);
    }

    #[Test]
    public function an_email_with_an_overlong_message_id_or_address_is_taken_and_the_mailbox_moves_on(): void
    {
        Bus::fake();
        $this->configurePlatformInbound();

        $longMessageId = str_repeat('x', 300).'@example.com';
        $longAddress = str_repeat('a', 300).'@example.com';

        $client = new FakePop3Client;
        $client->messages = [
            1 => implode("\r\n", [
                "Message-ID: <{$longMessageId}>",
                'From: Someone <someone@example.com>',
                "To: {$longAddress}, Reply <reply@reply.gyms.software>",
                'Subject: Long headers',
                '',
                'Hello.',
            ]),
            2 => $this->rawMime('after-the-long-one'),
        ];
        $this->app->bind(Pop3Client::class, fn () => $client);

        $this->artisan('reach:pull-mailcow-inbound')
            ->expectsOutputToContain('Pulled 2 inbound message(s).')
            ->assertSuccessful();

        $this->assertSame([1, 2], $client->deleted);
        $this->assertDatabaseCount('reach_conversation_ingress_events', 2);
        $this->assertDatabaseHas('reach_conversation_ingress_events', [
            'provider_message_id' => 'message-id-'.hash('sha256', $longMessageId),
            'recipient_email' => 'reply@reply.gyms.software',
        ]);
    }

    #[Test]
    public function a_failed_save_leaves_no_copy_of_the_email_on_disk(): void
    {
        Bus::fake();
        Storage::fake('local');
        $this->configurePlatformInbound();

        ReachConversationIngressEvent::saving(function (): void {
            throw new \RuntimeException('Database refused the row.');
        });

        $client = new FakePop3Client;
        $client->messages = [1 => $this->rawMime('refused-by-database')];
        $this->app->bind(Pop3Client::class, fn () => $client);

        $this->artisan('reach:pull-mailcow-inbound')->assertSuccessful();

        $this->assertSame([], $client->deleted);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    #[Test]
    public function an_email_that_keeps_failing_is_tried_once_an_hour_and_the_rest_still_come_through(): void
    {
        Bus::fake();
        $this->configurePlatformInbound();

        $client = new FakePop3Client;
        $client->messages = [
            1 => $this->rawMime('poison'),
            2 => $this->rawMime('behind-the-poison'),
        ];
        $this->app->bind(Pop3Client::class, fn () => $client);

        $tries = ['poison' => 0, 'behind' => 0];
        $this->mock(ReachInboundEmailIngestService::class)
            ->shouldReceive('ingest')
            ->andReturnUsing(function (string $rawMime) use (&$tries): array {
                if (str_contains($rawMime, '<poison@example.com>')) {
                    $tries['poison']++;

                    throw new \RuntimeException('Cannot take this one.');
                }

                $tries['behind']++;

                return ['queued' => true, 'event' => new ReachConversationIngressEvent, 'message' => 'Queued for processing.'];
            });

        // Three runs in a row fail on the first email and stop there.
        for ($run = 0; $run < 3; $run++) {
            $this->artisan('reach:pull-mailcow-inbound')->assertSuccessful();
        }
        $this->assertSame(3, $tries['poison']);
        $this->assertSame([], $client->deleted);

        // Then it is passed over, and the email behind it is taken.
        $this->artisan('reach:pull-mailcow-inbound')->assertSuccessful();
        $this->assertSame(3, $tries['poison']);
        $this->assertSame(1, $tries['behind']);
        $this->assertSame([2], $client->deleted);

        // It stays in the mailbox and is tried again an hour later.
        $this->travel(61)->minutes();
        $this->artisan('reach:pull-mailcow-inbound')->assertSuccessful();
        $this->assertSame(4, $tries['poison']);
    }
}
