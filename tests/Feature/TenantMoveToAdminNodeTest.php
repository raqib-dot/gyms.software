<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Jobs\NotifyGymOwnerNodeReadyJob;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\SupportTicket;
use App\Models\TenantMigration;
use App\Models\User;
use App\Services\CloudflareSaasService;
use App\Services\TenantMigrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A gym on a client node can move back onto the admin node. The admin cannot
 * post to itself, so the import, photos and files are written here directly.
 * The gym's own data comes from the node that served it; the platform's
 * records about the gym, and the admin-owned parts of its row, stay as the
 * admin has them.
 */
class TenantMoveToAdminNodeTest extends TestCase
{
    use RefreshDatabase;

    private ServerNode $admin;

    private ServerNode $source;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');
        config()->set('tenancy.purge_source_after_migration', false);

        Storage::fake('local');
        Storage::fake('public');
        Sleep::fake();

        $this->admin = $this->node('admin-01', true);
        $this->source = $this->node('client-source', false);

        config()->set('cluster.node_id', (string) $this->admin->uuid);
        config()->set('cluster.admin_node_uuid', (string) $this->admin->uuid);
        config()->set('cluster.admin_url', (string) $this->admin->url);

        $cloudflare = Mockery::mock(CloudflareSaasService::class);
        $cloudflare->shouldReceive('baseDomain')->andReturn('gyms.software');
        $cloudflare->shouldReceive('isEnabled')->andReturnFalse();
        $this->app->instance(CloudflareSaasService::class, $cloudflare);
    }

    #[Test]
    public function a_gym_on_a_client_node_moves_back_onto_the_admin_node(): void
    {
        Queue::fake();
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create([
            'name' => 'Ironworks',
            'phone' => '0113 000 0000',
            'server_node_id' => $this->source->id,
            'subscription_status' => 'active',
            'settings' => [
                'features' => ['reach_enabled' => true],
                'mail' => ['provider' => 'stale admin copy'],
            ],
        ]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id, 'email' => 'owner@ironworks.test']);
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'email' => 'member@ironworks.test']);
        CheckIn::factory()->create(['gym_id' => $gym->id, 'user_id' => $member->id]);
        DB::table('user_documents')->insert([
            'user_id' => $member->id,
            'gym_id' => $gym->id,
            'name' => 'passport.pdf',
            'type' => 'other',
            'path' => 'user-documents/999/passport.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => strlen('passport-bytes'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ticket = SupportTicket::query()->create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'requester_user_id' => $owner->id,
            'subject' => 'Ticket as the node had it',
            'status' => SupportTicket::STATUS_OPEN,
            'priority' => SupportTicket::PRIORITY_HIGH,
            'category' => 'billing',
            'scope' => SupportTicket::SCOPE_PLATFORM_SUPPORT,
        ]);

        // The package as the source node sends it: this gym's rows, exported here.
        $export = $this->postJson('/api/internal/tenants/export-single-db-package', ['gym_uuid' => $gym->uuid])
            ->assertOk()
            ->json();
        $this->assertSame(2, $export['user_count']);
        $this->assertSame(1, $export['table_counts']['check_ins']);
        $this->assertSame(1, $export['table_counts']['support_tickets']);

        // The owner edited the gym on its node since the admin last heard.
        $sourceSnapshot = $export['gym'];
        $sourceSnapshot['name'] = 'Ironworks (edited on the node)';
        $sourceSnapshot['phone'] = '0113 111 1111';
        $sourceSnapshot['subscription_status'] = 'cancelled';
        $sourceSnapshot['settings'] = [
            'mail' => ['provider' => 'smtp'],
            'features' => ['reach_enabled' => false],
            'billing' => ['skipped' => ['by' => 'a stale push']],
        ];
        $sourceSnapshot['kiosk_settings'] = ['theme' => 'lime'];

        // What the admin node holds while the gym is away: no operational rows,
        // the member long gone, and a support ticket synced since the export.
        DB::table('check_ins')->where('gym_id', $gym->id)->delete();
        $member->forceDelete();
        $ticket->update(['subject' => 'Ticket as the admin has it now']);

        $this->fakeSourceNode($export, $sourceSnapshot, $member->uuid);

        $result = app(TenantMigrationService::class)->migrate($gym, $this->admin, false);

        $this->assertTrue($result['success'], $result['message'] ?? '');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'admin-01.gyms.software'));

        $gym->refresh();
        $this->assertNull($gym->server_node_id, 'A gym the admin node serves has no host node recorded.');
        $this->assertNull($gym->pending_server_node_id);

        $migration = TenantMigration::query()->findOrFail($result['migration_id']);
        $this->assertSame('completed', $migration->status);
        $this->assertSame($this->admin->id, (int) $migration->to_node_id);
        $this->assertSame($this->source->id, (int) $migration->from_node_id);
        $this->assertTrue($migration->metadata['target_is_admin_node']);
        $this->assertTrue($migration->metadata['cutover_applied']);
        $steps = array_column($migration->migration_log, 'step');
        $this->assertContains('import_tables_kept', $steps);
        $this->assertContains('partner_settings_sync_complete', $steps);
        $this->assertNotContains('dns_update_warning', $steps);

        // The gym's data is here again, with user references mapped to the rows made here.
        $newMember = User::query()->where('uuid', $member->uuid)->firstOrFail();
        $this->assertSame($gym->id, (int) $newMember->gym_id);
        $this->assertNotSame($member->id, $newMember->id);
        $this->assertSame(1, DB::table('check_ins')->where('gym_id', $gym->id)->count());
        $this->assertSame($newMember->id, (int) DB::table('check_ins')->where('gym_id', $gym->id)->value('user_id'));

        // The admin's own records about the gym were not replaced by the node's copies.
        $this->assertSame(1, SupportTicket::query()->where('gym_id', $gym->id)->count());
        $this->assertSame('Ticket as the admin has it now', $ticket->fresh()->subject);

        // The owner's edits came over; billing stayed the admin's.
        $this->assertSame('Ironworks (edited on the node)', $gym->name);
        $this->assertSame('0113 111 1111', $gym->phone);
        $this->assertSame('active', $gym->subscription_status);
        $this->assertSame('smtp', data_get($gym->settings, 'mail.provider'));
        $this->assertTrue(data_get($gym->settings, 'features.reach_enabled'));
        $this->assertNull(data_get($gym->settings, 'billing.skipped'));
        $this->assertSame(['theme' => 'lime'], $gym->kiosk_settings);

        // Photos and files were saved here, not posted anywhere.
        $this->assertSame('gyms/'.$gym->id.'/logo.png', $gym->logo_path);
        Storage::disk('local')->assertExists('gyms/'.$gym->id.'/logo.png');
        $documentPath = 'user-documents/'.$newMember->id.'/passport.pdf';
        Storage::disk('local')->assertExists($documentPath);
        $this->assertSame('passport-bytes', Storage::disk('local')->get($documentPath));
        $this->assertSame($documentPath, DB::table('user_documents')->where('gym_id', $gym->id)->value('path'));

        // The admin node is nobody's dedicated node, so no "your server is ready" email.
        Queue::assertNotPushed(NotifyGymOwnerNodeReadyJob::class);
    }

    #[Test]
    public function audit_rows_only_the_admin_wrote_survive_a_move_back_onto_it(): void
    {
        Queue::fake();
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create(['server_node_id' => $this->source->id]);
        User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $audit = function (string $event, string $notes, string $at) use ($gym): string {
            $uuid = (string) Str::uuid();
            DB::table('audit_logs')->insert([
                'uuid' => $uuid,
                'gym_id' => $gym->id,
                'auditable_type' => 'App\\Models\\System',
                'auditable_id' => 0,
                'event' => $event,
                'notes' => $notes,
                'created_at' => $at,
                'updated_at' => $at,
            ]);

            return $uuid;
        };

        // Both nodes hold these: the node took copies when the gym left the admin.
        $audit('admin_magic_login', 'before the gym left', '2026-09-01 10:00:00');
        $audit('updated', 'before the gym left', '2026-09-01 10:05:00');
        $nodeOnly = $audit('updated', 'written on the node', '2026-10-01 09:00:00');

        $export = $this->postJson('/api/internal/tenants/export-single-db-package', ['gym_uuid' => $gym->uuid])
            ->assertOk()
            ->json();

        // While the gym was away: the node's row never reached the admin, and the
        // admin wrote its own rows the node never had.
        DB::table('audit_logs')->where('uuid', $nodeOnly)->delete();
        $magicLogin = $audit('admin_magic_login', 'while the gym was away', '2026-10-10 12:00:00');
        $stripe = $audit('stripe_connect_admin', 'while the gym was away', '2026-10-11 12:00:00');

        $this->fakeSourceNode($export, $export['gym'], null);

        $result = app(TenantMigrationService::class)->migrate($gym, $this->admin, false);

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $rows = DB::table('audit_logs')->where('gym_id', $gym->id)->get();
        $this->assertTrue($rows->contains('uuid', $magicLogin));
        $this->assertTrue($rows->contains('uuid', $stripe));
        $this->assertSame(
            [
                'admin_magic_login|before the gym left',
                'admin_magic_login|while the gym was away',
                'stripe_connect_admin|while the gym was away',
                'updated|before the gym left',
                'updated|written on the node',
            ],
            $rows->filter(fn (object $row): bool => in_array($row->notes, ['before the gym left', 'written on the node', 'while the gym was away'], true))
                ->map(fn (object $row): string => $row->event.'|'.$row->notes)
                ->sort()
                ->values()
                ->all(),
        );
    }

    #[Test]
    public function a_gym_the_admin_node_already_serves_cannot_be_moved_there(): void
    {
        $service = app(TenantMigrationService::class);

        $preview = $service->previewMove(Gym::factory()->create(['server_node_id' => null]), $this->admin);
        $this->assertFalse($preview['success']);
        $this->assertSame('Gym is already on the admin node.', $preview['reason']);

        $pointedAtAdminRow = Gym::factory()->create(['server_node_id' => $this->admin->id]);
        $preview = $service->previewMove($pointedAtAdminRow, $this->admin);
        $this->assertSame('Gym is already on the admin node.', $preview['reason']);

        $this->assertDatabaseCount('tenant_migrations', 0);
    }

    #[Test]
    public function preflight_for_a_move_to_the_admin_node_reads_this_node_instead_of_calling_it(): void
    {
        Http::fake(fn (Request $request) => str_ends_with(strtok($request->url(), '?'), '/api/internal/stats')
            ? Http::response(['success' => true, 'stats' => ['version' => 4, 'shell_exec_available' => true]])
            : Http::response(['success' => true]));

        $gym = Gym::factory()->create(['server_node_id' => $this->source->id]);

        $preview = app(TenantMigrationService::class)->previewMove($gym, $this->admin);

        $this->assertTrue($preview['passed'], $preview['reason'] ?? '');
        $this->assertTrue($preview['checks']['target_live_stats_fetch']);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'client-source.gyms.software/api/internal/stats'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'admin-01.gyms.software'));
    }

    #[Test]
    public function a_move_to_the_admin_node_is_refused_until_cloudflare_has_a_fallback_origin(): void
    {
        Http::fake(fn () => Http::response(['success' => true, 'stats' => ['version' => 4, 'shell_exec_available' => true]]));
        $cloudflare = $this->cloudflareOn('');
        $cloudflare->shouldNotReceive('updateCustomHostname', 'createCustomHostname', 'ensureTenantHostnameDnsRecord');

        $gym = Gym::factory()->create(['server_node_id' => $this->source->id]);
        $service = app(TenantMigrationService::class);

        $preview = $service->previewMove($gym, $this->admin);

        $this->assertFalse($preview['passed']);
        $this->assertFalse($preview['checks']['admin_origin_ok']);
        $this->assertNull($preview['checks']['admin_origin']);
        $this->assertStringContainsString('Cloudflare has no fallback origin for the', $preview['reason']);
        $this->assertStringContainsString('SSL/TLS → Custom Hostnames', $preview['reason']);

        // The move itself stops in the same place, before anything is exported.
        $result = $service->migrate($gym, $this->admin, false);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Cloudflare has no fallback origin', $result['message']);
        $this->assertSame($this->source->id, (int) $gym->fresh()->server_node_id);
        $this->assertNull($gym->fresh()->pending_server_node_id);
        $this->assertSame('failed', TenantMigration::query()->findOrFail($result['migration_id'])->status);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/tenants/export-single-db-package'));
    }

    #[Test]
    public function a_fallback_origin_cloudflare_has_not_activated_is_refused(): void
    {
        Http::fake(fn () => Http::response(['success' => true]));
        $gym = Gym::factory()->create(['server_node_id' => $this->source->id]);

        // What the zone answers, the origin the preview should name, and the
        // reason the admin sees. The zone's own state decides, not the local
        // Fallback Origin setting.
        $answers = [
            [
                ['success' => true, 'origin' => 'app.gyms.software', 'status' => 'pending_deployment', 'errors' => ['Origin DNS record is not proxied.']],
                'app.gyms.software',
                "Cloudflare's fallback origin app.gyms.software is pending_deployment, not active",
            ],
            [
                ['success' => false, 'origin' => '', 'status' => '', 'errors' => [], 'message' => 'Cloudflare API unavailable'],
                null,
                'Could not read the fallback origin from Cloudflare: Cloudflare API unavailable',
            ],
        ];

        foreach ($answers as [$zone, $expectedOrigin, $expectedReason]) {
            $this->cloudflareOn('app.gyms.software', $zone);

            $preview = app(TenantMigrationService::class)->previewMove($gym, $this->admin);

            $this->assertFalse($preview['passed'], $expectedReason);
            $this->assertSame($expectedOrigin, $preview['checks']['admin_origin']);
            $this->assertStringContainsString($expectedReason, $preview['reason']);
            foreach ($zone['errors'] as $cloudflareError) {
                $this->assertStringContainsString("Cloudflare says: {$cloudflareError}", $preview['reason']);
            }
        }
    }

    #[Test]
    public function a_move_to_the_admin_node_puts_cloudflare_back_on_the_default_origin(): void
    {
        Queue::fake();
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $cloudflare = $this->cloudflareOn('app.gyms.software');
        // The platform subdomain, its DNS record and the gym's own domain are
        // all handed a null origin: Cloudflare's Default origin server, so the
        // zone's fallback origin takes them. Never admin-01.gyms.software.
        $cloudflare->shouldReceive('updateCustomHostname')->once()
            ->with('cfh-ironworks', 'ironworks', null)
            ->andReturn(['success' => true]);
        $cloudflare->shouldReceive('ensureTenantHostnameDnsRecord')->once()
            ->with('ironworks.gyms.software', null)
            ->andReturn(['success' => true]);
        $cloudflare->shouldReceive('updateCustomHostnameByHostname')->once()
            ->with('cfh-ironworksgym', 'ironworksgym.uk', null)
            ->andReturn(['success' => true]);
        $cloudflare->shouldReceive('ensureCustomHostnameForDomain')->once()
            ->with('www.ironworksgym.uk', null)
            ->andReturn(['success' => true]);

        $gym = Gym::factory()->create([
            'server_node_id' => $this->source->id,
            'subdomain' => 'ironworks',
            'cloudflare_hostname_id' => 'cfh-ironworks',
            'custom_domain' => 'ironworksgym.uk',
            'custom_domain_hostname_id' => 'cfh-ironworksgym',
        ]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        DB::table('user_documents')->insert([
            'user_id' => $owner->id,
            'gym_id' => $gym->id,
            'name' => 'passport.pdf',
            'type' => 'other',
            'path' => 'user-documents/999/passport.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => strlen('passport-bytes'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $export = $this->postJson('/api/internal/tenants/export-single-db-package', ['gym_uuid' => $gym->uuid])
            ->assertOk()
            ->json();
        $this->fakeSourceNode($export, $export['gym'], $owner->uuid, servedHere: true);

        $result = app(TenantMigrationService::class)->migrate($gym, $this->admin, false);

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame('Tenant migrated successfully.', trim(strtok($result['message'], '(')));
        $this->assertNull($result['custom_domain_warning']);
        $this->assertNull($gym->fresh()->server_node_id);

        $migration = TenantMigration::query()->findOrFail($result['migration_id']);
        $this->assertSame('completed', $migration->status);
        $this->assertSame('app.gyms.software', $migration->metadata['preflight']['checks']['admin_origin']);
        $steps = array_column($migration->migration_log, 'step');
        $this->assertContains('dns_sync_complete', $steps);
        $this->assertNotContains('dns_update_warning', $steps);
        $this->assertContains('custom_domain_attach_skipped', $steps, 'No NodePanel here, so nothing to attach.');
        $this->assertContains('custom_domain_confirmed', $steps);
        $dnsSync = collect($migration->migration_log)->firstWhere('step', 'dns_sync_complete');
        $this->assertSame('default', $dnsSync['context']['origin']);
    }

    #[Test]
    public function resume_finishes_a_move_to_the_admin_node_that_stopped_after_the_switch_over(): void
    {
        Queue::fake();
        Http::fake(fn () => Http::response(['success' => true]));

        // The switch-over ran: the gym has no host node any more.
        $gym = Gym::factory()->create(['server_node_id' => null]);
        $migration = TenantMigration::query()->create([
            'gym_id' => $gym->id,
            'from_node_id' => $this->source->id,
            'to_node_id' => $this->admin->id,
            'status' => 'updating_dns',
            'metadata' => [
                'flow_version' => 2,
                'tenancy_mode' => 'single_db',
                'target_is_admin_node' => true,
                'purge_source_after_migration' => false,
                'cutover_applied' => true,
                'export_counts' => ['user_count' => 1, 'table_counts' => ['check_ins' => 0]],
            ],
            'migration_log' => array_map(fn (string $step): array => [
                'timestamp' => now()->toIso8601String(),
                'step' => $step,
                'message' => $step,
            ], ['initiated', 'dns_updated', 'dns_sync_complete']),
        ]);

        $result = app(TenantMigrationService::class)->resume($gym, $migration);

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertStringNotContainsString('no longer assigned', $result['message']);
        $this->assertSame('completed', $migration->fresh()->status);
        $this->assertNull($gym->fresh()->server_node_id);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/tenants/purge-single-db'));
    }

    /**
     * The source node's side of the move: its stats, the export (full and
     * counts only), one logo in the photo package and, for a member, one document.
     * Opened through Cloudflare, ironworksgym.uk answers 200. With $servedHere
     * the page came from this node, which records the domain as live the way
     * CanonicalHostRedirect does; otherwise another node answered.
     *
     * @param array<string,mixed> $export
     * @param array<string,mixed> $sourceSnapshot
     * @param array<string,mixed> $nodePanelDomains every domain NodePanel has, with its siteId
     */
    private function fakeSourceNode(array $export, array $sourceSnapshot, ?string $memberUuid, bool $servedHere = false, array $nodePanelDomains = []): void
    {
        $source = 'https://client-source.gyms.software/api/internal';

        Http::fake(function (Request $request) use ($source, $export, $sourceSnapshot, $memberUuid, $servedHere, $nodePanelDomains) {
            $url = strtok($request->url(), '?');

            if ($url === 'https://ironworksgym.uk/') {
                if ($servedHere) {
                    Gym::query()->where('custom_domain', 'ironworksgym.uk')->toBase()->update(['custom_domain_live_host' => 'ironworksgym.uk']);
                }

                return Http::response('<html>Ironworks</html>');
            }

            if ($url === 'https://panel.test/v1/domains') {
                return Http::response(['data' => $nodePanelDomains, 'meta' => ['nextPageToken' => null]]);
            }

            if (str_starts_with($url, 'https://panel.test/v1/sites/')) {
                return Http::response(['data' => ['id' => 'op-'.md5($request['domain']), 'status' => 'succeeded']], 202);
            }

            if ($url === $source.'/stats') {
                return Http::response(['success' => true, 'stats' => ['version' => 4, 'shell_exec_available' => true]]);
            }

            if ($url === $source.'/tenants/export-single-db-package') {
                if ($request['counts_only'] ?? false) {
                    return Http::response([
                        'success' => true,
                        'user_count' => $export['user_count'],
                        'table_counts' => $export['table_counts'],
                    ]);
                }

                return Http::response([
                    'success' => true,
                    'source_gym_id' => $export['source_gym_id'],
                    'package_encoding' => $export['package_encoding'],
                    'package_data' => $export['package_data'],
                    'gym' => $sourceSnapshot,
                    'user_count' => $export['user_count'],
                    'table_counts' => $export['table_counts'],
                ]);
            }

            if ($url === $source.'/tenants/export-photos') {
                return Http::response([
                    'success' => true,
                    'encoding' => 'json',
                    'data' => json_encode([
                        'member_photos' => [],
                        'webcam_photos' => [],
                        'gym_media' => [[
                            'field' => 'logo_path',
                            'path' => 'gyms/41/logo.png',
                            'data' => base64_encode('logo-bytes'),
                        ]],
                    ], JSON_THROW_ON_ERROR),
                    'member_photo_count' => 0,
                    'webcam_photo_count' => 0,
                    'gym_media_count' => 1,
                ]);
            }

            if ($url === $source.'/tenants/export-files') {
                $files = [];
                if (($request['kind'] ?? null) === 'user_documents' && $memberUuid !== null) {
                    $files[] = [
                        'user_uuid' => $memberUuid,
                        'path' => 'user-documents/999/passport.pdf',
                        'disk' => 'local',
                        'data' => base64_encode('passport-bytes'),
                        'sha1' => sha1('passport-bytes'),
                    ];
                }

                return Http::response(['success' => true, 'kind' => $request['kind'], 'files' => $files, 'missing' => 0, 'next_after_id' => null]);
            }

            return Http::response(['success' => true]);
        });
    }

    /**
     * Cloudflare switched on, with the zone's fallback origin as Cloudflare
     * reports it: active when a name is given, none when ''. $zone replaces
     * that answer outright. Each test adds what the hostname and record calls
     * return.
     *
     * @param  array<string, mixed>|null  $zone
     */
    private function cloudflareOn(string $fallbackOrigin, ?array $zone = null): MockInterface
    {
        $cloudflare = Mockery::mock(CloudflareSaasService::class);
        $cloudflare->shouldReceive('baseDomain')->andReturn('gyms.software');
        $cloudflare->shouldReceive('isEnabled')->andReturnTrue();
        $cloudflare->shouldReceive('fallbackOrigin')->andReturn($fallbackOrigin);
        $cloudflare->shouldReceive('zoneFallbackOrigin')->andReturn($zone ?? [
            'success' => true,
            'origin' => $fallbackOrigin,
            'status' => $fallbackOrigin === '' ? '' : 'active',
            'errors' => [],
        ]);
        $cloudflare->shouldReceive('hostnameForSubdomain')->andReturnUsing(fn (string $subdomain): string => $subdomain.'.gyms.software');
        $this->app->instance(CloudflareSaasService::class, $cloudflare);

        return $cloudflare;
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
