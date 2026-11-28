<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class TenantMediaSupportAttachmentMigrationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function export_tenant_photos_includes_support_ticket_attachment_files(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);
        Storage::fake('public');

        $gym = Gym::factory()->create();

        $ticketId = DB::table('support_tickets')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $gym->id,
            'created_by' => null,
            'subject' => 'Attachment export',
            'status' => 'open',
            'priority' => 'normal',
            'notify_via_email' => true,
            'last_reply_at' => now(),
            'closed_at' => null,
            'closed_by' => null,
            'category' => 'billing',
            'impact_level' => 'medium',
            'gym_location_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $path = 'support-tickets/' . $ticketId . '/messages/10/receipt.txt';
        Storage::disk('public')->put($path, 'attachment-data');

        DB::table('support_ticket_messages')->insert([
            'support_ticket_id' => $ticketId,
            'user_id' => null,
            'body' => 'See attachment',
            'is_admin_reply' => false,
            'attachments' => json_encode([
                [
                    'disk' => 'public',
                    'path' => $path,
                    'filename' => 'receipt.txt',
                ],
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->postJson('/api/internal/tenants/export-photos', [
            'gym_uuid' => $gym->uuid,
        ]);

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'support_attachment_count' => 1,
        ]);

        $encoding = (string) $response->json('encoding');
        $raw = (string) $response->json('data');

        if ($encoding === 'gzip+base64') {
            $binary = base64_decode($raw, true);
            $this->assertNotFalse($binary);
            $this->assertTrue(function_exists('gzdecode'));
            $decoded = gzdecode((string) $binary);
            $this->assertNotFalse($decoded);
            $payload = json_decode((string) $decoded, true, 512, JSON_THROW_ON_ERROR);
        } else {
            $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        }

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('support_attachments', $payload);
        $this->assertCount(1, $payload['support_attachments']);
        $this->assertSame($path, $payload['support_attachments'][0]['path'] ?? null);
        $this->assertSame('attachment-data', base64_decode((string) ($payload['support_attachments'][0]['data'] ?? ''), true));
    }

    #[Test]
    public function import_tenant_photos_restores_support_ticket_attachment_files(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);
        Storage::fake('public');

        $gym = Gym::factory()->create();
        $path = 'support-tickets/999/messages/123/restored.txt';

        $payload = [
            'member_photos' => [],
            'webcam_photos' => [],
            'gym_media' => [],
            'support_attachments' => [
                [
                    'disk' => 'public',
                    'path' => $path,
                    'data' => base64_encode('restored-attachment'),
                ],
            ],
        ];

        $response = $this->postJson('/api/internal/tenants/import-photos', [
            'gym_uuid' => $gym->uuid,
            'encoding' => 'json',
            'data' => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'support_attachments_imported' => 1,
        ]);

        Storage::disk('public')->assertExists($path);
        $this->assertSame('restored-attachment', Storage::disk('public')->get($path));
    }
}

