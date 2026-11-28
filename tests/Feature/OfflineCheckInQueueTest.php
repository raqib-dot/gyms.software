<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\OfflineHubEvent;
use App\Models\OfflineOutboxEntry;
use App\Models\User;
use App\Services\CheckInService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A visit the PC in the gym let through has to reach the cloud eventually.
 *
 * This is the join between the two halves: the ordinary check-in path, which
 * knows nothing about any of this, and the queue that carries the day back up.
 * It is wired so a cloud node runs exactly the same code and nothing happens,
 * because the alternative — asking "are we a hub?" at every write — is a check
 * that gets forgotten in one branch out of five and quietly loses a day.
 */
class OfflineCheckInQueueTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $member;

    private Membership $membership;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gym = Gym::factory()->create();
        $this->member = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'member',
            'pin_code' => '10001',
        ]);

        $this->membership = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member->id,
            'membership_plan_id' => MembershipPlan::factory()->create(['gym_id' => $this->gym->id])->id,
            'status' => 'active',
        ]);
    }

    #[Test]
    public function a_cloud_node_queues_nothing(): void
    {
        // Every install that exists today is this one. It must be untouched.
        $this->signIn();

        $this->assertSame(0, OfflineOutboxEntry::query()->count());
    }

    #[Test]
    public function a_hub_queues_the_visit_for_the_cloud(): void
    {
        $this->asHub();

        $checkIn = $this->signIn();

        $entry = OfflineOutboxEntry::query()->latest('id')->first();

        $this->assertNotNull($entry, 'The visit was let through but nothing was queued to tell the gym.');
        $this->assertSame(OfflineHubEvent::TYPE_CHECK_IN, $entry->event_type);
        $this->assertSame((int) $this->gym->id, (int) $entry->gym_id);
        $this->assertSame(OfflineOutboxEntry::STATUS_PENDING, $entry->status);

        // Tied to the member, so their registration lands before this does.
        $this->assertSame('user:'.$this->member->uuid, $entry->stream_key);

        $ops = collect($entry->payload);
        $visit = $ops->firstWhere('table', 'check_ins');

        $this->assertNotNull($visit);
        $this->assertSame($checkIn->uuid, $visit['row']['uuid']);

        // Our row id is ours. Sending it would be read as an instruction to
        // use it, and the cloud issues its own.
        $this->assertArrayNotHasKey('id', $visit['row']);

        // The member travels as a uuid, because a user_id means nothing at
        // the other end.
        $this->assertSame($this->member->uuid, $visit['row']['user_uuid']);
        $this->assertArrayNotHasKey('user_id', $visit['row']);
    }

    #[Test]
    public function the_visit_counter_goes_up_as_a_delta_not_a_total(): void
    {
        $this->asHub();
        $this->signIn();

        $ops = collect(OfflineOutboxEntry::query()->latest('id')->first()->payload);
        $counter = $ops->firstWhere('table', 'memberships');

        $this->assertNotNull($counter);
        $this->assertSame('adjust', $counter['op']);
        $this->assertSame('check_ins_this_period', $counter['column']);
        $this->assertSame(1, $counter['by']);

        // The front desk is moving this number too while the PC is offline.
        // Sending our copy of the total would throw their visits away.
        $this->assertSame($this->membership->uuid, $counter['uuid']);
    }

    #[Test]
    public function each_queued_item_gets_the_next_number(): void
    {
        $this->asHub();

        $this->signIn();
        // Anti-passback means the same member cannot simply sign in twice, so
        // the second visit is somebody else.
        $this->signIn($this->secondMember());

        $numbers = OfflineOutboxEntry::query()->orderBy('id')->pluck('sequence_no')->all();

        $this->assertSame([1, 2], array_map('intval', $numbers));
    }

    // ─────────────────────────────────────────────────────────────────────

    /** Pretend this process is the PC in the gym. */
    private function asHub(): void
    {
        config([
            'offline.role' => 'hub',
            'offline.hub.gym_id' => (int) $this->gym->id,
            'offline.hub.uuid' => 'hub-uuid',
            'offline.hub.token' => 'hub-token',
            'offline.hub.cloud_url' => 'https://example.test',
        ]);
    }

    private function signIn(?string $pin = null): CheckIn
    {
        return app(CheckInService::class)->checkInByPin(
            (int) $this->gym->id,
            $pin ?? '10001',
        );
    }

    private function secondMember(): string
    {
        $member = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'member',
            'pin_code' => '10002',
        ]);

        Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => MembershipPlan::factory()->create(['gym_id' => $this->gym->id])->id,
            'status' => 'active',
        ]);

        return (string) $member->pin_code;
    }
}
