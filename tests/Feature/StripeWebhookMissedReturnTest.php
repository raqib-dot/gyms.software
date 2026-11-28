<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\GymSmsAddon;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\ServerNode;
use App\Models\SmsTopupProduct;
use App\Models\User;
use App\Services\GymPackageCatalogService;
use App\Services\MembershipBillingStateService;
use App\Services\StripeBillingConfigService;
use App\Services\StripeConnectedAccountService;
use App\Services\StripeMemberBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Some payments were only written down when the payer's browser came back to
 * the success page. Stripe's webhook is the record that does not depend on
 * that, so these cover what the webhook now writes itself.
 */
class StripeWebhookMissedReturnTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'whsec_missed_return';

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        // Nothing here may reach Stripe: an unstubbed API call fails the test.
        $this->stripe = FakeStripeHttpClient::install();
        GymPaymentConnection::flushStorageReadyMemo();
        config()->set('services.stripe.webhook_secret', self::WEBHOOK_SECRET);
        config()->set('services.stripe.secret', '');
        GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro', 'trial'])->delete();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_paid_sms_top_up_is_credited_by_the_webhook_when_the_owner_never_comes_back(): void
    {
        $gym = Gym::factory()->create(['billing_currency' => 'GBP']);
        $product = $this->smsProduct();

        $this->postEvent($this->smsTopUpEvent($gym, $product, 'cs_sms_webhook_1'))->assertOk();
        // Stripe delivers at least once; a repeat must not add the credit twice.
        $this->postEvent($this->smsTopUpEvent($gym, $product, 'cs_sms_webhook_1'))->assertOk();

        $addon = GymSmsAddon::query()->where('gym_id', $gym->id)->sole();
        $this->assertSame(1000, (int) $addon->credit_balance_pence);
        $this->assertDatabaseCount('sms_credit_ledger', 1);
        $this->assertDatabaseHas('sms_credit_ledger', [
            'gym_sms_addon_id' => $addon->id,
            'type' => 'topup',
            'amount_pence' => 1000,
            'reference' => 'cs_sms_webhook_1',
        ]);
    }

    #[Test]
    public function the_owner_coming_back_after_the_webhook_does_not_add_the_sms_credit_twice(): void
    {
        [$gym, $owner] = $this->smsOwner();
        $product = $this->smsProduct();

        $this->postEvent($this->smsTopUpEvent($gym, $product, 'cs_sms_order_1'))->assertOk();

        $this->ownerReturnsFromSmsCheckout($owner, $this->smsTopUpEvent($gym, $product, 'cs_sms_order_1')['data']['object'])
            ->assertRedirect(route('addons.sms.index'))
            ->assertSessionHas('success');

        $this->assertSmsCreditedOnce($gym, 'cs_sms_order_1');
    }

    #[Test]
    public function the_webhook_after_the_owner_came_back_does_not_add_the_sms_credit_twice(): void
    {
        [$gym, $owner] = $this->smsOwner();
        $product = $this->smsProduct();

        $this->ownerReturnsFromSmsCheckout($owner, $this->smsTopUpEvent($gym, $product, 'cs_sms_order_2')['data']['object'])
            ->assertRedirect(route('addons.sms.index'))
            ->assertSessionHas('success');

        $this->postEvent($this->smsTopUpEvent($gym, $product, 'cs_sms_order_2'))->assertOk();

        $this->assertSmsCreditedOnce($gym, 'cs_sms_order_2');
    }

    #[Test]
    public function a_new_sms_top_up_checkout_names_the_gym_by_uuid(): void
    {
        [$gym, $owner] = $this->smsOwner();
        $product = $this->smsProduct();
        $this->mockStripeBillingConfig();
        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => 'cs_sms_new',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.test/cs_sms_new',
        ]);

        $this->actingAs($owner)
            ->post(route('addons.sms.topup.checkout'), ['sms_topup_product_id' => $product->id])
            ->assertRedirect('https://checkout.stripe.test/cs_sms_new');

        $params = $this->stripe->assertCalled('POST', '/v1/checkout/sessions')['params'];
        $this->assertSame((string) $gym->uuid, data_get($params, 'metadata.gym_uuid'));
        $this->assertSame((string) $gym->id, (string) data_get($params, 'metadata.gym_id'));
    }

    #[Test]
    public function an_sms_top_up_for_a_gym_on_another_node_is_not_credited_to_the_gym_here_with_the_same_id(): void
    {
        // The gym here happens to share the id the other node's gym had
        // when its owner bought the credit.
        $gymHere = Gym::factory()->create(['billing_currency' => 'GBP']);
        $product = $this->smsProduct();

        $event = $this->smsTopUpEvent($gymHere, $product, 'cs_sms_other_node');
        $event['data']['object']['metadata']['gym_uuid'] = '9f1c2d3e-0000-4000-8000-000000000001';

        $this->postEvent($event)->assertOk();

        $this->assertSame(0, (int) (GymSmsAddon::query()->where('gym_id', $gymHere->id)->value('credit_balance_pence') ?? 0));
        $this->assertDatabaseCount('sms_credit_ledger', 0);
    }

    #[Test]
    public function an_older_sms_top_up_without_a_uuid_is_credited_on_a_single_node(): void
    {
        $gym = Gym::factory()->create(['billing_currency' => 'GBP']);
        $product = $this->smsProduct();

        $event = $this->smsTopUpEvent($gym, $product, 'cs_sms_legacy_single');
        unset($event['data']['object']['metadata']['gym_uuid']);

        $this->postEvent($event)->assertOk();

        $this->assertSmsCreditedOnce($gym, 'cs_sms_legacy_single');
    }

    #[Test]
    public function an_older_sms_top_up_without_a_uuid_is_not_guessed_at_when_the_cluster_has_other_nodes(): void
    {
        $this->clientNode();
        $gym = Gym::factory()->create(['billing_currency' => 'GBP', 'stripe_customer_id' => 'cus_here']);
        $product = $this->smsProduct();

        $event = $this->smsTopUpEvent($gym, $product, 'cs_sms_legacy_multi');
        unset($event['data']['object']['metadata']['gym_uuid']);
        $event['data']['object']['customer'] = 'cus_some_other_gym';

        $this->postEvent($event)->assertOk();

        $this->assertDatabaseCount('sms_credit_ledger', 0);
    }

    #[Test]
    public function an_older_sms_top_up_without_a_uuid_is_credited_when_the_stripe_customer_matches_the_gym(): void
    {
        $this->clientNode();
        $gym = Gym::factory()->create(['billing_currency' => 'GBP', 'stripe_customer_id' => 'cus_here']);
        $product = $this->smsProduct();

        $event = $this->smsTopUpEvent($gym, $product, 'cs_sms_legacy_customer');
        unset($event['data']['object']['metadata']['gym_uuid']);
        $event['data']['object']['customer'] = 'cus_here';

        $this->postEvent($event)->assertOk();

        $this->assertSmsCreditedOnce($gym, 'cs_sms_legacy_customer');
    }

    #[Test]
    public function an_unpaid_sms_top_up_session_adds_no_credit(): void
    {
        $gym = Gym::factory()->create(['billing_currency' => 'GBP']);
        $product = $this->smsProduct();

        $event = $this->smsTopUpEvent($gym, $product, 'cs_sms_webhook_unpaid');
        $event['data']['object']['payment_status'] = 'unpaid';

        $this->postEvent($event)->assertOk();

        $this->assertSame(0, (int) (GymSmsAddon::query()->where('gym_id', $gym->id)->value('credit_balance_pence') ?? 0));
        $this->assertDatabaseCount('sms_credit_ledger', 0);
    }

    #[Test]
    public function a_pay_now_checkout_is_recorded_by_the_webhook_when_the_member_never_comes_back(): void
    {
        [$gym, $member, $membership] = $this->pastDueMember();

        $this->postEvent($this->payNowEvent($gym, $member, $membership, 'cs_paynow_1', 'pi_paynow_1'))->assertOk();
        $this->postEvent($this->payNowEvent($gym, $member, $membership, 'cs_paynow_1', 'pi_paynow_1'))->assertOk();

        $payment = Payment::query()->where('provider_payment_id', 'pi_paynow_1')->sole();
        $this->assertSame('succeeded', $payment->status);
        $this->assertSame((int) $membership->id, (int) $payment->membership_id);
        $this->assertSame((int) $member->id, (int) $payment->user_id);
        $this->assertEqualsWithDelta(30.0, (float) $payment->amount, 0.001);
        $this->assertSame('GBP', $payment->currency);
        $this->assertSame('member_portal_pay_now', data_get($payment->metadata, 'source'));
        $this->assertSame('cs_paynow_1', data_get($payment->metadata, 'stripe_checkout_session_id'));

        $this->assertFalse($membership->fresh()->isPastDue());
        // The failed attempt for that period is withdrawn, so the nightly
        // retry does not charge the member for it a second time.
        $this->assertCount(0, app(MembershipBillingStateService::class)->openRecurringPayments($membership->fresh()));
    }

    #[Test]
    public function the_member_coming_back_after_the_webhook_does_not_record_the_payment_twice(): void
    {
        [$gym, $member, $membership] = $this->pastDueMember();
        $this->usePortalHost();

        $this->postEvent($this->payNowEvent($gym, $member, $membership, 'cs_paynow_3', 'pi_paynow_3'))->assertOk();
        $this->verifiedPayNow($membership, 'cs_paynow_3', 'pi_paynow_3');

        $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/billing/card/return?pay=1&session_id=cs_paynow_3')
            ->assertRedirectContains('/member/billing')
            ->assertSessionHas('billing_status', 'pay_now_already_recorded');

        $this->assertCount(1, Payment::query()->where('provider_payment_id', 'pi_paynow_3')->get());
    }

    #[Test]
    public function the_webhook_after_the_member_came_back_does_not_record_the_payment_twice(): void
    {
        [$gym, $member, $membership] = $this->pastDueMember();
        $this->usePortalHost();
        $this->verifiedPayNow($membership, 'cs_paynow_4', 'pi_paynow_4');

        $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/billing/card/return?pay=1&session_id=cs_paynow_4')
            ->assertRedirectContains('/member/billing')
            ->assertSessionHas('billing_status', 'pay_now_recorded');

        $this->assertFalse($membership->fresh()->isPastDue());

        $this->postEvent($this->payNowEvent($gym, $member, $membership, 'cs_paynow_4', 'pi_paynow_4'))->assertOk();

        $payment = Payment::query()->where('provider_payment_id', 'pi_paynow_4')->sole();
        $this->assertSame('succeeded', $payment->status);
        $this->assertSame('cs_paynow_4', data_get($payment->metadata, 'stripe_checkout_session_id'));
    }

    #[Test]
    public function a_pay_now_webhook_for_someone_elses_membership_writes_nothing(): void
    {
        [$gym, $member, $membership] = $this->pastDueMember();
        $stranger = User::factory()->member()->create(['gym_id' => $gym->id]);

        $this->postEvent($this->payNowEvent($gym, $stranger, $membership, 'cs_paynow_2', 'pi_paynow_2'))->assertOk();

        $this->assertDatabaseMissing('payments', ['provider_payment_id' => 'pi_paynow_2']);
        $this->assertTrue($membership->fresh()->isPastDue());
    }

    #[Test]
    public function the_trial_package_cannot_be_bought_again_after_the_trial_subscription_ends(): void
    {
        $trialPackage = $this->trialPackage();

        $gym = Gym::factory()->create([
            'gym_package_id' => $trialPackage->id,
            'subscription_status' => 'cancelling',
            'trial_ends_at' => now()->addHour(),
            'stripe_customer_id' => 'cus_trial_repeat',
            'stripe_subscription_id' => 'sub_trial_repeat',
        ]);
        $owner = $this->owner($gym);

        $this->postEvent([
            'id' => 'evt_trial_deleted',
            'object' => 'event',
            'type' => 'customer.subscription.deleted',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'sub_trial_repeat',
                'object' => 'subscription',
                'status' => 'canceled',
                'current_period_end' => time(),
                'metadata' => ['gym_id' => (string) $gym->id, 'package_id' => (string) $trialPackage->id],
            ]],
        ])->assertOk();

        $gym->refresh();
        $this->assertSame('cancelled', (string) $gym->subscription_status);
        $this->assertNull($gym->stripe_subscription_id);

        $this->mockStripeBillingConfig();
        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPublicPackageById')->with((int) $trialPackage->id)->andReturn($trialPackage);
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.checkout'), ['package_id' => $trialPackage->id])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error', 'The £0.99 trial is only available once per gym. Please choose a paid plan.');
    }

    #[Test]
    public function a_gym_whose_trial_was_recorded_as_used_cannot_start_it_again(): void
    {
        $trialPackage = $this->trialPackage();

        // What a gym looks like once a finished trial has been cleared away
        // everywhere except the record that it was used.
        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'subscription_status' => 'cancelled',
            'trial_ends_at' => null,
            'stripe_customer_id' => null,
            'stripe_subscription_id' => null,
            'settings' => ['billing' => ['trial_used_at' => now()->subMonth()->toIso8601String()]],
        ]);
        $owner = $this->owner($gym);

        $this->mockStripeBillingConfig();
        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPublicPackageById')->with((int) $trialPackage->id)->andReturn($trialPackage);
        $catalog->shouldReceive('publicPackages')->andReturn(collect([$trialPackage]));
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $this->actingAs($owner)
            ->from(route('settings.billing'))
            ->post(route('settings.billing.checkout'), ['package_id' => $trialPackage->id])
            ->assertRedirect(route('settings.billing'))
            ->assertSessionHas('error', 'The £0.99 trial is only available once per gym. Please choose a paid plan.');

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('Trial Plan')
            ->assertDontSee('Start trial');
    }

    #[Test]
    public function a_trial_bought_by_an_owner_who_never_came_back_is_set_to_end_and_recorded(): void
    {
        $trialPackage = $this->trialPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'stripe_customer_id' => 'cus_trial_hook',
            'stripe_subscription_id' => null,
        ]);
        $periodEnd = now()->addMonthNoOverflow()->startOfSecond();

        $this->useStripeKey();
        $this->stubTrialSubscription('sub_trial_hook', $trialPackage, cancelAtPeriodEnd: false, periodEnd: $periodEnd->timestamp);

        // SubscriptionController::success() never runs: the owner closed the tab.
        $this->postEvent($this->subscriptionEvent('customer.subscription.created', $gym, 'sub_trial_hook', $trialPackage, [
            'current_period_end' => $periodEnd->timestamp,
        ]))->assertOk();

        $gym->refresh();
        $this->assertSame('trial', (string) $gym->subscription_status);
        $this->assertSame('sub_trial_hook', (string) $gym->stripe_subscription_id);
        $this->assertSame((int) $trialPackage->id, (int) $gym->gym_package_id);
        $this->assertNotNull($gym->trial_ends_at);
        $this->assertSame($periodEnd->timestamp, $gym->trial_ends_at->timestamp);
        $this->assertNotEmpty(data_get($gym->settings, 'billing.trial_used_at'));

        // The £0.99 subscription must not renew into a second month.
        $update = $this->stripe->assertCalled('POST', '/v1/subscriptions/sub_trial_hook');
        $this->assertSame('true', (string) data_get($update, 'params.cancel_at_period_end'));
    }

    #[Test]
    public function a_trial_that_is_already_set_to_end_is_not_changed_again(): void
    {
        $trialPackage = $this->trialPackage();
        $usedAt = now()->subDay()->toIso8601String();
        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
            'settings' => ['billing' => ['trial_used_at' => $usedAt]],
        ]);

        $this->useStripeKey();
        $this->stubTrialSubscription('sub_trial_again', $trialPackage, cancelAtPeriodEnd: true);

        $this->postEvent($this->subscriptionEvent('customer.subscription.created', $gym, 'sub_trial_again', $trialPackage))->assertOk();

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_trial_again');
        $gym->refresh();
        $this->assertSame('trial', (string) $gym->subscription_status);
        // The first time the trial was used is kept.
        $this->assertSame($usedAt, data_get($gym->settings, 'billing.trial_used_at'));
    }

    #[Test]
    public function a_trial_set_to_end_stays_a_trial_rather_than_a_subscription_that_can_be_resumed(): void
    {
        $trialPackage = $this->trialPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $trialPackage->id,
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addMonth(),
            'stripe_subscription_id' => 'sub_trial_upd',
        ]);

        $this->useStripeKey();
        $this->stubTrialSubscription('sub_trial_upd', $trialPackage, cancelAtPeriodEnd: true);

        $this->postEvent($this->subscriptionEvent('customer.subscription.updated', $gym, 'sub_trial_upd', $trialPackage, [
            'cancel_at_period_end' => true,
        ]))->assertOk();

        $gym->refresh();
        $this->assertSame('trial', (string) $gym->subscription_status);
        $this->assertNotEmpty(data_get($gym->settings, 'billing.trial_used_at'));
        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_trial_upd');
    }

    #[Test]
    public function a_trial_turned_back_on_outside_the_app_is_set_to_end_again(): void
    {
        $trialPackage = $this->trialPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $trialPackage->id,
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addMonth(),
            'stripe_subscription_id' => 'sub_trial_renewed',
        ]);

        $this->useStripeKey();
        $this->stubTrialSubscription('sub_trial_renewed', $trialPackage, cancelAtPeriodEnd: false);

        $this->postEvent($this->subscriptionEvent('customer.subscription.updated', $gym, 'sub_trial_renewed', $trialPackage, [
            'cancel_at_period_end' => false,
        ]))->assertOk();

        $this->stripe->assertCalled('POST', '/v1/subscriptions/sub_trial_renewed');
        $this->assertSame('trial', (string) $gym->fresh()->subscription_status);
    }

    #[Test]
    public function a_trial_already_switched_to_a_paid_plan_is_not_set_to_end(): void
    {
        $trialPackage = $this->trialPackage();
        $paidPackage = GymPackage::query()->create([
            'code' => 'grow',
            'name' => 'Grow',
            'description' => 'Paid package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_grow',
            'features' => [],
            'limits' => [],
        ]);
        $gym = Gym::factory()->create([
            'gym_package_id' => $paidPackage->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_switched',
        ]);

        $this->useStripeKey();
        // Stripe already has the paid plan; this event is older than that.
        $this->stubTrialSubscription('sub_switched', $paidPackage, cancelAtPeriodEnd: false);

        $this->postEvent($this->subscriptionEvent('customer.subscription.updated', $gym, 'sub_switched', $trialPackage, [
            'cancel_at_period_end' => false,
        ]))->assertOk();

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_switched');

        // The paying gym is not put back on the trial, which would lock it
        // out when the old trial date passes.
        $gym->refresh();
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertSame((int) $paidPackage->id, (int) $gym->gym_package_id);
        $this->assertNull($gym->trial_ends_at);
    }

    #[Test]
    public function a_trial_moved_onto_a_paid_price_by_hand_is_not_set_to_end(): void
    {
        $trialPackage = $this->trialPackage();
        GymPackage::query()->create([
            'code' => 'grow',
            'name' => 'Grow',
            'description' => 'Paid package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_grow',
            'features' => [],
            'limits' => [],
        ]);
        $gym = Gym::factory()->create([
            'gym_package_id' => $trialPackage->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_repriced',
        ]);

        $this->useStripeKey();
        // Someone changed the price in the Stripe dashboard; the metadata
        // still names the trial.
        $this->stripe->stub('GET', '/v1/subscriptions/sub_repriced', [
            'id' => 'sub_repriced',
            'object' => 'subscription',
            'status' => 'active',
            'cancel_at_period_end' => false,
            'metadata' => ['package_id' => (string) $trialPackage->id],
            'items' => ['object' => 'list', 'data' => [[
                'id' => 'si_repriced',
                'object' => 'subscription_item',
                'price' => ['id' => 'price_grow', 'object' => 'price'],
            ]]],
        ]);

        $this->postEvent($this->subscriptionEvent('customer.subscription.updated', $gym, 'sub_repriced', $trialPackage))->assertOk();

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_repriced');
        $gym->refresh();
        $this->assertNotSame('trial', (string) $gym->subscription_status);
        $this->assertNull($gym->trial_ends_at);
    }

    #[Test]
    public function a_trial_moved_onto_a_paid_price_by_hand_still_takes_stripes_updates(): void
    {
        $trialPackage = $this->trialPackage();
        $paidPackage = GymPackage::query()->create([
            'code' => 'grow',
            'name' => 'Grow',
            'description' => 'Paid package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_grow',
            'features' => [],
            'limits' => [],
        ]);
        $gym = Gym::factory()->create([
            'gym_package_id' => $trialPackage->id,
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addDays(10),
            'stripe_subscription_id' => 'sub_repriced_live',
        ]);
        $this->useStripeKey();

        // Support moved the trial onto the paid price in the Stripe
        // dashboard, so the metadata still names the trial. Every event
        // Stripe sends from then on carries the paid price.
        $pricedOnGrow = ['items' => ['object' => 'list', 'data' => [[
            'id' => 'si_repriced_live',
            'object' => 'subscription_item',
            'price' => ['id' => 'price_grow', 'object' => 'price'],
        ]]]];

        // The owner stops paying and Stripe marks the plan unpaid.
        $this->postEvent(array_merge($this->subscriptionEvent('customer.subscription.updated', $gym, 'sub_repriced_live', $trialPackage, [
            'status' => 'unpaid',
        ] + $pricedOnGrow), ['id' => 'evt_repriced_unpaid']))->assertOk();

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_repriced_live');
        $gym->refresh();
        $this->assertSame('unpaid', (string) $gym->subscription_status);
        $this->assertSame((int) $paidPackage->id, (int) $gym->gym_package_id);
        $this->assertFalse($gym->hasCurrentPlan());

        // Then it pays and is set to stop at the end of the month.
        $endsAt = now()->addDays(20)->startOfSecond();
        $this->postEvent(array_merge($this->subscriptionEvent('customer.subscription.updated', $gym, 'sub_repriced_live', $trialPackage, [
            'cancel_at_period_end' => true,
            'current_period_end' => $endsAt->timestamp,
        ] + $pricedOnGrow), ['id' => 'evt_repriced_cancelling']))->assertOk();

        $gym->refresh();
        $this->assertSame('cancelling', (string) $gym->subscription_status);
        $this->assertSame((int) $paidPackage->id, (int) $gym->gym_package_id);
        $this->assertSame($endsAt->timestamp, $gym->subscription_ends_at?->timestamp);
        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_repriced_live');
    }

    #[Test]
    public function a_late_trial_created_event_does_not_bring_back_a_subscription_that_has_ended(): void
    {
        $trialPackage = $this->trialPackage();
        // The deleted event was handled first and cleared the subscription.
        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'subscription_status' => 'cancelled',
            'trial_ends_at' => null,
            'stripe_subscription_id' => null,
        ]);

        $this->useStripeKey();
        $this->stripe->stub('GET', '/v1/subscriptions/sub_trial_gone', [
            'id' => 'sub_trial_gone',
            'object' => 'subscription',
            'status' => 'canceled',
            'cancel_at_period_end' => false,
            'metadata' => ['package_id' => (string) $trialPackage->id],
        ]);

        $this->postEvent($this->subscriptionEvent('customer.subscription.created', $gym, 'sub_trial_gone', $trialPackage))->assertOk();

        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_trial_gone');
        $gym->refresh();
        $this->assertSame('cancelled', (string) $gym->subscription_status);
        $this->assertNull($gym->stripe_subscription_id);
        $this->assertNull($gym->trial_ends_at);
    }

    #[Test]
    public function an_unpaid_trial_is_not_changed_in_stripe_until_its_payment_goes_through(): void
    {
        $trialPackage = $this->trialPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
        ]);

        $this->useStripeKey();
        $this->stripe->stub('GET', '/v1/subscriptions/sub_trial_incomplete', [
            'id' => 'sub_trial_incomplete',
            'object' => 'subscription',
            'status' => 'incomplete',
            'cancel_at_period_end' => false,
            'metadata' => ['package_id' => (string) $trialPackage->id],
        ]);

        $this->postEvent($this->subscriptionEvent('customer.subscription.created', $gym, 'sub_trial_incomplete', $trialPackage, [
            'status' => 'incomplete',
        ]))->assertOk();

        // Stripe refuses most changes to an incomplete subscription; the
        // event sent once it is paid sets it to end.
        $this->stripe->assertNotCalled('POST', '/v1/subscriptions/sub_trial_incomplete');
        $this->assertNotSame('trial', (string) $gym->fresh()->subscription_status);
    }

    #[Test]
    public function a_trial_event_is_sent_again_when_stripe_cannot_be_reached(): void
    {
        $trialPackage = $this->trialPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
        ]);

        $this->useStripeKey();
        $this->stripe->stubError('GET', '/v1/subscriptions/sub_trial_offline', [
            'message' => 'Stripe is down',
            'type' => 'api_error',
        ], 500);

        $this->postEvent($this->subscriptionEvent('customer.subscription.created', $gym, 'sub_trial_offline', $trialPackage))
            ->assertStatus(500);

        // Nothing is written until Stripe can confirm the trial.
        $this->assertNull($gym->fresh()->stripe_subscription_id);
    }

    #[Test]
    public function a_trial_is_not_written_here_until_stripe_has_set_it_to_end(): void
    {
        $trialPackage = $this->trialPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'subscription_status' => 'none',
            'trial_ends_at' => null,
        ]);

        $this->useStripeKey();
        $this->stubTrialSubscription('sub_trial_end_fails', $trialPackage, cancelAtPeriodEnd: false);
        $this->stripe->stubError('POST', '/v1/subscriptions/sub_trial_end_fails', [
            'message' => 'Stripe is down',
            'type' => 'api_error',
        ], 500);

        $this->postEvent($this->subscriptionEvent('customer.subscription.created', $gym, 'sub_trial_end_fails', $trialPackage))
            ->assertStatus(500);

        // Stripe sends the event again, and the trial is written then, once
        // it is set to end. Writing it first would leave a trial that renews.
        $gym->refresh();
        $this->assertNull($gym->stripe_subscription_id);
        $this->assertSame('none', (string) $gym->subscription_status);
        $this->assertEmpty(data_get($gym->settings, 'billing.trial_used_at'));
    }

    #[Test]
    public function a_late_paid_invoice_on_a_past_due_trial_does_not_open_the_gym(): void
    {
        $trialPackage = $this->trialPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $trialPackage->id,
            'subscription_status' => 'past_due',
            'trial_ends_at' => now()->addWeek(),
            'stripe_subscription_id' => 'sub_trial_past_due',
        ]);

        $this->useStripeKey();
        $this->stripe->stub('GET', '/v1/subscriptions/sub_trial_past_due', [
            'id' => 'sub_trial_past_due',
            'object' => 'subscription',
            'status' => 'past_due',
            'cancel_at_period_end' => false,
            'current_period_end' => now()->addMonthNoOverflow()->timestamp,
            'metadata' => ['package_id' => (string) $trialPackage->id],
        ]);
        $this->stripe->stub('POST', '/v1/subscriptions/sub_trial_past_due', [
            'id' => 'sub_trial_past_due',
            'object' => 'subscription',
            'status' => 'past_due',
            'cancel_at_period_end' => true,
        ]);

        $this->postEvent([
            'id' => 'evt_trial_past_due_invoice',
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'in_trial_old',
                'object' => 'invoice',
                'subscription' => 'sub_trial_past_due',
                'amount_paid' => 99,
            ]],
        ])->assertOk();

        // Stripe still has a newer invoice open, so the gym stays past due.
        $this->assertSame('past_due', (string) $gym->fresh()->subscription_status);
    }

    #[Test]
    public function a_paid_invoice_on_a_trial_does_not_turn_it_into_a_normal_plan(): void
    {
        $trialPackage = $this->trialPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $trialPackage->id,
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addMonth(),
            'stripe_subscription_id' => 'sub_trial_invoice',
        ]);

        $this->useStripeKey();
        $this->stubTrialSubscription('sub_trial_invoice', $trialPackage, cancelAtPeriodEnd: false);

        $this->postEvent([
            'id' => 'evt_trial_invoice',
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'in_trial_1',
                'object' => 'invoice',
                'subscription' => 'sub_trial_invoice',
                'amount_paid' => 99,
            ]],
        ])->assertOk();

        $this->assertSame('trial', (string) $gym->fresh()->subscription_status);
        $this->stripe->assertCalled('POST', '/v1/subscriptions/sub_trial_invoice');
    }

    #[Test]
    public function a_trial_that_ends_by_update_is_recorded_as_used(): void
    {
        $trialPackage = $this->trialPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $trialPackage->id,
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->subMinute(),
            'stripe_subscription_id' => 'sub_trial_over',
        ]);

        $this->postEvent($this->subscriptionEvent('customer.subscription.updated', $gym, 'sub_trial_over', $trialPackage, [
            'status' => 'canceled',
            'cancel_at_period_end' => false,
        ]))->assertOk();

        $gym->refresh();
        $this->assertSame('cancelled', (string) $gym->subscription_status);
        $this->assertNull($gym->stripe_subscription_id);
        $this->assertNotEmpty(data_get($gym->settings, 'billing.trial_used_at'));
    }

    #[Test]
    public function the_subscription_package_alone_is_enough_to_record_the_trial(): void
    {
        $trialPackage = $this->trialPackage();
        // Nothing on the gym says trial any more.
        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_trial_meta',
        ]);

        $this->postEvent($this->subscriptionEvent('customer.subscription.deleted', $gym, 'sub_trial_meta', $trialPackage, [
            'status' => 'canceled',
        ]))->assertOk();

        $this->assertNotEmpty(data_get($gym->fresh()->settings, 'billing.trial_used_at'));
    }

    #[Test]
    public function the_gym_package_alone_is_enough_to_record_the_trial(): void
    {
        $trialPackage = $this->trialPackage();
        $gym = Gym::factory()->create([
            'gym_package_id' => $trialPackage->id,
            'subscription_status' => 'cancelling',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_trial_pkg',
        ]);

        $event = $this->subscriptionEvent('customer.subscription.deleted', $gym, 'sub_trial_pkg', $trialPackage, [
            'status' => 'canceled',
        ]);
        unset($event['data']['object']['metadata']['package_id']);

        $this->postEvent($event)->assertOk();

        $this->assertNotEmpty(data_get($gym->fresh()->settings, 'billing.trial_used_at'));
    }

    #[Test]
    public function a_paid_plan_that_ends_does_not_use_up_the_trial(): void
    {
        $paidPackage = GymPackage::query()->create([
            'code' => 'grow',
            'name' => 'Grow',
            'description' => 'Paid package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_grow',
            'features' => [],
            'limits' => [],
        ]);
        $gym = Gym::factory()->create([
            'gym_package_id' => $paidPackage->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'stripe_subscription_id' => 'sub_paid_end',
        ]);

        $this->postEvent($this->subscriptionEvent('customer.subscription.deleted', $gym, 'sub_paid_end', $paidPackage, [
            'status' => 'canceled',
        ]))->assertOk();

        $this->assertEmpty(data_get($gym->fresh()->settings, 'billing.trial_used_at'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function subscriptionEvent(string $type, Gym $gym, string $subscriptionId, GymPackage $package, array $overrides = []): array
    {
        return [
            'id' => 'evt_' . $type . '_' . $subscriptionId,
            'object' => 'event',
            'type' => $type,
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => array_merge([
                'id' => $subscriptionId,
                'object' => 'subscription',
                'status' => 'active',
                'cancel_at_period_end' => false,
                'current_period_end' => now()->addMonthNoOverflow()->timestamp,
                'metadata' => ['gym_id' => (string) $gym->id, 'package_id' => (string) $package->id],
            ], $overrides)],
        ];
    }

    /**
     * What Stripe returns when the webhook reads the subscription back, and
     * its answer to being told to end at the period end.
     */
    private function stubTrialSubscription(string $subscriptionId, GymPackage $package, bool $cancelAtPeriodEnd, ?int $periodEnd = null): void
    {
        $subscription = [
            'id' => $subscriptionId,
            'object' => 'subscription',
            'status' => 'active',
            'cancel_at_period_end' => $cancelAtPeriodEnd,
            'current_period_end' => $periodEnd ?? now()->addMonthNoOverflow()->timestamp,
            'metadata' => ['package_id' => (string) $package->id],
        ];

        $this->stripe->stub('GET', '/v1/subscriptions/' . $subscriptionId, $subscription);
        $this->stripe->stub('POST', '/v1/subscriptions/' . $subscriptionId, ['cancel_at_period_end' => true] + $subscription);
    }

    private function useStripeKey(): void
    {
        config()->set('services.stripe.secret', 'sk_test_missed_return');
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postEvent(array $body): TestResponse
    {
        $payload = json_encode($body, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, self::WEBHOOK_SECRET);

        return $this->call(
            'POST',
            route('webhooks.stripe'),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => 't=' . $timestamp . ',v1=' . $signature,
            ],
            $payload
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function smsTopUpEvent(Gym $gym, SmsTopupProduct $product, string $sessionId): array
    {
        return [
            'id' => 'evt_' . $sessionId,
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => $sessionId,
                'object' => 'checkout.session',
                'mode' => 'payment',
                'payment_status' => 'paid',
                'amount_total' => 1000,
                'currency' => 'gbp',
                'customer' => null,
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'gym_uuid' => (string) $gym->uuid,
                    'sms_topup_product_id' => (string) $product->id,
                ],
            ]],
        ];
    }

    /**
     * An owner of a GBP gym on a plan, who can reach the SMS pages.
     *
     * @return array{0: Gym, 1: User}
     */
    private function smsOwner(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'sms-owner',
            'name' => 'SMS Owner Package',
            'description' => 'Test package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'billing_currency' => 'GBP',
        ]);

        return [$gym, $this->owner($gym)];
    }

    /**
     * The owner's browser lands on the success page, which asks Stripe for
     * the session (answered here by the fake client).
     *
     * @param  array<string, mixed>  $session
     */
    private function ownerReturnsFromSmsCheckout(User $owner, array $session): TestResponse
    {
        $this->mockStripeBillingConfig();
        $this->stripe->stub('GET', '/v1/checkout/sessions/' . $session['id'], $session);

        return $this->actingAs($owner)
            ->get(route('addons.sms.topup.success', ['session_id' => $session['id']]));
    }

    private function assertSmsCreditedOnce(Gym $gym, string $sessionId): void
    {
        $addon = GymSmsAddon::query()->where('gym_id', $gym->id)->sole();
        $this->assertSame(1000, (int) $addon->credit_balance_pence);
        $this->assertDatabaseCount('sms_credit_ledger', 1);
        $this->assertDatabaseHas('sms_credit_ledger', [
            'gym_sms_addon_id' => $addon->id,
            'type' => 'topup',
            'amount_pence' => 1000,
            'reference' => $sessionId,
        ]);
    }

    /**
     * A second node in the cluster, whose gyms have their own ids.
     */
    private function clientNode(): void
    {
        ServerNode::query()->create([
            'uuid' => 'missed-return-client-node',
            'name' => 'Client node',
            'url' => 'http://127.0.0.2',
            'region' => 'test',
            'api_token_hash' => 'test-token-hash',
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
            'max_tenants' => 100,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payNowEvent(Gym $gym, User $member, Membership $membership, string $sessionId, string $intentId): array
    {
        return [
            'id' => 'evt_' . $sessionId,
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'account' => 'acct_paynow_gym',
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => $sessionId,
                'object' => 'checkout.session',
                'mode' => 'payment',
                'payment_status' => 'paid',
                'payment_intent' => $intentId,
                'customer' => 'cus_paynow_member',
                'amount_total' => 3000,
                'currency' => 'gbp',
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'member_id' => (string) $member->id,
                    'membership_id' => (string) $membership->id,
                    'source' => 'member_portal_pay_now',
                    'save_card' => '0',
                ],
            ]],
        ];
    }

    /**
     * @return array{0: Gym, 1: User, 2: Membership}
     */
    private function pastDueMember(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-paynow',
            'name' => 'Pay Now Package',
            'description' => 'Test package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => true,
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM,
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_paynow_gym',
            'connected_at' => now(),
            'last_verified_at' => now(),
            'metadata' => ['connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM],
        ]);

        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'approved_at' => now()]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'price' => 30, 'billing_period' => 'monthly']);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'auto_renew' => true,
            'start_date' => now()->subMonth()->toDateString(),
            'next_billing_date' => now()->toDateString(),
        ]);

        app(MembershipBillingStateService::class)->recordMissingPaymentMethod(
            $membership,
            now()->startOfDay(),
            now()->addMonth()->subDay()->endOfDay(),
            notify: false,
        );
        $this->assertTrue($membership->fresh()->isPastDue());

        return [$gym, $member, $membership->fresh()];
    }

    private function usePortalHost(): void
    {
        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
    }

    /**
     * What Stripe says about the checkout when the member's browser comes
     * back, without asking Stripe.
     */
    private function verifiedPayNow(Membership $membership, string $sessionId, string $intentId): void
    {
        $this->mock(StripeMemberBillingService::class, function ($mock) use ($membership, $sessionId, $intentId): void {
            $mock->shouldReceive('verifyPayNowSession')->andReturn([
                'session_id' => $sessionId,
                'payment_intent_id' => $intentId,
                'customer_id' => 'cus_paynow_member',
                'payment_method_id' => '',
                'amount' => 30.0,
                'currency' => 'GBP',
                'membership_id' => (int) $membership->id,
            ]);
        });
    }

    private function smsProduct(): SmsTopupProduct
    {
        return SmsTopupProduct::query()->create([
            'name' => 'GBP 10 SMS Credits',
            'credit_amount_pence' => 1000,
            'price_pence' => 1000,
            'stripe_price_id' => 'price_sms_topup_1000',
            'is_active' => true,
            'display_order' => 1,
        ]);
    }

    private function trialPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'trial',
            'name' => 'Trial Plan',
            'description' => 'Trial package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0.99,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_trial_099',
            'features' => [],
            'limits' => [],
        ]);
    }

    private function owner(Gym $gym): User
    {
        return User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);
    }

    private function mockStripeBillingConfig(): void
    {
        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_trial',
            'secret' => 'sk_test_trial',
            'webhook_secret' => self::WEBHOOK_SECRET,
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);
    }
}
