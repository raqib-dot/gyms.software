<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\TenantMigration;
use App\Models\User;
use App\Services\TenantMigrationService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * tenant:purge-source-copy hard-deletes a gym from a node. It must only ever
 * touch a copy the gym has really left, never the node the gym still runs on.
 */
class PurgeTenantSourceCopyCommandTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_TABLES = [
        'email_package_assignments',
        'shop_orders',
        'server_node_launches',
        'stripe_payment_failures',
    ];

    private ServerNode $source;

    private ServerNode $target;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');

        $admin = $this->node('admin-01', true);
        $this->source = $this->node('client-source', false);
        $this->target = $this->node('client-target', false);

        config()->set('cluster.node_id', (string) $admin->uuid);
        config()->set('cluster.admin_node_uuid', (string) $admin->uuid);

        Http::fake(function (Request $request) {
            // The re-check of the source's row counts before a purge.
            if (str_contains($request->url(), '/tenants/export-single-db-package')) {
                return Http::response([
                    'success' => true,
                    'user_count' => 1,
                    'table_counts' => ['check_ins' => $this->sourceCheckInsNow],
                ]);
            }

            return Http::response([
                'success' => true,
                'purged_users' => 3,
                'purged_gym_id' => 9,
                'dropped_database' => 'gym_old',
                'file_cleanup' => [
                    'success' => true,
                    'files_kept_after_migration' => true,
                    'kept_paths' => [
                        ['path' => 'user-documents/3/id-proof.pdf', 'sources' => ['user_documents.path'], 'disks' => ['local']],
                    ],
                ],
            ]);
        });
    }

    #[Test]
    public function a_manual_purge_clears_the_hold_and_is_not_run_twice(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create(['server_node_id' => $this->target->id]);
        $migration = $this->migration($gym, 'cleanup_failed', [
            'cutover_applied' => true,
            'dns_error' => 'Cloudflare API unavailable',
            'source_purge_held' => 'Cloudflare routing did not switch to the target node.',
            'source_cleanup_succeeded' => false,
            'export_counts' => ['user_count' => 1, 'table_counts' => ['check_ins' => 5]],
        ]);

        $this->artisan('tenant:purge-source-copy', [
            'migration_id' => $migration->id,
            '--routing-verified' => true,
            '--force' => true,
        ])->assertExitCode(0);

        $migration->refresh();
        $this->assertTrue($migration->metadata['source_cleanup_succeeded']);
        $this->assertNotEmpty($migration->metadata['manual_purge_at']);
        $this->assertNull($migration->metadata['source_purge_held']);
        $this->assertSame('Cloudflare routing did not switch to the target node.', $migration->metadata['source_purge_held_resolved']);
        $this->assertSame('completed', $migration->status);

        // The files the source node kept are on record.
        $this->assertSame(1, $migration->metadata['source_files_kept']['count']);
        Storage::disk('local')->assertExists($migration->metadata['source_files_kept']['list_file']);

        // A second run finds nothing to purge and sends nothing.
        $this->artisan('tenant:purge-source-copy', [
            'migration_id' => $migration->id,
            '--routing-verified' => true,
            '--force' => true,
        ])->expectsOutputToContain('already purged')->assertExitCode(1);

        Http::assertSentCount(2); // one counts re-check and one purge, both from the first run
    }

    #[Test]
    public function a_manual_purge_of_the_admin_copy_keeps_its_files_and_lists_them(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('member-photos/jo.jpg', 'photo');

        $gym = Gym::factory()->create(['server_node_id' => $this->target->id]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'photo_path' => 'member-photos/jo.jpg']);

        $migration = $this->migration($gym, 'completed', [
            'cutover_applied' => true,
            'source_purge_held' => 'Cloudflare routing did not switch to the target node.',
            'export_counts' => $this->localCounts($gym),
        ], fromAdmin: true);

        $this->artisan('tenant:purge-source-copy', [
            'migration_id' => $migration->id,
            '--routing-verified' => true,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertFalse(User::query()->whereKey($member->id)->exists());
        Storage::disk('local')->assertExists('member-photos/jo.jpg');

        $migration->refresh();
        $this->assertTrue($migration->metadata['source_cleanup_succeeded']);
        $this->assertNull($migration->metadata['source_purge_held']);
        $list = json_decode(Storage::disk('local')->get($migration->metadata['source_files_kept']['list_file']), true);
        $this->assertContains('member-photos/jo.jpg', array_column($list['files'], 'path'));

        $this->artisan('tenant:purge-source-copy', [
            'migration_id' => $migration->id,
            '--routing-verified' => true,
            '--force' => true,
        ])->assertExitCode(1);
    }

    #[Test]
    public function a_retried_purge_of_the_admin_copy_keeps_the_files_the_failed_run_listed(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('member-photos/jo.jpg', 'photo');

        $gym = Gym::factory()->create(['server_node_id' => $this->target->id]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'photo_path' => 'member-photos/jo.jpg']);

        $migration = $this->migration($gym, 'completed', [
            'cutover_applied' => true,
            'source_purge_held' => 'Cloudflare routing did not switch to the target node.',
            'export_counts' => $this->localCounts($gym),
        ], fromAdmin: true);

        // The first run deletes the gym's users, then fails. The purge is not
        // one transaction, so the members and their photo paths are gone.
        $failed = false;
        DB::listen(function (QueryExecuted $query) use (&$failed): void {
            if (!$failed && str_starts_with(strtolower($query->sql), 'delete from `users`')) {
                $failed = true;

                throw new \RuntimeException('Lost the database connection.');
            }
        });

        $this->artisan('tenant:purge-source-copy', [
            'migration_id' => $migration->id,
            '--routing-verified' => true,
            '--force' => true,
        ])->assertExitCode(1);
        $this->assertTrue($failed);
        $this->assertFalse(User::query()->whereKey($member->id)->exists());

        // The retry sees fewer rows, so it must add to the list, not replace it.
        $this->artisan('tenant:purge-source-copy', [
            'migration_id' => $migration->id,
            '--routing-verified' => true,
            '--discard-source-changes' => true,
            '--force' => true,
        ])->assertExitCode(0);

        $migration->refresh();
        $list = json_decode(Storage::disk('local')->get($migration->metadata['source_files_kept']['list_file']), true);
        $this->assertContains('member-photos/jo.jpg', array_column($list['files'], 'path'));
        $this->assertCount(2, $list['runs']);
        $this->assertSame(count($list['files']), $migration->metadata['source_files_kept']['count']);
        Storage::disk('local')->assertExists('member-photos/jo.jpg');
    }

    #[Test]
    public function a_retry_that_gets_no_list_back_keeps_the_earlier_one(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create(['server_node_id' => $this->target->id]);
        $migration = $this->migration($gym, 'cleanup_failed', ['cutover_applied' => true]);
        $migrations = app(TenantMigrationService::class);

        $first = $migrations->recordSourceFilesKept($migration, $this->source, [
            'kept_paths' => [
                ['path' => 'user-documents/3/id-proof.pdf', 'sources' => ['user_documents.path'], 'disks' => ['local']],
                ['path' => 'member-photos/3.jpg', 'sources' => ['users.photo_path'], 'disks' => ['local']],
            ],
        ]);
        $this->assertSame(2, $first['count']);

        // The source was purged but its reply was lost; the retry is told
        // "already purged" and gets no list.
        $retry = $migrations->recordSourceFilesKept($migration->fresh(), $this->source, [
            'source_list_file' => 'purged-gyms/abc-files-kept.json',
        ]);

        $migration->refresh();
        $this->assertSame(2, $retry['count']);
        $this->assertSame($first['list_file'], $retry['list_file']);
        $this->assertSame(2, $migration->metadata['source_files_kept']['count']);
        $this->assertSame($first['list_file'], $migration->metadata['source_files_kept']['list_file']);
        $this->assertSame('purged-gyms/abc-files-kept.json', $migration->metadata['source_files_kept']['source_list_file']);
        $this->assertCount(2, json_decode(Storage::disk('local')->get($first['list_file']), true)['files']);

        // A later list adds to the first one.
        $migrations->recordSourceFilesKept($migration->fresh(), $this->source, [
            'kept_paths' => [
                ['path' => 'member-photos/3.jpg', 'sources' => ['users.photo_path'], 'disks' => ['local']],
                ['path' => 'class-images/9.png', 'sources' => ['gym_classes.image_path'], 'disks' => ['public']],
            ],
        ]);
        $list = json_decode(Storage::disk('local')->get($first['list_file']), true);
        $this->assertSame(
            ['user-documents/3/id-proof.pdf', 'member-photos/3.jpg', 'class-images/9.png'],
            array_column($list['files'], 'path')
        );
        $this->assertSame(3, $migration->fresh()->metadata['source_files_kept']['count']);
    }

    #[Test]
    public function an_unreadable_earlier_list_is_not_written_over(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create(['server_node_id' => $this->target->id]);
        $migration = $this->migration($gym, 'cleanup_failed', ['cutover_applied' => true]);
        $path = 'tenant-migrations/' . $migration->id . '/source-files-kept.json';
        Storage::disk('local')->put($path, '{not json');

        $summary = app(TenantMigrationService::class)->recordSourceFilesKept($migration, $this->source, [
            'kept_paths' => [['path' => 'member-photos/3.jpg', 'sources' => ['users.photo_path'], 'disks' => ['local']]],
        ]);

        $this->assertSame('{not json', Storage::disk('local')->get($path));
        $this->assertNotSame($path, $summary['list_file']);
        Storage::disk('local')->assertExists($summary['list_file']);
        $this->assertSame([$path], $migration->fresh()->metadata['source_files_kept']['earlier_list_files']);
    }

    private int $sourceCheckInsNow = 5;

    #[Test]
    public function it_refuses_a_failed_move_whose_gym_still_lives_on_the_source(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => $this->source->id]);
        $migration = $this->migration($gym, 'failed', ['cutover_applied' => false]);

        $this->artisan('tenant:purge-source-copy', ['migration_id' => $migration->id, '--force' => true])
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    #[Test]
    public function it_refuses_an_old_move_after_the_gym_was_moved_back_to_that_node(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => $this->source->id]);
        $migration = $this->migration($gym, 'completed', ['cutover_applied' => true]);

        $this->artisan('tenant:purge-source-copy', ['migration_id' => $migration->id, '--force' => true])
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    #[Test]
    public function it_refuses_while_a_move_back_to_the_source_is_in_progress(): void
    {
        $gym = Gym::factory()->create([
            'server_node_id' => $this->target->id,
            'pending_server_node_id' => $this->source->id,
        ]);
        $migration = $this->migration($gym, 'completed', ['cutover_applied' => true]);

        $this->artisan('tenant:purge-source-copy', ['migration_id' => $migration->id, '--force' => true])
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    #[Test]
    public function it_refuses_a_multi_db_purge_without_the_recorded_old_database(): void
    {
        config()->set('tenancy.mode', 'multi_db');

        $gym = Gym::factory()->create([
            'server_node_id' => $this->target->id,
            'tenant_database' => 'gym_live_now',
        ]);
        $migration = $this->migration($gym, 'completed', ['cutover_applied' => true]);

        $this->artisan('tenant:purge-source-copy', ['migration_id' => $migration->id, '--force' => true])
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    #[Test]
    public function it_purges_the_source_copy_of_a_completed_move(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => $this->target->id]);
        $migration = $this->migration($gym, 'completed', ['cutover_applied' => true]);

        $this->artisan('tenant:purge-source-copy', ['migration_id' => $migration->id, '--force' => true])
            ->assertExitCode(0);

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://client-source.gyms.software/api/internal/tenants/purge-single-db')
            && $request['gym_uuid'] === $gym->uuid);
    }

    #[Test]
    public function it_purges_after_a_cleanup_failure(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => $this->target->id]);
        $migration = $this->migration($gym, 'cleanup_failed', ['cutover_applied' => true]);

        $this->artisan('tenant:purge-source-copy', ['migration_id' => $migration->id, '--force' => true])
            ->assertExitCode(0);

        Http::assertSentCount(1);
    }

    #[Test]
    public function it_refuses_a_held_purge_until_the_operator_confirms_the_routing(): void
    {
        foreach ([
            ['source_purge_held' => 'Cloudflare routing did not switch to the target node.'],
            ['dns_error' => 'Cloudflare API unavailable'],
        ] as $held) {
            $gym = Gym::factory()->create(['server_node_id' => $this->target->id]);
            $migration = $this->migration($gym, 'completed', array_merge([
                'cutover_applied' => true,
                'export_counts' => ['user_count' => 1, 'table_counts' => ['check_ins' => 5]],
            ], $held));

            $this->artisan('tenant:purge-source-copy', ['migration_id' => $migration->id, '--force' => true])
                ->expectsOutputToContain('--routing-verified')
                ->assertExitCode(1);
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function it_purges_a_held_copy_once_routing_is_confirmed_and_the_source_is_unchanged(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => $this->target->id]);
        $migration = $this->migration($gym, 'completed', [
            'cutover_applied' => true,
            'dns_error' => 'Cloudflare API unavailable',
            'source_purge_held' => 'Cloudflare routing did not switch to the target node.',
            'export_counts' => ['user_count' => 1, 'table_counts' => ['check_ins' => 5]],
        ]);

        $this->artisan('tenant:purge-source-copy', [
            'migration_id' => $migration->id,
            '--routing-verified' => true,
            '--force' => true,
        ])->assertExitCode(0);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'client-source.gyms.software/api/internal/tenants/purge-single-db'));
    }

    #[Test]
    public function it_refuses_when_the_source_took_writes_since_the_export(): void
    {
        $this->sourceCheckInsNow = 7;

        $gym = Gym::factory()->create(['server_node_id' => $this->target->id]);
        $migration = $this->migration($gym, 'completed', [
            'cutover_applied' => true,
            'source_purge_held' => 'the source took writes after the export (check_ins), and those rows are not on the target.',
            'export_counts' => ['user_count' => 1, 'table_counts' => ['check_ins' => 5]],
        ]);

        $this->artisan('tenant:purge-source-copy', [
            'migration_id' => $migration->id,
            '--routing-verified' => true,
            '--force' => true,
        ])->expectsOutputToContain('check_ins')->assertExitCode(1);

        $this->assertPurgeNotSent();

        // Once the operator has moved those rows across, they can say so.
        $this->artisan('tenant:purge-source-copy', [
            'migration_id' => $migration->id,
            '--routing-verified' => true,
            '--discard-source-changes' => true,
            '--force' => true,
        ])->assertExitCode(0);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/tenants/purge-single-db'));
    }

    #[Test]
    public function it_refuses_a_held_purge_with_no_recorded_counts_unless_told_to_discard_changes(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => $this->target->id]);
        $migration = $this->migration($gym, 'completed', [
            'cutover_applied' => true,
            'source_purge_held' => 'the source could not be re-checked for writes made during the move.',
        ]);

        $this->artisan('tenant:purge-source-copy', [
            'migration_id' => $migration->id,
            '--routing-verified' => true,
            '--force' => true,
        ])->assertExitCode(1);

        Http::assertNothingSent();
    }

    #[Test]
    public function it_purges_the_admin_nodes_own_copy_after_a_move_off_the_admin(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => $this->target->id]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        CheckIn::factory()->create(['gym_id' => $gym->id, 'user_id' => $member->id]);

        $migration = $this->migration($gym, 'completed', [
            'cutover_applied' => true,
            'source_purge_held' => 'Cloudflare routing did not switch to the target node.',
            'export_counts' => $this->localCounts($gym),
        ], fromAdmin: true);

        $this->artisan('tenant:purge-source-copy', ['migration_id' => $migration->id, '--force' => true])
            ->assertExitCode(1);
        $this->assertSame(1, CheckIn::query()->where('gym_id', $gym->id)->count());

        $this->artisan('tenant:purge-source-copy', [
            'migration_id' => $migration->id,
            '--routing-verified' => true,
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertSame(0, CheckIn::query()->where('gym_id', $gym->id)->count());
        $this->assertFalse(User::query()->whereKey($member->id)->exists());
        $this->assertTrue(Gym::query()->whereKey($gym->id)->exists());
        Http::assertNothingSent();
    }

    #[Test]
    public function it_refuses_the_admin_copy_when_rows_were_added_there_after_the_export(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => $this->target->id]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        CheckIn::factory()->create(['gym_id' => $gym->id, 'user_id' => $member->id]);

        $migration = $this->migration($gym, 'completed', [
            'cutover_applied' => true,
            'export_counts' => $this->localCounts($gym),
        ], fromAdmin: true);

        CheckIn::factory()->create(['gym_id' => $gym->id, 'user_id' => $member->id]);

        $this->artisan('tenant:purge-source-copy', ['migration_id' => $migration->id, '--force' => true])
            ->expectsOutputToContain('check_ins')
            ->assertExitCode(1);

        $this->assertSame(2, CheckIn::query()->where('gym_id', $gym->id)->count());
    }

    #[Test]
    public function it_keeps_the_platforms_own_records_when_it_purges_the_admin_copy(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => $this->target->id]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        CheckIn::factory()->create(['gym_id' => $gym->id, 'user_id' => $member->id]);
        $this->platformRecords($gym);

        // A move exported before these tables were left out counted them too.
        $counts = $this->localCounts($gym);
        foreach (self::PLATFORM_TABLES as $table) {
            $counts['table_counts'][$table] = 1;
        }

        $migration = $this->migration($gym, 'completed', [
            'cutover_applied' => true,
            'export_counts' => $counts,
        ], fromAdmin: true);

        // The sweep reads its table list as MariaDB names the column, in lower
        // case. MySQL 8 names it TABLE_NAME, so ask for lower case here.
        $pdo = DB::connection()->getPdo();
        $case = $pdo->getAttribute(\PDO::ATTR_CASE);
        $pdo->setAttribute(\PDO::ATTR_CASE, \PDO::CASE_LOWER);

        try {
            $this->artisan('tenant:purge-source-copy', ['migration_id' => $migration->id, '--force' => true])
                ->assertExitCode(0);
        } finally {
            $pdo->setAttribute(\PDO::ATTR_CASE, $case);
        }

        $this->assertArrayHasKey('check_ins', $this->purgedTables($migration));
        $this->assertSame(0, CheckIn::query()->where('gym_id', $gym->id)->count());
        foreach (self::PLATFORM_TABLES as $table) {
            $this->assertSame(1, DB::table($table)->where('gym_id', $gym->id)->count(), $table);
        }
        $this->assertSame(1, DB::table('shop_order_items')->count());
    }

    #[Test]
    public function a_move_off_the_admin_does_not_copy_the_platforms_own_records(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => null]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        CheckIn::factory()->create(['gym_id' => $gym->id, 'user_id' => $member->id]);
        $this->platformRecords($gym);

        $tableCounts = $this->localCounts($gym)['table_counts'];

        $this->assertSame(1, $tableCounts['check_ins']);
        foreach (self::PLATFORM_TABLES as $table) {
            $this->assertArrayNotHasKey($table, $tableCounts);
        }
    }

    #[Test]
    public function it_refuses_the_admin_copy_when_the_gym_is_back_on_the_admin(): void
    {
        $gym = Gym::factory()->create(['server_node_id' => null]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        $migration = $this->migration($gym, 'completed', ['cutover_applied' => true], fromAdmin: true);

        $this->artisan('tenant:purge-source-copy', ['migration_id' => $migration->id, '--force' => true])
            ->assertExitCode(1);

        $this->assertTrue(User::query()->whereKey($member->id)->exists());
    }

    /**
     * One row in each table the platform keeps about a gym on the admin node.
     */
    private function platformRecords(Gym $gym): void
    {
        $packageId = DB::table('email_packages')->insertGetId([
            'slug' => 'bulk-20k',
            'name' => 'Bulk 20k',
            'monthly_email_limit' => 20000,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('email_package_assignments')->insert([
            'gym_id' => $gym->id,
            'email_package_id' => $packageId,
            'status' => 'active',
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $orderId = DB::table('shop_orders')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $gym->id,
            'gym_uuid' => $gym->uuid,
            'gym_name' => $gym->name,
            'owner_name' => 'Owner',
            'owner_email' => 'owner@example.test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('shop_order_items')->insert([
            'shop_order_id' => $orderId,
            'product_name' => 'Kiosk tablet',
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('server_node_launches')->insert([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $gym->id,
            'server_node_id' => $this->target->id,
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('stripe_payment_failures')->insert([
            'gym_id' => $gym->id,
            'stripe_event_id' => 'evt_'.Str::random(12),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * The tables the purge of the admin copy logged as swept, with row counts.
     *
     * @return array<string,mixed>
     */
    private function purgedTables(TenantMigration $migration): array
    {
        $entry = collect($migration->fresh()->migration_log)->firstWhere('step', 'cleanup_rows_purged');

        return (array) data_get($entry, 'context.tables_purged', []);
    }

    private function assertPurgeNotSent(): void
    {
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/tenants/purge-'));
    }

    /**
     * The admin's own row counts for the gym, as a move off the admin records them.
     *
     * @return array<string,mixed>
     */
    private function localCounts(Gym $gym): array
    {
        $method = new \ReflectionMethod(TenantMigrationService::class, 'exportSingleDbPackageLocal');
        $counts = $method->invoke(app(TenantMigrationService::class), $gym, true);

        return ['user_count' => $counts['user_count'], 'table_counts' => $counts['table_counts']];
    }

    private function migration(Gym $gym, string $status, array $metadata, bool $fromAdmin = false): TenantMigration
    {
        return TenantMigration::query()->create([
            'gym_id' => $gym->id,
            'from_node_id' => $fromAdmin ? null : $this->source->id,
            'to_node_id' => $this->target->id,
            'status' => $status,
            'metadata' => array_merge(['flow_version' => 2], $metadata),
            'migration_log' => [],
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
