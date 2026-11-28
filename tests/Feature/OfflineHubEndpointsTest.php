<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\OfflineHub;
use App\Models\User;
use App\Services\Offline\OfflineHubActivationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The four calls a gym's PC makes, over HTTP, as it will in a gym.
 *
 * The one that matters most is the one that is not here by accident: there is
 * no way to reach any of this without a token, and no way to reach another
 * gym's members with the wrong one. A hub token is a copy of a gym's entire
 * membership list if it leaks, so the gym comes off the hub row and never off
 * the request.
 */
class OfflineHubEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gym = Gym::factory()->create();
    }

    #[Test]
    public function a_code_from_the_gym_turns_a_pc_into_a_hub(): void
    {
        $code = app(OfflineHubActivationService::class)->issueCode($this->gym, 'Front desk PC');

        $response = $this->postJson('/api/offline/hubs/activate', [
            'code' => $code['code'],
            'lan_url' => 'http://192.168.1.50',
        ]);

        $response->assertOk()
            ->assertJsonStructure(['hub_uuid', 'token', 'gym_id', 'gym_name']);

        $this->assertSame((int) $this->gym->id, $response->json('gym_id'));

        $hub = OfflineHub::query()->withoutGlobalScopes()->firstWhere('uuid', $response->json('hub_uuid'));

        $this->assertNotNull($hub);

        // Stored hashed. The plaintext was said once, in that reply.
        $this->assertNotSame($response->json('token'), $hub->token_hash);
    }

    #[Test]
    public function a_code_only_works_once(): void
    {
        $code = app(OfflineHubActivationService::class)->issueCode($this->gym);

        $this->postJson('/api/offline/hubs/activate', ['code' => $code['code']])->assertOk();

        // Somebody who overheard the code read out cannot follow it in.
        $this->postJson('/api/offline/hubs/activate', ['code' => $code['code']])->assertStatus(422);
    }

    #[Test]
    public function nothing_is_reachable_without_a_token(): void
    {
        $this->getJson('/api/offline/sync/pull?table=users')->assertStatus(401);
        $this->postJson('/api/offline/sync/push', ['events' => []])->assertStatus(401);
        $this->postJson('/api/offline/hubs/heartbeat')->assertStatus(401);
    }

    #[Test]
    public function a_wrong_token_is_refused(): void
    {
        ['hub' => $hub] = $this->activate();

        $this->withHeaders([
            'X-Offline-Hub' => $hub->uuid,
            'X-Offline-Token' => 'not-the-token',
        ])->getJson('/api/offline/sync/pull?table=users')->assertStatus(401);
    }

    #[Test]
    public function a_revoked_pc_stops_working_immediately(): void
    {
        ['hub' => $hub, 'token' => $token] = $this->activate();

        app(OfflineHubActivationService::class)->revoke($hub);

        // The point of revoking a stolen PC is that it stops this afternoon,
        // not at its next activation.
        $this->hubHeaders($hub, $token)
            ->getJson('/api/offline/sync/pull?table=users')
            ->assertStatus(401);
    }

    #[Test]
    public function a_hub_only_ever_sees_its_own_gyms_members(): void
    {
        ['hub' => $hub, 'token' => $token] = $this->activate();

        $ours = User::factory()->create(['gym_id' => $this->gym->id]);
        $theirs = User::factory()->create(['gym_id' => Gym::factory()->create()->id]);

        DB::table('users')->update(['updated_at' => now()->subMinutes(5)]);

        $uuids = collect(
            $this->hubHeaders($hub, $token)
                ->getJson('/api/offline/sync/pull?table=users&limit=500')
                ->assertOk()
                ->json('rows')
        )->pluck('uuid')->all();

        $this->assertContains($ours->uuid, $uuids);
        $this->assertNotContains($theirs->uuid, $uuids);
    }

    #[Test]
    public function it_will_not_read_a_table_that_is_not_part_of_the_mirror(): void
    {
        ['hub' => $hub, 'token' => $token] = $this->activate();

        // Without this the endpoint would read any table in the database to
        // anybody holding a hub token.
        $this->hubHeaders($hub, $token)
            ->getJson('/api/offline/sync/pull?table=offline_hubs')
            ->assertStatus(422);
    }

    #[Test]
    public function a_pushed_event_comes_back_acked(): void
    {
        ['hub' => $hub, 'token' => $token] = $this->activate();
        $eventId = (string) Str::uuid();

        $response = $this->hubHeaders($hub, $token)->postJson('/api/offline/sync/push', [
            'pending' => 3,
            'events' => [[
                'event_id' => $eventId,
                'event_type' => 'check_in.recorded',
                'sequence_no' => 1,
                'ops' => [],
            ]],
        ]);

        $response->assertOk();
        $this->assertSame('applied', $response->json("acks.{$eventId}.status"));

        // The gym's page needs to know how much is still on the PC.
        $this->assertSame(3, (int) $hub->fresh()->pending_events);
    }

    #[Test]
    public function a_heartbeat_records_that_we_heard_from_it(): void
    {
        ['hub' => $hub, 'token' => $token] = $this->activate();

        $this->hubHeaders($hub, $token)->postJson('/api/offline/hubs/heartbeat', [
            'pending' => 0,
            'lan_url' => 'http://192.168.1.50',
        ])->assertOk();

        $fresh = $hub->fresh();

        $this->assertNotNull($fresh->last_seen_at);
        $this->assertSame('connected', $fresh->connectionState());
    }

    // ─────────────────────────────────────────────────────────────────────

    /** @return array{hub: OfflineHub, token: string} */
    private function activate(): array
    {
        $code = app(OfflineHubActivationService::class)->issueCode($this->gym);
        $result = app(OfflineHubActivationService::class)->redeem($code['code']);

        return ['hub' => $result['hub'], 'token' => $result['token']];
    }

    private function hubHeaders(OfflineHub $hub, string $token): self
    {
        return $this->withHeaders([
            'X-Offline-Hub' => $hub->uuid,
            'X-Offline-Token' => $token,
        ]);
    }
}
