<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\GymDataPurgeService;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class GymDataPurgeServiceFilesTest extends TestCase
{
    use RefreshDatabase;

    public function test_purging_a_gym_removes_member_documents_and_reach_attachments_from_disk(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $otherGym = Gym::factory()->create();
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $otherMember = User::factory()->create(['gym_id' => $otherGym->id, 'role' => 'member']);

        $documentPath = 'user-documents/' . $member->id . '/id-proof.pdf';
        $orphanGymDocumentPath = 'user-documents/' . $member->id . '/waiver.pdf';
        $otherDocumentPath = 'user-documents/' . $otherMember->id . '/id-proof.pdf';
        Storage::disk('local')->put($documentPath, 'passport scan');
        Storage::disk('local')->put($orphanGymDocumentPath, 'signed waiver');
        Storage::disk('local')->put($otherDocumentPath, 'other gym passport');

        DB::table('user_documents')->insert([
            ['user_id' => $member->id, 'gym_id' => $gym->id, 'name' => 'ID', 'type' => 'id_proof', 'path' => $documentPath, 'created_at' => now(), 'updated_at' => now()],
            // gym_id is nullable; the row still goes with the member through the FK cascade.
            ['user_id' => $member->id, 'gym_id' => null, 'name' => 'Waiver', 'type' => 'waiver', 'path' => $orphanGymDocumentPath, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $otherMember->id, 'gym_id' => $otherGym->id, 'name' => 'ID', 'type' => 'id_proof', 'path' => $otherDocumentPath, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $attachmentPath = $this->seedReachAttachment($gym);

        $result = app(GymDataPurgeService::class)->purgeSingleDbGym($gym);

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));
        Storage::disk('local')->assertMissing($documentPath);
        Storage::disk('local')->assertMissing($orphanGymDocumentPath);
        Storage::disk('local')->assertMissing($attachmentPath);
        Storage::disk('local')->assertExists($otherDocumentPath);
        $this->assertSame(0, DB::table('user_documents')->where('user_id', $member->id)->count());
        $this->assertSame(1, DB::table('user_documents')->where('user_id', $otherMember->id)->count());
    }

    /**
     * Support attachments are on the public disk, open to anyone with the link, and named
     * only in a JSON column. The receipt logo is named only in the gym's settings, and
     * class pictures are on the public disk. Deleting the gym left all of them behind.
     */
    public function test_purging_a_gym_removes_support_attachments_the_receipt_logo_and_class_pictures(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $gym = Gym::factory()->create();
        $otherGym = Gym::factory()->create();

        $attachment = $this->seedSupportAttachment($gym, 'injury-photo');
        $otherAttachment = $this->seedSupportAttachment($otherGym, 'other gym file');

        // A path outside the support folder is never deleted, whatever the JSON says.
        Storage::disk('public')->put('avatars/someone.jpg', 'face');
        $this->seedSupportAttachment($gym, null, 'avatars/someone.jpg');

        $logo = 'gyms/' . $gym->id . '/pos/receipt-logo/logo.png';
        Storage::disk('local')->put($logo, 'logo');
        DB::table('gyms')->where('id', $gym->id)->update([
            'settings' => json_encode(['pos' => ['receipt' => ['logo_path' => $logo]]]),
        ]);

        GymClass::factory()->create(['gym_id' => $gym->id, 'image_path' => 'classes/spin.jpg']);
        Storage::disk('public')->put('classes/spin.jpg', 'class picture');

        $result = app(GymDataPurgeService::class)->purgeSingleDbGym($gym);

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));
        Storage::disk('public')->assertMissing($attachment);
        Storage::disk('local')->assertMissing($logo);
        Storage::disk('public')->assertMissing('classes/spin.jpg');
        Storage::disk('public')->assertExists($otherAttachment);
        Storage::disk('public')->assertExists('avatars/someone.jpg');
    }

    /**
     * After a move the old node keeps every file, so the move record must list these too.
     */
    public function test_source_cleanup_after_a_move_lists_support_attachments_and_the_receipt_logo(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $gym = Gym::factory()->create();
        $attachment = $this->seedSupportAttachment($gym, 'injury-photo');
        $logo = 'gyms/' . $gym->id . '/pos/receipt-logo/logo.png';
        Storage::disk('local')->put($logo, 'logo');
        DB::table('gyms')->where('id', $gym->id)->update([
            'settings' => json_encode(['pos' => ['receipt' => ['logo_path' => $logo]]]),
        ]);

        $result = app(GymDataPurgeService::class)->purgeSingleDbGym($gym, afterMigration: true);

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));
        $kept = collect($result['file_cleanup']['kept_paths'])->keyBy('path');
        $this->assertContains('public', $kept[$attachment]['disks'] ?? []);
        $this->assertSame(['support_ticket_messages.attachments'], $kept[$attachment]['sources'] ?? null);
        $this->assertSame(['gyms.settings.pos.receipt.logo_path'], $kept[$logo]['sources'] ?? null);
        Storage::disk('public')->assertExists($attachment);
        Storage::disk('local')->assertExists($logo);
    }

    /**
     * After a gym moves node, TenantMigrationService and tenants:purge-source-copy call this
     * endpoint on the old node. The move copies the rows but not member documents, email
     * attachments or class pictures, and a failed photo copy does not stop it, so the old
     * node's disk may hold the only copy the new node's rows point at.
     */
    public function test_source_cleanup_after_a_move_keeps_the_files(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create(['logo_path' => 'gym-media/logos/logo.png']);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'photo_path' => 'member-photos/member.jpg',
        ]);
        $class = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'image_path' => 'class-images/spin.jpg',
        ]);

        $documentPath = 'user-documents/' . $member->id . '/id-proof.pdf';
        DB::table('user_documents')->insert([
            'user_id' => $member->id, 'gym_id' => $gym->id, 'name' => 'ID', 'type' => 'id_proof',
            'path' => $documentPath, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $attachmentPath = $this->seedReachAttachment($gym);

        foreach ([$documentPath, 'gym-media/logos/logo.png', 'member-photos/member.jpg', 'class-images/spin.jpg'] as $path) {
            Storage::disk('local')->put($path, 'file');
        }

        // Same request TenantMigrationService::purgeSingleDbTenantOnSourceNode sends.
        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/tenants/purge-single-db', ['gym_uuid' => $gym->uuid])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('file_cleanup.files_kept_after_migration', true);

        // The rows that named the files are gone, so the reply lists them for the move's record.
        $keptPaths = array_column((array) $response->json('file_cleanup.kept_paths'), 'path');
        foreach ([$documentPath, $attachmentPath, 'gym-media/logos/logo.png', 'member-photos/member.jpg', 'class-images/spin.jpg'] as $path) {
            $this->assertContains($path, $keptPaths);
        }
        $this->assertSame(count($keptPaths), $response->json('file_cleanup.total_paths'));

        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);
        $this->assertDatabaseMissing('gym_classes', ['id' => $class->id]);
        $this->assertDatabaseMissing('user_documents', ['path' => $documentPath]);

        Storage::disk('local')->assertExists($documentPath);
        Storage::disk('local')->assertExists($attachmentPath);
        Storage::disk('local')->assertExists('class-images/spin.jpg');
        Storage::disk('local')->assertExists('member-photos/member.jpg');
        Storage::disk('local')->assertExists('gym-media/logos/logo.png');

        // The list is also kept on this node, in case the reply is lost.
        $listFile = $response->json('file_cleanup.source_list_file');
        $this->assertSame(GymDataPurgeService::keptFilesListPath((string) $gym->uuid), $listFile);
        $onDisk = json_decode(Storage::disk('local')->get($listFile), true);
        $this->assertEqualsCanonicalizing($keptPaths, array_column($onDisk['files'], 'path'));

        // A retry after a lost reply finds the gym gone and points at that list.
        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/tenants/purge-single-db', ['gym_uuid' => $gym->uuid])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('file_cleanup.source_list_file', $listFile);
    }

    /**
     * Every check-in is photographed, so a busy gym can have tens of thousands of files.
     * Listing them all in the reply can time it out after the purge has committed, so the
     * reply carries a sample and counts, and the full list stays in the node's own file.
     */
    public function test_source_cleanup_after_a_move_sends_a_short_list_and_keeps_the_full_one(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $total = GymDataPurgeService::REPLY_KEPT_PATHS_LIMIT + 10;
        $rows = [];
        for ($i = 1; $i <= $total; $i++) {
            $rows[] = [
                'gym_id' => $gym->id,
                's3_key' => 'webcam/' . $i . '.jpg',
                'local_path' => 'webcam/' . $i . '.jpg',
                'reason' => 'manual_capture',
                'captured_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        DB::table('webcam_captures')->insert($rows);

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/tenants/purge-single-db', ['gym_uuid' => $gym->uuid])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('file_cleanup.total_paths', $total)
            ->assertJsonPath('file_cleanup.kept_paths_truncated', true);

        $this->assertSame($total, $response->json('file_cleanup.by_source')['webcam_captures.s3_key'] ?? null);
        $this->assertCount(GymDataPurgeService::REPLY_KEPT_PATHS_LIMIT, (array) $response->json('file_cleanup.kept_paths'));

        $onDisk = json_decode(Storage::disk('local')->get((string) $response->json('file_cleanup.source_list_file')), true);
        $this->assertCount($total, $onDisk['files']);
    }

    public function test_deleting_a_gym_on_a_client_node_still_removes_its_documents(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $documentPath = 'user-documents/' . $member->id . '/id-proof.pdf';
        Storage::disk('local')->put($documentPath, 'passport scan');
        DB::table('user_documents')->insert([
            'user_id' => $member->id, 'gym_id' => $gym->id, 'name' => 'ID', 'type' => 'id_proof',
            'path' => $documentPath, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/tenants/purge-single-db', ['gym_uuid' => $gym->uuid, 'purpose' => 'delete'])
            ->assertOk()
            ->assertJsonPath('success', true);

        Storage::disk('local')->assertMissing($documentPath);
    }

    public function test_admin_delete_of_a_gym_on_a_client_node_asks_for_a_full_delete(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');

        $adminNode = ServerNode::query()->create([
            'uuid' => 'admin-node-uuid',
            'name' => 'Admin Node',
            'url' => 'https://admin.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $node = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
        $gym = Gym::factory()->create(['server_node_id' => $node->id]);

        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/purge-single-db*' => Http::response(['success' => true]),
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.gyms.destroy', $gym))
            ->assertRedirect(route('admin.gyms.index'));

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), '/api/internal/tenants/purge-single-db')
            && ($request->data()['gym_uuid'] ?? null) === $gym->uuid
            && ($request->data()['purpose'] ?? null) === 'delete');
    }

    public function test_files_are_kept_when_the_database_purge_rolls_back(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create(['logo_path' => 'gym-media/logos/logo.png']);
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $documentPath = 'user-documents/' . $member->id . '/id-proof.pdf';
        Storage::disk('local')->put($documentPath, 'passport scan');
        Storage::disk('local')->put('gym-media/logos/logo.png', 'logo');
        DB::table('user_documents')->insert([
            'user_id' => $member->id, 'gym_id' => $gym->id, 'name' => 'ID', 'type' => 'id_proof',
            'path' => $documentPath, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::listen(function ($query) {
            if (str_starts_with(strtolower($query->sql), 'delete from `gyms`')) {
                throw new \RuntimeException('simulated database failure');
            }
        });

        $result = app(GymDataPurgeService::class)->purgeSingleDbGym($gym);

        $this->assertFalse($result['success']);
        $this->assertDatabaseHas('gyms', ['id' => $gym->id]);
        $this->assertDatabaseHas('user_documents', ['user_id' => $member->id, 'path' => $documentPath]);
        Storage::disk('local')->assertExists($documentPath);
        Storage::disk('local')->assertExists('gym-media/logos/logo.png');
    }

    public function test_a_file_that_cannot_be_deleted_does_not_stop_the_gym_being_deleted(): void
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $documentPath = 'user-documents/' . $member->id . '/id-proof.pdf';
        DB::table('user_documents')->insert([
            'user_id' => $member->id, 'gym_id' => $gym->id, 'name' => 'ID', 'type' => 'id_proof',
            'path' => $documentPath, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->andReturn(true);
        $disk->shouldReceive('delete')->andReturn(false);
        Storage::set('local', $disk);

        $result = app(GymDataPurgeService::class)->purgeSingleDbGym($gym);

        $this->assertTrue($result['success'], (string) ($result['message'] ?? ''));
        $this->assertDatabaseMissing('gyms', ['id' => $gym->id]);
        $this->assertFalse($result['file_cleanup']['success']);
        $this->assertSame($documentPath, $result['file_cleanup']['failed_paths'][0]['path'] ?? null);
    }

    /**
     * A support ticket message with one attachment, stored the way
     * StoresSupportTicketAttachments stores it. Returns the attachment path.
     */
    private function seedSupportAttachment(Gym $gym, ?string $bytes, ?string $path = null): string
    {
        $ticketId = DB::table('support_tickets')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $gym->id,
            'subject' => 'Hurt my knee',
            'status' => 'open',
            'priority' => 'normal',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $path ??= 'support-tickets/' . $ticketId . '/messages/1/' . Str::random(40) . '.jpg';
        if ($bytes !== null) {
            Storage::disk('public')->put($path, $bytes);
        }

        DB::table('support_ticket_messages')->insert([
            'support_ticket_id' => $ticketId,
            'body' => 'Photo attached',
            'is_admin_reply' => false,
            'attachments' => json_encode([['disk' => 'public', 'path' => $path, 'filename' => basename($path)]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $path;
    }

    private function seedReachAttachment(Gym $gym): string
    {
        $conversationId = DB::table('reach_conversations')->insertGetId([
            'gym_id' => $gym->id,
            'uuid' => (string) Str::uuid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $messageId = DB::table('reach_conversation_messages')->insertGetId([
            'gym_id' => null,
            'reach_conversation_id' => $conversationId,
            'uuid' => (string) Str::uuid(),
            'direction' => 'inbound',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $attachmentPath = 'reach/conversations/c' . $conversationId . '/m1/attachment.pdf';
        Storage::disk('local')->put($attachmentPath, 'email attachment');
        DB::table('reach_conversation_attachments')->insert([
            'gym_id' => null,
            'reach_conversation_message_id' => $messageId,
            'uuid' => (string) Str::uuid(),
            'disk' => 'local',
            'path' => $attachmentPath,
            'filename' => 'attachment.pdf',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $attachmentPath;
    }
}
