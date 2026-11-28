<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\MembershipBillingStateService;
use App\Services\StripeConnectedAccountService;
use App\Services\StripeMemberBillingService;
use App\Services\StripePartnerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * A gym that moved to another Stripe account kept its members' customer and
 * card ids from the old one. Charging them failed with "No such customer",
 * every retry failed the same way, the member went past due, and Checkout
 * refused the old customer too, so they could not even add a new card.
 */
class StripeMemberAccountChangeTest extends TestCase
{
    use RefreshDatabase;

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stripe = FakeStripeHttpClient::install();
        GymPaymentConnection::flushStorageReadyMemo();
        MemberBillingProfile::flushStorageReadyMemo();
        config()->set('services.stripe.secret', 'sk_test_platform');
        config()->set('services.stripe_accounts.application_fee_percent', 0);
        config()->set('services.stripe_accounts.application_fee_fixed_minor', 0);
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function moving_to_another_stripe_account_sets_the_old_cards_aside(): void
    {
        [$gym, $member, $membership, $connection] = $this->memberWithStripe('acct_old');
        $profile = $this->savedCard($gym, $member, 'cus_old', 'pm_old');

        [$otherGym, $otherMember] = $this->memberWithStripe('acct_other');
        $otherProfile = $this->savedCard($otherGym, $otherMember, 'cus_other', 'pm_other');

        $connection->forceFill(['provider_account_id' => 'acct_new'])->save();

        $profile->refresh();
        $this->assertNull($profile->provider_customer_id);
        $this->assertArrayNotHasKey('payment_method_id', $profile->metadata);
        $this->assertArrayNotHasKey('card_last4', $profile->metadata);
        $this->assertTrue($profile->action_required);
        $this->assertSame(StripeMemberBillingService::ACCOUNT_CHANGED_REASON, $profile->action_reason);

        $setAside = $profile->metadata[StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY][0];
        $this->assertSame('acct_old', $setAside['account_id']);
        $this->assertSame('cus_old', $setAside['customer_id']);
        $this->assertSame('pm_old', $setAside['payment_method_id']);
        $this->assertSame('4242', $setAside['card_last4']);

        // Nothing left to charge, so the nightly run asks for a card instead
        // of failing on the old one.
        $this->assertNull(app(MembershipBillingStateService::class)->paymentMethodOnFile($membership));
        $this->assertNull(app(StripeMemberBillingService::class)->savedCardProfile($membership));

        // Another gym's members are not touched.
        $otherProfile->refresh();
        $this->assertSame('cus_other', $otherProfile->provider_customer_id);
        $this->assertSame('pm_other', $otherProfile->metadata['payment_method_id']);
        $this->assertFalse($otherProfile->action_required);

        $this->stripe->assertNotCalled('POST', '/v1/payment_intents');
    }

    #[Test]
    public function moving_back_to_the_first_account_puts_its_cards_back(): void
    {
        // The owner picks the wrong account in Stripe's account picker, then
        // reconnects the right one.
        [$gym, $member, $membership] = $this->memberWithStripe('acct_first');
        $profile = $this->savedCard($gym, $member, 'cus_first', 'pm_first');

        [$resaver, $resaverMembership] = $this->anotherMember($gym);
        $resaverProfile = $this->savedCard($gym, $resaver, 'cus_first_2', 'pm_first_2', 'acct_first');

        // Stripe said this one's card was gone from the first account.
        [$gone] = $this->anotherMember($gym);
        $goneProfile = MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $gone->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'metadata' => [
                StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY => [[
                    'account_id' => 'acct_first',
                    'customer_id' => 'cus_gone',
                    'payment_method_id' => 'pm_gone',
                    'reason' => StripeMemberBillingService::SET_ASIDE_MISSING_AT_STRIPE,
                    'set_aside_at' => now()->subWeek()->toIso8601String(),
                ]],
            ],
        ]);

        $partner = app(StripePartnerService::class);
        $partner->persistConnection($gym, 'sandbox', ['stripe_user_id' => 'acct_wrong', 'access_token' => 'sk_test_wrong']);

        $this->assertNull($profile->fresh()->provider_customer_id);
        $this->assertNull(app(StripeMemberBillingService::class)->savedCardProfile($membership));
        // Asked for a card now, not when the renewal fails.
        $this->assertTrue($membership->fresh()->needsPaymentMethod());

        // One member adds a card while the wrong account is connected.
        app(StripeMemberBillingService::class)->rememberCard($gym, $resaver, 'cus_wrong', 'pm_wrong', 'mastercard', '5555');
        $this->assertSame('acct_wrong', StripeMemberBillingService::profileAccountId($resaverProfile->fresh()));

        $partner->persistConnection($gym, 'sandbox', ['stripe_user_id' => 'acct_first', 'access_token' => 'sk_test_first']);

        $profile->refresh();
        $this->assertSame('cus_first', $profile->provider_customer_id);
        $this->assertSame('pm_first', $profile->metadata['payment_method_id']);
        $this->assertSame('4242', $profile->metadata['card_last4']);
        $this->assertSame('acct_first', StripeMemberBillingService::profileAccountId($profile));
        $this->assertFalse($profile->action_required);
        $this->assertNull($profile->action_reason);
        $this->assertFalse($membership->fresh()->needsPaymentMethod());
        // Kept for the record, marked as put back.
        $this->assertNotNull($profile->metadata[StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY][0]['restored_at'] ?? null);

        // The card saved on the wrong account is set aside, and the first
        // account's card is back.
        $resaverProfile->refresh();
        $this->assertSame('cus_first_2', $resaverProfile->provider_customer_id);
        $this->assertSame('pm_first_2', $resaverProfile->metadata['payment_method_id']);
        $wrong = collect($resaverProfile->metadata[StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY])
            ->firstWhere('account_id', 'acct_wrong');
        $this->assertSame('cus_wrong', $wrong['customer_id']);
        $this->assertSame('pm_wrong', $wrong['payment_method_id']);
        $this->assertFalse($resaverMembership->fresh()->needsPaymentMethod());

        // A card Stripe said it does not have is never put back.
        $goneProfile->refresh();
        $this->assertNull($goneProfile->provider_customer_id);
        $this->assertArrayNotHasKey('payment_method_id', $goneProfile->metadata);

        // And the first card is charged again, on the first account.
        $this->stripe->stub('POST', '/v1/payment_intents', [
            'id' => 'pi_first_again',
            'object' => 'payment_intent',
            'status' => 'succeeded',
        ]);
        $payment = $this->pendingPayment($gym, $member, $membership);
        $saved = app(StripeMemberBillingService::class)->savedCardProfile($membership);
        $this->assertNotNull($saved);

        $this->assertTrue(app(StripeMemberBillingService::class)->chargeSavedCard($membership, $payment, $saved));
        $charge = $this->stripe->assertCalled('POST', '/v1/payment_intents')['params'];
        $this->assertSame('cus_first', $charge['customer']);
        $this->assertSame('pm_first', $charge['payment_method']);
        $this->assertSame('acct_first', $this->stripe->accountHeaderFor('POST', '/v1/payment_intents'));
        $this->assertSame('succeeded', $payment->fresh()->status);
    }

    #[Test]
    public function a_subscription_still_running_in_the_old_account_is_kept_so_nothing_charges_on_top(): void
    {
        [$gym, $member, $membership, $connection] = $this->memberWithStripe('acct_old');
        $profile = MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_old_sub',
            'provider_subscription_id' => 'sub_old',
            'subscription_status' => 'active',
        ]);

        $connection->forceFill(['provider_account_id' => 'acct_new'])->save();

        $profile->refresh();
        $this->assertSame('sub_old', $profile->provider_subscription_id);
        $this->assertSame('active', $profile->subscription_status);
        $this->assertNull($profile->provider_customer_id);
        $this->assertTrue($profile->action_required);
        $this->assertSame('sub_old', $profile->metadata[StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY][0]['subscription_id']);

        // The subscription still bills them, so they are not asked for a card.
        $this->assertFalse($membership->fresh()->needsPaymentMethod());
    }

    #[Test]
    public function reconnecting_the_same_account_leaves_the_cards_alone(): void
    {
        [$gym, $member, , $connection] = $this->memberWithStripe('acct_same');
        $profile = $this->savedCard($gym, $member, 'cus_same', 'pm_same');

        $connection->forceFill(['status' => 'disconnected'])->save();
        $connection->forceFill(['status' => 'connected', 'provider_account_id' => 'acct_same', 'connected_at' => now()])->save();

        $profile->refresh();
        $this->assertSame('cus_same', $profile->provider_customer_id);
        $this->assertSame('pm_same', $profile->metadata['payment_method_id']);
        $this->assertFalse($profile->action_required);
    }

    #[Test]
    public function a_card_saved_on_another_account_is_not_charged(): void
    {
        [$gym, $member, $membership] = $this->memberWithStripe('acct_now');
        $profile = $this->savedCard($gym, $member, 'cus_before', 'pm_before', 'acct_before');
        $payment = $this->pendingPayment($gym, $member, $membership);

        $charged = app(StripeMemberBillingService::class)->chargeSavedCard($membership, $payment, $profile);

        $this->assertFalse($charged);
        $this->stripe->assertNotCalled('POST', '/v1/payment_intents');

        $payment->refresh();
        $this->assertSame('failed', $payment->status);
        $this->assertSame(MembershipBillingStateService::CODE_NO_PAYMENT_METHOD, $payment->failure_code);
        $this->assertNotNull($payment->next_retry_at);

        $profile->refresh();
        $this->assertNull($profile->provider_customer_id);
        $this->assertArrayNotHasKey('payment_method_id', $profile->metadata);
        $this->assertSame('acct_before', $profile->metadata[StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY][0]['account_id']);
    }

    #[Test]
    public function stripe_not_knowing_the_customer_sets_the_card_aside_instead_of_retrying_it(): void
    {
        [$gym, $member, $membership] = $this->memberWithStripe('acct_now');
        // Saved before accounts were noted on profiles.
        $profile = $this->savedCard($gym, $member, 'cus_elsewhere', 'pm_elsewhere');
        $payment = $this->pendingPayment($gym, $member, $membership);

        $this->stripe->stubError('POST', '/v1/payment_intents', [
            'type' => 'invalid_request_error',
            'code' => 'resource_missing',
            'param' => 'customer',
            'message' => "No such customer: 'cus_elsewhere'",
        ], 400);

        $this->assertFalse(app(StripeMemberBillingService::class)->chargeSavedCard($membership, $payment, $profile));

        $payment->refresh();
        $this->assertSame('failed', $payment->status);
        $this->assertSame(MembershipBillingStateService::CODE_NO_PAYMENT_METHOD, $payment->failure_code);
        $this->assertSame(MembershipBillingStateService::REASON_NO_PAYMENT_METHOD, $payment->failure_reason);
        $this->assertNotNull($payment->next_retry_at);

        $profile->refresh();
        $this->assertNull($profile->provider_customer_id);
        $this->assertTrue($profile->action_required);
        $this->assertSame('cus_elsewhere', $profile->metadata[StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY][0]['customer_id']);
        $this->assertNull(app(MembershipBillingStateService::class)->paymentMethodOnFile($membership));
    }

    #[Test]
    public function only_the_card_is_set_aside_when_stripe_says_only_the_card_is_missing(): void
    {
        [$gym, $member, $membership] = $this->memberWithStripe('acct_now');
        $profile = $this->savedCard($gym, $member, 'cus_fine', 'pm_deleted', 'acct_now');
        $payment = $this->pendingPayment($gym, $member, $membership);

        $this->stripe->stubError('POST', '/v1/payment_intents', [
            'type' => 'invalid_request_error',
            'code' => 'resource_missing',
            'param' => 'payment_method',
            'message' => "No such PaymentMethod: 'pm_deleted'",
        ], 400);

        $this->assertFalse(app(StripeMemberBillingService::class)->chargeSavedCard($membership, $payment, $profile));
        $this->assertSame(MembershipBillingStateService::CODE_NO_PAYMENT_METHOD, $payment->fresh()->failure_code);

        $profile->refresh();
        $this->assertSame('cus_fine', $profile->provider_customer_id);
        $this->assertSame('acct_now', StripeMemberBillingService::profileAccountId($profile));
        $this->assertArrayNotHasKey('payment_method_id', $profile->metadata);
        $this->assertTrue($profile->action_required);
        $this->assertSame(StripeMemberBillingService::CARD_MISSING_REASON, $profile->action_reason);

        $entry = $profile->metadata[StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY][0];
        $this->assertSame('pm_deleted', $entry['payment_method_id']);
        $this->assertArrayNotHasKey('customer_id', $entry);
        $this->assertSame(StripeMemberBillingService::SET_ASIDE_MISSING_AT_STRIPE, $entry['reason']);
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function errorsThatSayNothingAboutTheCard(): array
    {
        return [
            'another parameter' => [[
                'type' => 'invalid_request_error',
                'code' => 'parameter_invalid_integer',
                'param' => 'amount',
                'message' => 'Invalid integer: 30.5',
            ]],
            'a key in the wrong mode' => [[
                'type' => 'invalid_request_error',
                'code' => 'resource_missing',
                'param' => 'customer',
                'message' => "No such customer: 'cus_kept'; a similar object exists in live mode, but a test mode key was used to make this request.",
            ]],
            'another customer' => [[
                'type' => 'invalid_request_error',
                'code' => 'resource_missing',
                'param' => 'customer',
                'message' => "No such customer: 'cus_someone_else'",
            ]],
        ];
    }

    #[Test]
    #[DataProvider('errorsThatSayNothingAboutTheCard')]
    public function a_refusal_that_says_nothing_about_the_card_leaves_it_on_file(array $error): void
    {
        [$gym, $member, $membership] = $this->memberWithStripe('acct_now');
        $profile = $this->savedCard($gym, $member, 'cus_kept', 'pm_kept', 'acct_now');
        $payment = $this->pendingPayment($gym, $member, $membership);

        $this->stripe->stubError('POST', '/v1/payment_intents', $error, 400);

        $this->assertFalse(app(StripeMemberBillingService::class)->chargeSavedCard($membership, $payment, $profile));

        // Failed as before, to be tried again, with the card still there.
        $this->assertSame('STRIPE_ERROR', $payment->fresh()->failure_code);

        $profile->refresh();
        $this->assertSame('cus_kept', $profile->provider_customer_id);
        $this->assertSame('pm_kept', $profile->metadata['payment_method_id']);
        $this->assertFalse($profile->action_required);
        $this->assertArrayNotHasKey(StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY, $profile->metadata);
        $this->assertFalse($membership->fresh()->needsPaymentMethod());
    }

    #[Test]
    public function a_charge_that_goes_through_notes_the_account_on_the_card(): void
    {
        [$gym, $member, $membership] = $this->memberWithStripe('acct_now');
        $profile = $this->savedCard($gym, $member, 'cus_ok', 'pm_ok');
        $payment = $this->pendingPayment($gym, $member, $membership);

        $this->stripe->stub('POST', '/v1/payment_intents', [
            'id' => 'pi_ok',
            'object' => 'payment_intent',
            'status' => 'succeeded',
        ]);

        $this->assertTrue(app(StripeMemberBillingService::class)->chargeSavedCard($membership, $payment, $profile));
        $this->assertSame('acct_now', StripeMemberBillingService::profileAccountId($profile->fresh()));
    }

    #[Test]
    public function adding_a_card_after_the_account_changed_makes_a_customer_on_the_new_account(): void
    {
        [$gym, $member] = $this->memberWithStripe('acct_now');
        $this->savedCard($gym, $member, 'cus_before', 'pm_before', 'acct_before');

        $this->stripe->stub('POST', '/v1/customers', ['id' => 'cus_now', 'object' => 'customer']);
        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => 'cs_setup_now',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.test/cs_setup_now',
        ]);

        $session = app(StripeMemberBillingService::class)->createCardSetupSession($gym, $member, 'https://gym.test/ok', 'https://gym.test/cancel');

        $this->assertSame('cs_setup_now', $session['session_id']);
        $this->assertSame('cus_now', $this->stripe->assertCalled('POST', '/v1/checkout/sessions')['params']['customer']);
        $this->assertSame('acct_now', $this->stripe->accountHeaderFor('POST', '/v1/customers'));

        $profile = MemberBillingProfile::findForGymMember($gym->id, $member->id, 'stripe');
        $this->assertSame('cus_now', $profile->provider_customer_id);
        $this->assertSame('acct_now', StripeMemberBillingService::profileAccountId($profile));
        $this->assertSame('cus_before', $profile->metadata[StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY][0]['customer_id']);
    }

    #[Test]
    public function checkout_refusing_an_old_customer_is_tried_again_with_a_new_one(): void
    {
        [$gym, $member] = $this->memberWithStripe('acct_now');
        // From before accounts were noted, and not on this account.
        $this->savedCard($gym, $member, 'cus_ghost', 'pm_ghost');

        $this->stripe->stub('POST', '/v1/customers', ['id' => 'cus_fresh', 'object' => 'customer']);
        $this->stripe->stubSequence('POST', '/v1/checkout/sessions', [
            [['error' => [
                'type' => 'invalid_request_error',
                'code' => 'resource_missing',
                'param' => 'customer',
                'message' => "No such customer: 'cus_ghost'",
            ]], 400],
            [['id' => 'cs_fresh', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.test/cs_fresh']],
        ]);

        $session = app(StripeMemberBillingService::class)->createCardSetupSession($gym, $member, 'https://gym.test/ok', 'https://gym.test/cancel');

        $this->assertSame('cs_fresh', $session['session_id']);
        $attempts = $this->stripe->requestsFor('POST', '/v1/checkout/sessions');
        $this->assertCount(2, $attempts);
        $this->assertSame('cus_ghost', $attempts[0]['params']['customer']);
        $this->assertSame('cus_fresh', $attempts[1]['params']['customer']);

        $profile = MemberBillingProfile::findForGymMember($gym->id, $member->id, 'stripe');
        $this->assertSame('cus_fresh', $profile->provider_customer_id);
        $this->assertSame('acct_now', StripeMemberBillingService::profileAccountId($profile));
    }

    #[Test]
    public function saving_a_card_notes_the_account_and_clears_the_prompt(): void
    {
        [$gym, $member, , $connection] = $this->memberWithStripe('acct_old');
        $this->savedCard($gym, $member, 'cus_old', 'pm_old');
        $connection->forceFill(['provider_account_id' => 'acct_new'])->save();

        $profile = app(StripeMemberBillingService::class)->rememberCard($gym, $member, 'cus_new', 'pm_new', 'visa', '1111');

        $this->assertSame('cus_new', $profile->provider_customer_id);
        $this->assertSame('pm_new', $profile->metadata['payment_method_id']);
        $this->assertSame('acct_new', StripeMemberBillingService::profileAccountId($profile));
        $this->assertFalse($profile->action_required);
        $this->assertNull($profile->action_reason);
    }

    #[Test]
    public function the_repair_sets_aside_only_cards_stripe_said_it_does_not_have(): void
    {
        [$gym, $member, $membership] = $this->memberWithStripe('acct_now');
        $stale = $this->savedCard($gym, $member, 'cus_stale', 'pm_stale');
        $this->failedCharge($gym, $member, $membership, "Card payment could not be taken: No such customer: 'cus_stale'");

        // Failed on an old customer, but has saved a new card since.
        [$otherGym, $otherMember, $otherMembership] = $this->memberWithStripe('acct_other');
        $resaved = $this->savedCard($otherGym, $otherMember, 'cus_resaved', 'pm_resaved');
        $this->failedCharge($otherGym, $otherMember, $otherMembership, "Card payment could not be taken: No such customer: 'cus_long_gone'");

        // Failed while the node's key was in the wrong mode: the card is fine.
        [$modeGym, $modeMember, $modeMembership] = $this->memberWithStripe('acct_mode');
        $wrongMode = $this->savedCard($modeGym, $modeMember, 'cus_live', 'pm_live');
        $this->failedCharge($modeGym, $modeMember, $modeMembership, "Card payment could not be taken: No such customer: 'cus_live'; a similar object exists in live mode, but a test mode key was used to make this request.");

        $migration = require base_path('database/migrations/2026_09_27_150000_set_aside_stripe_cards_the_gym_account_no_longer_has.php');
        $migration->up();
        $migration->up();

        $stale->refresh();
        $this->assertNull($stale->provider_customer_id);
        $this->assertArrayNotHasKey('payment_method_id', $stale->metadata);
        $this->assertTrue($stale->action_required);
        $this->assertCount(1, $stale->metadata[StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY]);
        $this->assertSame(
            StripeMemberBillingService::SET_ASIDE_MISSING_AT_STRIPE,
            $stale->metadata[StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY][0]['reason']
        );
        // Asked for a card before the due date, not when the renewal fails.
        $this->assertTrue($membership->fresh()->needsPaymentMethod());

        $resaved->refresh();
        $this->assertSame('cus_resaved', $resaved->provider_customer_id);
        $this->assertSame('pm_resaved', $resaved->metadata['payment_method_id']);
        $this->assertFalse($resaved->action_required);
        $this->assertFalse($otherMembership->fresh()->needsPaymentMethod());

        $wrongMode->refresh();
        $this->assertSame('cus_live', $wrongMode->provider_customer_id);
        $this->assertSame('pm_live', $wrongMode->metadata['payment_method_id']);
        $this->assertFalse($modeMembership->fresh()->needsPaymentMethod());
    }

    #[Test]
    public function connecting_another_account_through_stripe_sets_the_cards_aside(): void
    {
        [$gym, $member, $membership] = $this->memberWithStripe('acct_before_connect');
        $profile = $this->savedCard($gym, $member, 'cus_before_connect', 'pm_before_connect');

        app(StripePartnerService::class)->persistConnection($gym, 'sandbox', [
            'stripe_user_id' => 'acct_after_connect',
            'access_token' => 'sk_test_after_connect',
        ]);

        $profile->refresh();
        $this->assertNull($profile->provider_customer_id);
        $this->assertArrayNotHasKey('payment_method_id', $profile->metadata);
        $entry = $profile->metadata[StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY][0];
        $this->assertSame('acct_before_connect', $entry['account_id']);
        $this->assertSame(StripeMemberBillingService::SET_ASIDE_ACCOUNT_CHANGE, $entry['reason']);
        $this->assertTrue($membership->fresh()->needsPaymentMethod());
    }

    /**
     * Another member of the same gym, with a membership that renews by
     * itself.
     *
     * @return array{0: User, 1: Membership}
     */
    private function anotherMember(Gym $gym): array
    {
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'approved_at' => now()]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'auto_renew' => true,
            'currency' => 'GBP',
            'start_date' => now()->subMonth()->toDateString(),
        ]);

        return [$member, $membership];
    }

    private function failedCharge(Gym $gym, User $member, Membership $membership, string $reason): Payment
    {
        return Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'amount' => 30,
            'currency' => 'GBP',
            'status' => 'failed',
            'failure_reason' => $reason,
            'failure_code' => 'STRIPE_ERROR',
        ]);
    }

    /**
     * @return array{0: Gym, 1: User, 2: Membership, 3: GymPaymentConnection}
     */
    private function memberWithStripe(string $accountId): array
    {
        $gym = Gym::factory()->create(['currency' => 'GBP']);

        $connection = GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_OAUTH,
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => $accountId,
            'access_token' => 'sk_test_gym_token',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'approved_at' => now()]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'auto_renew' => true,
            'currency' => 'GBP',
            'start_date' => now()->subMonth()->toDateString(),
        ]);

        return [$gym, $member, $membership, $connection];
    }

    private function savedCard(Gym $gym, User $member, string $customerId, string $paymentMethodId, ?string $accountId = null): MemberBillingProfile
    {
        return MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => $customerId,
            'metadata' => array_filter([
                'payment_method_id' => $paymentMethodId,
                'card_brand' => 'visa',
                'card_last4' => '4242',
                StripeMemberBillingService::PROFILE_ACCOUNT_KEY => $accountId,
            ]),
        ]);
    }

    private function pendingPayment(Gym $gym, User $member, Membership $membership): Payment
    {
        return Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'amount' => 30,
            'currency' => 'GBP',
            'status' => 'pending',
            'retry_count' => 0,
        ]);
    }
}
