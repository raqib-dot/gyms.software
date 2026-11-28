<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\ActivityHistoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A deleted member keeps their check-ins until the account is purged. The
 * check-in history must still say who was in the building on those dates.
 */
class ActivityHistoryDeletedMemberTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $owner;

    private User $member;

    private ActivityHistoryService $service;

    private string $timezone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create(['gym_id' => $this->gym->id]);
        $this->owner = User::factory()->gymOwner()->create(['gym_id' => $this->gym->id]);
        $this->member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'first_name' => 'Dana',
            'last_name' => 'Okafor',
            'email' => 'dana.okafor@example.test',
            'member_number' => 'DELHIST01',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member->id,
            'membership_plan_id' => $plan->id,
        ]);
        CheckIn::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member->id,
            'membership_id' => $membership->id,
            'status' => 'success',
            'is_guest' => false,
            'checked_in_at' => now()->subMinutes(5),
            'checked_out_at' => null,
        ]);

        // What deleting a member does: the memberships and the account are
        // soft-deleted and the check-ins stay.
        $membership->delete();
        $this->member->delete();

        $this->service = app(ActivityHistoryService::class);
        $this->timezone = (string) config('app.timezone');
    }

    #[Test]
    public function the_history_names_a_deleted_member_without_linking_to_their_profile(): void
    {
        $payload = $this->service->build($this->gym->id, $this->owner, $this->filters(), $this->timezone);

        $this->assertCount(1, $payload['records']);
        $shown = $payload['records'][0]['member'];
        $this->assertSame('Dana Okafor', $shown['name']);
        $this->assertSame('DELHIST01', $shown['number']);
        // The profile page and the photo both 404 for a deleted member.
        $this->assertNull($shown['profile_url']);
        $this->assertNull($shown['photo_url']);

        $this->assertSame(['Dana Okafor'], array_column($payload['filter_options']['members'], 'label'));

        $visitors = $payload['widgets']['repeat_visitors'];
        $this->assertCount(1, $visitors);
        $this->assertSame('Dana Okafor', $visitors[0]['name']);
        $this->assertNull($visitors[0]['profile_url']);
        $this->assertNull($visitors[0]['photo_url']);
    }

    #[Test]
    public function searching_the_history_finds_a_deleted_members_visits(): void
    {
        foreach (['Okafor', 'dana.okafor@', 'DELHIST01'] as $search) {
            $payload = $this->service->build(
                $this->gym->id,
                $this->owner,
                $this->filters(['search' => $search]),
                $this->timezone,
            );

            $this->assertCount(1, $payload['records'], "Searching for {$search} found no visit.");
        }
    }

    #[Test]
    public function the_export_names_a_deleted_member(): void
    {
        $rows = iterator_to_array($this->service->exportRows($this->gym->id, $this->filters(), $this->timezone), false);

        $this->assertCount(2, $rows);
        $this->assertSame('Dana Okafor', $rows[1][2]);
        $this->assertSame('DELHIST01', $rows[1][3]);
    }

    private function filters(array $extra = []): array
    {
        return $this->service->normaliseFilters(array_merge([
            'from' => now()->subDay()->toDateString(),
            'to' => now()->addDay()->toDateString(),
        ], $extra), $this->timezone);
    }
}
