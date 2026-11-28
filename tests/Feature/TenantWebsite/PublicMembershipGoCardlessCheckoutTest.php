<?php

namespace Tests\Feature\TenantWebsite;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Mail\KioskRegistrationPaymentFailedMail;
use App\Mail\MemberCredentialsMail;
use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\GoCardlessClientFactory;
use App\Services\GymPackageCatalogService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RuntimeException;
use Tests\TestCase;

class PublicMembershipGoCardlessCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(TenantLocalePrefixRedirect::class);

        config([
            'cluster.node_role' => 'client',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.url' => 'https://gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
    }

    public function test_public_checkout_can_start_gocardless_when_enabled(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario();
        $this->app->instance(GoCardlessClientFactory::class, new FakePublicWebsiteGoCardlessClientFactory);

        $response = $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->publicCheckoutPayload($plan)
        );

        $response->assertStatus(303);
        $response->assertRedirect('https://pay-sandbox.gocardless.com/flow/public-membership-1');
        $this->assertDatabaseHas('billing_intents', [
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
        ]);

        $intent = BillingIntent::query()
            ->where('gym_id', $gym->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($intent);
        $this->assertNull($intent?->user_id);
        $this->assertSame(
            'jordan@example.test',
            strtolower((string) data_get($intent?->metadata, 'pending_member_profile.email', ''))
        );
        $this->assertDatabaseMissing('users', [
            'gym_id' => $gym->id,
            'email' => 'jordan@example.test',
        ]);
    }

    public function test_public_checkout_requires_transactional_email_consent(): void
    {
        [, $plan] = $this->createPublishedCheckoutScenario();

        $response = $this
            ->from('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id)
            ->post(
                'https://flexfitness.gyms.software/memberships/checkout',
                $this->publicCheckoutPayload($plan, [
                    'transactional_consent' => false,
                ])
            );

        $response->assertRedirect('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id);
        $response->assertSessionHasErrors(['transactional_consent']);
        $this->assertDatabaseCount('billing_intents', 0);
    }

    public function test_kiosk_handoff_checkout_does_not_create_member_until_payment_is_completed(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario();
        $this->app->instance(GoCardlessClientFactory::class, new FakePublicWebsiteGoCardlessClientFactory);

        $handoffToken = 'handoff-no-account-' . strtolower(fake()->unique()->bothify('??##??'));
        Cache::put('kiosk:gocardless_handoff:' . $handoffToken, [
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'name' => 'Jordan Rivers',
            'first_name' => 'Jordan',
            'last_name' => 'Rivers',
            'email' => 'handoff-pending@example.test',
            'phone' => '+447700900111',
            'date_of_birth' => '1993-09-15',
            'address_line_1' => '1 High Street',
            'city' => 'London',
            'postcode' => 'SW1A 1AA',
            'country' => 'United Kingdom',
            'emergency_contact_name' => 'Alex Rivers',
            'emergency_contact_phone' => '+447700900222',
            'marketing_consent' => true,
            'waiver_accepted' => true,
            'kiosk_token' => 'kiosk-token-1',
            'created_at' => now()->toIso8601String(),
        ], now()->addMinutes(30));

        $response = $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->publicCheckoutPayload($plan, [
                'name' => 'Jordan Rivers',
                'first_name' => 'Jordan',
                'last_name' => 'Rivers',
                'email' => 'handoff-pending@example.test',
                'handoff_token' => $handoffToken,
            ])
        );

        $response->assertRedirect('https://pay-sandbox.gocardless.com/flow/public-membership-1');

        $intent = BillingIntent::query()
            ->where('gym_id', $gym->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($intent);
        $this->assertNull($intent->user_id);
        $this->assertTrue((bool) data_get($intent?->metadata, 'kiosk_handoff', false));
        $this->assertDatabaseMissing('users', [
            'gym_id' => $gym->id,
            'email' => 'handoff-pending@example.test',
        ]);
    }

    public function test_successful_public_return_creates_member_when_checkout_started_without_precreated_account(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario();
        $this->app->instance(GoCardlessClientFactory::class, new FakePublicWebsiteGoCardlessClientFactory);

        $response = $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->publicCheckoutPayload($plan, [
                'email' => 'public-deferred@example.test',
            ])
        );

        $response->assertRedirect('https://pay-sandbox.gocardless.com/flow/public-membership-1');

        $intent = BillingIntent::query()
            ->where('gym_id', $gym->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($intent);
        $this->assertNull($intent?->user_id);
        $this->assertTrue((bool) data_get($intent?->metadata, 'pending_member_profile.transactional_consent'));
        $this->assertTrue((bool) data_get($intent?->metadata, 'pending_member_profile.marketing_consent'));
        $this->assertDatabaseMissing('users', [
            'gym_id' => $gym->id,
            'email' => 'public-deferred@example.test',
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new FakePublicWebsiteReturnClientFactory);

        $returnResponse = $this->get('https://flexfitness.gyms.software/billing/gocardless/return?intent=' . $intent->uuid);
        $returnResponse->assertRedirect('/memberships/checkout/return?intent=' . $intent->uuid);

        $member = User::query()
            ->where('gym_id', $gym->id)
            ->where('email', 'public-deferred@example.test')
            ->first();

        $this->assertNotNull($member);
        $this->assertDatabaseHas('memberships', [
            'gym_id' => $gym->id,
            'user_id' => $member?->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
        ]);
        $this->assertTrue((bool) data_get($member?->notification_preferences, 'transactional_opt_in'));
        $this->assertTrue((bool) data_get($member?->notification_preferences, 'marketing_opt_in'));
        $this->assertSame('website_checkout', data_get($member?->notification_preferences, 'email_consent_source'));

        $intent->refresh();
        $this->assertSame('completed', $intent->status);
        $this->assertSame((int) $member?->id, (int) $intent->user_id);
    }

    public function test_successful_kiosk_handoff_return_creates_the_member_and_emails_credentials(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario();

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => null,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 49.99,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_KIOSK_SUCCESS_1',
            'provider_flow_id' => 'BRF_KIOSK_SUCCESS_1',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
                'kiosk_handoff' => true,
                'pending_member_profile' => [
                    'name' => 'Jordan Rivers',
                    'first_name' => 'Jordan',
                    'last_name' => 'Rivers',
                    'email' => 'handoff-success@example.test',
                    'phone' => '+447700900111',
                    'date_of_birth' => '1993-09-15',
                    'address_line_1' => '1 High Street',
                    'city' => 'London',
                    'postcode' => 'SW1A 1AA',
                    'country' => 'United Kingdom',
                    'emergency_contact_name' => 'Alex Rivers',
                    'emergency_contact_phone' => '+447700900222',
                    'marketing_consent' => true,
                ],
            ],
        ]);

        Mail::fake();
        $this->app->instance(GoCardlessClientFactory::class, new FakePublicWebsiteReturnClientFactory);

        $response = $this->get('https://flexfitness.gyms.software/billing/gocardless/return?intent=' . $intent->uuid . '&state=success');

        $response->assertRedirect('/memberships/checkout/return?intent=' . $intent->uuid);

        $member = User::query()
            ->where('gym_id', $gym->id)
            ->where('email', 'handoff-success@example.test')
            ->first();

        $this->assertNotNull($member);
        $this->assertDatabaseHas('memberships', [
            'gym_id' => $gym->id,
            'user_id' => $member?->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
        ]);

        Mail::assertSent(MemberCredentialsMail::class, function (MemberCredentialsMail $mail) use ($gym): bool {
            return $mail->hasTo('handoff-success@example.test')
                && (int) $mail->gym->id === (int) $gym->id;
        });

        $intent->refresh();
        $this->assertSame('completed', $intent->status);
        $this->assertSame((int) $member?->id, (int) $intent->user_id);
    }

    public function test_kiosk_handoff_return_works_for_a_phone_still_signed_in_to_another_gym(): void
    {
        // On the admin node one session cookie covers every gym's host, so a
        // phone signed in to another gym carried that gym's context here. The
        // return page then 404ed and the member never got their sign-in email.
        [$gym, $plan] = $this->createPublishedCheckoutScenario();

        $otherGym = Gym::factory()->create([
            'name' => 'Other Gym',
            'subdomain' => 'othergym',
            'is_active' => true,
        ]);
        $signedInElsewhere = User::factory()->member()->create([
            'gym_id' => $otherGym->id,
            'email' => 'member-of-other-gym@example.test',
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => null,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 49.99,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_KIOSK_SUCCESS_1',
            'provider_flow_id' => 'BRF_KIOSK_SUCCESS_1',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
                'kiosk_handoff' => true,
                'pending_member_profile' => [
                    'name' => 'Jordan Rivers',
                    'first_name' => 'Jordan',
                    'last_name' => 'Rivers',
                    'email' => 'handoff-elsewhere@example.test',
                    'marketing_consent' => false,
                ],
            ],
        ]);

        Mail::fake();
        $this->app->instance(GoCardlessClientFactory::class, new FakePublicWebsiteReturnClientFactory);

        $this->actingAs($signedInElsewhere, 'member')
            ->get('https://flexfitness.gyms.software/billing/gocardless/return?intent=' . $intent->uuid . '&state=success')
            ->assertRedirect('/memberships/checkout/return?intent=' . $intent->uuid);

        $member = User::withoutGlobalScopes()
            ->where('gym_id', $gym->id)
            ->where('email', 'handoff-elsewhere@example.test')
            ->first();

        $this->assertNotNull($member);
        $this->assertSame(1, Membership::withoutGlobalScopes()
            ->where('gym_id', $gym->id)
            ->where('user_id', $member?->id)
            ->where('status', Membership::STATUS_ACTIVE)
            ->count());

        Mail::assertSent(MemberCredentialsMail::class, function (MemberCredentialsMail $mail) use ($gym): bool {
            return $mail->hasTo('handoff-elsewhere@example.test')
                && (int) $mail->gym->id === (int) $gym->id;
        });

        $intent->refresh();
        $this->assertSame('completed', $intent->status);
        $this->assertNotNull(data_get($intent->metadata, 'kiosk_handoff_credentials_email_sent_at'));
    }

    public function test_kiosk_handoff_return_leaves_an_existing_members_password_and_pin_alone_when_sign_in_emails_are_off(): void
    {
        // The mailer drops a switched-off email without an error, so the
        // member would get a new password and PIN they never receive, and
        // the email would be marked sent and never tried again.
        app(\App\Services\EmailNotificationSettingsService::class)->setEnabled('new_user_registration', false);

        [$gym, $plan] = $this->createPublishedCheckoutScenario();

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'handoff-existing@example.test',
            'password' => Hash::make('OldPass123!'),
            'pin_code' => User::encodePinForStorage('54321'),
            'must_change_password' => false,
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => null,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 49.99,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_KIOSK_SUCCESS_1',
            'provider_flow_id' => 'BRF_KIOSK_SUCCESS_1',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
                'kiosk_handoff' => true,
                'pending_member_profile' => [
                    'name' => 'Jordan Rivers',
                    'first_name' => 'Jordan',
                    'last_name' => 'Rivers',
                    'email' => 'handoff-existing@example.test',
                    'marketing_consent' => false,
                ],
            ],
        ]);

        Mail::fake();
        $this->app->instance(GoCardlessClientFactory::class, new FakePublicWebsiteReturnClientFactory);

        $this->get('https://flexfitness.gyms.software/billing/gocardless/return?intent=' . $intent->uuid . '&state=success')
            ->assertRedirect('/memberships/checkout/return?intent=' . $intent->uuid);

        $intent->refresh();
        $this->assertSame('completed', $intent->status);
        $this->assertSame((int) $member->id, (int) $intent->user_id);
        $this->assertNull(data_get($intent->metadata, 'kiosk_handoff_credentials_email_sent_at'));

        $member->refresh();
        $this->assertTrue(Hash::check('OldPass123!', (string) $member->password));
        $this->assertTrue($member->verifyPin('54321'));
        $this->assertFalse((bool) $member->must_change_password);
        Mail::assertNotSent(MemberCredentialsMail::class);
    }
    public function test_cancelled_kiosk_handoff_return_marks_intent_failed_and_emails_the_member(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario();

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => null,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 49.99,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_KIOSK_EXIT_1',
            'provider_flow_id' => 'BRF_KIOSK_EXIT_1',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
                'kiosk_handoff' => true,
                'pending_member_profile' => [
                    'name' => 'Jordan Rivers',
                    'first_name' => 'Jordan',
                    'last_name' => 'Rivers',
                    'email' => 'handoff-failed@example.test',
                    'phone' => '+447700900111',
                    'date_of_birth' => '1993-09-15',
                ],
            ],
        ]);

        Mail::fake();

        $response = $this->get('https://flexfitness.gyms.software/billing/gocardless/return?intent=' . $intent->uuid . '&state=exit');

        $response->assertRedirect('/memberships/checkout/return?intent=' . $intent->uuid);
        $this->assertDatabaseMissing('users', [
            'gym_id' => $gym->id,
            'email' => 'handoff-failed@example.test',
        ]);

        $intent->refresh();
        $this->assertSame('failed', $intent->status);

        Mail::assertSent(KioskRegistrationPaymentFailedMail::class, function (KioskRegistrationPaymentFailedMail $mail): bool {
            return $mail->hasTo('handoff-failed@example.test');
        });
    }

    public function test_public_checkout_prompts_existing_members_to_log_in_before_payment(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario();
        $this->app->instance(GoCardlessClientFactory::class, new FakePublicWebsiteGoCardlessClientFactory);

        User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'jordan@example.test',
            'first_name' => 'Jordan',
            'last_name' => 'Rivers',
            'approved_at' => now(),
        ]);

        $response = $this->from('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id)
            ->post(
                'https://flexfitness.gyms.software/memberships/checkout',
                $this->publicCheckoutPayload($plan)
            );

        $response->assertRedirect('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id);
        $response->assertSessionHasErrors(['email']);
        $response->assertSessionHas('existing_member_checkout_url');

        $this->assertDatabaseCount('billing_intents', 0);
        $this->assertSame(
            1,
            User::query()
                ->where('gym_id', $gym->id)
                ->whereRaw('LOWER(email) = ?', ['jordan@example.test'])
                ->count()
        );
    }

    public function test_checkout_page_hides_direct_debit_when_the_gym_has_no_connected_gocardless(): void
    {
        [, $plan] = $this->createPublishedCheckoutScenario(connectGoCardless: false);

        $response = $this->get('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id);

        $response->assertOk();
        $response->assertDontSee('Direct Debit');
    }

    public function test_checkout_page_hides_direct_debit_when_disabled_in_the_normalized_payment_settings(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario();

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.gocardless.enabled', false);
        data_set($settings, 'payments.surfaces.public_website.methods', []);
        $gym->update(['settings' => $settings]);

        $response = $this->get('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id);

        $response->assertOk();
        $response->assertDontSee('Direct Debit');
        $response->assertDontSee('Continue to secure checkout');
    }

    public function test_checkout_page_lists_enabled_public_payment_integrations(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario();

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.gocardless.enabled', true);
        data_set($settings, 'payments.providers.paypal.enabled', true);
        data_set($settings, 'payments.surfaces.public_website.methods', ['gocardless', 'paypal']);
        data_set($settings, 'integrations.paypal.enabled', true);
        data_set($settings, 'integrations.paypal.client_id', 'paypal-client');
        data_set($settings, 'integrations.paypal.secret', 'paypal-secret');
        $gym->update(['settings' => $settings]);

        $response = $this->get('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id);
        $content = (string) $response->getContent();

        $response->assertOk();
        $response->assertDontSee('Online checkout is not active yet');
        $response->assertSee('Pay by Bank');
        $response->assertDontSee('Hosted GoCardless checkout with Open Banking for the first payment when due.');
        $this->assertMatchesRegularExpression(
            '/style=\"[^\"]*display:none;[^\"]*\"[^>]*>\\s*<input[^>]*value=\"paypal\"/s',
            $content
        );
    }

    public function test_checkout_page_lists_stripe_and_paypal_for_one_off_customer_not_present_checkout_when_enabled(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Single Session',
            'price' => 18.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.stripe.enabled', true);
        data_set($settings, 'payments.providers.paypal.enabled', true);
        data_set($settings, 'payments.surfaces.public_website.methods', ['gocardless', 'stripe', 'paypal']);
        data_set($settings, 'integrations.paypal.enabled', true);
        data_set($settings, 'integrations.paypal.client_id', 'paypal-client');
        data_set($settings, 'integrations.paypal.secret', 'paypal-secret');
        $gym->update(['settings' => $settings]);
        $this->attachStripeConnection($gym, 'acct_test_public_checkout');

        $response = $this->get('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id);

        $response->assertOk();
        $response->assertSee('Pay by Bank');
        $response->assertSee('Pay securely by card using Stripe.');
        $response->assertSee('Pay securely using PayPal.');
    }

    public function test_checkout_page_lists_stripe_for_recurring_public_checkout_when_enabled(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'price' => 49.99,
            'billing_period' => 'monthly',
            'auto_renew' => true,
        ]);

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.stripe.enabled', true);
        data_set($settings, 'payments.surfaces.public_website.methods', ['stripe']);
        $gym->update(['settings' => $settings]);
        $this->attachStripeConnection($gym, 'acct_test_public_checkout');

        $response = $this->get('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id);

        $response->assertOk();
        $response->assertDontSee('Online checkout is not active yet');
        $response->assertSee('Pay securely by card using Stripe.');
    }

    public function test_boutique_checkout_uses_dedicated_premium_application_layout(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Private Coaching Membership',
            'price' => 150.00,
            'billing_period' => 'monthly',
            'auto_renew' => true,
            'description' => 'Coaching-led membership with premium access and monthly reviews.',
        ]);

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'website.template_key', 'boutique');
        data_set($settings, 'website.pages.facilities.enabled', true);
        $gym->update(['settings' => $settings]);

        $response = $this->followingRedirects()
            ->get('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id);

        $response->assertOk();
        $response->assertSee('data-boutique-checkout="application"', false);
        $response->assertSee('Complete Your Membership Application');
        $response->assertSee('Secure your place at Flex Fitness with a guided, coaching-led membership experience.');
        $response->assertSee('data-boutique-checkout-nav', false);
        $response->assertSee('data-boutique-checkout-summary', false);
        $response->assertSee('Continue Application');
        $response->assertSee('Secure Stripe payment note');
        $response->assertSee('data-public-nav', false);
        $response->assertSee('data-boutique-nav="storefront"', false);
        $response->assertSee('data-public-footer="tenant-website"', false);
        $response->assertDontSee('Complete your membership registration');
    }

    public function test_boutique_checkout_wires_all_enabled_public_payment_methods(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Single Session',
            'price' => 25.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'website.template_key', 'boutique');
        data_set($settings, 'payments.providers.gocardless.enabled', true);
        data_set($settings, 'payments.providers.stripe.enabled', true);
        data_set($settings, 'payments.providers.paypal.enabled', true);
        data_set($settings, 'payments.surfaces.public_website.methods', ['gocardless', 'stripe', 'paypal']);
        data_set($settings, 'integrations.paypal.enabled', true);
        data_set($settings, 'integrations.paypal.client_id', 'paypal-client');
        data_set($settings, 'integrations.paypal.secret', 'paypal-secret');
        $gym->update(['settings' => $settings]);
        $this->attachStripeConnection($gym, 'acct_test_public_checkout');

        $response = $this->followingRedirects()
            ->get('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id);
        $content = (string) $response->getContent();

        $response->assertOk();
        $response->assertSee('Pay by Bank');
        $response->assertSee('Pay securely by card using Stripe.');
        $response->assertSee('Pay securely using PayPal.');
        $this->assertStringContainsString('name="payment_method"', $content);
        $this->assertStringContainsString('id="payment_method"', $content);
        $this->assertStringContainsString('name="payment_method_choice"', $content);
        $this->assertMatchesRegularExpression('/name="payment_method_choice"[^>]*value="direct_debit"/s', $content);
        $this->assertMatchesRegularExpression('/name="payment_method_choice"[^>]*value="stripe"/s', $content);
        $this->assertMatchesRegularExpression('/name="payment_method_choice"[^>]*value="paypal"/s', $content);
    }

    public function test_each_public_template_has_an_independent_checkout_view_entry(): void
    {
        $templateDirectories = collect(glob(resource_path('views/tenant/templates/*'), GLOB_ONLYDIR) ?: [])
            ->reject(fn (string $path): bool => basename($path) === 'partials')
            ->values();

        $this->assertNotEmpty($templateDirectories);

        foreach ($templateDirectories as $templateDirectory) {
            $this->assertFileExists($templateDirectory . DIRECTORY_SEPARATOR . 'membership-checkout.blade.php');
        }
    }

    // An alias mock replaces Stripe\Checkout\Session for the rest of the
    // process, which broke every later test that talks to Stripe.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_non_recurring_public_checkout_can_start_stripe_when_enabled(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Single Session',
            'price' => 18.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);

        config()->set('services.stripe.secret', 'sk_test_public_checkout');

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.stripe.enabled', true);
        data_set($settings, 'payments.surfaces.public_website.methods', ['stripe']);
        $gym->update(['settings' => $settings]);
        $this->attachStripeConnection($gym, 'acct_test_public_checkout');

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldReceive('create')
            ->once()
            ->with(
                Mockery::on(fn (array $payload): bool => ($payload['mode'] ?? null) === 'payment'),
                Mockery::on(fn (array $options): bool => ($options['stripe_account'] ?? null) === 'acct_test_public_checkout')
            )
            ->andReturn((object) [
                'id' => 'cs_public_checkout_1',
                'url' => 'https://checkout.stripe.test/public-checkout-1',
            ]);

        $response = $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->publicCheckoutPayload($plan, [
                'payment_method' => 'stripe',
            ])
        );

        $response->assertStatus(303);
        $response->assertRedirect('https://checkout.stripe.test/public-checkout-1');
        $this->assertDatabaseHas('billing_intents', [
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'stripe',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
        ]);

        $intent = BillingIntent::query()
            ->where('gym_id', $gym->id)
            ->where('provider', 'stripe')
            ->latest('id')
            ->first();

        $this->assertNotNull($intent);
        $this->assertNull($intent?->user_id);
        $this->assertSame(
            'jordan@example.test',
            strtolower((string) data_get($intent?->metadata, 'pending_member_profile.email', ''))
        );
        $this->assertDatabaseMissing('users', [
            'gym_id' => $gym->id,
            'email' => 'jordan@example.test',
        ]);
    }

    // An alias mock replaces Stripe\Checkout\Session for the rest of the
    // process, which broke every later test that talks to Stripe.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_non_recurring_public_checkout_can_use_connected_account_token_when_platform_secret_is_missing(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Single Session',
            'price' => 18.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);

        config()->set('services.stripe.secret', '');

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.stripe.enabled', true);
        data_set($settings, 'payments.surfaces.public_website.methods', ['stripe']);
        $gym->update(['settings' => $settings]);
        $this->attachStripeConnection($gym, 'acct_test_public_checkout');

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldReceive('create')
            ->once()
            ->with(
                Mockery::on(fn (array $payload): bool => ($payload['mode'] ?? null) === 'payment'),
                Mockery::on(fn (array $options): bool => $options === [])
            )
            ->andReturn((object) [
                'id' => 'cs_public_checkout_token_auth_1',
                'url' => 'https://checkout.stripe.test/public-checkout-token-auth-1',
            ]);

        $response = $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->publicCheckoutPayload($plan, [
                'payment_method' => 'stripe',
            ])
        );

        $response->assertStatus(303);
        $response->assertRedirect('https://checkout.stripe.test/public-checkout-token-auth-1');
    }

    public function test_non_recurring_public_checkout_does_not_use_gym_owned_secret_fallback_when_connected_token_is_missing(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Single Session',
            'price' => 18.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);

        config()->set('services.stripe.secret', '');

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.stripe.enabled', true);
        data_set($settings, 'payments.surfaces.public_website.methods', ['stripe']);
        data_set($settings, 'integrations.stripe.secret', 'sk_test_gym_owned_checkout');
        $gym->update(['settings' => $settings]);
        $this->attachStripeConnection($gym, 'acct_test_public_checkout', [], '');

        $response = $this->from('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id)->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->publicCheckoutPayload($plan, [
                'payment_method' => 'stripe',
                'email' => 'stripe-gym-secret@example.test',
            ])
        );

        $response->assertRedirect('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id);
        $response->assertSessionHasErrors([
            'payment_method' => 'Stripe is not currently available for online checkout at this gym.',
        ]);
    }

    // An alias mock replaces Stripe\Checkout\Session for the rest of the
    // process, which broke every later test that talks to Stripe.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_stripe_started_checkout_does_not_block_email_check_until_payment_succeeds(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Single Session',
            'price' => 18.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);

        config()->set('services.stripe.secret', 'sk_test_public_checkout');

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.stripe.enabled', true);
        data_set($settings, 'payments.surfaces.public_website.methods', ['stripe']);
        $gym->update(['settings' => $settings]);
        $this->attachStripeConnection($gym, 'acct_test_public_checkout');

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldReceive('create')
            ->once()
            ->with(
                Mockery::on(fn (array $payload): bool => ($payload['mode'] ?? null) === 'payment'),
                Mockery::on(fn (array $options): bool => ($options['stripe_account'] ?? null) === 'acct_test_public_checkout')
            )
            ->andReturn((object) [
                'id' => 'cs_public_checkout_email_check_1',
                'url' => 'https://checkout.stripe.test/public-checkout-email-check-1',
            ]);

        $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->publicCheckoutPayload($plan, [
                'payment_method' => 'stripe',
                'email' => 'stripe-email-check@example.test',
            ])
        )->assertRedirect('https://checkout.stripe.test/public-checkout-email-check-1');

        $this->assertDatabaseMissing('users', [
            'gym_id' => $gym->id,
            'email' => 'stripe-email-check@example.test',
        ]);

        $response = $this->postJson(
            'https://flexfitness.gyms.software/memberships/checkout/email-check',
            [
                'email' => 'stripe-email-check@example.test',
                'plan_id' => $plan->id,
            ]
        );

        $response->assertOk();
        $response->assertJson([
            'exists' => false,
            'checkout_url' => '/member/billing/setup?plan=' . $plan->id,
        ]);
    }

    public function test_non_recurring_public_checkout_can_start_paypal_when_enabled(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Single Session',
            'price' => 18.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.paypal.enabled', true);
        data_set($settings, 'payments.surfaces.public_website.methods', ['paypal']);
        data_set($settings, 'integrations.paypal.enabled', true);
        data_set($settings, 'integrations.paypal.client_id', 'paypal-client');
        data_set($settings, 'integrations.paypal.secret', 'paypal-secret');
        data_set($settings, 'integrations.paypal.environment', 'sandbox');
        $gym->update(['settings' => $settings]);

        Http::fake([
            'https://api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response([
                'access_token' => 'paypal-access-token',
            ], 200),
            'https://api-m.sandbox.paypal.com/v2/checkout/orders' => Http::response([
                'id' => 'ORDER_PUBLIC_1',
                'links' => [
                    ['rel' => 'approve', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=ORDER_PUBLIC_1'],
                ],
            ], 201),
        ]);

        $response = $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->publicCheckoutPayload($plan, [
                'payment_method' => 'paypal',
            ])
        );

        $response->assertStatus(303);
        $response->assertRedirect('https://www.sandbox.paypal.com/checkoutnow?token=ORDER_PUBLIC_1');
        $this->assertDatabaseHas('billing_intents', [
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'paypal',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
        ]);
    }

    // An alias mock replaces Stripe\Checkout\Session for the rest of the
    // process, which broke every later test that talks to Stripe.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_recurring_public_checkout_can_start_stripe_subscription_when_enabled(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'price' => 49.99,
            'billing_period' => 'monthly',
            'auto_renew' => true,
        ]);

        config()->set('services.stripe.secret', 'sk_test_public_checkout');

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.stripe.enabled', true);
        data_set($settings, 'payments.surfaces.public_website.methods', ['stripe']);
        $gym->update(['settings' => $settings]);
        $this->attachStripeConnection($gym, 'acct_test_public_checkout');

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldReceive('create')
            ->once()
            ->with(
                Mockery::on(function (array $payload): bool {
                    return ($payload['mode'] ?? null) === 'subscription'
                        && data_get($payload, 'line_items.0.price_data.recurring.interval') === 'month';
                }),
                Mockery::on(fn (array $options): bool => ($options['stripe_account'] ?? null) === 'acct_test_public_checkout')
            )
            ->andReturn((object) [
                'id' => 'cs_public_recurring_1',
                'url' => 'https://checkout.stripe.test/public-recurring-1',
            ]);

        $response = $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->publicCheckoutPayload($plan, [
                'payment_method' => 'stripe',
            ])
        );

        $response->assertStatus(303);
        $response->assertRedirect('https://checkout.stripe.test/public-recurring-1');
        $this->assertDatabaseHas('billing_intents', [
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'stripe',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
        ]);
    }

    // An alias mock replaces Stripe\Checkout\Session for the rest of the
    // process, which broke every later test that talks to Stripe.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_bi_annual_public_checkout_can_start_stripe_subscription_every_six_months(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'price' => 199.00,
            'billing_period' => 'bi_annual',
            'billing_interval' => 1,
            'auto_renew' => true,
        ]);

        config()->set('services.stripe.secret', 'sk_test_public_checkout');

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.stripe.enabled', true);
        data_set($settings, 'payments.surfaces.public_website.methods', ['stripe']);
        $gym->update(['settings' => $settings]);
        $this->attachStripeConnection($gym, 'acct_test_public_checkout');

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldReceive('create')
            ->once()
            ->with(
                Mockery::on(function (array $payload): bool {
                    return ($payload['mode'] ?? null) === 'subscription'
                        && data_get($payload, 'line_items.0.price_data.recurring.interval') === 'month'
                        && data_get($payload, 'line_items.0.price_data.recurring.interval_count') === 6;
                }),
                Mockery::on(fn (array $options): bool => ($options['stripe_account'] ?? null) === 'acct_test_public_checkout')
            )
            ->andReturn((object) [
                'id' => 'cs_public_bi_annual_1',
                'url' => 'https://checkout.stripe.test/public-bi-annual-1',
            ]);

        $response = $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->publicCheckoutPayload($plan, [
                'payment_method' => 'stripe',
            ])
        );

        $response->assertStatus(303);
        $response->assertRedirect('https://checkout.stripe.test/public-bi-annual-1');
    }

    public function test_non_recurring_public_checkout_can_start_gocardless_when_enabled(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Single Session',
            'price' => 18.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new FakePublicWebsiteGoCardlessClientFactory);

        $response = $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->publicCheckoutPayload($plan, [
                'payment_method' => 'direct_debit',
            ])
        );

        $response->assertRedirect('https://pay-sandbox.gocardless.com/flow/public-membership-1');
        $this->assertDatabaseHas('billing_intents', [
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
        ]);
    }

    /**
     * "Pay at the gym counter" means nothing has been paid. The membership
     * waits for the desk, like the kiosk's pay-at-reception, instead of being
     * activated with a succeeded cash payment the member never made.
     */
    public function test_paying_at_the_counter_leaves_the_membership_waiting_for_reception(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Monthly Access',
            'price' => 30.00,
            'billing_period' => 'monthly',
            'auto_renew' => false,
        ]);

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.cash.enabled', true);
        $gym->update(['settings' => $settings]);

        $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->publicCheckoutPayload($plan, ['payment_method' => 'cash', 'email' => 'counter@example.test'])
        )->assertStatus(303);

        $member = User::query()->where('gym_id', $gym->id)->where('email', 'counter@example.test')->firstOrFail();
        $membership = Membership::query()->where('user_id', $member->id)->firstOrFail();

        $this->assertSame(Membership::STATUS_AWAITING_RECEPTION_PAYMENT, $membership->status);
        $this->assertDatabaseMissing('payments', ['membership_id' => $membership->id, 'status' => 'succeeded']);
    }

    /**
     * The page after "Pay at the gym counter" said the membership was active
     * while the door refused it for want of payment, so new members walked
     * in expecting to train and were turned away. It has to send them to
     * reception to pay first, and only say "all set" once the desk has.
     */
    public function test_the_page_after_paying_at_the_counter_sends_the_member_to_reception(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Monthly Access',
            'price' => 30.00,
            'billing_period' => 'monthly',
            'auto_renew' => false,
        ]);

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.cash.enabled', true);
        $gym->update(['settings' => $settings]);

        $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->publicCheckoutPayload($plan, ['payment_method' => 'cash', 'email' => 'counter-page@example.test'])
        )->assertStatus(303);

        $member = User::query()->where('gym_id', $gym->id)->where('email', 'counter-page@example.test')->firstOrFail();
        $intent = BillingIntent::query()->where('user_id', $member->id)->where('provider', 'cash')->firstOrFail();
        $returnUrl = 'https://flexfitness.gyms.software/memberships/checkout/return?intent=' . $intent->uuid;

        $page = $this->get($returnUrl);

        $page->assertOk();
        $page->assertSee('Pay at reception to start your membership');
        $page->assertSee('Until then you will not be able to check in.');
        $page->assertSee('Waiting for payment at reception');
        $page->assertDontSee("You're all set");
        $page->assertDontSee('Your membership is active');

        // Once reception has taken the money the membership is live, and the
        // same link can say so.
        Membership::query()->whereKey($intent->membership_id)->update(['status' => Membership::STATUS_ACTIVE]);

        $paid = $this->get($returnUrl);

        $paid->assertOk();
        $paid->assertSee("You're all set");
        $paid->assertSee('Your membership is active');
        $paid->assertDontSee('Pay at reception to start your membership');
    }

    /**
     * A paid session made somewhere else (the kiosk or the member portal's
     * pay-now, neither of which tags an intent uuid) must not complete a
     * website checkout. It used to, once per fresh intent, for free.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_stripe_session_paid_elsewhere_cannot_complete_a_website_checkout(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Single Session',
            'price' => 18.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);

        config()->set('services.stripe.secret', 'sk_test_public_checkout');
        $this->attachStripeConnection($gym, 'acct_test_public_checkout');

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'replay@example.test',
            'approved_at' => now(),
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'stripe',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 18.00,
            'currency' => 'GBP',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
                'payment_method' => 'stripe',
                'stripe_checkout_session_id' => 'cs_this_checkout',
            ],
        ]);

        // Paid, right amount, same account, but from the kiosk: no intent uuid.
        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldReceive('retrieve')->andReturn((object) [
            'id' => 'cs_paid_at_the_kiosk',
            'payment_status' => 'paid',
            'amount_total' => 1800,
            'currency' => 'gbp',
            'customer' => 'cus_kiosk',
            'payment_intent' => 'pi_kiosk',
            'metadata' => (object) [
                'membership_plan_id' => (string) $plan->id,
                'source' => 'kiosk_registration',
            ],
        ]);

        $this->get('https://flexfitness.gyms.software/memberships/checkout/return?intent='
            . urlencode((string) $intent->uuid)
            . '&provider=stripe&status=success&session_id=cs_paid_at_the_kiosk');

        $intent->refresh();
        $this->assertNotSame('completed', (string) $intent->status);
        $this->assertNull($intent->membership_id);
        $this->assertDatabaseMissing('memberships', ['gym_id' => $gym->id, 'user_id' => $member->id]);
    }

    // An alias mock replaces Stripe\Checkout\Session for the rest of the
    // process, which broke every later test that talks to Stripe.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_successful_stripe_return_completes_one_off_checkout_and_creates_membership_payment(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Single Session',
            'price' => 18.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);

        config()->set('services.stripe.secret', 'sk_test_public_checkout');

        $settings = is_array($gym->settings) ? $gym->settings : [];
        $gym->update(['settings' => $settings]);
        $this->attachStripeConnection($gym, 'acct_test_public_checkout');

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'stripe-return@example.test',
            'approved_at' => now(),
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'stripe',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 18.00,
            'currency' => 'GBP',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
                'payment_method' => 'stripe',
            ],
        ]);

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldReceive('retrieve')
            ->once()
            ->with('cs_public_return_1', Mockery::on(function (array $options): bool {
                return ($options['stripe_account'] ?? null) === 'acct_test_public_checkout';
            }))
            ->andReturn((object) [
                'id' => 'cs_public_return_1',
                'payment_status' => 'paid',
                'amount_total' => 1800,
                'currency' => 'gbp',
                'customer' => 'cus_public_return_1',
                'payment_intent' => 'pi_public_return_1',
                'metadata' => (object) [
                    'intent_uuid' => (string) $intent->uuid,
                    'membership_plan_id' => (string) $plan->id,
                ],
            ]);

        $response = $this->get('https://flexfitness.gyms.software/memberships/checkout/return?intent='
            . urlencode((string) $intent->uuid)
            . '&provider=stripe&status=success&session_id=cs_public_return_1');

        $response->assertOk();

        $intent->refresh();
        $this->assertSame(
            'completed',
            (string) $intent->status,
            'Stripe provider error: ' . (string) data_get($intent->metadata, 'provider_error', '')
        );
        $this->assertNotNull($intent->membership_id);

        $this->assertDatabaseHas('memberships', [
            'id' => $intent->membership_id,
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'auto_renew' => false,
            'payment_method' => 'card',
        ]);

        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $intent->membership_id,
            'payment_provider' => 'stripe',
            'provider_payment_id' => 'cs_public_return_1',
            'status' => 'succeeded',
            'is_recurring' => false,
        ]);
    }

    // An alias mock replaces Stripe\Checkout\Session for the rest of the
    // process, which broke every later test that talks to Stripe.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_successful_stripe_return_creates_member_when_checkout_started_without_precreated_account(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Single Session',
            'price' => 18.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);

        config()->set('services.stripe.secret', 'sk_test_public_checkout');

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.stripe.enabled', true);
        data_set($settings, 'payments.surfaces.public_website.methods', ['stripe']);
        $gym->update(['settings' => $settings]);
        $this->attachStripeConnection($gym, 'acct_test_public_checkout');

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldReceive('create')
            ->once()
            ->andReturn((object) [
                'id' => 'cs_public_checkout_deferred_1',
                'url' => 'https://checkout.stripe.test/public-checkout-deferred-1',
            ]);

        $response = $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->publicCheckoutPayload($plan, [
                'payment_method' => 'stripe',
                'email' => 'stripe-deferred@example.test',
            ])
        );

        $response->assertRedirect('https://checkout.stripe.test/public-checkout-deferred-1');

        $intent = BillingIntent::query()
            ->where('gym_id', $gym->id)
            ->where('provider', 'stripe')
            ->latest('id')
            ->first();

        $this->assertNotNull($intent);
        $this->assertNull($intent?->user_id);
        $this->assertDatabaseMissing('users', [
            'gym_id' => $gym->id,
            'email' => 'stripe-deferred@example.test',
        ]);

        $checkout->shouldReceive('retrieve')
            ->once()
            ->with('cs_public_checkout_deferred_1', Mockery::on(function (array $options): bool {
                return ($options['stripe_account'] ?? null) === 'acct_test_public_checkout';
            }))
            ->andReturn((object) [
                'id' => 'cs_public_checkout_deferred_1',
                'payment_status' => 'paid',
                'amount_total' => 1800,
                'currency' => 'gbp',
                'customer' => 'cus_public_deferred_1',
                'payment_intent' => 'pi_public_deferred_1',
                'metadata' => (object) [
                    'intent_uuid' => (string) $intent->uuid,
                    'membership_plan_id' => (string) $plan->id,
                ],
            ]);

        $returnResponse = $this->get('https://flexfitness.gyms.software/memberships/checkout/return?intent='
            . urlencode((string) $intent->uuid)
            . '&provider=stripe&status=success&session_id=cs_public_checkout_deferred_1');

        $returnResponse->assertOk();

        $member = User::query()
            ->where('gym_id', $gym->id)
            ->where('email', 'stripe-deferred@example.test')
            ->first();

        $this->assertNotNull($member);

        $intent->refresh();
        $this->assertSame(
            'completed',
            (string) $intent->status,
            'Stripe provider error: ' . (string) data_get($intent->metadata, 'provider_error', '')
        );
        $this->assertSame((int) $member?->id, (int) $intent->user_id);
        $this->assertNotNull($intent->membership_id);

        $this->assertDatabaseHas('memberships', [
            'id' => $intent->membership_id,
            'gym_id' => $gym->id,
            'user_id' => $member?->id,
            'membership_plan_id' => $plan->id,
            'auto_renew' => false,
            'payment_method' => 'card',
        ]);

        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'user_id' => $member?->id,
            'membership_id' => $intent->membership_id,
            'payment_provider' => 'stripe',
            'provider_payment_id' => 'cs_public_checkout_deferred_1',
            'status' => 'succeeded',
            'is_recurring' => false,
        ]);
    }

    public function test_successful_paypal_return_completes_one_off_checkout_and_creates_membership_payment(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Single Session',
            'price' => 18.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'integrations.paypal.enabled', true);
        data_set($settings, 'integrations.paypal.client_id', 'paypal-client');
        data_set($settings, 'integrations.paypal.secret', 'paypal-secret');
        data_set($settings, 'integrations.paypal.environment', 'sandbox');
        $gym->update(['settings' => $settings]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'paypal-return@example.test',
            'approved_at' => now(),
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'paypal',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 18.00,
            'currency' => 'GBP',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
                'payment_method' => 'paypal',
            ],
        ]);

        Http::fake([
            'https://api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response([
                'access_token' => 'paypal-access-token',
            ], 200),
            'https://api-m.sandbox.paypal.com/v2/checkout/orders/ORDER_PUBLIC_RETURN_1/capture' => Http::response([
                'id' => 'ORDER_PUBLIC_RETURN_1',
                'status' => 'COMPLETED',
                'payer' => [
                    'payer_id' => 'PAYER_PUBLIC_1',
                ],
                'purchase_units' => [[
                    'custom_id' => 'website_checkout:' . (string) $intent->uuid . ':' . (string) $plan->id,
                    'amount' => [
                        'currency_code' => 'GBP',
                        'value' => '18.00',
                    ],
                    'payments' => [
                        'captures' => [[
                            'id' => 'CAPTURE_PUBLIC_1',
                            'amount' => [
                                'currency_code' => 'GBP',
                                'value' => '18.00',
                            ],
                        ]],
                    ],
                ]],
            ], 201),
        ]);

        $response = $this->get('https://flexfitness.gyms.software/memberships/checkout/return?intent='
            . urlencode((string) $intent->uuid)
            . '&provider=paypal&status=success&token=ORDER_PUBLIC_RETURN_1');

        $response->assertOk();

        $intent->refresh();
        $this->assertSame('completed', (string) $intent->status);
        $this->assertNotNull($intent->membership_id);

        $this->assertDatabaseHas('memberships', [
            'id' => $intent->membership_id,
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'auto_renew' => false,
            'payment_method' => 'card',
        ]);

        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $intent->membership_id,
            'payment_provider' => 'paypal',
            'provider_payment_id' => 'ORDER_PUBLIC_RETURN_1',
            'status' => 'succeeded',
            'is_recurring' => false,
        ]);
    }

    public function test_a_day_pass_bought_in_the_gyms_morning_east_of_utc_is_dated_the_gyms_today(): void
    {
        // 08:30 on 28 September in Sydney, still 27 September in UTC.
        Carbon::setTestNow(Carbon::parse('2026-09-27 22:30:00', 'UTC'));

        $membership = $this->completePayPalDayPass('Australia/Sydney', 'SYDNEY');

        // Dated by the UTC clock it was 27 September, a day that had already
        // ended at the gym, so the pass was out of date before they arrived.
        $this->assertSame('2026-09-28', $membership->start_date->toDateString());
        $this->assertSame('2026-09-28', $membership->end_date->toDateString());
        $this->assertSame(Membership::STATUS_ACTIVE, (string) $membership->status);

        $this->assertMemberGetsInAtTheGym($membership, 'Australia/Sydney');
    }

    public function test_a_day_pass_bought_in_the_gyms_evening_west_of_utc_is_dated_the_gyms_today(): void
    {
        // 21:00 on 27 September in New York, already 28 September in UTC.
        Carbon::setTestNow(Carbon::parse('2026-09-28 01:00:00', 'UTC'));

        $membership = $this->completePayPalDayPass('America/New_York', 'NEW_YORK');

        // Dated by the UTC clock it ran to the end of 28 September, a day
        // after the one the pass was bought for.
        $this->assertSame('2026-09-27', $membership->start_date->toDateString());
        $this->assertSame('2026-09-27', $membership->end_date->toDateString());
        $this->assertSame(Membership::STATUS_ACTIVE, (string) $membership->status);

        $this->assertMemberGetsInAtTheGym($membership, 'America/New_York');
    }

    public function test_a_day_pass_bought_the_morning_after_another_east_of_utc_is_sold_and_the_old_one_expired(): void
    {
        [$gym, $plan] = $this->payPalDayPassScenario('Australia/Sydney');
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'traveller-day-pass@example.test',
            'approved_at' => now(),
        ]);

        // 07:00 on 28 September in Sydney, still 27 September in UTC.
        Carbon::setTestNow(Carbon::parse('2026-09-27 21:00:00', 'UTC'));
        $first = $this->buyPayPalDayPass($gym, $plan, $member, 'SYDNEY_FIRST');
        $this->assertSame('2026-09-28', $first->end_date->toDateString());

        // 07:00 the next morning in Sydney, still 28 September in UTC. On
        // the UTC clock the first pass had not run out yet, so the second
        // was refused as a second membership after PayPal had taken the
        // money: no payment or membership was recorded for it.
        Carbon::setTestNow(Carbon::parse('2026-09-28 21:00:00', 'UTC'));
        $second = $this->buyPayPalDayPass($gym, $plan, $member, 'SYDNEY_SECOND');

        $this->assertNotSame((int) $first->id, (int) $second->id);
        $this->assertSame('2026-09-29', $second->start_date->toDateString());
        $this->assertSame('2026-09-29', $second->end_date->toDateString());
        $this->assertSame(Membership::STATUS_ACTIVE, (string) $second->status);
        $this->assertSame(Membership::STATUS_EXPIRED, (string) $first->fresh()->status);

        $this->assertSame(2, Payment::query()
            ->where('user_id', $member->id)
            ->where('payment_provider', 'paypal')
            ->where('status', 'succeeded')
            ->count());

        $this->assertMemberGetsInAtTheGym($second, 'Australia/Sydney');
    }

    // An alias mock replaces Stripe\Checkout\Session for the rest of the
    // process, which broke every later test that talks to Stripe.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_day_pass_paid_by_stripe_in_the_gyms_morning_east_of_utc_is_dated_the_gyms_today(): void
    {
        // 07:00 on 28 September in Tokyo, still 27 September in UTC.
        Carbon::setTestNow(Carbon::parse('2026-09-27 22:00:00', 'UTC'));

        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Day Pass',
            'price' => 18.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);
        $gym->update(['timezone' => 'Asia/Tokyo']);

        config()->set('services.stripe.secret', 'sk_test_public_checkout');
        $this->attachStripeConnection($gym, 'acct_test_tokyo_day_pass');

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'tokyo-day-pass@example.test',
            'approved_at' => now(),
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'stripe',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 18.00,
            'currency' => 'GBP',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
                'payment_method' => 'stripe',
            ],
        ]);

        $checkout = Mockery::mock('alias:Stripe\\Checkout\\Session');
        $checkout->shouldReceive('retrieve')
            ->once()
            ->andReturn((object) [
                'id' => 'cs_tokyo_day_pass',
                'mode' => 'payment',
                'payment_status' => 'paid',
                'amount_total' => 1800,
                'currency' => 'gbp',
                'customer' => 'cus_tokyo_day_pass',
                'payment_intent' => 'pi_tokyo_day_pass',
                'metadata' => (object) [
                    'intent_uuid' => (string) $intent->uuid,
                    'membership_plan_id' => (string) $plan->id,
                ],
            ]);

        $this->get('https://flexfitness.gyms.software/memberships/checkout/return?intent='
            . urlencode((string) $intent->uuid)
            . '&provider=stripe&status=success&session_id=cs_tokyo_day_pass')
            ->assertOk();

        $intent->refresh();
        $this->assertSame(
            'completed',
            (string) $intent->status,
            'Stripe provider error: ' . (string) data_get($intent->metadata, 'provider_error', '')
        );

        $membership = Membership::query()->findOrFail($intent->membership_id);
        $this->assertFalse((bool) $membership->auto_renew);
        $this->assertSame('2026-09-28', $membership->start_date->toDateString());
        $this->assertSame('2026-09-28', $membership->end_date->toDateString());

        $this->assertMemberGetsInAtTheGym($membership, 'Asia/Tokyo');
    }

    /**
     * A day pass bought on the gym's website and paid by PayPal, completed
     * by the return page the way a visitor who is not signed in reaches it.
     */
    private function completePayPalDayPass(string $timezone, string $reference): Membership
    {
        [$gym, $plan] = $this->payPalDayPassScenario($timezone);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => strtolower($reference) . '-day-pass@example.test',
            'approved_at' => now(),
        ]);

        return $this->buyPayPalDayPass($gym, $plan, $member, $reference);
    }

    /**
     * A gym in this timezone that sells a day pass on its website and takes
     * PayPal.
     *
     * @return array{0: Gym, 1: MembershipPlan}
     */
    private function payPalDayPassScenario(string $timezone): array
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Day Pass',
            'price' => 15.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'integrations.paypal.enabled', true);
        data_set($settings, 'integrations.paypal.client_id', 'paypal-client');
        data_set($settings, 'integrations.paypal.secret', 'paypal-secret');
        data_set($settings, 'integrations.paypal.environment', 'sandbox');
        $gym->update(['settings' => $settings, 'timezone' => $timezone]);

        return [$gym, $plan];
    }

    private function buyPayPalDayPass(Gym $gym, MembershipPlan $plan, User $member, string $reference): Membership
    {
        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'paypal',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 15.00,
            'currency' => 'GBP',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
                'payment_method' => 'paypal',
            ],
        ]);

        $order = 'ORDER_' . $reference;

        Http::fake([
            'https://api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response([
                'access_token' => 'paypal-access-token',
            ], 200),
            'https://api-m.sandbox.paypal.com/v2/checkout/orders/' . $order . '/capture' => Http::response([
                'id' => $order,
                'status' => 'COMPLETED',
                'payer' => ['payer_id' => 'PAYER_' . $reference],
                'purchase_units' => [[
                    'custom_id' => 'website_checkout:' . (string) $intent->uuid . ':' . (string) $plan->id,
                    'amount' => ['currency_code' => 'GBP', 'value' => '15.00'],
                    'payments' => [
                        'captures' => [[
                            'id' => 'CAPTURE_' . $reference,
                            'amount' => ['currency_code' => 'GBP', 'value' => '15.00'],
                        ]],
                    ],
                ]],
            ], 201),
        ]);

        $this->get('https://flexfitness.gyms.software/memberships/checkout/return?intent='
            . urlencode((string) $intent->uuid)
            . '&provider=paypal&status=success&token=' . $order)
            ->assertOk();

        $intent->refresh();
        $this->assertSame(
            'completed',
            (string) $intent->status,
            'PayPal provider error: ' . (string) data_get($intent->metadata, 'provider_error', '')
        );

        return Membership::query()->findOrFail($intent->membership_id);
    }

    /**
     * The door reads the membership on the gym's clock.
     */
    private function assertMemberGetsInAtTheGym(Membership $membership, string $timezone): void
    {
        try {
            TenantContext::applyGymTimezone($timezone);

            $atTheDoor = Membership::query()->findOrFail($membership->id);
            $this->assertFalse($atTheDoor->isExpired());
            $this->assertFalse($atTheDoor->hasNotStarted());
            $this->assertTrue($atTheDoor->canAccessNow());
            $this->assertTrue($atTheDoor->user->hasActiveMembership());
        } finally {
            TenantContext::applyGymTimezone('UTC');
        }
    }

    public function test_checkout_page_renders_wizard_script_for_step_navigation(): void
    {
        [, $plan] = $this->createPublishedCheckoutScenario();

        $response = $this->get('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id);

        $response->assertOk();
        $response->assertSee("const form = document.getElementById('website-checkout-form');", false);
        $response->assertSee('data-email-check-url="/memberships/checkout/email-check"', false);
        $response->assertSee('const checkExistingMemberEmail = async () => {', false);
        $response->assertSee('id="wizard-submit" class="wizard-btn primary wizard-btn-submit-emphasis"', false);
    }

    public function test_checkout_page_uses_split_layout_with_sidebar_summary_and_streamlined_progress(): void
    {
        [, $plan] = $this->createPublishedCheckoutScenario();

        $response = $this->get('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id);

        $response->assertOk();
        $response->assertSee('class="checkout-layout"', false);
        $response->assertSee('checkout-summary');
        $response->assertSee('class="wizard-mobile-total-bar"', false);
        $response->assertSee('Step 1 of 6: Select Membership Plan');
        $response->assertDontSee('id="wizard-stepper"', false);
        $response->assertDontSee('class="checkout-top"', false);
    }

    public function test_checkout_step_one_lists_all_available_plans_and_keeps_selected_plan_highlighted(): void
    {
        [$gym, $defaultPlan] = $this->createPublishedCheckoutScenario();

        $selectedPlan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Single Session',
            'description' => 'One-off training access.',
            'price' => 12.50,
            'billing_period' => 'per_session',
            'auto_renew' => false,
            'is_featured' => true,
            'display_order' => 1,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $additionalPlan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Quarterly',
            'price' => 129.99,
            'billing_period' => 'monthly',
            'billing_interval' => 3,
            'auto_renew' => true,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $response = $this->get('https://flexfitness.gyms.software/memberships/checkout?plan=' . $selectedPlan->id);

        $response->assertOk();
        $response->assertSee('data-plan-choice="' . $defaultPlan->id . '"', false);
        $response->assertSee('data-plan-choice="' . $selectedPlan->id . '"', false);
        $response->assertSee('data-plan-choice="' . $additionalPlan->id . '"', false);
        $response->assertSee('id="selected-plan-preview-name">Single Session', false);
        $response->assertDontSee('Need another plan? Return to the plans page and restart checkout');

        $this->assertMatchesRegularExpression(
            '/data-plan-choice="' . preg_quote((string) $selectedPlan->id, '/') . '".*?data-plan-selected="true"/s',
            (string) $response->getContent()
        );
    }

    public function test_checkout_summary_uses_one_time_language_for_single_session_plans(): void
    {
        [, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Single Session',
            'price' => 18.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);

        $response = $this->get('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id);

        $response->assertOk();
        $response->assertSee('id="summary-cost-label">One-time cost', false);
        $response->assertSee('id="summary-cost-value">£18.00 one-time', false);
        $response->assertDontSee('id="summary-cost-label">Recurring cost', false);
    }

    public function test_checkout_email_check_endpoint_flags_existing_member_accounts(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario();

        User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'jordan@example.test',
            'first_name' => 'Jordan',
            'last_name' => 'Rivers',
            'approved_at' => now(),
        ]);

        $response = $this->postJson(
            'https://flexfitness.gyms.software/memberships/checkout/email-check',
            [
                'email' => 'jordan@example.test',
                'plan_id' => $plan->id,
            ]
        );

        $response->assertOk();
        $response->assertJson([
            'exists' => true,
            'checkout_url' => '/member/billing/setup?plan=' . $plan->id,
        ]);
    }

    public function test_public_checkout_can_start_via_http_fallback_client_when_sdk_is_unavailable_on_node(): void
    {
        config()->set('services.gocardless.force_http_client', true);

        [$gym, $plan] = $this->createPublishedCheckoutScenario();

        Http::fake([
            'https://api-sandbox.gocardless.com/billing_requests' => Http::response([
                'billing_requests' => [
                    'id' => 'BRQ_HTTP_FALLBACK_1',
                ],
            ], 201),
            'https://api-sandbox.gocardless.com/billing_request_flows' => Http::response([
                'billing_request_flows' => [
                    'id' => 'BRF_HTTP_FALLBACK_1',
                    'authorisation_url' => 'https://pay-sandbox.gocardless.com/flow/http-fallback-1',
                    'expires_at' => now()->addDays(7)->toIso8601String(),
                ],
            ], 201),
        ]);

        $response = $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->publicCheckoutPayload($plan, [
                'first_name' => 'Jordan',
                'last_name' => 'HTTP',
                'email' => 'jordan-http@example.test',
            ])
        );

        $response->assertRedirect('https://pay-sandbox.gocardless.com/flow/http-fallback-1');

        $this->assertDatabaseHas('billing_intents', [
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'provider_billing_request_id' => 'BRQ_HTTP_FALLBACK_1',
            'provider_flow_id' => 'BRF_HTTP_FALLBACK_1',
        ]);

        Http::assertSent(function (HttpRequest $request): bool {
            return str_contains($request->url(), 'api-sandbox.gocardless.com/billing_requests')
                && $request->hasHeader('Authorization')
                && $request->hasHeader('GoCardless-Version');
        });
    }

    public function test_kiosk_handoff_one_off_gocardless_checkout_sends_instant_bank_pay_payload_without_mandate_request(): void
    {
        config()->set('services.gocardless.force_http_client', true);

        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Single Session',
            'price' => 18.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);

        $handoffToken = 'handoff-ibp-oneoff-' . strtolower(fake()->unique()->bothify('??##??'));
        Cache::put('kiosk:gocardless_handoff:' . $handoffToken, [
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'name' => 'Jordan Rivers',
            'first_name' => 'Jordan',
            'last_name' => 'Rivers',
            'email' => 'handoff-ibp-oneoff@example.test',
            'phone' => '+447700900111',
            'date_of_birth' => '1993-09-15',
            'address_line_1' => '1 High Street',
            'city' => 'London',
            'postcode' => 'SW1A 1AA',
            'country' => 'United Kingdom',
            'emergency_contact_name' => 'Alex Rivers',
            'emergency_contact_phone' => '+447700900222',
            'marketing_consent' => true,
            'waiver_accepted' => true,
            'kiosk_token' => 'kiosk-token-ibp-oneoff-1',
            'created_at' => now()->toIso8601String(),
        ], now()->addMinutes(30));

        Http::fake([
            'https://api-sandbox.gocardless.com/billing_requests' => Http::response([
                'billing_requests' => [
                    'id' => 'BRQ_HTTP_ONEOFF_1',
                ],
            ], 201),
            'https://api-sandbox.gocardless.com/billing_request_flows' => Http::response([
                'billing_request_flows' => [
                    'id' => 'BRF_HTTP_ONEOFF_1',
                    'authorisation_url' => 'https://pay-sandbox.gocardless.com/flow/http-oneoff-1',
                    'expires_at' => now()->addDays(7)->toIso8601String(),
                ],
            ], 201),
        ]);

        $response = $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->publicCheckoutPayload($plan, [
                'email' => 'handoff-ibp-oneoff@example.test',
                'handoff_token' => $handoffToken,
            ])
        );

        $response->assertRedirect('https://pay-sandbox.gocardless.com/flow/http-oneoff-1');
        $this->assertDatabaseHas('billing_intents', [
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'provider_billing_request_id' => 'BRQ_HTTP_ONEOFF_1',
            'provider_flow_id' => 'BRF_HTTP_ONEOFF_1',
        ]);

        Http::assertSent(function (HttpRequest $request): bool {
            if (!str_contains($request->url(), 'api-sandbox.gocardless.com/billing_requests')) {
                return false;
            }

            $payload = $request->data();
            $billingRequest = is_array($payload) ? (array) ($payload['billing_requests'] ?? []) : [];

            return (int) data_get($billingRequest, 'payment_request.amount', 0) === 1800
                && !array_key_exists('mandate_request', $billingRequest)
                && !array_key_exists('fallback_enabled', $billingRequest);
        });
    }

    public function test_public_checkout_shows_user_friendly_error_when_checkout_startup_fails(): void
    {
        [, $plan] = $this->createPublishedCheckoutScenario();

        $this->app->instance(GoCardlessClientFactory::class, new FakeFailingGoCardlessClientFactory);

        $response = $this->from('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id)
            ->post(
                'https://flexfitness.gyms.software/memberships/checkout',
                $this->publicCheckoutPayload($plan, [
                    'first_name' => 'Jordan',
                    'last_name' => 'Failing',
                    'email' => 'jordan-failing@example.test',
                    'phone' => '+447700900111',
                ])
            );

        $response->assertRedirect('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id);
        $response->assertSessionHasErrors(['checkout']);
    }

    public function test_public_checkout_return_page_renders_success_for_a_completed_intent(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario();

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'name' => 'Jordan Rivers',
            'first_name' => 'Jordan',
            'last_name' => 'Rivers',
            'email' => 'checkout-return@example.test',
            'approved_at' => now(),
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
            'status' => 'completed',
            'amount' => 49.99,
            'currency' => 'GBP',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
            ],
            'completed_at' => now(),
        ]);

        $response = $this->get('https://flexfitness.gyms.software/memberships/checkout/return?intent=' . $intent->uuid);

        $response->assertOk();
        $response->assertSee("You're all set");
        $response->assertSee('Your membership is active');
        $response->assertSee('Jordan Rivers', false);
    }

    public function test_public_checkout_return_page_renders_pending_message_for_unconfirmed_intent(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario();

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'name' => 'Jordan Pending',
            'first_name' => 'Jordan',
            'last_name' => 'Pending',
            'email' => 'checkout-pending@example.test',
            'approved_at' => now(),
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 49.99,
            'currency' => 'GBP',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
            ],
        ]);

        $response = $this->get('https://flexfitness.gyms.software/memberships/checkout/return?intent=' . $intent->uuid);

        $response->assertOk();
        $response->assertSee('Payment pending');
        $response->assertSee('No action is needed right now');
        $response->assertDontSee('The hosted GoCardless flow has returned, but the membership is not marked complete yet.');
    }

    public function test_failed_return_page_try_again_link_keeps_retry_intent_context(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario();

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => null,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
            'status' => 'failed',
            'amount' => 49.99,
            'currency' => 'GBP',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
                'pending_member_profile' => [
                    'name' => 'Jordan Retry',
                    'first_name' => 'Jordan',
                    'last_name' => 'Retry',
                    'email' => 'retry-member@example.test',
                    'phone' => '+447700900111',
                    'date_of_birth' => '1993-09-15',
                    'emergency_contact_name' => 'Alex Retry',
                    'emergency_contact_phone' => '+447700900222',
                    'waiver_accepted' => true,
                ],
            ],
            'failed_at' => now(),
        ]);

        $response = $this->get('https://flexfitness.gyms.software/memberships/checkout/return?intent=' . $intent->uuid);

        $response->assertOk();
        $response->assertSee('Try checkout again');
        $response->assertSee('retry_intent=' . $intent->uuid, false);
        $response->assertSee('plan=' . $plan->id, false);
    }

    public function test_checkout_page_prefills_profile_from_retry_intent(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario();

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => null,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
            'status' => 'failed',
            'amount' => 49.99,
            'currency' => 'GBP',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
                'payment_method' => 'direct_debit',
                'pending_member_profile' => [
                    'name' => 'Jordan Retry',
                    'first_name' => 'Jordan',
                    'last_name' => 'Retry',
                    'email' => 'retry-member@example.test',
                    'phone' => '+447700900111',
                    'date_of_birth' => '1993-09-15',
                    'address_line_1' => '1 Retry Lane',
                    'city' => 'London',
                    'postcode' => 'SW1A 1AA',
                    'country' => 'United Kingdom',
                    'emergency_contact_name' => 'Alex Retry',
                    'emergency_contact_phone' => '+447700900222',
                    'waiver_accepted' => true,
                    'marketing_consent' => true,
                ],
            ],
            'failed_at' => now(),
        ]);

        $response = $this->get('https://flexfitness.gyms.software/memberships/checkout?retry_intent=' . $intent->uuid);

        $response->assertOk();
        $response->assertSee('id="plan_id" value="' . $plan->id . '"', false);
        $response->assertSee('name="first_name" value="Jordan"', false);
        $response->assertSee('name="last_name" value="Retry"', false);
        $response->assertSee('name="email" value="retry-member@example.test"', false);
        $response->assertSee('name="phone" value="+447700900111"', false);
    }

    public function test_successful_return_creates_an_active_membership_only_after_completion(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'newmember@example.test',
            'approved_at' => now(),
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 49.99,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_PUBLIC_RETURN_1',
            'provider_flow_id' => 'BRF_PUBLIC_RETURN_1',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
            ],
        ]);

        $this->assertDatabaseMissing('memberships', [
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new FakePublicWebsiteReturnClientFactory);

        $response = $this->get('https://flexfitness.gyms.software/billing/gocardless/return?intent=' . $intent->uuid);

        $response->assertRedirect('/memberships/checkout/return?intent=' . $intent->uuid);
        $this->assertDatabaseHas('memberships', [
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
        ]);
    }

    public function test_non_recurring_public_purchase_does_not_create_a_subscription(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'price' => 18.00,
            'billing_period' => 'per_session',
            'auto_renew' => false,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'dropin@example.test',
            'approved_at' => now(),
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 18.00,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_PUBLIC_RETURN_2',
            'provider_flow_id' => 'BRF_PUBLIC_RETURN_2',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
            ],
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new FakePublicWebsiteReturnClientFactory);

        $this->get('https://flexfitness.gyms.software/billing/gocardless/return?intent=' . $intent->uuid)
            ->assertRedirect('/memberships/checkout/return?intent=' . $intent->uuid);

        $membership = Membership::query()
            ->where('gym_id', $gym->id)
            ->where('user_id', $member->id)
            ->where('membership_plan_id', $plan->id)
            ->first();

        $this->assertNotNull($membership);
        $this->assertNull($membership->gocardless_subscription_id);
        $this->assertFalse((bool) $membership?->auto_renew);
    }

    public function test_single_session_plan_never_creates_recurring_subscription_even_when_auto_renew_flag_is_true(): void
    {
        [$gym, $plan] = $this->createPublishedCheckoutScenario([
            'name' => 'Single Session',
            'price' => 20.00,
            'billing_period' => 'per_session',
            'auto_renew' => true,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'single-session-recurring-check@example.test',
            'approved_at' => now(),
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
            'status' => 'pending',
            'amount' => 20.00,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_PUBLIC_RETURN_3',
            'provider_flow_id' => 'BRF_PUBLIC_RETURN_3',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'public_website',
            ],
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new FakePublicWebsiteReturnClientFactory);

        $this->get('https://flexfitness.gyms.software/billing/gocardless/return?intent=' . $intent->uuid)
            ->assertRedirect('/memberships/checkout/return?intent=' . $intent->uuid);

        $membership = Membership::query()
            ->where('gym_id', $gym->id)
            ->where('user_id', $member->id)
            ->where('membership_plan_id', $plan->id)
            ->first();

        $this->assertNotNull($membership);
        $this->assertNull($membership->gocardless_subscription_id);
        $this->assertFalse((bool) $membership?->auto_renew);
    }

    /**
     * @param array<string, mixed> $planOverrides
     * @return array{0: Gym, 1: MembershipPlan}
     */
    private function createPublishedCheckoutScenario(array $planOverrides = [], bool $connectGoCardless = true): array
    {
        $package = GymPackage::query()->create([
            'code' => 'website-checkout-' . strtolower(fake()->unique()->bothify('????##')),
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
        $catalog
            ->shouldReceive('findPackageById')
            ->zeroOrMoreTimes()
            ->with($package->id)
            ->andReturn($package);
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'is_active' => true,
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
            ],
        ]);

        if ($connectGoCardless) {
            GymPaymentConnection::query()->create([
                'gym_id' => $gym->id,
                'provider' => 'gocardless',
                'environment' => 'sandbox',
                'status' => 'connected',
                'access_token' => 'connected_token',
                'provider_creditor_id' => 'CR_TEST_1',
                'metadata' => [
                    'creditor_verification_status' => 'successful',
                    'creditor_custom_payment_pages_enabled' => true,
                    'creditor_scheme_identifier_total' => 1,
                    'creditor_active_scheme_identifier_count' => 1,
                ],
                'connected_at' => now(),
                'last_verified_at' => now(),
            ]);
        }

        $plan = MembershipPlan::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'name' => 'Unlimited',
            'description' => 'Unlimited access with recurring monthly billing.',
            'price' => 49.99,
            'billing_period' => 'monthly',
            'auto_renew' => true,
            'is_visible' => true,
            'is_active' => true,
        ], $planOverrides));

        return [$gym, $plan];
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function attachStripeConnection(
        Gym $gym,
        string $providerAccountId,
        array $metadata = [],
        ?string $accessToken = null
    ): GymPaymentConnection
    {
        $defaults = [
            'details_submitted' => true,
            'charges_enabled' => true,
            'payouts_enabled' => true,
            'requirements' => [
                'currently_due' => [],
                'disabled_reason' => null,
            ],
        ];

        // Public checkout re-verifies the Connect account with Stripe on every POST
        // (WebsiteMembershipCheckoutController::resolveStripeCheckoutCredentials).
        // Without this stub the suite calls api.stripe.com for real, Stripe answers
        // 401 to the fixture keys, and the connection is stamped access_revoked.
        $account = [
            'id' => $providerAccountId,
            'details_submitted' => true,
            'charges_enabled' => true,
            'payouts_enabled' => true,
            'requirements' => [
                'currently_due' => [],
                'disabled_reason' => null,
            ],
        ];

        Http::fake([
            'https://api.stripe.com/v1/accounts/*' => Http::response($account, 200),
            'https://api.stripe.com/v1/account' => Http::response($account, 200),
        ]);

        return GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => $providerAccountId,
            'access_token' => $accessToken ?? ('stripe_access_token_' . strtolower(fake()->bothify('??##??'))),
            'metadata' => array_replace_recursive($defaults, $metadata),
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function publicCheckoutPayload(MembershipPlan $plan, array $overrides = []): array
    {
        return array_merge([
            'plan_id' => $plan->id,
            'payment_method' => 'direct_debit',
            'first_name' => 'Jordan',
            'last_name' => 'Rivers',
            'name' => 'Jordan Rivers',
            'email' => 'jordan@example.test',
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
            'marketing_consent' => true,
            'waiver_accepted' => true,
        ], $overrides);
    }
}

class FakePublicWebsiteGoCardlessClientFactory extends GoCardlessClientFactory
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
                            'id' => 'BRQ_PUBLIC_MEMBERSHIP_1',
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
                            'id' => 'BRF_PUBLIC_MEMBERSHIP_1',
                            'authorisation_url' => 'https://pay-sandbox.gocardless.com/flow/public-membership-1',
                            'expires_at' => now()->addDays(7)->toIso8601String(),
                        ];
                    }
                };
            }
        };
    }
}

class FakePublicWebsiteReturnClientFactory extends GoCardlessClientFactory
{
    public function makeForConnection(GymPaymentConnection $connection): object
    {
        return new class {
            public function billingRequests(): object
            {
                return new class {
                    public function get(string $billingRequestId): object
                    {
                        return (object) [
                            'id' => $billingRequestId,
                            'status' => 'fulfilled',
                            'links' => (object) [
                                'customer' => 'CU_PUBLIC_1',
                                'mandate' => 'MD_PUBLIC_1',
                            ],
                        ];
                    }
                };
            }

            public function subscriptions(): object
            {
                return new class {
                    public function create(array $payload): object
                    {
                        return (object) [
                            'id' => 'SB_PUBLIC_1',
                            'status' => 'active',
                            'next_payment_date' => now()->addMonth()->toDateString(),
                        ];
                    }
                };
            }
        };
    }
}

class FakeFailingGoCardlessClientFactory extends GoCardlessClientFactory
{
    public function makeForConnection(GymPaymentConnection $connection): object
    {
        throw new RuntimeException('Class GoCardlessPro\\Client not found.');
    }
}
