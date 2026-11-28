<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ServerNode;
use App\Models\TenantMigration;
use App\Models\User;
use App\Services\CloudflareSaasService;
use App\Services\TenantFileTransferService;
use App\Services\TenantMigrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A gym move carries every file the gym has, not only the kinds that once
 * broke. When Flex Fitness Gym moved from node 9 onto the admin node, a file
 * by file comparison found the website folder and several kinds of picture
 * left behind, and a gym leaving the admin node lost its support messages
 * from the data package. Every kind now has a count of what the source sent
 * and what the target saved, and a shortfall stops the move before the
 * switch-over.
 */
class TenantMoveAllGymFilesTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string,int> what the fake target says it saved of the photo package; empty: it does not say */
    private array $photosImported = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
    }

    #[Test]
    public function the_source_sends_every_file_in_the_gyms_own_folders(): void
    {
        $gym = Gym::factory()->create();
        $id = (int) $gym->id;
        $local = Storage::disk('local');
        $local->put("gyms/{$id}/flex-dark.png", 'logo');
        $local->put("gyms/{$id}/check-in-captures/2026/10/17/capture_1.jpg", 'capture');
        $local->put("member-photos/{$id}/face.jpg", 'face');
        $local->put("webcam-captures/{$id}/old.jpg", 'old-capture');
        $local->put("fingerprint-log-sync/{$id}/2026-10-17.json", '{}');

        // Another gym's folders, and files outside any gym folder, stay.
        $other = Gym::factory()->create();
        $local->put("gyms/{$other->id}/theirs.png", 'theirs');
        $local->put('member-photos/no-gym-folder.jpg', 'legacy');

        $page = app(TenantFileTransferService::class)->exportPage($gym, 'gym_folders', 0);

        $this->assertSame([
            "fingerprint-log-sync/{$id}/2026-10-17.json",
            "gyms/{$id}/check-in-captures/2026/10/17/capture_1.jpg",
            "gyms/{$id}/flex-dark.png",
            "member-photos/{$id}/face.jpg",
            "webcam-captures/{$id}/old.jpg",
        ], array_column($page['files'], 'path'));
        $this->assertSame(['local'], array_values(array_unique(array_column($page['files'], 'disk'))));
        $this->assertNull($page['next_after_id']);
    }

    #[Test]
    public function the_target_puts_folder_files_under_its_own_gym_id_and_repoints_what_still_names_the_old_folder(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create();
        $new = (int) $gym->id;
        $old = $new + 1000;

        // As the data package leaves them: rows still name the old folder.
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'photo_path' => "member-photos/{$old}/face.jpg"]);
        $changedSince = User::factory()->member()->create(['gym_id' => $gym->id, 'photo_path' => "member-photos/{$new}/retaken.jpg"]);
        DB::table('gyms')->where('id', $gym->id)->update([
            'logo_path' => "gyms/{$old}/flex-dark.png",
            'kiosk_settings' => json_encode(['screens' => ['welcome' => ['image' => "gyms/{$old}/kiosk/welcome.png"]]]),
        ]);
        $captureId = $this->capture($gym, "gyms/{$old}/check-in-captures/2026/10/17/capture_1.jpg");

        $entries = [
            $this->entry("gyms/{$old}/flex-dark.png", 'logo'),
            $this->entry("gyms/{$old}/kiosk/welcome.png", 'welcome'),
            $this->entry("gyms/{$old}/check-in-captures/2026/10/17/capture_1.jpg", 'capture'),
            $this->entry("member-photos/{$old}/face.jpg", 'face'),
            $this->entry("fingerprint-log-sync/{$old}/2026-10-17.json", '{}'),
        ];

        foreach ([1, 2] as $run) {
            $result = $this->postJson('/api/internal/tenants/import-files', [
                'gym_uuid' => $gym->uuid,
                'kind' => 'gym_folders',
                'entries' => $entries,
            ])->assertOk()->json();

            $this->assertSame(5, $result['copied'], "run {$run}");
            $this->assertSame([], $result['failed'], "run {$run}");
            $this->assertSame($run === 1 ? ['kiosk_settings.screens.welcome.image'] : [], $result['settings_changed'], "run {$run}");
        }

        $local = Storage::disk('local');
        $this->assertSame('logo', $local->get("gyms/{$new}/flex-dark.png"));
        $this->assertSame('capture', $local->get("gyms/{$new}/check-in-captures/2026/10/17/capture_1.jpg"));
        $this->assertSame('face', $local->get("member-photos/{$new}/face.jpg"));
        $this->assertSame('{}', $local->get("fingerprint-log-sync/{$new}/2026-10-17.json"));
        $this->assertSame([], $local->allFiles("gyms/{$old}"));

        $this->assertSame("member-photos/{$new}/face.jpg", $member->fresh()->photo_path);
        $this->assertSame("member-photos/{$new}/retaken.jpg", $changedSince->fresh()->photo_path);
        $this->assertSame("gyms/{$new}/flex-dark.png", $gym->fresh()->logo_path);
        $this->assertSame("gyms/{$new}/kiosk/welcome.png", data_get($gym->fresh()->kiosk_settings, 'screens.welcome.image'));
        $capture = DB::table('webcam_captures')->where('id', $captureId)->first();
        $this->assertSame("gyms/{$new}/check-in-captures/2026/10/17/capture_1.jpg", $capture->local_path);
        $this->assertSame("gyms/{$new}/check-in-captures/2026/10/17/capture_1.jpg", $capture->s3_key);

        $refused = $this->postJson('/api/internal/tenants/import-files', [
            'gym_uuid' => $gym->uuid,
            'kind' => 'gym_folders',
            'entries' => [$this->entry('user-documents/5/a.pdf', 'x'), $this->entry('gyms/abc/a.png', 'x')],
        ])->assertOk()->json();
        $this->assertSame(0, $refused['copied']);
        $this->assertSame(["The file is not in one of the gym's own folders."], array_values(array_unique(array_column($refused['failed'], 'reason'))));
    }

    #[Test]
    public function support_attachments_go_to_their_ticket_on_the_target_and_the_message_names_them(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        // On the source: two files on one message, one on another.
        $source = Gym::factory()->create();
        $sourceTicket = $this->ticket($source);
        $first = "support-tickets/{$sourceTicket}/messages/1/".str_repeat('a', 40).'.pdf';
        $second = "support-tickets/{$sourceTicket}/messages/1/".str_repeat('b', 40).'.png';
        $lost = "support-tickets/{$sourceTicket}/messages/2/".str_repeat('c', 40).'.pdf';
        Storage::disk('public')->put($first, 'first-bytes');
        Storage::disk('public')->put($second, 'second-bytes');
        $this->message($sourceTicket, [$this->attachment($first), $this->attachment($second)]);
        $this->message($sourceTicket, [$this->attachment($lost)]);

        $service = app(TenantFileTransferService::class);
        $page = $service->exportPage($source, 'support_attachments', 0, 1);
        $this->assertSame([$first], array_column($page['files'], 'path'));
        $page = $service->exportPage($source, 'support_attachments', (int) $page['next_after_id']);
        $this->assertSame([$second], array_column($page['files'], 'path'));
        $this->assertSame(1, $page['missing']);
        $this->assertNull($page['next_after_id']);

        // On a client target the message came in the data package, with new ids.
        $gym = Gym::factory()->create();
        $ticket = $this->ticket($gym);
        $messageId = $this->message($ticket, [$this->attachment($first), $this->attachment($second)]);

        // On the admin node the gym's tickets are synced copies that name the
        // file by its URL on the old node only.
        $adminTicket = $this->ticket($gym);
        $syncedId = $this->message($adminTicket, [['url' => 'https://man-flexfitness.gyms.software/storage/'.$first, 'original_name' => 'invoice.pdf']]);

        foreach ([1, 2] as $run) {
            $result = $this->postJson('/api/internal/tenants/import-files', [
                'gym_uuid' => $gym->uuid,
                'kind' => 'support_attachments',
                'entries' => [$this->entry($first, 'first-bytes', 'public'), $this->entry($second, 'second-bytes', 'public')],
            ])->assertOk()->json();
            $this->assertSame(2, $result['copied'], "run {$run}");
        }

        $copied = json_decode(DB::table('support_ticket_messages')->where('id', $messageId)->value('attachments'), true);
        $ownFolder = "support-tickets/{$ticket}/messages/{$messageId}/";
        $this->assertSame($ownFolder.basename($first), $copied[0]['path']);
        $this->assertSame($ownFolder.basename($second), $copied[1]['path']);
        $this->assertSame('public', $copied[0]['disk']);
        $this->assertSame('first-bytes', Storage::disk('public')->get($copied[0]['path']));
        $this->assertStringEndsWith('/storage/'.$copied[0]['path'], $copied[0]['url']);
        $this->assertStringNotContainsString('man-flexfitness', $copied[0]['url']);

        $synced = json_decode(DB::table('support_ticket_messages')->where('id', $syncedId)->value('attachments'), true);
        $this->assertNotNull($synced[0]['path'] ?? null);
        $this->assertSame('first-bytes', Storage::disk('public')->get($synced[0]['path']));
        $this->assertStringNotContainsString('man-flexfitness', $synced[0]['url']);
        $this->assertSame('invoice.pdf', $synced[0]['original_name']);

        $none = $this->postJson('/api/internal/tenants/import-files', [
            'gym_uuid' => $gym->uuid,
            'kind' => 'support_attachments',
            'entries' => [$this->entry('support-tickets/9/messages/9/'.str_repeat('z', 40).'.pdf', 'z', 'public')],
        ])->assertOk()->json();
        $this->assertSame(['The support message is not on this node.'], array_column($none['failed'], 'reason'));
    }

    #[Test]
    public function thumbnails_category_pictures_and_raw_inbound_mail_are_copied_and_their_rows_follow(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create();
        $class = GymClass::factory()->create(['gym_id' => $gym->id, 'thumbnail_path' => 'classes/thumbs/spin.jpg']);
        $product = Product::factory()->create(['gym_id' => $gym->id, 'thumbnail_path' => 'products/thumbs/shake.jpg']);
        $categoryId = (int) ProductCategory::factory()->create(['gym_id' => $gym->id])->id;
        DB::table('product_categories')->where('id', $categoryId)->update(['image_path' => 'categories/drinks.jpg']);
        $emailId = $this->inboundEmail($gym, 'mailcow-inbound/2026/10/17/abc.eml');
        Storage::disk('public')->put('classes/thumbs/spin.jpg', 'thumb');
        Storage::disk('public')->put('products/thumbs/shake.jpg', 'shake');
        Storage::disk('public')->put('categories/drinks.jpg', 'drinks');
        Storage::disk('local')->put('mailcow-inbound/2026/10/17/abc.eml', 'raw-mime');

        $service = app(TenantFileTransferService::class);
        $this->assertSame(['classes/thumbs/spin.jpg'], array_column($service->exportPage($gym, 'class_thumbnails', 0)['files'], 'path'));
        $this->assertSame(['products/thumbs/shake.jpg'], array_column($service->exportPage($gym, 'product_thumbnails', 0)['files'], 'path'));
        $this->assertSame(['categories/drinks.jpg'], array_column($service->exportPage($gym, 'product_category_images', 0)['files'], 'path'));
        $emails = $service->exportPage($gym, 'inbound_emails', 0);
        $this->assertSame(['mailcow-inbound/2026/10/17/abc.eml'], array_column($emails['files'], 'path'));
        $this->assertSame('local', $emails['files'][0]['disk']);

        // On a target that already has a different file under one of the names.
        Storage::disk('public')->put('classes/thumbs/spin.jpg', 'someone-elses');
        $result = $this->postJson('/api/internal/tenants/import-files', [
            'gym_uuid' => $gym->uuid,
            'kind' => 'class_thumbnails',
            'entries' => [$this->entry('classes/thumbs/spin.jpg', 'thumb', 'public')],
        ])->assertOk()->json();
        $this->assertSame(1, $result['copied']);
        $moved = 'classes/thumbs/spin-'.substr(sha1('thumb'), 0, 12).'.jpg';
        $this->assertSame($moved, $class->fresh()->thumbnail_path);
        $this->assertSame('someone-elses', Storage::disk('public')->get('classes/thumbs/spin.jpg'));

        foreach (['product_thumbnails' => ['products/thumbs/shake.jpg', 'shake'], 'product_category_images' => ['categories/drinks.jpg', 'drinks']] as $kind => [$path, $bytes]) {
            $this->assertSame(1, $this->postJson('/api/internal/tenants/import-files', [
                'gym_uuid' => $gym->uuid,
                'kind' => $kind,
                'entries' => [$this->entry($path, $bytes, 'public')],
            ])->assertOk()->json('copied'), $kind);
        }
        $this->assertSame('products/thumbs/shake.jpg', $product->fresh()->thumbnail_path);

        $this->assertSame(1, $this->postJson('/api/internal/tenants/import-files', [
            'gym_uuid' => $gym->uuid,
            'kind' => 'inbound_emails',
            'entries' => [$this->entry('mailcow-inbound/2026/10/17/abc.eml', 'raw-mime', 'local')],
        ])->assertOk()->json('copied'));
        $this->assertSame('mailcow-inbound/2026/10/17/abc.eml', DB::table('reach_conversation_ingress_events')->where('id', $emailId)->value('object_key'));
    }

    #[Test]
    public function a_dry_run_of_any_kind_on_the_target_writes_nothing(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create();
        $new = (int) $gym->id;
        $old = $new + 1000;
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'photo_path' => "member-photos/{$old}/face.jpg"]);

        $result = $this->postJson('/api/internal/tenants/import-files', [
            'gym_uuid' => $gym->uuid,
            'kind' => 'gym_folders',
            'entries' => [$this->entry("member-photos/{$old}/face.jpg", 'face')],
            'dry_run' => true,
        ])->assertOk()->json();

        $this->assertSame(1, $result['copied']);
        $this->assertSame([['path' => "member-photos/{$old}/face.jpg", 'destination' => "member-photos/{$new}/face.jpg", 'action' => 'copy']], $result['files']);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame("member-photos/{$old}/face.jpg", $member->fresh()->photo_path);
    }

    #[Test]
    public function a_gym_leaving_the_admin_node_takes_its_support_messages_and_every_kind_of_file(): void
    {
        [, $target] = $this->cluster();
        $gym = Gym::factory()->create(['subdomain' => 'ironworks', 'server_node_id' => null]);
        $id = (int) $gym->id;
        $ticket = $this->ticket($gym);
        $file = "support-tickets/{$ticket}/messages/1/".str_repeat('d', 40).'.pdf';
        Storage::disk('public')->put($file, 'support-bytes');
        $this->message($ticket, [$this->attachment($file)]);
        Storage::disk('local')->put("gyms/{$id}/check-in-captures/2026/10/17/capture_1.jpg", 'capture');
        Storage::disk('local')->put("fingerprint-log-sync/{$id}/offsets/a.json", '{}');

        $this->fakeNodes(target: $target);

        $result = app(TenantMigrationService::class)->migrate($gym, $target, false);

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $migration = TenantMigration::query()->findOrFail($result['migration_id']);

        // The data package now counts the child rows a client node's export
        // already carried.
        $this->assertSame(1, $migration->metadata['export_counts']['table_counts']['support_ticket_messages'] ?? null);

        $counts = $migration->metadata['file_transfer']['counts'];
        $this->assertSame(['sent' => 1, 'copied' => 1, 'missing_on_source' => 0], $counts['support_attachments']);
        $this->assertSame(['sent' => 2, 'copied' => 2, 'missing_on_source' => 0], $counts['gym_folders']);
        $this->assertEqualsCanonicalizing(TenantFileTransferService::KINDS, array_keys($counts));
        Http::assertSent(fn (Request $request): bool => str_ends_with(strtok($request->url(), '?'), '/tenants/import-files')
            && $request['kind'] === 'support_attachments'
            && base64_decode($request['entries'][0]['data']) === 'support-bytes');
    }

    #[Test]
    public function a_gym_moving_onto_the_admin_node_from_a_client_node_brings_its_folders_and_attachments(): void
    {
        [$admin, $source] = $this->cluster();
        $gym = Gym::factory()->create(['server_node_id' => null]);
        $new = (int) $gym->id;
        $old = 1;
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'photo_path' => "member-photos/{$old}/face.jpg"]);
        $ticket = $this->ticket($gym);
        $attachment = 'support-tickets/77/messages/88/'.str_repeat('e', 40).'.pdf';
        $messageId = $this->message($ticket, [['url' => 'https://man-flexfitness.gyms.software/storage/'.$attachment]]);

        $this->fakeNodes(source: $source, sourceEntries: [
            'gym_folders' => [$this->entry("member-photos/{$old}/face.jpg", 'face')],
            'support_attachments' => [$this->entry($attachment, 'pdf-bytes', 'public')],
        ]);

        $result = app(TenantMigrationService::class)->copyGymFiles($gym, $source, $admin);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame('face', Storage::disk('local')->get("member-photos/{$new}/face.jpg"));
        $this->assertSame("member-photos/{$new}/face.jpg", $member->fresh()->photo_path);
        $synced = json_decode(DB::table('support_ticket_messages')->where('id', $messageId)->value('attachments'), true);
        $this->assertSame("support-tickets/{$ticket}/messages/{$messageId}/".basename($attachment), $synced[0]['path']);
        $this->assertSame('pdf-bytes', Storage::disk('public')->get($synced[0]['path']));
    }

    #[Test]
    public function a_gym_moving_between_client_nodes_has_every_kind_passed_on(): void
    {
        [, $source] = $this->cluster();
        $target = $this->node('client-target', false);
        $gym = Gym::factory()->create(['server_node_id' => $source->id]);
        $entries = [
            'gym_folders' => [$this->entry('gyms/4/flex-dark.png', 'logo')],
            'support_attachments' => [$this->entry('support-tickets/1/messages/2/'.str_repeat('f', 40).'.pdf', 'pdf', 'public')],
            'class_thumbnails' => [$this->entry('classes/thumbs/spin.jpg', 'thumb', 'public')],
        ];
        $this->fakeNodes(source: $source, sourceEntries: $entries, target: $target);

        $result = app(TenantMigrationService::class)->copyGymFiles($gym, $source, $target);

        $this->assertTrue($result['success'], $result['message']);
        foreach ($entries as $kind => $sent) {
            $this->assertSame(['sent' => 1, 'copied' => 1, 'missing_on_source' => 0], $result['counts'][$kind], $kind);
            Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), $target->url)
                && $request['kind'] === $kind
                && $request['entries'] === $sent);
        }
        // In the move's own order: the folder sweep comes after the kinds with rows.
        $this->assertSame(['class_thumbnails', 'support_attachments', 'gym_folders'], array_column($result['files'], 'kind'));
    }

    #[Test]
    public function a_move_stops_before_the_switch_over_when_the_target_saves_fewer_photos_than_were_sent(): void
    {
        [, $target] = $this->cluster();
        $gym = Gym::factory()->create(['subdomain' => 'ironworks', 'server_node_id' => null]);
        foreach (['a', 'b'] as $name) {
            $path = "member-photos/{$gym->id}/{$name}.jpg";
            Storage::disk('local')->put($path, $name);
            User::factory()->member()->create(['gym_id' => $gym->id, 'photo_path' => $path]);
        }

        $this->photosImported = ['member_photos_imported' => 1, 'webcam_photos_imported' => 0, 'gym_media_imported' => 0];
        $this->fakeNodes(target: $target);

        $result = app(TenantMigrationService::class)->migrate($gym, $target, false);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('1 of 2 member photos did not reach the target', $result['message']);
        $this->assertStringContainsString('stays on the source', $result['message']);
        $this->assertNull($gym->fresh()->server_node_id);
        $this->assertNull($gym->fresh()->pending_server_node_id);

        $migration = TenantMigration::query()->findOrFail($result['migration_id']);
        $this->assertSame('failed', $migration->status);
        $this->assertSame(['sent' => 2, 'copied' => 1], $migration->metadata['photo_transfer']['counts']['member_photos']);

        // When the target saves them all, the move goes on and keeps the counts.
        $this->photosImported['member_photos_imported'] = 2;
        $result = app(TenantMigrationService::class)->migrate($gym->fresh(), $target, false);
        $this->assertTrue($result['success'], $result['message'] ?? '');
        $migration = TenantMigration::query()->findOrFail($result['migration_id']);
        $this->assertSame(['sent' => 2, 'copied' => 2], $migration->metadata['photo_transfer']['counts']['member_photos']);
    }

    #[Test]
    public function the_repair_command_copies_every_kind_after_a_dry_run_for_the_gyms_last_move_only(): void
    {
        [$admin, $source] = $this->cluster();
        $elsewhere = $this->node('uk-london-1', false);
        $gym = Gym::factory()->create(['subdomain' => 'flexfitness', 'server_node_id' => null]);
        $new = (int) $gym->id;
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'photo_path' => 'member-photos/1/face.jpg']);
        DB::table('gyms')->where('id', $gym->id)->update(['settings' => json_encode([
            'website' => ['seo' => ['image' => '/storage/website/1/seo/og.jpg']],
        ])]);
        $this->fakeNodes(source: $source, sourceEntries: [
            'gym_folders' => [$this->entry('member-photos/1/face.jpg', 'face')],
            'website_media' => [$this->entry('website/1/seo/og.jpg', 'og', 'public')],
        ]);

        // No finished move from that node yet.
        $this->artisan('tenant:copy-gym-files', ['gym' => 'flexfitness', '--from' => (string) $source->id, '--dry-run' => true])->assertFailed();

        $migration = $this->completedMove($gym, $source, $admin);

        $this->artisan('tenant:copy-gym-files', ['gym' => 'flexfitness', '--from' => (string) $source->id, '--dry-run' => true])
            ->expectsOutputToContain('Dry run: nothing is written.')
            ->expectsOutputToContain('Settings that would change:')
            ->expectsOutputToContain('website.seo.image')
            ->assertSuccessful();
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame('member-photos/1/face.jpg', $member->fresh()->photo_path);
        $this->assertNotContains('gym_files_repair', array_column($migration->fresh()->migration_log ?? [], 'step'));

        $this->artisan('tenant:copy-gym-files', ['gym' => (string) $gym->id, '--from' => $source->name])
            ->expectsOutputToContain('Settings changed:')
            ->assertSuccessful();
        $this->assertSame('face', Storage::disk('local')->get("member-photos/{$new}/face.jpg"));
        $this->assertSame("member-photos/{$new}/face.jpg", $member->fresh()->photo_path);
        $this->assertSame("/storage/website/{$new}/seo/og.jpg", data_get($gym->fresh()->settings, 'website.seo.image'));
        $this->assertContains('gym_files_repair', array_column($migration->fresh()->migration_log, 'step'));

        // Again: nothing to do. --only limits the kinds.
        $this->artisan('tenant:copy-gym-files', ['gym' => 'flexfitness', '--from' => (string) $source->id, '--only' => 'website_media'])
            ->expectsOutputToContain('No setting changed.')
            ->assertSuccessful();
        $this->artisan('tenant:copy-gym-files', ['gym' => 'flexfitness', '--from' => (string) $source->id, '--only' => 'website_media,nonsense'])
            ->expectsOutputToContain('Unknown kind: nonsense')
            ->assertFailed();

        // Refused: a later move came from elsewhere, the node it is on now, no --from, a move under way.
        $this->completedMove($gym, $elsewhere, $admin);
        $this->artisan('tenant:copy-gym-files', ['gym' => 'flexfitness', '--from' => (string) $source->id])
            ->expectsOutputToContain("the gym's last finished move was not from")
            ->assertFailed();
        $this->artisan('tenant:copy-gym-files', ['gym' => 'flexfitness', '--from' => 'admin'])->assertFailed();
        $this->artisan('tenant:copy-gym-files', ['gym' => 'flexfitness'])->assertFailed();
        $this->completedMove($gym, $source, $admin);
        DB::table('gyms')->where('id', $gym->id)->update(['pending_server_node_id' => $elsewhere->id]);
        $this->artisan('tenant:copy-gym-files', ['gym' => 'flexfitness', '--from' => (string) $source->id])
            ->expectsOutputToContain('a move of this gym is under way')
            ->assertFailed();
    }

    /**
     * @return array<string,string>
     */
    private function entry(string $path, string $bytes, string $disk = 'local'): array
    {
        return ['disk' => $disk, 'path' => $path, 'sha1' => sha1($bytes), 'data' => base64_encode($bytes)];
    }

    private function ticket(Gym $gym): int
    {
        return (int) DB::table('support_tickets')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $gym->id,
            'subject' => 'Door reader',
            'status' => 'open',
            'priority' => 'normal',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  list<array<string,mixed>>  $attachments
     */
    private function message(int $ticketId, array $attachments): int
    {
        return (int) DB::table('support_ticket_messages')->insertGetId([
            'support_ticket_id' => $ticketId,
            'body' => 'See attached',
            'is_admin_reply' => false,
            'attachments' => json_encode($attachments),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array<string,string>
     */
    private function attachment(string $path): array
    {
        return ['disk' => 'public', 'path' => $path, 'url' => 'https://man-flexfitness.gyms.software/storage/'.$path, 'original_name' => basename($path)];
    }

    private function capture(Gym $gym, string $path): int
    {
        return (int) DB::table('webcam_captures')->insertGetId([
            'gym_id' => $gym->id,
            's3_key' => $path,
            'local_path' => $path,
            'reason' => 'manual_capture',
            'captured_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function inboundEmail(Gym $gym, string $key): int
    {
        return (int) DB::table('reach_conversation_ingress_events')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $gym->id,
            'provider_message_id' => (string) Str::uuid(),
            'bucket' => 'local-mailcow',
            'object_key' => $key,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * This test runs as the admin node, with one client node.
     *
     * @return array{0: ServerNode, 1: ServerNode}
     */
    private function cluster(): array
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');

        $admin = $this->node('admin-01', true);
        $client = $this->node('man-flexfitness', false);
        config()->set('cluster.node_id', (string) $admin->uuid);
        config()->set('cluster.admin_node_uuid', (string) $admin->uuid);

        $cloudflare = Mockery::mock(CloudflareSaasService::class);
        $cloudflare->shouldReceive('baseDomain')->andReturn('gyms.software');
        $cloudflare->shouldReceive('isEnabled')->andReturnFalse();
        $this->app->instance(CloudflareSaasService::class, $cloudflare);

        return [$admin, $client];
    }

    /**
     * The source sends $sourceEntries by kind, and the target takes every
     * file it is sent. $this->photosImported is what the target says it
     * saved of the photo package, read at each request.
     *
     * @param  array<string, list<array<string,string>>>  $sourceEntries
     */
    private function fakeNodes(?ServerNode $source = null, array $sourceEntries = [], ?ServerNode $target = null): void
    {
        Http::fake(function (Request $request) use ($source, $sourceEntries, $target) {
            $url = strtok($request->url(), '?');

            if (str_ends_with($url, '/api/internal/stats')) {
                return Http::response(['success' => true, 'stats' => ['version' => 4, 'shell_exec_available' => true]]);
            }

            if ($source !== null && str_starts_with($url, $source->url) && str_ends_with($url, '/tenants/export-files')) {
                return Http::response([
                    'success' => true,
                    'kind' => $request['kind'],
                    'files' => $sourceEntries[$request['kind']] ?? [],
                    'missing' => 0,
                    'next_after_id' => null,
                ]);
            }

            if ($target !== null && str_starts_with($url, $target->url) && str_ends_with($url, '/tenants/import-photos')) {
                return Http::response(['success' => true] + $this->photosImported);
            }

            if ($target !== null && str_starts_with($url, $target->url) && str_ends_with($url, '/tenants/import-files')) {
                $entries = (array) $request['entries'];

                return Http::response([
                    'success' => true,
                    'kind' => $request['kind'],
                    'copied' => count($entries),
                    'failed' => [],
                    'files' => array_map(fn (array $entry): array => [
                        'path' => $entry['path'],
                        'destination' => $entry['path'],
                        'action' => 'copy',
                    ], $entries),
                    'settings_changed' => [],
                ]);
            }

            return Http::response(['success' => true]);
        });
    }

    private function completedMove(Gym $gym, ServerNode $from, ServerNode $to): TenantMigration
    {
        return TenantMigration::query()->create([
            'gym_id' => $gym->id,
            'from_node_id' => (bool) $from->is_admin_node ? null : $from->id,
            'to_node_id' => $to->id,
            'status' => 'completed',
            'metadata' => ['flow_version' => 2, 'cutover_applied' => true],
        ]);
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
