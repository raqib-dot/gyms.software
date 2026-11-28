<?php

namespace Tests\Feature;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\MembershipPlan;
use App\Services\GoCardlessClientFactory;
use App\Services\GymPackageCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class KioskGoCardlessHandoffTest extends TestCase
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

    public function test_registration_terminal_can_start_a_gocardless_handoff_when_enabled(): void
    {
        [$gym, $plan, $link] = $this->createHandoffScenario();

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/register/member/payment-session',
            [
                'provider' => 'gocardless_handoff',
                'membership_plan_id' => $plan->id,
                'name' => 'Jordan Rivers',
                'email' => 'jordan@example.test',
                'phone' => '+447700900111',
                'transactional_consent' => true,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'provider' => 'gocardless_handoff',
        ]);
        $response->assertJsonPath('handoff_url', fn (mixed $value): bool => is_string($value) && str_contains($value, 'https://flexfitness.gyms.software/memberships/checkout?handoff='));
        $response->assertJsonPath('qr_svg', fn (mixed $value): bool => is_string($value) && str_contains($value, '<svg'));
        $response->assertJsonMissing(['checkout_url' => null]);

        $this->assertSame($gym->id, $gym->fresh()?->id);
    }

    public function test_handoff_checkout_page_prefills_the_member_details_on_their_phone(): void
    {
        [, $plan, $link] = $this->createHandoffScenario();

        $handoff = $this->postJson(
            '/api/kiosk/' . $link->token() . '/register/member/payment-session',
            [
                'provider' => 'gocardless_handoff',
                'membership_plan_id' => $plan->id,
                'name' => 'Jordan Rivers',
                'first_name' => 'Jordan',
                'last_name' => 'Rivers',
                'email' => 'jordan@example.test',
                'phone' => '+447700900111',
                'date_of_birth' => '1993-09-15',
                'address_line_1' => '1 High Street',
                'city' => 'London',
                'postcode' => 'SW1A 1AA',
                'country' => 'United Kingdom',
                'emergency_contact_name' => 'Alex Rivers',
                'emergency_contact_phone' => '+447700900222',
                'transactional_consent' => true,
                'marketing_consent' => true,
                'waiver_accepted' => true,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->json();

        $response = $this->get($handoff['handoff_url']);

        $response->assertOk();
        $response->assertSee('Continue your secure bank-payment setup');
        $response->assertDontSee('You started on kiosk and moved to your phone.');
        $response->assertSee('Jordan Rivers');
        $response->assertSee('jordan@example.test');
        $response->assertSee('+447700900111');
        $response->assertSee('1993-09-15');
        $response->assertSee('SW1A 1AA');
        $response->assertSee('Alex Rivers');
        $response->assertSee('+447700900222');
    }

    public function test_handoff_checkout_page_starts_from_payment_step_when_opened_on_mobile(): void
    {
        [, $plan, $link] = $this->createHandoffScenario();

        $handoff = $this->postJson(
            '/api/kiosk/' . $link->token() . '/register/member/payment-session',
            [
                'provider' => 'gocardless_handoff',
                'membership_plan_id' => $plan->id,
                'name' => 'Jordan Rivers',
                'first_name' => 'Jordan',
                'last_name' => 'Rivers',
                'email' => 'jordan@example.test',
                'phone' => '+447700900111',
                'transactional_consent' => true,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->json();

        $response = $this->get($handoff['handoff_url']);

        $response->assertOk();
        $response->assertSee('data-is-kiosk-handoff="1"', false);
        $response->assertSee("const startOnPaymentStep = form.dataset.isKioskHandoff === '1';", false);
    }

    public function test_handoff_qr_stays_on_the_subdomain_until_the_custom_domain_is_live(): void
    {
        [$gym, $plan, $link] = $this->createHandoffScenario();

        // Saved by an admin before the owner has added the DNS records.
        $gym->update(['custom_domain' => 'www.example-gym.com']);

        $startHandoff = fn () => $this->postJson(
            '/api/kiosk/' . $link->token() . '/register/member/payment-session',
            [
                'provider' => 'gocardless_handoff',
                'membership_plan_id' => $plan->id,
                'name' => 'Jordan Rivers',
                'email' => 'jordan@example.test',
                'phone' => '+447700900111',
                'transactional_consent' => true,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response = $startHandoff();
        $response->assertOk();
        $this->assertStringStartsWith(
            'https://flexfitness.gyms.software/memberships/checkout?handoff=',
            (string) $response->json('handoff_url')
        );

        Gym::query()->whereKey($gym->id)->update(['custom_domain_live_host' => 'www.example-gym.com']);

        $response = $startHandoff();
        $response->assertOk();
        $this->assertStringStartsWith(
            'https://www.example-gym.com/memberships/checkout?handoff=',
            (string) $response->json('handoff_url')
        );
    }

    public function test_handoff_is_rejected_when_gocardless_is_disabled_or_unhealthy(): void
    {
        [, $plan, $link] = $this->createHandoffScenario(connectGoCardless: false, enableGoCardless: false);

        $response = $this->postJson(
            '/api/kiosk/' . $link->token() . '/register/member/payment-session',
            [
                'provider' => 'gocardless_handoff',
                'membership_plan_id' => $plan->id,
                'name' => 'Jordan Rivers',
                'email' => 'jordan@example.test',
                'transactional_consent' => true,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(422)->assertJson([
            'success' => false,
            'message' => 'GoCardless is not available for kiosk handoff on this gym.',
        ]);
    }

    /**
     * The kiosk offers the phone handoff whenever GoCardless is working, with
     * no regard to the gym's website. The QR link used to 404 unless the
     * website was published, so the member could not join by Direct Debit.
     */
    public function test_handoff_checkout_opens_on_the_phone_when_the_gym_website_is_not_published(): void
    {
        [, $plan, $link] = $this->createHandoffScenario(websiteStatus: 'draft');

        $handoff = $this->startHandoff($link, $plan);

        $response = $this->get($handoff['handoff_url']);

        $response->assertOk();
        $response->assertSee('Continue your secure bank-payment setup');
        $response->assertSee('jordan@example.test');
        $response->assertSee('value="direct_debit"', false);
        $response->assertDontSee('Online checkout is not active yet');
    }

    public function test_handoff_checkout_starts_direct_debit_when_the_gym_website_is_not_published(): void
    {
        [$gym, $plan, $link] = $this->createHandoffScenario(websiteStatus: 'draft');
        $this->app->instance(GoCardlessClientFactory::class, new FakeKioskHandoffGoCardlessClientFactory);

        $handoff = $this->startHandoff($link, $plan);

        $response = $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->handoffCheckoutPayload($plan, (string) $handoff['handoff_token'])
        );

        $response->assertRedirect('https://pay-sandbox.gocardless.com/flow/kiosk-handoff-1');
        $this->assertDatabaseHas('billing_intents', [
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member_purchase',
        ]);
    }

    /**
     * Saving the Stripe integration writes the website's method list without
     * Direct Debit, while the kiosk handoff stays on. A handoff is a kiosk
     * sale, so it goes by the kiosk's switch and not the website's.
     */
    public function test_handoff_checkout_offers_direct_debit_when_the_website_itself_does_not(): void
    {
        [$gym, $plan, $link] = $this->createHandoffScenario(enableGoCardless: null, websiteMethods: ['stripe']);
        $this->app->instance(GoCardlessClientFactory::class, new FakeKioskHandoffGoCardlessClientFactory);

        $handoff = $this->startHandoff($link, $plan);

        $page = $this->get($handoff['handoff_url']);
        $page->assertOk();
        $page->assertSee('value="direct_debit"', false);
        $page->assertDontSee('Online checkout is not active yet');

        $response = $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->handoffCheckoutPayload($plan, (string) $handoff['handoff_token'])
        );

        $response->assertRedirect('https://pay-sandbox.gocardless.com/flow/kiosk-handoff-1');
        $this->assertDatabaseHas('billing_intents', ['gym_id' => $gym->id, 'provider' => 'gocardless']);

        // A visitor without a handoff still gets only what the website offers.
        $this->get('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id)
            ->assertOk()
            ->assertDontSee('value="direct_debit"', false);
        $this->from('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id)
            ->post(
                'https://flexfitness.gyms.software/memberships/checkout',
                $this->handoffCheckoutPayload($plan, '')
            )
            ->assertSessionHasErrors(['payment_method']);
    }

    public function test_an_unpublished_website_checkout_stays_closed_without_a_handoff_from_this_gym(): void
    {
        [, $plan] = $this->createHandoffScenario(websiteStatus: 'draft');

        $this->get('https://flexfitness.gyms.software/memberships/checkout?plan=' . $plan->id)->assertNotFound();
        $this->get('https://flexfitness.gyms.software/memberships/checkout?handoff=not-a-handoff')->assertNotFound();
        $this->post(
            'https://flexfitness.gyms.software/memberships/checkout',
            $this->handoffCheckoutPayload($plan, 'not-a-handoff')
        )->assertNotFound();
        $this->assertDatabaseCount('billing_intents', 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function startHandoff(KioskLink $link, MembershipPlan $plan): array
    {
        return $this->postJson(
            '/api/kiosk/' . $link->token() . '/register/member/payment-session',
            [
                'provider' => 'gocardless_handoff',
                'membership_plan_id' => $plan->id,
                'name' => 'Jordan Rivers',
                'first_name' => 'Jordan',
                'last_name' => 'Rivers',
                'email' => 'jordan@example.test',
                'phone' => '+447700900111',
                'transactional_consent' => true,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->json();
    }

    /**
     * @return array<string, mixed>
     */
    private function handoffCheckoutPayload(MembershipPlan $plan, string $handoffToken): array
    {
        return [
            'plan_id' => $plan->id,
            'handoff_token' => $handoffToken,
            'payment_method' => 'direct_debit',
            'first_name' => 'Jordan',
            'last_name' => 'Rivers',
            'name' => 'Jordan Rivers',
            'email' => 'jordan@example.test',
            'phone' => '+447700900111',
            'date_of_birth' => '1993-09-15',
            'emergency_contact_name' => 'Alex Rivers',
            'emergency_contact_phone' => '+447700900222',
            'transactional_consent' => true,
            'waiver_accepted' => true,
        ];
    }

    /**
     * @param  list<string>|null  $websiteMethods  the website's own saved method list, when it has one
     * @return array{0: Gym, 1: MembershipPlan, 2: KioskLink}
     */
    private function createHandoffScenario(
        bool $connectGoCardless = true,
        ?bool $enableGoCardless = true,
        string $websiteStatus = 'published',
        ?array $websiteMethods = null,
    ): array {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(Str::random(8)),
            'name' => 'Kiosk Website Package',
            'description' => 'Kiosk Website Package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'website_enabled' => true,
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_register_enabled' => true,
            ],
            'limits' => [
                'kiosk_register_licenses' => 1,
            ],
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
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'is_active' => true,
            'settings' => [
                'website' => [
                    'status' => $websiteStatus,
                    'template_key' => 'strength',
                    'pages' => [
                        'home' => ['enabled' => true],
                        'memberships' => ['enabled' => true],
                        'classes' => ['enabled' => true],
                        'contact' => ['enabled' => true],
                    ],
                ],
                'payments' => array_filter([
                    'providers' => $enableGoCardless === null ? null : [
                        'gocardless' => ['enabled' => $enableGoCardless],
                    ],
                    'surfaces' => $websiteMethods === null ? null : [
                        'public_website' => ['methods' => $websiteMethods],
                    ],
                ]),
            ],
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        if ($connectGoCardless) {
            GymPaymentConnection::query()->create([
                'gym_id' => $gym->id,
                'provider' => 'gocardless',
                'environment' => 'sandbox',
                'status' => 'connected',
                'access_token' => 'sandbox_token',
                'provider_creditor_id' => 'CR_TEST_1',
                'metadata' => [
                    'creditor_verification_status' => 'successful',
                ],
                'connected_at' => now(),
                'last_verified_at' => now(),
            ]);
        }

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Unlimited',
            'description' => 'Unlimited access with recurring monthly billing.',
            'price' => 49.99,
            'billing_period' => 'monthly',
            'auto_renew' => true,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => [
                'enabled' => true,
                'registration_payment_methods' => ['gocardless_handoff'],
                'registration_pay_at_reception' => true,
            ],
        ]);

        return [$gym, $plan, $link];
    }
}

class FakeKioskHandoffGoCardlessClientFactory extends GoCardlessClientFactory
{
    public function makeForConnection(GymPaymentConnection $connection): object
    {
        return new class {
            public function billingRequests(): object
            {
                return new class {
                    public function create(array $payload): object
                    {
                        return (object) ['id' => 'BRQ_KIOSK_HANDOFF_1'];
                    }
                };
            }

            public function billingRequestFlows(): object
            {
                return new class {
                    public function create(array $payload): object
                    {
                        return (object) [
                            'id' => 'BRF_KIOSK_HANDOFF_1',
                            'authorisation_url' => 'https://pay-sandbox.gocardless.com/flow/kiosk-handoff-1',
                            'expires_at' => now()->addDays(7)->toIso8601String(),
                        ];
                    }
                };
            }
        };
    }
}
