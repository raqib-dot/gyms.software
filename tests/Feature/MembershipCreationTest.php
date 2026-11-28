<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\User;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Transaction;
use App\Services\GoCardlessClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ReadsPlansPayload;
use Tests\TestCase;

class MembershipCreationTest extends TestCase
{
    use RefreshDatabase, ReadsPlansPayload;

    #[Test]
    public function user_can_create_membership_plan()
    {
        $gym = $this->createGymWithPlan();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $this->actingAs($user);

        $response = $this->post(route('memberships.plans.store'), [
            'name' => 'Basic Plan',
            'description' => 'A basic membership plan',
            'price' => 29.99,
            'billing_period' => 'monthly',
            'auto_renew' => true,
            'has_class_access' => true,
            'class_bookings_per_period' => 10,
            'is_active' => true,
            'is_visible' => true,
        ]);

        $response->assertRedirect()
                 ->assertSessionHas('success');

        $this->assertDatabaseHas('membership_plans', [
            'gym_id' => $gym->id,
            'name' => 'Basic Plan',
            'price' => 29.99,
        ]);
    }

    #[Test]
    public function creating_a_plan_from_the_react_page_answers_with_json(): void
    {
        $gym = $this->createGymWithPlan();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $response = $this->actingAs($user)->postJson(route('memberships.plans.store'), [
            'name' => 'Weekly',
            'price' => 15.00,
            'billing_period' => 'weekly',
            'is_active' => 1,
            'is_visible' => 1,
        ]);

        $response->assertOk()
            ->assertJson([
                'tone' => 'success',
                'message' => 'Membership plan created successfully.',
            ]);

        $this->assertDatabaseHas('membership_plans', [
            'gym_id' => $gym->id,
            'name' => 'Weekly',
            'slug' => 'weekly',
            'billing_period' => 'weekly',
        ]);
    }

    #[Test]
    public function a_second_plan_with_the_same_name_gets_its_own_slug(): void
    {
        $gym = $this->createGymWithPlan();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $this->actingAs($user);

        foreach (['weekly', 'weekly-2', 'weekly-3'] as $expectedSlug) {
            $this->postJson(route('memberships.plans.store'), [
                'name' => 'Weekly',
                'price' => 15.00,
                'billing_period' => 'weekly',
                'is_active' => 1,
                'is_visible' => 1,
            ])->assertOk();

            $this->assertDatabaseHas('membership_plans', [
                'gym_id' => $gym->id,
                'slug' => $expectedSlug,
            ]);
        }

        // A deleted plan keeps its slug, so the name is still free to reuse.
        MembershipPlan::query()->where('gym_id', $gym->id)->where('slug', 'weekly')->delete();

        $this->postJson(route('memberships.plans.store'), [
            'name' => 'Weekly',
            'price' => 15.00,
            'billing_period' => 'weekly',
            'is_active' => 1,
            'is_visible' => 1,
        ])->assertOk();

        $this->assertDatabaseHas('membership_plans', [
            'gym_id' => $gym->id,
            'slug' => 'weekly-4',
        ]);
    }

    #[Test]
    public function create_plan_view_offers_bi_annual_billing_period(): void
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $response = $this->actingAs($owner)
            ->get(route('memberships.index'))
            ->assertOk();

        $periods = $this->plansPayload($response)['formOptions']['billing_periods'];

        $this->assertContains(
            ['value' => 'bi_annual', 'label' => 'Every 6 months'],
            $periods
        );
    }

    #[Test]
    public function user_can_create_bi_annual_membership_plan(): void
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $this->actingAs($owner);

        $response = $this->post(route('memberships.plans.store'), [
            'name' => 'Six Month Saver',
            'description' => 'Paid every six months',
            'price' => 199.00,
            'billing_period' => 'bi_annual',
            'auto_renew' => true,
            'is_active' => true,
            'is_visible' => true,
        ]);

        $response->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('membership_plans', [
            'gym_id' => $gym->id,
            'name' => 'Six Month Saver',
            'billing_period' => 'bi_annual',
        ]);
    }

    #[Test]
    public function user_can_create_contract_membership_plan_with_joining_fee(): void
    {
        $gym = $this->createGymWithPlan();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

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

        $this->actingAs($user);

        $response = $this->post(route('memberships.plans.store'), [
            'name' => '12 Month Contract',
            'description' => 'Contract plan with joining fee',
            'price' => 39.99,
            'joining_fee' => 25.00,
            'billing_period' => 'monthly',
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
            'auto_renew' => true,
            'has_class_access' => true,
            'is_active' => true,
            'is_visible' => true,
        ]);

        $response->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('membership_plans', [
            'gym_id' => $gym->id,
            'name' => '12 Month Contract',
            'joining_fee' => 25.00,
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
        ]);
    }

    #[Test]
    public function user_can_create_membership_for_member()
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($owner);

        $response = $this->post(route('memberships.store'), [
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'payment_method' => 'card',
        ]);

        $membership = Membership::query()
            ->where('gym_id', $gym->id)
            ->where('user_id', $member->id)
            ->where('membership_plan_id', $plan->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($membership);

        $response->assertRedirect(route('memberships.show', $membership))
            ->assertSessionHas('success');

        $this->assertSame('active', (string) $membership->status);
        $this->assertSame('card', (string) $membership->payment_method);

        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'membership_id' => $membership->id,
            'user_id' => $member->id,
            'payment_method' => 'card',
            'status' => 'succeeded',
            'amount' => $plan->price,
        ]);
    }

    #[Test]
    public function direct_debit_membership_creation_uses_gocardless_hosted_flow_when_connected(): void
    {
        $this->app->instance(GoCardlessClientFactory::class, new FakeMembershipCreationGoCardlessClientFactory);

        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 39.99,
            'billing_period' => 'monthly',
            'auto_renew' => true,
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'sandbox_token',
            'provider_creditor_id' => 'CR_STAFF_CREATE_1',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $this->actingAs($owner);

        $response = $this->post(route('memberships.store'), [
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'payment_method' => 'direct_debit',
        ]);

        $response->assertRedirect('https://pay-sandbox.gocardless.com/flow/staff-membership-1');

        $this->assertDatabaseHas('billing_intents', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'staff_member_purchase',
            'status' => 'pending',
        ]);

        $this->assertDatabaseMissing('memberships', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
        ]);
    }

    #[Test]
    public function direct_debit_membership_creation_requires_a_connected_gocardless_account(): void
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 39.99,
            'billing_period' => 'monthly',
            'auto_renew' => true,
        ]);

        $this->actingAs($owner);

        $response = $this->from(route('memberships.create'))->post(route('memberships.store'), [
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'payment_method' => 'direct_debit',
        ]);

        $response->assertRedirect(route('memberships.create'));
        $response->assertSessionHas('error');

        $this->assertDatabaseMissing('billing_intents', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
        ]);
    }

    #[Test]
    public function membership_can_be_created_via_pos_after_payment(): void
    {
        $gym = $this->createGymWithPlan();
        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 50,
        ]);
        $posLink = $this->createPosLink($gym, $staff);

        $this->actingAs($staff);

        $response = $this->postJson($this->posTransactionsUrl($posLink), [
            'customer_id' => $member->id,
            'items' => [
                [
                    'name' => 'Membership - ' . $plan->name,
                    'item_type' => 'membership',
                    'membership_plan_id' => $plan->id,
                    'quantity' => 1,
                    'unit_price' => 50.00,
                    'tax_rate' => 0,
                ],
            ],
            'payment_method' => 'cash',
            'amount_tendered' => 50.00,
        ], $this->posHeaders($posLink));

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'membership_created' => true,
                'membership_renewed' => false,
            ]);

        $createdMembershipId = $response->json('created_membership_id');
        $this->assertNotNull($createdMembershipId);

        $membership = Membership::query()->where('id', $createdMembershipId)->firstOrFail();
        $this->assertSame('active', $membership->status);
        $this->assertNotNull($membership->last_payment_date);
        $this->assertSame('cash', $membership->payment_method);
        $this->assertFalse((bool) $membership->auto_renew);
        $this->assertSame(now()->addDays(30)->toDateString(), $membership->end_date?->toDateString());

        $this->assertDatabaseHas('transactions', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'staff_id' => $staff->id,
            'membership_id' => $membership->id,
            'status' => 'completed',
            'payment_status' => 'paid',
        ]);

        $transactionId = $response->json('transaction.id');
        $this->assertNotNull($transactionId);

        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'membership_id' => $membership->id,
            'payment_method' => 'cash',
            'status' => 'succeeded',
            'transaction_id' => $transactionId,
        ]);
    }

    #[Test]
    public function weekly_membership_sold_via_pos_sets_7_day_expiry(): void
    {
        $gym = $this->createGymWithPlan();
        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 20,
            'billing_period' => 'weekly',
            'billing_interval' => 1,
            'duration_days' => null,
        ]);
        $posLink = $this->createPosLink($gym, $staff);

        $this->actingAs($staff);

        $response = $this->postJson($this->posTransactionsUrl($posLink), [
            'customer_id' => $member->id,
            'items' => [
                [
                    'name' => 'Membership - ' . $plan->name,
                    'item_type' => 'membership',
                    'membership_plan_id' => $plan->id,
                    'quantity' => 1,
                    'unit_price' => 20.00,
                    'tax_rate' => 0,
                ],
            ],
            'payment_method' => 'cash',
            'amount_tendered' => 20.00,
        ], $this->posHeaders($posLink));

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('membership_created', true);

        $membership = Membership::query()
            ->where('id', (int) $response->json('created_membership_id'))
            ->firstOrFail();

        $this->assertFalse((bool) $membership->auto_renew);
        $this->assertSame(now()->addDays(7)->toDateString(), $membership->end_date?->toDateString());
    }

    #[Test]
    public function bi_annual_membership_sold_via_pos_sets_six_month_expiry(): void
    {
        $gym = $this->createGymWithPlan();
        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 199,
            'billing_period' => 'bi_annual',
            'billing_interval' => 1,
            'duration_days' => null,
        ]);
        $posLink = $this->createPosLink($gym, $staff);

        $this->actingAs($staff);

        $response = $this->postJson($this->posTransactionsUrl($posLink), [
            'customer_id' => $member->id,
            'items' => [
                [
                    'name' => 'Membership - ' . $plan->name,
                    'item_type' => 'membership',
                    'membership_plan_id' => $plan->id,
                    'quantity' => 1,
                    'unit_price' => 199.00,
                    'tax_rate' => 0,
                ],
            ],
            'payment_method' => 'cash',
            'amount_tendered' => 199.00,
        ], $this->posHeaders($posLink));

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('membership_created', true);

        $membership = Membership::query()
            ->where('id', (int) $response->json('created_membership_id'))
            ->firstOrFail();

        $this->assertFalse((bool) $membership->auto_renew);
        $this->assertSame(now()->addMonthsNoOverflow(6)->toDateString(), $membership->end_date?->toDateString());
    }

    #[Test]
    public function per_session_plan_preserves_unlimited_visit_limit_when_left_empty(): void
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        $this->actingAs($owner);

        $response = $this->post(route('memberships.plans.store'), [
            'name' => 'Single Session',
            'price' => 12.00,
            'billing_period' => 'per_session',
            'is_active' => 1,
            'is_visible' => 1,
        ]);

        $response->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('membership_plans', [
            'gym_id' => $gym->id,
            'name' => 'Single Session',
            'billing_period' => 'per_session',
            'auto_renew' => false,
            'duration_days' => null,
            'commitment_type' => MembershipPlan::COMMITMENT_ONE_OFF,
            'minimum_contract_months' => null,
            'visit_limit_per_period' => null,
        ]);
    }

    #[Test]
    public function updating_a_plan_to_one_off_forces_one_off_membership_type(): void
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'billing_period' => 'monthly',
            'commitment_type' => MembershipPlan::COMMITMENT_CONTRACT,
            'minimum_contract_months' => 12,
            'auto_renew' => true,
        ]);

        $this->actingAs($owner);

        $response = $this->put(route('memberships.plans.update', $plan), [
            'name' => $plan->name,
            'description' => $plan->description,
            'price' => $plan->price,
            'joining_fee' => $plan->joining_fee,
            'billing_period' => 'per_session',
            'commitment_type' => MembershipPlan::COMMITMENT_CONTRACT,
            'minimum_contract_months' => 24,
            'is_active' => 1,
            'is_visible' => 1,
        ]);

        $response->assertRedirect()
            ->assertSessionHas('success');

        $plan->refresh();

        $this->assertSame('per_session', (string) $plan->billing_period);
        $this->assertSame(MembershipPlan::COMMITMENT_ONE_OFF, (string) $plan->commitment_type);
        $this->assertNull($plan->minimum_contract_months);
        $this->assertFalse((bool) $plan->auto_renew);
    }

    #[Test]
    public function annual_plan_alias_sets_365_day_expiry_when_sold_via_pos(): void
    {
        $gym = $this->createGymWithPlan();
        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 199,
            'billing_period' => 'annual',
            'billing_interval' => 1,
            'duration_days' => null,
        ]);
        $posLink = $this->createPosLink($gym, $staff);

        $this->actingAs($staff);

        $response = $this->postJson($this->posTransactionsUrl($posLink), [
            'customer_id' => $member->id,
            'items' => [
                [
                    'name' => 'Membership - ' . $plan->name,
                    'item_type' => 'membership',
                    'membership_plan_id' => $plan->id,
                    'quantity' => 1,
                    'unit_price' => 199.00,
                    'tax_rate' => 0,
                ],
            ],
            'payment_method' => 'cash',
            'amount_tendered' => 199.00,
        ], $this->posHeaders($posLink));

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('membership_created', true);

        $membership = Membership::query()
            ->where('id', (int) $response->json('created_membership_id'))
            ->firstOrFail();

        $this->assertFalse((bool) $membership->auto_renew);
        $this->assertSame(now()->addDays(365)->toDateString(), $membership->end_date?->toDateString());
    }

    #[Test]
    public function session_plan_alias_sets_same_day_expiry_when_sold_via_pos(): void
    {
        $gym = $this->createGymWithPlan();
        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 12,
            'billing_period' => 'session',
            'billing_interval' => 1,
            'duration_days' => null,
        ]);
        $posLink = $this->createPosLink($gym, $staff);

        $this->actingAs($staff);

        $response = $this->postJson($this->posTransactionsUrl($posLink), [
            'customer_id' => $member->id,
            'items' => [
                [
                    'name' => 'Membership - ' . $plan->name,
                    'item_type' => 'membership',
                    'membership_plan_id' => $plan->id,
                    'quantity' => 1,
                    'unit_price' => 12.00,
                    'tax_rate' => 0,
                ],
            ],
            'payment_method' => 'cash',
            'amount_tendered' => 12.00,
        ], $this->posHeaders($posLink));

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('membership_created', true);

        $membership = Membership::query()
            ->where('id', (int) $response->json('created_membership_id'))
            ->firstOrFail();

        $this->assertFalse((bool) $membership->auto_renew);
        $this->assertSame(now()->toDateString(), $membership->end_date?->toDateString());
        $this->assertFalse($membership->isExpired());
        $this->assertTrue($membership->canAccessNow());
    }

    #[Test]
    public function membership_creation_requires_valid_user()
    {
        $gym = $this->createGymWithPlan();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($user);

        $response = $this->post(route('memberships.store'), [
            'user_id' => 999, // Non-existent user
            'membership_plan_id' => $plan->id,
            'payment_method' => 'card',
        ]);

        $response->assertRedirect()
                 ->assertSessionHas('error');
    }

    #[Test]
    public function membership_creation_requires_valid_plan()
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $this->actingAs($owner);

        $response = $this->post(route('memberships.store'), [
            'user_id' => $member->id,
            'membership_plan_id' => 999, // Non-existent plan
            'payment_method' => 'card',
        ]);

        $response->assertRedirect()
                 ->assertSessionHas('error');
    }

    #[Test]
    public function membership_creation_validates_payment_method()
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($owner);

        $response = $this->post(route('memberships.store'), [
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'payment_method' => 'invalid',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseMissing('memberships', [
            'user_id' => $member->id,
        ]);
    }

    #[Test]
    public function push_to_account_creates_pending_membership_without_payment(): void
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'price' => 40]);

        $this->actingAs($owner);

        $response = $this->post(route('memberships.store'), [
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'payment_method' => 'push_account',
        ]);

        $membership = Membership::query()->where('user_id', $member->id)->latest('id')->first();

        $this->assertNotNull($membership);
        $response->assertRedirect(route('memberships.show', $membership))
            ->assertSessionHas('success');

        $this->assertSame(Membership::STATUS_PENDING, $membership->status);
        $this->assertDatabaseMissing('payments', ['membership_id' => $membership->id]);
        $this->assertDatabaseMissing('transactions', ['membership_id' => $membership->id]);
    }

    #[Test]
    public function push_to_till_queues_pending_recall_for_pos(): void
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'price' => 40]);

        $this->actingAs($owner);

        $response = $this->post(route('memberships.store'), [
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'payment_method' => 'push_till',
        ]);

        $membership = Membership::query()->where('user_id', $member->id)->latest('id')->first();

        $this->assertNotNull($membership);
        $response->assertRedirect(route('memberships.show', $membership))
            ->assertSessionHas('success');

        $this->assertSame(Membership::STATUS_AWAITING_RECEPTION_PAYMENT, $membership->status);
        $this->assertDatabaseMissing('payments', ['membership_id' => $membership->id]);

        $this->assertDatabaseHas('transactions', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'staff_id' => $owner->id,
            'membership_id' => $membership->id,
            'source' => 'kiosk_pending_recall',
            'status' => 'awaiting_reception_payment',
            'payment_status' => 'pending',
            'total_amount' => 40,
        ]);
    }

    #[Test]
    public function pushed_till_membership_activates_when_paid_at_pos(): void
    {
        $gym = $this->createGymWithPlan();
        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'price' => 40]);
        $posLink = $this->createPosLink($gym, $owner);

        $this->actingAs($owner);

        $this->post(route('memberships.store'), [
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'payment_method' => 'push_till',
        ]);

        $membership = Membership::query()->where('user_id', $member->id)->latest('id')->firstOrFail();
        $recall = Transaction::query()->where('membership_id', $membership->id)->firstOrFail();

        $response = $this->postJson($this->posTransactionsUrl($posLink), [
            'recall_transaction_id' => $recall->id,
            'payment_method' => 'cash',
            'amount_tendered' => 40.00,
        ], $this->posHeaders($posLink));

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'membership_activated' => true,
            ]);

        $membership->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertSame('cash', $membership->payment_method);

        $this->assertDatabaseHas('transactions', [
            'id' => $recall->id,
            'payment_status' => 'paid',
        ]);

        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'membership_id' => $membership->id,
            'payment_method' => 'cash',
            'status' => 'succeeded',
        ]);
    }

    private function createGymWithPlan(): Gym
    {
        return Gym::factory()->create([
            'gym_package_id' => $this->createPackage()->id,
        ]);
    }

    private function createPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'membership-test-' . uniqid(),
            'name' => 'Membership test package',
            'description' => 'Membership test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'epos' => true,
                'kiosk' => true,
                'reports' => true,
            ],
            'limits' => [],
        ]);
    }

    private function createPosLink(Gym $gym, User $staff): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => $staff->id,
        ]);
    }

    private function posTransactionsUrl(KioskLink $link): string
    {
        return '/api/kiosk/' . (string) $link->token() . '/pos/transactions';
    }

    /**
     * @return array<string, string>
     */
    private function posHeaders(KioskLink $link): array
    {
        return [
            'X-Kiosk-Secret' => (string) $link->secret(),
        ];
    }
}

class FakeMembershipCreationGoCardlessClientFactory extends GoCardlessClientFactory
{
    public function makeForConnection(GymPaymentConnection $connection): object
    {
        return new class {
            public function billingRequests(): object
            {
                return new class {
                    public function create(array $payload): object
                    {
                        return (object) [
                            'id' => 'BRQ_STAFF_MEMBERSHIP_1',
                        ];
                    }
                };
            }

            public function billingRequestFlows(): object
            {
                return new class {
                    public function create(array $payload): object
                    {
                        return (object) [
                            'id' => 'BRF_STAFF_MEMBERSHIP_1',
                            'authorisation_url' => 'https://pay-sandbox.gocardless.com/flow/staff-membership-1',
                            'expires_at' => now()->addDays(7)->toIso8601String(),
                        ];
                    }
                };
            }
        };
    }
}
