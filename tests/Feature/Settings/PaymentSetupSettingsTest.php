<?php

namespace Tests\Feature\Settings;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Choosing which payment methods a gym offers. This used to be its own page at
 * /settings/integrations/payments; it now lives on the Billing & Payments page.
 */
class PaymentSetupSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_the_old_payment_setup_page_is_gone(): void
    {
        $this->assertFalse(
            app('router')->has('settings.integrations.payments'),
            'The standalone payment setup page should no longer be routable.'
        );

        $owner = $this->createOwner();

        $this->actingAs($owner)->get('/settings/integrations/payments')->assertNotFound();
    }

    public function test_the_integrations_page_points_at_billing_and_payments(): void
    {
        $owner = $this->createOwner();

        $response = $this->actingAs($owner)->get(route('settings.integrations'));

        $response->assertOk();
        $response->assertSee(route('settings.payments'), false);
    }

    public function test_billing_and_payments_offers_every_method_for_a_supported_country(): void
    {
        $owner = $this->createOwner(country: 'GB');

        $choices = $this->methodChoices($this->actingAs($owner)->get(route('settings.payments'))->assertOk());

        $this->assertTrue($choices['stripe']['supported']);
        $this->assertTrue($choices['gocardless']['supported']);
        $this->assertTrue($choices['cash_at_reception']['supported']);
        $this->assertNotSame('', $choices['stripe']['description']);
    }

    public function test_cash_stays_offered_when_the_country_is_unsupported(): void
    {
        $owner = $this->createOwner(country: 'ZZ');

        $response = $this->actingAs($owner)->get(route('settings.payments'))->assertOk();
        $choices = $this->methodChoices($response);

        $this->assertTrue($choices['cash_at_reception']['supported']);
        $this->assertFalse($choices['stripe']['supported']);
        $this->assertFalse($choices['gocardless']['supported']);
        $this->assertSame(
            'Stripe is not available for the gym country saved on this account.',
            $choices['stripe']['unsupportedReason']
        );
        $this->assertSame('ZZ', $this->payload($response)['gym']['countryCode']);
    }

    public function test_owner_can_switch_every_online_method_off_and_keep_cash(): void
    {
        $owner = $this->createOwner(country: 'GB', settings: [
            'integrations' => [
                'stripe' => ['enabled' => true],
                'gocardless' => ['enabled' => true],
            ],
            'payments' => [
                'providers' => [
                    'stripe' => ['enabled' => true],
                    'gocardless' => ['enabled' => true],
                ],
                'surfaces' => [
                    'public_website' => ['methods' => ['stripe', 'gocardless']],
                    'member_portal' => ['methods' => ['stripe', 'gocardless']],
                    'kiosk_registration' => [
                        'methods' => ['card_present', 'gocardless_handoff'],
                        'phone_handoff' => ['gocardless' => true],
                        'pay_at_reception' => false,
                    ],
                ],
            ],
        ]);

        $this->actingAs($owner)
            ->putJson(route('settings.payments.update'), $this->validForm(['cash_at_reception']))
            ->assertOk();

        $settings = Gym::query()->findOrFail($owner->gym_id)->settings;

        $this->assertFalse((bool) data_get($settings, 'integrations.stripe.enabled', true));
        $this->assertFalse((bool) data_get($settings, 'integrations.gocardless.enabled', true));
        $this->assertFalse((bool) data_get($settings, 'payments.providers.stripe.enabled', true));
        $this->assertFalse((bool) data_get($settings, 'payments.providers.gocardless.enabled', true));
        $this->assertSame([], data_get($settings, 'payments.surfaces.public_website.methods'));
        $this->assertSame([], data_get($settings, 'payments.surfaces.member_portal.methods'));
        $this->assertSame([], data_get($settings, 'payments.surfaces.kiosk_registration.methods'));
        $this->assertFalse((bool) data_get($settings, 'payments.surfaces.kiosk_registration.phone_handoff.gocardless', true));
        $this->assertTrue((bool) data_get($settings, 'payments.surfaces.kiosk_registration.pay_at_reception', false));
    }

    public function test_online_methods_are_rejected_when_the_country_is_unsupported(): void
    {
        $owner = $this->createOwner(country: 'ZZ');

        $this->actingAs($owner)
            ->putJson(route('settings.payments.update'), $this->validForm(['stripe', 'gocardless', 'cash_at_reception']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('accepted_methods');

        $settings = Gym::query()->findOrFail($owner->gym_id)->settings;

        $this->assertFalse((bool) data_get($settings, 'payments.providers.stripe.enabled', false));
        $this->assertFalse((bool) data_get($settings, 'payments.providers.gocardless.enabled', false));
        $this->assertSame([], data_get($settings, 'payments.surfaces.public_website.methods', []));
        $this->assertSame([], data_get($settings, 'payments.surfaces.member_portal.methods', []));
    }

    /**
     * The whole form the page posts. Only the accepted methods vary per test —
     * the update endpoint validates every group on each save.
     *
     * @param  array<int, string>  $methods
     * @return array<string, mixed>
     */
    private function validForm(array $methods): array
    {
        return [
            'currency' => 'GBP',
            'accepted_methods' => $methods,
            'billing' => [
                'default_method' => '',
                'auto_select_recurring' => false,
                'retry_rule' => '3_over_7',
                'partial_payments' => false,
                'require_billing_address' => false,
                'automatic_receipts' => true,
                'store_cards' => false,
            ],
            'tax' => [
                'percentage' => 20,
                'label' => 'VAT',
                'invoice_prefix' => 'INV',
                'receipt_prefix' => 'REC',
                'next_invoice_number' => 1,
                'next_receipt_number' => 1,
                'inclusive_pricing' => true,
                'pdf_receipts' => true,
            ],
            'direct_debit' => [
                'collection_schedule_days' => 3,
                'prenotification_days' => 3,
                'retry_failed' => true,
                'grace_period_days' => 7,
                'cancel_rule' => 'after_grace',
                'refund_policy' => '',
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function methodChoices(TestResponse $response): array
    {
        return array_column($this->payload($response)['options']['methodChoices'], null, 'value');
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(TestResponse $response): array
    {
        preg_match(
            '/id="settings-billing-props"[^>]*>(.*?)<\/script>/s',
            (string) $response->getContent(),
            $matches
        );

        $this->assertNotEmpty($matches, 'Billing & Payments payload not found in the page.');

        return json_decode(html_entity_decode($matches[1]), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function createOwner(string $country = 'GB', array $settings = []): User
    {
        $package = GymPackage::query()->create([
            'code' => 'setup-payments-'.fake()->unique()->bothify('??##??'),
            'name' => 'Setup Payments Package',
            'description' => 'Setup Payments Package',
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
            'country' => $country,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'settings' => $settings,
        ]);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }
}
