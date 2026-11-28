<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\GoCardlessBillingService;
use App\Services\StripeMemberBillingService;
use GoCardlessPro\Core\Exception\InvalidApiUsageException;
use GoCardlessPro\Core\Exception\InvalidStateException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Stripe\Exception\InvalidRequestException;
use Tests\TestCase;

/**
 * Deleting a member (or their membership) only soft-deleted our own rows.
 * Their GoCardless or Stripe subscription kept collecting from someone who
 * could no longer check in, and staff could no longer find them to stop it.
 * Every staff delete path now stops the subscription first, and refuses the
 * delete when it cannot.
 *
 * Also covers the membership page's "Delete member" button, which deleted the
 * member and then showed an error: the controller only redirected, and fetch
 * followed the 302 as a DELETE to /members.
 */
class MemberDeleteStopsCollectionTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $package = GymPackage::query()->create([
            'code' => 'delete-collection-'.uniqid(),
            'name' => 'Delete Collection',
            'description' => 'Package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        $this->owner = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'gym_owner']);
    }

    #[Test]
    public function deleting_a_member_cancels_their_direct_debit(): void
    {
        [$member, $membership] = $this->payingMember();
        $profile = $this->directDebitFor($member);
        $membership->forceFill(['gocardless_subscription_id' => 'SB_DELETE_1'])->save();

        $this->expectGoCardlessCancel($profile);

        $this->actingAs($this->owner)
            ->delete(route('members.destroy', $member))
            ->assertRedirect(route('members.index'))
            ->assertSessionHas('success');

        $this->assertSoftDeleted('users', ['id' => $member->id]);
        $this->assertSoftDeleted('memberships', ['id' => $membership->id]);
        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
        $this->assertNull(Membership::withTrashed()->find($membership->id)->gocardless_subscription_id);
    }

    #[Test]
    public function deleting_a_member_cancels_their_stripe_card_subscription(): void
    {
        [$member] = $this->payingMember();
        $card = MemberBillingProfile::query()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_delete_1',
            'provider_subscription_id' => 'sub_delete_1',
            'subscription_status' => 'active',
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);

        $stripe = Mockery::mock(StripeMemberBillingService::class);
        $stripe->shouldReceive('cancelSubscription')
            ->once()
            ->withArgs(fn (Gym $gym, string $id) => $gym->id === $this->gym->id && $id === 'sub_delete_1');
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        $this->actingAs($this->owner)
            ->delete(route('members.destroy', $member))
            ->assertSessionHas('success');

        $this->assertSoftDeleted('users', ['id' => $member->id]);
        $card->refresh();
        $this->assertSame('cancelled', $card->subscription_status);
        $this->assertNull($card->next_billing_date);
    }

    #[Test]
    public function a_subscription_already_stopped_is_not_cancelled_again(): void
    {
        [$member] = $this->payingMember();
        $this->directDebitFor($member, ['subscription_status' => 'cancelled']);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldNotReceive('cancelSubscriptionForProfile');
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->owner)
            ->delete(route('members.destroy', $member))
            ->assertSessionHas('success');

        $this->assertSoftDeleted('users', ['id' => $member->id]);
    }

    #[Test]
    public function the_member_is_kept_when_their_direct_debit_cannot_be_stopped(): void
    {
        [$member, $membership] = $this->payingMember();
        $profile = $this->directDebitFor($member);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        // Once for the member page's form delete, once for the JSON one below.
        $goCardless->shouldReceive('cancelSubscriptionForProfile')
            ->twice()
            ->andThrow(new RuntimeException('This gym does not have an active GoCardless connection.'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->owner)
            ->from(route('members.show', $member))
            ->delete(route('members.destroy', $member))
            ->assertRedirect(route('members.show', $member))
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'Nothing was deleted'));

        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
        $this->assertNotSoftDeleted('memberships', ['id' => $membership->id]);
        $this->assertSame('active', $profile->fresh()->subscription_status);

        // The membership page asks for JSON and shows the message in its dialog.
        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Direct Debit'));

        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
    }

    #[Test]
    public function the_membership_page_gets_json_back_instead_of_a_redirect(): void
    {
        [$member, $membership] = $this->payingMember();

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member), ['redirect_to' => route('memberships.index')])
            ->assertOk()
            ->assertJson([
                'message' => 'Member deleted successfully.',
                'redirect' => route('memberships.index'),
            ]);

        $this->assertSoftDeleted('users', ['id' => $member->id]);
        $this->assertSoftDeleted('memberships', ['id' => $membership->id]);
    }

    #[Test]
    public function a_json_delete_with_a_foreign_return_address_goes_to_the_members_list(): void
    {
        foreach ([
            'https://evil.example.test/phish',
            '//evil.example.test/phish',
            '/\\evil.example.test/phish',
            url('/').'.evil.example.test/phish',
            // Browsers drop the tab and read this as //evil.example.test.
            "/\t/evil.example.test/phish",
            url('/').'@evil.example.test/phish',
            'https://evil.example.test@'.parse_url(url('/'), PHP_URL_HOST).'.evil.example.test/phish',
            'javascript:alert(1)',
        ] as $foreign) {
            [$member] = $this->payingMember();

            $this->actingAs($this->owner)
                ->deleteJson(route('members.destroy', $member), ['redirect_to' => $foreign])
                ->assertOk()
                ->assertJsonPath('redirect', route('members.index'));
        }
    }

    #[Test]
    public function bulk_delete_cancels_each_direct_debit_and_skips_a_member_whose_one_fails(): void
    {
        [$paying] = $this->payingMember();
        $payingProfile = $this->directDebitFor($paying);

        [$stuck] = $this->payingMember();
        $stuckProfile = $this->directDebitFor($stuck, ['provider_subscription_id' => 'SB_STUCK']);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')
            ->twice()
            ->andReturnUsing(function (Gym $gym, MemberBillingProfile $profile) {
                if ($profile->provider_subscription_id === 'SB_STUCK') {
                    throw new RuntimeException('GoCardless is down');
                }

                $profile->forceFill(['subscription_status' => 'cancelled'])->save();
            });
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $response = $this->actingAs($this->owner)
            ->postJson(route('members.bulk'), ['action' => 'delete', 'ids' => [$paying->id, $stuck->id]])
            ->assertOk();

        $this->assertSame(1, $response->json('count'));
        $this->assertStringContainsString('Nothing was deleted', $response->json('skipped.0.reason'));
        $this->assertSoftDeleted('users', ['id' => $paying->id]);
        $this->assertNotSoftDeleted('users', ['id' => $stuck->id]);
        $this->assertSame('cancelled', $payingProfile->fresh()->subscription_status);
        $this->assertSame('active', $stuckProfile->fresh()->subscription_status);
    }

    #[Test]
    public function deleting_the_last_membership_cancels_the_direct_debit_with_the_member(): void
    {
        [$member, $membership] = $this->payingMember();
        $profile = $this->directDebitFor($member);

        $this->expectGoCardlessCancel($profile);

        $this->actingAs($this->owner)
            ->deleteJson(route('memberships.destroy', $membership))
            ->assertOk();

        $this->assertSoftDeleted('memberships', ['id' => $membership->id]);
        $this->assertSoftDeleted('users', ['id' => $member->id]);
    }

    #[Test]
    public function deleting_an_old_membership_leaves_the_direct_debit_paying_for_the_current_one(): void
    {
        [$member, $current] = $this->payingMember();
        $this->directDebitFor($member);

        $old = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $current->membership_plan_id,
            'status' => Membership::STATUS_EXPIRED,
            'auto_renew' => false,
        ]);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldNotReceive('cancelSubscriptionForProfile');
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->owner)
            ->deleteJson(route('memberships.destroy', $old))
            ->assertOk();

        $this->assertSoftDeleted('memberships', ['id' => $old->id]);
        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
        $this->assertNotSoftDeleted('memberships', ['id' => $current->id]);
    }

    #[Test]
    public function deleting_the_membership_the_direct_debit_pays_for_stops_it_even_with_a_new_plan_waiting(): void
    {
        [$member, $current] = $this->payingMember();
        $profile = $this->directDebitFor($member);
        $current->forceFill(['gocardless_subscription_id' => 'SB_DELETE_1'])->save();

        // A new plan waiting for its first payment. Stopping the Direct Debit
        // does not leave it unpaid: the mandate stays, so once it is active
        // the nightly renewal run charges it against the mandate.
        $waiting = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $current->membership_plan_id,
            'status' => Membership::STATUS_PENDING,
            'auto_renew' => true,
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => null,
        ]);

        $this->expectGoCardlessCancel($profile);

        $this->actingAs($this->owner)
            ->deleteJson(route('memberships.destroy', $current))
            ->assertOk();

        $this->assertSoftDeleted('memberships', ['id' => $current->id]);
        $this->assertNotSoftDeleted('memberships', ['id' => $waiting->id]);
        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
    }

    #[Test]
    public function deleting_a_waiting_plan_keeps_the_direct_debit_the_current_one_records(): void
    {
        [$member, $current] = $this->payingMember();
        $profile = $this->directDebitFor($member);
        $current->forceFill(['gocardless_subscription_id' => 'SB_DELETE_1', 'auto_renew' => false])->save();

        $waiting = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $current->membership_plan_id,
            'status' => Membership::STATUS_PENDING,
            'auto_renew' => true,
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => null,
        ]);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldNotReceive('cancelSubscriptionForProfile');
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->owner)
            ->deleteJson(route('memberships.destroy', $waiting))
            ->assertOk();

        $this->assertSoftDeleted('memberships', ['id' => $waiting->id]);
        $this->assertSame('active', $profile->fresh()->subscription_status);
    }

    #[Test]
    public function deleting_an_old_membership_that_still_records_the_direct_debit_keeps_it(): void
    {
        // Payments copy the Direct Debit's id onto the plan they pay for, so
        // an old row can carry it next to the current one. Tidying away the
        // old row must not stop the Direct Debit the current plan runs on.
        [$member, $current] = $this->payingMember();
        $profile = $this->directDebitFor($member);
        $current->forceFill(['gocardless_subscription_id' => 'SB_DELETE_1'])->save();

        $old = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $current->membership_plan_id,
            'status' => Membership::STATUS_EXPIRED,
            'auto_renew' => false,
            'gocardless_subscription_id' => 'SB_DELETE_1',
        ]);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldNotReceive('cancelSubscriptionForProfile');
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->owner)
            ->deleteJson(route('memberships.destroy', $old))
            ->assertOk();

        $this->assertSoftDeleted('memberships', ['id' => $old->id]);
        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
        $this->assertSame('active', $profile->fresh()->subscription_status);
        $this->assertSame('SB_DELETE_1', $current->fresh()->gocardless_subscription_id);
    }

    #[Test]
    public function deleting_a_cancelled_membership_left_holding_the_direct_debit_keeps_it_for_the_plan_that_renews(): void
    {
        // Cancelling a plan while another one renews leaves the Direct
        // Debit's id on the cancelled row. The plan that renews still needs it.
        [$member, $current] = $this->payingMember();
        $profile = $this->directDebitFor($member);

        $cancelled = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $current->membership_plan_id,
            'status' => Membership::STATUS_CANCELLED,
            'auto_renew' => false,
            'gocardless_subscription_id' => 'SB_DELETE_1',
        ]);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldNotReceive('cancelSubscriptionForProfile');
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->owner)
            ->deleteJson(route('memberships.destroy', $cancelled))
            ->assertOk();

        $this->assertSoftDeleted('memberships', ['id' => $cancelled->id]);
        $this->assertSame('active', $profile->fresh()->subscription_status);
    }

    #[Test]
    public function a_membership_is_kept_when_its_direct_debit_cannot_be_stopped(): void
    {
        [$member, $membership] = $this->payingMember();
        $this->directDebitFor($member);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()->andThrow(new RuntimeException('down'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->owner)
            ->deleteJson(route('memberships.destroy', $membership))
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Nothing was deleted'));

        $this->assertNotSoftDeleted('memberships', ['id' => $membership->id]);
        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
    }

    #[Test]
    public function the_browser_api_delete_cancels_the_direct_debit_too(): void
    {
        [$member, $membership] = $this->payingMember();
        $profile = $this->directDebitFor($member);

        $this->expectGoCardlessCancel($profile);

        $this->actingAs($this->owner)
            ->deleteJson('/api/members/'.$member->id)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSoftDeleted('users', ['id' => $member->id]);
        $this->assertSoftDeleted('memberships', ['id' => $membership->id]);
    }

    #[Test]
    public function the_browser_api_delete_keeps_the_member_when_the_direct_debit_cannot_be_stopped(): void
    {
        [$member] = $this->payingMember();
        $this->directDebitFor($member);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')->once()->andThrow(new RuntimeException('down'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->owner)
            ->deleteJson('/api/members/'.$member->id)
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
    }

    #[Test]
    public function a_direct_debit_gocardless_already_cancelled_does_not_block_the_delete(): void
    {
        // A missed webhook left it "active" here. GoCardless refuses to cancel
        // it again, which used to refuse the delete on every try.
        [$member, $membership] = $this->payingMember();
        $profile = $this->directDebitFor($member);
        $membership->forceFill(['gocardless_subscription_id' => 'SB_DELETE_1'])->save();

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')
            ->once()
            ->andThrow($this->goCardlessError(InvalidStateException::class, 422, 'invalid_state', 'cancellation_failed'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertOk();

        $this->assertSoftDeleted('users', ['id' => $member->id]);
        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
        $this->assertNull(Membership::withTrashed()->find($membership->id)->gocardless_subscription_id);
    }

    #[Test]
    public function a_direct_debit_gocardless_cannot_find_keeps_the_member(): void
    {
        // GoCardless keeps cancelled subscriptions, so a 404 means it is in
        // another organisation (the gym reconnected a different one, or went
        // from sandbox to live). It may still be charging the member there.
        [$member, $membership] = $this->payingMember();
        $profile = $this->directDebitFor($member);
        $membership->forceFill(['gocardless_subscription_id' => 'SB_DELETE_1'])->save();
        $this->connect('gocardless');

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')
            ->once()
            ->andThrow($this->goCardlessError(InvalidApiUsageException::class, 404, 'invalid_api_usage', 'resource_not_found'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'could not find this member\'s Direct Debit')
                && str_contains($message, 'different GoCardless account')
                && str_contains($message, 'Nothing was deleted'));

        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
        $this->assertNotSoftDeleted('memberships', ['id' => $membership->id]);
        $this->assertSame('active', $profile->fresh()->subscription_status);
        $this->assertSame('SB_DELETE_1', $membership->fresh()->gocardless_subscription_id);
    }

    #[Test]
    public function a_subscription_in_another_account_is_finished_by_support_with_force(): void
    {
        [$member] = $this->payingMember();
        $profile = $this->directDebitFor($member);
        $this->connect('gocardless');

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')
            ->once()
            ->andThrow($this->goCardlessError(InvalidApiUsageException::class, 404, 'invalid_api_usage', 'resource_not_found'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertStatus(422);

        // The gym is still connected, so support must say they checked the
        // other account before anything is marked stopped.
        $this->artisan('members:mark-billing-stopped', ['user' => $member->id, '--apply' => true])
            ->expectsOutputToContain('still connected')
            ->assertFailed();
        $this->assertSame('active', $profile->fresh()->subscription_status);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'member_billing_marked_stopped']);

        // --force must name the subscription support checked.
        $this->artisan('members:mark-billing-stopped', ['user' => $member->id, '--apply' => true, '--force' => true])
            ->expectsOutputToContain('--subscription=')
            ->assertFailed();
        $this->assertSame('active', $profile->fresh()->subscription_status);

        $this->artisan('members:mark-billing-stopped', [
            'user' => $member->id,
            '--apply' => true,
            '--force' => true,
            '--subscription' => 'SB_DELETE_1',
        ])->assertSuccessful();
        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
        $this->assertDatabaseHas('audit_logs', ['event' => 'member_billing_marked_stopped', 'gym_id' => $this->gym->id]);

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertOk();

        $this->assertSoftDeleted('users', ['id' => $member->id]);
    }

    #[Test]
    public function marking_billing_stopped_needs_a_gym_when_the_member_pays_at_several(): void
    {
        $sister = $this->sisterGym();
        [$member] = $this->payingMember();
        $here = $this->directDebitFor($member);
        $there = $this->directDebitFor($member, ['gym_id' => $sister->id, 'provider_subscription_id' => 'SB_SISTER']);

        $this->artisan('members:mark-billing-stopped', ['user' => $member->id, '--apply' => true])
            ->expectsOutputToContain('--gym=')
            ->assertFailed();
        $this->assertSame('active', $here->fresh()->subscription_status);
        $this->assertSame('active', $there->fresh()->subscription_status);

        $this->artisan('members:mark-billing-stopped', ['user' => $member->id, '--gym' => $sister->id, '--apply' => true])
            ->assertSuccessful();
        $this->assertSame('active', $here->fresh()->subscription_status);
        $this->assertSame('cancelled', $there->fresh()->subscription_status);
    }

    #[Test]
    public function force_marks_only_the_subscription_support_names(): void
    {
        // A Direct Debit left in the gym's old GoCardless account, and a card
        // subscription still charging in the Stripe account connected now.
        // Marking both stopped let the member be deleted while Stripe kept
        // charging them.
        [$member] = $this->payingMember();
        $directDebit = $this->directDebitFor($member);
        $card = $this->cardSubscriptionFor($member);
        $this->connect('gocardless');
        $this->connect('stripe');

        $this->artisan('members:mark-billing-stopped', [
            'user' => $member->id,
            '--apply' => true,
            '--force' => true,
            '--subscription' => 'SB_DELETE_1',
        ])->assertSuccessful();

        $this->assertSame('cancelled', $directDebit->fresh()->subscription_status);
        $this->assertSame('active', $card->fresh()->subscription_status);

        // The retried delete still cancels the card subscription.
        $stripe = Mockery::mock(StripeMemberBillingService::class);
        $stripe->shouldReceive('cancelSubscription')
            ->once()
            ->withArgs(fn (Gym $gym, string $id) => $gym->id === $this->gym->id && $id === 'sub_delete_1');
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertOk();

        $this->assertSoftDeleted('users', ['id' => $member->id]);
        $this->assertSame('cancelled', $card->fresh()->subscription_status);
    }

    #[Test]
    public function any_other_gocardless_refusal_still_keeps_the_member(): void
    {
        [$member] = $this->payingMember();
        $profile = $this->directDebitFor($member);
        $this->connect('gocardless');

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')
            ->once()
            ->andThrow($this->goCardlessError(InvalidStateException::class, 422, 'invalid_state', 'mandate_is_inactive'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Check GoCardless is still connected'));

        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
        $this->assertSame('active', $profile->fresh()->subscription_status);
    }

    #[Test]
    public function a_card_subscription_stripe_already_cancelled_does_not_block_the_delete(): void
    {
        [$member] = $this->payingMember();
        $card = $this->cardSubscriptionFor($member);

        $stripe = Mockery::mock(StripeMemberBillingService::class);
        $stripe->shouldReceive('cancelSubscription')
            ->once()
            ->andThrow(InvalidRequestException::factory('A canceled subscription can only update its cancellation_details and metadata.', 400));
        $stripe->shouldReceive('retrieveForDisplay')
            ->once()
            ->withArgs(fn (Gym $gym, string $resource, string $id) => $resource === 'subscriptions' && $id === 'sub_delete_1')
            ->andReturn((object) ['id' => 'sub_delete_1', 'status' => 'canceled']);
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertOk();

        $this->assertSoftDeleted('users', ['id' => $member->id]);
        $this->assertSame('cancelled', $card->fresh()->subscription_status);
    }

    #[Test]
    public function a_card_subscription_stripe_cannot_find_keeps_the_member(): void
    {
        // Stripe keeps cancelled subscriptions too. "No such subscription"
        // means the gym has connected a different Stripe account since.
        [$member] = $this->payingMember();
        $card = $this->cardSubscriptionFor($member);
        $this->connect('stripe');

        $stripe = Mockery::mock(StripeMemberBillingService::class);
        $stripe->shouldReceive('cancelSubscription')
            ->once()
            ->andThrow(InvalidRequestException::factory('No such subscription', 404, null, null, null, 'resource_missing'));
        $stripe->shouldReceive('retrieveForDisplay')
            ->once()
            ->andThrow(InvalidRequestException::factory('No such subscription', 404, null, null, null, 'resource_missing'));
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'different Stripe account'));

        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
        $this->assertSame('active', $card->fresh()->subscription_status);
    }

    #[Test]
    public function a_card_subscription_cancelled_earlier_that_stripe_answers_with_a_404_does_not_block_the_delete(): void
    {
        // Stripe can answer a cancel of an already cancelled subscription
        // with "No such subscription". A read on the same account shows it is
        // cancelled, so the member is not stuck.
        [$member] = $this->payingMember();
        $card = $this->cardSubscriptionFor($member);
        $this->connect('stripe');

        $stripe = Mockery::mock(StripeMemberBillingService::class);
        $stripe->shouldReceive('cancelSubscription')
            ->once()
            ->andThrow(InvalidRequestException::factory('No such subscription', 404, null, null, null, 'resource_missing'));
        $stripe->shouldReceive('retrieveForDisplay')
            ->once()
            ->andReturn((object) ['id' => 'sub_delete_1', 'status' => 'canceled']);
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertOk();

        $this->assertSoftDeleted('users', ['id' => $member->id]);
        $this->assertSame('cancelled', $card->fresh()->subscription_status);
    }

    #[Test]
    public function a_card_subscription_stripe_cannot_find_on_lookup_keeps_the_member(): void
    {
        [$member] = $this->payingMember();
        $card = $this->cardSubscriptionFor($member);
        $this->connect('stripe');

        $stripe = Mockery::mock(StripeMemberBillingService::class);
        $stripe->shouldReceive('cancelSubscription')
            ->once()
            ->andThrow(InvalidRequestException::factory('Something else went wrong', 400));
        $stripe->shouldReceive('retrieveForDisplay')
            ->once()
            ->andThrow(InvalidRequestException::factory('No such subscription', 404, null, null, null, 'resource_missing'));
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'different Stripe account'));

        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
        $this->assertSame('active', $card->fresh()->subscription_status);
    }

    #[Test]
    public function a_card_subscription_stripe_says_is_still_live_keeps_the_member(): void
    {
        [$member] = $this->payingMember();
        $card = $this->cardSubscriptionFor($member);
        $this->connect('stripe');

        $stripe = Mockery::mock(StripeMemberBillingService::class);
        $stripe->shouldReceive('cancelSubscription')
            ->once()
            ->andThrow(InvalidRequestException::factory('Something else went wrong', 400));
        $stripe->shouldReceive('retrieveForDisplay')
            ->once()
            ->andReturn((object) ['id' => 'sub_delete_1', 'status' => 'active']);
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'card payments with Stripe'));

        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
        $this->assertSame('active', $card->fresh()->subscription_status);
    }

    #[Test]
    public function a_gym_that_disconnected_gocardless_is_told_how_to_finish_the_delete(): void
    {
        [$member] = $this->payingMember();
        $profile = $this->directDebitFor($member);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')
            ->once()
            ->andThrow(new RuntimeException('This gym does not have an active GoCardless connection.'));
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'GoCardless is not connected')
                && str_contains($message, 'support'));

        $this->assertNotSoftDeleted('users', ['id' => $member->id]);

        // Once the gym has cancelled it in their own GoCardless account,
        // support marks it stopped and the delete goes through.
        $this->artisan('members:mark-billing-stopped', ['user' => $member->id])
            ->expectsOutputToContain('Nothing was changed')
            ->assertSuccessful();
        $this->assertSame('active', $profile->fresh()->subscription_status);

        $this->artisan('members:mark-billing-stopped', ['user' => $member->id, '--apply' => true])
            ->assertSuccessful();
        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
        $this->assertDatabaseHas('audit_logs', ['event' => 'member_billing_marked_stopped', 'gym_id' => $this->gym->id]);

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertOk();

        $this->assertSoftDeleted('users', ['id' => $member->id]);
    }

    #[Test]
    public function a_refusal_after_another_subscription_was_stopped_says_so(): void
    {
        [$member] = $this->payingMember();
        $profile = $this->directDebitFor($member);
        $card = $this->cardSubscriptionFor($member);
        $this->connect('stripe');

        $this->expectGoCardlessCancel($profile);

        $stripe = Mockery::mock(StripeMemberBillingService::class);
        $stripe->shouldReceive('cancelSubscription')->once()->andThrow(new RuntimeException('Stripe is down'));
        $this->app->instance(StripeMemberBillingService::class, $stripe);

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'already stopped')
                && ! str_contains($message, 'Nothing was deleted'));

        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
        $this->assertSame('active', $card->fresh()->subscription_status);
    }

    #[Test]
    public function deleting_one_network_gyms_membership_keeps_the_member_at_the_sister_gym(): void
    {
        $sister = $this->sisterGym();
        [$member, $here] = $this->payingMember();
        $there = $this->liveMembershipAt($sister, $member);

        $this->directDebitFor($member);
        $sisterProfile = $this->directDebitFor($member, [
            'gym_id' => $sister->id,
            'provider_subscription_id' => 'SB_SISTER',
        ]);

        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')
            ->once()
            ->andReturnUsing(function (Gym $gym, MemberBillingProfile $profile) {
                // Only this gym's Direct Debit, which paid for the deleted membership.
                $this->assertSame($this->gym->id, $gym->id);
                $this->assertSame('SB_DELETE_1', $profile->provider_subscription_id);
                $profile->forceFill(['subscription_status' => 'cancelled'])->save();
            });
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->owner)
            ->deleteJson(route('memberships.destroy', $here))
            ->assertOk();

        $this->assertSoftDeleted('memberships', ['id' => $here->id]);
        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
        $this->assertNotSoftDeleted('memberships', ['id' => $there->id]);
        $this->assertSame('active', $sisterProfile->fresh()->subscription_status);
    }

    #[Test]
    public function deleting_a_network_member_stops_billing_at_every_gym(): void
    {
        $sister = $this->sisterGym();
        [$member, $here] = $this->payingMember();
        $there = $this->liveMembershipAt($sister, $member);

        $this->directDebitFor($member);
        $sisterProfile = $this->directDebitFor($member, [
            'gym_id' => $sister->id,
            'provider_subscription_id' => 'SB_SISTER',
        ]);

        $cancelledAt = [];
        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')
            ->twice()
            ->andReturnUsing(function (Gym $gym, MemberBillingProfile $profile) use (&$cancelledAt) {
                // Cancelled from the gym the subscription belongs to, so its
                // GoCardless connection is the one found.
                $this->assertSame($gym->id, (int) app('current_gym'));
                $cancelledAt[] = $gym->id;
                $profile->forceFill(['subscription_status' => 'cancelled'])->save();
            });
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertOk();

        sort($cancelledAt);
        $this->assertSame([$this->gym->id, $sister->id], $cancelledAt);
        $this->assertSoftDeleted('users', ['id' => $member->id]);
        $this->assertSoftDeleted('memberships', ['id' => $here->id]);
        $this->assertSoftDeleted('memberships', ['id' => $there->id]);
        $this->assertSame('cancelled', $sisterProfile->fresh()->subscription_status);
    }

    #[Test]
    public function deleting_a_member_stops_a_subscription_at_a_gym_whose_memberships_are_already_gone(): void
    {
        // Their membership at the sister gym was removed before deletes
        // stopped billing, but the Direct Debit there still collects.
        $sister = $this->sisterGym();
        [$member] = $this->payingMember();
        $this->liveMembershipAt($sister, $member)->delete();

        $this->directDebitFor($member);
        $sisterProfile = $this->directDebitFor($member, [
            'gym_id' => $sister->id,
            'provider_subscription_id' => 'SB_SISTER',
        ]);

        $cancelledAt = [];
        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')
            ->twice()
            ->andReturnUsing(function (Gym $gym, MemberBillingProfile $profile) use (&$cancelledAt) {
                $cancelledAt[] = $gym->id;
                $profile->forceFill(['subscription_status' => 'cancelled'])->save();
            });
        $this->app->instance(GoCardlessBillingService::class, $goCardless);

        $this->actingAs($this->owner)
            ->deleteJson(route('members.destroy', $member))
            ->assertOk();

        sort($cancelledAt);
        $this->assertSame([$this->gym->id, $sister->id], $cancelledAt);
        $this->assertSoftDeleted('users', ['id' => $member->id]);
        $this->assertSame('cancelled', $sisterProfile->fresh()->subscription_status);
    }

    private function sisterGym(): Gym
    {
        $networkId = DB::table('gym_networks')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Linked gyms',
            'share_dataset' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->gym->forceFill(['gym_network_id' => $networkId])->save();

        $sister = Gym::factory()->subscribed()->create();
        $sister->forceFill(['gym_network_id' => $networkId])->save();

        return $sister;
    }

    private function liveMembershipAt(Gym $gym, User $member): Membership
    {
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 25,
            'billing_period' => 'monthly',
            'duration_days' => null,
            'is_active' => true,
        ]);

        return Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'start_date' => now()->subDays(20)->toDateString(),
            'end_date' => null,
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);
    }

    private function cardSubscriptionFor(User $member): MemberBillingProfile
    {
        return MemberBillingProfile::query()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_delete_'.$member->id,
            'provider_subscription_id' => 'sub_delete_1',
            'subscription_status' => 'active',
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);
    }

    private function connect(string $provider): void
    {
        GymPaymentConnection::query()->create([
            'gym_id' => $this->gym->id,
            'provider' => $provider,
            'environment' => 'live',
            'status' => 'connected',
            'provider_account_id' => $provider === 'stripe' ? 'acct_delete_1' : 'acc_delete_1',
            'access_token' => 'token_delete_1',
            'connected_at' => now()->subDay(),
        ]);
    }

    /**
     * The exception the GoCardless client throws, built from an API error body.
     *
     * @param  class-string<InvalidStateException|InvalidApiUsageException>  $class
     */
    private function goCardlessError(string $class, int $status, string $type, string $reason): \Throwable
    {
        return new $class((object) [
            'body' => (object) [
                'error' => (object) [
                    'message' => 'GoCardless said no',
                    'code' => $status,
                    'type' => $type,
                    'documentation_url' => 'https://developer.gocardless.com/api-reference#'.$reason,
                    'request_id' => 'RQ_DELETE',
                    'errors' => [(object) ['reason' => $reason, 'message' => 'GoCardless said no']],
                ],
            ],
        ]);
    }

    private function expectGoCardlessCancel(MemberBillingProfile $expected): void
    {
        $goCardless = Mockery::mock(GoCardlessBillingService::class);
        $goCardless->shouldReceive('cancelSubscriptionForProfile')
            ->once()
            ->andReturnUsing(function (Gym $gym, MemberBillingProfile $profile) use ($expected) {
                $this->assertSame($this->gym->id, $gym->id);
                $this->assertSame($expected->id, $profile->id);
                $profile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();
            });
        $this->app->instance(GoCardlessBillingService::class, $goCardless);
    }

    /**
     * @return array{0: User, 1: Membership}
     */
    private function payingMember(): array
    {
        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'duration_days' => null,
            'is_active' => true,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'start_date' => now()->subDays(20)->toDateString(),
            'end_date' => null,
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);

        return [$member, $membership];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function directDebitFor(User $member, array $overrides = []): MemberBillingProfile
    {
        return MemberBillingProfile::query()->create(array_merge([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_DELETE_'.$member->id,
            'provider_mandate_id' => 'MD_DELETE_'.$member->id,
            'provider_subscription_id' => 'SB_DELETE_1',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ], $overrides));
    }
}
