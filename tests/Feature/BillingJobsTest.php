<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Jobs\ProcessBilling;
use App\Jobs\RetryFailedPayment;
use App\Models\User;
use App\Models\Gym;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BillingJobsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function process_billing_job_processes_due_memberships()
    {
        Queue::fake();

        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 29.99,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'next_billing_date' => now()->subDay(),
            'gocardless_mandate_id' => 'MD123',
            'gocardless_subscription_id' => 'SB123',
        ]);

        // The job asks GoCardless to collect against the mandate.
        $goCardless = \Mockery::mock(\App\Services\GoCardlessService::class);
        $goCardless->shouldReceive('createPaymentForMandate')
            ->once()
            ->andReturn((object) ['id' => 'PM_TEST_1']);
        $this->app->instance(\App\Services\GoCardlessService::class, $goCardless);

        // Run the job
        $job = new ProcessBilling();
        $job->handle($goCardless);

        // Check that payment was created
        $this->assertDatabaseHas('payments', [
            'membership_id' => $membership->id,
            'amount' => 29.99,
            'status' => 'pending',
            'payment_method' => 'direct_debit',
            'provider_payment_id' => 'PM_TEST_1',
        ]);

        // Check that next billing date was updated
        $membership->refresh();
        $this->assertNotNull($membership->next_billing_date);
        $this->assertNotNull($membership->last_billing_date);
    }

    #[Test]
    public function process_billing_skips_memberships_already_paid()
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'next_billing_date' => now()->subDay(),
            'gocardless_mandate_id' => 'MD123',
        ]);

        // Create existing payment for current period
        Payment::factory()->create([
            'membership_id' => $membership->id,
            'billing_period_start' => now()->subDay()->startOfDay(),
            'billing_period_end' => now()->subDay()->startOfDay()->addMonth()->subDay()->endOfDay(),
            'status' => 'succeeded',
        ]);

        $job = new ProcessBilling();
        $job->handle(app(\App\Services\GoCardlessService::class));

        // Should not create another payment
        $this->assertDatabaseCount('payments', 1);
    }

    #[Test]
    public function process_billing_marks_members_as_dormant()
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'last_check_in_at' => now()->subDays(40), // No check-in for 40 days
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $user->id,
            'status' => 'active',
            'start_date' => now()->subDays(50), // Started 50 days ago
        ]);

        $job = new ProcessBilling();
        $job->handle(app(\App\Services\GoCardlessService::class));

        $membership->refresh();
        $this->assertNotNull($membership->dormant_at);
        $this->assertEquals('No check-in for 36+ days', $membership->dormant_reason);
    }

    #[Test]
    public function process_billing_expires_old_passes()
    {
        $pass = \App\Models\Pass::factory()->create([
            'is_active' => true,
            'expires_at' => now()->subDay(),
        ]);

        $job = new ProcessBilling();
        $job->handle(app(\App\Services\GoCardlessService::class));

        $pass->refresh();
        $this->assertFalse($pass->is_active);
    }

    #[Test]
    public function process_billing_handles_payment_failures_gracefully()
    {
        Queue::fake();

        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'next_billing_date' => now()->subDay(),
            'gocardless_mandate_id' => null, // No mandate - will cause failure
        ]);

        $job = new ProcessBilling();
        $job->handle(app(\App\Services\GoCardlessService::class));

        // Nothing to charge: a failed row records the unpaid period ...
        $this->assertDatabaseHas('payments', [
            'membership_id' => $membership->id,
            'status' => 'failed',
            'failure_code' => \App\Services\MembershipBillingStateService::CODE_NO_PAYMENT_METHOD,
        ]);

        // ... the membership is unpaid but still active (billing state, not status).
        $membership->refresh();
        $this->assertEquals('active', $membership->status);
        $this->assertTrue($membership->isPastDue());
    }

    #[Test]
    public function process_billing_calculates_correct_billing_periods()
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'billing_period' => 'monthly',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'next_billing_date' => now()->startOfMonth(),
            'gocardless_mandate_id' => 'MD123',
        ]);

        $job = new ProcessBilling();
        $job->handle(app(\App\Services\GoCardlessService::class));

        $payment = Payment::latest()->first();
        $this->assertEquals(now()->startOfMonth(), $payment->billing_period_start);
        $this->assertEquals(now()->endOfMonth(), $payment->billing_period_end);
    }

    #[Test]
    public function process_billing_skips_local_collection_when_gocardless_subscription_is_active()
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 44.99,
            'billing_period' => 'monthly',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'payment_method' => 'direct_debit',
            'next_billing_date' => now()->subDay()->toDateString(),
            'gocardless_mandate_id' => null,
            'gocardless_subscription_id' => null,
        ]);

        MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_PROFILE_1',
            'provider_mandate_id' => 'MD_PROFILE_1',
            'provider_subscription_id' => 'SB_PROFILE_1',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
            'next_billing_date' => now()->subDay()->toDateString(),
        ]);

        $job = new ProcessBilling();
        $job->handle();

        $this->assertDatabaseMissing('payments', [
            'membership_id' => $membership->id,
            'payment_provider' => 'gocardless',
            'provider_mandate_id' => 'MD_PROFILE_1',
        ]);

        $this->assertSame(now()->subDay()->toDateString(), $membership->fresh()->next_billing_date?->toDateString());
        $this->assertSame('MD_PROFILE_1', $membership->fresh()->gocardless_mandate_id);
        $this->assertSame('SB_PROFILE_1', $membership->fresh()->gocardless_subscription_id);
    }

    #[Test]
    public function retry_failed_payment_marks_billing_profile_action_required_when_mandate_is_missing()
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 29.99,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'payment_method' => 'direct_debit',
            'gocardless_mandate_id' => null,
        ]);

        MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_PROFILE_2',
            'provider_mandate_id' => null,
            'provider_subscription_id' => 'SB_PROFILE_2',
            'mandate_status' => 'pending_submission',
            'subscription_status' => 'active',
            'action_required' => false,
            'action_reason' => null,
        ]);

        $job = new RetryFailedPayment($membership->id, 1);
        $job->handle(app(\App\Services\GoCardlessService::class));

        $this->assertDatabaseHas('member_billing_profiles', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'action_required' => true,
            'action_reason' => 'mandate_missing',
        ]);
    }
}
