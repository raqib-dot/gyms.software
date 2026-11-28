<?php

namespace Tests\Feature;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\OfflineHub;
use App\Models\OfflineHubEvent;
use App\Models\OfflineOutboxEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BiometricService;
use App\Services\Offline\OfflineEntitlements;
use App\Services\Offline\OfflineOutboxRecorder;
use App\Services\Offline\OfflineSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What went wrong between the gym PC and the gym's server while the PC stood
 * in for it: class places, pay-at-reception plans, fingers and photos.
 */
class OfflineHubStandInGapsTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gym = Gym::factory()->create();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Class places
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function place_changes_made_on_the_pc_move_the_class_here(): void
    {
        $schedule = $this->classSchedule(booked: 3, waitlist: 1);
        DB::table('class_schedules')->where('id', $schedule->id)->update(['updated_at' => now()->subHour()]);

        $eventId = $this->push([
            $this->adjust('class_schedules', $schedule->uuid, 'booked_count', 1),
            $this->adjust('class_schedules', $schedule->uuid, 'waitlist_count', -1),
            $this->adjust('class_schedules', $schedule->uuid, 'attended_count', 1),
        ]);

        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $this->ackFor($eventId));

        $row = DB::table('class_schedules')->where('id', $schedule->id)->first();
        $this->assertSame(4, (int) $row->booked_count, 'A place sold on the PC was not taken off here, so it could be sold twice.');
        $this->assertSame(0, (int) $row->waitlist_count);
        $this->assertSame(1, (int) $row->attended_count);
        $this->assertTrue(now()->subMinute()->lessThan($row->updated_at), 'The corrected count is never sent back down to the PC.');
    }

    #[Test]
    public function the_pc_cannot_rewrite_a_class_or_move_its_other_numbers(): void
    {
        $schedule = $this->classSchedule(booked: 2, waitlist: 0);

        $eventId = $this->push([
            [
                'op' => OfflineSyncService::OP_UPSERT,
                'table' => 'class_schedules',
                'row' => ['uuid' => $schedule->uuid, 'max_capacity' => 99, 'booked_count' => 0],
            ],
            $this->adjust('class_schedules', $schedule->uuid, 'max_capacity', 50),
        ]);

        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $this->ackFor($eventId));

        $row = DB::table('class_schedules')->where('id', $schedule->id)->first();
        $this->assertSame(10, (int) $row->max_capacity);
        $this->assertSame(2, (int) $row->booked_count);
    }

    #[Test]
    public function the_pc_moves_a_class_one_place_at_a_time_and_never_below_nothing(): void
    {
        $schedule = $this->classSchedule(booked: 0, waitlist: 0);

        $eventId = $this->push([
            $this->adjust('class_schedules', $schedule->uuid, 'booked_count', 9),
            ['op' => OfflineSyncService::OP_ADJUST, 'table' => 'class_schedules', 'uuid' => $schedule->uuid, 'column' => 'booked_count', 'by' => 0.5],
            ['op' => OfflineSyncService::OP_ADJUST, 'table' => 'class_schedules', 'uuid' => $schedule->uuid, 'column' => 'attended_count', 'by' => 'lots'],
            $this->adjust('class_schedules', $schedule->uuid, 'waitlist_count', -1),
        ]);

        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $this->ackFor($eventId));

        $row = DB::table('class_schedules')->where('id', $schedule->id)->first();
        $this->assertSame(0, (int) $row->booked_count, 'One op marked the class nearly full.');
        $this->assertSame(0, (int) $row->attended_count);
        $this->assertSame(0, (int) $row->waitlist_count, 'A count went below zero.');
    }

    // ─────────────────────────────────────────────────────────────────────
    // Pay at reception
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_pay_at_reception_note_loses_the_pcs_own_ids_on_the_way_up(): void
    {
        $sale = Transaction::factory()->create([
            'gym_id' => $this->gym->id,
            'source' => 'kiosk_pending_recall',
        ]);

        $eventId = $this->push([[
            'op' => OfflineSyncService::OP_UPSERT,
            'table' => 'transactions',
            'row' => [
                'uuid' => $sale->uuid,
                'source' => 'kiosk_pending_recall',
                'staff_notes' => json_encode([
                    'status' => 'pending_recall',
                    'customer_name' => 'Kiosk Joiner',
                    'customer_id' => 3,
                    'membership_id' => 4,
                    'membership_plan_id' => 1,
                    'items' => [['membership_plan_id' => 1, 'name' => 'Membership - Gold']],
                    'origin' => 'kiosk_member_registration',
                ]),
            ],
        ]]);

        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $this->ackFor($eventId));

        $note = json_decode((string) DB::table('transactions')->where('id', $sale->id)->value('staff_notes'), true);

        foreach (['customer_id', 'membership_id', 'membership_plan_id', 'items'] as $key) {
            $this->assertArrayNotHasKey($key, $note, "The PC's own {$key} was kept, and would be read as one of this server's ids.");
        }
        $this->assertSame('kiosk_member_registration', $note['origin']);
        $this->assertSame('Kiosk Joiner', $note['customer_name']);
    }

    #[Test]
    public function paying_at_the_desk_keeps_the_member_on_the_plan_on_the_order(): void
    {
        $gym = Gym::factory()->create(['gym_package_id' => $this->kioskPackage()->id]);
        $staff = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);

        $paidFor = MembershipPlan::factory()->create([
            'gym_id' => $gym->id, 'is_active' => true, 'is_visible' => true, 'price' => 39.99, 'currency' => 'GBP',
        ]);
        // What the PC's plan id happens to point at on this server.
        $other = MembershipPlan::factory()->create([
            'gym_id' => $gym->id, 'is_active' => true, 'is_visible' => true, 'price' => 99.00, 'currency' => 'GBP',
        ]);

        $registration = KioskLink::factory()->create(['gym_id' => $gym->id, 'type' => KioskLink::TYPE_REGISTRATION]);
        $pos = KioskLink::factory()->create(['gym_id' => $gym->id, 'type' => KioskLink::TYPE_POS, 'created_by' => $staff->id]);

        $response = $this->postJson(
            '/api/kiosk/'.$registration->token().'/register/member',
            $this->registrationPayload($paidFor->id, 'desk.plan@example.com') + ['pay_at_reception' => true],
            ['X-Kiosk-Secret' => (string) $registration->secret()]
        );
        $response->assertCreated();
        $saleId = (int) $response->json('pending_recall.transaction_id');

        // As a sale from the PC arrives: the note names the PC's ids.
        $sale = Transaction::query()->findOrFail($saleId);
        $note = json_decode((string) $sale->staff_notes, true);
        $note['membership_plan_id'] = (int) $other->id;
        DB::table('transactions')->where('id', $saleId)->update(['staff_notes' => json_encode($note)]);

        $this->postJson(
            '/api/kiosk/'.$pos->token().'/pos/transactions',
            ['recall_transaction_id' => $saleId, 'payment_method' => 'cash', 'amount_tendered' => 50.00],
            ['X-Kiosk-Secret' => (string) $pos->secret()]
        )->assertOk()->assertJsonPath('success', true);

        $membership = Membership::query()->findOrFail((int) $sale->membership_id);
        $this->assertSame((int) $paidFor->id, (int) $membership->membership_plan_id, 'The member paid for one plan and was put on another.');
        $this->assertEqualsWithDelta(39.99, (float) $membership->price_paid, 0.001);
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
    }

    #[Test]
    public function a_pay_at_reception_sale_from_the_pc_is_paid_at_the_desk_on_the_plan_it_was_sold_on(): void
    {
        $gym = Gym::factory()->create(['gym_package_id' => $this->kioskPackage()->id]);
        $this->gym = $gym;
        $staff = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);

        $paidFor = MembershipPlan::factory()->create([
            'gym_id' => $gym->id, 'is_active' => true, 'is_visible' => true, 'price' => 39.99, 'currency' => 'GBP',
        ]);
        // The plan that has the PC's plan id on this server.
        $other = MembershipPlan::factory()->create([
            'gym_id' => $gym->id, 'is_active' => true, 'is_visible' => true, 'price' => 99.00, 'currency' => 'GBP',
        ]);

        $registration = KioskLink::factory()->create(['gym_id' => $gym->id, 'type' => KioskLink::TYPE_REGISTRATION]);
        $pos = KioskLink::factory()->create(['gym_id' => $gym->id, 'type' => KioskLink::TYPE_POS, 'created_by' => $staff->id]);

        // A pay-at-reception sign-up, to have the rows the PC would send.
        $this->postJson(
            '/api/kiosk/'.$registration->token().'/register/member',
            $this->registrationPayload($paidFor->id, 'pc.template@example.com') + ['pay_at_reception' => true],
            ['X-Kiosk-Secret' => (string) $registration->secret()]
        )->assertCreated();

        $template = Transaction::query()
            ->where('gym_id', $gym->id)
            ->where('source', 'kiosk_pending_recall')
            ->with(['items', 'user', 'membership'])
            ->latest('id')
            ->firstOrFail();

        // Sent up as the PC sends them: foreign keys as uuids, the PC's own
        // ids in the note. New uuids and numbers make them a member this
        // server has never seen, who joined three days ago.
        $recorder = app(OfflineOutboxRecorder::class);
        $userUuid = (string) Str::uuid();
        $membershipUuid = (string) Str::uuid();
        $saleUuid = (string) Str::uuid();
        $joined = now()->subDays(3)->startOfDay();

        $userOp = $recorder->upsert($template->user);
        $userOp['row'] = array_merge(
            array_diff_key($userOp['row'], array_flip(['pin_code', 'photo_path', 'photo_captured_at', 'member_number'])),
            ['uuid' => $userUuid, 'email' => 'pc.joiner@example.test'],
        );

        $membershipOp = $recorder->upsert($template->membership);
        $membershipOp['row'] = array_merge($membershipOp['row'], [
            'uuid' => $membershipUuid,
            'user_uuid' => $userUuid,
            'membership_number' => 'PC-'.Str::upper(Str::random(8)),
            'notes' => null,
            'start_date' => $joined->toDateString(),
            'next_billing_date' => $joined->copy()->addMonth()->toDateString(),
            'created_at' => $joined->toDateTimeString(),
        ]);

        $saleOp = $recorder->upsert($template);
        $saleOp['row'] = array_merge($saleOp['row'], [
            'uuid' => $saleUuid,
            'user_uuid' => $userUuid,
            'membership_uuid' => $membershipUuid,
            'transaction_number' => 'PC-'.Str::upper(Str::random(10)),
            'client_sale_id' => null,
            'staff_notes' => json_encode([
                'status' => 'pending_recall',
                'customer_name' => 'Jane Doe',
                'customer_id' => 9001,
                'membership_id' => 9002,
                'membership_plan_id' => (int) $other->id,
                'items' => [['membership_plan_id' => (int) $other->id, 'name' => 'Membership - Gold', 'unit_price' => 39.99]],
                'origin' => 'kiosk_member_registration',
            ]),
        ]);

        $itemOps = $template->items->map(function ($item) use ($recorder, $saleUuid): array {
            $op = $recorder->upsert($item);
            $op['row'] = array_merge($op['row'], ['uuid' => (string) Str::uuid(), 'transaction_uuid' => $saleUuid]);

            return $op;
        })->all();

        $eventId = $this->push([$userOp, $membershipOp, $saleOp, ...$itemOps]);
        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $this->ackFor($eventId));

        $sale = Transaction::query()->where('uuid', $saleUuid)->firstOrFail();
        $membership = Membership::query()->where('uuid', $membershipUuid)->firstOrFail();
        $this->assertSame((int) $membership->id, (int) $sale->membership_id);
        $this->assertSame((int) $paidFor->id, (int) $sale->items()->value('membership_plan_id'));

        $this->postJson(
            '/api/kiosk/'.$pos->token().'/pos/transactions',
            ['recall_transaction_id' => $sale->id, 'payment_method' => 'cash', 'amount_tendered' => 50.00],
            ['X-Kiosk-Secret' => (string) $pos->secret()]
        )->assertOk()->assertJsonPath('success', true);

        $sale->refresh();
        $membership->refresh();

        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame((int) $paidFor->id, (int) $membership->membership_plan_id, 'The member paid for one plan and was put on another.');
        $this->assertEqualsWithDelta(39.99, (float) $membership->price_paid, 0.001);
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);

        // A sign-up: the month runs from the day they paid, not the day they joined.
        $this->assertSame(now()->toDateString(), $membership->start_date->toDateString());
        $this->assertTrue(
            $membership->next_billing_date->greaterThan($joined->copy()->addMonth()),
            'The period ran from the day they joined on the PC, so they lost the days before paying.',
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // Fingerprints
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function the_pc_matches_fingers_on_its_own_engine_not_the_gyms_tunnel(): void
    {
        $this->actAsHub();
        config([
            'services.biometric.url' => 'http://127.0.0.1:8766',
            'services.biometric.api_key' => 'engine-key',
        ]);

        $this->gym->setSetting('biometric.url', 'https://fp-gym.example-tunnel.test');
        $this->gym->setSetting('biometric.api_key', 'tunnel-key');
        $this->gym->setSetting('biometric.cloudflare_access_client_id', 'cf-id');
        $this->gym->setSetting('biometric.cloudflare_access_client_secret', 'cf-secret');

        User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            'fingerprint_id' => 'enroll:'.$this->gym->id.':1',
            'biometric_template' => base64_encode(str_repeat('A', 200)),
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'http://127.0.0.1:8766/identify' => Http::response(['identified' => false, 'match_score' => 0.1]),
        ]);

        (new BiometricService())->identifyMember((int) $this->gym->id, base64_encode(str_repeat('B', 200)));

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'http://127.0.0.1:8766/identify'
            && $request->hasHeader('Authorization', 'Bearer engine-key')
            && ! $request->hasHeader('CF-Access-Client-Id'));
        Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), 'example-tunnel.test'));
    }

    #[Test]
    public function the_gyms_server_still_uses_the_gyms_tunnel(): void
    {
        config([
            'services.biometric.url' => 'http://127.0.0.1:8766',
            'services.biometric.api_key' => 'engine-key',
        ]);

        $this->gym->setSetting('biometric.url', 'https://fp-gym.example-tunnel.test');
        $this->gym->setSetting('biometric.api_key', 'tunnel-key');

        Http::preventStrayRequests();
        Http::fake([
            'https://fp-gym.example-tunnel.test/identify' => Http::response(['identified' => false, 'match_score' => 0.1]),
        ]);

        (new BiometricService())->identifyMember((int) $this->gym->id, base64_encode(str_repeat('B', 200)));

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://fp-gym.example-tunnel.test/identify'
            && $request->hasHeader('Authorization', 'Bearer tunnel-key'));
    }

    #[Test]
    public function a_finger_saved_on_the_pc_is_queued_for_the_gyms_server(): void
    {
        $this->actAsHub();
        config([
            'services.biometric.url' => 'http://127.0.0.1:8766',
            'services.biometric.api_key' => 'engine-key',
        ]);
        Http::preventStrayRequests();

        $member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'biometric_template' => null,
            'has_biometric_enrolled' => false,
        ]);

        (new BiometricService())->enrollFingerprint($member, base64_encode(str_repeat('A', 200)));

        $entry = OfflineOutboxEntry::query()->latest('id')->first();

        $this->assertNotNull($entry, 'The finger was saved on the PC and nothing was queued to tell the gym.');
        $this->assertSame('user:'.$member->uuid, $entry->stream_key);

        $op = $entry->payload[0];
        $this->assertSame('users', $op['table']);
        $this->assertSame($member->uuid, $op['row']['uuid']);
        $this->assertSame('enroll:'.$this->gym->id.':'.$member->id, $op['row']['fingerprint_id']);

        $sent = array_keys($op['row']);
        sort($sent);
        $this->assertSame(
            ['biometric_template', 'fingerprint_enrolled_at', 'fingerprint_id', 'has_biometric_enrolled', 'updated_at', 'uuid'],
            $sent,
            "The PC's whole copy of the member went up, and would overwrite what the server changed since.",
        );
    }

    #[Test]
    public function a_finger_saved_on_the_pc_changes_only_the_finger_on_the_gyms_server(): void
    {
        $this->actAsHub();
        config([
            'services.biometric.url' => 'http://127.0.0.1:8766',
            'services.biometric.api_key' => 'engine-key',
        ]);
        Http::preventStrayRequests();

        // The PC's copy, as it was at its last pull before the line went down.
        $member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            'email' => 'before.outage@example.test',
            'stripe_payment_method_id' => 'pm_old_card',
            'desk_hold_at' => null,
            'sms_opted_out_at' => null,
            'biometric_template' => null,
            'has_biometric_enrolled' => false,
            'fingerprint_id' => null,
        ]);

        // A finger set up at the kiosk after a PIN sign-in, on the PC.
        (new BiometricService())->enrollFingerprint($member, base64_encode(str_repeat('A', 200)));
        $entry = OfflineOutboxEntry::query()->latest('id')->firstOrFail();
        $template = (string) DB::table('users')->where('id', $member->id)->value('biometric_template');

        // Meanwhile on the gym's server: suspended, held at the desk, a new
        // card and email, opted out of texts, and no finger.
        $this->actAsCloud();
        $serverStamp = now()->addMinutes(5)->startOfSecond();
        $heldAt = now()->subMinutes(10)->startOfSecond();
        DB::table('users')->where('id', $member->id)->update([
            'is_active' => false,
            'email' => 'after.outage@example.test',
            'stripe_payment_method_id' => 'pm_new_card',
            'desk_hold_at' => $heldAt,
            'desk_hold_reason' => 'Owes for October',
            'sms_opted_out_at' => $heldAt,
            'biometric_template' => null,
            'has_biometric_enrolled' => false,
            'fingerprint_id' => null,
            'fingerprint_enrolled_at' => null,
            'updated_at' => $serverStamp,
        ]);

        $acks = app(OfflineSyncService::class)->push($this->hub(), [[
            'event_id' => (string) $entry->event_id,
            'event_type' => (string) $entry->event_type,
            'ops' => $entry->payload,
        ]]);
        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $acks[(string) $entry->event_id]['status'] ?? null);

        $row = DB::table('users')->where('id', $member->id)->first();

        // The finger arrived.
        $this->assertSame('enroll:'.$this->gym->id.':'.$member->id, $row->fingerprint_id);
        $this->assertSame($template, $row->biometric_template);
        $this->assertSame(1, (int) $row->has_biometric_enrolled);
        $this->assertNotNull($row->fingerprint_enrolled_at);

        // Nothing else the server changed was put back.
        $this->assertSame(0, (int) $row->is_active, 'A suspended member was let back in by the PC.');
        $this->assertNotNull($row->desk_hold_at, 'A desk hold was lifted by the PC.');
        $this->assertSame('Owes for October', $row->desk_hold_reason);
        $this->assertSame('pm_new_card', $row->stripe_payment_method_id, 'Billing went back to the old card.');
        $this->assertSame('after.outage@example.test', $row->email);
        $this->assertNotNull($row->sms_opted_out_at, 'A member who opted out of texts was opted back in.');
        $this->assertFalse(
            Carbon::parse($row->updated_at)->lessThan($serverStamp),
            "The member's stamp moved back, so a PC that had fetched past it would never fetch the server's change.",
        );
    }

    #[Test]
    public function a_finger_saved_on_the_pc_is_not_kept_for_a_member_deleted_here(): void
    {
        $member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'biometric_template' => null,
            'has_biometric_enrolled' => false,
            'fingerprint_id' => null,
        ]);
        DB::table('users')->where('id', $member->id)->update(['deleted_at' => now()]);

        $eventId = $this->push([[
            'op' => OfflineSyncService::OP_UPSERT,
            'table' => 'users',
            'row' => [
                'uuid' => $member->uuid,
                'biometric_template' => base64_encode(str_repeat('A', 200)),
                'has_biometric_enrolled' => 1,
                'fingerprint_id' => 'enroll:'.$this->gym->id.':'.$member->id,
                'fingerprint_enrolled_at' => now()->toDateTimeString(),
                'updated_at' => now()->toDateTimeString(),
            ],
        ]]);

        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $this->ackFor($eventId));

        $row = DB::table('users')->where('id', $member->id)->first();
        $this->assertNull($row->biometric_template, 'A deleted member was given a finger back.');
        $this->assertNull($row->fingerprint_id);
        $this->assertNotNull($row->deleted_at);
    }

    #[Test]
    public function a_finger_is_not_saved_on_the_pc_unless_the_note_for_the_server_is_too(): void
    {
        $this->actAsHub();
        config([
            'services.biometric.url' => 'http://127.0.0.1:8766',
            'services.biometric.api_key' => 'engine-key',
        ]);
        Http::preventStrayRequests();

        $member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'biometric_template' => null,
            'has_biometric_enrolled' => false,
            'fingerprint_id' => null,
        ]);

        $this->mock(OfflineOutboxRecorder::class, function ($mock): void {
            $mock->shouldReceive('upsert')->andReturn(['op' => OfflineSyncService::OP_UPSERT, 'table' => 'users', 'row' => []]);
            $mock->shouldReceive('streamForMember')->andReturn('user:x');
            $mock->shouldReceive('record')->andThrow(new \RuntimeException('The outbox could not be written.'));
        });

        try {
            (new BiometricService())->enrollFingerprint($member, base64_encode(str_repeat('A', 200)));
            $this->fail('The failed note was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('The outbox could not be written.', $e->getMessage());
        }

        $row = DB::table('users')->where('id', $member->id)->first();
        $this->assertNull($row->fingerprint_id, 'The finger was saved on the PC with nothing queued to send it up.');
        $this->assertNull($row->biometric_template);
    }

    #[Test]
    public function a_member_sent_up_with_scans_but_no_fingerprint_id_can_sign_in_by_finger_here(): void
    {
        $uuid = (string) Str::uuid();

        $eventId = $this->push([[
            'op' => OfflineSyncService::OP_UPSERT,
            'table' => 'users',
            'row' => $this->newMemberRow($uuid) + [
                'biometric_template' => base64_encode(str_repeat('A', 200)),
                'has_biometric_enrolled' => 1,
            ],
        ]]);

        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $this->ackFor($eventId));

        $member = DB::table('users')->where('uuid', $uuid)->first();
        $this->assertSame('enroll:'.$this->gym->id.':'.$member->id, $member->fingerprint_id);
        $this->assertNotNull($member->fingerprint_enrolled_at);
    }

    #[Test]
    public function a_member_sent_up_without_scans_gets_no_fingerprint_id(): void
    {
        $uuid = (string) Str::uuid();

        $this->push([[
            'op' => OfflineSyncService::OP_UPSERT,
            'table' => 'users',
            'row' => $this->newMemberRow($uuid) + ['has_biometric_enrolled' => 0],
        ]]);

        $this->assertNull(DB::table('users')->where('uuid', $uuid)->value('fingerprint_id'));
    }

    // ─────────────────────────────────────────────────────────────────────
    // Photos
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function a_photo_that_only_exists_on_the_pc_is_not_kept_here(): void
    {
        Storage::fake('local');
        $uuid = (string) Str::uuid();

        $this->push([[
            'op' => OfflineSyncService::OP_UPSERT,
            'table' => 'users',
            'row' => $this->newMemberRow($uuid) + [
                'photo_path' => 'member-photos/'.$this->gym->id.'/photo_on_the_pc.jpg',
                'photo_captured_at' => now()->subHour()->toDateTimeString(),
            ],
        ]]);

        $member = DB::table('users')->where('uuid', $uuid)->first();
        $this->assertNotNull($member, 'The member was not stored.');
        $this->assertNull($member->photo_path, 'The member kept a path to a picture this server does not have.');
        $this->assertNull($member->photo_captured_at);
    }

    #[Test]
    public function a_member_keeps_the_photo_this_server_has(): void
    {
        Storage::fake('local');
        $here = 'member-photos/'.$this->gym->id.'/photo_here.jpg';
        Storage::disk('local')->put($here, 'jpeg-bytes');

        $member = User::factory()->member()->create(['gym_id' => $this->gym->id, 'photo_path' => $here]);

        $this->push([[
            'op' => OfflineSyncService::OP_UPSERT,
            'table' => 'users',
            'row' => [
                'uuid' => $member->uuid,
                'role' => 'member',
                'photo_path' => 'member-photos/'.$this->gym->id.'/photo_on_the_pc.jpg',
            ],
        ]]);

        $this->assertSame($here, $member->fresh()->photo_path);

        // A photo this server does have is taken as it comes.
        $other = 'member-photos/'.$this->gym->id.'/photo_uploaded.jpg';
        Storage::disk('local')->put($other, 'jpeg-bytes');

        $this->push([[
            'op' => OfflineSyncService::OP_UPSERT,
            'table' => 'users',
            'row' => ['uuid' => $member->uuid, 'role' => 'member', 'photo_path' => $other],
        ]]);

        $this->assertSame($other, $member->fresh()->photo_path);
    }

    #[Test]
    public function the_pc_does_not_hold_the_door_for_a_photo(): void
    {
        [$link] = $this->checkInKiosk();

        // On the gym's server a member with no photo is asked for one.
        $this->signInByPin($link)->assertOk()->assertJsonPath('photo_capture_required', true);

        // A PC knows what the gym pays for only from its last pull.
        $entitlements = app(OfflineEntitlements::class);
        $snapshot = $entitlements->snapshot((int) $this->gym->id);
        $this->actAsHub();
        $entitlements->store((int) $this->gym->id, $snapshot);

        $this->signInByPin($link)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('photo_capture_required', false);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Rows already wrong
    // ─────────────────────────────────────────────────────────────────────

    #[Test]
    public function the_repair_gives_members_from_a_pc_their_fingerprint_id_and_recounts_places(): void
    {
        $this->hub();
        $template = base64_encode(str_repeat('A', 200));

        $fromPc = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'biometric_template' => $template,
            'has_biometric_enrolled' => true,
            'fingerprint_id' => null,
        ]);

        $otherGym = Gym::factory()->create();
        $elsewhere = User::factory()->member()->create([
            'gym_id' => $otherGym->id,
            'biometric_template' => $template,
            'has_biometric_enrolled' => true,
            'fingerprint_id' => null,
        ]);

        $schedule = $this->classSchedule(booked: 0, waitlist: 0);
        ClassBooking::factory()->create([
            'gym_id' => $this->gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => User::factory()->member()->create(['gym_id' => $this->gym->id])->id,
            'status' => 'confirmed',
        ]);
        // The place the PC sold, which never reached the count here.
        DB::table('class_schedules')->where('id', $schedule->id)->update([
            'booked_count' => 0,
            'updated_at' => now()->subHour(),
        ]);

        $migration = require base_path('database/migrations/2026_09_27_214500_repair_class_places_and_fingerprints_sent_from_gym_pcs.php');
        $migration->up();
        $migration->up();

        $this->assertSame('enroll:'.$this->gym->id.':'.$fromPc->id, $fromPc->fresh()->fingerprint_id);
        $this->assertNull($elsewhere->fresh()->fingerprint_id, 'A gym with no PC was changed.');
        $this->assertSame(1, (int) $schedule->fresh()->booked_count);
        $this->assertTrue(
            now()->subMinute()->lessThan($schedule->fresh()->updated_at),
            'The corrected count was not stamped, so the PC keeps its wrong copy.',
        );
    }

    // ─────────────────────────────────────────────────────────────────────

    /**
     * @param  array<int, array<string, mixed>>  $ops
     */
    private function push(array $ops): string
    {
        $eventId = (string) Str::uuid();

        $this->lastAcks = app(OfflineSyncService::class)->push($this->hub(), [[
            'event_id' => $eventId,
            'event_type' => OfflineHubEvent::TYPE_CLASS_BOOKED,
            'ops' => $ops,
        ]]);

        return $eventId;
    }

    /** @var array<string, array{status: string, error: ?string}> */
    private array $lastAcks = [];

    private function ackFor(string $eventId): ?string
    {
        return $this->lastAcks[$eventId]['status'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private function adjust(string $table, string $uuid, string $column, int $by): array
    {
        return [
            'op' => OfflineSyncService::OP_ADJUST,
            'table' => $table,
            'uuid' => $uuid,
            'column' => $column,
            'by' => $by,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function newMemberRow(string $uuid): array
    {
        return [
            'uuid' => $uuid,
            'name' => 'Kiosk Joiner',
            'first_name' => 'Kiosk',
            'last_name' => 'Joiner',
            'email' => 'kiosk-joiner-'.Str::lower(Str::random(6)).'@example.test',
            'role' => 'member',
            'created_at' => now()->subHour()->toDateTimeString(),
            'updated_at' => now()->subHour()->toDateTimeString(),
        ];
    }

    private function classSchedule(int $booked, int $waitlist): ClassSchedule
    {
        return ClassSchedule::factory()->create([
            'gym_id' => $this->gym->id,
            'gym_class_id' => GymClass::factory()->create(['gym_id' => $this->gym->id])->id,
            'max_capacity' => 10,
            'booked_count' => $booked,
            'waitlist_count' => $waitlist,
            'attended_count' => 0,
        ]);
    }

    private function hub(): OfflineHub
    {
        return OfflineHub::query()->firstOrCreate(
            ['gym_id' => $this->gym->id, 'label' => 'Front desk PC'],
            [
                'uuid' => (string) Str::uuid(),
                'token_hash' => Hash::make('a-token'),
                'status' => OfflineHub::STATUS_ACTIVE,
                'activated_at' => now(),
            ],
        );
    }

    private function actAsCloud(): void
    {
        config([
            'offline.role' => 'cloud',
            'offline.hub.gym_id' => null,
        ]);
    }

    private function actAsHub(): void
    {
        config([
            'offline.role' => 'hub',
            'offline.hub.gym_id' => (int) $this->gym->id,
            'offline.hub.uuid' => 'hub-uuid',
            'offline.hub.token' => 'hub-token',
            'offline.hub.cloud_url' => 'https://example.test',
        ]);
    }

    /**
     * A check-in kiosk for $this->gym and a member with PIN 13579 and no photo.
     *
     * @return array{0: KioskLink, 1: User}
     */
    private function checkInKiosk(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Check-in package',
            'description' => 'Check-in package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signin_register_plus_enabled' => true,
            ],
            'limits' => [
                'kiosk_licenses' => 2,
                'kiosk_signin_register_licenses' => 2,
                'kiosk_signin_register_plus_licenses' => 2,
            ],
        ]);

        $this->gym->forceFill([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => ['enabled' => true, 'check_in_methods' => ['pin']],
        ])->save();

        $member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            'pin_code' => User::encodePinForStorage('13579'),
            'photo_path' => null,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            'is_visible' => true,
            'has_24_7_access' => true,
            'visit_limit_per_period' => null,
            'max_access_per_day' => null,
        ]);

        Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subDays(7)->toDateString(),
            'next_billing_date' => now()->addDays(21)->toDateString(),
            'check_ins_this_period' => 0,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $this->gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => ['plus_enabled' => true, 'check_in_methods' => ['pin']],
        ]);

        return [$link, $member];
    }

    private function signInByPin(KioskLink $link): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/pin',
            ['pin' => '13579'],
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'door-1']
        );
    }

    private function kioskPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'kiosk-test-'.uniqid(),
            'name' => 'Kiosk test package',
            'description' => 'Kiosk test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'epos' => true,
                'kiosk_pin' => true,
                'fingerprint' => false,
            ],
            'limits' => [
                'kiosk_licenses' => 2,
                'non_pos_kiosk_licenses' => 2,
                'kiosk_pos_licenses' => 1,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function registrationPayload(int $membershipPlanId, string $email): array
    {
        return [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => $email,
            'phone' => '+447700900000',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'John Doe',
            'emergency_contact_phone' => '+447700900001',
            'marketing_consent' => false,
            'transactional_consent' => true,
            'waiver_accepted' => true,
            'membership_plan_id' => $membershipPlanId,
            'photo_data' => 'data:image/jpeg;base64,'.base64_encode('fake-image-bytes'),
        ];
    }
}
