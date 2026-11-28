<?php

namespace Tests\Feature\TenantWebsite;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Services\GymPackageCatalogService;
use App\Services\StripeConnectedAccountService;
use App\Support\Payments\PaymentMethodAvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * A plan's joining fee was shown on the website checkout and in the plan
 * terms but never charged, and "Total due today" left it out. A card or
 * PayPal checkout now takes it with the first payment and records it. Direct
 * Debit and paying at the counter do not take it yet, so the page leaves it
 * out of today's total when one of those is ticked.
 */
class WebsiteCheckoutJoiningFeeTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://feegym.gyms.software';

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
            'services.stripe.secret' => 'sk_test_joining_fee',
            'services.stripe_accounts.application_fee_percent' => 2,
            'services.stripe_accounts.application_fee_fixed_minor' => 0,
            'services.stripe_accounts.application_fee_max_minor' => 0,
        ]);

        Mail::fake();
        Notification::fake();

        $this->stripe = FakeStripeHttpClient::install();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function the_checkout_page_adds_the_joining_fee_to_todays_total(): void
    {
        [, $plan] = $this->createGym();

        $content = (string) $this->get(self::HOST.'/en/memberships/checkout?plan='.$plan->id)
            ->assertOk()
            ->assertSee('data-plan-total-due="£55.00"', false)
            ->assertSee('data-payment-takes-joining-fee="1"', false)
            ->getContent();

        // The summary row itself, not the plan terms' "Joining fee £25".
        $this->assertMatchesRegularExpression('/<div id="summary-joining-fee-row" style="">\s*<dt>Joining fee<\/dt>\s*<dd id="summary-joining-fee">£25\.00<\/dd>/u', $content);
        $this->assertMatchesRegularExpression('/id="summary-total-due">£55\.00</u', $content);
        $this->assertMatchesRegularExpression('/id="mobile-total-due">£55\.00</u', $content);
    }

    #[Test]
    public function the_checkout_page_leaves_the_joining_fee_out_of_today_when_direct_debit_is_ticked(): void
    {
        // Direct Debit is listed first, so it is the method ticked.
        [, $plan] = $this->createGym([], ['gocardless', 'stripe']);

        $content = (string) $this->get(self::HOST.'/en/memberships/checkout?plan='.$plan->id)
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<div id="summary-joining-fee-row" style="display:none">/u', $content);
        $this->assertMatchesRegularExpression('/id="summary-total-due">£30\.00</u', $content);
        $this->assertMatchesRegularExpression('/id="mobile-total-due">£30\.00</u', $content);
        // The page's script switches to the fee-inclusive total for card.
        $this->assertMatchesRegularExpression('/value="direct_debit"[^>]*data-payment-takes-joining-fee="0"/s', $content);
        $this->assertMatchesRegularExpression('/value="stripe"[^>]*data-payment-takes-joining-fee="1"/s', $content);
        $this->assertStringContainsString('data-plan-total-due="£55.00"', $content);
    }

    #[Test]
    public function the_boutique_checkout_shows_the_joining_fee_in_todays_total_for_card_only(): void
    {
        [$gym, $plan] = $this->createGym();
        $this->useTemplate($gym, 'boutique');

        $content = (string) $this->get(self::HOST.'/en/memberships/checkout?plan='.$plan->id)
            ->assertOk()
            ->assertSee('bc-summary', false)
            ->getContent();

        $this->assertMatchesRegularExpression('/<div id="summary-joining-fee-row" style="">\s*<dt>Joining fee<\/dt>\s*<dd id="summary-joining-fee">£25\.00<\/dd>/u', $content);
        $this->assertMatchesRegularExpression('/id="summary-total-due">£55\.00</u', $content);
    }

    #[Test]
    public function the_boutique_checkout_leaves_the_joining_fee_out_when_direct_debit_is_ticked(): void
    {
        [$gym, $plan] = $this->createGym([], ['gocardless', 'stripe']);
        $this->useTemplate($gym, 'boutique');

        $content = (string) $this->get(self::HOST.'/en/memberships/checkout?plan='.$plan->id)
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<div id="summary-joining-fee-row" style="display:none">/u', $content);
        $this->assertMatchesRegularExpression('/id="summary-total-due">£30\.00</u', $content);
    }

    #[Test]
    public function a_card_checkout_charges_the_joining_fee_once_and_records_it(): void
    {
        [$gym, $plan] = $this->createGym();

        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => 'cs_fee_1',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.test/cs_fee_1',
        ]);

        $this->post(self::HOST.'/en/memberships/checkout', $this->checkoutPayload($plan))
            ->assertRedirect('https://checkout.stripe.test/cs_fee_1');

        $sessionRequest = $this->stripe->requestsFor('POST', '/v1/checkout/sessions')[0]['params'];
        $this->assertSame('payment', $sessionRequest['mode']);
        $this->assertEquals(3000, $sessionRequest['line_items'][0]['price_data']['unit_amount']);
        $this->assertEquals(2500, $sessionRequest['line_items'][1]['price_data']['unit_amount']);
        $this->assertSame('gbp', $sessionRequest['line_items'][1]['price_data']['currency']);
        $this->assertArrayNotHasKey('recurring', $sessionRequest['line_items'][1]['price_data']);
        // The platform's cut is on everything the member paid.
        $this->assertEquals(110, $sessionRequest['payment_intent_data']['application_fee_amount']);

        $intent = BillingIntent::query()->where('gym_id', $gym->id)->firstOrFail();
        $this->assertSame(25.0, (float) data_get($intent->metadata, 'joining_fee'));
        $this->assertSame(55.0, (float) $intent->amount);

        $this->stubPaidSession('cs_fee_1', $intent, 5500);

        $this->get(self::HOST.'/en/memberships/checkout/return?'.http_build_query([
            'intent' => $intent->uuid,
            'provider' => 'stripe',
            'status' => 'success',
            'session_id' => 'cs_fee_1',
        ]))->assertOk();

        $this->assertSame('completed', $intent->fresh()->status);
        $payment = Payment::query()->where('provider_payment_id', 'cs_fee_1')->firstOrFail();
        $this->assertSame(55.0, (float) $payment->amount);
        $this->assertSame(25.0, (float) data_get($payment->metadata, 'joining_fee'));
    }

    #[Test]
    public function a_recurring_card_checkout_takes_the_joining_fee_on_the_first_invoice_only(): void
    {
        [, $plan] = $this->createGym(['auto_renew' => true]);

        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => 'cs_fee_sub',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.test/cs_fee_sub',
        ]);

        $this->post(self::HOST.'/en/memberships/checkout', $this->checkoutPayload($plan))
            ->assertRedirect('https://checkout.stripe.test/cs_fee_sub');

        $sessionRequest = $this->stripe->requestsFor('POST', '/v1/checkout/sessions')[0]['params'];
        $this->assertSame('subscription', $sessionRequest['mode']);
        $this->assertSame('month', $sessionRequest['line_items'][0]['price_data']['recurring']['interval']);
        // No 'recurring' on the fee: Stripe adds it to the first invoice only.
        $this->assertEquals(2500, $sessionRequest['line_items'][1]['price_data']['unit_amount']);
        $this->assertArrayNotHasKey('recurring', $sessionRequest['line_items'][1]['price_data']);
    }

    #[Test]
    public function a_paypal_checkout_asks_for_the_joining_fee_and_accepts_it_on_the_way_back(): void
    {
        [$gym, $plan] = $this->createGym([], ['paypal']);
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'integrations.paypal.enabled', true);
        data_set($settings, 'integrations.paypal.client_id', 'paypal-client');
        data_set($settings, 'integrations.paypal.secret', 'paypal-secret');
        data_set($settings, 'integrations.paypal.environment', 'sandbox');
        $gym->update(['settings' => $settings]);

        Http::fake([
            'https://api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'paypal-access-token'], 200),
            'https://api-m.sandbox.paypal.com/v2/checkout/orders' => Http::response([
                'id' => 'ORDER_FEE_1',
                'links' => [
                    ['rel' => 'approve', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=ORDER_FEE_1'],
                ],
            ], 201),
            'https://api-m.sandbox.paypal.com/v2/checkout/orders/ORDER_FEE_1/capture' => function () use ($plan) {
                $intent = BillingIntent::query()->where('provider', 'paypal')->firstOrFail();

                return Http::response([
                    'id' => 'ORDER_FEE_1',
                    'status' => 'COMPLETED',
                    'payer' => ['payer_id' => 'PAYER_FEE_1'],
                    'purchase_units' => [[
                        'custom_id' => 'website_checkout:'.$intent->uuid.':'.$plan->id,
                        'amount' => ['currency_code' => 'GBP', 'value' => '55.00'],
                        'payments' => ['captures' => [[
                            'id' => 'CAPTURE_FEE_1',
                            'amount' => ['currency_code' => 'GBP', 'value' => '55.00'],
                        ]]],
                    ]],
                ], 201);
            },
        ]);

        $this->post(self::HOST.'/en/memberships/checkout', array_merge($this->checkoutPayload($plan), [
            'payment_method' => 'paypal',
        ]))->assertRedirect('https://www.sandbox.paypal.com/checkoutnow?token=ORDER_FEE_1');

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://api-m.sandbox.paypal.com/v2/checkout/orders'
            && data_get($request->data(), 'purchase_units.0.amount.value') === '55.00'
            && data_get($request->data(), 'purchase_units.0.amount.currency_code') === 'GBP');

        $intent = BillingIntent::query()->where('gym_id', $gym->id)->where('provider', 'paypal')->firstOrFail();
        $this->assertSame(25.0, (float) data_get($intent->metadata, 'joining_fee'));

        $this->get(self::HOST.'/en/memberships/checkout/return?'.http_build_query([
            'intent' => $intent->uuid,
            'provider' => 'paypal',
            'status' => 'success',
            'token' => 'ORDER_FEE_1',
        ]))->assertOk();

        $this->assertSame('completed', $intent->fresh()->status);
        $payment = Payment::query()->where('provider_payment_id', 'ORDER_FEE_1')->firstOrFail();
        $this->assertSame(55.0, (float) $payment->amount);
        $this->assertSame(25.0, (float) data_get($payment->metadata, 'joining_fee'));
    }

    #[Test]
    public function a_payment_in_the_currency_the_checkout_opened_in_is_accepted_after_the_plan_moves_currency(): void
    {
        [$gym, $plan] = $this->createGym();

        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => 'cs_fee_currency',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.test/cs_fee_currency',
        ]);

        $this->post(self::HOST.'/en/memberships/checkout', $this->checkoutPayload($plan))
            ->assertRedirect('https://checkout.stripe.test/cs_fee_currency');

        $intent = BillingIntent::query()->where('gym_id', $gym->id)->firstOrFail();
        $this->assertSame('GBP', $intent->currency);

        // The owner changes the gym's currency while the buyer is paying,
        // and the plan follows it. The buyer has still paid in pounds.
        DB::table('membership_plans')->where('id', $plan->id)->update(['currency' => 'EUR']);
        $this->stubPaidSession('cs_fee_currency', $intent, 5500);

        $this->get(self::HOST.'/en/memberships/checkout/return?'.http_build_query([
            'intent' => $intent->uuid,
            'provider' => 'stripe',
            'status' => 'success',
            'session_id' => 'cs_fee_currency',
        ]))->assertOk();

        $this->assertSame('completed', $intent->fresh()->status);
        $this->assertSame('GBP', Payment::query()->where('provider_payment_id', 'cs_fee_currency')->value('currency'));
    }

    #[Test]
    public function a_checkout_started_before_the_fee_was_charged_is_still_recorded_at_the_plan_price(): void
    {
        [$gym, $plan] = $this->createGym();

        // Opened before this change, so nothing on it says a fee was asked
        // for, and the buyer paid the plan price alone.
        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'stripe',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 30,
            'currency' => 'GBP',
            'metadata' => [
                'pending_member_profile' => [
                    'first_name' => 'Early',
                    'last_name' => 'Buyer',
                    'name' => 'Early Buyer',
                    'email' => 'early.buyer@example.test',
                    'phone' => '07123456789',
                    'date_of_birth' => '1990-01-01',
                    'emergency_contact_name' => 'Sam Buyer',
                    'emergency_contact_phone' => '07123456780',
                    'transactional_consent' => true,
                    'waiver_accepted' => true,
                ],
                'payment_method' => 'stripe',
                'stripe_checkout_session_id' => 'cs_before_fee',
            ],
        ]);

        $this->stubPaidSession('cs_before_fee', $intent, 3000);

        $this->get(self::HOST.'/en/memberships/checkout/return?'.http_build_query([
            'intent' => $intent->uuid,
            'provider' => 'stripe',
            'status' => 'success',
            'session_id' => 'cs_before_fee',
        ]))->assertOk();

        $this->assertSame('completed', $intent->fresh()->status);
        $this->assertSame(30.0, (float) Payment::query()->where('provider_payment_id', 'cs_before_fee')->value('amount'));
    }

    #[Test]
    public function a_yen_checkout_converts_the_joining_fee_like_the_plan_and_records_the_payment(): void
    {
        // Yen has no minor unit. The fee line was converted by Stripe's
        // zero-decimal rule while the plan line and the amount check on the
        // way back multiplied and divided by 100. The two lines were then on
        // different scales, the paid total never matched, and the member was
        // charged with nothing recorded.
        [$gym, $plan] = $this->createGym([
            'price' => 5000,
            'joining_fee' => 1000,
            'currency' => 'JPY',
        ]);

        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => 'cs_fee_yen',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.test/cs_fee_yen',
        ]);

        $this->post(self::HOST.'/en/memberships/checkout', $this->checkoutPayload($plan))
            ->assertRedirect('https://checkout.stripe.test/cs_fee_yen');

        $lines = $this->stripe->requestsFor('POST', '/v1/checkout/sessions')[0]['params']['line_items'];
        $this->assertSame('jpy', $lines[0]['price_data']['currency']);
        $this->assertSame('jpy', $lines[1]['price_data']['currency']);
        $planUnits = (int) $lines[0]['price_data']['unit_amount'];
        $feeUnits = (int) $lines[1]['price_data']['unit_amount'];
        // One conversion for both lines, so the fee stays a fifth of the plan.
        $this->assertGreaterThan(0, $feeUnits);
        $this->assertSame($planUnits, $feeUnits * 5);
        // Whole yen: a 5,000 JPY plan is 5000 at Stripe. Sessions and
        // subscriptions made before the fix asked for 500000.
        $this->assertSame(5000, $planUnits);

        $intent = BillingIntent::query()->where('gym_id', $gym->id)->firstOrFail();
        $this->assertSame(6000.0, (float) $intent->amount);
        $this->assertSame('JPY', $intent->currency);

        // Stripe charges the sum of the lines it was sent.
        $this->stubPaidSession('cs_fee_yen', $intent, $planUnits + $feeUnits, 'jpy');

        $this->get(self::HOST.'/en/memberships/checkout/return?'.http_build_query([
            'intent' => $intent->uuid,
            'provider' => 'stripe',
            'status' => 'success',
            'session_id' => 'cs_fee_yen',
        ]))->assertOk();

        $this->assertSame('completed', $intent->fresh()->status);
        $payment = Payment::query()->where('provider_payment_id', 'cs_fee_yen')->firstOrFail();
        $this->assertSame(6000.0, (float) $payment->amount);
        $this->assertSame('JPY', $payment->currency);
        $this->assertSame(1000.0, (float) data_get($payment->metadata, 'joining_fee'));
    }

    #[Test]
    public function returning_from_a_recurring_checkout_records_the_first_payment_with_the_joining_fee(): void
    {
        [$gym, $plan] = $this->createGym(['auto_renew' => true]);

        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => 'cs_fee_sub_return',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.test/cs_fee_sub_return',
        ]);

        $this->post(self::HOST.'/en/memberships/checkout', $this->checkoutPayload($plan))
            ->assertRedirect('https://checkout.stripe.test/cs_fee_sub_return');

        $intent = BillingIntent::query()->where('gym_id', $gym->id)->firstOrFail();

        // The first invoice is the month plus the one-off fee.
        $this->stubPaidSession('cs_fee_sub_return', $intent, 5500, 'gbp', 'subscription');

        $this->get(self::HOST.'/en/memberships/checkout/return?'.http_build_query([
            'intent' => $intent->uuid,
            'provider' => 'stripe',
            'status' => 'success',
            'session_id' => 'cs_fee_sub_return',
        ]))->assertOk();

        $this->assertSame('completed', $intent->fresh()->status);
        $payment = Payment::query()->where('provider_payment_id', 'cs_fee_sub_return')->firstOrFail();
        $this->assertSame(55.0, (float) $payment->amount);
        $this->assertTrue((bool) $payment->is_recurring);
        $this->assertSame(25.0, (float) data_get($payment->metadata, 'joining_fee'));
        $this->assertSame('sub_cs_fee_sub_return', data_get($payment->metadata, 'stripe_subscription_id'));
    }

    #[Test]
    public function a_payment_for_what_the_checkout_asked_is_accepted_after_the_owner_changes_the_price(): void
    {
        [$gym, $plan] = $this->createGym();

        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => 'cs_fee_repriced',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.test/cs_fee_repriced',
        ]);

        $this->post(self::HOST.'/en/memberships/checkout', $this->checkoutPayload($plan))
            ->assertRedirect('https://checkout.stripe.test/cs_fee_repriced');

        $intent = BillingIntent::query()->where('gym_id', $gym->id)->firstOrFail();

        // The owner raises the price while the buyer is on Stripe's page. The
        // buyer has paid what the checkout asked for, so it is kept.
        DB::table('membership_plans')->where('id', $plan->id)->update(['price' => 35]);
        $this->stubPaidSession('cs_fee_repriced', $intent, 5500);

        $this->get(self::HOST.'/en/memberships/checkout/return?'.http_build_query([
            'intent' => $intent->uuid,
            'provider' => 'stripe',
            'status' => 'success',
            'session_id' => 'cs_fee_repriced',
        ]))->assertOk();

        $this->assertSame('completed', $intent->fresh()->status);
        $this->assertSame(55.0, (float) Payment::query()->where('provider_payment_id', 'cs_fee_repriced')->value('amount'));
    }

    #[Test]
    public function a_payment_short_of_what_the_checkout_asked_is_refused(): void
    {
        [$gym, $plan] = $this->createGym();

        $this->stripe->stub('POST', '/v1/checkout/sessions', [
            'id' => 'cs_fee_short',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.test/cs_fee_short',
        ]);

        $this->post(self::HOST.'/en/memberships/checkout', $this->checkoutPayload($plan))
            ->assertRedirect('https://checkout.stripe.test/cs_fee_short');

        $intent = BillingIntent::query()->where('gym_id', $gym->id)->firstOrFail();

        // The plan price without the fee is not what this checkout asked for.
        $this->stubPaidSession('cs_fee_short', $intent, 3000);

        $this->get(self::HOST.'/en/memberships/checkout/return?'.http_build_query([
            'intent' => $intent->uuid,
            'provider' => 'stripe',
            'status' => 'success',
            'session_id' => 'cs_fee_short',
        ]));

        $this->assertNotSame('completed', $intent->fresh()->status);
        $this->assertFalse(Payment::query()->where('provider_payment_id', 'cs_fee_short')->exists());
    }

    private function stubPaidSession(
        string $sessionId,
        BillingIntent $intent,
        int $amountTotal,
        string $currency = 'gbp',
        string $mode = 'payment'
    ): void {
        $subscription = $mode === 'subscription';

        $this->stripe->stub('GET', '/v1/checkout/sessions/'.$sessionId, [
            'id' => $sessionId,
            'object' => 'checkout.session',
            'mode' => $mode,
            'payment_status' => 'paid',
            'amount_total' => $amountTotal,
            'currency' => $currency,
            'customer' => 'cus_fee_1',
            // A subscription session is paid through its first invoice, not a
            // payment of its own.
            'payment_intent' => $subscription ? null : 'pi_'.$sessionId,
            'subscription' => $subscription ? 'sub_'.$sessionId : null,
            'metadata' => [
                'intent_uuid' => (string) $intent->uuid,
                'membership_plan_id' => (string) $intent->membership_plan_id,
                'source' => 'public_website_checkout',
            ],
        ]);
    }

    private function useTemplate(Gym $gym, string $template): void
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'website.template_key', $template);
        $gym->update(['settings' => $settings]);
    }

    /**
     * @param  array<string, mixed>  $planAttributes
     * @param  list<string>  $methods  the online methods the website offers, in order
     * @return array{0: Gym, 1: MembershipPlan}
     */
    private function createGym(array $planAttributes = [], array $methods = ['stripe']): array
    {
        $package = GymPackage::query()->create([
            'code' => 'joining-fee-'.strtolower(fake()->unique()->bothify('????##')),
            'name' => 'Joining Fee Package',
            'description' => 'Website-enabled package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => ['website_enabled' => true],
            'limits' => [],
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPackageById')->zeroOrMoreTimes()
            ->andReturnUsing(fn ($id) => GymPackage::query()->find($id));
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        // The methods under test; which settings switch them on is covered
        // elsewhere.
        $availability = Mockery::mock(PaymentMethodAvailabilityService::class);
        $availability->shouldReceive('methodIsAvailable')->zeroOrMoreTimes()
            ->andReturnUsing(fn ($gym, $surface, string $method): bool => in_array($method, $methods, true));
        $this->app->instance(PaymentMethodAvailabilityService::class, $availability);

        $gym = Gym::factory()->create([
            'name' => 'Fee Gym',
            'subdomain' => 'feegym',
            'is_active' => true,
            // The gym trades in the plan's currency, as plans now follow it.
            'currency' => (string) ($planAttributes['currency'] ?? 'GBP'),
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'strength',
                    'pages' => [
                        'home' => ['enabled' => true],
                        'memberships' => ['enabled' => true],
                    ],
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        // An account the platform created: read from what is on file, with
        // no call to Stripe to check it.
        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM,
            'provider_account_id' => 'acct_joining_fee',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
            ],
        ]);

        $plan = MembershipPlan::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'name' => 'Monthly Pass',
            'price' => 30,
            'joining_fee' => 25,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'auto_renew' => false,
            'commitment_type' => MembershipPlan::COMMITMENT_ROLLING,
            'is_visible' => true,
            'is_active' => true,
        ], $planAttributes));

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
            'first_name' => 'Fiona',
            'last_name' => 'Fee',
            'email' => 'fiona.fee@example.test',
            'phone' => '07123456789',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'Sam Fee',
            'emergency_contact_phone' => '07123456780',
            'transactional_consent' => '1',
            'waiver_accepted' => '1',
        ];
    }
}
