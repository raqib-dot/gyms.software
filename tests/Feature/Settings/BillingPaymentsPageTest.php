<?php

namespace Tests\Feature\Settings;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\Payment;
use App\Models\User;
use App\Support\Payments\GymPaymentMethods;
use App\Support\Payments\PaymentMethodAvailabilityService;
use App\Support\Payments\PaymentSurface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BillingPaymentsPageTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-08-05 10:00:00';

    private Gym $gym;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureGymHasCurrentPlan::class]);
        $this->travelTo(Carbon::parse(self::NOW));

        // Nothing on this page may reach a real provider during a test run.
        Http::preventStrayRequests();

        $this->gym = Gym::factory()->create([
            'currency' => 'GBP',
            'country' => 'GB',
        ]);

        $this->owner = User::factory()->gymOwner()->create(['gym_id' => $this->gym->id]);
    }

    #[Test]
    public function the_page_ships_a_payload_with_a_card_for_every_provider(): void
    {
        $payload = $this->payload();

        $this->assertTrue($payload['canEdit']);
        $this->assertSame('GBP', $payload['gym']['currency']);
        $this->assertSame('£', $payload['gym']['currencySymbol']);

        $this->assertSame(
            ['cash', 'gocardless', 'stripe', 'paypal'],
            array_column($payload['providers'], 'key')
        );

        // The tab strip points at this page, not the subscription page.
        $billingTab = collect($payload['tabs'])->firstWhere('key', 'billing');
        $this->assertSame(route('settings.payments'), $billingTab['href']);
        $this->assertTrue($billingTab['current']);
    }

    #[Test]
    public function revenue_and_the_success_rate_are_counted_from_real_payments(): void
    {
        $this->payment(120.00, 'succeeded');
        $this->payment(80.00, 'succeeded', refund: 30.00);
        $this->payment(45.00, 'failed');

        $summary = $this->payload()['summary'];

        // 120 + (80 - 30) = 170 collected, two of three attempts settled.
        $this->assertSame('£170.00', $summary['revenue']['value']);

        $rate = collect($summary['bars'])->firstWhere('key', 'success_rate');
        $this->assertSame('66.7%', $rate['value']);
        $this->assertSame('2 of 3 attempts went through', $rate['note']);

        $total = collect($summary['bars'])->firstWhere('key', 'total_payments');
        $this->assertSame('3', $total['value']);
    }

    #[Test]
    public function a_fall_in_revenue_carries_its_minus_sign(): void
    {
        $lastMonth = Carbon::parse(self::NOW)->subMonthNoOverflow()->startOfMonth()->addDay();

        $this->payment(200.00, 'succeeded', at: $lastMonth);
        $this->payment(50.00, 'succeeded');

        $delta = $this->payload()['summary']['revenue']['delta'];

        $this->assertSame('down', $delta['direction']);
        $this->assertSame('-75.0%', $delta['label']);
        $this->assertSame('vs last month', $delta['note']);
    }

    #[Test]
    public function provider_figures_read_em_dash_when_nothing_is_connected(): void
    {
        $bars = collect($this->payload()['summary']['bars']);

        $payouts = $bars->firstWhere('key', 'pending_payouts');
        $this->assertSame('—', $payouts['value']);
        $this->assertSame('Connect a payment provider to see this', $payouts['note']);

        $chargebacks = $bars->firstWhere('key', 'chargebacks');
        $this->assertSame('—', $chargebacks['value']);
    }

    #[Test]
    public function saving_stores_the_settings_and_the_accepted_methods(): void
    {
        $response = $this->actingAs($this->owner)
            ->putJson(route('settings.payments.update'), $this->form([
                'accepted_methods' => [GymPaymentMethods::CASH, GymPaymentMethods::STRIPE],
                'billing' => ['default_method' => GymPaymentMethods::STRIPE, 'retry_rule' => '2_over_5'],
                'tax' => ['percentage' => 17.5, 'label' => 'VAT', 'invoice_prefix' => 'inv', 'next_invoice_number' => 250],
                'direct_debit' => ['grace_period_days' => 14, 'refund_policy' => 'Refunds within 14 days.'],
            ]))
            ->assertOk();

        $gym = $this->gym->fresh();

        $this->assertSame('2_over_5', $gym->getSetting('payments.billing.retry_rule'));
        $this->assertSame(17.5, $gym->getSetting('payments.tax.percentage'));
        $this->assertSame('INV', $gym->getSetting('payments.tax.invoice_prefix'));
        $this->assertSame(250, $gym->getSetting('payments.tax.next_invoice_number'));
        $this->assertSame(14, $gym->getSetting('payments.direct_debit.grace_period_days'));
        $this->assertSame('Refunds within 14 days.', $gym->getSetting('payments.direct_debit.refund_policy'));

        // Written through the class Settings → Integrations also uses.
        $this->assertTrue((bool) $gym->getSetting('payments.providers.stripe.enabled'));
        $this->assertFalse((bool) $gym->getSetting('payments.providers.gocardless.enabled'));

        $this->assertSame(
            [GymPaymentMethods::STRIPE, GymPaymentMethods::CASH],
            $response->json('settings.form.accepted_methods')
        );
    }

    #[Test]
    public function a_connected_provider_nobody_switched_by_hand_shows_as_on_and_stays_on_after_a_save(): void
    {
        // Connecting Stripe or GoCardless stores no on/off flag, and checkout
        // treats a connected provider with no flag as on. The page has to
        // read it the same way, or the next save switches it off.
        Http::fake(['*' => Http::response([], 503)]);
        $this->connectStripeAndGoCardless();

        $accepted = $this->payload()['form']['accepted_methods'];

        $this->assertContains(GymPaymentMethods::STRIPE, $accepted);
        $this->assertContains(GymPaymentMethods::GOCARDLESS, $accepted);

        // The owner changes the tax label only. The methods go back as shown.
        $this->actingAs($this->owner)
            ->putJson(route('settings.payments.update'), $this->form([
                'accepted_methods' => $accepted,
                'tax' => ['label' => 'Sales tax'],
            ]))
            ->assertOk();

        $gym = $this->gym->fresh();
        $availability = app(PaymentMethodAvailabilityService::class);

        $this->assertTrue($availability->methodIsAvailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'stripe'));
        $this->assertTrue($availability->methodIsAvailable($gym, PaymentSurface::MEMBER_PORTAL, 'gocardless'));
        $this->assertTrue($availability->methodIsAvailable($gym, PaymentSurface::KIOSK_REGISTRATION, 'card_present'));
    }

    #[Test]
    public function saving_with_paypal_ticked_keeps_paypal_on_the_website_and_member_portal(): void
    {
        // Before the first save the website offers PayPal because it is on
        // and has credentials. The save writes the method lists for the
        // website and member portal, and PayPal must still be offered after.
        Http::fake(['*' => Http::response([], 503)]);
        $this->gym->forceFill(['settings' => [
            'integrations' => [
                'paypal' => ['enabled' => true, 'client_id' => 'client_1', 'secret' => 'secret_1'],
            ],
        ]])->save();

        $availability = app(PaymentMethodAvailabilityService::class);
        $this->assertTrue($availability->methodIsAvailable($this->gym->fresh(), PaymentSurface::PUBLIC_WEBSITE, 'paypal'));

        $this->actingAs($this->owner)
            ->putJson(route('settings.payments.update'), $this->form([
                'accepted_methods' => [GymPaymentMethods::CASH, 'paypal'],
            ]))
            ->assertOk();

        $gym = $this->gym->fresh();

        $this->assertTrue($availability->methodIsAvailable($gym, PaymentSurface::PUBLIC_WEBSITE, 'paypal'));
        $this->assertTrue($availability->methodIsAvailable($gym, PaymentSurface::MEMBER_PORTAL, 'paypal'));
    }

    #[Test]
    public function paypal_switched_off_on_integrations_shows_unticked_and_stays_off_after_a_save(): void
    {
        // The Integrations switch used to store only its own flag, so this
        // gym still has the Member Payments flag saying on. PayPal is off at
        // checkout, and saving the page as it loads must not switch it on.
        Http::fake(['*' => Http::response([], 503)]);
        $this->gym->forceFill(['settings' => [
            'integrations' => [
                'paypal' => ['enabled' => false, 'client_id' => 'client_1', 'secret' => 'secret_1'],
            ],
            'payments' => [
                'providers' => [
                    'paypal' => ['enabled' => true],
                ],
            ],
        ]])->save();

        $accepted = $this->payload()['form']['accepted_methods'];

        $this->assertNotContains('paypal', $accepted);

        $this->actingAs($this->owner)
            ->putJson(route('settings.payments.update'), $this->form([
                'accepted_methods' => $accepted,
            ]))
            ->assertOk();

        $this->assertFalse(app(PaymentMethodAvailabilityService::class)
            ->methodIsAvailable($this->gym->fresh(), PaymentSurface::PUBLIC_WEBSITE, 'paypal'));
    }

    #[Test]
    public function a_form_post_stores_typed_values_not_the_strings_it_arrives_as(): void
    {
        // The page posts FormData, so every field arrives as a string. What
        // lands in `gyms.settings` still has to be typed.
        $this->actingAs($this->owner)
            ->put(route('settings.payments.update'), $this->formPost([
                'billing.store_cards' => '0',
                'tax.pdf_receipts' => '1',
                'direct_debit.grace_period_days' => '14',
                'tax.next_invoice_number' => '250',
            ]))
            ->assertOk();

        $settings = $this->gym->fresh()->getSetting('payments');

        $this->assertFalse($settings['billing']['store_cards']);
        $this->assertTrue($settings['tax']['pdf_receipts']);
        $this->assertSame(14, $settings['direct_debit']['grace_period_days']);
        $this->assertSame(250, $settings['tax']['next_invoice_number']);
    }

    #[Test]
    public function a_form_post_with_every_method_switched_off_saves_and_keeps_cash_on(): void
    {
        // With every toggle off the page sends `accepted_methods=` (FormData
        // cannot send an empty array), which reaches the controller as null.
        // The rest of the page must still save, with cash left on.
        $body = $this->formPost(['tax.label' => 'Sales tax']);
        unset($body['accepted_methods']);
        $body['accepted_methods'] = '';

        $this->actingAs($this->owner)
            ->put(route('settings.payments.update'), $body, ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('settings.form.accepted_methods', [GymPaymentMethods::CASH]);

        $this->assertSame('Sales tax', $this->gym->fresh()->getSetting('payments.tax.label'));
    }

    #[Test]
    public function leaving_out_the_accepted_methods_key_is_still_rejected(): void
    {
        $body = $this->formPost();
        unset($body['accepted_methods']);

        $this->actingAs($this->owner)
            ->put(route('settings.payments.update'), $body, ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('accepted_methods');
    }

    #[Test]
    public function saving_leaves_an_audit_entry_naming_what_changed(): void
    {
        $this->actingAs($this->owner)
            ->putJson(route('settings.payments.update'), $this->form([
                'tax' => ['label' => 'Sales tax'],
            ]))
            ->assertOk();

        $log = AuditLog::query()->where('event', 'billing_settings_updated')->firstOrFail();

        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertSame('Sales tax', $log->new_values['tax.label']);
    }

    #[Test]
    public function a_default_method_that_is_switched_off_is_rejected(): void
    {
        $this->actingAs($this->owner)
            ->putJson(route('settings.payments.update'), $this->form([
                'accepted_methods' => [GymPaymentMethods::CASH],
                'billing' => ['default_method' => GymPaymentMethods::STRIPE],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('billing.default_method');
    }

    #[Test]
    public function the_retry_rule_saved_here_decides_how_often_a_payment_is_tried_again(): void
    {
        $this->actingAs($this->owner)
            ->putJson(route('settings.payments.update'), $this->form([
                'billing' => ['retry_rule' => 'none'],
            ]))
            ->assertOk();

        $payment = $this->payment(30.00, 'failed');
        $payment->setRelation('gym', $this->gym->fresh());

        $this->assertFalse($payment->canBeRetried());

        $this->actingAs($this->owner)
            ->putJson(route('settings.payments.update'), $this->form([
                'billing' => ['retry_rule' => '4_over_14'],
            ]))
            ->assertOk();

        $payment->setRelation('gym', $this->gym->fresh());
        $this->assertTrue($payment->canBeRetried());
    }

    #[Test]
    public function staff_without_manage_rights_can_look_but_not_save(): void
    {
        // A manager has settings.view, so sees the page, but saving is the owner's.
        $staff = User::factory()->gymManager()->create(['gym_id' => $this->gym->id]);

        $response = $this->actingAs($staff)->get(route('settings.payments'))->assertOk();
        $this->assertFalse($this->payloadFrom($response)['canEdit']);

        $this->actingAs($staff)
            ->putJson(route('settings.payments.update'), $this->form())
            ->assertForbidden();
    }

    #[Test]
    public function staff_without_settings_rights_cannot_open_the_page(): void
    {
        $frontDesk = User::factory()->frontDesk()->create(['gym_id' => $this->gym->id]);

        $this->actingAs($frontDesk)->get(route('settings.payments'))->assertForbidden();
        $this->actingAs($frontDesk)->getJson(route('settings.payments.summary'))->assertForbidden();
    }

    #[Test]
    public function the_summary_endpoint_answers_for_the_period_asked_for(): void
    {
        $this->payment(60.00, 'succeeded', at: Carbon::parse(self::NOW)->subMonthNoOverflow()->startOfMonth()->addDay());

        $this->actingAs($this->owner)
            ->getJson(route('settings.payments.summary', ['period' => 'last_month']))
            ->assertOk()
            ->assertJsonPath('summary.period', 'last_month')
            ->assertJsonPath('summary.revenue.value', '£60.00');

        // The same payment sits outside this month, so this month reads zero.
        $this->actingAs($this->owner)
            ->getJson(route('settings.payments.summary', ['period' => 'this_month']))
            ->assertOk()
            ->assertJsonPath('summary.revenue.value', '£0.00');
    }

    #[Test]
    public function testing_connections_says_so_when_no_provider_is_connected(): void
    {
        $this->actingAs($this->owner)
            ->postJson(route('settings.payments.test'))
            ->assertOk()
            ->assertJsonPath('results', [])
            ->assertJsonPath('message', 'No payment provider is connected yet. Connect one in Integrations first.');
    }

    #[Test]
    public function the_vat_number_saved_here_is_the_one_the_till_prints(): void
    {
        // A gym without the till add-on cannot open POS settings, so the
        // number is set here too, into the same place the till reads.
        $this->gym->forceFill(['settings' => ['pos' => ['receipt' => ['footer_text' => 'Thanks for training with us']]]])->save();

        $this->actingAs($this->owner)
            ->put(route('settings.payments.update'), $this->formPost([
                'tax.vat_number' => ' GB123456789 ',
                'tax.show_on_receipts' => '1',
            ]))
            ->assertOk();

        $settings = $this->gym->fresh()->settings;
        $this->assertSame('GB123456789', data_get($settings, 'pos.receipt.vat_number'));
        $this->assertSame('Thanks for training with us', data_get($settings, 'pos.receipt.footer_text'));
        $this->assertTrue(data_get($settings, 'payments.tax.show_on_receipts'));
        $this->assertArrayNotHasKey('vat_number', data_get($settings, 'payments.tax'));

        $form = $this->payload()['form']['tax'];
        $this->assertSame('GB123456789', $form['vat_number']);
        $this->assertTrue($form['show_on_receipts']);
    }

    #[Test]
    public function tax_is_off_on_receipts_until_the_owner_turns_it_on_and_needs_a_vat_number(): void
    {
        $this->assertFalse($this->payload()['form']['tax']['show_on_receipts']);

        $this->actingAs($this->owner)
            ->putJson(route('settings.payments.update'), $this->formPost([
                'tax.vat_number' => '',
                'tax.show_on_receipts' => '1',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tax.vat_number']);

        $this->assertNull($this->gym->fresh()->getSetting('payments.tax.show_on_receipts'));
    }

    #[Test]
    public function a_page_that_does_not_send_the_receipt_tax_fields_keeps_what_was_saved(): void
    {
        // A browser still holding the page from before these fields existed
        // posts the form without them. The saved values must survive.
        $this->gym->forceFill(['settings' => [
            'pos' => ['receipt' => ['vat_number' => 'GB555']],
            'payments' => ['tax' => ['show_on_receipts' => true]],
        ]])->save();

        $this->actingAs($this->owner)
            ->put(route('settings.payments.update'), $this->formPost(['tax.label' => 'VAT']))
            ->assertOk();

        $settings = $this->gym->fresh()->settings;
        $this->assertSame('GB555', data_get($settings, 'pos.receipt.vat_number'));
        $this->assertTrue(data_get($settings, 'payments.tax.show_on_receipts'));
    }

    #[Test]
    public function turning_tax_on_receipts_on_records_when_so_older_payments_never_show_tax(): void
    {
        // A gym turns this on once it is registered for VAT. Payments from
        // before then must not show VAT when their receipt is opened later.
        $turnOn = fn (string $value) => $this->actingAs($this->owner)
            ->put(route('settings.payments.update'), $this->formPost([
                'tax.vat_number' => 'GB123456789',
                'tax.show_on_receipts' => $value,
            ]))
            ->assertOk();
        // Compared as moments: the request switches to the gym's own zone.
        $since = function (): ?int {
            $value = data_get($this->gym->fresh()->settings, 'payments.tax.show_on_receipts_since');

            return $value !== null ? Carbon::parse($value)->getTimestamp() : null;
        };

        $turnOn('1');
        $firstOn = Carbon::parse(self::NOW, 'UTC')->getTimestamp();
        $this->assertSame($firstOn, $since());

        // Saving the page again while it stays on keeps the first time.
        $this->travel(1)->days();
        $turnOn('1');
        $this->assertSame($firstOn, $since());

        // Off, then on again later: tax shows from the new time only.
        $turnOn('0');
        $this->assertNull($since());

        $this->travel(1)->days();
        $turnOn('1');
        $this->assertSame(Carbon::parse(self::NOW, 'UTC')->addDays(2)->getTimestamp(), $since());
    }

    #[Test]
    public function the_change_history_calls_the_tax_card_tax_and_receipts(): void
    {
        $this->actingAs($this->owner)
            ->put(route('settings.payments.update'), $this->formPost(['tax.label' => 'GST']))
            ->assertOk();

        $details = implode(' | ', array_column($this->payload()['events'], 'detail'));
        $this->assertStringContainsString('Changed tax and receipts', $details);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return $this->payloadFrom(
            $this->actingAs($this->owner)->get(route('settings.payments'))->assertOk()
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadFrom(\Illuminate\Testing\TestResponse $response): array
    {
        $matched = preg_match(
            '/<script[^>]*id="settings-billing-props"[^>]*>(.*?)<\/script>/s',
            $response->getContent(),
            $matches
        );

        $this->assertSame(1, $matched, 'The billing settings page did not render a payload.');

        $decoded = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);
        $this->assertIsArray($decoded, 'The billing settings payload was not valid JSON.');

        return $decoded;
    }

    /**
     * A complete, valid form body with the given parts overridden.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        $base = [
            'currency' => 'GBP',
            'accepted_methods' => [GymPaymentMethods::CASH],
            'billing' => [
                'default_method' => '',
                'auto_select_recurring' => true,
                'retry_rule' => '3_over_7',
                'partial_payments' => false,
                'require_billing_address' => false,
                'automatic_receipts' => true,
                'store_cards' => true,
            ],
            'tax' => [
                'percentage' => 20,
                'label' => 'VAT',
                'invoice_prefix' => 'INV',
                'receipt_prefix' => 'RCP',
                'next_invoice_number' => 1,
                'next_receipt_number' => 1,
                'inclusive_pricing' => true,
                'pdf_receipts' => true,
            ],
            'direct_debit' => [
                'collection_schedule_days' => 3,
                'prenotification_days' => 2,
                'retry_failed' => true,
                'grace_period_days' => 7,
                'cancel_rule' => 'after_grace',
                'refund_policy' => '',
            ],
        ];

        foreach ($overrides as $key => $value) {
            $base[$key] = is_array($value) && is_array($base[$key] ?? null)
                ? array_replace($base[$key], $value)
                : $value;
        }

        return $base;
    }

    /**
     * The same body with every leaf as a string, which is what PHP hands the
     * app after parsing the browser's FormData.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function formPost(array $overrides = []): array
    {
        $stringify = static function (array $values) use (&$stringify): array {
            return array_map(static function ($value) use ($stringify) {
                if (is_array($value)) {
                    return $stringify($value);
                }

                return is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }, $values);
        };

        $body = $stringify($this->form());

        foreach ($overrides as $path => $value) {
            data_set($body, $path, $value);
        }

        return $body;
    }

    private function connectStripeAndGoCardless(): void
    {
        GymPaymentConnection::query()->create([
            'gym_id' => $this->gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => 'acct_test_billing_1',
            'access_token' => 'stripe_access_token',
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
                'requirements' => ['currently_due' => []],
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $this->gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'sandbox_token',
            'provider_creditor_id' => 'CR_TEST_BILLING_1',
            'metadata' => ['creditor_verification_status' => 'successful'],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }

    private function payment(float $amount, string $status, float $refund = 0.0, ?Carbon $at = null): Payment
    {
        $at ??= Carbon::parse(self::NOW);

        return Payment::factory()->create([
            'gym_id' => $this->gym->id,
            'amount' => $amount,
            'refund_amount' => $refund,
            'status' => $status,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'retry_count' => 0,
            'created_at' => $at,
            'processed_at' => $status === 'succeeded' ? $at : null,
        ]);
    }
}
