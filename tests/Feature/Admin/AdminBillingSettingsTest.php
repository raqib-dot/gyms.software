<?php

namespace Tests\Feature\Admin;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Setting;
use App\Models\StripePaymentFailure;
use App\Models\User;
use App\Services\BillingInvoicePdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminBillingSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create(['gym_id' => null]);
    }

    private function makePackage(array $attributes = []): GymPackage
    {
        return GymPackage::create(array_merge([
            'code' => 'starter-'.uniqid(),
            'name' => 'Starter',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 99.00,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_123',
        ], $attributes));
    }

    #[Test]
    public function billing_payload_is_included_on_the_billing_tab(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->get(route('admin.settings.index', ['tab' => 'billing']));

        $response->assertOk();
        $response->assertSee('"activeTab":"billing"', false);
        $response->assertSee('billingTab', false);
        $response->assertSee('publishable_key', false);
        $response->assertSee('monthlyRevenue', false);
        $response->assertSee('webhook_endpoint', false);
    }

    #[Test]
    public function billing_payload_never_contains_the_secret_keys(): void
    {
        Setting::set('services.stripe.secret', 'sk_live_super-secret-stripe-key', 'encrypted');
        Setting::set('services.stripe.webhook_secret', 'whsec_super-secret-webhook', 'encrypted');
        $this->actingAs($this->softwareAdmin());

        $response = $this->get(route('admin.settings.index', ['tab' => 'billing']));

        $response->assertOk();
        $response->assertDontSee('sk_live_super-secret-stripe-key', false);
        $response->assertDontSee('whsec_super-secret-webhook', false);
        $response->assertSee('secret_key_set', false);
        $response->assertSee('webhook_secret_set', false);
    }

    #[Test]
    public function non_admins_cannot_save_billing_settings(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->putJson(route('admin.settings.billing.update'), ['section' => 'provider'])
            ->assertForbidden();
    }

    #[Test]
    public function provider_section_saves_the_stripe_keys(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.billing.update'), [
            'section' => 'provider',
            'publishable_key' => 'pk_test_abc123',
            'secret_key' => 'sk_test_def456',
            'webhook_secret' => 'whsec_ghi789',
        ]);

        $response->assertOk();
        $response->assertDontSee('sk_test_def456', false);
        $this->assertSame('pk_test_abc123', Setting::get('services.stripe.key'));
        $this->assertSame('sk_test_def456', Setting::get('services.stripe.secret'));
        $this->assertSame('whsec_ghi789', Setting::get('services.stripe.webhook_secret'));
    }

    #[Test]
    public function provider_section_rejects_keys_with_the_wrong_prefix(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.billing.update'), [
            'section' => 'provider',
            'publishable_key' => 'sk_test_this-is-a-secret',
        ])->assertStatus(422)->assertJsonValidationErrors(['publishable_key']);

        $this->putJson(route('admin.settings.billing.update'), [
            'section' => 'provider',
            'publishable_key' => 'pk_test_ok',
            'secret_key' => 'not-a-key',
        ])->assertStatus(422)->assertJsonValidationErrors(['secret_key']);
    }

    #[Test]
    public function blank_secret_key_keeps_the_saved_value(): void
    {
        Setting::set('services.stripe.secret', 'sk_test_existing', 'encrypted');
        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.billing.update'), [
            'section' => 'provider',
            'publishable_key' => 'pk_test_abc123',
        ])->assertOk();

        $this->assertSame('sk_test_existing', Setting::get('services.stripe.secret'));
    }

    #[Test]
    public function invoice_section_saves_and_feeds_the_invoice_pdf_brand(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.billing.update'), [
            'section' => 'invoice',
            'company_name' => 'Gyms Software Ltd',
            'billing_email' => 'accounts@example.com',
            'website' => 'example.com',
        ])->assertOk();

        $this->assertSame('Gyms Software Ltd', Setting::get(BillingInvoicePdfService::COMPANY_NAME_KEY));
        $this->assertSame('accounts@example.com', Setting::get(BillingInvoicePdfService::BILLING_EMAIL_KEY));
        $this->assertSame('example.com', Setting::get(BillingInvoicePdfService::WEBSITE_KEY));
    }

    #[Test]
    public function overview_counts_subscriptions_and_failures(): void
    {
        $package = $this->makePackage();
        Gym::factory()->create([
            'subscription_status' => 'active',
            'gym_package_id' => $package->id,
        ]);
        Gym::factory()->create(['subscription_status' => 'past_due']);
        $trialGym = Gym::factory()->create(['subscription_status' => 'trial']);

        StripePaymentFailure::create([
            'gym_id' => $trialGym->id,
            'stripe_event_id' => 'evt_1',
            'amount_due_minor' => 9900,
            'currency' => 'gbp',
            'failure_code' => 'card_declined',
            'occurred_at' => now()->subDay(),
        ]);

        $this->actingAs($this->softwareAdmin());

        $response = $this->getJson(route('admin.settings.billing.overview', ['days' => 30]));

        $response->assertOk();
        $overview = $response->json('overview');
        $this->assertSame(1, $overview['activeSubscriptions']);
        $this->assertSame(1, $overview['trialGyms']);
        $this->assertSame(1, $overview['pastDueGyms']);
        $this->assertSame(1, $overview['failedPayments']);
        $this->assertSame('GBP', $overview['monthlyRevenue'][0]['currency']);
        $this->assertSame(9900, $overview['monthlyRevenue'][0]['monthlyMinor']);
    }

    #[Test]
    public function test_connection_reports_a_missing_secret_key(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.billing.test-connection'));

        $response->assertStatus(422);
        $this->assertFalse($response->json('ok'));
    }

    #[Test]
    public function test_connection_verifies_the_secret_key_against_stripe(): void
    {
        Setting::set('services.stripe.billing_enabled', true, 'boolean');
        Setting::set('services.stripe.key', 'pk_test_abc');
        Setting::set('services.stripe.secret', 'sk_test_def', 'encrypted');
        Http::fake([
            'api.stripe.com/v1/account' => Http::response([
                'settings' => ['dashboard' => ['display_name' => 'Gyms Software']],
                'charges_enabled' => true,
            ]),
        ]);

        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.billing.test-connection'));

        $response->assertOk();
        $this->assertTrue($response->json('ok'));
        $this->assertStringContainsString('Gyms Software', $response->json('message'));
    }

    #[Test]
    public function disabling_the_billing_service_requires_confirmation(): void
    {
        Setting::set('services.stripe.billing_enabled', true, 'boolean');
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.billing.service'), [
            'disabled' => true,
            'confirm_text' => 'nope',
        ])->assertStatus(422);

        $this->postJson(route('admin.settings.billing.service'), [
            'disabled' => true,
            'confirm_text' => 'DISABLE',
        ])->assertOk();

        $this->assertFalse((bool) Setting::get('services.stripe.billing_enabled'));
    }

    #[Test]
    public function clearing_failures_deletes_the_log(): void
    {
        $gym = Gym::factory()->create();
        StripePaymentFailure::create([
            'gym_id' => $gym->id,
            'stripe_event_id' => 'evt_2',
            'amount_due_minor' => 4900,
            'currency' => 'gbp',
            'occurred_at' => now(),
        ]);

        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.billing.failures.clear'), [
            'confirm_text' => 'CLEAR',
        ])->assertOk();

        $this->assertSame(0, StripePaymentFailure::query()->count());
    }

    #[Test]
    public function resetting_removes_the_stored_billing_settings(): void
    {
        Setting::set('services.stripe.key', 'pk_test_abc');
        Setting::set('services.stripe.secret', 'sk_test_def', 'encrypted');
        Setting::set(BillingInvoicePdfService::COMPANY_NAME_KEY, 'Gyms Software Ltd');

        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.billing.reset'), [
            'confirm_text' => 'RESET',
        ])->assertOk();

        $this->assertFalse(Setting::query()->where('key', 'services.stripe.key')->exists());
        $this->assertFalse(Setting::query()->where('key', 'services.stripe.secret')->exists());
        $this->assertFalse(Setting::query()->where('key', BillingInvoicePdfService::COMPANY_NAME_KEY)->exists());
    }
}
