<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\KioskLink;
use App\Models\OfflineHub;
use App\Models\OfflineHubEvent;
use App\Models\Product;
use App\Models\User;
use App\Services\MemberNumberGenerator;
use App\Services\Offline\OfflineHubClient;
use App\Services\Offline\OfflineMirrorApplier;
use App\Services\Offline\OfflineMirrorService;
use App\Services\Offline\OfflineSyncService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Ways the hub and the cloud drifted apart in practice.
 *
 * The other offline tests run both halves against one database where the gym,
 * its kiosk links and every counter already exist. A real hub starts empty and
 * its line drops at awkward moments, so these set that up on purpose.
 */
class OfflineSyncGapsTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private OfflineMirrorService $mirror;

    private OfflineMirrorApplier $applier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gym = Gym::factory()->create();
        $this->mirror = app(OfflineMirrorService::class);
        $this->applier = app(OfflineMirrorApplier::class);
    }

    // ─────────────────────────────────────────────────────────────────────
    // A fresh hub
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_fresh_hub_lands_the_gym_at_the_clouds_id_so_its_members_can_follow(): void
    {
        // gym_id is never remapped, so every member arrives pointing at the
        // cloud's gym id. If the gym lands at whatever id the hub's own table
        // hands out, every one of them is refused by users.gym_id's foreign
        // key and the hub has nobody to sign in.
        $cloudGym = Gym::factory()->create();
        DB::table('gyms')->where('id', $cloudGym->id)->update(['updated_at' => now()->subMinutes(5)]);

        $rows = $this->mirror->page((int) $cloudGym->id, 'gyms', $this->start(), 50)['rows'];
        $this->assertCount(1, $rows);

        // The cloud's gym also points at rows a hub never has: its server
        // node, its package. On a fresh hub those do not exist.
        foreach (['server_node_id', 'gym_package_id'] as $column) {
            if (Schema::hasColumn('gyms', $column)) {
                $rows[0][$column] = 987654;
            }
        }

        // A fresh hub: the gym is not here yet.
        DB::table('gyms')->where('id', $cloudGym->id)->delete();

        $result = $this->applier->apply('gyms', $rows);

        $this->assertSame(1, $result['inserted']);
        $this->assertSame(
            (int) $cloudGym->id,
            (int) DB::table('gyms')->where('uuid', $cloudGym->uuid)->value('id'),
            'The gym landed under a different id from the one its members point at.',
        );

        foreach (['server_node_id', 'gym_package_id'] as $column) {
            if (Schema::hasColumn('gyms', $column)) {
                $this->assertNull(DB::table('gyms')->where('uuid', $cloudGym->uuid)->value($column));
            }
        }

        $member = $this->applier->apply('users', [[
            'uuid' => (string) Str::uuid(),
            'gym_id' => $cloudGym->id,
            'name' => 'First member',
            'email' => 'first-member@example.test',
            'role' => 'member',
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]]);

        $this->assertSame(1, $member['inserted']);
    }

    #[Test]
    public function a_gym_row_already_landed_at_the_wrong_id_is_moved_back(): void
    {
        // A hub pulled before this was fixed has the gym at the id its own
        // table handed out. Nothing points at it, so it can be moved.
        $cloudGym = Gym::factory()->create();
        DB::table('gyms')->where('id', $cloudGym->id)->update(['updated_at' => now()->subMinutes(5)]);
        $rows = $this->mirror->page((int) $cloudGym->id, 'gyms', $this->start(), 50)['rows'];

        DB::table('gyms')->where('id', $cloudGym->id)->update(['id' => (int) $cloudGym->id + 500]);

        // Its members were refused, but the cursor moved past them anyway.
        DB::table('offline_cursors')->insert([
            'gym_id' => $cloudGym->id,
            'table_name' => 'users',
            'since_at' => now()->subMinutes(10),
            'since_id' => 42,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = $this->applier->apply('gyms', $rows);

        $this->assertSame(1, $result['updated']);
        $this->assertSame((int) $cloudGym->id, (int) DB::table('gyms')->where('uuid', $cloudGym->uuid)->value('id'));

        // So they are asked for again.
        $cursor = DB::table('offline_cursors')->where('gym_id', $cloudGym->id)->where('table_name', 'users')->first();
        $this->assertNull($cursor->since_at);
        $this->assertSame(0, (int) $cursor->since_id);
    }

    #[Test]
    public function a_hub_whose_gym_row_never_landed_fetches_it_again_and_then_its_members(): void
    {
        // What a real hub that pulled before the gym row could land looks
        // like: the gym insert was refused, so was every member behind it,
        // and every table's cursor moved past them anyway. The cloud only
        // sends rows newer than the cursor it is given, so nothing would
        // ever come down again without the hub starting over.
        $cloudGym = Gym::factory()->create();
        DB::table('gyms')->where('id', $cloudGym->id)->update(['updated_at' => now()->subHour()]);

        $member = User::factory()->create(['gym_id' => $cloudGym->id, 'role' => 'member']);
        DB::table('users')->where('id', $member->id)->update(['updated_at' => now()->subHour()]);

        $served = [
            'gyms' => $this->mirror->page((int) $cloudGym->id, 'gyms', $this->start(), 50)['rows'],
            'users' => $this->mirror->page((int) $cloudGym->id, 'users', $this->start(), 50)['rows'],
        ];
        $this->assertContains($member->uuid, array_column($served['users'], 'uuid'));

        // The hub: no gym row, no members, every cursor already moved on.
        DB::table('users')->where('gym_id', $cloudGym->id)->delete();
        DB::table('gyms')->where('id', $cloudGym->id)->delete();

        foreach (array_keys((array) config('offline.mirror')) as $table) {
            DB::table('offline_cursors')->insert([
                'gym_id' => $cloudGym->id,
                'table_name' => $table,
                'since_at' => now()->subMinutes(30),
                'since_id' => 99,
                'rows_pulled' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->actAsHubFor((int) $cloudGym->id);

        // The cloud: rows only for a hub asking from the start.
        Http::fake(function (HttpRequest $request) use ($served) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $table = (string) ($query['table'] ?? '');
            $fromStart = ($query['since_at'] ?? '') === '';

            return Http::response([
                'table' => $table,
                'rows' => $fromStart ? ($served[$table] ?? []) : [],
                'cursor' => $fromStart
                    ? ['since_at' => now()->subMinutes(20)->toDateTimeString(), 'since_id' => 1]
                    : ['since_at' => $query['since_at'], 'since_id' => (int) ($query['since_id'] ?? 0)],
                'has_more' => false,
            ]);
        });

        app(OfflineHubClient::class)->pull();

        $this->assertTrue(
            DB::table('gyms')->where('id', $cloudGym->id)->exists(),
            'The hub never asked for its gym row again.',
        );
        $this->assertTrue(
            DB::table('users')->where('uuid', $member->uuid)->exists(),
            'The members refused while the gym was missing never came back down.',
        );
    }

    #[Test]
    public function an_ordinary_change_to_the_gym_row_does_not_start_the_other_tables_again(): void
    {
        // Only a gym row that was missing means earlier rows were refused.
        // A hub that already has it must not fetch every member again each
        // time the owner edits the gym.
        $rows = [[
            'id' => $this->gym->id,
            'uuid' => $this->gym->uuid,
            'name' => 'Renamed gym',
            'updated_at' => now()->subMinutes(10)->toDateTimeString(),
        ]];

        DB::table('offline_cursors')->insert([
            'gym_id' => $this->gym->id,
            'table_name' => 'users',
            'since_at' => now()->subMinutes(10),
            'since_id' => 42,
            'rows_pulled' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = $this->applier->apply('gyms', $rows);

        $this->assertSame(1, $result['updated']);
        $this->assertSame(42, (int) DB::table('offline_cursors')->where('gym_id', $this->gym->id)->where('table_name', 'users')->value('since_id'));
    }

    #[Test]
    public function kiosk_links_reach_the_hub_so_it_can_answer_the_tablets(): void
    {
        // Every /api/kiosk/{token} route resolves the token against
        // kiosk_links first. A hub without them answers every tablet with
        // "Invalid kiosk link", which is the whole of offline mode gone.
        $rawToken = Str::random(40);
        $rawSecret = Str::random(32);

        KioskLink::query()->create([
            'gym_id' => $this->gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'token_hash' => hash('sha256', $rawToken),
            'token_encrypted' => Crypt::encryptString($rawToken),
            'token_prefix' => substr($rawToken, 0, 12),
            'secret_hash' => hash('sha256', $rawSecret),
            'secret_encrypted' => Crypt::encryptString($rawSecret),
            'secret_prefix' => substr($rawSecret, 0, 12),
        ]);

        DB::table('kiosk_links')->update(['updated_at' => now()->subMinutes(5)]);

        $this->assertArrayHasKey('kiosk_links', (array) config('offline.mirror'));

        $rows = $this->mirror->page((int) $this->gym->id, 'kiosk_links', $this->start(), 50)['rows'];

        $this->assertCount(1, $rows);
        // Only the hashes travel. The encrypted copies are the real token and
        // secret, and the PC has no business holding them.
        $this->assertArrayNotHasKey('token_encrypted', $rows[0]);
        $this->assertArrayNotHasKey('secret_encrypted', $rows[0]);

        // A fresh hub has none.
        DB::table('kiosk_links')->delete();

        $result = $this->applier->apply('kiosk_links', $rows);
        $this->assertSame(1, $result['inserted']);

        $link = KioskLink::resolveToken($rawToken);

        $this->assertNotNull($link, 'The hub cannot resolve the tablet\'s kiosk link.');
        $this->assertTrue($link->verifySecret($rawSecret));

        // Landing the same page again updates rather than duplicating.
        $again = $this->applier->apply('kiosk_links', $rows);
        $this->assertSame(1, $again['updated']);
        $this->assertSame(1, DB::table('kiosk_links')->count());
    }

    // ─────────────────────────────────────────────────────────────────────
    // A row whose transaction commits late
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_row_committed_late_with_an_earlier_timestamp_is_still_sent(): void
    {
        // A membership sold at the desk is stamped when it is activated, but
        // its transaction goes on to send the staff email and SMS before it
        // commits. Meanwhile somebody checks in and another row is stamped a
        // second later and commits straight away.
        $other = User::factory()->create(['gym_id' => $this->gym->id]);
        DB::table('users')->where('id', $other->id)->update(['updated_at' => now()->subSeconds(2)]);

        $first = $this->mirror->page((int) $this->gym->id, 'users', $this->start(), 50);
        $this->assertContains($other->uuid, array_column($first['rows'], 'uuid'));

        // Now the slow sale commits, carrying the earlier stamp.
        $late = User::factory()->create(['gym_id' => $this->gym->id]);
        DB::table('users')->where('id', $late->id)->update(['updated_at' => now()->subSeconds(3)]);

        $second = $this->mirror->page((int) $this->gym->id, 'users', $first['cursor'], 50);

        $this->assertContains(
            $late->uuid,
            array_column($second['rows'], 'uuid'),
            'The cursor stepped past a row whose transaction had not committed yet.',
        );
    }

    #[Test]
    public function a_full_page_of_recent_rows_does_not_send_the_hub_round_in_circles(): void
    {
        // The cursor waits for recent rows to settle. When a whole page is
        // recent it cannot move, so the hub must not be told to come straight
        // back for the same page forever.
        foreach (range(1, 3) as $i) {
            $user = User::factory()->create(['gym_id' => $this->gym->id]);
            DB::table('users')->where('id', $user->id)->update(['updated_at' => now()->subSeconds(5)]);
        }

        $page = $this->mirror->page((int) $this->gym->id, 'users', $this->start(), 2);

        $this->assertCount(2, $page['rows']);
        $this->assertFalse($page['has_more']);
    }

    #[Test]
    public function the_cursor_still_moves_past_rows_that_have_settled(): void
    {
        $user = User::factory()->create(['gym_id' => $this->gym->id]);
        $stamp = now()->subHour()->startOfSecond();
        DB::table('users')->where('id', $user->id)->update(['updated_at' => $stamp]);

        $page = $this->mirror->page((int) $this->gym->id, 'users', $this->start(), 50);

        $this->assertSame((int) $user->id, $page['cursor']['since_id']);
        $this->assertSame($stamp->toDateTimeString(), $page['cursor']['since_at']);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Member numbers handed out on both sides
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_kiosk_registration_whose_member_number_was_taken_on_the_cloud_still_lands(): void
    {
        $this->useSequentialMemberNumbers('FF', 101);

        // Somebody joined on the website while the line was down and got
        // FF101 here. The hub handed FF101 out too.
        User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'member',
            'member_number' => 'FF101',
        ]);

        $hub = $this->hub();
        $sync = app(OfflineSyncService::class);
        $memberUuid = (string) Str::uuid();
        $registration = (string) Str::uuid();

        $acks = $sync->push($hub, [[
            'event_id' => $registration,
            'event_type' => OfflineHubEvent::TYPE_MEMBER_REGISTERED,
            'ops' => [[
                'op' => OfflineSyncService::OP_UPSERT,
                'table' => 'users',
                'row' => [
                    'uuid' => $memberUuid,
                    'name' => 'Kiosk joiner',
                    'first_name' => 'Kiosk',
                    'last_name' => 'Joiner',
                    'email' => 'kiosk-joiner@example.test',
                    'role' => 'member',
                    'member_number' => 'FF101',
                    'created_at' => now()->subHour()->toDateTimeString(),
                    'updated_at' => now()->subHour()->toDateTimeString(),
                ],
            ]],
        ]]);

        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $acks[$registration]['status']);

        $landed = DB::table('users')->where('uuid', $memberUuid)->first();

        $this->assertNotNull($landed, 'The kiosk registration never reached the cloud.');
        $this->assertNotSame('FF101', $landed->member_number);
        $this->assertNotEmpty($landed->member_number);

        // Stamped now, so the hub's next pull brings the new number down.
        $this->assertGreaterThan(now()->subMinute()->toDateTimeString(), (string) $landed->updated_at);

        // The cloud's own FF101 is untouched.
        $this->assertSame(1, DB::table('users')->where('member_number', 'FF101')->count());
    }

    #[Test]
    public function the_clouds_member_lands_on_the_hub_even_when_a_local_member_holds_its_number(): void
    {
        // On the hub: the member registered at the kiosk during the outage,
        // still holding FF101 until the cloud's renumbered copy comes down.
        $local = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'member',
            'member_number' => 'FF101',
        ]);

        $cloudMember = [
            'uuid' => (string) Str::uuid(),
            'gym_id' => $this->gym->id,
            'name' => 'Website joiner',
            'email' => 'website-joiner@example.test',
            'role' => 'member',
            'member_number' => 'FF101',
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ];

        $result = $this->applier->apply('users', [$cloudMember]);

        $this->assertSame(1, $result['inserted']);
        $this->assertSame('FF101', DB::table('users')->where('uuid', $cloudMember['uuid'])->value('member_number'));
        $this->assertNull($local->fresh()->member_number);
    }

    #[Test]
    public function a_renumbered_kiosk_member_tries_again_when_the_next_number_is_taken(): void
    {
        // The cloud's own member holds the hub's number, and the next number
        // offered is held too (here by a deleted member of another gym, who
        // still counts for the unique index).
        User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member', 'member_number' => 'FF101']);
        $otherGym = Gym::factory()->create();
        User::factory()->create(['gym_id' => $otherGym->id, 'role' => 'member', 'member_number' => 'FF102'])->delete();

        $this->mock(MemberNumberGenerator::class, function ($mock): void {
            $mock->shouldReceive('generate')->andReturn('FF102', 'FF103');
        });

        $memberUuid = $this->pushKioskRegistration('FF101');

        $this->assertSame('FF103', DB::table('users')->where('uuid', $memberUuid)->value('member_number'));
    }

    #[Test]
    public function a_renumbered_kiosk_member_left_without_a_number_is_logged_as_a_warning(): void
    {
        User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member', 'member_number' => 'FF101']);

        // Every number offered is already held.
        $this->mock(MemberNumberGenerator::class, function ($mock): void {
            $mock->shouldReceive('generate')->andReturn('FF101');
        });
        Log::spy();

        $memberUuid = $this->pushKioskRegistration('FF101');

        $this->assertTrue(DB::table('users')->where('uuid', $memberUuid)->exists());
        $this->assertNull(DB::table('users')->where('uuid', $memberUuid)->value('member_number'));
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message) => str_contains((string) $message, 'no member number'))
            ->once();
    }

    #[Test]
    public function a_local_member_keeps_their_number_when_the_clouds_member_cannot_land(): void
    {
        // On the hub: the kiosk member still holds FF101. The cloud's FF101
        // arrives but cannot be stored for some other reason (here its gym
        // is not on this PC). The local member must not lose their number
        // for a row that never landed.
        $local = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'member',
            'member_number' => 'FF101',
        ]);

        $result = $this->applier->apply('users', [[
            'uuid' => (string) Str::uuid(),
            'gym_id' => 987654321,
            'name' => 'Website joiner',
            'email' => 'website-joiner-2@example.test',
            'role' => 'member',
            'member_number' => 'FF101',
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]]);

        $this->assertSame(1, $result['skipped']);
        $this->assertSame('FF101', $local->fresh()->member_number);
    }

    // ─────────────────────────────────────────────────────────────────────
    // A retry that overlaps the first attempt
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_retry_that_arrives_while_the_first_attempt_is_still_running_does_not_apply_it_twice(): void
    {
        // The hub's request timed out, so it sent the batch again while the
        // server was still working through the first one. The retry finds the
        // claim row still 'pending'; the first attempt then commits. The retry
        // must not move the counter a second time.
        $hub = $this->hub();
        $sync = app(OfflineSyncService::class);
        $eventId = (string) Str::uuid();

        $product = Product::factory()->create([
            'gym_id' => $this->gym->id,
            'stock_quantity' => 10,
        ]);

        // The first attempt has claimed the event and is part way through.
        $claim = OfflineHubEvent::query()->create([
            'gym_id' => $this->gym->id,
            'offline_hub_id' => $hub->id,
            'event_id' => $eventId,
            'sequence_no' => 1,
            'event_type' => OfflineHubEvent::TYPE_SALE,
            'status' => OfflineHubEvent::STATUS_PENDING,
        ]);

        // Right after the retry reads the claim as 'pending', the first
        // attempt finishes: it takes one off the shelf and marks the claim.
        $firstAttemptDone = false;
        $claimReads = [];
        DB::listen(function (QueryExecuted $query) use (&$claimReads): void {
            $sql = strtolower(ltrim($query->sql));

            if (str_contains($sql, 'offline_hub_events') && str_starts_with($sql, 'select')) {
                $claimReads[] = $sql;
            }
        });
        DB::listen(function (QueryExecuted $query) use (&$firstAttemptDone, $claim, $product): void {
            if ($firstAttemptDone
                || ! str_contains($query->sql, 'offline_hub_events')
                || ! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                return;
            }

            $firstAttemptDone = true;

            DB::table('products')->where('id', $product->id)->update([
                'stock_quantity' => DB::raw('stock_quantity - 1'),
            ]);
            DB::table('offline_hub_events')->where('id', $claim->id)->update([
                'status' => OfflineHubEvent::STATUS_APPLIED,
            ]);
        });

        $acks = $sync->push($hub, [[
            'event_id' => $eventId,
            'event_type' => OfflineHubEvent::TYPE_SALE,
            'sequence_no' => 1,
            'ops' => [[
                'op' => OfflineSyncService::OP_ADJUST,
                'table' => 'products',
                'uuid' => $product->uuid,
                'column' => 'stock_quantity',
                'by' => -1,
            ]],
        ]]);

        $this->assertTrue($firstAttemptDone);
        // One connection cannot keep a transaction open while another runs,
        // so the wait itself is covered by OfflineSyncClaimLockTest. What can
        // be checked here is that the claim is read again under a row lock
        // after the first look: a plain read would still see 'pending' while
        // the first attempt is uncommitted, and apply the event again.
        $this->assertGreaterThanOrEqual(2, count($claimReads));
        $this->assertStringContainsString(
            'for update',
            (string) end($claimReads),
            'The claim is not read again under a lock, so a retry would not wait for the first attempt.',
        );
        $this->assertSame(9, (int) $product->fresh()->stock_quantity, 'The sale came off the shelf twice.');
        $this->assertSame(OfflineHubEvent::STATUS_DUPLICATE, $acks[$eventId]['status']);
        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $claim->fresh()->status);
    }

    #[Test]
    public function an_event_left_pending_by_a_crashed_attempt_is_still_applied_on_retry(): void
    {
        // Nothing is holding the claim: the first attempt died and its work
        // was rolled back. The retry has to do it.
        $hub = $this->hub();
        $sync = app(OfflineSyncService::class);
        $eventId = (string) Str::uuid();

        $product = Product::factory()->create([
            'gym_id' => $this->gym->id,
            'stock_quantity' => 10,
        ]);

        OfflineHubEvent::query()->create([
            'gym_id' => $this->gym->id,
            'offline_hub_id' => $hub->id,
            'event_id' => $eventId,
            'event_type' => OfflineHubEvent::TYPE_SALE,
            'status' => OfflineHubEvent::STATUS_PENDING,
        ]);

        $acks = $sync->push($hub, [[
            'event_id' => $eventId,
            'event_type' => OfflineHubEvent::TYPE_SALE,
            'ops' => [[
                'op' => OfflineSyncService::OP_ADJUST,
                'table' => 'products',
                'uuid' => $product->uuid,
                'column' => 'stock_quantity',
                'by' => -2,
            ]],
        ]]);

        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $acks[$eventId]['status']);
        $this->assertSame(8, (int) $product->fresh()->stock_quantity);
    }

    #[Test]
    public function a_counter_the_hub_moves_is_stamped_so_the_corrected_row_comes_back_down(): void
    {
        // The cursor only waits five minutes for a row to settle. A delta that
        // lands later without touching updated_at leaves the corrected count
        // behind the cursor, and the hub keeps its stale copy for good.
        $hub = $this->hub();
        $product = Product::factory()->create([
            'gym_id' => $this->gym->id,
            'stock_quantity' => 10,
        ]);
        DB::table('products')->where('id', $product->id)->update(['updated_at' => now()->subHour()]);

        $cursor = $this->mirror->page((int) $this->gym->id, 'products', $this->start(), 50)['cursor'];
        $this->assertSame((int) $product->id, $cursor['since_id']);

        $eventId = (string) Str::uuid();
        $acks = app(OfflineSyncService::class)->push($hub, [[
            'event_id' => $eventId,
            'event_type' => OfflineHubEvent::TYPE_SALE,
            'ops' => [[
                'op' => OfflineSyncService::OP_ADJUST,
                'table' => 'products',
                'uuid' => $product->uuid,
                'column' => 'stock_quantity',
                'by' => -1,
            ]],
        ]]);

        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $acks[$eventId]['status']);

        $this->travel(2)->seconds();
        $next = $this->mirror->page((int) $this->gym->id, 'products', $cursor, 50)['rows'];

        $this->assertContains($product->uuid, array_column($next, 'uuid'), 'The corrected count is never sent back to the hub.');
        $this->assertSame(9, (int) collect($next)->firstWhere('uuid', $product->uuid)['stock_quantity']);
    }

    #[Test]
    public function a_conflicting_event_rolls_its_writes_back_and_is_remembered(): void
    {
        $hub = $this->hub();
        $sync = app(OfflineSyncService::class);
        $eventId = (string) Str::uuid();

        $product = Product::factory()->create([
            'gym_id' => $this->gym->id,
            'stock_quantity' => 10,
        ]);

        $event = [
            'event_id' => $eventId,
            'event_type' => OfflineHubEvent::TYPE_SALE,
            'ops' => [
                [
                    'op' => OfflineSyncService::OP_ADJUST,
                    'table' => 'products',
                    'uuid' => $product->uuid,
                    'column' => 'stock_quantity',
                    'by' => -1,
                ],
                [
                    'op' => OfflineSyncService::OP_ADJUST,
                    'table' => 'products',
                    'uuid' => (string) Str::uuid(),
                    'column' => 'stock_quantity',
                    'by' => -1,
                ],
            ],
        ];

        $first = $sync->push($hub, [$event]);
        $second = $sync->push($hub, [$event]);

        $this->assertSame(OfflineHubEvent::STATUS_CONFLICT, $first[$eventId]['status']);
        $this->assertSame(OfflineHubEvent::STATUS_CONFLICT, $second[$eventId]['status']);
        $this->assertSame(10, (int) $product->fresh()->stock_quantity);
    }

    // ─────────────────────────────────────────────────────────────────────

    /** Push one kiosk registration carrying the hub's member number, and return the member's uuid. */
    private function pushKioskRegistration(string $hubNumber): string
    {
        $memberUuid = (string) Str::uuid();
        $eventId = (string) Str::uuid();

        $acks = app(OfflineSyncService::class)->push($this->hub(), [[
            'event_id' => $eventId,
            'event_type' => OfflineHubEvent::TYPE_MEMBER_REGISTERED,
            'ops' => [[
                'op' => OfflineSyncService::OP_UPSERT,
                'table' => 'users',
                'row' => [
                    'uuid' => $memberUuid,
                    'name' => 'Kiosk joiner',
                    'first_name' => 'Kiosk',
                    'last_name' => 'Joiner',
                    'email' => 'kiosk-joiner-'.Str::lower(Str::random(6)).'@example.test',
                    'role' => 'member',
                    'member_number' => $hubNumber,
                    'created_at' => now()->subHour()->toDateTimeString(),
                    'updated_at' => now()->subHour()->toDateTimeString(),
                ],
            ]],
        ]]);

        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $acks[$eventId]['status']);

        return $memberUuid;
    }

    private function actAsHubFor(int $gymId): void
    {
        config([
            'offline.role' => 'hub',
            'offline.hub.gym_id' => $gymId,
            'offline.hub.uuid' => 'hub-uuid',
            'offline.hub.token' => 'hub-token',
            'offline.hub.cloud_url' => 'https://example.test',
        ]);
    }

    private function useSequentialMemberNumbers(string $prefix, int $next): void
    {
        $settings = is_array($this->gym->settings) ? $this->gym->settings : [];
        data_set($settings, 'general.member_ids', [
            'auto_generate' => true,
            'prefix' => $prefix,
            'next_number' => $next,
        ]);

        $this->gym->forceFill(['settings' => $settings])->saveQuietly();
    }

    private function hub(): OfflineHub
    {
        return OfflineHub::query()->create([
            'gym_id' => $this->gym->id,
            'uuid' => (string) Str::uuid(),
            'token_hash' => Hash::make('a-token'),
            'label' => 'Front desk PC',
            'status' => OfflineHub::STATUS_ACTIVE,
            'activated_at' => now(),
        ]);
    }

    /** A cursor that has never pulled: send me everything. */
    private function start(): array
    {
        return ['since_at' => null, 'since_id' => 0];
    }
}
