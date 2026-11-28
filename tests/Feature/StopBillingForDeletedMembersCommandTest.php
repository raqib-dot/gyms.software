<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\GoCardlessBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * The repair for members deleted before deletes stopped their billing: their
 * Direct Debit kept collecting, and the browser API left their memberships
 * live for the nightly renewal job to charge.
 */
class StopBillingForDeletedMembersCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_only_lists_until_asked_to_apply(): void
    {
        [$member, $membership, $profile] = $this->deletedMemberStillBilled();

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldNotReceive('cancelSubscriptionForProfile');
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->artisan('members:stop-billing-for-deleted')
            ->expectsOutputToContain('Nothing was changed')
            ->assertSuccessful();

        $this->assertSame('active', $profile->fresh()->subscription_status);
        $this->assertNotSoftDeleted('memberships', ['id' => $membership->id]);
    }

    #[Test]
    public function apply_stops_the_subscription_and_removes_live_memberships_once(): void
    {
        [$member, $membership, $profile] = $this->deletedMemberStillBilled();

        // A member who was not deleted is left alone.
        $kept = User::factory()->create(['gym_id' => $member->gym_id, 'role' => 'member']);
        $keptProfile = MemberBillingProfile::query()->create([
            'gym_id' => $member->gym_id,
            'user_id' => $kept->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_mandate_id' => 'MD_KEPT',
            'provider_subscription_id' => 'SB_KEPT',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
        ]);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')
            ->once()
            ->andReturnUsing(function (Gym $gym, MemberBillingProfile $cancelled) use ($profile) {
                $this->assertSame($profile->id, $cancelled->id);
                $cancelled->forceFill(['subscription_status' => 'cancelled'])->save();
            });
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->artisan('members:stop-billing-for-deleted', ['--apply' => true])->assertSuccessful();

        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
        $this->assertSoftDeleted('memberships', ['id' => $membership->id]);
        $this->assertSame('active', $keptProfile->fresh()->subscription_status);

        // Running it again finds nothing and calls GoCardless no more.
        $this->artisan('members:stop-billing-for-deleted', ['--apply' => true])
            ->expectsOutputToContain('No deleted members are still being billed')
            ->assertSuccessful();
    }

    #[Test]
    public function a_failed_cancel_is_reported_and_the_membership_is_kept(): void
    {
        [, $membership, $profile] = $this->deletedMemberStillBilled();

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()->andThrow(new RuntimeException('down'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->artisan('members:stop-billing-for-deleted', ['--apply' => true])
            ->expectsOutputToContain('members:mark-billing-stopped')
            ->assertFailed();

        $this->assertSame('active', $profile->fresh()->subscription_status);
        $this->assertNotSoftDeleted('memberships', ['id' => $membership->id]);
    }

    #[Test]
    public function user_repairs_one_member_and_leaves_the_rest(): void
    {
        [$first, $firstMembership, $firstProfile] = $this->deletedMemberStillBilled();
        [, $otherMembership, $otherProfile] = $this->deletedMemberStillBilled();

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')
            ->once()
            ->andReturnUsing(function (Gym $gym, MemberBillingProfile $cancelled) use ($firstProfile) {
                $this->assertSame($firstProfile->id, $cancelled->id);
                $cancelled->forceFill(['subscription_status' => 'cancelled'])->save();
            });
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->artisan('members:stop-billing-for-deleted', ['--apply' => true, '--user' => $first->id])
            ->assertSuccessful();

        $this->assertSame('cancelled', $firstProfile->fresh()->subscription_status);
        $this->assertSoftDeleted('memberships', ['id' => $firstMembership->id]);
        $this->assertSame('active', $otherProfile->fresh()->subscription_status);
        $this->assertNotSoftDeleted('memberships', ['id' => $otherMembership->id]);
    }

    /**
     * @return array{0: User, 1: Membership, 2: MemberBillingProfile}
     */
    private function deletedMemberStillBilled(): array
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'is_active' => true]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
        ]);

        $profile = MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_mandate_id' => 'MD_OLD',
            'provider_subscription_id' => 'SB_OLD',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
        ]);

        // The old browser API delete: the member only.
        $member->delete();

        return [$member, $membership, $profile];
    }
}
