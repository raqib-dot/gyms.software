<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AdminGymController;
use App\Models\Gym;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\GoCardlessBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Mockery;
use Tests\TestCase;

/**
 * Platform admin screens that used to change money or chase owners without
 * doing it: a status written straight onto a membership left its Direct
 * Debit running, and the onboarding reminder buttons said "sent" when
 * nothing was sent.
 */
class AdminPlatformAdminSafetyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        Mail::fake();
        Notification::fake();
    }

    public function test_cancelling_from_edit_user_stops_the_direct_debit_and_cancels_the_membership(): void
    {
        [$admin, $member, $membership, $profile] = $this->directDebitMember();

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()->andReturnUsing(
            function ($gym, MemberBillingProfile $profile): void {
                $profile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();
            }
        );
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $payload = $this->formPayload($admin, $member);
        $payload['membership_status'] = Membership::STATUS_CANCELLED;

        $this->actingAs($admin)
            ->putJson(route('admin.users.update', $member), $payload)
            ->assertOk()
            ->assertJson(['success' => true]);

        $fresh = $membership->fresh();
        $this->assertSame(Membership::STATUS_CANCELLED, $fresh->status);
        $this->assertNotNull($fresh->cancelled_at);
        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
    }

    public function test_a_cancel_whose_direct_debit_cannot_be_stopped_changes_nothing(): void
    {
        [$admin, $member, $membership, $profile] = $this->directDebitMember();

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()
            ->andThrow(new \RuntimeException('GoCardless is not connected for this gym.'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $payload = $this->formPayload($admin, $member);
        $payload['membership_status'] = Membership::STATUS_CANCELLED;
        $payload['first_name'] = 'Changed';

        $response = $this->actingAs($admin)
            ->putJson(route('admin.users.update', $member), $payload)
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        $this->assertStringContainsString('has not been cancelled', (string) $response->json('message'));
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->fresh()->status);
        $this->assertTrue((bool) $membership->fresh()->auto_renew);
        $this->assertSame('active', $profile->fresh()->subscription_status);
        // Refused before anything was saved, so support finds the account as it was.
        $this->assertNotSame('Changed', $member->fresh()->first_name);
    }

    public function test_changing_the_plan_from_edit_user_stops_the_direct_debit_and_moves_the_price(): void
    {
        [$admin, $member, $membership, $profile] = $this->directDebitMember();
        $oldPlanId = (int) $membership->membership_plan_id;
        $dearer = MembershipPlan::factory()->create([
            'gym_id' => $membership->gym_id,
            'price' => 50,
            'billing_period' => 'monthly',
            'is_active' => true,
            'is_visible' => true,
        ]);
        // A change booked earlier must not come back and undo this one.
        $membership->forceFill([
            'pending_plan_id' => $oldPlanId,
            'plan_change_effective_date' => now()->addDays(10)->toDateString(),
        ])->save();

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()->andReturnUsing(
            function ($gym, MemberBillingProfile $profile): void {
                $profile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();
            }
        );
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $payload = $this->formPayload($admin, $member);
        $payload['membership_plan_id'] = $dearer->id;

        $this->actingAs($admin)
            ->putJson(route('admin.users.update', $member), $payload)
            ->assertOk()
            ->assertJson(['success' => true]);

        $fresh = $membership->fresh();
        $this->assertSame((int) $dearer->id, (int) $fresh->membership_plan_id);
        $this->assertSame(50.0, (float) $fresh->price_paid);
        $this->assertSame($oldPlanId, (int) $fresh->previous_plan_id);
        $this->assertNull($fresh->pending_plan_id);
        $this->assertNull($fresh->plan_change_effective_date);
        // The old subscription no longer collects the old price.
        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
    }

    public function test_a_plan_change_whose_direct_debit_cannot_be_stopped_changes_nothing(): void
    {
        [$admin, $member, $membership, $profile] = $this->directDebitMember();
        $oldPlanId = (int) $membership->membership_plan_id;
        $dearer = MembershipPlan::factory()->create([
            'gym_id' => $membership->gym_id,
            'price' => 50,
            'billing_period' => 'monthly',
            'is_active' => true,
            'is_visible' => true,
        ]);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()
            ->andThrow(new \RuntimeException('GoCardless is not connected for this gym.'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $payload = $this->formPayload($admin, $member);
        $payload['membership_plan_id'] = $dearer->id;
        $payload['first_name'] = 'Changed';

        $response = $this->actingAs($admin)
            ->putJson(route('admin.users.update', $member), $payload)
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        $this->assertStringContainsString('the plan has not been changed', (string) $response->json('message'));
        $fresh = $membership->fresh();
        $this->assertSame($oldPlanId, (int) $fresh->membership_plan_id);
        $this->assertSame(30.0, (float) $fresh->price_paid);
        $this->assertSame('active', $profile->fresh()->subscription_status);
        // Refused before anything was saved, so support finds the account as it was.
        $this->assertNotSame('Changed', $member->fresh()->first_name);
    }

    public function test_gender_and_plan_can_still_be_corrected_in_one_save(): void
    {
        [$admin, $member, $membership] = $this->directDebitMember();
        $member->forceFill(['gender' => 'Male'])->save();
        // Same price and period, so the Direct Debit carries on as it is.
        $womenOnly = MembershipPlan::factory()->create([
            'gym_id' => $membership->gym_id,
            'price' => 30,
            'billing_period' => 'monthly',
            'is_active' => true,
            'is_visible' => true,
            'audience' => MembershipPlan::AUDIENCE_WOMEN,
        ]);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldNotReceive('cancelSubscriptionForProfile');
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $payload = $this->formPayload($admin, $member);
        $payload['gender'] = 'Female';
        $payload['membership_plan_id'] = $womenOnly->id;

        $this->actingAs($admin)
            ->putJson(route('admin.users.update', $member), $payload)
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame('Female', $member->fresh()->gender);
        $this->assertSame((int) $womenOnly->id, (int) $membership->fresh()->membership_plan_id);
    }

    public function test_paused_and_expired_can_no_longer_be_written_onto_a_membership(): void
    {
        [$admin, $member, $membership] = $this->directDebitMember();

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldNotReceive('cancelSubscriptionForProfile');
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        foreach ([Membership::STATUS_PAUSED, Membership::STATUS_EXPIRED] as $status) {
            $payload = $this->formPayload($admin, $member);
            $payload['membership_status'] = $status;

            $this->actingAs($admin)
                ->putJson(route('admin.users.update', $member), $payload)
                ->assertStatus(422)
                ->assertJsonValidationErrors('membership_status');

            $this->assertSame(Membership::STATUS_ACTIVE, $membership->fresh()->status);
        }

        $statuses = collect($this->actingAs($admin)->get(route('admin.users.edit', $member))
            ->assertOk()
            ->viewData('adminUserEditPayload')['options']['membershipStatuses'])
            ->pluck('value')
            ->all();

        $this->assertSame([Membership::STATUS_ACTIVE, Membership::STATUS_CANCELLED], $statuses);
    }

    public function test_saving_edit_user_unchanged_leaves_the_membership_alone(): void
    {
        [$admin, $member, $membership, $profile] = $this->directDebitMember();

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldNotReceive('cancelSubscriptionForProfile');
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $nextBilling = $membership->next_billing_date?->toDateString();

        $payload = $this->formPayload($admin, $member);
        // An older page still posts the renewal date. It is not a column.
        $payload['membership_renewal_date'] = '2030-01-01';

        $this->actingAs($admin)
            ->putJson(route('admin.users.update', $member), $payload)
            ->assertOk();

        $fresh = $membership->fresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $fresh->status);
        $this->assertSame($nextBilling, $fresh->next_billing_date?->toDateString());
        $this->assertSame('active', $profile->fresh()->subscription_status);
    }

    public function test_onboarding_reminder_and_domain_email_buttons_say_nothing_was_sent(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create();
        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'onboarding_completed_at' => null,
            'account_status' => null,
        ]);

        $this->actingAs($admin)
            ->postJson('/api/super-admin/gyms/'.$gym->id.'/onboarding/send-reminder')
            ->assertStatus(422)
            ->assertJsonPath('message', AdminGymController::ONBOARDING_EMAILS_NOT_AVAILABLE);

        $this->actingAs($admin)
            ->postJson('/api/super-admin/gyms/onboarding/send-reminder', ['gym_ids' => [$gym->id]])
            ->assertStatus(422)
            ->assertJsonPath('affected_count', 0);

        $this->actingAs($admin)
            ->postJson('/api/super-admin/gyms/onboarding/resend-domain-instructions', ['gym_ids' => [$gym->id]])
            ->assertStatus(422)
            ->assertJsonPath('message', AdminGymController::ONBOARDING_EMAILS_NOT_AVAILABLE);

        // Nothing is stamped as if the owner had been chased.
        $this->assertNull(data_get($gym->fresh()->settings, 'onboarding.actions.send_reminder'));
        $this->assertNull(data_get($gym->fresh()->settings, 'onboarding.actions.domain_instructions'));
        Mail::assertNothingSent();
    }

    /**
     * @return array{0: User, 1: User, 2: Membership, 3: MemberBillingProfile}
     */
    private function directDebitMember(): array
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['is_active' => true, 'timezone' => 'UTC']);
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'first_name' => 'Original']);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'is_active' => true,
            'is_visible' => true,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'payment_method' => 'direct_debit',
            'price_paid' => 30,
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => null,
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);

        $profile = MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_ADMIN_1',
            'provider_mandate_id' => 'MD_ADMIN_1',
            'provider_subscription_id' => 'SB_ADMIN_1',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
            'next_billing_date' => $membership->next_billing_date?->toDateString(),
        ]);

        return [$admin, $member, $membership, $profile];
    }

    /**
     * What resources/js/admin-user-edit/index.jsx toBackendPayload sends when
     * the admin opens the page and presses save.
     *
     * @return array<string, mixed>
     */
    private function formPayload(User $admin, User $user): array
    {
        $form = $this->actingAs($admin)->get(route('admin.users.edit', $user))
            ->assertOk()
            ->viewData('adminUserEditPayload')['form'];

        $orNull = static fn ($value) => trim((string) $value) === '' ? null : trim((string) $value);

        $data = [
            'name' => trim($form['name']),
            'first_name' => $orNull($form['first_name']),
            'last_name' => $orNull($form['last_name']),
            'email' => trim($form['email']),
            'phone' => $orNull($form['phone']),
            'date_of_birth' => $orNull($form['date_of_birth']),
            'gender' => $orNull($form['gender']),
            'role' => $form['role'],
            'gym_id' => $orNull($form['gym_id']),
            'trainer_id' => $orNull($form['trainer_id']),
            'preferred_contact_method' => $form['preferred_contact_method'] ?: 'email',
            'marketing_consent' => (bool) $form['marketing_consent'],
            'sms_consent' => (bool) $form['sms_consent'],
            'push_consent' => (bool) $form['push_consent'],
            'is_active' => (bool) $form['is_active'],
            'two_factor_enabled' => false,
            'notes' => $orNull($form['notes']),
            'membership_plan_id' => $orNull($form['membership_plan_id']),
            'membership_status' => $orNull($form['membership_status']),
            'membership_start_date' => $orNull($form['membership_start_date']),
        ];

        if ($form['transactional_consent']) {
            $data['transactional_consent'] = true;
        }

        if ($form['email_verified']) {
            $data['email_verified'] = true;
        }

        return $data;
    }
}
