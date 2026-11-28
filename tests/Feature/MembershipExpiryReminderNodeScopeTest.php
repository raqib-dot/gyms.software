<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\MembershipExpiringSoon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A gym moved to a dedicated node leaves a frozen copy of its rows on the
 * admin node. The admin node must not email that copy's members, or they get
 * two reminders, the second one from stale data.
 */
class MembershipExpiryReminderNodeScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function the_admin_node_does_not_remind_members_of_a_gym_hosted_elsewhere(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-10-01 09:00:00');
        config(['cluster.node_role' => 'admin']);

        $dedicated = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Dedicated Node',
            'url' => 'https://node-2.example.test',
            'region' => 'test',
            'api_token_hash' => 'test-token-hash',
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $hostedHere = Gym::factory()->create(['server_node_id' => null]);
        $movedAway = Gym::factory()->create(['server_node_id' => $dedicated->id]);

        $localMember = $this->expiringMember($hostedHere);
        $movedMember = $this->expiringMember($movedAway);

        $this->artisan('memberships:send-expiry-reminders', ['--days' => 7])->assertSuccessful();

        Notification::assertSentToTimes($localMember, MembershipExpiringSoon::class, 1);
        Notification::assertNotSentTo($movedMember, MembershipExpiringSoon::class);
    }

    #[Test]
    public function a_client_node_reminds_members_of_the_gyms_it_hosts(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-10-01 09:00:00');

        $thisNode = $this->node('Client Node', 'https://node-3.example.test');
        $otherNode = $this->node('Other Node', 'https://node-4.example.test');
        // How a joined client node knows itself: the runtime settings the
        // cluster sync writes, which win over config.
        Setting::set('cluster.runtime_role', 'client');
        Setting::set('cluster.node_uuid', $thisNode->uuid);

        $hostedHere = Gym::factory()->create(['server_node_id' => $thisNode->id]);
        $hostedElsewhere = Gym::factory()->create(['server_node_id' => $otherNode->id]);
        // A client node never owns the admin node's gyms.
        $onAdminNode = Gym::factory()->create(['server_node_id' => null]);
        // Moved off this node: its rows here still point at this node, but
        // the admin node no longer lists it for this node.
        $movedAway = Gym::factory()->create(['server_node_id' => $thisNode->id]);
        // What the admin node answered the last heartbeat with.
        Gym::rememberHostedGymUuidsFromAdmin([$hostedHere->uuid]);

        $localMember = $this->expiringMember($hostedHere);
        $elsewhereMember = $this->expiringMember($hostedElsewhere);
        $adminMember = $this->expiringMember($onAdminNode);
        $movedAwayMember = $this->expiringMember($movedAway);

        $this->artisan('memberships:send-expiry-reminders', ['--days' => 7])->assertSuccessful();

        Notification::assertSentToTimes($localMember, MembershipExpiringSoon::class, 1);
        Notification::assertNotSentTo($elsewhereMember, MembershipExpiringSoon::class);
        Notification::assertNotSentTo($adminMember, MembershipExpiringSoon::class);
        Notification::assertNotSentTo($movedAwayMember, MembershipExpiringSoon::class);
    }

    private function node(string $name, string $url): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => $url,
            'region' => 'test',
            'api_token_hash' => 'test-token-hash',
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
    }

    private function expiringMember(Gym $gym): User
    {
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'end_date' => '2026-10-05',
            'expiry_reminder_sent_at' => null,
        ]);

        return $member;
    }
}
