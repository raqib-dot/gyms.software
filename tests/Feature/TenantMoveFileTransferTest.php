<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\Product;
use App\Models\ServerNode;
use App\Models\TenantMigration;
use App\Models\User;
use App\Services\CloudflareSaasService;
use App\Services\PosSettingsPayload;
use App\Services\TenantFileTransferService;
use App\Services\TenantMigrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A gym move copies members' documents, email attachments, class pictures and
 * profile pictures to the target, not only member photos. Before, those files
 * stayed on the old node: the new node showed broken documents, and the only
 * copy went when the old node was cleared by hand.
 */
class TenantMoveFileTransferTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
    }

    #[Test]
    public function the_source_sends_each_kind_of_file_the_data_package_moves(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'avatar_path' => 'avatars/face.jpg']);
        Storage::disk('public')->put('avatars/face.jpg', 'face-bytes');

        $this->document($gym, $member, 'user-documents/'.$member->id.'/passport.pdf', 'passport-bytes');

        // A deleted member does not travel in the data package, so neither do their files.
        $gone = User::factory()->member()->create(['gym_id' => $gym->id]);
        $this->document($gym, $gone, 'user-documents/'.$gone->id.'/old.pdf', 'old-bytes');
        $gone->delete();

        // Another gym's document stays where it is.
        $otherGym = Gym::factory()->create();
        $stranger = User::factory()->member()->create(['gym_id' => $otherGym->id]);
        $this->document($otherGym, $stranger, 'user-documents/'.$stranger->id.'/other.pdf', 'other-bytes');

        GymClass::factory()->create(['gym_id' => $gym->id, 'image_path' => 'classes/spin.jpg']);
        GymClass::factory()->create(['gym_id' => $gym->id, 'image_path' => 'classes/lost.jpg']);
        Storage::disk('public')->put('classes/spin.jpg', 'spin-bytes');

        $this->attachment($gym, 'reach/conversations/c1/m1/invoice.pdf', 'invoice-bytes');

        $documents = $this->postJson('/api/internal/tenants/export-files', [
            'gym_uuid' => $gym->uuid,
            'kind' => 'user_documents',
        ])->assertOk()->json();

        $this->assertTrue($documents['success']);
        $this->assertNull($documents['next_after_id']);
        $this->assertCount(1, $documents['files']);
        $this->assertSame($member->uuid, $documents['files'][0]['user_uuid']);
        $this->assertSame('user-documents/'.$member->id.'/passport.pdf', $documents['files'][0]['path']);
        $this->assertSame('passport-bytes', base64_decode($documents['files'][0]['data']));
        $this->assertSame(sha1('passport-bytes'), $documents['files'][0]['sha1']);

        $classes = $this->postJson('/api/internal/tenants/export-files', [
            'gym_uuid' => $gym->uuid,
            'kind' => 'class_images',
        ])->assertOk()->json();
        $this->assertSame(['classes/spin.jpg'], array_column($classes['files'], 'path'));
        $this->assertSame(1, $classes['missing']);

        $avatars = $this->postJson('/api/internal/tenants/export-files', [
            'gym_uuid' => $gym->uuid,
            'kind' => 'user_avatars',
        ])->assertOk()->json();
        $this->assertSame(['avatars/face.jpg'], array_column($avatars['files'], 'path'));
        $this->assertSame('public', $avatars['files'][0]['disk']);

        $attachments = $this->postJson('/api/internal/tenants/export-files', [
            'gym_uuid' => $gym->uuid,
            'kind' => 'reach_attachments',
        ])->assertOk()->json();
        $this->assertSame(['reach/conversations/c1/m1/invoice.pdf'], array_column($attachments['files'], 'path'));
        $this->assertSame('invoice-bytes', base64_decode($attachments['files'][0]['data']));
    }

    #[Test]
    public function the_source_sends_large_sets_in_pages_that_always_move_forward(): void
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $first = $this->document($gym, $member, 'user-documents/'.$member->id.'/a.pdf', 'first-file');
        $this->document($gym, $member, 'user-documents/'.$member->id.'/b.pdf', 'second-file');

        $service = app(TenantFileTransferService::class);

        // A budget smaller than one file still sends one file per page.
        $page = $service->exportPage($gym, 'user_documents', 0, 1);
        $this->assertSame(['user-documents/'.$member->id.'/a.pdf'], array_column($page['files'], 'path'));
        $this->assertSame($first, $page['next_after_id']);

        $page = $service->exportPage($gym, 'user_documents', $page['next_after_id'], 1);
        $this->assertSame(['user-documents/'.$member->id.'/b.pdf'], array_column($page['files'], 'path'));
        $this->assertNull($page['next_after_id']);
    }

    #[Test]
    public function the_target_saves_each_file_where_its_own_row_points_and_a_retry_changes_nothing(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'avatar_path' => 'avatars/face.jpg']);

        // As the data package leaves them: the document still names the member's
        // id on the old node (999), which is someone else's folder here.
        $documentId = $this->document($gym, $member, 'user-documents/999/passport.pdf', null);
        GymClass::factory()->create(['gym_id' => $gym->id, 'image_path' => 'classes/spin.jpg']);
        $this->attachment($gym, 'reach/conversations/c1/m1/invoice.pdf', null);

        $send = fn (string $kind, array $entries) => $this->postJson('/api/internal/tenants/import-files', [
            'gym_uuid' => $gym->uuid,
            'kind' => $kind,
            'entries' => $entries,
        ])->assertOk()->json();

        foreach ([1, 2] as $run) {
            $this->assertSame(1, $send('user_documents', [$this->entry('user-documents/999/passport.pdf', 'passport-bytes', $member->uuid)])['copied'], "run {$run}");
            $this->assertSame(1, $send('class_images', [$this->entry('classes/spin.jpg', 'spin-bytes')])['copied'], "run {$run}");
            $this->assertSame(1, $send('user_avatars', [$this->entry('avatars/face.jpg', 'face-bytes', $member->uuid)])['copied'], "run {$run}");
            $this->assertSame(1, $send('reach_attachments', [$this->entry('reach/conversations/c1/m1/invoice.pdf', 'invoice-bytes')])['copied'], "run {$run}");
        }

        $documentPath = 'user-documents/'.$member->id.'/passport.pdf';
        $this->assertSame($documentPath, DB::table('user_documents')->where('id', $documentId)->value('path'));
        $this->assertSame('passport-bytes', Storage::disk('local')->get($documentPath));
        Storage::disk('local')->assertMissing('user-documents/999/passport.pdf');
        $this->assertCount(1, Storage::disk('local')->files('user-documents/'.$member->id));

        $this->assertSame('spin-bytes', Storage::disk('public')->get('classes/spin.jpg'));
        $this->assertSame('face-bytes', Storage::disk('public')->get('avatars/face.jpg'));
        $this->assertSame('avatars/face.jpg', $member->fresh()->avatar_path);
        $this->assertSame('invoice-bytes', Storage::disk('local')->get('reach/conversations/c1/m1/invoice.pdf'));
    }

    #[Test]
    public function the_target_never_writes_over_a_different_file_with_the_same_name(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'avatar_path' => 'avatars/face.jpg']);
        Storage::disk('public')->put('avatars/face.jpg', 'another-gyms-picture');

        foreach ([1, 2] as $run) {
            $result = $this->postJson('/api/internal/tenants/import-files', [
                'gym_uuid' => $gym->uuid,
                'kind' => 'user_avatars',
                'entries' => [$this->entry('avatars/face.jpg', 'face-bytes', $member->uuid)],
            ])->assertOk()->json();

            $this->assertSame(1, $result['copied'], "run {$run}");
        }

        $this->assertSame('another-gyms-picture', Storage::disk('public')->get('avatars/face.jpg'));
        $moved = $member->fresh()->avatar_path;
        $this->assertSame('avatars/face-'.substr(sha1('face-bytes'), 0, 12).'.jpg', $moved);
        $this->assertSame('face-bytes', Storage::disk('public')->get($moved));
    }

    /**
     * The till (added 2026-09-16) keeps product pictures and the receipt logo
     * on the local disk. A move carried the rows and the settings but not the
     * files, so every till tile showed a broken picture and receipts printed
     * without the logo on the new node.
     */
    #[Test]
    public function the_source_sends_till_product_pictures_and_the_receipt_logo(): void
    {
        $gym = Gym::factory()->create();
        $picture = 'gyms/'.$gym->id.'/pos/products/p1.jpg';
        $logo = 'gyms/'.$gym->id.'/pos/receipt-logo/logo.png';
        Storage::disk('local')->put($picture, 'tile-bytes');
        Storage::disk('local')->put($logo, 'logo-bytes');

        // An archived product travels in the data package too, so its picture goes.
        Product::factory()->create(['gym_id' => $gym->id, 'image_path' => $picture])->delete();
        Product::factory()->create(['gym_id' => $gym->id, 'image_path' => 'gyms/'.$gym->id.'/pos/products/lost.jpg']);
        $this->setReceiptLogo($gym, $logo);

        $otherGym = Gym::factory()->create();
        Storage::disk('local')->put('gyms/'.$otherGym->id.'/pos/products/x.jpg', 'x');
        Product::factory()->create(['gym_id' => $otherGym->id, 'image_path' => 'gyms/'.$otherGym->id.'/pos/products/x.jpg']);

        $service = app(TenantFileTransferService::class);

        $pictures = $service->exportPage($gym, 'pos_product_images', 0);
        $this->assertSame([$picture], array_column($pictures['files'], 'path'));
        $this->assertSame('local', $pictures['files'][0]['disk']);
        $this->assertSame('tile-bytes', base64_decode($pictures['files'][0]['data']));
        $this->assertSame(1, $pictures['missing']);
        $this->assertNull($pictures['next_after_id']);

        $logos = $service->exportPage($gym, 'pos_receipt_logo', 0);
        $this->assertSame([$logo], array_column($logos['files'], 'path'));
        $this->assertSame('logo-bytes', base64_decode($logos['files'][0]['data']));
        $this->assertNull($logos['next_after_id']);
        $this->assertSame([], $service->exportPage($gym, 'pos_receipt_logo', (int) $gym->id)['files']);
    }

    #[Test]
    public function the_target_keeps_till_pictures_and_the_receipt_logo_in_the_gyms_own_folder(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create();

        // As the data package leaves them: the paths name the gym's id on the
        // old node (999), which is another gym's folder here.
        $oldPicture = 'gyms/999/pos/products/p1.jpg';
        $oldLogo = 'gyms/999/pos/receipt-logo/logo.png';
        $product = Product::factory()->create(['gym_id' => $gym->id, 'image_path' => $oldPicture]);
        $this->setReceiptLogo($gym, $oldLogo);

        $send = fn (string $kind, array $entries) => $this->postJson('/api/internal/tenants/import-files', [
            'gym_uuid' => $gym->uuid,
            'kind' => $kind,
            'entries' => $entries,
        ])->assertOk()->json();

        foreach ([1, 2] as $run) {
            $this->assertSame(1, $send('pos_product_images', [$this->entry($oldPicture, 'tile-bytes')])['copied'], "run {$run}");
            $this->assertSame(1, $send('pos_receipt_logo', [$this->entry($oldLogo, 'logo-bytes')])['copied'], "run {$run}");
        }

        $newPicture = 'gyms/'.$gym->id.'/pos/products/p1.jpg';
        $this->assertSame($newPicture, $product->fresh()->image_path);
        $this->assertSame('tile-bytes', Storage::disk('local')->get($newPicture));
        Storage::disk('local')->assertMissing($oldPicture);

        $newLogo = 'gyms/'.$gym->id.'/pos/receipt-logo/logo.png';
        $this->assertSame($newLogo, PosSettingsPayload::logoPath($gym->fresh()));
        $this->assertSame('logo-bytes', Storage::disk('local')->get($newLogo));
        Storage::disk('local')->assertMissing($oldLogo);
        // The rest of the receipt setup is left as it was.
        $this->assertSame('Thanks for training with us', data_get($gym->fresh()->settings, 'pos.receipt.footer_text'));

        // An owner who has put up a new logo here since keeps it.
        $ownLogo = 'gyms/'.$gym->id.'/pos/receipt-logo/new.png';
        $this->setReceiptLogo($gym, $ownLogo);

        $result = $send('pos_receipt_logo', [$this->entry($oldLogo, 'logo-bytes')]);
        $this->assertSame(0, $result['copied']);
        $this->assertSame(['The gym has a different receipt logo on this node.'], array_column($result['failed'], 'reason'));
        $this->assertSame($ownLogo, data_get($gym->fresh()->settings, 'pos.receipt.logo_path'));
    }

    #[Test]
    public function the_target_reports_files_it_could_not_place(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $this->document($gym, $member, 'user-documents/5/a.pdf', null);
        $otherGymMember = User::factory()->member()->create(['gym_id' => Gym::factory()->create()->id]);

        $damaged = $this->entry('user-documents/5/a.pdf', 'real-bytes', $member->uuid);
        $damaged['sha1'] = sha1('something else');

        $result = $this->postJson('/api/internal/tenants/import-files', [
            'gym_uuid' => $gym->uuid,
            'kind' => 'user_documents',
            'entries' => [
                $damaged,
                $this->entry('user-documents/5/a.pdf', 'real-bytes', $otherGymMember->uuid),
                $this->entry('user-documents/5/not-a-row.pdf', 'real-bytes', $member->uuid),
                $this->entry('../../.env', 'real-bytes', $member->uuid),
            ],
        ])->assertOk()->json();

        $this->assertSame(0, $result['copied']);
        $this->assertSame([
            'The file did not arrive intact.',
            'The member is not on this node.',
            'The document record is not on this node.',
            'The file path is not valid.',
        ], array_column($result['failed'], 'reason'));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    #[Test]
    public function a_move_stops_before_the_switch_over_when_a_file_does_not_reach_the_target(): void
    {
        [$gym, $target] = $this->adminLocalMove();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $this->document($gym, $member, 'user-documents/'.$member->id.'/passport.pdf', 'passport-bytes');

        $this->fakeTarget(fn (array $entries): array => [
            'success' => true,
            'copied' => 0,
            'failed' => [['path' => $entries[0]['path'], 'reason' => 'Could not save the file.']],
        ]);

        $result = app(TenantMigrationService::class)->migrate($gym, $target, false);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('1 of 1 member documents did not reach the target', $result['message']);
        $this->assertStringContainsString('stays on the source', $result['message']);

        // The gym is still served from the admin node, which has every file.
        $gym->refresh();
        $this->assertNull($gym->server_node_id);
        $this->assertNull($gym->pending_server_node_id);
        Storage::disk('local')->assertExists('user-documents/'.$member->id.'/passport.pdf');

        $migration = TenantMigration::query()->findOrFail($result['migration_id']);
        $this->assertSame('failed', $migration->status);
        $this->assertFalse((bool) $migration->metadata['cutover_applied']);
        $this->assertSame(1, $migration->metadata['file_transfer']['counts']['user_documents']['sent']);
        $this->assertSame(0, $migration->metadata['file_transfer']['counts']['user_documents']['copied']);
    }

    #[Test]
    public function a_move_sends_the_files_to_the_target_and_records_the_counts(): void
    {
        [$gym, $target] = $this->adminLocalMove();
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'avatar_path' => 'avatars/face.jpg']);
        Storage::disk('public')->put('avatars/face.jpg', 'face-bytes');
        $this->document($gym, $member, 'user-documents/'.$member->id.'/passport.pdf', 'passport-bytes');
        $picture = 'gyms/'.$gym->id.'/pos/products/p1.jpg';
        Storage::disk('local')->put($picture, 'tile-bytes');
        Product::factory()->create(['gym_id' => $gym->id, 'image_path' => $picture]);

        $this->fakeTarget(fn (array $entries): array => ['success' => true, 'copied' => count($entries), 'failed' => []]);

        $result = app(TenantMigrationService::class)->migrate($gym, $target, false);

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame($target->id, (int) $gym->fresh()->server_node_id);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/tenants/import-files')
            && $request['kind'] === 'user_documents'
            && base64_decode($request['entries'][0]['data']) === 'passport-bytes'
            && $request['entries'][0]['user_uuid'] === $member->uuid);

        $migration = TenantMigration::query()->findOrFail($result['migration_id']);
        $this->assertSame('completed', $migration->status);
        $counts = $migration->metadata['file_transfer']['counts'];
        $this->assertSame(['sent' => 1, 'copied' => 1, 'missing_on_source' => 0], $counts['user_documents']);
        $this->assertSame(['sent' => 1, 'copied' => 1, 'missing_on_source' => 0], $counts['user_avatars']);
        $this->assertSame(['sent' => 1, 'copied' => 1, 'missing_on_source' => 0], $counts['pos_product_images']);
        $this->assertSame(['sent' => 0, 'copied' => 0, 'missing_on_source' => 0], $counts['pos_receipt_logo']);
    }

    #[Test]
    public function the_repair_command_copies_the_files_of_an_earlier_move_only_to_the_node_the_gym_is_on(): void
    {
        [$gym, $target] = $this->adminLocalMove();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $this->document($gym, $member, 'user-documents/'.$member->id.'/passport.pdf', 'passport-bytes');
        $this->fakeTarget(fn (array $entries): array => ['success' => true, 'copied' => count($entries), 'failed' => []]);

        $migration = TenantMigration::query()->create([
            'gym_id' => $gym->id,
            'from_node_id' => null,
            'to_node_id' => $target->id,
            'status' => 'completed',
            'metadata' => ['flow_version' => 2, 'cutover_applied' => true],
        ]);

        // The gym is not on this move's target, so the files would go to the wrong node.
        $this->artisan('tenant:copy-moved-files', ['migration_id' => $migration->id])->assertFailed();
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/tenants/import-files'));

        $gym->update(['server_node_id' => $target->id]);

        $this->artisan('tenant:copy-moved-files', ['migration_id' => $migration->id])->assertSuccessful();
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/tenants/import-files')
            && base64_decode($request['entries'][0]['data']) === 'passport-bytes');
        $this->assertContains('file_transfer_repair', array_column($migration->fresh()->migration_log, 'step'));
    }

    /**
     * An admin node and a client target, with a gym on the admin node.
     *
     * @return array{0: Gym, 1: ServerNode}
     */
    private function adminLocalMove(): array
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');

        $admin = $this->node('admin-01', true);
        $target = $this->node('client-target', false);
        config()->set('cluster.node_id', (string) $admin->uuid);
        config()->set('cluster.admin_node_uuid', (string) $admin->uuid);

        $cloudflare = Mockery::mock(CloudflareSaasService::class);
        $cloudflare->shouldReceive('baseDomain')->andReturn('gyms.software');
        $cloudflare->shouldReceive('isEnabled')->andReturnFalse();
        $this->app->instance(CloudflareSaasService::class, $cloudflare);

        $gym = Gym::factory()->create(['subdomain' => 'ironworks', 'server_node_id' => null]);

        return [$gym, $target];
    }

    /**
     * @param  \Closure(array<int,array<string,mixed>>): array<string,mixed>  $onImportFiles
     */
    private function fakeTarget(\Closure $onImportFiles): void
    {
        Http::fake(function (Request $request) use ($onImportFiles) {
            $url = strtok($request->url(), '?');

            if (str_ends_with($url, '/api/internal/stats')) {
                return Http::response(['success' => true, 'stats' => ['version' => 4, 'shell_exec_available' => true]]);
            }

            if (str_ends_with($url, '/tenants/import-files')) {
                return Http::response($onImportFiles($request['entries']));
            }

            return Http::response(['success' => true]);
        });
    }

    /**
     * @return array<string,string>
     */
    private function entry(string $path, string $bytes, ?string $userUuid = null): array
    {
        return array_filter([
            'path' => $path,
            'sha1' => sha1($bytes),
            'data' => base64_encode($bytes),
            'user_uuid' => $userUuid,
        ], fn ($value) => $value !== null);
    }

    private function setReceiptLogo(Gym $gym, string $path): void
    {
        $settings = $gym->fresh()->settings ?? [];
        data_set($settings, 'pos.receipt.logo_path', $path);
        data_set($settings, 'pos.receipt.footer_text', 'Thanks for training with us');
        DB::table('gyms')->where('id', $gym->id)->update(['settings' => json_encode($settings)]);
    }

    private function document(Gym $gym, User $user, string $path, ?string $bytes): int
    {
        if ($bytes !== null) {
            Storage::disk('local')->put($path, $bytes);
        }

        return (int) DB::table('user_documents')->insertGetId([
            'user_id' => $user->id,
            'gym_id' => $gym->id,
            'name' => basename($path),
            'type' => 'other',
            'path' => $path,
            'mime_type' => 'application/pdf',
            'size_bytes' => $bytes !== null ? strlen($bytes) : 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function attachment(Gym $gym, string $path, ?string $bytes): void
    {
        if ($bytes !== null) {
            Storage::disk('local')->put($path, $bytes);
        }

        // The message row does not matter here, only the attachment's own row.
        Schema::disableForeignKeyConstraints();
        DB::table('reach_conversation_attachments')->insert([
            'gym_id' => $gym->id,
            'reach_conversation_message_id' => 987654,
            'uuid' => (string) Str::uuid(),
            'disk' => 'local',
            'path' => $path,
            'filename' => basename($path),
            'mime_type' => 'application/pdf',
            'size' => $bytes !== null ? strlen($bytes) : 0,
            'is_inline' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Schema::enableForeignKeyConstraints();
    }

    private function node(string $name, bool $isAdmin): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => 'https://'.$name.'.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt($name.'-token'),
            'api_token_encrypted' => encrypt($name.'-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => $isAdmin,
        ]);
    }
}
