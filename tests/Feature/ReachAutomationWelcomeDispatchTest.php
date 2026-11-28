<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Events\MembershipCreated;
use App\Jobs\SendReachAutomationEmailJob;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ReachAutomationWelcomeDispatchTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function welcome_new_member_automation_queues_send_job_on_membership_created_event(): void
    {
        Queue::fake();

        $package = GymPackage::query()->create([
            'code' => 'reach-automation',
            'name' => 'Reach Automation',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'reach_enabled' => true,
                'reach' => true,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'auto_renew' => false,
        ]);

        event(new MembershipCreated($membership));

        Queue::assertPushed(SendReachAutomationEmailJob::class, function (SendReachAutomationEmailJob $job) use ($gym, $membership) {
            return $job->gymId === $gym->id
                && $job->automationKey === 'welcome_new_member'
                && $job->membershipId === $membership->id;
        });
    }
}
