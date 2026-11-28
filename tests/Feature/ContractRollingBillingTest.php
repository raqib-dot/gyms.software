<?php

namespace Tests\Feature;

use App\Exceptions\CheckInException;
use App\Jobs\ProcessBilling;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\AddPaymentMethodNotification;
use App\Notifications\ContractFinishedNotification;
use App\Notifications\MembershipPaymentFailedNotification;
use App\Notifications\PaymentFailedNotification;
use App\Notifications\UnpaidContractReminderNotification;
use App\Notifications\UnpaidMemberAtDoorNotification;
use App\Services\CheckInService;
use App\Services\GoCardlessBillingService;
use App\Services\MembershipBillingStateService;
use App\Services\MembershipRenewalPreferenceService;
use App\Services\StripeMemberBillingService;
use GoCardlessPro\Core\Exception\InvalidStateException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Contract and rolling plans: what the nightly job charges, what a failed
 * payment does at the door and by email, and how a member's own renewal
 * choice is applied.
 */
class ContractRollingBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
        ]);
    }

    // -----------------------------------------------------------------
    // Plan settings
    // -----------------------------------------------------------------

    #[Test]
    public function a_contract_plan_is_always_collected_automatically_and_a_rolling_plan_follows_its_collection_rule(): void
    {
        $gym = $this->gym();

        $contract = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
            'contract_end_behaviour' => 'end',
            'auto_renew' => false,
        ]);

        $this->assertTrue($contract->forcesAutomaticRenewal());
        $this->assertTrue($contract->endsAfterContract());
        $this->assertTrue($contract->defaultAutoRenewForNewMembership());
        $this->assertFalse($contract->memberChoosesRenewal());

        $atGym = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'commitment_type' => 'rolling',
            'renewal_collection' => 'at_gym',
            'auto_renew' => true,
        ]);

        $this->assertTrue($atGym->forcesPayAtGym());
        $this->assertFalse($atGym->defaultAutoRenewForNewMembership());

        $choice = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'commitment_type' => 'rolling',
            'renewal_collection' => 'member_choice',
            'auto_renew' => false,
        ]);

        $this->assertTrue($choice->memberChoosesRenewal());
        $this->assertFalse($choice->defaultAutoRenewForNewMembership());
    }

    #[Test]
    public function the_plan_endpoints_save_the_contract_end_and_collection_settings(): void
    {
        $gym = $this->gym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->withoutMiddleware([\App\Http\Middleware\EnsureGymHasCurrentPlan::class]);

        // Contracts are charged by card or Direct Debit: the gym needs a provider.
        \App\Models\GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'live',
            'status' => 'connected',
            'provider_account_id' => 'acc_contract',
            'provider_organisation_id' => 'org_contract',
            'provider_creditor_id' => 'cr_contract',
            'access_token' => 'token_contract',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
        ]);

        $response = $this->actingAs($owner)->postJson(route('memberships.plans.store'), [
            'name' => '12 month contract',
            'price' => 39.99,
            'billing_period' => 'monthly',
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
            'contract_end_behaviour' => 'end',
            'auto_renew' => false,
            'is_active' => true,
            'is_visible' => true,
        ]);

        $response->assertSuccessful();

        $plan = MembershipPlan::query()->where('name', '12 month contract')->firstOrFail();
        $this->assertSame('end', $plan->contract_end_behaviour);
        $this->assertSame('automatic', $plan->renewal_collection);
        $this->assertTrue((bool) $plan->auto_renew, 'A contract always renews by itself.');

        $this->actingAs($owner)->putJson(route('memberships.plans.update', $plan), [
            'name' => 'Monthly',
            'price' => 29.99,
            'billing_period' => 'monthly',
            'commitment_type' => 'rolling',
            'renewal_collection' => 'at_gym',
            'auto_renew' => true,
            'is_active' => true,
            'is_visible' => true,
        ])->assertSuccessful();

        $plan->refresh();
        $this->assertSame('at_gym', $plan->renewal_collection);
        $this->assertFalse((bool) $plan->auto_renew, 'A pay-at-the-gym plan never renews by itself.');
        $this->assertSame('roll_monthly', $plan->contract_end_behaviour);
    }

    // -----------------------------------------------------------------
    // Nightly charging
    // -----------------------------------------------------------------

    #[Test]
    public function a_due_contract_with_a_saved_card_is_charged_and_the_next_due_date_moves_on(): void
    {
        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 0);
        $this->savedCard($gym, $member);
        $this->fakeStripeCharge(succeeds: true);

        (new ProcessBilling())->handle();

        $membership->refresh();
        $this->assertSame(Membership::BILLING_OK, $membership->billing_state);
        $this->assertSame(today()->addMonthNoOverflow()->toDateString(), $membership->next_billing_date?->toDateString());

        $this->assertDatabaseHas('payments', [
            'membership_id' => $membership->id,
            'payment_provider' => 'stripe',
            'status' => 'succeeded',
            'is_recurring' => true,
        ]);
    }

    #[Test]
    public function a_declined_card_marks_the_contract_unpaid_and_tells_the_owner_and_the_member(): void
    {
        Notification::fake();

        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 0);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $this->savedCard($gym, $member);
        $this->fakeStripeCharge(succeeds: false);

        (new ProcessBilling())->handle();

        $membership->refresh();
        $this->assertTrue($membership->isPastDue());
        $this->assertNotNull($membership->past_due_since);
        $this->assertSame('The card was declined.', $membership->last_payment_failure_reason);
        $this->assertSame(today()->toDateString(), $membership->next_billing_date?->toDateString(), 'The due date stays on the unpaid period.');
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status, 'Status is untouched; billing state carries the failure.');

        Notification::assertSentTo($member, MembershipPaymentFailedNotification::class);
        Notification::assertSentTo($owner, PaymentFailedNotification::class);
    }

    #[Test]
    public function a_due_automatic_membership_with_nothing_on_file_becomes_unpaid_with_a_failed_payment_row(): void
    {
        Notification::fake();

        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 0);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        (new ProcessBilling())->handle();

        $membership->refresh();
        $this->assertTrue($membership->isPastDue());
        $this->assertSame(MembershipBillingStateService::REASON_NO_PAYMENT_METHOD, $membership->last_payment_failure_reason);

        $this->assertDatabaseHas('payments', [
            'membership_id' => $membership->id,
            'status' => 'failed',
            'failure_code' => MembershipBillingStateService::CODE_NO_PAYMENT_METHOD,
        ]);

        Notification::assertSentTo($member, MembershipPaymentFailedNotification::class);
        Notification::assertSentTo($owner, PaymentFailedNotification::class);
    }

    #[Test]
    public function a_pay_at_gym_membership_is_never_charged_by_the_nightly_job(): void
    {
        [$gym, $member, $membership] = $this->rollingMembership(autoRenew: false);
        $membership->forceFill(['next_billing_date' => today()->subDays(2)->toDateString()])->save();
        $this->savedCard($gym, $member);

        $stripe = Mockery::mock(StripeMemberBillingService::class);
        $stripe->shouldNotReceive('chargeSavedCard');
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        (new ProcessBilling())->handle();

        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(Membership::BILLING_OK, $membership->fresh()->billing_state);
    }

    #[Test]
    public function an_unpaid_membership_is_not_charged_again_for_the_next_period(): void
    {
        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 0);
        $this->savedCard($gym, $member);
        $membership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now()->subDay(),
        ])->save();

        $stripe = Mockery::mock(StripeMemberBillingService::class);
        $stripe->shouldNotReceive('chargeSavedCard');
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        (new ProcessBilling())->handle();

        $this->assertDatabaseCount('payments', 0);
    }

    #[Test]
    public function a_fixed_term_contract_ends_when_its_term_is_up_and_the_member_is_told(): void
    {
        Notification::fake();

        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 0, endBehaviour: 'end');
        $membership->forceFill([
            'start_date' => today()->subYear()->toDateString(),
            'contract_ends_at' => today()->toDateString(),
        ])->save();
        $this->savedCard($gym, $member);

        $stripe = Mockery::mock(StripeMemberBillingService::class);
        $stripe->shouldNotReceive('chargeSavedCard');
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        (new ProcessBilling())->handle();

        $membership->refresh();
        $this->assertSame(Membership::STATUS_EXPIRED, $membership->status);
        $this->assertFalse((bool) $membership->auto_renew);
        $this->assertSame(today()->toDateString(), $membership->end_date?->toDateString());

        Notification::assertSentTo($member, ContractFinishedNotification::class);
    }

    #[Test]
    public function a_contract_whose_direct_debit_cannot_be_stopped_is_not_ended_until_it_is(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-10-01 02:00:00');

        try {
            [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 0, endBehaviour: 'end');
            $membership->forceFill([
                'payment_method' => 'direct_debit',
                'start_date' => '2025-10-01',
                'contract_ends_at' => '2026-10-01',
                'gocardless_subscription_id' => 'SB_CONTRACT_1',
            ])->save();
            $profile = MemberBillingProfile::query()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'provider' => 'gocardless',
                'payment_mode' => 'direct_debit',
                'provider_customer_id' => 'CU_CONTRACT_1',
                'provider_mandate_id' => 'MD_CONTRACT_1',
                'provider_subscription_id' => 'SB_CONTRACT_1',
                'mandate_status' => 'active',
                'subscription_status' => 'active',
                'next_billing_date' => '2026-10-01',
            ]);

            // The gym's GoCardless is disconnected: the subscription keeps
            // collecting there and cannot be stopped from here.
            $goCardless = Mockery::mock(GoCardlessBillingService::class);
            $goCardless->shouldReceive('cancelSubscriptionForProfile')
                ->andThrow(new \RuntimeException('GoCardless is not connected for this gym.'));
            $this->app->instance(GoCardlessBillingService::class, $goCardless);

            foreach (['2026-10-01 02:00:00', '2026-10-02 02:00:00'] as $night) {
                Carbon::setTestNow($night);
                (new ProcessBilling())->handle();

                // Not ended while the member is still paying, so the nightly
                // run keeps picking it up and trying to stop the Direct Debit.
                $fresh = $membership->fresh();
                $this->assertSame(Membership::STATUS_ACTIVE, $fresh->status);
                $this->assertTrue((bool) $fresh->auto_renew);
                $this->assertSame('2026-10-01', $fresh->next_billing_date?->toDateString());
                // Staff can still see which Direct Debit is collecting.
                $this->assertSame('SB_CONTRACT_1', $fresh->gocardless_subscription_id);
            }

            // Nothing charged on top of the subscription, and no "your contract
            // has finished" email while it is still taking money.
            $this->assertDatabaseCount('payments', 0);
            Notification::assertNotSentTo($member, ContractFinishedNotification::class);

            // Staff are told once, with what to do.
            $entries = AuditLog::query()
                ->withoutGlobalScopes()
                ->where('auditable_type', Membership::class)
                ->where('auditable_id', $membership->id)
                ->get();
            $this->assertCount(1, $entries);
            $this->assertTrue((bool) data_get($entries->first()->new_values, 'contract_end_blocked'));
            $this->assertStringContainsString('The contract ended on 1 Oct 2026', (string) $entries->first()->notes);
            $this->assertStringContainsString('GoCardless is not connected', (string) $entries->first()->notes);

            // Reconnected: the next run stops it and ends the contract.
            $goCardless = Mockery::mock(GoCardlessBillingService::class);
            $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()
                ->andReturnUsing(function ($gym, MemberBillingProfile $profile): void {
                    $profile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();
                });
            $this->app->instance(GoCardlessBillingService::class, $goCardless);

            Carbon::setTestNow('2026-10-03 02:00:00');
            (new ProcessBilling())->handle();

            $fresh = $membership->fresh();
            $this->assertSame(Membership::STATUS_EXPIRED, $fresh->status);
            $this->assertFalse((bool) $fresh->auto_renew);
            $this->assertSame('2026-10-01', $fresh->end_date?->toDateString());
            $this->assertSame('cancelled', $profile->fresh()->subscription_status);
            Notification::assertSentTo($member, ContractFinishedNotification::class);
        } finally {
            Carbon::setTestNow();
        }
    }

    #[Test]
    public function the_repair_stops_a_direct_debit_left_running_on_a_contract_the_old_run_ended(): void
    {
        // Ended by the old run: expired, the subscription id cleared, and the
        // Direct Debit still collecting because the cancel failed that night.
        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 0, endBehaviour: 'end');
        $membership->forceFill([
            'status' => Membership::STATUS_EXPIRED,
            'expired_at' => now()->subDays(20),
            'end_date' => today()->subDays(20)->toDateString(),
            'contract_ends_at' => today()->subDays(20)->toDateString(),
            'next_billing_date' => null,
            'auto_renew' => false,
            'payment_method' => 'direct_debit',
            'gocardless_subscription_id' => null,
        ])->save();
        $profile = MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_ENDED_1',
            'provider_mandate_id' => 'MD_ENDED_1',
            'provider_subscription_id' => 'SB_ENDED_1',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
        ]);

        // A member who has since joined again keeps their Direct Debit.
        $rejoined = User::factory()->member()->create(['gym_id' => $gym->id]);
        foreach ([Membership::STATUS_EXPIRED, Membership::STATUS_ACTIVE] as $status) {
            Membership::factory()->create([
                'gym_id' => $gym->id,
                'user_id' => $rejoined->id,
                'membership_plan_id' => $membership->membership_plan_id,
                'status' => $status,
                'expired_at' => $status === Membership::STATUS_EXPIRED ? now()->subDays(40) : null,
                'auto_renew' => $status === Membership::STATUS_ACTIVE,
                'payment_method' => 'direct_debit',
                'start_date' => today()->subDays(10)->toDateString(),
                'next_billing_date' => $status === Membership::STATUS_ACTIVE ? today()->addDays(20)->toDateString() : null,
            ]);
        }
        $rejoinedProfile = MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $rejoined->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_REJOINED_1',
            'provider_mandate_id' => 'MD_REJOINED_1',
            'provider_subscription_id' => 'SB_REJOINED_1',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
        ]);

        // The last payment the contract owed, then one taken after it ended
        // (the one staff need to refund), and one that failed.
        $this->directDebitPayment($membership, today()->subDays(50), 'succeeded');
        $this->directDebitPayment($membership, today()->subDays(15), 'succeeded');
        $this->directDebitPayment($membership, today()->subDays(2), 'failed');

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()
            ->andReturnUsing(function ($gym, MemberBillingProfile $profile): void {
                $this->assertSame('SB_ENDED_1', $profile->provider_subscription_id);
                $profile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();
            });
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->artisan('memberships:stop-collection-after-ended-contracts', ['--dry-run' => true])
            // One line per membership, with what was taken since it ended.
            ->expectsOutputToContain("Membership {$membership->id} (gym {$gym->id}): gocardless still collecting after the contract ended; 1 payment of £39.99 since")
            ->assertSuccessful();
        $this->assertSame('active', $profile->fresh()->subscription_status);

        $this->artisan('memberships:stop-collection-after-ended-contracts')
            ->expectsOutputToContain('1 stopped, 0 already cancelled at GoCardless or Stripe, 0 could not be stopped')
            ->assertSuccessful();
        $this->artisan('memberships:stop-collection-after-ended-contracts')->assertSuccessful();

        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
        $this->assertSame('active', $rejoinedProfile->fresh()->subscription_status);
        $this->assertSame(Membership::STATUS_EXPIRED, $membership->fresh()->status);

        $entries = AuditLog::query()
            ->withoutGlobalScopes()
            ->where('auditable_type', Membership::class)
            ->where('auditable_id', $membership->id)
            ->get();
        $this->assertCount(1, $entries);
        $this->assertStringContainsString('It has now been stopped with GoCardless', (string) $entries->first()->notes);
        $this->assertStringContainsString('1 payment of £39.99 was taken on or after', (string) $entries->first()->notes);
        $this->assertSame(1, (int) data_get($entries->first()->new_values, 'payments_since_contract_ended'));
    }

    #[Test]
    public function the_repair_does_not_say_it_stopped_a_direct_debit_gocardless_had_already_cancelled(): void
    {
        // Our records say collecting, but the gym cancelled it in GoCardless
        // and the webhook was missed: no money was taken after the end.
        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 0, endBehaviour: 'end');
        $membership->forceFill([
            'status' => Membership::STATUS_EXPIRED,
            'expired_at' => now()->subDays(20),
            'end_date' => today()->subDays(20)->toDateString(),
            'contract_ends_at' => today()->subDays(20)->toDateString(),
            'next_billing_date' => null,
            'auto_renew' => false,
            'payment_method' => 'direct_debit',
            'gocardless_subscription_id' => null,
        ])->save();
        $profile = MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_GONE_1',
            'provider_mandate_id' => 'MD_GONE_1',
            'provider_subscription_id' => 'SB_GONE_1',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
        ]);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()
            ->andThrow($this->goCardlessError(InvalidStateException::class, 422, 'invalid_state', 'cancellation_failed'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->artisan('memberships:stop-collection-after-ended-contracts')
            ->expectsOutputToContain('0 stopped, 1 already cancelled at GoCardless or Stripe, 0 could not be stopped')
            ->assertSuccessful();

        $this->assertSame('cancelled', $profile->fresh()->subscription_status);

        $notes = (string) AuditLog::query()
            ->withoutGlobalScopes()
            ->where('auditable_type', Membership::class)
            ->where('auditable_id', $membership->id)
            ->sole()
            ->notes;
        $this->assertStringContainsString('GoCardless had already cancelled it', $notes);
        $this->assertStringNotContainsString('has now been stopped', $notes);
        $this->assertStringNotContainsString('refunded', $notes);
    }

    #[Test]
    public function a_contract_held_open_for_its_card_subscription_does_not_show_a_stopped_direct_debit(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-10-01 02:00:00');

        try {
            [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 0, endBehaviour: 'end');
            $membership->forceFill([
                'payment_method' => 'direct_debit',
                'start_date' => '2025-10-01',
                'contract_ends_at' => '2026-10-01',
                'gocardless_subscription_id' => 'SB_BOTH_1',
            ])->save();
            $directDebit = MemberBillingProfile::query()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'provider' => 'gocardless',
                'payment_mode' => 'direct_debit',
                'provider_customer_id' => 'CU_BOTH_1',
                'provider_mandate_id' => 'MD_BOTH_1',
                'provider_subscription_id' => 'SB_BOTH_1',
                'mandate_status' => 'active',
                'subscription_status' => 'active',
            ]);
            MemberBillingProfile::query()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'provider' => 'stripe',
                'payment_mode' => 'card',
                'provider_customer_id' => 'cus_BOTH_1',
                'provider_subscription_id' => 'sub_BOTH_1',
                'subscription_status' => 'active',
                'metadata' => [],
            ]);

            // The Direct Debit stops; Stripe cannot be reached.
            $goCardless = Mockery::mock(GoCardlessBillingService::class);
            $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()
                ->andReturnUsing(function ($gym, MemberBillingProfile $profile): void {
                    $profile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();
                });
            $this->app->instance(GoCardlessBillingService::class, $goCardless);
            $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
            $stripe->shouldReceive('cancelSubscription')->andThrow(new \RuntimeException('Stripe is down'));
            $this->app->instance(StripeMemberBillingService::class, $stripe);

            (new ProcessBilling())->handle();

            $fresh = $membership->fresh();
            $this->assertSame(Membership::STATUS_ACTIVE, $fresh->status);
            $this->assertSame('cancelled', $directDebit->fresh()->subscription_status);
            // The cancelled Direct Debit is not put back as if it collected.
            $this->assertNull($fresh->gocardless_subscription_id);

            $notes = (string) AuditLog::query()
                ->withoutGlobalScopes()
                ->where('auditable_type', Membership::class)
                ->where('auditable_id', $membership->id)
                ->sole()
                ->notes;
            $this->assertStringContainsString("the member's card subscription with Stripe", $notes);
            $this->assertStringContainsString('We keep trying to stop it', $notes);
        } finally {
            Carbon::setTestNow();
        }
    }

    #[Test]
    public function a_contract_that_rolls_on_keeps_being_charged_after_its_term(): void
    {
        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 0, endBehaviour: 'roll_monthly');
        $membership->forceFill([
            'start_date' => today()->subYear()->toDateString(),
            'contract_ends_at' => today()->subDay()->toDateString(),
        ])->save();
        $this->savedCard($gym, $member);
        $this->fakeStripeCharge(succeeds: true);

        (new ProcessBilling())->handle();

        $membership->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertTrue((bool) $membership->auto_renew);
        $this->assertDatabaseHas('payments', ['membership_id' => $membership->id, 'status' => 'succeeded']);
    }

    #[Test]
    public function a_dormant_contract_member_is_still_charged(): void
    {
        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 0);
        $membership->forceFill(['dormant_at' => now()->subDays(40)])->save();
        $this->savedCard($gym, $member);
        $this->fakeStripeCharge(succeeds: true);

        (new ProcessBilling())->handle();

        $this->assertDatabaseHas('payments', ['membership_id' => $membership->id, 'status' => 'succeeded']);
    }

    // -----------------------------------------------------------------
    // The door
    // -----------------------------------------------------------------

    #[Test]
    public function an_unpaid_member_is_stopped_at_check_in_with_a_payment_failed_reason(): void
    {
        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 0);
        $membership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now(),
            'last_payment_failure_reason' => 'The card was declined.',
        ])->save();
        $member->forceFill(['pin_code' => User::encodePinForStorage('24680')])->save();

        try {
            app(CheckInService::class)->checkInByPin($gym->id, '24680');
            $this->fail('Expected the check-in to be refused.');
        } catch (CheckInException $e) {
            $this->assertSame('Your last membership payment did not go through. Please pay to carry on.', $e->getMessage());
            $this->assertSame($member->id, $e->getUserId());
        }
    }

    #[Test]
    public function a_grace_period_lets_the_member_in_for_now(): void
    {
        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 0);
        $gym->setSetting('payments.direct_debit.grace_period_days', 7);
        $membership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now()->subDays(2),
        ])->save();
        $member->forceFill(['pin_code' => User::encodePinForStorage('24680')])->save();

        $checkIn = app(CheckInService::class)->checkInByPin($gym->id, '24680');

        $this->assertSame('success', $checkIn->status);
    }

    #[Test]
    public function staff_can_sign_an_unpaid_member_in_by_hand(): void
    {
        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 0);
        $staff = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $membership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now(),
        ])->save();

        $checkIn = app(CheckInService::class)->manualCheckIn($gym->id, $member->id, $staff->id);

        $this->assertSame('success', $checkIn->status);
    }

    #[Test]
    public function the_kiosk_stops_an_unpaid_member_offers_payment_and_alerts_the_owner_once_a_day(): void
    {
        Notification::fake();

        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 0);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $membership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now(),
            'last_payment_failure_reason' => 'The card was declined.',
        ])->save();
        $member->forceFill(['pin_code' => User::encodePinForStorage('24680')])->save();

        $link = KioskLink::factory()->create(['gym_id' => $gym->id, 'type' => KioskLink::TYPE_CHECK_IN]);
        $headers = ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'door-1'];

        $response = $this->postJson('/api/kiosk/'.$link->token().'/check-in/pin', ['pin' => '24680'], $headers);

        $response->assertStatus(400)
            ->assertJsonPath('failure_reason', 'payment_failed')
            ->assertJsonPath('requires_renewal', true)
            ->assertJsonPath('renewal.payment_failed', true)
            ->assertJsonPath('renewal.membership.is_contract', true)
            ->assertJsonPath('renewal.amount_due_label', '£39.99');

        $this->assertStringContainsString('did not go through', (string) $response->json('renewal.message'));

        Notification::assertSentTo($owner, UnpaidMemberAtDoorNotification::class);

        // Tapping again the same day does not send a second alert.
        $this->postJson('/api/kiosk/'.$link->token().'/check-in/pin', ['pin' => '24680'], $headers)->assertStatus(400);
        Notification::assertSentToTimes($owner, UnpaidMemberAtDoorNotification::class, 1);
    }

    // -----------------------------------------------------------------
    // Renewal choice
    // -----------------------------------------------------------------

    #[Test]
    public function the_kiosk_asks_a_rolling_member_once_how_they_want_to_renew(): void
    {
        [$gym, $member, $membership] = $this->rollingMembership(autoRenew: false);
        $member->forceFill(['pin_code' => User::encodePinForStorage('24680')])->save();

        $link = KioskLink::factory()->create(['gym_id' => $gym->id, 'type' => KioskLink::TYPE_CHECK_IN]);
        $headers = ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'door-1'];

        $response = $this->postJson('/api/kiosk/'.$link->token().'/check-in/pin', ['pin' => '24680'], $headers)
            ->assertOk()
            ->assertJsonPath('renewal_prompt.membership_id', $membership->id)
            ->assertJsonPath('renewal_prompt.current_mode', 'at_gym');

        $checkInId = (int) $response->json('check_in_id');

        $this->postJson('/api/kiosk/'.$link->token().'/check-in/renewal-preference', [
            'check_in_id' => $checkInId,
            'membership_id' => $membership->id,
            'mode' => 'at_gym',
        ], $headers)->assertOk()->assertJsonPath('mode', 'at_gym');

        $membership->refresh();
        $this->assertSame('kiosk', $membership->renewal_preference_source);
        $this->assertNotNull($membership->renewal_preference_asked_at);

        // A second answer for the same sign-in is refused.
        $this->postJson('/api/kiosk/'.$link->token().'/check-in/renewal-preference', [
            'check_in_id' => $checkInId,
            'membership_id' => $membership->id,
            'mode' => 'automatic',
        ], $headers)->assertStatus(409);

        // And the next sign-in does not ask again.
        $this->postJson('/api/kiosk/'.$link->token().'/check-in/pin', ['pin' => '24680'], $headers)
            ->assertOk()
            ->assertJsonPath('renewal_prompt', null);
    }

    #[Test]
    public function choosing_automatic_with_nothing_on_file_emails_a_link_to_add_a_card_or_direct_debit(): void
    {
        Notification::fake();

        [$gym, $member, $membership] = $this->rollingMembership(autoRenew: false);

        $result = app(MembershipRenewalPreferenceService::class)->setMode($membership, 'automatic', 'member_portal');

        $this->assertTrue($result['needs_payment_method']);

        $membership->refresh();
        $this->assertTrue((bool) $membership->auto_renew);
        $this->assertTrue($membership->needsPaymentMethod());
        $this->assertNotNull($membership->next_billing_date);

        Notification::assertSentTo($member, AddPaymentMethodNotification::class);
    }

    #[Test]
    public function a_member_cannot_switch_a_contract_to_pay_at_the_gym(): void
    {
        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: -10);

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        app(MembershipRenewalPreferenceService::class)->setMode($membership, 'at_gym', 'member_portal');
    }

    #[Test]
    public function the_member_portal_switches_a_rolling_membership_to_pay_at_the_gym(): void
    {
        [$gym, $member, $membership] = $this->rollingMembership(autoRenew: true);
        $membership->forceFill(['next_billing_date' => today()->addDays(12)->toDateString()])->save();

        $this->actingAs($member)
            ->postJson('https://flexfit.gyms.software/member/billing/renewal', ['mode' => 'at_gym'])
            ->assertOk()
            ->assertJsonPath('mode', 'at_gym');

        $membership->refresh();
        $this->assertFalse((bool) $membership->auto_renew);
        $this->assertNull($membership->next_billing_date);
        $this->assertSame(today()->addDays(11)->toDateString(), $membership->end_date?->toDateString());
        $this->assertSame('member_portal', $membership->renewal_preference_source);
    }

    // -----------------------------------------------------------------
    // Settling a missed payment
    // -----------------------------------------------------------------

    #[Test]
    public function paying_a_missed_period_by_hand_restores_the_schedule_and_withdraws_the_retry(): void
    {
        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 5);
        $staff = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $billingState = app(MembershipBillingStateService::class);
        [$periodStart, $periodEnd] = $membership->membershipPlan->billingPeriodWindow(today()->subDays(5));
        $failed = $billingState->recordMissingPaymentMethod($membership, $periodStart, $periodEnd, notify: false);

        $this->assertTrue($membership->fresh()->isPastDue());

        $this->withoutMiddleware([\App\Http\Middleware\EnsureGymHasCurrentPlan::class]);
        $this->actingAs($staff)
            ->postJson(route('memberships.record-payment', $membership), ['method' => 'cash'])
            ->assertOk();

        $membership->refresh();
        $this->assertSame(Membership::BILLING_OK, $membership->billing_state);
        $this->assertTrue((bool) $membership->auto_renew, 'Paying a missed contract payment does not switch it to pay-at-gym.');
        $this->assertSame($periodEnd->copy()->addDay()->toDateString(), $membership->next_billing_date?->toDateString());
        $this->assertSame('cancelled', $failed->fresh()->status);
    }

    #[Test]
    public function a_missed_payment_recorded_by_hand_is_credited_to_the_staff_member_who_took_it(): void
    {
        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 5);
        $staff = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $billingState = app(MembershipBillingStateService::class);
        [$periodStart, $periodEnd] = $membership->membershipPlan->billingPeriodWindow(today()->subDays(5));
        $billingState->recordMissingPaymentMethod($membership, $periodStart, $periodEnd, notify: false);

        $this->withoutMiddleware([\App\Http\Middleware\EnsureGymHasCurrentPlan::class]);
        $this->actingAs($staff)
            ->postJson(route('memberships.record-payment', $membership), ['method' => 'cash'])
            ->assertOk();

        $payment = Payment::query()
            ->where('membership_id', $membership->id)
            ->where('payment_provider', 'manual')
            ->where('status', 'succeeded')
            ->sole();

        // The payment page and the staff-filtered revenue report both read this column.
        $this->assertSame((int) $staff->id, (int) $payment->processed_by);
    }

    #[Test]
    public function the_reminder_command_chases_unpaid_contracts_every_few_days_until_they_pay(): void
    {
        Notification::fake();

        [$gym, $member, $membership] = $this->contractMembership(nextBillingDaysAgo: 3);
        $membership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now()->subDays(3),
        ])->save();

        $this->artisan('memberships:send-unpaid-reminders')->assertSuccessful();
        Notification::assertSentToTimes($member, UnpaidContractReminderNotification::class, 1);
        $this->assertSame(1, $membership->fresh()->unpaid_reminder_count);

        // Too soon for another.
        $this->artisan('memberships:send-unpaid-reminders')->assertSuccessful();
        Notification::assertSentToTimes($member, UnpaidContractReminderNotification::class, 1);

        // Paid: no more.
        app(MembershipBillingStateService::class)->clearPastDue($membership->fresh());
        $membership->forceFill(['unpaid_reminder_sent_at' => now()->subDays(10)])->save();
        $this->artisan('memberships:send-unpaid-reminders')->assertSuccessful();
        Notification::assertSentToTimes($member, UnpaidContractReminderNotification::class, 1);
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    private function gym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'contract-'.uniqid(),
            'name' => 'Contract test package',
            'description' => 'Test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => true,
                'fingerprint' => true,
                'epos' => true,
                'classes_enabled' => false,
            ],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'name' => 'Flex Fit',
            'subdomain' => 'flexfit',
            'currency' => 'GBP',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => true,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code', 'fingerprint'],
            ],
        ]);
    }

    /**
     * @return array{0: Gym, 1: User, 2: Membership}
     */
    private function directDebitPayment(Membership $membership, Carbon $chargeDate, string $status): Payment
    {
        return Payment::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'membership_id' => $membership->id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'provider_payment_id' => 'PM_'.$chargeDate->format('Ymd').'_'.$status,
            'amount' => 39.99,
            'currency' => 'GBP',
            'status' => $status,
            'scheduled_date' => $chargeDate->toDateString(),
            'processed_at' => $chargeDate->copy()->addDays(3),
            'is_recurring' => true,
        ]);
    }

    private function goCardlessError(string $class, int $status, string $type, string $reason): \Throwable
    {
        return new $class((object) [
            'body' => (object) [
                'error' => (object) [
                    'message' => 'GoCardless said no',
                    'code' => $status,
                    'type' => $type,
                    'documentation_url' => 'https://developer.gocardless.com/api-reference#'.$reason,
                    'request_id' => 'RQ_CONTRACT',
                    'errors' => [(object) ['reason' => $reason, 'message' => 'GoCardless said no']],
                ],
            ],
        ]);
    }

    private function contractMembership(int $nextBillingDaysAgo, string $endBehaviour = 'roll_monthly'): array
    {
        $gym = $this->gym();
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'approved_at' => now()]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Gold',
            'price' => 39.99,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
            'contract_end_behaviour' => $endBehaviour,
            'auto_renew' => true,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'payment_method' => 'card',
            'start_date' => today()->subMonths(2)->toDateString(),
            'contract_ends_at' => today()->addMonths(10)->toDateString(),
            'next_billing_date' => today()->subDays($nextBillingDaysAgo)->toDateString(),
        ]);

        return [$gym, $member, $membership->fresh(['membershipPlan', 'user', 'gym'])];
    }

    /**
     * @return array{0: Gym, 1: User, 2: Membership}
     */
    private function rollingMembership(bool $autoRenew): array
    {
        $gym = $this->gym();
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'approved_at' => now()]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Monthly',
            'price' => 29.99,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'commitment_type' => 'rolling',
            'renewal_collection' => 'member_choice',
            'auto_renew' => true,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => $autoRenew,
            'payment_method' => 'card',
            'start_date' => today()->subDays(10)->toDateString(),
            'next_billing_date' => $autoRenew ? today()->addDays(20)->toDateString() : null,
            'end_date' => $autoRenew ? null : today()->addDays(20)->toDateString(),
        ]);

        return [$gym, $member, $membership->fresh(['membershipPlan', 'user', 'gym'])];
    }

    private function savedCard(Gym $gym, User $member): MemberBillingProfile
    {
        return MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_test_1',
            'metadata' => ['payment_method_id' => 'pm_test_1', 'card_brand' => 'visa', 'card_last4' => '4242'],
        ]);
    }

    private function fakeStripeCharge(bool $succeeds): void
    {
        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('chargeSavedCard')
            ->once()
            ->andReturnUsing(function (Membership $membership, Payment $payment) use ($succeeds): bool {
                if ($succeeds) {
                    $payment->forceFill([
                        'status' => 'succeeded',
                        'processed_at' => now(),
                        'provider_payment_id' => 'pi_test_1',
                    ])->save();

                    return true;
                }

                $payment->markAsFailed('The card was declined.', 'card_declined');

                return false;
            });

        $this->app->instance(StripeMemberBillingService::class, $stripe);
    }
}
