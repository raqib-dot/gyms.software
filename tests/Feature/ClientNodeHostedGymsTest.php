<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Jobs\ProcessBilling;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Services\MembershipRenewalChargeService;
use App\Services\ServerConnector;
use App\Services\StripeBillingConfigService;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A gym moved off a client node leaves a copy of its rows there, still
 * marked as hosted by that node: only the admin node's records change at the
 * move. The old node's nightly run went on charging those members through
 * the same card and Direct Debit accounts the new node charges, every period.
 * The admin node now answers each heartbeat with the gyms the node hosts,
 * and a client node only bills and emails those.
 */
class ClientNodeHostedGymsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function a_client_node_does_not_charge_members_of_a_gym_that_moved_away(): void
    {
        Carbon::setTestNow('2026-10-01 03:00:00');
        $thisNode = $this->joinAsClientNode();

        $stillHere = $this->gymOn($thisNode);
        // The copy a move left behind: marked as ours, but the admin node
        // no longer lists it for this node.
        $movedAway = $this->gymOn($thisNode);
        Gym::rememberHostedGymUuidsFromAdmin([$stillHere->uuid]);

        $stillHereMembership = $this->dueMembership($stillHere);
        $movedAwayMembership = $this->dueMembership($movedAway);

        $charged = $this->runNightlyBilling();

        $this->assertSame([$stillHereMembership->id], $charged);
        $this->assertNotContains($movedAwayMembership->id, $charged);
    }

    #[Test]
    public function a_client_node_charges_nobody_until_the_admin_node_has_listed_its_gyms(): void
    {
        Carbon::setTestNow('2026-10-01 03:00:00');
        $thisNode = $this->joinAsClientNode();

        $gym = $this->gymOn($thisNode);
        $this->dueMembership($gym);

        $this->assertNull(Gym::hostedGymUuidsFromAdmin());
        $this->assertSame([], $this->runNightlyBilling());
    }

    #[Test]
    public function nightly_billing_names_each_gym_on_this_node_that_it_skips(): void
    {
        Carbon::setTestNow('2026-10-01 03:00:00');
        $thisNode = $this->joinAsClientNode();

        $listed = $this->gymOn($thisNode);
        // Runs here, but the admin node's host record names another node. It
        // is still not charged here, and that must not pass without a word.
        $unlisted = $this->gymOn($thisNode);
        Gym::rememberHostedGymUuidsFromAdmin([$listed->uuid]);
        $unlistedMembership = $this->dueMembership($unlisted);

        $errors = $this->captureLoggedErrors();

        $this->assertNotContains($unlistedMembership->id, $this->runNightlyBilling());

        $this->assertSame(1, collect($errors())->where('gym_uuid', $unlisted->uuid)->where('reason', 'not_listed')->count());
        $this->assertSame(0, collect($errors())->where('gym_uuid', $listed->uuid)->count());
    }

    #[Test]
    public function the_heartbeat_reports_and_logs_gyms_this_node_holds_but_does_not_bill(): void
    {
        $thisNode = $this->joinAsClientNode();
        config(['cluster.node_role' => 'client']);
        $this->mock(StripeBillingConfigService::class, function ($mock): void {
            $mock->shouldReceive('resolveConfig')->andReturn(['secret' => 'sk_test_heartbeat']);
        });

        $listed = $this->gymOn($thisNode);
        $unlisted = $this->gymOn($thisNode);
        // Switched off: no node bills it, so it is not reported.
        Gym::factory()->create(['is_active' => false, 'server_node_id' => $thisNode->id]);

        $errors = $this->captureLoggedErrors();
        $sent = [];

        // No list from the admin node yet: nothing to check against, so no
        // report (nightly billing already says nobody is charged).
        $this->answerHeartbeatWith(['success' => true, 'hosted_gym_uuids' => [$listed->uuid]], $sent);
        $this->artisan('cluster:heartbeat')->assertSuccessful();
        $this->assertArrayNotHasKey('gyms_not_billed_here', $sent);

        // The answer listed only one of the two: the other is logged here...
        $this->assertSame(1, collect($errors())->where('gym_uuid', $unlisted->uuid)->count());

        // ...and reported on the next heartbeat.
        $this->answerHeartbeatWith(['success' => true, 'hosted_gym_uuids' => [$listed->uuid]], $sent);
        $this->artisan('cluster:heartbeat')->assertSuccessful();
        $this->assertSame([
            ['uuid' => $unlisted->uuid, 'name' => $unlisted->name, 'reason' => 'not_listed'],
        ], $sent['gyms_not_billed_here']);

        // Once an hour in this node's log, not every minute.
        $this->assertSame(1, collect($errors())->where('gym_uuid', $unlisted->uuid)->count());

        // Reporting it does not start billing it here.
        $this->assertSame([$listed->uuid], Gym::hostedGymUuidsFromAdmin());
        $this->assertSame(
            [$listed->uuid],
            Gym::query()->hostedOnThisNode()->pluck('uuid')->all()
        );
    }

    #[Test]
    public function the_heartbeat_keeps_the_admin_nodes_list_of_gyms_on_this_node(): void
    {
        $this->joinAsClientNode();
        config(['cluster.node_role' => 'client']);
        $this->mock(StripeBillingConfigService::class, function ($mock): void {
            $mock->shouldReceive('resolveConfig')->andReturn(['secret' => 'sk_test_heartbeat']);
        });

        $this->answerHeartbeatWith(['success' => true, 'hosted_gym_uuids' => ['gym-b', 'gym-a']]);
        $this->artisan('cluster:heartbeat')->assertSuccessful();
        $this->assertSame(['gym-a', 'gym-b'], Gym::hostedGymUuidsFromAdmin());

        // A gym moved away drops off the list.
        $this->answerHeartbeatWith(['success' => true, 'hosted_gym_uuids' => ['gym-a']]);
        $this->artisan('cluster:heartbeat')->assertSuccessful();
        $this->assertSame(['gym-a'], Gym::hostedGymUuidsFromAdmin());

        // An admin node that sends no list leaves the last one in place.
        $this->answerHeartbeatWith(['success' => true]);
        $this->artisan('cluster:heartbeat')->assertSuccessful();
        $this->assertSame(['gym-a'], Gym::hostedGymUuidsFromAdmin());

        // The last gym leaving empties it: this node then charges nobody.
        $this->answerHeartbeatWith(['success' => true, 'hosted_gym_uuids' => []]);
        $this->artisan('cluster:heartbeat')->assertSuccessful();
        $this->assertSame([], Gym::hostedGymUuidsFromAdmin());
    }

    #[Test]
    public function the_admin_node_answers_a_heartbeat_with_the_gyms_it_has_on_that_node(): void
    {
        config(['cluster.node_role' => 'admin']);
        $node = $this->node('Client node');
        $otherNode = $this->node('Other node');

        $onNode = Gym::factory()->create(['server_node_id' => $node->id]);
        Gym::factory()->create(['server_node_id' => $otherNode->id]);
        Gym::factory()->create(['server_node_id' => null]);
        // Moving to this node but not switched over yet: its old node still
        // serves and bills it.
        Gym::factory()->create(['server_node_id' => $otherNode->id, 'pending_server_node_id' => $node->id]);

        $this->app->instance('cluster_caller_node_id', $node->uuid);

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/heartbeat', ['stats' => ['version' => 3]])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('hosted_gym_uuids', [$onNode->uuid]);
    }

    private function joinAsClientNode(): ServerNode
    {
        $thisNode = $this->node('Client node');
        // How a joined client node knows itself: the runtime settings the
        // cluster sync writes, which win over config.
        Setting::set('cluster.runtime_role', 'client');
        Setting::set('cluster.node_uuid', $thisNode->uuid);

        return $thisNode;
    }

    private function node(string $name): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => 'https://' . Str::slug($name) . '-' . Str::lower(Str::random(6)) . '.example.test',
            'region' => 'test',
            'api_token_hash' => 'test-token-hash',
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
    }

    private function gymOn(ServerNode $node): Gym
    {
        return Gym::factory()->create([
            'is_active' => true,
            'timezone' => 'UTC',
            'server_node_id' => $node->id,
        ]);
    }

    private function dueMembership(Gym $gym): Membership
    {
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'price' => 30, 'billing_period' => 'monthly']);

        return Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'billing_state' => 'ok',
            'start_date' => '2026-09-01',
            'end_date' => null,
            'next_billing_date' => '2026-10-01',
        ]);
    }

    /**
     * @return list<int> the memberships the nightly run tried to charge
     */
    private function runNightlyBilling(): array
    {
        $charged = [];
        $charges = Mockery::mock(MembershipRenewalChargeService::class);
        $charges->shouldReceive('chargeDueMembership')->andReturnUsing(function (Membership $membership) use (&$charged): string {
            $charged[] = (int) $membership->id;

            return MembershipRenewalChargeService::OUTCOME_CHARGED;
        });

        (new ProcessBilling)->handle(null, $charges);

        return $charged;
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>|null  $sent  set to what the node posted
     */
    private function answerHeartbeatWith(array $body, ?array &$sent = null): void
    {
        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('postToAdmin')
            ->with('/api/internal/heartbeat', Mockery::type('array'))
            ->andReturnUsing(function (string $path, array $data) use ($body, &$sent): Response {
                $sent = $data;

                return new Response(new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode($body)));
            });

        $this->app->instance(ServerConnector::class, $connector);
    }

    /**
     * @return \Closure(): list<array<string, mixed>> the context of every error logged since
     */
    private function captureLoggedErrors(): \Closure
    {
        $errors = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$errors): void {
            if ($event->level === 'error') {
                $errors[] = $event->context + ['message' => $event->message];
            }
        });

        return function () use (&$errors): array {
            return $errors;
        };
    }
}
