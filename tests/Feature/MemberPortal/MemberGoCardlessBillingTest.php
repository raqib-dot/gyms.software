<?php

namespace Tests\Feature\MemberPortal;

use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\GoCardlessClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MemberGoCardlessBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'client',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.url' => 'https://gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
    }

    public function test_paid_up_member_can_start_mandate_only_switch_flow(): void
    {
        [$member, $membership] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new FakeMemberPortalGoCardlessClientFactory);

        $response = $this->actingAs($member)->post('https://flexfitness.gyms.software/member/billing/setup');

        $response->assertRedirect('https://pay-sandbox.gocardless.com/flow/member-billing-1');
        $this->assertDatabaseHas('billing_intents', [
            'membership_id' => $membership->id,
            'flow_type' => 'mandate_only',
            'provider' => 'gocardless',
        ]);
    }

    public function test_overdue_member_starts_payment_plus_mandate_flow(): void
    {
        [$member, $membership] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_EXPIRED,
            'payment_method' => 'card',
            'next_billing_date' => now()->subDay()->toDateString(),
            'end_date' => now()->subDay()->toDateString(),
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new FakeMemberPortalGoCardlessClientFactory);

        $response = $this->actingAs($member)->post('https://flexfitness.gyms.software/member/billing/setup');

        $response->assertRedirect('https://pay-sandbox.gocardless.com/flow/member-billing-1');
        $this->assertDatabaseHas('billing_intents', [
            'membership_id' => $membership->id,
            'flow_type' => 'renewal_payment_and_mandate',
            'provider' => 'gocardless',
        ]);
    }

    public function test_member_can_start_direct_debit_setup_via_http_fallback_client(): void
    {
        [$member] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);

        config()->set('services.gocardless.force_http_client', true);

        Http::fake([
            'https://api-sandbox.gocardless.com/billing_requests' => function (HttpRequest $request) {
                $payload = $request->data();

                if (!is_array($payload) || data_get($payload, 'billing_requests.mandate_request.scheme') !== 'bacs') {
                    return Http::response([
                        'error' => [
                            'message' => 'Data sent to this endpoint must be wrapped in a `billing_requests` envelope',
                        ],
                    ], 400);
                }

                return Http::response([
                    'billing_requests' => [
                        'id' => 'BRQ_MEMBER_HTTP_1',
                    ],
                ], 201);
            },
            'https://api-sandbox.gocardless.com/billing_request_flows' => Http::response([
                'billing_request_flows' => [
                    'id' => 'BRF_MEMBER_HTTP_1',
                    'authorisation_url' => 'https://pay-sandbox.gocardless.com/flow/member-http-fallback-1',
                    'expires_at' => now()->addDays(7)->toIso8601String(),
                ],
            ], 201),
        ]);

        $response = $this->actingAs($member)->post('https://flexfitness.gyms.software/member/billing/setup');

        $response->assertRedirect('https://pay-sandbox.gocardless.com/flow/member-http-fallback-1');

        Http::assertSent(function (HttpRequest $request): bool {
            return str_contains($request->url(), 'api-sandbox.gocardless.com/billing_requests')
                && data_get($request->data(), 'billing_requests.mandate_request.scheme') === 'bacs';
        });
    }

    public function test_member_can_start_plan_checkout_from_member_portal_setup_when_plan_is_selected(): void
    {
        // Pays at the gym: a membership that renews by itself (card or
        // Direct Debit) is refused a second plan here, see
        // MembershipLifecycleBillingTest.
        [$member] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'auto_renew' => false,
            'end_date' => now()->addDays(10)->toDateString(),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $member->gym_id,
            'name' => 'Student Unlimited',
            'price' => 39.99,
            'billing_period' => 'monthly',
            'auto_renew' => true,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new FakeMemberPortalGoCardlessClientFactory);

        $response = $this->actingAs($member)->post('https://flexfitness.gyms.software/member/billing/setup', [
            'plan_id' => $plan->id,
        ]);

        $response->assertRedirect('https://pay-sandbox.gocardless.com/flow/member-billing-1');
        $this->assertDatabaseHas('billing_intents', [
            'gym_id' => $member->gym_id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'member_portal_plan_purchase',
        ]);
    }

    public function test_direct_debit_member_renewing_from_the_website_is_told_their_direct_debit_is_active(): void
    {
        [$member, $membership] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'direct_debit',
            'next_billing_date' => now()->addWeek()->toDateString(),
        ]);
        $this->liveMandate($member, $membership);
        $this->app->instance(GoCardlessClientFactory::class, new FakeMemberPortalGoCardlessClientFactory);

        $message = 'Your Direct Debit is active, so there is nothing to renew. To move to a different plan, ask at reception.';

        // The website sends an existing member here with the plan they chose.
        $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/billing/setup?plan='.$membership->membership_plan_id)
            ->assertRedirect(route('member.billing', absolute: false))
            ->assertSessionHasErrors(['billing' => $message]);

        $this->actingAs($member)
            ->post('https://flexfitness.gyms.software/member/billing/setup', ['plan_id' => $membership->membership_plan_id])
            ->assertSessionHasErrors(['billing' => $message]);

        $this->assertDatabaseCount('billing_intents', 0);
    }

    public function test_member_whose_renewing_membership_staff_deleted_can_buy_a_plan_again(): void
    {
        // Deleting a membership leaves the row marked active and renewing;
        // the member keeps their account because of the older one.
        [$member, $deleted] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'auto_renew' => true,
        ]);
        Membership::factory()->create([
            'gym_id' => $member->gym_id,
            'user_id' => $member->id,
            'membership_plan_id' => $deleted->membership_plan_id,
            'status' => Membership::STATUS_EXPIRED,
            'auto_renew' => false,
            'start_date' => now()->subMonths(3)->toDateString(),
            'end_date' => now()->subMonths(2)->toDateString(),
        ]);
        $deleted->delete();

        $this->app->instance(GoCardlessClientFactory::class, new FakeMemberPortalGoCardlessClientFactory);

        $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/billing/setup?plan='.$deleted->membership_plan_id)
            ->assertOk();

        $this->actingAs($member)
            ->post('https://flexfitness.gyms.software/member/billing/setup', ['plan_id' => $deleted->membership_plan_id])
            ->assertSessionHasNoErrors()
            ->assertRedirect('https://pay-sandbox.gocardless.com/flow/member-billing-1');

        $this->assertDatabaseHas('billing_intents', [
            'user_id' => $member->id,
            'membership_plan_id' => $deleted->membership_plan_id,
            'flow_type' => 'member_portal_plan_purchase',
        ]);
    }

    public function test_direct_debit_member_managing_their_setup_on_the_day_it_collects_is_not_charged_again(): void
    {
        [$member, $membership] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'direct_debit',
            'next_billing_date' => now()->toDateString(),
        ]);
        $this->liveMandate($member, $membership);
        $this->app->instance(GoCardlessClientFactory::class, new FakeMemberPortalGoCardlessClientFactory);

        // Today's Direct Debit takes this period. Changing bank details must
        // not take it a second time.
        $this->actingAs($member)
            ->post('https://flexfitness.gyms.software/member/billing/setup')
            ->assertRedirect('https://pay-sandbox.gocardless.com/flow/member-billing-1');

        $this->assertDatabaseHas('billing_intents', [
            'membership_id' => $membership->id,
            'flow_type' => 'mandate_only',
        ]);
        $this->assertDatabaseMissing('billing_intents', [
            'membership_id' => $membership->id,
            'flow_type' => 'renewal_payment_and_mandate',
        ]);
    }

    public function test_member_billing_page_shows_next_billing_date_from_billing_profile(): void
    {
        [$member, $membership] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'direct_debit',
            'next_billing_date' => now()->addWeek()->toDateString(),
        ]);

        MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_mandate_id' => 'MD_MEMBER_1',
            'provider_subscription_id' => 'SB_MEMBER_1',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
            'next_billing_date' => '2026-04-10',
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/billing');

        $response->assertOk();
        $payload = $this->decodeBillingProps($response->getContent());
        $this->assertSame('Direct Debit', $payload['payment_method']['method']['label']);
        $this->assertSame('MD_MEMBER_1', $payload['payment_method']['method']['reference']);
        $this->assertSame('10 Apr 2026', collect($payload['stats'])->firstWhere('key', 'next')['value']);
    }

    public function test_manual_billing_members_see_switch_to_gocardless_call_to_action(): void
    {
        [$member] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'next_billing_date' => now()->addWeek()->toDateString(),
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/billing');

        $response->assertOk();
        $payload = $this->decodeBillingProps($response->getContent());
        $this->assertSame('Switch to Direct Debit', $payload['payment_method']['cta']['label']);
        $this->assertTrue($payload['payment_method']['cta']['primary']);
        $this->assertSame('/member/billing/setup', $payload['payment_method']['cta']['href']);
    }

    public function test_member_billing_hides_direct_debit_setup_when_disabled_in_normalized_payment_settings(): void
    {
        [$member] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'next_billing_date' => now()->addWeek()->toDateString(),
        ]);

        $gym = Gym::query()->findOrFail($member->gym_id);
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.gocardless.enabled', false);
        data_set($settings, 'payments.surfaces.member_portal.methods', []);
        $gym->update(['settings' => $settings]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/billing');

        $response->assertOk();
        $payload = $this->decodeBillingProps($response->getContent());
        $this->assertNull($payload['payment_method']['cta']);
        $this->assertSame([], $payload['payment_method']['available_methods']);
    }

    public function test_active_direct_debit_member_still_sees_package_details_and_manage_billing_setup_link(): void
    {
        [$member, $membership] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'direct_debit',
            'next_billing_date' => now()->addWeek()->toDateString(),
        ]);

        MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_mandate_id' => 'MD_MEMBER_1',
            'provider_subscription_id' => 'SB_MEMBER_1',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
            'next_billing_date' => now()->addWeek()->toDateString(),
            'action_required' => false,
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/billing');

        $response->assertOk();
        $payload = $this->decodeBillingProps($response->getContent());
        $this->assertSame('Unlimited', $payload['membership']['plan_name']);
        $this->assertSame('£49.99 / monthly', $payload['membership']['plan_copy']);
        $this->assertSame('Manage billing setup', $payload['payment_method']['cta']['label']);
        $this->assertSame('/member/billing/setup', $payload['payment_method']['cta']['href']);
        $this->assertTrue($payload['payment_method']['autopay']['on']);
    }

    public function test_overdue_direct_debit_member_without_subscription_is_prompted_to_pay_not_marked_healthy(): void
    {
        [$member, $membership] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'direct_debit',
            'next_billing_date' => now()->subDays(6)->toDateString(),
        ]);

        MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_mandate_id' => 'MD_MEMBER_2',
            'provider_subscription_id' => null,
            'mandate_status' => 'active',
            'subscription_status' => null,
            'next_billing_date' => now()->subDays(6)->toDateString(),
            'action_required' => false,
            'action_reason' => null,
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/billing');

        $response->assertOk();
        $payload = $this->decodeBillingProps($response->getContent());
        $this->assertSame('Make payment', $payload['payment_method']['cta']['label']);
        $this->assertTrue($payload['payment_method']['cta']['primary']);
        $this->assertSame(
            'Complete secure payment to reactivate your membership.',
            $payload['payment_method']['setup_copy']
        );
        $this->assertFalse($payload['payment_method']['autopay']['on']);
        $this->assertSame('Needs attention', collect($payload['stats'])->firstWhere('key', 'status')['value']);
    }

    public function test_member_billing_lists_enabled_member_portal_integrations(): void
    {
        [$member] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
        ]);

        $gym = Gym::query()->findOrFail($member->gym_id);
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'payments.providers.gocardless.enabled', true);
        data_set($settings, 'payments.providers.paypal.enabled', true);
        data_set($settings, 'payments.surfaces.member_portal.methods', ['gocardless', 'paypal']);
        data_set($settings, 'integrations.paypal.enabled', true);
        data_set($settings, 'integrations.paypal.client_id', 'paypal-client');
        data_set($settings, 'integrations.paypal.secret', 'paypal-secret');
        $gym->update(['settings' => $settings]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/billing');

        $response->assertOk();
        $payload = $this->decodeBillingProps($response->getContent());
        $methodKeys = array_column($payload['payment_method']['available_methods'], 'key');
        $this->assertContains('gocardless', $methodKeys);
        $this->assertContains('paypal', $methodKeys);
    }

    public function test_platform_return_route_redirects_to_custom_domain_when_present(): void
    {
        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'custom_domain' => 'members.flexfitness.com',
            // The domain has served the gym over HTTPS, so it is the main address.
            'custom_domain_live_host' => 'members.flexfitness.com',
            'is_active' => true,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 49.99,
            'auto_renew' => true,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_PENDING,
        ]);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'renewal_payment_and_mandate',
            'status' => 'pending',
            'amount' => 49.99,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_CUSTOM_DOMAIN_1',
            'provider_flow_id' => 'BRF_CUSTOM_DOMAIN_1',
            'return_host' => 'members.flexfitness.com',
            'metadata' => [
                'surface' => 'member_portal',
            ],
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/billing/gocardless/return?intent=' . $intent->uuid);

        $response->assertRedirect('https://members.flexfitness.com/billing/gocardless/return?intent=' . $intent->uuid);
    }

    /**
     * An admin saved the custom domain but the owner's DNS or certificate is
     * not ready, so the member started Direct Debit on the platform subdomain.
     * GoCardless sends them back there. The return has to finish the checkout
     * on the subdomain, not bounce them to a host that does not answer.
     */
    public function test_platform_return_route_completes_checkout_on_subdomain_while_custom_domain_is_not_live(): void
    {
        [$member, $membership] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);

        $gym = Gym::query()->findOrFail($member->gym_id);
        $gym->update(['custom_domain' => 'members.flexfitness.com']);
        $this->assertNull($gym->fresh()->custom_domain_live_host);

        $intent = BillingIntent::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'membership_plan_id' => $membership->membership_plan_id,
            'provider' => 'gocardless',
            'flow_type' => 'mandate_only',
            'status' => 'pending',
            'amount' => 0,
            'currency' => 'GBP',
            'provider_billing_request_id' => 'BRQ_PENDING_DOMAIN_1',
            'provider_flow_id' => 'BRF_PENDING_DOMAIN_1',
            'return_host' => 'flexfitness.gyms.software',
            'metadata' => [
                'surface' => 'member_portal',
            ],
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new FakeMemberPortalGoCardlessReturnClientFactory);

        $response = $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/billing/gocardless/return?intent=' . $intent->uuid . '&state=success');

        $response->assertRedirect('https://flexfitness.gyms.software/member/billing');
        $this->assertStringNotContainsString('members.flexfitness.com', (string) $response->headers->get('Location'));

        $intent->refresh();
        $this->assertSame('completed', $intent->status);
        $this->assertDatabaseHas('member_billing_profiles', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'provider_mandate_id' => 'MD_PENDING_DOMAIN_1',
        ]);
    }

    private function decodeBillingProps(string $html): array
    {
        $pattern = '/<script[^>]*\bid="member-billing-props"[^>]*>(.*?)<\/script>/s';

        $this->assertMatchesRegularExpression(
            $pattern,
            $html,
            'JSON island script tag #member-billing-props not found in response.'
        );

        preg_match($pattern, $html, $matches);

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $membershipOverrides
     * @return array{0: User, 1: Membership}
     */
    public function test_billing_setup_page_renders_the_react_shell(): void
    {
        [$member] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/billing/setup');

        $response->assertOk();
        $response->assertSee('id="member-billing-setup-root"', false);
        $response->assertSee('Switch your membership billing to GoCardless');
        $response->assertSee('/member/billing/setup', false);
    }

    public function test_billing_setup_page_shows_the_selected_plan_in_checkout_mode(): void
    {
        // Pays at the gym: a membership that renews by itself is sent back to
        // billing before the checkout is shown, see
        // test_direct_debit_member_renewing_from_the_website_is_told_their_direct_debit_is_active.
        [$member] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'auto_renew' => false,
            'end_date' => now()->addDays(10)->toDateString(),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $member->gym_id,
            'name' => 'Student Unlimited',
            'price' => 39.99,
            'billing_period' => 'monthly',
            'auto_renew' => true,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $response = $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/billing/setup?plan=' . $plan->id);

        $response->assertOk();
        $response->assertSee('id="member-billing-setup-root"', false);
        $response->assertSee('Student Unlimited');
    }

    public function test_member_at_a_gym_without_direct_debit_is_told_to_buy_the_plan_at_reception(): void
    {
        // A lapsed member the website sent here to sign in and buy a plan.
        [$member] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_EXPIRED,
            'payment_method' => 'cash',
            'auto_renew' => false,
            'end_date' => now()->subDays(10)->toDateString(),
            'next_billing_date' => null,
        ]);
        GymPaymentConnection::query()->where('gym_id', $member->gym_id)->delete();

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $member->gym_id,
            'name' => 'Student Unlimited',
            'price' => 39.99,
            'billing_period' => 'monthly',
            'is_visible' => true,
            'is_active' => true,
        ]);

        // The checkout page only leads to Direct Debit, which this gym does
        // not take, so its button could never work.
        $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/billing/setup?plan='.$plan->id)
            ->assertRedirect(route('member.billing', absolute: false))
            ->assertSessionHasErrors([
                'billing' => 'Student Unlimited cannot be bought online from your account. To buy it, ask at reception.',
            ]);

        $this->assertDatabaseCount('billing_intents', 0);
    }

    public function test_member_at_a_gym_without_direct_debit_is_not_shown_the_direct_debit_setup_page(): void
    {
        [$member] = $this->createMemberBillingScenario([
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'next_billing_date' => now()->addDays(10)->toDateString(),
        ]);
        GymPaymentConnection::query()->where('gym_id', $member->gym_id)->delete();

        $this->actingAs($member)
            ->get('https://flexfitness.gyms.software/member/billing/setup')
            ->assertRedirect(route('member.billing', absolute: false))
            ->assertSessionHasErrors(['billing' => 'Direct Debit setup is not available right now.']);
    }

    private function createMemberBillingScenario(array $membershipOverrides = []): array
    {
        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'is_active' => true,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Unlimited',
            'price' => 49.99,
            'billing_period' => 'monthly',
            'auto_renew' => true,
        ]);

        $membership = Membership::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'auto_renew' => true,
            'next_billing_date' => now()->addMonth()->toDateString(),
        ], $membershipOverrides));

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_creditor_id' => 'CR_TEST_1',
            'metadata' => [
                'creditor_verification_status' => 'successful',
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        return [$member, $membership];
    }

    private function liveMandate(User $member, Membership $membership): void
    {
        MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_MEMBER_LIVE',
            'provider_mandate_id' => 'MD_MEMBER_LIVE',
            'mandate_status' => 'active',
            'action_required' => false,
        ]);
    }
}

class FakeMemberPortalGoCardlessClientFactory extends GoCardlessClientFactory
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
                            'id' => 'BRQ_MEMBER_BILLING_1',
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
                            'id' => 'BRF_MEMBER_BILLING_1',
                            'authorisation_url' => 'https://pay-sandbox.gocardless.com/flow/member-billing-1',
                            'expires_at' => now()->addDays(7)->toIso8601String(),
                        ];
                    }
                };
            }
        };
    }
}

/**
 * GoCardless after the member finished the hosted flow: the billing request
 * is fulfilled and the mandate is waiting to be submitted.
 */
class FakeMemberPortalGoCardlessReturnClientFactory extends GoCardlessClientFactory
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
                                'customer' => 'CU_PENDING_DOMAIN_1',
                                'mandate_request_mandate' => 'MD_PENDING_DOMAIN_1',
                            ],
                        ];
                    }
                };
            }

            public function mandates(): object
            {
                return new class {
                    public function get(string $mandateId): object
                    {
                        return (object) ['id' => $mandateId, 'status' => 'pending_submission'];
                    }
                };
            }

            public function subscriptions(): object
            {
                return new class {
                    public function create(array $payload): object
                    {
                        return (object) [
                            'id' => 'SB_PENDING_DOMAIN_1',
                            'status' => 'active',
                            'next_payment_date' => now()->addMonth()->toDateString(),
                        ];
                    }
                };
            }
        };
    }
}
