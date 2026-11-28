<?php

namespace Tests\Feature;

use App\Jobs\NotifyGymOwnerNodeReadyJob;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Models\TenantMigration;
use App\Models\User;
use App\Services\CloudflareSaasService;
use App\Services\TenantMigrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * With "purge source" on, a gym move deletes the source copy. It must keep
 * that copy when traffic may still be reaching it (Cloudflare did not switch)
 * or when the source took writes after the export, because then the source
 * holds the only copy of those rows.
 */
class TenantMigrationSourcePurgeHoldTest extends TestCase
{
    use RefreshDatabase;

    private ServerNode $source;

    private ServerNode $target;

    protected function setUp(): void
    {
        parent::setUp();

        // A move copies everything in the gym's folders, so these tests must
        // not see files other tests left on the real disks under the same id.
        Storage::fake('local');
        Storage::fake('public');

        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');

        $admin = $this->node('admin-01', true);
        $this->source = $this->node('client-source', false);
        $this->target = $this->node('client-target', false);

        config()->set('cluster.node_id', (string) $admin->uuid);
        config()->set('cluster.admin_node_uuid', (string) $admin->uuid);
    }

    #[Test]
    public function the_source_is_kept_when_cloudflare_routing_fails(): void
    {
        $this->fakeNodes(sourceCheckInsNow: 5);
        $cloudflare = Mockery::mock(CloudflareSaasService::class);
        $cloudflare->shouldReceive('baseDomain')->andReturn('gyms.software');
        $cloudflare->shouldReceive('isEnabled')->andReturnTrue();
        $cloudflare->shouldReceive('updateCustomHostname')
            ->andReturn(['success' => false, 'message' => 'Cloudflare API unavailable']);
        $this->app->instance(CloudflareSaasService::class, $cloudflare);

        $gym = $this->gym();

        $result = app(TenantMigrationService::class)->migrate($gym, $this->target, true);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('tenant:purge-source-copy', $result['message']);
        $this->assertPurgeNotSent();

        $migration = TenantMigration::query()->findOrFail($result['migration_id']);
        $this->assertNotEmpty($migration->metadata['source_purge_held'] ?? null);
        $this->assertSame($this->target->id, (int) $gym->fresh()->server_node_id);
    }

    #[Test]
    public function the_source_is_kept_when_it_took_writes_during_the_switch_over(): void
    {
        // Unchanged just before the switch-over, a new check-in just after it.
        $this->fakeNodes(sourceCheckInsNow: [5, 6]);
        $this->cloudflareOff();

        $gym = $this->gym();

        $result = app(TenantMigrationService::class)->migrate($gym, $this->target, true);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('check_ins', $result['message']);
        $this->assertStringContainsString('--routing-verified', $result['message']);
        $this->assertPurgeNotSent();
        $this->assertSame($this->target->id, (int) $gym->fresh()->server_node_id);
    }

    #[Test]
    public function the_move_stops_before_the_switch_over_when_the_source_took_writes_after_the_export(): void
    {
        $this->fakeNodes(sourceCheckInsNow: 6);
        $this->cloudflareOff();

        $gym = $this->gym();

        $result = app(TenantMigrationService::class)->migrate($gym, $this->target, true);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('check_ins', $result['message']);
        $this->assertPurgeNotSent();

        // The source is still the live copy, with nothing lost.
        $gym->refresh();
        $this->assertSame($this->source->id, (int) $gym->server_node_id);
        $this->assertNull($gym->pending_server_node_id);

        $migration = TenantMigration::query()->findOrFail($result['migration_id']);
        $this->assertSame('failed', $migration->status);
        $this->assertFalse((bool) $migration->metadata['cutover_applied']);
        $this->assertSame(['check_ins' => 5], $migration->metadata['export_counts']['table_counts']);
    }

    #[Test]
    public function resume_keeps_the_source_when_cloudflare_failed_before_the_worker_died(): void
    {
        $this->fakeNodes(sourceCheckInsNow: 5);
        $this->cloudflareOff();

        $gym = $this->gym(['server_node_id' => $this->target->id]);
        $migration = $this->interruptedMigration($gym, [
            'dns_error' => 'Cloudflare API unavailable',
        ], ['dns_updated', 'dns_update_warning']);

        $result = app(TenantMigrationService::class)->resume($gym, $migration);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('tenant:purge-source-copy', $result['message']);
        $this->assertPurgeNotSent();

        $migration->refresh();
        $this->assertSame('completed', $migration->status);
        $this->assertStringContainsString('Cloudflare', (string) $migration->metadata['source_purge_held']);
    }

    #[Test]
    public function resume_keeps_the_source_when_it_took_writes_after_the_export(): void
    {
        $this->fakeNodes(sourceCheckInsNow: 6);
        $this->cloudflareOff();

        $gym = $this->gym(['server_node_id' => $this->target->id]);
        $migration = $this->interruptedMigration($gym, ['dns_error' => null], ['dns_updated', 'dns_sync_complete']);

        $result = app(TenantMigrationService::class)->resume($gym, $migration);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('check_ins', $result['message']);
        $this->assertPurgeNotSent();
        $this->assertSame('completed', $migration->fresh()->status);
    }

    #[Test]
    public function resume_keeps_the_source_when_cloudflare_routing_was_never_confirmed(): void
    {
        $this->fakeNodes(sourceCheckInsNow: 5);
        $this->cloudflareOff();

        $gym = $this->gym(['server_node_id' => $this->target->id]);
        // The worker died during the Cloudflare switch: no result was recorded.
        $migration = $this->interruptedMigration($gym, [], ['dns_updated', 'dns_sync_start']);

        app(TenantMigrationService::class)->resume($gym, $migration);

        $this->assertPurgeNotSent();
        $this->assertNotEmpty($migration->fresh()->metadata['source_purge_held'] ?? null);
    }

    #[Test]
    public function resume_points_cloudflare_at_the_target_when_the_worker_died_during_the_switch(): void
    {
        Queue::fake();
        $this->fakeNodes(sourceCheckInsNow: 5);
        $cloudflare = $this->cloudflareOn();
        $cloudflare->shouldReceive('updateCustomHostname')
            ->once()
            ->with('cf-host-1', 'ironworks', 'client-target.gyms.software')
            ->andReturn(['success' => true]);

        $gym = $this->gym(['server_node_id' => $this->target->id]);
        $this->dedicatedLaunch($gym);
        $migration = $this->interruptedMigration($gym, [], ['dns_updated', 'dns_sync_start']);

        $result = app(TenantMigrationService::class)->resume($gym, $migration);

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $migration->refresh();
        $this->assertContains('dns_sync_complete', array_column($migration->migration_log, 'step'));
        $this->assertNull($migration->metadata['dns_error'] ?? null);

        // Members may have used the source until now, so it is still kept.
        $this->assertPurgeNotSent();
        $this->assertStringContainsString('Resume', (string) $migration->metadata['source_purge_held']);
        // Row counts miss edits, so the message says what to look for.
        $this->assertStringContainsString('payments', $result['message']);

        // Routing is confirmed, so the owner hears their node is ready.
        Queue::assertPushed(NotifyGymOwnerNodeReadyJob::class);
    }

    #[Test]
    public function resume_does_not_email_the_owner_while_cloudflare_still_points_at_the_source(): void
    {
        Queue::fake();
        $this->fakeNodes(sourceCheckInsNow: 5);
        $cloudflare = $this->cloudflareOn();
        $cloudflare->shouldReceive('updateCustomHostname')
            ->once()
            ->andReturn(['success' => false, 'message' => 'Cloudflare API unavailable']);

        $gym = $this->gym(['server_node_id' => $this->target->id]);
        $this->dedicatedLaunch($gym);
        $migration = $this->interruptedMigration($gym, [], ['dns_updated', 'dns_sync_start']);

        $result = app(TenantMigrationService::class)->resume($gym, $migration);

        $this->assertFalse($result['success']);
        $this->assertTrue($result['partial_success']);
        $this->assertStringContainsString('Cloudflare', $result['message']);
        $this->assertPurgeNotSent();

        $migration->refresh();
        $this->assertStringContainsString('Cloudflare API unavailable', (string) $migration->metadata['dns_error']);
        $this->assertContains('dns_update_warning', array_column($migration->migration_log, 'step'));
        Queue::assertNotPushed(NotifyGymOwnerNodeReadyJob::class);
    }

    #[Test]
    public function resume_changes_nothing_when_the_gym_is_no_longer_on_the_target(): void
    {
        Queue::fake();
        $this->fakeNodes(sourceCheckInsNow: 5);
        $cloudflare = $this->cloudflareOn();
        $cloudflare->shouldNotReceive('updateCustomHostname');

        // An operator set the host back to the source after this move stopped.
        $gym = $this->gym(['server_node_id' => $this->source->id]);
        $this->dedicatedLaunch($gym);
        $migration = $this->interruptedMigration($gym, [], ['dns_updated', 'dns_sync_start']);

        $result = app(TenantMigrationService::class)->resume($gym, $migration);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('no longer assigned to the target node', $result['message']);
        $this->assertPurgeNotSent();
        Queue::assertNotPushed(NotifyGymOwnerNodeReadyJob::class);

        // Nothing was deleted, so the row is closed as failed instead of
        // blocking every new move for the gym.
        $migration->refresh();
        $this->assertSame('failed', $migration->status);
        $this->assertStringContainsString('no longer assigned', (string) $migration->metadata['source_purge_held']);
        $this->assertNotContains('dns_sync_complete', array_column($migration->migration_log, 'step'));
        $this->assertSame($this->source->id, (int) $gym->fresh()->server_node_id);

        $preview = app(TenantMigrationService::class)->previewMove($gym->fresh(), $this->target);
        $this->assertNotSame('A migration is already in progress for this gym.', $preview['reason'] ?? null);
        $this->assertSame(0, TenantMigration::query()->where('gym_id', $gym->id)->inProgress()->count());

        // Resume is off for the closed row. A second click must not start a new
        // move that copies the gym over the target.
        $this->assertFalse($migration->canResume());
        $again = app(TenantMigrationService::class)->resume($gym->fresh(), $migration->fresh());
        $this->assertFalse($again['success']);
        $this->assertStringContainsString('does not restart this move', $again['message']);
        $this->assertSame(1, TenantMigration::query()->where('gym_id', $gym->id)->count());
        $this->assertSame('failed', $migration->fresh()->status);
    }

    #[Test]
    public function resume_closes_a_cleanup_failed_move_when_the_source_still_has_the_gym(): void
    {
        Queue::fake();
        $this->fakeNodes(sourceCheckInsNow: 5);
        $this->cloudflareOff();

        // The purge failed and rolled back, then the host was set back to the source.
        $gym = $this->gym(['server_node_id' => $this->source->id]);
        $migration = $this->interruptedMigration($gym, [], ['dns_updated', 'dns_sync_complete', 'cleanup_start', 'cleanup_failed']);
        $migration->update(['status' => 'cleanup_failed']);

        $result = app(TenantMigrationService::class)->resume($gym, $migration);

        // The source answers with the gym, so nothing was deleted: close the row
        // as failed instead of leaving a move nobody can finish.
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('deleted nothing', $result['message']);
        $this->assertPurgeNotSent();
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'client-source.gyms.software/api/internal/tenants/export-single-db-package')
            && ($request['counts_only'] ?? false) === true);

        $migration->refresh();
        $this->assertSame('failed', $migration->status);
        $this->assertFalse($migration->canResume());
        $this->assertSame(0, TenantMigration::query()->where('gym_id', $gym->id)->inProgress()->count());
        $this->assertSame($this->source->id, (int) $gym->fresh()->server_node_id);

        // A failed move never has its source purged by the command either.
        $this->assertSame(1, Artisan::call('tenant:purge-source-copy '.$migration->id.' --routing-verified --discard-source-changes'));
        $this->assertPurgeNotSent();
    }

    #[Test]
    public function resume_keeps_a_purged_move_open_until_the_host_is_back_on_the_target(): void
    {
        Queue::fake();
        $this->fakeNodes(sourceCheckInsNow: 5, sourceGymGone: true);
        $this->cloudflareOff();

        // The purge of the source went through, but its reply was lost. Then the
        // host was changed by hand.
        $gym = $this->gym(['server_node_id' => $this->source->id]);
        $migration = $this->interruptedMigration($gym, [], ['dns_updated', 'dns_sync_complete', 'cleanup_start']);
        $migration->update(['status' => 'cleanup_failed']);

        $result = app(TenantMigrationService::class)->resume($gym, $migration);

        // The source no longer has the gym, so the target has the data. The row
        // stays open, and the message says the host must go back to the target.
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('no longer has the gym', $result['message']);
        $this->assertStringContainsString('back to the target node, then click Resume', $result['message']);
        $this->assertPurgeNotSent();
        $this->assertSame('cleanup_failed', $migration->fresh()->status);

        // The operator sets the host back to the target and clicks Resume again.
        $gym->update(['server_node_id' => $this->target->id]);
        $result = app(TenantMigrationService::class)->resume($gym->fresh(), $migration->fresh());

        // The stale "host changed" hold no longer applies, so the purge finishes.
        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertStringNotContainsString('no longer assigned', $result['message']);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/tenants/purge-single-db'));

        $migration->refresh();
        $this->assertSame('completed', $migration->status);
        $this->assertNull($migration->metadata['source_purge_held']);
        $this->assertContains('cleanup_hold_cleared', array_column($migration->migration_log, 'step'));
    }

    #[Test]
    public function resume_retries_cloudflare_for_a_row_whose_purge_already_started(): void
    {
        Queue::fake();
        $this->fakeNodes(sourceCheckInsNow: 5);
        $cloudflare = $this->cloudflareOn();
        $cloudflare->shouldReceive('updateCustomHostname')
            ->once()
            ->with('cf-host-1', 'ironworks', 'client-target.gyms.software')
            ->andReturn(['success' => true]);

        // A row from before purge holds: Cloudflare failed, the purge started anyway and failed.
        $gym = $this->gym(['server_node_id' => $this->target->id]);
        $migration = $this->interruptedMigration($gym, [
            'dns_error' => 'Cloudflare API unavailable',
        ], ['dns_updated', 'dns_update_warning', 'cleanup_start']);
        $migration->update(['status' => 'cleanup_failed']);

        $result = app(TenantMigrationService::class)->resume($gym, $migration);

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $migration->refresh();
        $this->assertContains('dns_sync_complete', array_column($migration->migration_log, 'step'));
        $this->assertNull($migration->metadata['dns_error']);

        // Until this Resume members reached the source, and the failed purge
        // (one transaction) left it whole. It holds every payment and check-in
        // since the move, so it is kept for the operator to check.
        $this->assertPurgeNotSent();
        $this->assertSame('completed', $migration->status);
        $this->assertStringContainsString('only confirmed on Resume', (string) $migration->metadata['source_purge_held']);
        $this->assertStringContainsString('payments', $result['message']);
        $this->assertStringContainsString('tenant:purge-source-copy', $result['message']);
    }

    #[Test]
    public function resume_keeps_the_source_of_a_purge_started_row_when_the_cloudflare_retry_fails(): void
    {
        Queue::fake();
        $this->fakeNodes(sourceCheckInsNow: 5);
        $cloudflare = $this->cloudflareOn();
        $cloudflare->shouldReceive('updateCustomHostname')
            ->once()
            ->andReturn(['success' => false, 'message' => 'Cloudflare API unavailable']);

        $gym = $this->gym(['server_node_id' => $this->target->id]);
        $migration = $this->interruptedMigration($gym, [
            'dns_error' => 'Cloudflare API unavailable',
        ], ['dns_updated', 'dns_update_warning', 'cleanup_start']);
        $migration->update(['status' => 'cleanup_failed']);

        $result = app(TenantMigrationService::class)->resume($gym, $migration);

        $this->assertFalse($result['success']);
        $this->assertTrue($result['partial_success']);
        $this->assertPurgeNotSent();

        $migration->refresh();
        $this->assertSame('completed', $migration->status);
        $this->assertStringContainsString('did not switch', (string) $migration->metadata['source_purge_held']);
        Queue::assertNotPushed(NotifyGymOwnerNodeReadyJob::class);
    }

    #[Test]
    public function a_cut_short_file_list_from_the_source_is_recorded_with_its_full_count(): void
    {
        Storage::fake('local');

        $gym = $this->gym(['server_node_id' => $this->target->id]);
        $migration = $this->interruptedMigration($gym, [], ['dns_updated', 'dns_sync_complete']);

        // A busy gym: the source sends two paths of 40,000 and keeps the full list itself.
        $kept = app(TenantMigrationService::class)->recordSourceFilesKept($migration, $this->source, [
            'success' => true,
            'total_paths' => 40000,
            'files_kept_after_migration' => true,
            'kept_paths_truncated' => true,
            'by_source' => ['webcam_captures.s3_key' => 39999, 'user_documents.path' => 1],
            'source_list_file' => 'purged-gyms/abc-files-kept.json',
            'kept_paths' => [
                ['path' => 'user-documents/12/id-proof.pdf', 'sources' => ['user_documents.path'], 'disks' => ['local']],
                ['path' => 'webcam/1.jpg', 'sources' => ['webcam_captures.s3_key'], 'disks' => ['local']],
            ],
        ]);

        $this->assertSame(40000, $kept['count']);

        $migration->refresh();
        $entry = collect($migration->migration_log)->firstWhere('step', 'source_files_kept');
        $this->assertStringContainsString('40000 files stayed', $entry['message']);
        $this->assertStringContainsString('purged-gyms/abc-files-kept.json', $entry['message']);
        $this->assertSame(39999, $entry['context']['by_source']['webcam_captures.s3_key']);
        $this->assertSame(39998, $entry['context']['not_listed_here']);

        $list = json_decode(Storage::disk('local')->get($kept['list_file']), true);
        $this->assertCount(2, $list['files']);
        $this->assertSame(39998, $list['not_listed_here']);
    }

    #[Test]
    public function resume_closes_a_row_whose_source_the_command_already_purged(): void
    {
        $this->fakeNodes(sourceCheckInsNow: 5);
        $this->cloudflareOff();

        // Purged by tenant:purge-source-copy before it closed rows itself.
        $gym = $this->gym(['server_node_id' => $this->target->id]);
        $migration = $this->interruptedMigration($gym, [
            'dns_error' => 'Cloudflare API unavailable',
            'source_purge_held' => 'Cloudflare routing did not switch to the target node.',
        ], ['dns_updated', 'dns_update_warning', 'cleanup_start', 'manual_purge']);
        $migration->update(['status' => 'cleanup_failed']);

        $result = app(TenantMigrationService::class)->resume($gym, $migration);

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertStringContainsString('already purged', $result['message']);
        $this->assertPurgeNotSent();

        $migration->refresh();
        $this->assertSame('completed', $migration->status);
        $this->assertTrue($migration->metadata['source_cleanup_succeeded']);
        $this->assertNull($migration->metadata['source_purge_held']);
    }

    #[Test]
    public function a_resume_held_for_another_reason_still_says_cloudflare_failed(): void
    {
        $this->fakeNodes(sourceCheckInsNow: 5);
        $cloudflare = $this->cloudflareOn();
        $cloudflare->shouldReceive('updateCustomHostname')
            ->andReturn(['success' => false, 'message' => 'Cloudflare API unavailable']);

        $gym = $this->gym(['server_node_id' => $this->target->id]);
        $migration = $this->interruptedMigration($gym, [
            'source_purge_held' => 'the source took new rows after the export: check_ins.',
        ], ['dns_updated', 'dns_sync_start']);

        $result = app(TenantMigrationService::class)->resume($gym, $migration);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('check_ins', $result['message']);
        $this->assertStringContainsString('Cloudflare still does not send', $result['message']);
        $this->assertPurgeNotSent();
    }

    #[Test]
    public function the_held_purge_message_gives_a_command_that_the_command_accepts(): void
    {
        $this->fakeNodes(sourceCheckInsNow: 5);
        $cloudflare = $this->cloudflareOn();
        $cloudflare->shouldReceive('updateCustomHostname')
            ->andReturn(['success' => false, 'message' => 'Cloudflare API unavailable']);

        // A row held before export counts were recorded: the command will also
        // ask for --discard-source-changes, so the message must name it.
        $gym = $this->gym(['server_node_id' => $this->target->id]);
        $migration = $this->interruptedMigration($gym, ['export_counts' => null], ['dns_updated', 'dns_sync_start']);

        $result = app(TenantMigrationService::class)->resume($gym, $migration);

        $this->assertStringContainsString('--discard-source-changes', $result['message']);
        $this->assertSame(0, $this->dryRunOfCommandIn($result['message']));

        // With counts recorded and only routing in doubt, the flag is not needed.
        $other = $this->gym(['server_node_id' => $this->target->id, 'subdomain' => 'otherworks', 'cloudflare_hostname_id' => 'cf-host-2']);
        $counted = $this->interruptedMigration($other, [], ['dns_updated', 'dns_sync_start']);

        $result = app(TenantMigrationService::class)->resume($other, $counted);

        $this->assertStringNotContainsString('--discard-source-changes', $result['message']);
        $this->assertSame(0, $this->dryRunOfCommandIn($result['message']));
    }

    #[Test]
    public function the_files_the_source_kept_are_recorded_on_the_move(): void
    {
        Storage::fake('local');
        $this->fakeNodes(sourceCheckInsNow: 5, keptPaths: [
            ['path' => 'user-documents/12/id-proof.pdf', 'sources' => ['user_documents.path'], 'disks' => ['local']],
            ['path' => 'member-photos/41/jo.jpg', 'sources' => ['users.photo_path'], 'disks' => ['local']],
        ]);
        $this->cloudflareOff();

        $result = app(TenantMigrationService::class)->migrate($this->gym(), $this->target, true);

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $migration = TenantMigration::query()->findOrFail($result['migration_id']);

        $kept = $migration->metadata['source_files_kept'];
        $this->assertSame(2, $kept['count']);
        $this->assertStringContainsString('client-source', $kept['source_node']);

        $entry = collect($migration->migration_log)->firstWhere('step', 'source_files_kept');
        $this->assertNotNull($entry);
        $this->assertSame($this->source->id, $entry['context']['source_node_id']);

        $list = json_decode(Storage::disk('local')->get($kept['list_file']), true);
        $this->assertSame(
            ['user-documents/12/id-proof.pdf', 'member-photos/41/jo.jpg'],
            array_column($list['files'], 'path')
        );
    }

    #[Test]
    public function an_admin_local_move_keeps_the_files_and_sends_the_logo_even_without_member_photos(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('gyms/logo.png', 'logo');

        $gym = $this->gym(['server_node_id' => null, 'logo_path' => 'gyms/logo.png']);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        CheckIn::factory()->create(['gym_id' => $gym->id, 'user_id' => $member->id]);

        $this->fakeNodes(sourceCheckInsNow: 0, onTargetImport: fn () => null);
        $this->cloudflareOff();

        $result = app(TenantMigrationService::class)->migrate($gym, $this->target, true);

        $this->assertTrue($result['success'], $result['message'] ?? '');

        // The logo went to the target although the gym has no member photos.
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'client-target.gyms.software/api/internal/tenants/import-photos'));

        // The rows are gone, the files are not, and the move says which files stayed.
        $this->assertFalse(User::query()->whereKey($member->id)->exists());
        Storage::disk('local')->assertExists('gyms/logo.png');

        $migration = TenantMigration::query()->findOrFail($result['migration_id']);
        $this->assertTrue((bool) $migration->metadata['source_cleanup_succeeded']);
        $this->assertContains('gyms/logo.png', array_column(
            json_decode(Storage::disk('local')->get($migration->metadata['source_files_kept']['list_file']), true)['files'],
            'path'
        ));
    }

    #[Test]
    public function resume_does_not_purge_a_source_the_move_was_told_to_keep(): void
    {
        $this->fakeNodes(sourceCheckInsNow: 5);
        $this->cloudflareOff();

        $gym = $this->gym(['server_node_id' => $this->target->id]);
        $migration = $this->interruptedMigration($gym, [
            'dns_error' => null,
            'purge_source_after_migration' => false,
        ], ['dns_updated', 'dns_sync_complete']);

        $result = app(TenantMigrationService::class)->resume($gym, $migration);

        $this->assertTrue($result['success']);
        $this->assertPurgeNotSent();
        $this->assertTrue((bool) $migration->fresh()->metadata['cleanup_skipped']);
    }

    #[Test]
    public function resume_purges_when_routing_switched_and_nothing_changed(): void
    {
        $this->fakeNodes(sourceCheckInsNow: 5);
        $this->cloudflareOff();

        $gym = $this->gym(['server_node_id' => $this->target->id]);
        $migration = $this->interruptedMigration($gym, ['dns_error' => null], ['dns_updated', 'dns_sync_complete']);

        $result = app(TenantMigrationService::class)->resume($gym, $migration);

        $this->assertTrue($result['success']);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'client-source.gyms.software/api/internal/tenants/purge-single-db'));
        $this->assertSame('completed', $migration->fresh()->status);
    }

    #[Test]
    public function an_admin_local_move_stops_before_the_switch_over_when_a_local_row_was_added(): void
    {
        $gym = $this->gym(['server_node_id' => null]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        CheckIn::factory()->create(['gym_id' => $gym->id, 'user_id' => $member->id]);

        // A member checks in on the admin while the target imports the package.
        $this->fakeNodes(
            sourceCheckInsNow: 0,
            onTargetImport: fn () => CheckIn::factory()->create(['gym_id' => $gym->id, 'user_id' => $member->id]),
        );
        $this->cloudflareOff();

        $result = app(TenantMigrationService::class)->migrate($gym, $this->target, true);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('check_ins', $result['message']);
        $this->assertNull($gym->fresh()->server_node_id);
        $this->assertSame(2, CheckIn::query()->where('gym_id', $gym->id)->count());
        $this->assertTrue(User::query()->whereKey($member->id)->exists());
    }

    #[Test]
    public function an_admin_local_source_is_kept_when_a_local_row_is_added_after_the_switch_over(): void
    {
        $gym = $this->gym(['server_node_id' => null]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        CheckIn::factory()->create(['gym_id' => $gym->id, 'user_id' => $member->id]);

        // The partner settings push to the target runs after the switch-over;
        // a check-in lands on the admin copy at that moment.
        config()->set('services.gocardless.partner_client_id', 'partner-client');
        $this->fakeNodes(
            sourceCheckInsNow: 0,
            onTargetImport: fn () => null,
            onPartnerSync: fn () => CheckIn::factory()->create(['gym_id' => $gym->id, 'user_id' => $member->id]),
        );
        $this->cloudflareOff();

        $result = app(TenantMigrationService::class)->migrate($gym, $this->target, true);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('check_ins', $result['message']);
        $this->assertStringContainsString('tenant:purge-source-copy', $result['message']);
        $this->assertSame($this->target->id, (int) $gym->fresh()->server_node_id);

        // Nothing was purged locally.
        $this->assertSame(2, CheckIn::query()->where('gym_id', $gym->id)->count());
        $this->assertTrue(User::query()->whereKey($member->id)->exists());

        $migration = TenantMigration::query()->findOrFail($result['migration_id']);
        $this->assertNotEmpty($migration->metadata['source_purge_held'] ?? null);
    }

    #[Test]
    public function an_admin_local_source_is_purged_when_nothing_changed(): void
    {
        $gym = $this->gym(['server_node_id' => null]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        CheckIn::factory()->create(['gym_id' => $gym->id, 'user_id' => $member->id]);

        $this->fakeNodes(sourceCheckInsNow: 0, onTargetImport: fn () => null);
        $this->cloudflareOff();

        $result = app(TenantMigrationService::class)->migrate($gym, $this->target, true);

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame($this->target->id, (int) $gym->fresh()->server_node_id);
        $this->assertSame(0, CheckIn::query()->where('gym_id', $gym->id)->count());
        $this->assertFalse(User::query()->whereKey($member->id)->exists());

        $migration = TenantMigration::query()->findOrFail($result['migration_id']);
        $this->assertTrue((bool) $migration->metadata['source_cleanup_succeeded']);
        $this->assertArrayNotHasKey('source_purge_held', $migration->metadata);
    }

    #[Test]
    public function the_source_is_purged_when_routing_switched_and_nothing_changed(): void
    {
        $this->fakeNodes(sourceCheckInsNow: 5);
        $this->cloudflareOff();

        $gym = $this->gym();

        $result = app(TenantMigrationService::class)->migrate($gym, $this->target, true);

        $this->assertTrue($result['success']);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'client-source.gyms.software/api/internal/tenants/purge-single-db'));

        $migration = TenantMigration::query()->findOrFail($result['migration_id']);
        $this->assertSame('completed', $migration->status);
        $this->assertTrue((bool) $migration->metadata['source_cleanup_succeeded']);
    }

    #[Test]
    public function the_source_node_answers_a_counts_only_export_without_the_package(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\ValidateInternalApiRequest::class);
        $gym = Gym::factory()->create();

        $response = $this->postJson('/api/internal/tenants/export-single-db-package', [
            'gym_uuid' => $gym->uuid,
            'counts_only' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonMissingPath('package_data');
        $this->assertIsArray($response->json('table_counts'));
        $this->assertIsInt($response->json('user_count'));
    }

    /**
     * @param int|list<int> $sourceCheckInsNow what each counts-only re-check of
     *                                         the source answers, in order (the last repeats)
     * @param bool $sourceGymGone the source node answers as it does once its copy is purged
     */
    private function fakeNodes(
        int|array $sourceCheckInsNow,
        ?\Closure $onTargetImport = null,
        ?\Closure $onPartnerSync = null,
        ?array $keptPaths = null,
        bool $sourceGymGone = false,
    ): void {
        $source = 'https://client-source.gyms.software/api/internal';
        $target = 'https://client-target.gyms.software/api/internal';
        $answers = is_array($sourceCheckInsNow) ? $sourceCheckInsNow : [$sourceCheckInsNow];

        Http::fake(function (Request $request) use ($source, $target, &$answers, $onTargetImport, $onPartnerSync, $keptPaths, $sourceGymGone) {
            $url = strtok($request->url(), '?');

            if ($sourceGymGone && $url === $source.'/tenants/export-single-db-package') {
                return Http::response(['success' => false, 'message' => 'Gym not found.'], 404);
            }

            if ($sourceGymGone && $url === $source.'/tenants/purge-single-db') {
                return Http::response(['success' => true, 'message' => 'Gym not found on this node (already purged).', 'file_cleanup' => null]);
            }

            if ($url === $source.'/tenants/purge-single-db' && $keptPaths !== null) {
                // What a source node answers after a move: rows gone, files kept and listed.
                return Http::response([
                    'success' => true,
                    'purged_users' => 1,
                    'purged_gym_id' => 41,
                    'file_cleanup' => [
                        'success' => true,
                        'total_paths' => count($keptPaths),
                        'files_kept_after_migration' => true,
                        'kept_paths' => $keptPaths,
                    ],
                ]);
            }

            if (str_ends_with($url, '/api/internal/stats')) {
                return Http::response(['success' => true, 'stats' => ['version' => 4, 'shell_exec_available' => true]]);
            }

            if ($url === $target.'/config/gocardless/sync' && $onPartnerSync) {
                $onPartnerSync();
            }

            if ($url === $source.'/tenants/export-single-db-package') {
                if ($request['counts_only'] ?? false) {
                    $now = count($answers) > 1 ? array_shift($answers) : $answers[0];

                    return Http::response([
                        'success' => true,
                        'user_count' => 1,
                        'table_counts' => ['check_ins' => $now],
                    ]);
                }

                return Http::response([
                    'success' => true,
                    'source_gym_id' => 41,
                    'package_encoding' => 'json',
                    'package_data' => '{}',
                    'gym' => $this->sourceSnapshot($request['gym_uuid']),
                    'user_count' => 1,
                    'table_counts' => ['check_ins' => 5],
                ]);
            }

            if ($url === $target.'/tenants/import-single-db-package') {
                if ($onTargetImport) {
                    $onTargetImport();

                    return Http::response(['success' => true]);
                }

                return Http::response([
                    'success' => true,
                    'target_gym_id' => 7,
                    'migrated_users' => 1,
                    'table_counts' => ['check_ins' => 5],
                ]);
            }

            if ($url === $source.'/tenants/export-photos') {
                return Http::response(['success' => true, 'member_photo_count' => 0, 'webcam_photo_count' => 0]);
            }

            return Http::response(['success' => true, 'purged_users' => 1, 'purged_gym_id' => 41]);
        });
    }

    /**
     * Cloudflare switched on. Each test says what updating the gym's hostname returns.
     */
    private function cloudflareOn(): \Mockery\MockInterface
    {
        $cloudflare = Mockery::mock(CloudflareSaasService::class);
        $cloudflare->shouldReceive('baseDomain')->andReturn('gyms.software');
        $cloudflare->shouldReceive('isEnabled')->andReturnTrue();
        $cloudflare->shouldReceive('hostnameForSubdomain')->andReturnUsing(fn (string $subdomain): string => $subdomain.'.gyms.software');
        $cloudflare->shouldReceive('ensureTenantHostnameDnsRecord')->andReturn(['success' => true]);
        $this->app->instance(CloudflareSaasService::class, $cloudflare);

        return $cloudflare;
    }

    /**
     * The target was launched for this gym, so finishing the move emails the owner.
     */
    private function dedicatedLaunch(Gym $gym): void
    {
        ServerNodeLaunch::query()->create([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $gym->id,
            'server_node_id' => $this->target->id,
            'status' => ServerNodeLaunch::STATUS_SUCCEEDED,
            'progress_percent' => 100,
            'request_payload' => ['vultr_region' => 'lhr'],
        ]);
    }

    /**
     * Run the command a held-purge message tells the operator to run, as a dry
     * run (without --force), and return its exit code.
     */
    private function dryRunOfCommandIn(string $message): int
    {
        $this->assertSame(1, preg_match('/`php artisan (tenant:purge-source-copy [^`]+)`/', $message, $match), $message);

        return Artisan::call(trim(str_replace('--force', '', $match[1])));
    }

    private function cloudflareOff(): void
    {
        $cloudflare = Mockery::mock(CloudflareSaasService::class);
        $cloudflare->shouldReceive('baseDomain')->andReturn('gyms.software');
        $cloudflare->shouldReceive('isEnabled')->andReturnFalse();
        $this->app->instance(CloudflareSaasService::class, $cloudflare);
    }

    private function assertPurgeNotSent(): void
    {
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/tenants/purge-'));
    }

    private function gym(array $overrides = []): Gym
    {
        return Gym::factory()->create(array_merge([
            'subdomain' => 'ironworks',
            'cloudflare_hostname_id' => 'cf-host-1',
            'server_node_id' => $this->source->id,
        ], $overrides));
    }

    /**
     * A move whose worker died after the switch-over and before the purge,
     * as the row is left for Resume.
     *
     * @param list<string> $steps
     */
    private function interruptedMigration(Gym $gym, array $metadata, array $steps): TenantMigration
    {
        return TenantMigration::query()->create([
            'gym_id' => $gym->id,
            'from_node_id' => $this->source->id,
            'to_node_id' => $this->target->id,
            'status' => 'updating_dns',
            'metadata' => array_merge([
                'flow_version' => 2,
                'tenancy_mode' => 'single_db',
                'purge_source_after_migration' => true,
                'cutover_applied' => true,
                'export_counts' => ['user_count' => 1, 'table_counts' => ['check_ins' => 5]],
            ], $metadata),
            'migration_log' => array_map(fn (string $step): array => [
                'timestamp' => now()->toIso8601String(),
                'step' => $step,
                'message' => $step,
            ], $steps),
        ]);
    }

    /** @return array<string,mixed> */
    private function sourceSnapshot(string $uuid): array
    {
        return [
            'uuid' => $uuid,
            'name' => 'Iron Works',
            'slug' => 'iron-works',
            'description' => null,
            'email' => 'hello@ironworks.test',
            'phone' => null,
            'website' => null,
            'address_line_1' => null,
            'address_line_2' => null,
            'city' => null,
            'county' => null,
            'postcode' => null,
            'country' => 'GB',
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'locale' => 'en_GB',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'subscription_ends_at' => null,
            'stripe_customer_id' => null,
            'stripe_subscription_id' => null,
            'settings' => [],
            'kiosk_settings' => null,
            'notification_settings' => null,
            'is_active' => true,
        ];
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
