<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\MembershipPlan;
use App\Models\OfflineHub;
use App\Models\OfflineHubEvent;
use App\Models\User;
use App\Services\Offline\OfflineSyncService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * A registration and the membership bought with it travel in one push.
 *
 * When the registration is answered 'error' the hub keeps it and sends it
 * again. The membership behind it used to be applied anyway, against a member
 * who was not there yet, and was answered 'conflict': the hub drops a conflict
 * for good, so the member arrived on the next push without the membership
 * they paid for. Later items for the same member now wait with it.
 */
class OfflineSyncStreamHoldTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private OfflineHub $hub;

    private bool $failNextMemberInsert = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gym = Gym::factory()->create();
        $this->hub = OfflineHub::query()->create([
            'gym_id' => $this->gym->id,
            'uuid' => (string) Str::uuid(),
            'token_hash' => Hash::make('a-token'),
            'label' => 'Front desk PC',
            'status' => OfflineHub::STATUS_ACTIVE,
            'activated_at' => now(),
        ]);

        // Stands in for the database dropping out partway through an event:
        // anything that is not a refused row, so the answer is 'error'.
        DB::listen(function (QueryExecuted $query): void {
            if ($this->failNextMemberInsert && str_starts_with(strtolower($query->sql), 'insert into `users`')) {
                $this->failNextMemberInsert = false;

                throw new RuntimeException('The database went away.');
            }
        });
    }

    #[Test]
    public function a_membership_waits_for_a_registration_that_errored_in_the_same_push(): void
    {
        $plan = MembershipPlan::factory()->create(['gym_id' => $this->gym->id]);
        $memberUuid = (string) Str::uuid();
        $membershipUuid = (string) Str::uuid();
        $registration = (string) Str::uuid();
        $membership = (string) Str::uuid();

        $batch = [
            $this->registrationEvent($registration, $memberUuid, 1),
            [
                'event_id' => $membership,
                'event_type' => OfflineHubEvent::TYPE_MEMBERSHIP_STARTED,
                'sequence_no' => 2,
                'stream_key' => 'user:'.$memberUuid,
                'ops' => [[
                    'op' => OfflineSyncService::OP_UPSERT,
                    'table' => 'memberships',
                    'row' => [
                        'uuid' => $membershipUuid,
                        'user_uuid' => $memberUuid,
                        'membership_plan_uuid' => $plan->uuid,
                        'membership_number' => 'MEM-HOLD-1',
                        'status' => 'active',
                        'start_date' => now()->toDateString(),
                        'created_at' => now()->toDateTimeString(),
                        'updated_at' => now()->toDateTimeString(),
                    ],
                ]],
            ],
        ];

        $sync = app(OfflineSyncService::class);

        $this->failNextMemberInsert = true;
        $acks = $sync->push($this->hub, $batch);

        $this->assertSame(OfflineHubEvent::STATUS_ERROR, $acks[$registration]['status']);
        $this->assertSame(
            OfflineHubEvent::STATUS_ERROR,
            $acks[$membership]['status'],
            'The membership was not held back, so the hub will never send it again.',
        );
        $this->assertSame(0, DB::table('users')->where('uuid', $memberUuid)->count());
        $this->assertSame(0, DB::table('memberships')->where('uuid', $membershipUuid)->count());

        // The hub sends both again once the registration's wait is over.
        $acks = $sync->push($this->hub, $batch);

        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $acks[$registration]['status']);
        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $acks[$membership]['status']);

        $member = DB::table('users')->where('uuid', $memberUuid)->first();
        $landed = DB::table('memberships')->where('uuid', $membershipUuid)->first();

        $this->assertNotNull($member);
        $this->assertNotNull($landed, 'The member arrived without the membership they bought.');
        $this->assertSame((int) $member->id, (int) $landed->user_id);
    }

    #[Test]
    public function an_error_holds_back_only_its_own_member(): void
    {
        $other = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member', 'first_name' => 'Before']);
        $memberUuid = (string) Str::uuid();
        $registration = (string) Str::uuid();
        $otherMember = (string) Str::uuid();
        $noStream = (string) Str::uuid();

        $this->failNextMemberInsert = true;
        $acks = app(OfflineSyncService::class)->push($this->hub, [
            $this->registrationEvent($registration, $memberUuid, 1),
            [
                'event_id' => $otherMember,
                'event_type' => 'member.updated',
                'sequence_no' => 2,
                'stream_key' => 'user:'.$other->uuid,
                'ops' => [[
                    'op' => OfflineSyncService::OP_UPSERT,
                    'table' => 'users',
                    'row' => ['uuid' => $other->uuid, 'first_name' => 'After'],
                ]],
            ],
            [
                'event_id' => $noStream,
                'event_type' => 'member.updated',
                'sequence_no' => 3,
                'ops' => [[
                    'op' => OfflineSyncService::OP_UPSERT,
                    'table' => 'users',
                    'row' => ['uuid' => $other->uuid, 'last_name' => 'Changed'],
                ]],
            ],
        ]);

        $this->assertSame(OfflineHubEvent::STATUS_ERROR, $acks[$registration]['status']);
        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $acks[$otherMember]['status']);
        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $acks[$noStream]['status']);
        $this->assertSame('After', $other->fresh()->first_name);
        $this->assertSame('Changed', $other->fresh()->last_name);
    }

    /** @return array<string, mixed> */
    private function registrationEvent(string $eventId, string $memberUuid, int $sequence): array
    {
        return [
            'event_id' => $eventId,
            'event_type' => OfflineHubEvent::TYPE_MEMBER_REGISTERED,
            'sequence_no' => $sequence,
            'stream_key' => 'user:'.$memberUuid,
            'ops' => [[
                'op' => OfflineSyncService::OP_UPSERT,
                'table' => 'users',
                'row' => [
                    'uuid' => $memberUuid,
                    'name' => 'Kiosk Joiner',
                    'first_name' => 'Kiosk',
                    'last_name' => 'Joiner',
                    'email' => 'stream-hold-'.$memberUuid.'@example.test',
                    'role' => 'member',
                    'created_at' => now()->toDateTimeString(),
                    'updated_at' => now()->toDateTimeString(),
                ],
            ]],
        ];
    }
}
