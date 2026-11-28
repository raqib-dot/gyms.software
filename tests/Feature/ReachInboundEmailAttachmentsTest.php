<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Jobs\ProcessReachInboundEmailJob;
use App\Models\ClusterSyncJob;
use App\Models\Gym;
use App\Models\ReachConversationAttachment;
use App\Models\ReachConversationIngressEvent;
use App\Models\ReachConversationMessage;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Services\InboundRawMimeStorageService;
use App\Services\ReachConversationAliasService;
use App\Services\ReachConversationMailboxService;
use App\Services\ServerConnector;
use App\Services\TenantContext;
use App\Support\ReachInboundAttachments;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReachInboundEmailAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURES = __DIR__.'/../Fixtures/mail/';

    private const SYNC_PATH = '/api/internal/reach/conversations/inbound-sync';

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::preventStrayRequests();
        Event::listen(MessageLogged::class, function (MessageLogged $message): void {
            $this->logged[] = $message;
        });
    }

    protected function tearDown(): void
    {
        TenantContext::clearCurrentGym();

        parent::tearDown();
    }

    #[Test]
    public function the_admin_node_stores_an_emailed_pdf_and_image_privately_with_their_bytes(): void
    {
        config()->set('cluster.node_role', 'admin');
        Setting::set('mail.mailcow.inbound.platform_domain', 'reply.gyms.software');

        $event = $this->ingressEvent($this->fixture('pdf-and-image.eml'), 'mailcow-attachments-admin');

        app()->call([new ProcessReachInboundEmailJob($event->id), 'handle']);

        $this->assertSame('processed', $event->fresh()->status);

        $attachments = ReachConversationAttachment::query()->withoutGlobalScope('gym')->orderBy('id')->get();
        $this->assertCount(2, $attachments);
        [$pdf, $image] = $attachments->all();

        $this->assertSame('local', $pdf->disk);
        $this->assertMatchesRegularExpression('#^reach/conversations/[0-9a-f-]{36}/[0-9a-f-]{36}/[0-9a-f-]{36}\.pdf$#', $pdf->path);
        $this->assertSame($this->fixture('membership-form.pdf'), Storage::disk('local')->get($pdf->path));
        $this->assertSame('Membership form.pdf', $pdf->filename);
        $this->assertSame('application/pdf', $pdf->mime_type);
        $this->assertSame(strlen($this->fixture('membership-form.pdf')), (int) $pdf->size);
        $this->assertFalse($pdf->is_inline);

        $this->assertSame('local', $image->disk);
        $this->assertStringEndsWith('.png', $image->path);
        $this->assertSame($this->fixture('photo.png'), Storage::disk('local')->get($image->path));
        $this->assertSame('photo.png', $image->filename);
        $this->assertSame('image/png', $image->mime_type);
        $this->assertTrue($image->is_inline);
        $this->assertSame('photo@example.net', $image->content_id);

        $this->assertSame([], $this->droppedAttachmentLogs());
    }

    /**
     * Files over the size limits are covered in the parser's unit test: a
     * 10 MB fixture here would push the Feature suite, which is already near
     * its 512 MB limit by this point, past it.
     */
    #[Test]
    public function disallowed_attachments_are_dropped_and_logged_once(): void
    {
        config()->set('cluster.node_role', 'admin');
        Setting::set('mail.mailcow.inbound.platform_domain', 'reply.gyms.software');

        $event = $this->ingressEvent($this->mimeWith([
            ['Membership form.pdf', 'application/pdf', $this->fixture('membership-form.pdf')],
            ['setup.exe', 'application/octet-stream', "MZ\x90\x00".str_repeat("\x00", 60)],
            ['notes.txt', 'text/plain', "<!DOCTYPE html>\n<html><script>alert(1)</script></html>"],
        ]), 'mailcow-attachments-dropped');

        app()->call([new ProcessReachInboundEmailJob($event->id), 'handle']);

        $this->assertSame(
            ['Membership form.pdf'],
            ReachConversationAttachment::query()->withoutGlobalScope('gym')->pluck('filename')->all(),
        );
        $this->assertCount(1, Storage::disk('local')->allFiles('reach'));

        // Logged once each, by the job, with the ingress event to trace it.
        $logs = $this->droppedAttachmentLogs();
        $this->assertCount(2, $logs);
        $this->assertSame('warning', $logs[0]->level);
        $this->assertSame(['setup.exe', 'notes.txt'], array_column(array_column($logs, 'context'), 'filename'));
        $this->assertSame(
            [ReachInboundAttachments::REASON_TYPE_NOT_ALLOWED, ReachInboundAttachments::REASON_TYPE_NOT_ALLOWED],
            array_column(array_column($logs, 'context'), 'reason'),
        );
        $this->assertSame($event->id, $logs[0]->context['ingress_event_id']);

        $message = ReachConversationMessage::query()->withoutGlobalScope('gym')->firstOrFail();
        $this->assertSame(
            ['setup.exe', 'notes.txt'],
            array_column(data_get($message->metadata, 'dropped_attachments', []), 'filename'),
        );
    }

    #[Test]
    public function an_oversize_file_reaching_storage_is_dropped_and_logged_without_being_decoded(): void
    {
        $tooLong = str_repeat('A', ReachInboundAttachments::maxBase64Length() + 4);

        app(ReachConversationMailboxService::class)->persistInboundPayload([
            'scope' => ReachConversationMailboxService::SCOPE_PLATFORM,
            'recipient_email' => 'admin@reply.gyms.software',
            'from_email' => 'jamie.rivers@example.net',
            'subject' => 'Big scan',
            'text_body' => 'Scan attached.',
            'provider_message_id' => 'mailcow-oversize-storage',
            'attachments' => [
                ['filename' => 'scan.pdf', 'mime_type' => 'application/pdf', 'content_base64' => $tooLong],
                ['filename' => 'Membership form.pdf', 'mime_type' => 'application/pdf', 'content_base64' => base64_encode($this->fixture('membership-form.pdf'))],
            ],
        ]);
        unset($tooLong);

        $this->assertSame(
            ['Membership form.pdf'],
            ReachConversationAttachment::query()->withoutGlobalScope('gym')->pluck('filename')->all(),
        );

        $logs = $this->droppedAttachmentLogs();
        $this->assertCount(1, $logs);
        $this->assertSame('scan.pdf', $logs[0]->context['filename']);
        $this->assertSame(ReachInboundAttachments::REASON_TOO_LARGE, $logs[0]->context['reason']);
        $this->assertGreaterThan(ReachInboundAttachments::MAX_FILE_BYTES, $logs[0]->context['size']);
    }

    #[Test]
    public function a_gym_on_a_client_node_gets_the_files_in_the_sync_request_and_none_are_queued(): void
    {
        [$gym, $clientNode] = $this->gymOnClientNode();
        $sent = $this->fakeClientNode(up: true);

        $event = $this->ingressEvent($this->fixture('pdf-and-image.eml'), 'mailcow-attachments-client-up');

        app()->call([new ProcessReachInboundEmailJob($event->id), 'handle']);

        $event->refresh();
        $this->assertSame('processed', $event->status);
        $this->assertSame('remote_synced', $event->route_status);

        $syncs = array_values(array_filter($sent->calls, fn (array $call): bool => $call['path'] === self::SYNC_PATH));
        $this->assertCount(1, $syncs);
        $this->assertSame($clientNode->id, $syncs[0]['node']->id);
        $this->assertSame((string) $gym->uuid, $syncs[0]['data']['gym_uuid']);

        $files = $syncs[0]['data']['attachments'];
        $this->assertSame(['Membership form.pdf', 'photo.png'], array_column($files, 'filename'));
        $this->assertSame($this->fixture('membership-form.pdf'), base64_decode($files[0]['content_base64'], true));
        $this->assertSame($this->fixture('photo.png'), base64_decode($files[1]['content_base64'], true));

        $this->assertSame(0, ClusterSyncJob::query()->count());
    }

    #[Test]
    public function when_the_client_node_is_down_the_files_are_never_written_to_cluster_sync_jobs(): void
    {
        $this->gymOnClientNode();
        $this->fakeClientNode(up: false);

        $event = $this->ingressEvent($this->fixture('pdf-and-image.eml'), 'mailcow-attachments-client-down');

        try {
            app()->call([new ProcessReachInboundEmailJob($event->id), 'handle']);
            $this->fail('The job should fail so the queue retries it.');
        } catch (\RuntimeException) {
        }

        // The raw MIME stays for the retry, which re-reads the files from it.
        $event->refresh();
        $this->assertSame('failed', $event->status);
        $this->assertNull($event->raw_deleted_at);

        $rows = ClusterSyncJob::query()->get();
        $this->assertCount(1, $rows);
        $this->assertSame(ClusterSyncJob::STATUS_FAILED, $rows[0]->status);
        $this->assertSame([], $rows[0]->payload['attachments']);
        $this->assertStringNotContainsString('content_base64', json_encode($rows[0]->payload));
        $this->assertSame(
            ['Membership form.pdf', 'photo.png'],
            array_column($rows[0]->payload['metadata']['dropped_attachments'], 'filename'),
        );
    }

    #[Test]
    public function on_its_last_try_the_message_is_queued_without_its_files(): void
    {
        $this->gymOnClientNode();
        $this->fakeClientNode(up: false);

        $event = $this->ingressEvent($this->fixture('pdf-and-image.eml'), 'mailcow-attachments-last-try');
        $job = (new ProcessReachInboundEmailJob($event->id))->withFakeQueueInteractions();
        $job->job->attempts = $job->tries;

        try {
            app()->call([$job, 'handle']);
            $this->fail('A queued sync still fails the job, as it does for mail without files.');
        } catch (\RuntimeException) {
        }

        $queued = ClusterSyncJob::query()->where('status', ClusterSyncJob::STATUS_PENDING)->get();
        $this->assertCount(1, $queued);
        $this->assertSame([], $queued[0]->payload['attachments']);
        $this->assertSame(
            [ReachInboundAttachments::REASON_NOT_SYNCED, ReachInboundAttachments::REASON_NOT_SYNCED],
            array_column($queued[0]->payload['metadata']['dropped_attachments'], 'reason'),
        );
        $this->assertStringContainsString('the signed form and a photo', $queued[0]->payload['text_body']);

        foreach (ClusterSyncJob::query()->get() as $row) {
            $this->assertStringNotContainsString('content_base64', json_encode($row->payload));
        }
    }

    #[Test]
    public function a_failed_sync_without_files_is_queued_under_a_uuid_idempotency_key(): void
    {
        $this->gymOnClientNode();
        $this->fakeClientNode(up: false);

        $event = $this->ingressEvent($this->mimeWith([]), 'mailcow-no-files-client-down');

        for ($try = 1; $try <= 2; $try++) {
            try {
                app()->call([new ProcessReachInboundEmailJob($event->id), 'handle']);
                $this->fail('A queued sync still fails the job.');
            } catch (\RuntimeException) {
            }
        }

        $queued = ClusterSyncJob::query()->where('status', ClusterSyncJob::STATUS_PENDING)->get();
        $this->assertCount(2, $queued);
        $this->assertTrue(Str::isUuid((string) $queued[0]->idempotency_key));
        $this->assertSame($queued[0]->idempotency_key, $queued[1]->idempotency_key);
        $this->assertSame('See attached.', trim((string) $queued[0]->payload['text_body']));
    }

    #[Test]
    public function the_client_node_sync_endpoint_checks_each_file_again_before_storing_it(): void
    {
        $gym = Gym::factory()->create();
        config()->set('cluster.node_role', 'client');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)->postJson(self::SYNC_PATH, $this->syncPayload($gym, [
            [
                // A sender's path and a wrong declared type do not survive.
                'filename' => '..\\..\\Membership form.pdf',
                'mime_type' => 'text/html',
                'disposition' => 'attachment',
                'is_inline' => false,
                'content_base64' => base64_encode($this->fixture('membership-form.pdf')),
                'size' => 1,
            ],
            [
                'filename' => 'page.html',
                'mime_type' => 'text/html',
                'disposition' => 'attachment',
                'is_inline' => false,
                'content_base64' => base64_encode('<html><script>alert(1)</script></html>'),
                'size' => 38,
            ],
        ]));

        $response->assertOk()->assertJson(['success' => true]);

        $stored = ReachConversationAttachment::query()->withoutGlobalScope('gym')->get();
        $this->assertCount(1, $stored);
        $this->assertSame('Membership form.pdf', $stored[0]->filename);
        $this->assertSame('application/pdf', $stored[0]->mime_type);
        $this->assertSame(strlen($this->fixture('membership-form.pdf')), (int) $stored[0]->size);
        $this->assertStringEndsWith('.pdf', $stored[0]->path);
        $this->assertSame($this->fixture('membership-form.pdf'), Storage::disk('local')->get($stored[0]->path));

        $logs = $this->droppedAttachmentLogs();
        $this->assertCount(1, $logs);
        $this->assertSame('page.html', $logs[0]->context['filename']);
        $this->assertSame(ReachInboundAttachments::REASON_TYPE_NOT_ALLOWED, $logs[0]->context['reason']);
    }

    #[Test]
    public function the_client_node_sync_endpoint_refuses_more_files_than_one_message_may_carry(): void
    {
        $gym = Gym::factory()->create();
        config()->set('cluster.node_role', 'client');

        $file = [
            'filename' => 'note.txt',
            'mime_type' => 'text/plain',
            'disposition' => 'attachment',
            'is_inline' => false,
            'content_base64' => base64_encode("A note\n"),
            'size' => 7,
        ];

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson(self::SYNC_PATH, $this->syncPayload($gym, array_fill(0, ReachInboundAttachments::MAX_FILES + 1, $file)))
            ->assertStatus(422)
            ->assertJsonValidationErrors('attachments');

        $this->assertSame(0, ReachConversationMessage::query()->withoutGlobalScope('gym')->count());
    }

    #[Test]
    public function a_subject_and_sender_name_over_255_characters_are_cut_before_the_sync_so_the_client_node_takes_them(): void
    {
        [$gym] = $this->gymOnClientNode();
        $sent = $this->fakeClientNode(up: true);

        $subject = trim('Fwd: '.str_repeat('membership renewal notice ', 12));
        $name = trim(str_repeat('Accounts Payable Team ', 14));
        $messageId = '<'.str_repeat('a1b2c3d4e5', 30).'@example.net>';

        $event = $this->ingressEvent(implode("\r\n", [
            'From: "'.$name.'" <jamie.rivers@example.net>',
            'To: FLEX Fitness <hello@flexfitness.example>',
            'Subject: '.$subject,
            'Message-ID: '.$messageId,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Please see the notice below.',
        ]), 'mailcow-long-headers-client');

        app()->call([new ProcessReachInboundEmailJob($event->id), 'handle']);

        $this->assertSame('remote_synced', $event->refresh()->route_status);

        $syncs = array_values(array_filter($sent->calls, fn (array $call): bool => $call['path'] === self::SYNC_PATH));
        $this->assertCount(1, $syncs);
        $this->assertSame(mb_substr($subject, 0, 255), $syncs[0]['data']['subject']);
        $this->assertSame(mb_substr($name, 0, 255), $syncs[0]['data']['from_name']);
        // The parser hands the Message-ID over without its angle brackets.
        $this->assertSame(mb_substr(trim($messageId, '<>'), 0, 255), $syncs[0]['data']['message_id_header']);

        // What the admin node sends is what the client node accepts.
        TenantContext::clearCurrentGym();
        config()->set('cluster.node_role', 'client');
        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson(self::SYNC_PATH, $syncs[0]['data'])
            ->assertOk()
            ->assertJson(['success' => true]);
    }

    #[Test]
    public function the_client_node_sync_endpoint_stores_a_message_whose_message_id_is_over_255_characters(): void
    {
        $gym = Gym::factory()->create();
        config()->set('cluster.node_role', 'client');

        $messageId = '<'.str_repeat('a1b2c3d4e5', 30).'@example.net>';

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson(self::SYNC_PATH, $this->syncPayload($gym, []) + ['message_id_header' => $messageId])
            ->assertOk()
            ->assertJson(['success' => true]);

        $stored = ReachConversationMessage::query()->withoutGlobalScope('gym')->get();
        $this->assertCount(1, $stored);
        $this->assertSame(mb_substr($messageId, 0, 255), $stored[0]->message_id_header);
    }

    /**
     * @return array{0: Gym, 1: ServerNode}
     */
    private function gymOnClientNode(): array
    {
        config()->set('cluster.node_role', 'admin');

        $clientNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Europe 01',
            'url' => 'https://europe-01.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('client-token'),
            'api_token_encrypted' => encrypt('client-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gym = Gym::factory()->create([
            'is_active' => true,
            'custom_domain' => 'flexfitness.example',
            'settings' => [
                'mailcow' => [
                    'provisioning' => [
                        'status' => 'provisioned',
                        'domain' => 'flexfitness.example',
                        'mode' => ReachConversationAliasService::MODE_CATCH_ALL_DOMAIN,
                    ],
                ],
            ],
        ]);
        $gym->forceFill(['server_node_id' => $clientNode->id])->saveQuietly();

        return [$gym, $clientNode];
    }

    /**
     * Stands in for the client node: records each request, and answers
     * success when up or fails to connect when down. No network is used.
     */
    private function fakeClientNode(bool $up): object
    {
        $sent = new class
        {
            /** @var list<array{node: ServerNode, path: string, data: array<string,mixed>}> */
            public array $calls = [];
        };

        $this->mock(ServerConnector::class, function (MockInterface $mock) use ($sent, $up): void {
            $mock->shouldReceive('postToNode')->andReturnUsing(
                function (ServerNode $node, string $path, array $data = []) use ($sent, $up): ClientResponse {
                    $sent->calls[] = ['node' => $node, 'path' => $path, 'data' => $data];

                    if (! $up) {
                        throw new \RuntimeException('Connection refused');
                    }

                    return new ClientResponse(new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode(['success' => true])));
                }
            );
        });

        return $sent;
    }

    private function ingressEvent(string $rawMime, string $providerMessageId): ReachConversationIngressEvent
    {
        app()->instance(InboundRawMimeStorageService::class, new class($rawMime) extends InboundRawMimeStorageService
        {
            public function __construct(private readonly string $rawMime) {}

            public function fetchRawMime(ReachConversationIngressEvent $event): string
            {
                return $this->rawMime;
            }

            public function deleteRawMime(ReachConversationIngressEvent $event): void {}
        });

        return ReachConversationIngressEvent::query()->create([
            'provider_message_id' => $providerMessageId,
            'scope' => 'unknown',
            'status' => 'queued',
            'recipient_email' => 'hello@flexfitness.example',
            'bucket' => 'local-mailcow',
            'object_key' => 'mailcow/2026/09/26/'.$providerMessageId.'.eml',
            'spam_verdict' => 'PASS',
            'virus_verdict' => 'PASS',
            'mail_metadata' => [
                'source' => 'jamie.rivers@example.net',
                'destination' => ['hello@flexfitness.example'],
            ],
            'receipt_metadata' => [],
            'queued_at' => now(),
        ]);
    }

    /**
     * @param  list<array<string,mixed>>  $attachments
     * @return array<string,mixed>
     */
    private function syncPayload(Gym $gym, array $attachments): array
    {
        return [
            'provider_message_id' => 'mailcow-sync-'.Str::random(8),
            'gym_uuid' => (string) $gym->uuid,
            'scope' => 'gym',
            'recipient_email' => 'hello@flexfitness.example',
            'from_email' => 'jamie.rivers@example.net',
            'from_name' => 'Jamie Rivers',
            'subject' => 'Signed membership form',
            'text_body' => 'The signed form is attached.',
            'html_body' => '',
            'kind' => 'message',
            'attachments' => $attachments,
            'metadata' => [],
        ];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $files  [filename, declared type, bytes]
     */
    private function mimeWith(array $files): string
    {
        $boundary = 'test-boundary';
        $lines = [
            'From: Jamie Rivers <jamie.rivers@example.net>',
            'To: FLEX Fitness <hello@flexfitness.example>',
            'Subject: Files',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="'.$boundary.'"',
            '',
            '--'.$boundary,
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'See attached.',
            '',
        ];

        foreach ($files as [$filename, $type, $bytes]) {
            array_push(
                $lines,
                '--'.$boundary,
                'Content-Type: '.$type.'; name="'.$filename.'"',
                'Content-Disposition: attachment; filename="'.$filename.'"',
                'Content-Transfer-Encoding: base64',
                '',
                rtrim(chunk_split(base64_encode($bytes), 76, "\r\n")),
            );
        }

        $lines[] = '--'.$boundary.'--';
        $lines[] = '';

        return implode("\r\n", $lines);
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(self::FIXTURES.$name);
    }

    /**
     * @return list<MessageLogged>
     */
    private function droppedAttachmentLogs(): array
    {
        return array_values(array_filter(
            $this->logged,
            fn (MessageLogged $log): bool => $log->message === 'Inbound email attachment dropped.',
        ));
    }
}
