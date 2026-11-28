<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsMembersPayload;
use Tests\TestCase;

/**
 * The dashboard's member tiles link to the members list. The list filters on
 * `status`, so a link carrying any other key opens every member, and the
 * "expiring" number has to count the same memberships the list then shows.
 */
class DashboardMemberLinksTest extends TestCase
{
    use RefreshDatabase, ReadsMembersPayload;

    private Gym $gym;

    private User $owner;

    private MembershipPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-09-26 09:00:00'));

        // A gym on a live package, so the dashboard renders rather than the
        // "no active paid plan" notice.
        $package = GymPackage::query()->create([
            'code' => 'dashboard-member-links-'.strtolower(Str::random(8)),
            'name' => 'Dashboard Member Links Package',
            'description' => 'Dashboard Member Links Package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->subscribed()->create([
            'timezone' => 'UTC',
            'gym_package_id' => $package->id,
        ]);
        $this->owner = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_GYM_OWNER,
            'approved_at' => now(),
            'is_active' => true,
        ]);
        $this->plan = MembershipPlan::factory()->create(['gym_id' => $this->gym->id, 'is_active' => true]);

        // Ends in three days and will not rebill: the one that is expiring.
        $this->member('Ada', 'Lovelace', [
            'auto_renew' => false,
            'next_billing_date' => null,
            'end_date' => now()->addDays(3)->toDateString(),
        ]);
        // Same end date, but it rebills that day, so it is not running out.
        $this->member('Radia', 'Perlman', [
            'auto_renew' => true,
            'next_billing_date' => now()->addDays(3)->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
        ]);
        // Months left.
        $this->member('Grace', 'Hopper', [
            'auto_renew' => false,
            'next_billing_date' => null,
            'end_date' => now()->addMonths(6)->toDateString(),
        ]);
        // No longer a member at all.
        $this->member('Alan', 'Turing', [
            'status' => Membership::STATUS_CANCELLED,
            'auto_renew' => false,
            'next_billing_date' => null,
            'end_date' => now()->subMonth()->toDateString(),
        ]);
    }

    #[Test]
    public function the_expiring_links_open_the_members_the_dashboard_counted(): void
    {
        $payload = $this->dashboardPayload($this->actingAs($this->owner)->get('/dashboard'));

        $pulse = $this->item($payload['pulse'], 'expiring_memberships');
        $attention = $this->item($payload['attention'], 'expiring_memberships');

        $this->assertSame(1, $pulse['count']);
        $this->assertSame(1, $attention['count']);
        $this->assertSame($pulse['url'], $attention['url']);

        $members = $this->membersPayload($this->actingAs($this->owner)->get($pulse['url'])->assertOk());

        $this->assertSame('expiring', $members['filters']['status']);
        $this->assertSame(['Ada Lovelace'], array_column($members['members'], 'name'));
    }

    #[Test]
    public function the_active_members_tile_opens_the_list_filtered_to_active_members(): void
    {
        $payload = $this->dashboardPayload($this->actingAs($this->owner)->get('/dashboard'));

        $members = $this->membersPayload(
            $this->actingAs($this->owner)->get($payload['routes']['activeMembers'])->assertOk()
        );

        $this->assertSame('active', $members['filters']['status']);

        $names = array_column($members['members'], 'name');
        $this->assertContains('Grace Hopper', $names);
        $this->assertNotContains('Alan Turing', $names);
    }

    private function member(string $first, string $last, array $membership): User
    {
        $member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'first_name' => $first,
            'last_name' => $last,
        ]);

        Membership::factory()->create(array_merge([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $this->plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subMonths(2)->toDateString(),
        ], $membership));

        return $member;
    }

    /**
     * @return array<string, mixed>
     */
    private function dashboardPayload(TestResponse $response): array
    {
        $response->assertOk();

        $matched = preg_match(
            '/<script[^>]*id="modern-dashboard-data"[^>]*>(.*?)<\/script>/s',
            (string) $response->getContent(),
            $matches
        );
        $this->assertSame(1, $matched, 'The dashboard did not render its payload.');

        $payload = json_decode(trim($matches[1]), true);
        $this->assertIsArray($payload);

        return $payload;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function item(array $items, string $key): array
    {
        foreach ($items as $item) {
            if (($item['key'] ?? null) === $key) {
                return $item;
            }
        }

        $this->fail("No dashboard item with key {$key}.");
    }
}
