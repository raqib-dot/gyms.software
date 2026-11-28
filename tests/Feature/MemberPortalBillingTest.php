<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\MemberBillingPayload;
use App\Support\MemberPortal\MemberPortalViewModelBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MemberPortalBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
    }

    public function test_billing_payload_covers_stats_history_and_receipts(): void
    {
        $gym = $this->createGym();
        $member = $this->createMember($gym);
        $membership = $this->createActiveMembership($gym, $member, nextBillingDays: 10);

        Payment::factory()->forMembership($membership)->succeeded()->create([
            'amount' => 49,
            'processed_at' => now()->subDays(3),
        ]);
        Payment::factory()->forMembership($membership)->succeeded()->create([
            'amount' => 49,
            'processed_at' => now()->subMonth(),
        ]);
        Payment::factory()->forMembership($membership)->pending()->create([
            'amount' => 15,
            'scheduled_date' => now()->addDays(10)->toDateString(),
        ]);

        $response = $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/billing')
            ->assertOk()
            ->assertSee('id="member-billing-root"', false);

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-billing-props');

        $stats = collect($payload['stats'])->keyBy('key');
        $this->assertSame('Iron Performance', $stats['plan']['value']);
        $this->assertSame('£15.00', $stats['balance']['value']);
        $this->assertSame('Active', $stats['status']['value']);
        $this->assertNotSame('Not scheduled', $stats['next']['value']);

        $this->assertSame('ok', $payload['last_payment']['tone']);
        $this->assertSame('£49.00', $payload['last_payment']['amount']);

        $this->assertCount(3, $payload['history']['items']);
        $this->assertCount(3, $payload['payments']['rows']);

        $rows = collect($payload['payments']['rows']);
        $succeededRow = $rows->first(fn (array $row) => $row['status']['label'] === 'Paid');
        $pendingRow = $rows->first(fn (array $row) => $row['status']['label'] === 'Pending');
        $this->assertNotNull($succeededRow['receipt_url']);
        $this->assertNull($pendingRow['receipt_url']);

        $this->assertSame('Iron Performance', $payload['membership']['plan_name']);
        $this->assertTrue($payload['membership']['status']['ok']);
    }

    public function test_billing_data_endpoint_paginates_payments(): void
    {
        $gym = $this->createGym();
        $member = $this->createMember($gym);
        $membership = $this->createActiveMembership($gym, $member);

        Payment::factory()->count(12)->forMembership($membership)->succeeded()->create([
            'amount' => 20,
        ]);

        $firstPage = $this->actingAs($member)
            ->getJson('https://flexfitness.gyms.software/member/billing/data')
            ->assertOk()
            ->json();

        $this->assertCount(MemberBillingPayload::PER_PAGE, $firstPage['rows']);
        $this->assertSame(1, $firstPage['page']);
        $this->assertSame(2, $firstPage['last_page']);
        $this->assertSame(12, $firstPage['total']);

        $secondPage = $this->actingAs($member)
            ->getJson('https://flexfitness.gyms.software/member/billing/data?page=2')
            ->assertOk()
            ->json();

        $this->assertCount(2, $secondPage['rows']);
        $this->assertSame(2, $secondPage['page']);
    }

    public function test_receipt_is_scoped_to_the_members_own_payments(): void
    {
        $gym = $this->createGym();
        $member = $this->createMember($gym);
        $membership = $this->createActiveMembership($gym, $member);

        $payment = Payment::factory()->forMembership($membership)->succeeded()->create([
            'amount' => 49,
        ]);

        $this->actingAs($member)
            ->get("https://flexfitness.gyms.software/member/billing/payments/{$payment->id}/receipt")
            ->assertOk()
            ->assertSee('Flex Fitness')
            ->assertSee('£49.00');

        $otherMember = $this->createMember($gym);
        $this->createActiveMembership($gym, $otherMember);

        $this->actingAs($otherMember)
            ->get("https://flexfitness.gyms.software/member/billing/payments/{$payment->id}/receipt")
            ->assertNotFound();
    }

    public function test_a_paid_up_pay_at_gym_member_is_not_told_they_are_overdue(): void
    {
        $gym = $this->createGym();
        $member = $this->createMember($gym);
        // Joined ten weeks ago and has paid at the till twice since: the end
        // date moved on each time, the next billing date never did.
        $membership = $this->createActiveMembership($gym, $member);
        $membership->forceFill([
            'auto_renew' => false,
            'payment_method' => 'cash',
            'start_date' => now()->subWeeks(10)->toDateString(),
            'next_billing_date' => now()->subWeeks(6)->toDateString(),
            'end_date' => now()->addDays(17)->toDateString(),
        ])->save();

        $paidUpTo = now()->addDays(17)->translatedFormat('j M Y');

        $response = $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/billing')
            ->assertOk();

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-billing-props');

        $stats = collect($payload['stats'])->keyBy('key');
        $this->assertSame($paidUpTo, $stats['next']['value']);
        $this->assertNotSame('Overdue', $stats['next']['sub']);
        $this->assertSame('Active', $stats['status']['value']);
        $this->assertNull($payload['payment_method']['alert']);
        $this->assertSame($paidUpTo, collect($payload['membership']['rows'])->keyBy('key')['renewal']['value']);
        $this->assertContains('Paid up to ' . $paidUpTo . '.', $payload['renewal']['summary']);

        $dashboard = app(MemberPortalViewModelBuilder::class)->dashboard($member->fresh());
        $this->assertSame(
            now()->addDays(17)->toDateString(),
            $dashboard['membership']['next_billing_date']?->toDateString(),
        );
    }

    public function test_a_pay_at_gym_member_past_their_end_date_is_still_shown_as_overdue(): void
    {
        $gym = $this->createGym();
        $member = $this->createMember($gym);
        $membership = $this->createActiveMembership($gym, $member);
        $membership->forceFill([
            'auto_renew' => false,
            'payment_method' => 'cash',
            'start_date' => now()->subWeeks(10)->toDateString(),
            'next_billing_date' => now()->subWeeks(6)->toDateString(),
            'end_date' => now()->subDays(3)->toDateString(),
        ])->save();

        $response = $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/billing')
            ->assertOk();

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-billing-props');

        $stats = collect($payload['stats'])->keyBy('key');
        $this->assertSame(now()->subDays(3)->translatedFormat('j M Y'), $stats['next']['value']);
        $this->assertSame('Overdue', $stats['next']['sub']);
    }

    public function test_a_member_cancelled_at_the_end_of_their_period_is_not_told_a_payment_is_coming(): void
    {
        $gym = $this->createGym();
        $member = $this->createMember($gym);
        // What MembershipService::cancelMembership leaves behind: still
        // active until the last paid day, with nothing more to collect.
        $membership = $this->createActiveMembership($gym, $member);
        $membership->forceFill([
            'auto_renew' => false,
            'next_billing_date' => null,
            'end_date' => now()->addDays(12)->toDateString(),
            'cancellation_requested_at' => now()->subDay(),
            'cancelled_at' => now()->addDays(12),
        ])->save();

        $lastDay = now()->addDays(12);

        $response = $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/billing')
            ->assertOk();

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-billing-props');

        $stats = collect($payload['stats'])->keyBy('key');
        $this->assertSame('Not scheduled', $stats['next']['value']);
        $this->assertNull($stats['next']['sub']);
        $this->assertSame('Active', $stats['status']['value']);
        $this->assertNull($payload['payment_method']['alert']);
        $this->assertSame(
            'not scheduled yet',
            collect($payload['membership']['rows'])->keyBy('key')['renewal']['value'],
        );

        $dashboardResponse = $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/dashboard')
            ->assertOk();

        $dashboard = $this->decodeJsonIslandProps($dashboardResponse->getContent(), 'member-dashboard-props');

        $this->assertSame(
            'Your membership is live. Next billing date: not scheduled yet.',
            $dashboard['membership']['copy'],
        );
        $this->assertStringNotContainsString($lastDay->translatedFormat('j M Y'), $dashboard['membership']['copy']);
    }

    #[DataProvider('endedMembershipStatuses')]
    public function test_an_ended_membership_is_not_shown_as_overdue(string $status): void
    {
        $gym = $this->createGym();
        $member = $this->createMember($gym);
        // A cancellation after its last day, or a contract that ran out:
        // both end with no billing date and renewal switched off.
        $membership = $this->createActiveMembership($gym, $member);
        $membership->forceFill([
            'status' => $status,
            'auto_renew' => false,
            'next_billing_date' => null,
            'end_date' => now()->subDays(9)->toDateString(),
        ])->save();

        $response = $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/billing')
            ->assertOk();

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-billing-props');

        $stats = collect($payload['stats'])->keyBy('key');
        $this->assertSame('Not scheduled', $stats['next']['value']);
        $this->assertNotSame('Overdue', $stats['next']['sub']);
        $this->assertNotSame('Needs attention', $stats['status']['value']);
        $this->assertSame('Inactive', $stats['status']['value']);
        $this->assertNull($payload['payment_method']['alert']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function endedMembershipStatuses(): array
    {
        return [
            'cancelled' => [Membership::STATUS_CANCELLED],
            'expired' => [Membership::STATUS_EXPIRED],
        ];
    }

    private function createGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(fake()->unique()->bothify('????##')),
            'name' => 'Member Portal Package',
            'description' => 'Test package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => ['classes_enabled' => false],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => true,
        ]);
    }

    private function createMember(Gym $gym): User
    {
        return User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
    }

    private function createActiveMembership(Gym $gym, User $member, int $nextBillingDays = 30): Membership
    {
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Iron Performance',
            'price' => 49,
        ]);

        return Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'next_billing_date' => now()->addDays($nextBillingDays)->toDateString(),
        ]);
    }

    private function decodeJsonIslandProps(string $html, string $scriptId): array
    {
        $pattern = '/<script[^>]*\bid="' . preg_quote($scriptId, '/') . '"[^>]*>(.*?)<\/script>/s';

        $this->assertMatchesRegularExpression(
            $pattern,
            $html,
            "JSON island script tag #{$scriptId} not found in response."
        );

        preg_match($pattern, $html, $matches);

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
