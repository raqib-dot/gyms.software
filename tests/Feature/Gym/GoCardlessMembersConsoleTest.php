<?php

namespace Tests\Feature\Gym;

use App\Exceptions\PaymentException;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\GoCardlessClientFactory;
use App\Services\GoCardlessMembersPayload;
use App\Services\GoCardlessService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class GoCardlessMembersConsoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_view_gocardless_members_with_next_billing_dates(): void
    {
        [$owner, $profile] = $this->createConsoleScenario();

        $response = $this->actingAs($owner)->get(route('gym.payments.gocardless-members.index'));

        $response->assertOk();
        $response->assertSeeText('GoCardless members');

        $payload = $response->viewData('gocardlessMembersPayload');
        $this->assertTrue($payload['meta']['storage_ready']);

        $row = collect($payload['rows'])->firstWhere('member.name', (string) $profile->user?->name);
        $this->assertNotNull($row);
        $this->assertSame('Flex Monthly', $row['plan']['name']);
        $this->assertSame('11 Apr 2026', $row['next_billing']['label']);
        $this->assertSame('Active', $row['mandate']['label']);
    }

    public function test_gym_admin_can_view_the_gocardless_members_console(): void
    {
        [, $profile] = $this->createConsoleScenario();

        $admin = User::factory()->create([
            'gym_id' => $profile->gym_id,
            'role' => 'gym_admin',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('gym.payments.gocardless-members.index'))
            ->assertOk()
            ->assertSeeText((string) $profile->user?->name);
    }

    public function test_trainer_cannot_view_the_gocardless_members_console(): void
    {
        [, $profile] = $this->createConsoleScenario();

        $trainer = User::factory()->trainer()->create([
            'gym_id' => $profile->gym_id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($trainer)
            ->get(route('gym.payments.gocardless-members.index'))
            ->assertForbidden();
    }

    public function test_owner_sees_an_empty_state_instead_of_a_sql_error_when_billing_profile_storage_is_missing(): void
    {
        [$owner] = $this->createConsoleGymOnly();

        Schema::rename('member_billing_profiles', 'member_billing_profiles_unavailable');

        try {
            $response = $this->actingAs($owner)->get(route('gym.payments.gocardless-members.index'));
        } finally {
            Schema::rename('member_billing_profiles_unavailable', 'member_billing_profiles');
        }

        $response->assertOk();

        $payload = $response->viewData('gocardlessMembersPayload');
        $this->assertFalse($payload['meta']['storage_ready']);
        $this->assertSame([], $payload['rows']);
    }

    public function test_console_can_filter_action_needed_and_mandate_cancelled_profiles(): void
    {
        [$owner, $healthyProfile] = $this->createConsoleScenario([
            'user_name' => 'Healthy Member',
        ]);

        $actionProfile = $this->createBillingProfile($healthyProfile->gym, [
            'name' => 'Needs Attention',
            'email' => 'needs-attention@example.test',
            'plan_name' => 'Flex Recovery',
            'next_billing_date' => '2026-04-18',
            'action_required' => true,
            'action_reason' => 'payment_failed',
        ]);

        $cancelledProfile = $this->createBillingProfile($healthyProfile->gym, [
            'name' => 'Cancelled Mandate',
            'email' => 'cancelled@example.test',
            'plan_name' => 'Flex Restore',
            'mandate_status' => 'cancelled',
            'subscription_status' => 'cancelled',
            'action_required' => true,
            'action_reason' => 'mandate_cancelled',
        ]);

        $actionResponse = $this->actingAs($owner)
            ->get(route('gym.payments.gocardless-members.index', ['filter' => 'action-needed']));

        $actionResponse->assertOk();
        $actionResponse->assertSeeText('Needs Attention');
        $actionResponse->assertSeeText('Cancelled Mandate');
        $actionResponse->assertDontSeeText('Healthy Member');

        $cancelledResponse = $this->actingAs($owner)
            ->get(route('gym.payments.gocardless-members.index', ['filter' => 'mandate-cancelled']));

        $cancelledResponse->assertOk();
        $cancelledResponse->assertSeeText('Cancelled Mandate');
        $cancelledResponse->assertDontSeeText('Healthy Member');
        $cancelledResponse->assertDontSeeText('Needs Attention');
    }

    public function test_console_syncs_missing_subscription_state_from_gocardless(): void
    {
        [$owner, $profile] = $this->createConsoleScenario();
        $profile->update([
            'mandate_status' => null,
            'subscription_status' => null,
            'next_billing_date' => null,
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $profile->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_creditor_id' => 'CR_CONSOLE_1',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new class extends GoCardlessClientFactory {
            public function makeForConnection(\App\Models\GymPaymentConnection $connection): object
            {
                return new class {
                    public function subscriptions(): object
                    {
                        return new class {
                            public function get(string $subscriptionId): object
                            {
                                return (object) [
                                    'id' => $subscriptionId,
                                    'status' => 'active',
                                    'next_payment_date' => '2026-05-09',
                                ];
                            }
                        };
                    }

                    public function mandates(): object
                    {
                        return new class {
                            public function get(string $mandateId): object
                            {
                                return (object) [
                                    'id' => $mandateId,
                                    'status' => 'active',
                                ];
                            }
                        };
                    }
                };
            }
        });

        $response = $this->actingAs($owner)->get(route('gym.payments.gocardless-members.index'));

        $response->assertOk();
        $response->assertSeeText('09 May 2026');

        $fresh = $profile->fresh();
        $this->assertSame('active', $fresh?->mandate_status);
        $this->assertSame('active', $fresh?->subscription_status);
        $this->assertSame('2026-05-09', $fresh?->next_billing_date?->toDateString());
    }

    public function test_owner_can_view_a_member_detail_page_with_recent_payments(): void
    {
        [$owner, $profile] = $this->createConsoleScenario();

        $response = $this->actingAs($owner)
            ->get(route('gym.payments.gocardless-members.show', $profile));

        $response->assertOk();
        $response->assertSeeText((string) $profile->user?->name);
        $response->assertSeeText('Flex Monthly');
        $response->assertSeeText('GC-BILL-001');
        $response->assertSeeText('Active');
    }

    public function test_a_member_charged_from_the_mandate_after_the_subscription_was_stopped_is_not_listed_as_cancelled(): void
    {
        [$owner, $healthyProfile] = $this->createConsoleScenario();
        $due = today()->addDays(3);

        // Moved to a plan with another price: the app cancelled the GoCardless
        // subscription and the nightly run charges the mandate on the due date.
        $movedProfile = $this->createBillingProfile($healthyProfile->gym, [
            'name' => 'Moved Plan',
            'email' => 'moved-plan@example.test',
            'plan_name' => 'Flex Plus',
            'next_billing_date' => $due->toDateString(),
        ]);
        $movedProfile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();

        // Chose to pay at the gym: the subscription was cancelled and nothing
        // is collected from the mandate.
        $atGymProfile = $this->createBillingProfile($healthyProfile->gym, [
            'name' => 'Pays At Gym',
            'email' => 'pays-at-gym@example.test',
            'plan_name' => 'Flex Desk',
            'next_billing_date' => $due->toDateString(),
        ]);
        $atGymProfile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();
        Membership::query()->where('user_id', $atGymProfile->user_id)->update(['auto_renew' => false]);

        $payload = $this->actingAs($owner)
            ->get(route('gym.payments.gocardless-members.index'))
            ->assertOk()
            ->viewData('gocardlessMembersPayload');

        $moved = collect($payload['rows'])->firstWhere('id', $movedProfile->id);
        $this->assertSame('Monthly Direct Debit', $moved['subscription']['label']);
        $this->assertSame('£49.99', $moved['billing_amount']);
        $this->assertSame($due->format('d M Y'), $moved['next_billing']['label']);

        $atGym = collect($payload['rows'])->firstWhere('id', $atGymProfile->id);
        $this->assertSame('Cancelled', $atGym['subscription']['label']);
        $this->assertSame('£0.00', $atGym['billing_amount']);
        $this->assertSame('No upcoming', $atGym['next_billing']['sub']);

        $this->assertSame(1, collect($payload['tabs'])->firstWhere('key', 'upcoming-billing')['count']);
        $upcomingStat = collect($payload['stats'])->firstWhere('key', 'upcoming-billing');
        $this->assertSame('£49.99', $upcomingStat['value']);
        $this->assertSame('1 member', $upcomingStat['sub']);

        $upcoming = $this->actingAs($owner)
            ->get(route('gym.payments.gocardless-members.index', ['filter' => 'upcoming-billing']))
            ->assertOk()
            ->viewData('gocardlessMembersPayload');
        $this->assertSame([$movedProfile->id], collect($upcoming['rows'])->pluck('id')->all());

        $inRange = $this->actingAs($owner)
            ->get(route('gym.payments.gocardless-members.index', [
                'from' => $due->toDateString(),
                'to' => $due->toDateString(),
            ]))
            ->assertOk()
            ->viewData('gocardlessMembersPayload');
        $this->assertSame([$movedProfile->id], collect($inRange['rows'])->pluck('id')->all());

        // Column 1 is the email, column 5 the next billing date.
        $export = collect(app(GoCardlessMembersPayload::class)->exportRows($owner, [])['rows'])->keyBy(1);
        $this->assertSame($due->toDateString(), $export['moved-plan@example.test'][5]);
        $this->assertSame('', $export['pays-at-gym@example.test'][5]);
    }

    public function test_the_member_detail_page_shows_what_is_charged_from_the_mandate_after_the_subscription_was_stopped(): void
    {
        [$owner, $profile] = $this->createConsoleScenario();
        $due = today()->addDays(3);

        Membership::query()->where('user_id', $profile->user_id)->update(['next_billing_date' => $due->toDateString()]);
        $profile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();

        $cards = collect($this->actingAs($owner)
            ->getJson(route('gym.payments.gocardless-members.show.data', $profile))
            ->assertOk()
            ->json('payload.cards'))
            ->keyBy('key');

        $this->assertSame($due->format('d M Y'), $cards['next-billing']['value']);
        $this->assertSame('£49.99', $cards['amount']['value']);
        $this->assertSame('Direct debit', $cards['amount']['sub']);
        $this->assertSame('Cancelled', $cards['subscription']['value']);
        $this->assertSame('Payments are taken from the mandate on each due date', $cards['subscription']['sub']);

        // Paying at the gym: the subscription is cancelled and nothing is taken.
        Membership::query()->where('user_id', $profile->user_id)->update(['auto_renew' => false]);

        $cards = collect($this->actingAs($owner)
            ->getJson(route('gym.payments.gocardless-members.show.data', $profile))
            ->assertOk()
            ->json('payload.cards'))
            ->keyBy('key');

        $this->assertSame('—', $cards['next-billing']['value']);
        $this->assertSame('—', $cards['amount']['value']);
        $this->assertSame('Subscription cancelled', $cards['amount']['sub']);
    }

    public function test_owner_can_refund_a_gocardless_payment_from_the_member_console(): void
    {
        [$owner, $profile] = $this->createConsoleScenario();

        $payment = Payment::query()
            ->where('gym_id', $profile->gym_id)
            ->where('user_id', $profile->user_id)
            ->where('payment_provider', 'gocardless')
            ->latest('id')
            ->firstOrFail();

        $payment->update([
            'provider_payment_id' => 'PM_REFUNDABLE_1',
            'status' => 'succeeded',
            'refund_amount' => 0,
        ]);

        $fakeService = new class extends GoCardlessService {
            public array $refundCalls = [];

            public function refundGymPayment(\App\Models\Gym $gym, string $paymentId, float $amount, ?float $totalRefundedIncludingThis = null, ?string $idempotencyKey = null, array $metadata = []): array
            {
                $this->refundCalls[] = [
                    'gym_id' => $gym->id,
                    'payment_id' => $paymentId,
                    'amount' => $amount,
                ];

                return [
                    'success' => true,
                    'refund_id' => 'RF_TEST_1',
                ];
            }
        };

        $this->app->instance(GoCardlessService::class, $fakeService);

        $response = $this->actingAs($owner)->post(route('gym.payments.gocardless-members.refund', $profile), [
            'payment_id' => $payment->id,
            'amount' => '15.00',
            'reason' => 'Member goodwill adjustment',
        ]);

        $response->assertRedirect(route('gym.payments.gocardless-members.show', $profile));
        $response->assertSessionHas('success');

        $payment->refresh();

        $this->assertSame(15.0, (float) $payment->refund_amount);
        $this->assertSame('Member goodwill adjustment', $payment->refund_reason);
        $this->assertCount(1, $fakeService->refundCalls);
        $this->assertSame('PM_REFUNDABLE_1', $fakeService->refundCalls[0]['payment_id']);
        $this->assertContains('RF_TEST_1', (array) data_get($payment->metadata, 'provider_refund_ids', []));
        $this->assertNotEmpty((array) data_get($payment->metadata, 'refund_notes', []));

        $refundEntry = Payment::query()
            ->where('gym_id', $profile->gym_id)
            ->where('metadata->refund_entry', true)
            ->where('metadata->refund_for_payment_id', $payment->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($refundEntry);
        $this->assertSame(-15.0, (float) $refundEntry->amount);
        $this->assertSame('refunded', (string) $refundEntry->status);
        $this->assertSame('RF_TEST_1', (string) data_get($refundEntry->metadata, 'provider_refund_id'));
    }

    public function test_owner_can_fully_refund_the_remaining_balance_of_a_partially_refunded_payment(): void
    {
        [$owner, $profile] = $this->createConsoleScenario();

        $payment = Payment::query()
            ->where('gym_id', $profile->gym_id)
            ->where('user_id', $profile->user_id)
            ->where('payment_provider', 'gocardless')
            ->latest('id')
            ->firstOrFail();

        $payment->update([
            'amount' => 30.00,
            'provider_payment_id' => 'PM_REFUNDABLE_2',
            'status' => 'succeeded',
            'refund_amount' => 10.00,
        ]);

        $fakeService = new class extends GoCardlessService {
            public function refundGymPayment(\App\Models\Gym $gym, string $paymentId, float $amount, ?float $totalRefundedIncludingThis = null, ?string $idempotencyKey = null, array $metadata = []): array
            {
                return [
                    'success' => true,
                    'refund_id' => 'RF_TEST_2',
                ];
            }
        };

        $this->app->instance(GoCardlessService::class, $fakeService);

        $response = $this->actingAs($owner)->post(route('gym.payments.gocardless-members.refund', $profile), [
            'payment_id' => $payment->id,
            'amount' => '20.00',
            'reason' => 'Final balance refund',
        ]);

        $response->assertRedirect(route('gym.payments.gocardless-members.show', $profile));
        $response->assertSessionHas('success');

        $payment->refresh();

        $this->assertSame(30.0, (float) $payment->refund_amount);
        $this->assertSame('refunded', $payment->status);
        $this->assertContains('RF_TEST_2', (array) data_get($payment->metadata, 'provider_refund_ids', []));

        $refundEntry = Payment::query()
            ->where('gym_id', $profile->gym_id)
            ->where('metadata->refund_entry', true)
            ->where('metadata->refund_for_payment_id', $payment->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($refundEntry);
        $this->assertSame(-20.0, (float) $refundEntry->amount);
    }

    public function test_refund_errors_are_returned_to_the_console_instead_of_throwing_500s(): void
    {
        [$owner, $profile] = $this->createConsoleScenario();

        $payment = Payment::query()
            ->where('gym_id', $profile->gym_id)
            ->where('user_id', $profile->user_id)
            ->where('payment_provider', 'gocardless')
            ->latest('id')
            ->firstOrFail();

        $payment->update([
            'provider_payment_id' => 'PM_REFUNDABLE_3',
            'status' => 'succeeded',
            'refund_amount' => 0,
        ]);

        $fakePaymentService = new class(app(GoCardlessService::class)) extends PaymentService {
            public function refundPaymentRecord(Payment $payment, float $amount, string $reason, ?User $performedBy = null): Payment
            {
                throw PaymentException::refundFailed('bank rejected refund');
            }
        };

        $this->app->instance(PaymentService::class, $fakePaymentService);

        $response = $this->actingAs($owner)
            ->from(route('gym.payments.gocardless-members.show', $profile))
            ->post(route('gym.payments.gocardless-members.refund', $profile), [
                'payment_id' => $payment->id,
                'amount' => '5.00',
                'reason' => 'Refund attempt',
            ]);

        $response->assertRedirect(route('gym.payments.gocardless-members.show', $profile));
        $response->assertSessionHas('error', 'Refund failed: bank rejected refund');
    }

    /**
     * @param array{user_name?: string} $overrides
     * @return array{0: User, 1: MemberBillingProfile}
     */
    private function createConsoleScenario(array $overrides = []): array
    {
        [$owner, $gym] = $this->createConsoleGymOnly();

        $profile = $this->createBillingProfile($gym, [
            'name' => $overrides['user_name'] ?? 'Jordan Rivers',
            'email' => 'jordan@example.test',
            'plan_name' => 'Flex Monthly',
            'payment_reference' => 'GC-BILL-001',
            'next_billing_date' => '2026-04-11',
        ]);

        return [$owner, $profile];
    }

    /**
     * @return array{0: User, 1: Gym}
     */
    private function createConsoleGymOnly(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'gocardless-console-' . strtolower(fake()->unique()->bothify('????##')),
            'name' => 'GoCardless Console Package',
            'description' => 'Billing-enabled package for console tests',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 79,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'is_active' => true,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        return [$owner, $gym];
    }

    /**
     * @param array{
     *   name: string,
     *   email: string,
     *   plan_name: string,
     *   payment_reference?: string,
     *   next_billing_date?: string,
     *   mandate_status?: string,
     *   subscription_status?: string,
     *   action_required?: bool,
     *   action_reason?: string|null
     * } $overrides
     */
    private function createBillingProfile(Gym $gym, array $overrides): MemberBillingProfile
    {
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'name' => $overrides['name'],
            'first_name' => explode(' ', $overrides['name'])[0],
            'last_name' => trim(str_replace(explode(' ', $overrides['name'])[0], '', $overrides['name'])) ?: 'Member',
            'email' => $overrides['email'],
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => $overrides['plan_name'],
            'price' => 49.99,
            'billing_period' => 'monthly',
            'auto_renew' => true,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'direct_debit',
            'gocardless_mandate_id' => 'MD_' . $member->id,
            'gocardless_subscription_id' => 'SB_' . $member->id,
            'next_billing_date' => $overrides['next_billing_date'] ?? '2026-04-11',
        ]);

        Payment::factory()->forMembership($membership)->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'payment_reference' => $overrides['payment_reference'] ?? 'GC-BILL-' . $member->id,
            'status' => 'succeeded',
            'processed_at' => now()->subDays(4),
            'amount' => 49.99,
        ]);

        return MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_' . $member->id,
            'provider_mandate_id' => 'MD_' . $member->id,
            'provider_subscription_id' => 'SB_' . $member->id,
            'mandate_status' => $overrides['mandate_status'] ?? 'active',
            'subscription_status' => $overrides['subscription_status'] ?? 'active',
            'next_billing_date' => $overrides['next_billing_date'] ?? '2026-04-11',
            'last_successful_payment_at' => now()->subDays(4),
            'action_required' => $overrides['action_required'] ?? false,
            'action_reason' => $overrides['action_reason'] ?? null,
        ]);
    }
}
