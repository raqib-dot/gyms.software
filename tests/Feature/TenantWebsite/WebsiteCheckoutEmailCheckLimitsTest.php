<?php

namespace Tests\Feature\TenantWebsite;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\GymPackageCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

/**
 * The checkout email check tells a visitor whether an address belongs to one
 * of the gym's members. It must not answer when online checkout is closed,
 * and a script must not be able to run a list of addresses through it.
 */
class WebsiteCheckoutEmailCheckLimitsTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://limitgym.gyms.software';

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

    public function test_email_check_does_not_answer_while_online_checkout_is_closed(): void
    {
        [$gym, $plan] = $this->createGym(checkoutOpen: false);
        User::factory()->member()->create(['gym_id' => $gym->id, 'email' => 'sarah@example.test']);

        $this->get(self::HOST.'/en/memberships/checkout')
            ->assertOk()
            ->assertSeeText('Online checkout is not active yet');

        $this->postJson(self::HOST.'/en/memberships/checkout/email-check', [
            'email' => 'sarah@example.test',
            'plan_id' => $plan->id,
        ])->assertNotFound();
    }

    public function test_email_check_is_rate_limited(): void
    {
        [$gym, $plan] = $this->createGym(checkoutOpen: true);
        User::factory()->member()->create(['gym_id' => $gym->id, 'email' => 'sarah@example.test']);

        $this->postJson(self::HOST.'/en/memberships/checkout/email-check', [
            'email' => 'sarah@example.test',
            'plan_id' => $plan->id,
        ])->assertOk()->assertJsonPath('exists', true);

        for ($attempt = 2; $attempt <= 5; $attempt++) {
            $this->postJson(self::HOST.'/en/memberships/checkout/email-check', [
                'email' => "probe{$attempt}@example.test",
                'plan_id' => $plan->id,
            ])->assertOk();
        }

        $this->postJson(self::HOST.'/en/memberships/checkout/email-check', [
            'email' => 'sarah@example.test',
            'plan_id' => $plan->id,
        ])
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonMissingPath('exists');
    }

    public function test_starting_checkout_is_rate_limited(): void
    {
        [$gym, $plan] = $this->createGym(checkoutOpen: true);
        User::factory()->member()->create(['gym_id' => $gym->id, 'email' => 'sarah@example.test']);

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->from(self::HOST.'/en/memberships/checkout')
                ->post(self::HOST.'/en/memberships/checkout', $this->checkoutPayload($plan, 'sarah@example.test'))
                ->assertSessionHasErrors('email');
        }

        $this->from(self::HOST.'/en/memberships/checkout')
            ->post(self::HOST.'/en/memberships/checkout', $this->checkoutPayload($plan, 'sarah@example.test'))
            ->assertRedirect(self::HOST.'/en/memberships/checkout')
            ->assertSessionHasErrors(['checkout' => 'Too many attempts. Please wait a few minutes and try again.'])
            ->assertSessionDoesntHaveErrors('email');
    }

    public function test_another_gym_on_the_same_network_does_not_use_up_a_gyms_hourly_starts(): void
    {
        [$gym, $plan] = $this->createGym(checkoutOpen: true);
        [$otherGym, $otherPlan] = $this->createGym(checkoutOpen: true, subdomain: 'othergym');
        User::factory()->member()->create(['gym_id' => $gym->id, 'email' => 'sarah@example.test']);
        User::factory()->member()->create(['gym_id' => $otherGym->id, 'email' => 'sarah@example.test']);

        // Sixty starts in an hour from one gym's network, spread out so the
        // per-minute limit never trips.
        for ($attempt = 1; $attempt <= 60; $attempt++) {
            if ($attempt > 1 && $attempt % 10 === 1) {
                $this->travel(61)->seconds();
            }

            $this->from(self::HOST.'/en/memberships/checkout')
                ->post(self::HOST.'/en/memberships/checkout', $this->checkoutPayload($plan, 'sarah@example.test'))
                ->assertSessionHasErrors('email');
        }
        $this->travel(61)->seconds();

        $this->from(self::HOST.'/en/memberships/checkout')
            ->post(self::HOST.'/en/memberships/checkout', $this->checkoutPayload($plan, 'sarah@example.test'))
            ->assertSessionHasErrors(['checkout' => 'Too many attempts. Please wait a few minutes and try again.']);

        // The same IP signing up at a different gym on this server is not
        // turned away because of the first gym's busy hour.
        $otherHost = 'https://othergym.gyms.software';
        $this->from($otherHost.'/en/memberships/checkout')
            ->post($otherHost.'/en/memberships/checkout', $this->checkoutPayload($otherPlan, 'sarah@example.test'))
            ->assertSessionHasErrors('email')
            ->assertSessionDoesntHaveErrors('checkout');
    }

    public function test_email_checks_spread_over_many_gyms_are_still_capped_for_one_ip(): void
    {
        $plans = [];
        foreach (['gymone', 'gymtwo', 'gymthree', 'gymfour'] as $subdomain) {
            [, $plans[$subdomain]] = $this->createGym(checkoutOpen: true, subdomain: $subdomain);
        }

        // Twenty checks at each of three gyms uses up every gym's own hourly
        // allowance and the address's allowance across all gyms. The checks
        // are spread out so the per-minute limit never trips.
        $sent = 0;
        foreach (['gymone', 'gymtwo', 'gymthree'] as $subdomain) {
            for ($attempt = 1; $attempt <= 20; $attempt++) {
                if ($sent > 0 && $sent % 5 === 0) {
                    $this->travel(61)->seconds();
                }
                $sent++;

                $this->postJson("https://{$subdomain}.gyms.software/en/memberships/checkout/email-check", [
                    'email' => "probe{$sent}@example.test",
                    'plan_id' => $plans[$subdomain]->id,
                ])->assertOk();
            }
        }
        $this->travel(61)->seconds();

        // A fourth gym has its own hourly allowance untouched, but the same
        // address is refused because it has used up the cross-gym one.
        $this->postJson('https://gymfour.gyms.software/en/memberships/checkout/email-check', [
            'email' => 'probe61@example.test',
            'plan_id' => $plans['gymfour']->id,
        ])
            ->assertStatus(429)
            ->assertJsonMissingPath('exists');

        // Someone on a different network is not affected.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])
            ->postJson('https://gymfour.gyms.software/en/memberships/checkout/email-check', [
                'email' => 'probe62@example.test',
                'plan_id' => $plans['gymfour']->id,
            ])->assertOk();
    }

    public function test_starts_spread_over_many_gyms_are_capped_for_one_ip_but_a_kiosk_handoff_still_gets_through(): void
    {
        $gyms = [];
        $plans = [];
        foreach (['gymone', 'gymtwo', 'gymthree', 'gymfour', 'gymfive'] as $subdomain) {
            [$gyms[$subdomain], $plans[$subdomain]] = $this->createGym(checkoutOpen: true, subdomain: $subdomain);
            User::factory()->member()->create(['gym_id' => $gyms[$subdomain]->id, 'email' => 'sarah@example.test']);
        }

        // Fifty starts at each of four gyms stays under every gym's own hourly
        // limit of sixty, but is two hundred from one address in the hour.
        // The starts are spread out so the per-minute limit never trips.
        $sent = 0;
        foreach (['gymone', 'gymtwo', 'gymthree', 'gymfour'] as $subdomain) {
            $host = "https://{$subdomain}.gyms.software";
            for ($attempt = 1; $attempt <= 50; $attempt++) {
                if ($sent > 0 && $sent % 10 === 0) {
                    $this->travel(61)->seconds();
                }
                $sent++;

                $this->from($host.'/en/memberships/checkout')
                    ->post($host.'/en/memberships/checkout', $this->checkoutPayload($plans[$subdomain], 'sarah@example.test'))
                    ->assertSessionHasErrors('email')
                    ->assertSessionDoesntHaveErrors('checkout');
            }
        }
        $this->travel(61)->seconds();

        // A fifth gym has its own hourly allowance untouched, but the same
        // address is refused because it has used up the cross-gym one.
        $fifthHost = 'https://gymfive.gyms.software';
        $this->from($fifthHost.'/en/memberships/checkout')
            ->post($fifthHost.'/en/memberships/checkout', $this->checkoutPayload($plans['gymfive'], 'sarah@example.test'))
            ->assertSessionHasErrors(['checkout' => 'Too many attempts. Please wait a few minutes and try again.']);

        // A handoff made by that gym's own kiosk for this email and plan has
        // its own limit, so the gym's Wi-Fi being busy does not block it.
        Cache::put('kiosk:gocardless_handoff:handoff-token-555', [
            'gym_id' => $gyms['gymfive']->id,
            'membership_plan_id' => $plans['gymfive']->id,
            'email' => 'sarah@example.test',
        ], now()->addMinutes(30));

        $this->from($fifthHost.'/en/memberships/checkout')
            ->post($fifthHost.'/en/memberships/checkout', array_merge(
                $this->checkoutPayload($plans['gymfive'], 'sarah@example.test'),
                ['handoff_token' => 'handoff-token-555'],
            ))
            ->assertSessionHasErrors('email')
            ->assertSessionDoesntHaveErrors('checkout');
    }

    public function test_kiosk_handoff_start_is_not_held_back_by_other_visitors_on_the_same_network(): void
    {
        [$gym, $plan] = $this->createGym(checkoutOpen: true);
        User::factory()->member()->create(['gym_id' => $gym->id, 'email' => 'sarah@example.test']);

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->from(self::HOST.'/en/memberships/checkout')
                ->post(self::HOST.'/en/memberships/checkout', $this->checkoutPayload($plan, 'sarah@example.test'))
                ->assertSessionHasErrors('email');
        }

        // A handoff made by the gym's own kiosk for this email and plan.
        Cache::put('kiosk:gocardless_handoff:handoff-token-123', [
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'email' => 'sarah@example.test',
        ], now()->addMinutes(30));

        $handoffPayload = array_merge($this->checkoutPayload($plan, 'sarah@example.test'), [
            'handoff_token' => 'handoff-token-123',
        ]);

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->from(self::HOST.'/en/memberships/checkout')
                ->post(self::HOST.'/en/memberships/checkout', $handoffPayload)
                ->assertSessionHasErrors('email')
                ->assertSessionDoesntHaveErrors('checkout');
        }

        // The handoff has its own limit, so it cannot be replayed without end.
        $this->from(self::HOST.'/en/memberships/checkout')
            ->post(self::HOST.'/en/memberships/checkout', $handoffPayload)
            ->assertSessionHasErrors(['checkout' => 'Too many attempts. Please wait a few minutes and try again.']);

        // A token that does not match this email gets no special treatment.
        $this->from(self::HOST.'/en/memberships/checkout')
            ->post(self::HOST.'/en/memberships/checkout', array_merge($this->checkoutPayload($plan, 'probe@example.test'), [
                'handoff_token' => 'handoff-token-123',
            ]))
            ->assertSessionHasErrors(['checkout' => 'Too many attempts. Please wait a few minutes and try again.']);
    }

    public function test_limit_messages_are_in_the_language_of_the_page(): void
    {
        [$gym, $plan] = $this->createGym(checkoutOpen: true);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson(self::HOST.'/fr/memberships/checkout/email-check', [
                'email' => "probe{$attempt}@example.test",
                'plan_id' => $plan->id,
            ])->assertOk();
        }

        $this->postJson(self::HOST.'/fr/memberships/checkout/email-check', [
            'email' => 'probe6@example.test',
            'plan_id' => $plan->id,
        ])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Trop de vérifications. Veuillez patienter quelques minutes et réessayer.');
    }

    /**
     * @return array{0: Gym, 1: MembershipPlan}
     */
    private function createGym(bool $checkoutOpen, string $subdomain = 'limitgym'): array
    {
        $package = GymPackage::query()->create([
            'code' => 'website-limits-'.strtolower(fake()->unique()->bothify('????##')),
            'name' => 'Website Limits Package',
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
        // Answers for every package made here, so a test can have two gyms.
        $catalog->shouldReceive('findPackageById')->zeroOrMoreTimes()
            ->andReturnUsing(fn ($id) => GymPackage::query()->find($id));
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $settings = [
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
        ];
        if ($checkoutOpen) {
            $settings['payments'] = ['providers' => ['cash' => ['enabled' => true]]];
        }

        $gym = Gym::factory()->create([
            'name' => 'Limit Gym',
            'subdomain' => $subdomain,
            'is_active' => true,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => $settings,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Pay As You Go',
            'price' => 20,
            'billing_period' => 'per_session',
            'auto_renew' => false,
            'is_visible' => true,
            'is_active' => true,
        ]);

        return [$gym, $plan];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkoutPayload(MembershipPlan $plan, string $email): array
    {
        return [
            'plan_id' => $plan->id,
            'payment_method' => 'cash',
            'first_name' => 'Sarah',
            'last_name' => 'Jenkins',
            'email' => $email,
            'phone' => '07123456789',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'Sam Jenkins',
            'emergency_contact_phone' => '07123456780',
            'transactional_consent' => '1',
            'waiver_accepted' => '1',
        ];
    }
}
