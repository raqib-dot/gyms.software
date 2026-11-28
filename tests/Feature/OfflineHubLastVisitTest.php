<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\OfflineHub;
use App\Models\OfflineHubEvent;
use App\Models\User;
use App\Services\Offline\OfflineSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A visit the PC in the gym sends up has to count as the member's last
 * visit, the way a sign-in on the server does. Reach's "visited in the last
 * 7 days" and "no visits for 14/30 days" segments read it, so without this
 * people who trained at a hub gym got win-back mail.
 */
class OfflineHubLastVisitTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $member;

    private Membership $membership;

    private OfflineHub $hub;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gym = Gym::factory()->create();
        $this->member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);
        $this->membership = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member->id,
            'membership_plan_id' => MembershipPlan::factory()->create(['gym_id' => $this->gym->id])->id,
            'status' => 'active',
        ]);
        DB::table('users')->where('id', $this->member->id)->update(['last_check_in_at' => null]);
        DB::table('memberships')->where('id', $this->membership->id)->update(['last_check_in_at' => null]);

        $this->hub = OfflineHub::query()->create([
            'gym_id' => $this->gym->id,
            'uuid' => (string) Str::uuid(),
            'token_hash' => Hash::make('a-token'),
            'label' => 'Front desk PC',
            'status' => OfflineHub::STATUS_ACTIVE,
            'activated_at' => now(),
        ]);
    }

    #[Test]
    public function a_visit_from_the_hub_becomes_the_last_visit_and_never_moves_it_back(): void
    {
        $visitAt = now()->subHour()->startOfSecond();
        $visitUuid = $this->pushVisit($visitAt);

        $this->assertLastVisit($visitAt);

        // The same visit again when the member leaves: nothing moves.
        $this->pushVisit($visitAt, $visitUuid, ['checked_out_at' => now()->subMinutes(5)->toDateTimeString()]);
        $this->assertLastVisit($visitAt);

        // An older visit from a long outage arrives late: the date stays.
        $this->pushVisit(now()->subHours(6));
        $this->assertLastVisit($visitAt);

        // A refused sign-in is not a visit.
        $this->pushVisit(now()->subMinutes(10), null, ['status' => 'failed']);
        $this->assertLastVisit($visitAt);
    }

    #[Test]
    public function a_membership_sent_whole_from_the_hub_keeps_the_later_last_visit(): void
    {
        $deskVisit = now()->subMinutes(10)->startOfSecond();
        DB::table('memberships')->where('id', $this->membership->id)->update(['last_check_in_at' => $deskVisit]);

        $eventId = (string) Str::uuid();
        $acks = app(OfflineSyncService::class)->push($this->hub, [[
            'event_id' => $eventId,
            'event_type' => OfflineHubEvent::TYPE_MEMBERSHIP_STARTED,
            'ops' => [[
                'op' => OfflineSyncService::OP_UPSERT,
                'table' => 'memberships',
                'row' => [
                    'uuid' => $this->membership->uuid,
                    'user_uuid' => $this->member->uuid,
                    'status' => 'active',
                    'last_check_in_at' => now()->subHours(3)->toDateTimeString(),
                    'updated_at' => now()->toDateTimeString(),
                ],
            ]],
        ]]);

        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $acks[$eventId]['status']);
        $this->assertSame(
            $deskVisit->toDateTimeString(),
            Carbon::parse(DB::table('memberships')->where('id', $this->membership->id)->value('last_check_in_at'))->toDateTimeString(),
        );
    }

    // ─────────────────────────────────────────────────────────────────────

    /** Push one visit as the hub would, and return its uuid. */
    private function pushVisit(Carbon $at, ?string $uuid = null, array $extra = []): string
    {
        $uuid ??= (string) Str::uuid();
        $eventId = (string) Str::uuid();

        $acks = app(OfflineSyncService::class)->push($this->hub, [[
            'event_id' => $eventId,
            'event_type' => OfflineHubEvent::TYPE_CHECK_IN,
            'ops' => [[
                'op' => OfflineSyncService::OP_UPSERT,
                'table' => 'check_ins',
                'row' => array_merge([
                    'uuid' => $uuid,
                    'user_uuid' => $this->member->uuid,
                    'membership_uuid' => $this->membership->uuid,
                    'check_in_method' => 'pin',
                    'status' => 'success',
                    'is_valid' => true,
                    'validation_status' => 'valid',
                    'checked_in_at' => $at->toDateTimeString(),
                    'created_at' => $at->toDateTimeString(),
                    'updated_at' => $at->toDateTimeString(),
                ], $extra),
            ]],
        ]]);

        $this->assertSame(OfflineHubEvent::STATUS_APPLIED, $acks[$eventId]['status']);

        return $uuid;
    }

    private function assertLastVisit(Carbon $expected): void
    {
        foreach (['users' => $this->member->id, 'memberships' => $this->membership->id] as $table => $id) {
            $value = DB::table($table)->where('id', $id)->value('last_check_in_at');

            $this->assertNotNull($value, "{$table}.last_check_in_at was not set by the visit from the hub.");
            $this->assertSame($expected->toDateTimeString(), Carbon::parse($value)->toDateTimeString(), $table);
        }
    }
}
