<?php

namespace Tests\Unit;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\MemberBillingProfile;
use App\Models\Payment;
use App\Models\User;
use App\Services\GoCardlessBillingService;
use App\Services\GoCardlessClientFactory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class GoCardlessBillingServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_gym_payment_connection_belongs_to_a_gym_and_is_unique_per_provider(): void
    {
        $class = 'App\\Models\\GymPaymentConnection';

        if (!$this->assertBillingModelAndTableExist($class, 'gym_payment_connections')) {
            return;
        }

        $gym = Gym::factory()->create();

        $connection = $class::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acc_123',
            'provider_organisation_id' => 'org_123',
            'provider_creditor_id' => 'cr_123',
            'access_token' => 'secret_token',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $this->assertSame($gym->id, $connection->gym_id);
        $this->assertSame('gocardless', $connection->provider);
        $this->assertTrue($connection->gym->is($gym));

        $this->expectException(QueryException::class);

        $class::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'live',
            'status' => 'connected',
            'provider_account_id' => 'acc_456',
            'access_token' => 'other_secret_token',
        ]);
    }

    public function test_member_billing_profile_keeps_recurring_state_separate_from_memberships(): void
    {
        $class = 'App\\Models\\MemberBillingProfile';

        if (!$this->assertBillingModelAndTableExist($class, 'member_billing_profiles')) {
            return;
        }

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'payment_method' => 'card',
            'gocardless_subscription_id' => null,
            'gocardless_mandate_id' => null,
        ]);

        $profile = $class::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU123',
            'provider_mandate_id' => 'MD123',
            'provider_subscription_id' => 'SB123',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
            'next_billing_date' => now()->addMonth()->toDateString(),
            'last_successful_payment_at' => now()->subDay(),
        ]);

        $this->assertSame($member->id, $profile->user_id);
        $this->assertSame('MD123', $profile->provider_mandate_id);
        $this->assertSame('SB123', $profile->provider_subscription_id);
        $this->assertNull($membership->fresh()->gocardless_mandate_id);
        $this->assertNull($membership->fresh()->gocardless_subscription_id);
    }

    public function test_billing_intent_tracks_flow_type_and_targets_user_membership_and_plan(): void
    {
        $class = 'App\\Models\\BillingIntent';

        if (!$this->assertBillingModelAndTableExist($class, 'billing_intents')) {
            return;
        }

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
        ]);

        $intent = $class::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'mandate_only',
            'status' => 'pending',
            'amount' => 39.99,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BR123',
            'provider_flow_id' => 'BRF123',
            'return_host' => 'flex-fitness.gyms.software',
            'expires_at' => now()->addHour(),
            'metadata' => [
                'surface' => 'member_portal',
            ],
        ]);

        $this->assertSame('mandate_only', $intent->flow_type);
        $this->assertSame('gocardless', $intent->provider);
        $this->assertSame($member->id, $intent->user_id);
        $this->assertSame($membership->id, $intent->membership_id);
        $this->assertSame($plan->id, $intent->membership_plan_id);
        $this->assertSame('BR123', $intent->provider_billing_request_id);
        $this->assertSame('BRF123', $intent->provider_flow_id);
        $this->assertNotEmpty($intent->uuid);
    }

    public function test_paid_up_member_starts_a_mandate_only_intent(): void
    {
        if (!$this->assertBillingServiceExists()) {
            return;
        }

        [$membership, $factory] = $this->makeRecurringMembershipScenario([
            'status' => Membership::STATUS_ACTIVE,
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);
        $membership->user->update([
            'first_name' => 'Casey',
            'last_name' => 'Mason',
            'email' => 'casey.mason@example.test',
            'address_line_1' => '12 High Street',
            'address_line_2' => 'Flat 3',
            'city' => 'London',
            'postcode' => 'SW1A 1AA',
            'county' => 'Greater London',
            'country' => 'United Kingdom',
        ]);

        $intent = $this->makeBillingService($factory)->startMemberSwitchToDirectDebit($membership, 'flex-fitness.gyms.software');

        $this->assertSame('mandate_only', $intent->flow_type);
        $this->assertSame('0.00', $intent->amount);
        $this->assertSame('BRQ_TEST_1', $intent->provider_billing_request_id);
        $this->assertSame('BRF_TEST_1', $intent->provider_flow_id);
        $this->assertSame('flex-fitness.gyms.software', $intent->return_host);
        $this->assertCount(1, $factory->billingRequestPayloads);
        $this->assertArrayNotHasKey('payment_request', $factory->billingRequestPayloads[0]);
        $mandateDescription = (string) data_get($factory->billingRequestPayloads[0], 'mandate_request.description', '');
        $this->assertStringContainsString('Direct Debit', $mandateDescription);
        $this->assertStringContainsString((string) $membership->membershipPlan?->name, $mandateDescription);
        $this->assertStringContainsString('GBP 49.99', $mandateDescription);
        $this->assertCount(1, $factory->billingRequestFlowPayloads);
        $this->assertSame('Casey', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.given_name'));
        $this->assertSame('Mason', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.family_name'));
        $this->assertSame('casey.mason@example.test', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.email'));
        $this->assertSame('12 High Street', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.address_line1'));
        $this->assertSame('Flat 3', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.address_line2'));
        $this->assertSame('London', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.city'));
        $this->assertSame('SW1A 1AA', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.postal_code'));
        $this->assertSame('Greater London', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.region'));
        $this->assertSame('GB', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.country_code'));
    }

    public function test_overdue_member_starts_a_payment_plus_mandate_renewal_intent(): void
    {
        if (!$this->assertBillingServiceExists()) {
            return;
        }

        [$membership, $factory] = $this->makeRecurringMembershipScenario([
            'status' => Membership::STATUS_EXPIRED,
            'end_date' => now()->subDay()->toDateString(),
            'next_billing_date' => now()->subDay()->toDateString(),
        ]);

        $intent = $this->makeBillingService($factory)->startMemberRenewal($membership, 'flex-fitness.gyms.software');

        $this->assertSame('renewal_payment_and_mandate', $intent->flow_type);
        $this->assertSame('49.99', $intent->amount);
        $this->assertSame('BRQ_TEST_1', $intent->provider_billing_request_id);
        $this->assertArrayHasKey('payment_request', $factory->billingRequestPayloads[0]);
        $this->assertSame(4999, data_get($factory->billingRequestPayloads[0], 'payment_request.amount'));
        $paymentDescription = (string) data_get($factory->billingRequestPayloads[0], 'payment_request.description', '');
        $this->assertStringContainsStringIgnoringCase('renewal', $paymentDescription);
        $this->assertStringContainsString((string) $membership->membershipPlan?->name, $paymentDescription);
        $this->assertStringContainsString('GBP 49.99', $paymentDescription);
    }

    public function test_public_plan_purchase_prefills_customer_details_and_describes_payment(): void
    {
        if (!$this->assertBillingServiceExists()) {
            return;
        }

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'first_name' => 'Jordan',
            'last_name' => 'Rivers',
            'email' => 'jordan@example.test',
            'address_line_1' => '1 High Street',
            'address_line_2' => 'Apartment 4',
            'city' => 'London',
            'county' => 'Greater London',
            'postcode' => 'SW1A 1AA',
            'country' => 'United Kingdom',
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Student Unlimited',
            'price' => 39.99,
            'billing_period' => 'monthly',
            'auto_renew' => true,
        ]);
        $factory = new FakeGoCardlessClientFactory;
        $this->createConnectedConnection($gym);

        $intent = $this->makeBillingService($factory)->startPublicMembershipPurchase($gym, $member, $plan, 'flex-fitness.gyms.software');

        $this->assertSame('new_member_purchase', $intent->flow_type);
        $this->assertSame('39.99', $intent->amount);
        $this->assertCount(1, $factory->billingRequestPayloads);
        $paymentDescription = (string) data_get($factory->billingRequestPayloads[0], 'payment_request.description', '');
        $this->assertStringContainsString('Student Unlimited', $paymentDescription);
        $this->assertStringContainsString('GBP 39.99', $paymentDescription);
        $this->assertCount(1, $factory->billingRequestFlowPayloads);
        $this->assertSame('Jordan', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.given_name'));
        $this->assertSame('Rivers', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.family_name'));
        $this->assertSame('jordan@example.test', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.email'));
        $this->assertSame('1 High Street', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.address_line1'));
        $this->assertSame('Apartment 4', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.address_line2'));
        $this->assertSame('London', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.city'));
        $this->assertSame('Greater London', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.region'));
        $this->assertSame('SW1A 1AA', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.postal_code'));
        $this->assertSame('GB', data_get($factory->billingRequestFlowPayloads[0], 'prefilled_customer.country_code'));
    }

    public function test_advanced_gocardless_features_are_applied_to_billing_request_and_subscription_payloads(): void
    {
        if (!$this->assertBillingServiceExists()) {
            return;
        }

        config()->set('services.gocardless.app_fees_enabled', true);
        config()->set('services.gocardless.app_fee_percent', 10);
        config()->set('services.gocardless.app_fee_fixed_minor', 0);
        config()->set('services.gocardless.app_fee_max_minor', 0);
        config()->set('services.gocardless.success_plus_enabled', true);
        config()->set('services.gocardless.protect_plus_enabled', true);
        config()->set('services.gocardless.protect_plus_mandate_verify', 'minimum');

        [$membership, $factory] = $this->makeRecurringMembershipScenario([
            'status' => Membership::STATUS_EXPIRED,
            'end_date' => now()->subDay()->toDateString(),
            'next_billing_date' => now()->subDay()->toDateString(),
        ]);

        $service = $this->makeBillingService($factory);
        $intent = $service->startMemberRenewal($membership, 'flex-fitness.gyms.software');

        $this->assertCount(1, $factory->billingRequestPayloads);
        $payload = $factory->billingRequestPayloads[0];

        $this->assertSame(500, (int) data_get($payload, 'payment_request.app_fee'));
        $this->assertSame('minimum', (string) data_get($payload, 'mandate_request.verify'));

        $service->completeBillingIntent($intent, [
            'provider_customer_id' => 'CU_ADV_1',
            'provider_mandate_id' => 'MD_ADV_1',
            'mandate_status' => 'active',
        ]);

        $this->assertCount(1, $factory->subscriptionPayloads);
        $subscriptionPayload = $factory->subscriptionPayloads[0];

        $this->assertSame(500, (int) data_get($subscriptionPayload, 'app_fee'));
        $this->assertTrue((bool) data_get($subscriptionPayload, 'retry_if_possible', false));
    }

    public function test_one_off_public_plan_purchase_uses_instant_bank_pay_payload_without_mandate_request(): void
    {
        if (!$this->assertBillingServiceExists()) {
            return;
        }

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'first_name' => 'Jordan',
            'last_name' => 'Rivers',
            'email' => 'jordan.oneoff@example.test',
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Single Session',
            'price' => 18.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);
        $factory = new FakeGoCardlessClientFactory;
        $this->createConnectedConnection($gym);

        $intent = $this->makeBillingService($factory)->startPublicMembershipPurchase($gym, $member, $plan, 'flex-fitness.gyms.software');

        $this->assertSame('new_member_purchase', $intent->flow_type);
        $this->assertSame('18.00', $intent->amount);
        $this->assertCount(1, $factory->billingRequestPayloads);
        $this->assertArrayHasKey('payment_request', $factory->billingRequestPayloads[0]);
        $this->assertArrayNotHasKey('mandate_request', $factory->billingRequestPayloads[0]);
        $this->assertArrayNotHasKey('fallback_enabled', $factory->billingRequestPayloads[0]);
        $this->assertSame(1800, data_get($factory->billingRequestPayloads[0], 'payment_request.amount'));
    }

    public function test_new_public_membership_purchase_starts_a_purchase_intent(): void
    {
        if (!$this->assertBillingServiceExists()) {
            return;
        }

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 29.99,
            'auto_renew' => true,
        ]);
        $factory = new FakeGoCardlessClientFactory;
        $this->createConnectedConnection($gym);

        $intent = $this->makeBillingService($factory)->startPublicMembershipPurchase($gym, $member, $plan, 'flex-fitness.gyms.software');

        $this->assertSame('new_member_purchase', $intent->flow_type);
        $this->assertSame('29.99', $intent->amount);
        $this->assertSame($member->id, $intent->user_id);
        $this->assertSame($plan->id, $intent->membership_plan_id);
    }

    public function test_completing_a_recurring_intent_creates_a_subscription_and_billing_profile(): void
    {
        if (!$this->assertBillingServiceExists()) {
            return;
        }

        [$membership, $factory] = $this->makeRecurringMembershipScenario([
            'status' => Membership::STATUS_PENDING,
        ]);

        $intent = \App\Models\BillingIntent::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $membership->membership_plan_id,
            'provider' => 'gocardless',
            'flow_type' => 'renewal_payment_and_mandate',
            'status' => 'pending',
            'amount' => 49.99,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_TEST_1',
            'provider_flow_id' => 'BRF_TEST_1',
        ]);

        $completed = $this->makeBillingService($factory)->completeBillingIntent($intent, [
            'provider_customer_id' => 'CU_TEST_1',
            'provider_mandate_id' => 'MD_TEST_1',
            'mandate_status' => 'active',
        ]);

        $profile = MemberBillingProfile::query()
            ->where('gym_id', $membership->gym_id)
            ->where('user_id', $membership->user_id)
            ->where('provider', 'gocardless')
            ->first();

        $this->assertNotNull($profile);
        $this->assertSame('CU_TEST_1', $profile->provider_customer_id);
        $this->assertSame('MD_TEST_1', $profile->provider_mandate_id);
        $this->assertSame('SB_TEST_1', $profile->provider_subscription_id);
        $this->assertSame('completed', $completed->status);
        $this->assertCount(1, $factory->subscriptionPayloads);
        // The first payment is recorded, but only payments.confirmed marks it paid.
        $this->assertDatabaseHas('payments', [
            'membership_id' => $membership->id,
            'payment_provider' => 'gocardless',
            'status' => 'pending',
        ]);
        $this->assertSame('MD_TEST_1', $membership->fresh()->gocardless_mandate_id);
        $this->assertSame('SB_TEST_1', $membership->fresh()->gocardless_subscription_id);
    }

    public function test_completing_a_bi_annual_recurring_intent_creates_a_six_month_subscription(): void
    {
        if (!$this->assertBillingServiceExists()) {
            return;
        }

        [$membership, $factory] = $this->makeRecurringMembershipScenario([
            'status' => Membership::STATUS_PENDING,
        ]);
        $membership->membershipPlan->forceFill([
            'billing_period' => 'bi_annual',
            'billing_interval' => 1,
        ])->save();

        $intent = \App\Models\BillingIntent::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $membership->membership_plan_id,
            'provider' => 'gocardless',
            'flow_type' => 'renewal_payment_and_mandate',
            'status' => 'pending',
            'amount' => 49.99,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_TEST_1',
            'provider_flow_id' => 'BRF_TEST_1',
        ]);

        $this->makeBillingService($factory)->completeBillingIntent($intent, [
            'provider_customer_id' => 'CU_TEST_6',
            'provider_mandate_id' => 'MD_TEST_6',
            'mandate_status' => 'active',
        ]);

        $this->assertCount(1, $factory->subscriptionPayloads);
        $subscriptionPayload = $factory->subscriptionPayloads[0];
        $this->assertSame('monthly', data_get($subscriptionPayload, 'interval_unit'));
        $this->assertSame(6, (int) data_get($subscriptionPayload, 'interval'));
    }

    public function test_completing_recurring_mandate_only_intent_creates_subscription_even_when_membership_auto_renew_is_false(): void
    {
        if (!$this->assertBillingServiceExists()) {
            return;
        }

        [$membership, $factory] = $this->makeRecurringMembershipScenario([
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => false,
            'payment_method' => 'card',
            'next_billing_date' => now()->addWeek()->toDateString(),
        ]);

        $intent = \App\Models\BillingIntent::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $membership->membership_plan_id,
            'provider' => 'gocardless',
            'flow_type' => 'mandate_only',
            'status' => 'pending',
            'amount' => 0,
            'currency' => 'GBP',
        ]);

        $this->makeBillingService($factory)->completeBillingIntent($intent, [
            'provider_customer_id' => 'CU_TEST_3',
            'provider_mandate_id' => 'MD_TEST_3',
            'mandate_status' => 'active',
        ]);

        $profile = MemberBillingProfile::query()
            ->where('gym_id', $membership->gym_id)
            ->where('user_id', $membership->user_id)
            ->where('provider', 'gocardless')
            ->first();

        $this->assertNotNull($profile);
        $this->assertSame('SB_TEST_1', $profile->provider_subscription_id);
        $this->assertCount(1, $factory->subscriptionPayloads);
        $this->assertSame('SB_TEST_1', $membership->fresh()->gocardless_subscription_id);
        $this->assertTrue((bool) $membership->fresh()->auto_renew);
    }

    public function test_completing_a_non_recurring_intent_does_not_create_a_subscription(): void
    {
        if (!$this->assertBillingServiceExists()) {
            return;
        }

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 12.50,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_PENDING,
            'payment_method' => 'card',
            'auto_renew' => false,
        ]);
        $factory = new FakeGoCardlessClientFactory;
        $this->createConnectedConnection($gym);

        $intent = \App\Models\BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 12.50,
            'currency' => 'GBP',
        ]);

        $this->makeBillingService($factory)->completeBillingIntent($intent, [
            'provider_customer_id' => 'CU_TEST_2',
            'provider_mandate_id' => 'MD_TEST_2',
            'mandate_status' => 'active',
        ]);

        $profile = MemberBillingProfile::query()
            ->where('gym_id', $gym->id)
            ->where('user_id', $member->id)
            ->where('provider', 'gocardless')
            ->first();

        $this->assertNotNull($profile);
        $this->assertNull($profile->provider_subscription_id);
        $this->assertCount(0, $factory->subscriptionPayloads);
    }

    private function assertBillingModelAndTableExist(string $class, string $table): bool
    {
        $classExists = class_exists($class);
        $tableExists = Schema::hasTable($table);

        $this->assertTrue($classExists, sprintf('Expected billing model [%s] to exist.', $class));
        $this->assertTrue($tableExists, sprintf('Expected billing table [%s] to exist.', $table));

        return $classExists && $tableExists;
    }

    private function assertBillingServiceExists(): bool
    {
        $class = GoCardlessBillingService::class;
        $classExists = class_exists($class);

        $this->assertTrue($classExists, sprintf('Expected billing service [%s] to exist.', $class));

        return $classExists;
    }

    /**
     * @param array<string, mixed> $membershipOverrides
     * @return array{0: Membership, 1: FakeGoCardlessClientFactory}
     */
    private function makeRecurringMembershipScenario(array $membershipOverrides = []): array
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 49.99,
            'billing_period' => 'monthly',
            'auto_renew' => true,
        ]);
        $membership = Membership::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'auto_renew' => true,
            'next_billing_date' => now()->addMonth()->toDateString(),
        ], $membershipOverrides));

        $factory = new FakeGoCardlessClientFactory;
        $this->createConnectedConnection($gym);

        return [$membership, $factory];
    }

    private function createConnectedConnection(Gym $gym): GymPaymentConnection
    {
        return GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_creditor_id' => 'CR_TEST_1',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }

    private function makeBillingService(FakeGoCardlessClientFactory $factory): GoCardlessBillingService
    {
        return new GoCardlessBillingService($factory);
    }
}

class FakeGoCardlessClientFactory extends GoCardlessClientFactory
{
    /** @var array<int, array<string, mixed>> */
    public array $billingRequestPayloads = [];

    /** @var array<int, array<string, mixed>> */
    public array $billingRequestFlowPayloads = [];

    /** @var array<int, array<string, mixed>> */
    public array $subscriptionPayloads = [];

    public function makeForConnection(GymPaymentConnection $connection): object
    {
        return new FakeGoCardlessMerchantClient($this);
    }
}

class FakeGoCardlessMerchantClient
{
    public function __construct(
        private readonly FakeGoCardlessClientFactory $factory
    ) {}

    public function billingRequests(): object
    {
        return new class ($this->factory) {
            public function __construct(private readonly FakeGoCardlessClientFactory $factory) {}

            public function create(array $payload): object
            {
                $this->factory->billingRequestPayloads[] = $payload['params'] ?? [];

                return (object) [
                    'id' => 'BRQ_TEST_' . count($this->factory->billingRequestPayloads),
                ];
            }
        };
    }

    public function billingRequestFlows(): object
    {
        return new class ($this->factory) {
            public function __construct(private readonly FakeGoCardlessClientFactory $factory) {}

            public function create(array $payload): object
            {
                $this->factory->billingRequestFlowPayloads[] = $payload['params'] ?? [];

                return (object) [
                    'id' => 'BRF_TEST_' . count($this->factory->billingRequestFlowPayloads),
                    'authorisation_url' => 'https://pay-sandbox.gocardless.com/flow/' . count($this->factory->billingRequestFlowPayloads),
                    'expires_at' => now()->addDays(7)->toIso8601String(),
                ];
            }
        };
    }

    public function subscriptions(): object
    {
        return new class ($this->factory) {
            public function __construct(private readonly FakeGoCardlessClientFactory $factory) {}

            public function create(array $payload): object
            {
                $this->factory->subscriptionPayloads[] = $payload['params'] ?? [];

                return (object) [
                    'id' => 'SB_TEST_' . count($this->factory->subscriptionPayloads),
                    'status' => 'active',
                    'next_payment_date' => now()->addMonth()->toDateString(),
                ];
            }
        };
    }
}
