<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\OfflineHub;
use App\Models\User;
use App\Services\Offline\OfflineHubActivationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A hub is a PC in a gym. Its pushes used to be matched on uuid alone, so one
 * with a valid token could rewrite rows in any gym, set a password, or make
 * its own owner a software admin. It may now change only its own gym's rows,
 * only member accounts, and never the columns the mirror withholds from it.
 */
class OfflineHubPushBoundariesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_hub_cannot_rewrite_a_member_of_another_gym(): void
    {
        $gymA = Gym::factory()->create();
        $gymB = Gym::factory()->create();
        $victim = User::factory()->create(['gym_id' => $gymB->id, 'role' => 'member', 'first_name' => 'Original']);
        ['hub' => $hub, 'token' => $token] = $this->activate($gymA);

        $this->pushUser($hub, $token, ['uuid' => $victim->uuid, 'first_name' => 'Hijacked']);

        $victim->refresh();
        $this->assertSame($gymB->id, (int) $victim->gym_id);
        $this->assertSame('Original', $victim->first_name);
    }

    #[Test]
    public function a_hub_cannot_promote_anyone_or_touch_a_staff_account(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner', 'first_name' => 'Owner']);
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        ['hub' => $hub, 'token' => $token] = $this->activate($gym);

        $this->pushUser($hub, $token, ['uuid' => $owner->uuid, 'role' => 'software_admin', 'first_name' => 'Changed']);
        $this->pushUser($hub, $token, ['uuid' => $member->uuid, 'role' => 'software_admin']);

        $this->assertSame('gym_owner', $owner->fresh()->role);
        $this->assertSame('Owner', $owner->fresh()->first_name);
        $this->assertSame('member', $member->fresh()->role);
    }

    #[Test]
    public function a_hub_cannot_set_a_members_password(): void
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'password' => Hash::make('RealPassword-1'),
        ]);
        ['hub' => $hub, 'token' => $token] = $this->activate($gym);

        $this->pushUser($hub, $token, ['uuid' => $member->uuid, 'password' => Hash::make('Attacker-1'), 'first_name' => 'Renamed']);

        $fresh = $member->fresh();
        $this->assertTrue(Hash::check('RealPassword-1', (string) $fresh->password));
        $this->assertSame('Renamed', $fresh->first_name);
    }

    #[Test]
    public function a_hub_still_updates_its_own_members(): void
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member', 'first_name' => 'Before']);
        ['hub' => $hub, 'token' => $token] = $this->activate($gym);

        $response = $this->pushUser($hub, $token, ['uuid' => $member->uuid, 'first_name' => 'After']);

        $response->assertOk();
        $this->assertSame('After', $member->fresh()->first_name);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function pushUser(OfflineHub $hub, string $token, array $row): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders([
            'X-Offline-Hub' => $hub->uuid,
            'X-Offline-Token' => $token,
        ])->postJson('/api/offline/sync/push', [
            'pending' => 0,
            'events' => [[
                'event_id' => (string) Str::uuid(),
                'event_type' => 'member.updated',
                'sequence_no' => 1,
                'ops' => [[
                    'op' => 'upsert',
                    'table' => 'users',
                    'row' => $row,
                ]],
            ]],
        ]);
    }

    /** @return array{hub: OfflineHub, token: string} */
    private function activate(Gym $gym): array
    {
        $code = app(OfflineHubActivationService::class)->issueCode($gym);
        $result = app(OfflineHubActivationService::class)->redeem($code['code']);

        return ['hub' => $result['hub'], 'token' => $result['token']];
    }
}
