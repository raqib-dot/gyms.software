<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExportSingleDbPackageDependenciesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function export_single_db_package_includes_support_ticket_messages_dependent_rows(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $targetGym = Gym::factory()->create();
        $otherGym = Gym::factory()->create();

        $targetTicketId = DB::table('support_tickets')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $targetGym->id,
            'created_by' => null,
            'subject' => 'Target gym issue',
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

        DB::table('support_ticket_messages')->insert([
            'support_ticket_id' => $targetTicketId,
            'user_id' => null,
            'body' => 'target gym message',
            'is_admin_reply' => false,
            'attachments' => json_encode([['name' => 'receipt.png']], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $otherTicketId = DB::table('support_tickets')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $otherGym->id,
            'created_by' => null,
            'subject' => 'Other gym issue',
            'status' => 'open',
            'priority' => 'normal',
            'notify_via_email' => true,
            'last_reply_at' => now(),
            'closed_at' => null,
            'closed_by' => null,
            'category' => 'ops',
            'impact_level' => 'low',
            'gym_location_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('support_ticket_messages')->insert([
            'support_ticket_id' => $otherTicketId,
            'user_id' => null,
            'body' => 'other gym message',
            'is_admin_reply' => false,
            'attachments' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->postJson('/api/internal/tenants/export-single-db-package', [
            'gym_uuid' => $targetGym->uuid,
        ]);

        $response->assertOk();
        $response->assertJson(['success' => true]);
        $response->assertJsonPath('table_counts.support_ticket_messages', 1);

        $payload = $response->json();
        $encoding = (string) ($payload['package_encoding'] ?? 'json');
        $raw = (string) ($payload['package_data'] ?? '');

        if ($encoding === 'gzip+base64') {
            $binary = base64_decode($raw, true);
            $this->assertNotFalse($binary, 'Expected valid base64 package payload.');
            $this->assertTrue(function_exists('gzdecode'), 'gzdecode is required for compressed package decoding in tests.');

            $decoded = gzdecode((string) $binary);
            $this->assertNotFalse($decoded, 'Expected valid gzip payload.');
            $package = json_decode((string) $decoded, true, 512, JSON_THROW_ON_ERROR);
        } else {
            $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        }

        $this->assertIsArray($package);
        $this->assertArrayHasKey('tables', $package);
        $this->assertArrayHasKey('support_tickets', $package['tables']);
        $this->assertArrayHasKey('support_ticket_messages', $package['tables']);

        $messages = $package['tables']['support_ticket_messages'];
        $this->assertCount(1, $messages);
        $this->assertSame('target gym message', $messages[0]['body'] ?? null);

        $ticketIds = array_values(array_filter(array_map(
            static fn ($row) => isset($row['support_ticket_id']) && is_numeric($row['support_ticket_id'])
                ? (int) $row['support_ticket_id']
                : null,
            $messages
        )));

        $targetTickets = array_values(array_filter(array_map(
            static fn ($row) => isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : null,
            $package['tables']['support_tickets']
        )));

        $this->assertNotEmpty($ticketIds);
        $this->assertNotEmpty($targetTickets);
        $this->assertSame($targetTickets[0], $ticketIds[0]);
    }
}

