<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class MembershipBillingDateTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function monthly_cash_membership_uses_fixed_30_day_expiry_windows(): void
    {
        Event::fake([\App\Events\MembershipCreated::class]);

        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $plan = MembershipPlan::create([
            'gym_id' => $gym->id,
            'name' => 'Monthly',
            'price' => 50,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'has_class_access' => true,
            'is_active' => true,
            'is_visible' => true,
        ]);

        /** @var MembershipService $service */
        $service = app(MembershipService::class);

        // Jan 31st should clamp to Feb 28th (non-leap year)
        Carbon::setTestNow(Carbon::create(2026, 1, 31, 10, 0, 0));
        try {
            $membership = $service->createMembership($user, $plan, [
                'payment_method' => 'cash',
                'paid_via_pos' => true,
            ]);

            $this->assertFalse((bool) $membership->auto_renew);
            $this->assertSame('2026-03-02', $membership->end_date?->toDateString());

            // Renewing early should extend from the existing end_date.
            $renewed = $service->renewMembership($membership);
            $this->assertSame('2026-04-01', $renewed->end_date?->toDateString());
        } finally {
            Carbon::setTestNow();
        }

        // Monthly fixed-term windows are based on 30 days.
        Carbon::setTestNow(Carbon::create(2026, 3, 1, 10, 0, 0));
        try {
            $user2 = User::factory()->create([
                'gym_id' => $gym->id,
                'role' => 'member',
            ]);

            $membership2 = $service->createMembership($user2, $plan, [
                'payment_method' => 'cash',
                'paid_via_pos' => true,
            ]);

            $this->assertSame('2026-03-31', $membership2->end_date?->toDateString());
        } finally {
            Carbon::setTestNow();
        }
    }
}
