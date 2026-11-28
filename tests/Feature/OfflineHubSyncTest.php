<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\OfflineHub;
use App\Models\OfflineHubEvent;
use App\Models\Product;
use App\Models\User;
use App\Services\Offline\OfflineMirrorApplier;
use App\Services\Offline\OfflineMirrorService;
use App\Services\Offline\OfflinePinWire;
use App\Services\Offline\OfflineSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The two halves of offline mode, and the rules that keep them honest.
 *
 * A gym's PC holds a copy of the gym and keeps the kiosks running when the
 * line drops. Two things have to be true for that to be safe, and both are
 * easy to get wrong in ways that only show up in production:
 *
 *  - neither side may use the other's row ids. Both are MySQL AUTO_INCREMENT
 *    tables, and writing an explicit id shoves that table's counter up to meet
 *    it, so any scheme that copies ids across eventually has both sides
 *    handing out the same number. uuid is what travels;
 *
 *  - a push that arrives twice must cost nothing. The hub cannot tell a reply
 *    that was lost from one that never came, so it sends again, and the second
 *    copy must not take the money a second time.
 */
class OfflineHubSyncTest extends TestCase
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
    // Going down: cloud → hub
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function it_sends_foreign_keys_as_uuids_never_as_ids(): void
    {
        $member = User::factory()->create(['gym_id' => $this->gym->id]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $this->gym->id]);

        Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
        ]);

        $row = $this->firstRow('memberships');

        // The raw ids are gone; the uuids that replace them are the only
        // thing the far side could resolve.
        $this->assertArrayNotHasKey('user_id', $row);
        $this->assertArrayNotHasKey('membership_plan_id', $row);
        $this->assertSame($member->uuid, $row['user_uuid']);
        $this->assertSame($plan->uuid, $row['membership_plan_uuid']);
    }

    #[Test]
    public function it_withholds_the_credentials_that_would_let_the_pc_act_as_a_member(): void
    {
        User::factory()->create([
            'gym_id' => $this->gym->id,
            'password' => Hash::make('whatever'),
        ]);

        $row = $this->firstRow('users');

        $this->assertArrayNotHasKey('password', $row);
        $this->assertArrayNotHasKey('remember_token', $row);
        $this->assertArrayNotHasKey('two_factor_secret', $row);
    }

    #[Test]
    public function it_still_sends_what_a_kiosk_needs_to_recognise_somebody(): void
    {
        // The whole point of a hub is signing people in with the line down,
        // and a kiosk does that by PIN, QR, RFID or finger — never by
        // password. Redacting these would leave a hub that cannot do its job.
        User::factory()->create([
            'gym_id' => $this->gym->id,
            'pin_code' => '12345',
            'member_number' => 'M-0001',
        ]);

        // As in a pull, where the hub has just proved itself with its token.
        request()->attributes->set(OfflinePinWire::REQUEST_TOKEN, 'a-token');

        $row = $this->firstRow('users');

        // The PIN travels sealed with a key made from the hub's token, since
        // the hub cannot read this server's encryption, and opens there.
        $this->assertStringStartsWith('offline-pin:v1:', $row['pin_code']);
        $this->assertStringNotContainsString('12345', $row['pin_code']);
        $this->assertSame('12345', User::decodePinFromStorage(app(OfflinePinWire::class)->fromWire($row)['pin_code']));
        $this->assertSame('M-0001', $row['member_number']);
    }

    #[Test]
    public function an_encrypted_setting_never_travels(): void
    {
        DB::table('settings')->insert([
            'key' => 'offline.test.plain',
            'value' => 'visible',
            'type' => 'string',
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);

        DB::table('settings')->insert([
            'key' => 'offline.test.secret',
            'value' => 'ciphertext',
            'type' => 'encrypted',
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);

        $keys = collect($this->mirror->page((int) $this->gym->id, 'settings', $this->start(), 500)['rows'])
            ->pluck('key')
            ->all();

        $this->assertContains('offline.test.plain', $keys);

        // Held back whole, not blanked. A row with an empty value would read
        // on the hub as "the gym has not configured this" and quietly switch
        // the integration off.
        $this->assertNotContains('offline.test.secret', $keys);
    }

    #[Test]
    public function the_cursor_does_not_skip_rows_that_share_a_timestamp(): void
    {
        // Twenty members imported together share updated_at to the second. A
        // cursor holding only the timestamp would either re-read the second
        // forever or step over the rest of it.
        $stamp = now()->subMinutes(5);

        foreach (range(1, 5) as $i) {
            User::factory()->create([
                'gym_id' => $this->gym->id,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ]);
        }

        $seen = [];
        $cursor = $this->start();

        // Two at a time, straight through the shared second.
        for ($page = 0; $page < 10; $page++) {
            $result = $this->mirror->page((int) $this->gym->id, 'users', $cursor, 2);
            $seen = array_merge($seen, array_column($result['rows'], 'uuid'));
            $cursor = $result['cursor'];

            if (! $result['has_more']) {
                break;
            }
        }

        $this->assertCount(count(array_unique($seen)), $seen, 'A row was sent twice.');
        $this->assertSame(
            User::query()->where('gym_id', $this->gym->id)->count(),
            count($seen),
            'A row was skipped at a page boundary.',
        );
    }

    #[Test]
    public function it_holds_back_rows_written_in_the_second_still_being_written(): void
    {
        // An UPDATE to an old row stamps it now() with a low id. If the cursor
        // were allowed into the current second it could pass (now, high_id)
        // and never look at (now, low_id) again.
        User::factory()->create(['gym_id' => $this->gym->id, 'updated_at' => now()]);

        $rows = $this->mirror->page((int) $this->gym->id, 'users', $this->start(), 50)['rows'];

        $this->assertSame([], $rows);
    }

    #[Test]
    public function an_empty_page_leaves_the_cursor_where_it_was(): void
    {
        $cursor = ['since_at' => now()->subDay()->toDateTimeString(), 'since_id' => 42];

        $result = $this->mirror->page((int) $this->gym->id, 'users', $cursor, 50);

        // Moving it to "now" because nothing came back would step over
        // anything written in between.
        $this->assertSame($cursor['since_at'], $result['cursor']['since_at']);
        $this->assertSame(42, $result['cursor']['since_id']);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Landing: the hub keeps its own ids
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_landed_row_points_at_the_local_member_not_the_senders_id(): void
    {
        $member = User::factory()->create(['gym_id' => $this->gym->id]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $this->gym->id]);

        // As it would arrive from a cloud whose ids are nothing like ours.
        $wire = [
            'uuid' => (string) Str::uuid(),
            'id' => 987654,
            'gym_id' => $this->gym->id,
            'user_uuid' => $member->uuid,
            'membership_plan_uuid' => $plan->uuid,
            'membership_number' => 'MEM-0001',
            'status' => 'active',
            'start_date' => now()->subDay()->toDateString(),
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ];

        $result = $this->applier->apply('memberships', [$wire]);

        $this->assertSame(1, $result['inserted']);

        $landed = DB::table('memberships')->where('uuid', $wire['uuid'])->first();

        $this->assertSame((int) $member->id, (int) $landed->user_id);
        $this->assertSame((int) $plan->id, (int) $landed->membership_plan_id);
        $this->assertNotSame(987654, (int) $landed->id, 'The sender\'s id was written into our table.');
    }

    #[Test]
    public function landing_the_same_row_twice_updates_it_rather_than_duplicating_it(): void
    {
        $member = User::factory()->create(['gym_id' => $this->gym->id]);
        $uuid = (string) Str::uuid();

        $wire = [
            'uuid' => $uuid,
            'gym_id' => $this->gym->id,
            'name' => 'First name',
            'email' => 'landing@example.test',
            'role' => 'member',
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ];

        $this->applier->apply('users', [$wire]);
        $second = $this->applier->apply('users', [['name' => 'Second name'] + $wire]);

        $this->assertSame(1, $second['updated']);
        $this->assertSame(1, DB::table('users')->where('uuid', $uuid)->count());
        $this->assertSame('Second name', DB::table('users')->where('uuid', $uuid)->value('name'));

        // Untouched by any of it.
        $this->assertDatabaseHas('users', ['id' => $member->id]);
    }

    #[Test]
    public function a_reference_we_cannot_resolve_is_stored_as_null_not_guessed(): void
    {
        // users.trainer_id points at a member this hub has never been sent.
        // Inventing an id to fill the column would attach the member to
        // whoever happens to hold that id here.
        $wire = [
            'uuid' => (string) Str::uuid(),
            'gym_id' => $this->gym->id,
            'name' => 'Unattached member',
            'email' => 'unattached@example.test',
            'role' => 'member',
            'trainer_uuid' => (string) Str::uuid(),
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ];

        $this->applier->apply('users', [$wire]);

        $landed = DB::table('users')->where('uuid', $wire['uuid'])->first();

        $this->assertNotNull($landed);
        $this->assertNull($landed->trainer_id);
    }

    #[Test]
    public function a_member_lands_even_though_the_password_was_withheld(): void
    {
        // users.password is NOT NULL with no default and the mirror strips it,
        // so without a stand-in every member row would fail to insert and the
        // gym would have a hub with nobody in it.
        $wire = [
            'uuid' => (string) Str::uuid(),
            'gym_id' => $this->gym->id,
            'name' => 'Mirrored member',
            'email' => 'mirrored@example.test',
            'role' => 'member',
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ];

        $result = $this->applier->apply('users', [$wire]);

        $this->assertSame(1, $result['inserted']);

        $landed = DB::table('users')->where('uuid', $wire['uuid'])->first();

        // Present, so the row is legal — but not a bcrypt hash at all, so
        // there is no password that opens it. Hash::check() refuses to even
        // compare against it, which is the point.
        $this->assertNotEmpty($landed->password);
        $this->assertStringStartsNotWith('$2y$', (string) $landed->password);
    }

    #[Test]
    public function one_row_that_cannot_land_does_not_take_the_page_with_it(): void
    {
        // A booking whose schedule was never mirrored can never land here. If
        // that failed the page, the cursor would stop and every later row
        // would be stuck behind it for good.
        $good = [
            'uuid' => (string) Str::uuid(),
            'gym_id' => $this->gym->id,
            'name' => 'Landed fine',
            'email' => 'fine@example.test',
            'role' => 'member',
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ];

        // No email: users.email is NOT NULL, so this one cannot be written.
        $bad = [
            'uuid' => (string) Str::uuid(),
            'gym_id' => $this->gym->id,
            'role' => 'member',
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ];

        $result = $this->applier->apply('users', [$bad, $good]);

        $this->assertSame(1, $result['inserted']);
        $this->assertSame(1, $result['skipped']);
        $this->assertDatabaseHas('users', ['uuid' => $good['uuid']]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Going up: hub → cloud
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function the_same_event_sent_twice_is_answered_duplicate(): void
    {
        $hub = $this->hub();
        $sync = app(OfflineSyncService::class);
        $eventId = (string) Str::uuid();

        $event = [
            'event_id' => $eventId,
            'event_type' => OfflineHubEvent::TYPE_CHECK_IN,
            'sequence_no' => 1,
            'ops' => [],
        ];

        $first = $sync->push($hub, [$event]);
        $second = $sync->push($hub, [$event]);

        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $first[$eventId]['status']);
        $this->assertSame(OfflineHubEvent::STATUS_DUPLICATE, $second[$eventId]['status']);

        // The claim is the safety story, so there must be exactly one.
        $this->assertSame(1, OfflineHubEvent::query()
            ->withoutGlobalScopes()
            ->where('event_id', $eventId)
            ->count());
    }

    #[Test]
    public function a_sale_takes_stock_off_the_shelf_as_a_delta(): void
    {
        $hub = $this->hub();
        $sync = app(OfflineSyncService::class);

        $product = Product::factory()->create([
            'gym_id' => $this->gym->id,
            'stock_quantity' => 10,
        ]);

        $sync->push($hub, [[
            'event_id' => (string) Str::uuid(),
            'event_type' => OfflineHubEvent::TYPE_SALE,
            'ops' => [[
                'op' => OfflineSyncService::OP_ADJUST,
                'table' => 'products',
                'uuid' => $product->uuid,
                'column' => 'stock_quantity',
                'by' => -3,
            ]],
        ]]);

        // A delta, not an absolute: the front desk was selling off the same
        // shelf while the hub was offline, and writing a count would throw
        // one of the two sets of sales away.
        $this->assertSame(7, (int) $product->fresh()->stock_quantity);
    }

    #[Test]
    public function adjusting_something_we_do_not_have_is_a_conflict_not_a_retry(): void
    {
        $hub = $this->hub();
        $sync = app(OfflineSyncService::class);
        $eventId = (string) Str::uuid();

        $acks = $sync->push($hub, [[
            'event_id' => $eventId,
            'event_type' => OfflineHubEvent::TYPE_SALE,
            'ops' => [[
                'op' => OfflineSyncService::OP_ADJUST,
                'table' => 'products',
                'uuid' => (string) Str::uuid(),
                'column' => 'stock_quantity',
                'by' => -1,
            ]],
        ]]);

        // Retrying this is a slower way of never succeeding, and it would hold
        // up every sale queued behind it.
        $this->assertSame(OfflineHubEvent::STATUS_CONFLICT, $acks[$eventId]['status']);
    }

    #[Test]
    public function a_table_a_hub_may_not_write_is_skipped_rather_than_refused(): void
    {
        $hub = $this->hub();
        $sync = app(OfflineSyncService::class);
        $eventId = (string) Str::uuid();

        $acks = $sync->push($hub, [[
            'event_id' => $eventId,
            'event_type' => 'something.new',
            'ops' => [[
                'op' => OfflineSyncService::OP_UPSERT,
                'table' => 'gyms',
                'row' => ['uuid' => $this->gym->uuid, 'name' => 'Renamed by a hub'],
            ]],
        ]]);

        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $acks[$eventId]['status']);
        $this->assertSame('Renamed by a hub' === $this->gym->fresh()->name, false);
    }

    #[Test]
    public function an_event_type_this_server_has_never_heard_of_does_not_wedge_the_queue(): void
    {
        $hub = $this->hub();
        $sync = app(OfflineSyncService::class);

        $unknown = (string) Str::uuid();
        $sale = (string) Str::uuid();

        $product = Product::factory()->create([
            'gym_id' => $this->gym->id,
            'stock_quantity' => 5,
        ]);

        $acks = $sync->push($hub, [
            [
                'event_id' => $unknown,
                'event_type' => 'from.a.newer.build',
                'ops' => [['op' => 'somethingelse', 'table' => 'check_ins']],
            ],
            [
                'event_id' => $sale,
                'event_type' => OfflineHubEvent::TYPE_SALE,
                'ops' => [[
                    'op' => OfflineSyncService::OP_ADJUST,
                    'table' => 'products',
                    'uuid' => $product->uuid,
                    'column' => 'stock_quantity',
                    'by' => -1,
                ]],
            ],
        ]);

        // The one item we do not understand is dropped, and the sale behind it
        // still lands.
        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $acks[$unknown]['status']);
        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $acks[$sale]['status']);
        $this->assertSame(4, (int) $product->fresh()->stock_quantity);
    }

    // ─────────────────────────────────────────────────────────────────────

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

    /**
     * The first row of a table as it would go down the wire.
     *
     * Rows are held back until the second they were written has finished, so
     * fixtures are aged past that before asking.
     */
    private function firstRow(string $table): array
    {
        DB::table($table)->update(['updated_at' => now()->subMinutes(5)]);

        $rows = $this->mirror->page((int) $this->gym->id, $table, $this->start(), 50)['rows'];

        $this->assertNotSame([], $rows, "Nothing came back for {$table}.");

        return $rows[0];
    }
}
