<?php

namespace Tests\Feature\TenantWebsite;

use App\Events\PaymentSucceeded;
use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Jobs\ProcessBilling;
use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\ContractFinishedNotification;
use App\Notifications\MembershipPaymentFailedNotification;
use App\Services\GymPackageCatalogService;
use App\Services\StripeMemberBillingService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * A recurring membership bought on the gym's website is a Stripe subscription
 * on the gym's own account. The checkout return records the first month.
 * Stripe then reports the same money again as the subscription's first
 * invoice, through the Connect webhook, and that must not become a second
 * payment: revenue would count it twice, staff would be told twice, and the
 * ledger would hold two refundable rows for one charge.
 */
class WebsiteStripeSubscriptionFirstInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'whsec_website_subscription';

    private const ACCOUNT = 'acct_website_subscription';

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(TenantLocalePrefixRedirect::class);

        config([
            'cluster.node_role' => 'client',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.url' => 'https://gyms.software',
            'app.soft_maintenance_mode' => false,
            'services.stripe.secret' => 'sk_test_website_subscription',
            'services.stripe.webhook_secret' => self::WEBHOOK_SECRET,
            // No platform fee, so the charge is all these tests look at.
            'services.stripe_accounts.application_fee_percent' => 0,
            'services.stripe_accounts.application_fee_fixed_minor' => 0,
        ]);

        $this->stripe = FakeStripeHttpClient::install();
        GymPaymentConnection::flushStorageReadyMemo();
        Mail::fake();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function the_first_invoice_of_a_website_signup_is_not_recorded_a_second_time(): void
    {
        [, $plan] = $this->websiteWithStripe('GBP', 30.00);
        $membership = $this->completeWebsiteSubscriptionCheckout($plan, 'cs_web_first', 'sub_web_first', 3000, 'gbp');

        $this->assertSame(1, $this->succeededPayments($membership)->count());

        Event::fake([PaymentSucceeded::class]);

        // Stripe raises both for a paid invoice, usually at the same moment.
        $this->postInvoiceEvent('invoice.paid', 'in_web_first', 'sub_web_first', 'subscription_create', 3000, 'gbp')->assertOk();
        $this->postInvoiceEvent('invoice.payment_succeeded', 'in_web_first', 'sub_web_first', 'subscription_create', 3000, 'gbp')->assertOk();

        $payments = $this->succeededPayments($membership);
        $this->assertCount(1, $payments);
        $this->assertSame('cs_web_first', $payments->first()->provider_payment_id);
        $this->assertSame('in_web_first', data_get($payments->first()->metadata, 'stripe_invoice_id'));
        $this->assertNotNull($payments->first()->billing_period_start);
        $this->assertDatabaseMissing('payments', ['provider_payment_id' => 'in_web_first']);

        // The checkout return does not announce the payment either, so the
        // staff hear nothing from this invoice rather than a second time.
        Event::assertNotDispatched(PaymentSucceeded::class);
        $this->assertFalse($membership->fresh()->isPastDue());
    }

    #[Test]
    public function a_late_failure_for_the_first_invoice_leaves_the_new_member_paid(): void
    {
        [, $plan] = $this->websiteWithStripe('GBP', 30.00);
        $membership = $this->completeWebsiteSubscriptionCheckout($plan, 'cs_web_retry', 'sub_web_retry', 3000, 'gbp');

        // The member's first card was declined in Checkout before the second
        // one went through, and Stripe reports that attempt after the return.
        $this->postInvoiceEvent('invoice.payment_failed', 'in_web_retry', 'sub_web_retry', 'subscription_create', 3000, 'gbp')->assertOk();

        $this->assertCount(1, $this->succeededPayments($membership));
        $this->assertSame(0, Payment::query()->where('membership_id', $membership->id)->where('status', 'failed')->count());
        $this->assertFalse($membership->fresh()->isPastDue());
    }

    #[Test]
    public function the_next_months_invoice_is_still_recorded_as_a_payment_of_its_own(): void
    {
        [, $plan] = $this->websiteWithStripe('GBP', 30.00);
        $membership = $this->completeWebsiteSubscriptionCheckout($plan, 'cs_web_cycle', 'sub_web_cycle', 3000, 'gbp');
        $this->postInvoiceEvent('invoice.paid', 'in_web_cycle_1', 'sub_web_cycle', 'subscription_create', 3000, 'gbp')->assertOk();

        Event::fake([PaymentSucceeded::class]);

        $this->postInvoiceEvent('invoice.paid', 'in_web_cycle_2', 'sub_web_cycle', 'subscription_cycle', 3000, 'gbp', now()->addMonth())->assertOk();

        $this->assertCount(2, $this->succeededPayments($membership));
        $renewal = Payment::query()->where('provider_payment_id', 'in_web_cycle_2')->sole();
        $this->assertSame('succeeded', $renewal->status);
        $this->assertEqualsWithDelta(30.0, (float) $renewal->amount, 0.001);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    }

    #[Test]
    public function a_gym_east_of_utc_gets_its_renewal_dates_on_its_own_calendar(): void
    {
        // 08:00 on 28 Sep in Sydney is still 27 Sep in UTC.
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-09-27 22:00:00', 'UTC'));

        [$gym, $plan] = $this->websiteWithStripe('GBP', 30.00);
        $gym->forceFill(['timezone' => 'Australia/Sydney'])->save();

        $membership = $this->completeWebsiteSubscriptionCheckout($plan, 'cs_web_syd', 'sub_web_syd', 3000, 'gbp');

        // A webhook starts in the server's zone, whatever ran before it.
        \App\Services\TenantContext::applyGymTimezone('UTC');
        $this->postInvoiceEvent('invoice.paid', 'in_web_syd_1', 'sub_web_syd', 'subscription_create', 3000, 'gbp')->assertOk();
        $this->assertSame('2026-10-28', $membership->fresh()->next_billing_date?->toDateString());

        // Stripe renews at 09:00 on 28 Oct in Sydney (22:00 UTC on 27 Oct).
        \App\Services\TenantContext::applyGymTimezone('UTC');
        $this->postInvoiceEvent('invoice.paid', 'in_web_syd_2', 'sub_web_syd', 'subscription_cycle', 3000, 'gbp', now()->addMonth())->assertOk();

        $renewal = Payment::query()->where('provider_payment_id', 'in_web_syd_2')->sole();
        $this->assertSame('2026-10-28', $renewal->billing_period_start?->toDateString());
        $this->assertSame('2026-11-27', $renewal->billing_period_end?->toDateString());
        $this->assertSame('2026-11-28', $membership->fresh()->next_billing_date?->toDateString());
    }

    #[Test]
    public function the_card_profile_shows_the_next_renewal_on_the_gyms_calendar(): void
    {
        $this->travelTo(Carbon::parse('2026-09-27 22:00:00', 'UTC'));

        [$gym, $plan] = $this->websiteWithStripe('GBP', 30.00);
        $gym->forceFill(['timezone' => 'Australia/Sydney'])->save();
        $membership = $this->completeWebsiteSubscriptionCheckout($plan, 'cs_web_profile', 'sub_web_profile', 3000, 'gbp');

        // Stripe renews at 09:00 on 28 Oct in Sydney, 22:00 on 27 Oct in UTC.
        TenantContext::applyGymTimezone('UTC');
        $this->postSubscriptionEvent('customer.subscription.updated', 'sub_web_profile', 'active', Carbon::parse('2026-10-27 22:00:00', 'UTC'))->assertOk();

        $profile = MemberBillingProfile::query()->where('user_id', $membership->user_id)->where('provider', 'stripe')->sole();
        $this->assertSame('2026-10-28', $profile->next_billing_date?->toDateString());
    }

    #[Test]
    public function a_website_contract_east_of_utc_ends_on_its_end_date_after_twelve_payments(): void
    {
        // 08:00 on 28 Sep in Sydney is still 27 Sep in UTC. The sign-up, its
        // contract end and each renewal are all dated on the gym's calendar,
        // the 28th.
        $anchor = Carbon::parse('2026-09-27 22:00:00', 'UTC');
        $this->travelTo($anchor);

        [$gym, $plan] = $this->websiteWithStripe('GBP', 30.00);
        $gym->forceFill(['timezone' => 'Australia/Sydney'])->save();
        $this->makeTwelveMonthContractThatEnds($plan);

        $membership = $this->completeWebsiteSubscriptionCheckout($plan, 'cs_web_end_syd', 'sub_web_end_syd', 3000, 'gbp');
        $this->assertSame('2026-09-28', $membership->fresh()->start_date?->toDateString());
        $this->assertSame('2027-09-28', $membership->fresh()->contract_ends_at?->toDateString());
        $this->stubStripeSubscriptionStops('sub_web_end_syd');

        $this->payMonthlyInvoices('sub_web_end_syd', $anchor, 0, 10);
        $this->assertCount(0, $this->stripeCalls('POST', '/v1/subscriptions/sub_web_end_syd'), 'Stripe renews while the contract still owes months.');

        // The 12th payment is the last the contract owes. Stripe is told to
        // stop when the month it pays for is over, 08:00 on 28 Sep in Sydney.
        $this->payMonthlyInvoices('sub_web_end_syd', $anchor, 11, 11);
        $this->assertSame('2027-09-28', $membership->fresh()->next_billing_date?->toDateString());
        $stops = $this->stripeCalls('POST', '/v1/subscriptions/sub_web_end_syd');
        $this->assertCount(1, $stops);
        $this->assertTrue(filter_var($stops[0]['params']['cancel_at_period_end'] ?? null, FILTER_VALIDATE_BOOLEAN));

        // The run the day before, 12:00 on 27 Sep in Sydney: the last month
        // is paid to the end of that day, so nothing is due or ended.
        $this->runNightlyBilling(Carbon::parse('2027-09-27 02:00:00', 'UTC'));

        $membership->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertCount(0, $this->stripeCalls('DELETE', '/v1/subscriptions/sub_web_end_syd'));

        // The run on the contract end date, 12:00 on 28 Sep in Sydney, ends
        // it. Stripe was already told to stop at 08:00, so no 13th invoice
        // was raised, and the subscription is cancelled for good.
        $this->runNightlyBilling(Carbon::parse('2027-09-28 02:00:00', 'UTC'));

        $membership->refresh();
        $this->assertSame(Membership::STATUS_EXPIRED, $membership->status);
        $this->assertSame('2027-09-28', $membership->end_date?->toDateString());
        $this->assertFalse((bool) $membership->auto_renew);
        $this->assertCount(1, $this->stripeCalls('POST', '/v1/subscriptions/sub_web_end_syd'), 'Stripe is told to stop at the period end once.');
        $this->assertCount(1, $this->stripeCalls('DELETE', '/v1/subscriptions/sub_web_end_syd'));
        $this->assertCount(12, $this->succeededPayments($membership));
        $this->assertSame(12, Payment::query()->where('membership_id', $membership->id)->count(), 'No 13th payment, taken or asked for.');
        Notification::assertSentTo($membership->user, ContractFinishedNotification::class);
    }

    #[Test]
    public function a_website_contract_east_of_utc_dated_in_utc_still_ends_before_stripe_renews(): void
    {
        // A sign-up made before start dates were taken on the gym's clock:
        // its start and contract end are the UTC day, the 27th, while each
        // renewal is on the gym's calendar, the 28th. Its last due date is
        // the day after the contract end, and Stripe renews that morning,
        // before the run that day, so the run on the 27th must end it.
        $anchor = Carbon::parse('2026-09-27 22:00:00', 'UTC');
        $this->travelTo($anchor);

        [$gym, $plan] = $this->websiteWithStripe('GBP', 30.00);
        $gym->forceFill(['timezone' => 'Australia/Sydney'])->save();
        $this->makeTwelveMonthContractThatEnds($plan);

        $membership = $this->completeWebsiteSubscriptionCheckout($plan, 'cs_web_old_syd', 'sub_web_old_syd', 3000, 'gbp');
        $membership->forceFill(['start_date' => '2026-09-27', 'contract_ends_at' => '2027-09-27'])->save();
        $this->stubStripeSubscriptionStops('sub_web_old_syd');

        $this->payMonthlyInvoices('sub_web_old_syd', $anchor, 0, 11);
        $this->assertSame('2027-09-28', $membership->fresh()->next_billing_date?->toDateString());
        $this->assertCount(1, $this->stripeCalls('POST', '/v1/subscriptions/sub_web_old_syd'));

        // The run on the contract end date, 12:00 on 27 Sep in Sydney. The
        // next due date is the 28th, but the contract ends today: the
        // subscription is cancelled before Stripe's renewal at 08:00 tomorrow.
        $this->runNightlyBilling(Carbon::parse('2027-09-27 02:00:00', 'UTC'));

        $membership->refresh();
        $this->assertSame(Membership::STATUS_EXPIRED, $membership->status);
        $this->assertSame('2027-09-27', $membership->end_date?->toDateString());
        $this->assertCount(1, $this->stripeCalls('DELETE', '/v1/subscriptions/sub_web_old_syd'));
        $this->assertCount(12, $this->succeededPayments($membership));
    }

    #[Test]
    public function a_website_contract_west_of_utc_is_not_renewed_or_chased_after_its_last_month(): void
    {
        // 20:00 on 15 Mar in New York is 00:00 on 16 Mar in UTC. The sign-up,
        // its contract end and each renewal are all dated on the gym's
        // calendar, the 15th.
        $anchor = Carbon::parse('2026-03-16 00:00:00', 'UTC');
        $this->travelTo($anchor);

        [$gym, $plan] = $this->websiteWithStripe('GBP', 30.00);
        $gym->forceFill(['timezone' => 'America/New_York'])->save();
        $this->makeTwelveMonthContractThatEnds($plan);

        $membership = $this->completeWebsiteSubscriptionCheckout($plan, 'cs_web_end_ny', 'sub_web_end_ny', 3000, 'gbp');
        $this->assertSame('2026-03-15', $membership->fresh()->start_date?->toDateString());
        $this->assertSame('2027-03-15', $membership->fresh()->contract_ends_at?->toDateString());
        $this->stubStripeSubscriptionStops('sub_web_end_ny');

        $this->payMonthlyInvoices('sub_web_end_ny', $anchor, 0, 10);
        $this->assertCount(0, $this->stripeCalls('POST', '/v1/subscriptions/sub_web_end_ny'));

        // Paid to 14 Mar on the gym's calendar, the day before the contract
        // end: nothing more is owed, and Stripe is told to stop.
        $this->payMonthlyInvoices('sub_web_end_ny', $anchor, 11, 11);
        $this->assertSame('2027-03-15', $membership->fresh()->next_billing_date?->toDateString());
        $stops = $this->stripeCalls('POST', '/v1/subscriptions/sub_web_end_ny');
        $this->assertCount(1, $stops);
        $this->assertTrue(filter_var($stops[0]['params']['cancel_at_period_end'] ?? null, FILTER_VALIDATE_BOOLEAN));

        // The run the night before, 22:00 on 14 Mar in New York: nothing is
        // due yet.
        $this->runNightlyBilling(Carbon::parse('2027-03-15 02:00:00', 'UTC'));
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->fresh()->status);

        // Stripe ends it at 00:00 UTC on 16 Mar, 20:00 on 15 Mar in New
        // York, before the nightly run. The member is not asked for a card.
        $this->travelTo($anchor->copy()->addMonthsNoOverflow(12)->addMinutes(5));
        TenantContext::applyGymTimezone('UTC');
        $this->postSubscriptionEvent('customer.subscription.deleted', 'sub_web_end_ny', 'canceled', $anchor->copy()->addMonthsNoOverflow(12))->assertOk();
        $this->assertSame(Membership::BILLING_OK, $membership->fresh()->billing_state);

        // The run that night, 22:00 on 15 Mar in New York, the contract end
        // date there, ends it. Nothing is charged or chased.
        $this->runNightlyBilling(Carbon::parse('2027-03-16 02:00:00', 'UTC'));

        $membership->refresh();
        $this->assertSame(Membership::STATUS_EXPIRED, $membership->status);
        $this->assertSame('2027-03-15', $membership->end_date?->toDateString());
        $this->assertSame(Membership::BILLING_OK, $membership->billing_state);
        $this->assertSame(0, Payment::query()->where('membership_id', $membership->id)->whereIn('status', ['pending', 'failed'])->count());
        Notification::assertNotSentTo($membership->user, MembershipPaymentFailedNotification::class);
        $this->assertCount(1, $this->stripeCalls('POST', '/v1/subscriptions/sub_web_end_ny'), 'Stripe is told to stop at the period end once.');
        $this->assertCount(12, $this->succeededPayments($membership));
        $this->assertSame(12, Payment::query()->where('membership_id', $membership->id)->count(), 'No 13th payment, taken or asked for.');
    }

    #[Test]
    public function a_yen_signup_asks_stripe_for_the_price_and_records_it_at_the_price(): void
    {
        [, $plan] = $this->websiteWithStripe('JPY', 5000);
        $membership = $this->completeWebsiteSubscriptionCheckout($plan, 'cs_web_yen', 'sub_web_yen', 5000, 'jpy');

        $params = $this->stripe->assertCalled('POST', '/v1/checkout/sessions')['params'];
        $this->assertSame(5000, (int) data_get($params, 'line_items.0.price_data.unit_amount'));
        $this->assertSame('jpy', data_get($params, 'line_items.0.price_data.currency'));

        $signup = $this->succeededPayments($membership)->sole();
        $this->assertSame('JPY', $signup->currency);
        $this->assertEqualsWithDelta(5000.0, (float) $signup->amount, 0.001);

        // The next month, billed by Stripe on the gym's account.
        $this->postInvoiceEvent('invoice.paid', 'in_web_yen_2', 'sub_web_yen', 'subscription_cycle', 5000, 'jpy', now()->addMonth())->assertOk();

        $renewal = Payment::query()->where('provider_payment_id', 'in_web_yen_2')->sole();
        $this->assertSame('JPY', $renewal->currency);
        $this->assertEqualsWithDelta(5000.0, (float) $renewal->amount, 0.001);
    }

    #[Test]
    public function an_invoice_in_stripes_newer_shape_is_still_recorded(): void
    {
        [, $plan] = $this->websiteWithStripe('GBP', 30.00);
        $membership = $this->completeWebsiteSubscriptionCheckout($plan, 'cs_web_basil', 'sub_web_basil', 3000, 'gbp');

        // From API version 2025-03-31 the invoice names its subscription
        // under parent.subscription_details, not at the top.
        $this->postInvoiceEvent('invoice.paid', 'in_web_basil_2', 'sub_web_basil', 'subscription_cycle', 3000, 'gbp', now()->addMonth(), newerShape: true)
            ->assertOk();

        $renewal = Payment::query()->where('provider_payment_id', 'in_web_basil_2')->sole();
        $this->assertSame('succeeded', $renewal->status);
        $this->assertSame((int) $membership->id, (int) $renewal->membership_id);
    }

    #[Test]
    public function a_yen_price_saved_with_a_fraction_is_accepted_at_what_stripe_charged(): void
    {
        [, $plan] = $this->websiteWithStripe('JPY', 5000.5);

        // Stripe has no half yen, so the checkout asks for 5001, and the
        // member who paid it must get the membership.
        $membership = $this->completeWebsiteSubscriptionCheckout($plan, 'cs_web_yen_frac', 'sub_web_yen_frac', 5001, 'jpy');

        $params = $this->stripe->assertCalled('POST', '/v1/checkout/sessions')['params'];
        $this->assertSame(5001, (int) data_get($params, 'line_items.0.price_data.unit_amount'));
        $this->assertEqualsWithDelta(5001.0, (float) $this->succeededPayments($membership)->sole()->amount, 0.001);
    }

    #[Test]
    public function a_first_invoice_that_includes_the_joining_fee_is_not_recorded_a_second_time(): void
    {
        [, $plan] = $this->websiteWithStripe('GBP', 30.00, joiningFee: 20.00);

        // The first invoice is the month plus the one-off fee.
        $membership = $this->completeWebsiteSubscriptionCheckout($plan, 'cs_web_fee', 'sub_web_fee', 5000, 'gbp');
        $this->postInvoiceEvent('invoice.paid', 'in_web_fee', 'sub_web_fee', 'subscription_create', 5000, 'gbp')->assertOk();

        $payment = $this->succeededPayments($membership)->sole();
        $this->assertSame('cs_web_fee', $payment->provider_payment_id);
        $this->assertEqualsWithDelta(50.0, (float) $payment->amount, 0.001);
        $this->assertSame('in_web_fee', data_get($payment->metadata, 'stripe_invoice_id'));
        $this->assertDatabaseMissing('payments', ['provider_payment_id' => 'in_web_fee']);
    }

    #[Test]
    public function the_webhook_records_a_website_signup_once_when_the_member_never_comes_back(): void
    {
        [, $plan] = $this->websiteWithStripe('GBP', 30.00);
        $intent = $this->startWebsiteSubscriptionCheckout($plan, 'cs_web_gone', 'sub_web_gone', 3000, 'gbp');

        // The member paid and closed the tab. Only Stripe tells us.
        $this->postCheckoutCompletedEvent('cs_web_gone', $intent)->assertOk();

        $intent->refresh();
        $this->assertSame('completed', (string) $intent->status);
        $membership = Membership::query()->findOrFail((int) $intent->membership_id);
        $this->assertSame(
            'sub_web_gone',
            MemberBillingProfile::query()->where('user_id', $intent->user_id)->value('provider_subscription_id')
        );

        // Then the first invoice, a resent event, and the member's browser
        // after all. None of them is new money.
        $this->postInvoiceEvent('invoice.paid', 'in_web_gone', 'sub_web_gone', 'subscription_create', 3000, 'gbp')->assertOk();
        $this->postCheckoutCompletedEvent('cs_web_gone', $intent, 'evt_resent_cs_web_gone')->assertOk();
        $this->returnFromStripe($intent, 'cs_web_gone')->assertOk();

        $payment = $this->succeededPayments($membership)->sole();
        $this->assertSame('cs_web_gone', $payment->provider_payment_id);
        $this->assertSame('in_web_gone', data_get($payment->metadata, 'stripe_invoice_id'));
        $this->assertSame(1, Membership::query()->where('user_id', $intent->user_id)->count());
    }

    #[Test]
    public function the_webhook_after_the_member_came_back_records_nothing_more(): void
    {
        [, $plan] = $this->websiteWithStripe('GBP', 30.00);
        $membership = $this->completeWebsiteSubscriptionCheckout($plan, 'cs_web_back', 'sub_web_back', 3000, 'gbp');
        $intent = BillingIntent::query()->where('membership_id', $membership->id)->sole();

        $this->postCheckoutCompletedEvent('cs_web_back', $intent)->assertOk();

        $this->assertCount(1, $this->succeededPayments($membership));
        $this->assertSame(1, Membership::query()->where('user_id', $intent->user_id)->count());
    }

    #[Test]
    public function a_first_invoice_that_arrives_before_the_checkout_is_recorded_once(): void
    {
        [, $plan] = $this->websiteWithStripe('GBP', 30.00);
        $intent = $this->startWebsiteSubscriptionCheckout($plan, 'cs_web_early', 'sub_web_early', 3000, 'gbp');

        // Stripe does not promise order: the invoice can come before the
        // session, while no member holds the subscription yet.
        $this->postInvoiceEvent('invoice.paid', 'in_web_early', 'sub_web_early', 'subscription_create', 3000, 'gbp')->assertOk();
        $this->assertSame(0, Payment::query()->count());

        $this->postCheckoutCompletedEvent('cs_web_early', $intent)->assertOk();
        $this->returnFromStripe($intent, 'cs_web_early')->assertOk();

        $intent->refresh();
        $this->assertSame('completed', (string) $intent->status);
        $this->assertSame(1, Payment::query()->where('status', 'succeeded')->count());
        $this->assertSame('cs_web_early', Payment::query()->sole()->provider_payment_id);
    }

    #[Test]
    public function a_first_invoice_row_marked_as_a_copy_stays_a_copy_when_stripe_sends_it_again(): void
    {
        [, $plan] = $this->websiteWithStripe('GBP', 30.00);
        $membership = $this->completeWebsiteSubscriptionCheckout($plan, 'cs_web_dup', 'sub_web_dup', 3000, 'gbp');
        $checkout = $this->succeededPayments($membership)->sole();

        // The second row the old webhook wrote for the same first invoice.
        $copy = Payment::query()->create([
            'gym_id' => $membership->gym_id,
            'membership_id' => $membership->id,
            'user_id' => $membership->user_id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'provider_payment_id' => 'in_web_dup',
            'amount' => 30.00,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'processed_at' => now(),
            'is_recurring' => true,
            'metadata' => [
                'stripe_subscription_id' => 'sub_web_dup',
                'stripe_invoice_id' => 'in_web_dup',
                'source' => 'stripe_connect_invoice',
            ],
        ]);

        (require base_path('database/migrations/2026_09_27_150000_mark_doubled_website_stripe_first_payments.php'))->up();

        $this->assertSame('cancelled', $copy->fresh()->status);
        $this->assertSame((int) $checkout->id, (int) data_get($copy->fresh()->metadata, 'duplicate_of_payment_id'));

        Event::fake([PaymentSucceeded::class]);
        $this->postInvoiceEvent('invoice.paid', 'in_web_dup', 'sub_web_dup', 'subscription_create', 3000, 'gbp')->assertOk();

        // Not taken for a second charge on a withdrawn payment.
        $this->assertSame('cancelled', $copy->fresh()->status);
        $this->assertNull(data_get($copy->fresh()->metadata, 'paid_after_withdrawal'));
        $this->assertSame((int) $checkout->id, (int) $this->succeededPayments($membership)->sole()->id);
        Event::assertNotDispatched(PaymentSucceeded::class);
    }

    #[Test]
    public function a_session_that_is_not_the_one_the_checkout_opened_records_nothing(): void
    {
        [, $plan] = $this->websiteWithStripe('GBP', 30.00);
        $intent = $this->startWebsiteSubscriptionCheckout($plan, 'cs_web_real', 'sub_web_real', 3000, 'gbp');

        // A paid session on the gym's account that names this checkout, but
        // is not the session it opened.
        $this->stripe->stub('GET', '/v1/checkout/sessions/cs_web_other', [
            'id' => 'cs_web_other',
            'object' => 'checkout.session',
            'mode' => 'subscription',
            'payment_status' => 'paid',
            'status' => 'complete',
            'amount_total' => 3000,
            'currency' => 'gbp',
            'customer' => 'cus_other',
            'subscription' => 'sub_web_other',
            'payment_intent' => null,
            'metadata' => [
                'intent_uuid' => (string) $intent->uuid,
                'membership_plan_id' => (string) $plan->id,
                'source' => 'public_website_checkout',
            ],
        ]);

        $this->postCheckoutCompletedEvent('cs_web_other', $intent)->assertOk();

        $this->assertSame('pending', (string) $intent->fresh()->status);
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(0, Membership::query()->count());
    }

    #[Test]
    public function a_website_subscription_notes_the_account_and_sets_aside_ids_from_the_gyms_old_one(): void
    {
        [$gym, $plan] = $this->websiteWithStripe('GBP', 30.00);

        // The member joined at the desk while the checkout was open, and had
        // a card and subscription from when the gym used another account.
        $membership = $this->completeWebsiteSubscriptionCheckout($plan, 'cs_web_acct', 'sub_web_acct', 3000, 'gbp', function () use ($gym): void {
            $member = User::factory()->member()->create([
                'gym_id' => $gym->id,
                'email' => 'jordan.stripe@example.test',
                'approved_at' => now(),
            ]);
            MemberBillingProfile::query()->create([
                'gym_id' => $gym->id,
                'user_id' => $member->id,
                'provider' => 'stripe',
                'payment_mode' => 'card',
                'provider_customer_id' => 'cus_old_account',
                'provider_subscription_id' => 'sub_old_account',
                'subscription_status' => 'active',
                'metadata' => [
                    'payment_method_id' => 'pm_old_account',
                    'card_brand' => 'visa',
                    'card_last4' => '4242',
                    StripeMemberBillingService::PROFILE_ACCOUNT_KEY => 'acct_gym_before',
                ],
            ]);
        });

        $profile = MemberBillingProfile::query()
            ->where('user_id', $membership->user_id)
            ->where('provider', 'stripe')
            ->sole();

        // The new customer and subscription are on the account connected now.
        $this->assertSame('cus_cs_web_acct', $profile->provider_customer_id);
        $this->assertSame('sub_web_acct', $profile->provider_subscription_id);
        $this->assertSame(self::ACCOUNT, StripeMemberBillingService::profileAccountId($profile));
        $this->assertFalse($profile->action_required);

        // The old account's card is not charged next to them, and the old
        // customer and subscription are kept for support to find there.
        $this->assertArrayNotHasKey('payment_method_id', $profile->metadata);
        $entry = $profile->metadata[StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY][0];
        $this->assertSame('acct_gym_before', $entry['account_id']);
        $this->assertSame('cus_old_account', $entry['customer_id']);
        $this->assertSame('pm_old_account', $entry['payment_method_id']);
        $this->assertSame('sub_old_account', $entry['subscription_id']);
        $this->assertFalse($membership->fresh()->needsPaymentMethod());
    }

    private function makeTwelveMonthContractThatEnds(MembershipPlan $plan): void
    {
        $plan->forceFill([
            'commitment_type' => MembershipPlan::COMMITMENT_CONTRACT,
            'minimum_contract_months' => 12,
            'contract_end_behaviour' => MembershipPlan::CONTRACT_END_END,
            'auto_renew' => true,
        ])->save();
    }

    private function stubStripeSubscriptionStops(string $subscriptionId): void
    {
        $this->stripe->stub('POST', '/v1/subscriptions/' . $subscriptionId, [
            'id' => $subscriptionId,
            'object' => 'subscription',
            'status' => 'active',
            'cancel_at_period_end' => true,
        ]);
        $this->stripe->stub('DELETE', '/v1/subscriptions/' . $subscriptionId, [
            'id' => $subscriptionId,
            'object' => 'subscription',
            'status' => 'canceled',
        ]);
    }

    /**
     * Stripe's monthly invoices for a subscription that started at $anchor,
     * each paid at its own renewal. 0 is the sign-up invoice.
     */
    private function payMonthlyInvoices(string $subscriptionId, Carbon $anchor, int $first, int $last): void
    {
        for ($month = $first; $month <= $last; $month++) {
            $renewal = $anchor->copy()->addMonthsNoOverflow($month);
            $this->travelTo($renewal->copy()->addMinutes(5));

            // A webhook starts in the server's zone, whatever ran before it.
            TenantContext::applyGymTimezone('UTC');
            $this->postInvoiceEvent(
                'invoice.paid',
                'in_' . $subscriptionId . '_' . $month,
                $subscriptionId,
                $month === 0 ? 'subscription_create' : 'subscription_cycle',
                3000,
                'gbp',
                $renewal,
            )->assertOk();
        }
    }

    /**
     * The nightly billing run at $at, as the scheduler starts it.
     */
    private function runNightlyBilling(Carbon $at): void
    {
        $this->travelTo($at);
        TenantContext::applyGymTimezone('UTC');
        // Every gym on an admin node is billed there; a client node bills
        // only the gyms the admin node has said it hosts.
        config(['cluster.node_role' => 'admin']);

        (new ProcessBilling())->handle();

        TenantContext::applyGymTimezone('UTC');
    }

    /**
     * @return array<int, array{method: string, path: string, url: string, params: array<string, mixed>, headers: array<int, string>}>
     */
    private function stripeCalls(string $method, string $path): array
    {
        return array_values(array_filter(
            $this->stripe->requests,
            static fn (array $request): bool => $request['method'] === $method && $request['path'] === $path
        ));
    }

    private function postSubscriptionEvent(string $type, string $subscriptionId, string $status, Carbon $periodEnd): TestResponse
    {
        return $this->postSignedEvent([
            'id' => 'evt_' . $type . '_' . $subscriptionId . '_' . $periodEnd->timestamp,
            'object' => 'event',
            'type' => $type,
            'account' => self::ACCOUNT,
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => $subscriptionId,
                'object' => 'subscription',
                'status' => $status,
                'customer' => 'cus_website_member',
                'items' => ['data' => [[
                    'current_period_start' => $periodEnd->copy()->subMonthNoOverflow()->timestamp,
                    'current_period_end' => $periodEnd->timestamp,
                ]]],
            ]],
        ]);
    }

    /**
     * Start a checkout on the website, then come back from Stripe with the
     * session paid, as the member's browser does. $beforeReturn runs while
     * the member is away at Stripe.
     */
    private function completeWebsiteSubscriptionCheckout(
        MembershipPlan $plan,
        string $sessionId,
        string $subscriptionId,
        int $amountMinor,
        string $currency,
        ?callable $beforeReturn = null
    ): Membership {
        $intent = $this->startWebsiteSubscriptionCheckout($plan, $sessionId, $subscriptionId, $amountMinor, $currency);

        if ($beforeReturn !== null) {
            $beforeReturn($intent);
        }

        $this->returnFromStripe($intent, $sessionId)->assertOk();

        $intent->refresh();
        $this->assertSame('completed', (string) $intent->status);
        $this->assertSame(
            $subscriptionId,
            MemberBillingProfile::query()->where('user_id', $intent->user_id)->value('provider_subscription_id')
        );

        return Membership::query()->findOrFail((int) $intent->membership_id);
    }

    /**
     * Start a checkout on the website and have Stripe say its session is
     * paid, without the member coming back yet.
     */
    private function startWebsiteSubscriptionCheckout(
        MembershipPlan $plan,
        string $sessionId,
        string $subscriptionId,
        int $amountMinor,
        string $currency
    ): BillingIntent {
        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => $sessionId,
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.test/' . $sessionId,
        ]);

        $this->post('https://flexfitness.gyms.software/memberships/checkout', $this->checkoutPayload($plan))
            ->assertRedirect('https://checkout.stripe.test/' . $sessionId);

        $params = $this->stripe->assertCalled('POST', '/v1/checkout/sessions')['params'];
        $this->assertSame('subscription', $params['mode'] ?? null);

        $intent = BillingIntent::query()->where('provider', 'stripe')->latest('id')->firstOrFail();

        $this->stripe->stub('GET', '/v1/checkout/sessions/' . $sessionId, [
            'id' => $sessionId,
            'object' => 'checkout.session',
            'mode' => 'subscription',
            'payment_status' => 'paid',
            'status' => 'complete',
            'amount_total' => $amountMinor,
            'currency' => $currency,
            'customer' => 'cus_' . $sessionId,
            'subscription' => $subscriptionId,
            'payment_intent' => null,
            'metadata' => [
                'intent_uuid' => (string) $intent->uuid,
                'gym_id' => (string) $plan->gym_id,
                'membership_plan_id' => (string) $plan->id,
                'source' => 'public_website_checkout',
            ],
        ]);

        return $intent;
    }

    private function returnFromStripe(BillingIntent $intent, string $sessionId): TestResponse
    {
        return $this->get('https://flexfitness.gyms.software/memberships/checkout/return?' . http_build_query([
            'intent' => (string) $intent->uuid,
            'provider' => 'stripe',
            'status' => 'success',
            'session_id' => $sessionId,
        ]));
    }

    private function postCheckoutCompletedEvent(string $sessionId, BillingIntent $intent, ?string $eventId = null): TestResponse
    {
        return $this->postSignedEvent([
            'id' => $eventId ?? 'evt_checkout_' . $sessionId,
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'account' => self::ACCOUNT,
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => $sessionId,
                'object' => 'checkout.session',
                'mode' => 'subscription',
                'payment_status' => 'paid',
                'status' => 'complete',
                'metadata' => [
                    'intent_uuid' => (string) $intent->uuid,
                    'gym_id' => (string) $intent->gym_id,
                    'membership_plan_id' => (string) $intent->membership_plan_id,
                    'source' => 'public_website_checkout',
                ],
            ]],
        ]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function postSignedEvent(array $body): TestResponse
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

    private function postInvoiceEvent(
        string $type,
        string $invoiceId,
        string $subscriptionId,
        string $billingReason,
        int $amountMinor,
        string $currency,
        ?\Illuminate\Support\Carbon $periodStart = null,
        bool $newerShape = false
    ): TestResponse {
        $periodStart ??= now();
        $paid = $type !== 'invoice.payment_failed';

        $body = [
            'id' => 'evt_' . $type . '_' . $invoiceId,
            'object' => 'event',
            'type' => $type,
            'account' => self::ACCOUNT,
            'created' => time(),
            'livemode' => false,
            'data' => ['object' => [
                'id' => $invoiceId,
                'object' => 'invoice',
                'subscription' => $subscriptionId,
                'customer' => 'cus_website_member',
                'billing_reason' => $billingReason,
                'currency' => $currency,
                'amount_due' => $amountMinor,
                'amount_paid' => $paid ? $amountMinor : 0,
                'status' => $paid ? 'paid' : 'open',
                'lines' => ['data' => [[
                    'period' => [
                        'start' => $periodStart->timestamp,
                        'end' => $periodStart->copy()->addMonth()->timestamp,
                    ],
                ]]],
                'last_payment_error' => $paid ? null : ['message' => 'Your card was declined.', 'code' => 'card_declined'],
            ]],
        ];

        if ($newerShape) {
            unset($body['data']['object']['subscription']);
            $body['data']['object']['parent'] = [
                'type' => 'subscription_details',
                'subscription_details' => ['subscription' => $subscriptionId],
            ];
        }

        return $this->postSignedEvent($body);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Payment>
     */
    private function succeededPayments(Membership $membership): \Illuminate\Database\Eloquent\Collection
    {
        return Payment::query()
            ->where('membership_id', $membership->id)
            ->where('status', 'succeeded')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array{0: Gym, 1: MembershipPlan}
     */
    private function websiteWithStripe(string $currency, float $price, float $joiningFee = 0.0): array
    {
        $package = GymPackage::query()->create([
            'code' => 'website-subscription-' . strtolower(fake()->unique()->bothify('????##')),
            'name' => 'Website Checkout Package',
            'description' => 'Website checkout enabled package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => [
                'website_enabled' => true,
            ],
            'limits' => [],
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPackageById')->zeroOrMoreTimes()->with($package->id)->andReturn($package);
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'is_active' => true,
            'currency' => $currency,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'strength',
                    'pages' => [
                        'home' => ['enabled' => true],
                        'memberships' => ['enabled' => true],
                        'classes' => ['enabled' => true],
                        'contact' => ['enabled' => true],
                    ],
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
                'payments' => [
                    'providers' => ['stripe' => ['enabled' => true]],
                    'surfaces' => ['public_website' => ['methods' => ['stripe']]],
                ],
            ],
        ]);

        // The checkout re-reads the account from Stripe before it starts.
        $account = [
            'id' => self::ACCOUNT,
            'details_submitted' => true,
            'charges_enabled' => true,
            'payouts_enabled' => true,
            'requirements' => ['currently_due' => [], 'disabled_reason' => null],
        ];
        Http::fake([
            'https://api.stripe.com/v1/accounts/*' => Http::response($account, 200),
            'https://api.stripe.com/v1/account' => Http::response($account, 200),
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => self::ACCOUNT,
            'access_token' => 'sk_test_gym_token',
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => ['currently_due' => [], 'disabled_reason' => null],
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Unlimited',
            'description' => 'Unlimited access with recurring monthly billing.',
            'price' => $price,
            'currency' => $currency,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'auto_renew' => true,
            'is_visible' => true,
            'is_active' => true,
            'joining_fee' => $joiningFee,
        ]);

        return [$gym, $plan];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkoutPayload(MembershipPlan $plan): array
    {
        return [
            'plan_id' => $plan->id,
            'payment_method' => 'stripe',
            'first_name' => 'Jordan',
            'last_name' => 'Rivers',
            'name' => 'Jordan Rivers',
            'email' => 'jordan.stripe@example.test',
            'phone' => '+447700900111',
            'date_of_birth' => '1993-09-15',
            'address_line_1' => '1 High Street',
            'address_line_2' => null,
            'city' => 'London',
            'postcode' => 'SW1A 1AA',
            'country' => 'United Kingdom',
            'emergency_contact_name' => 'Alex Rivers',
            'emergency_contact_phone' => '+447700900222',
            'transactional_consent' => true,
            'marketing_consent' => false,
            'waiver_accepted' => true,
        ];
    }
}
