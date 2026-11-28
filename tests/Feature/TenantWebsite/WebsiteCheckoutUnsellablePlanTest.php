<?php

namespace Tests\Feature\TenantWebsite;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Services\GymPackageCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The website checkout only sells the plans the gym can sell online right
 * now. When a visitor asked for a plan outside that list, the checkout used
 * to pick the gym's first plan instead and say nothing, so they could sign up
 * for a plan they never chose. The memberships page also linked "Join" on
 * contract plans a gym with no card or Direct Debit provider cannot sell.
 */
class WebsiteCheckoutUnsellablePlanTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://countergym.gyms.software';

    private const NOTICE = 'That plan cannot be bought online.';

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

        Mail::fake();
        Notification::fake();
    }

    #[Test]
    public function the_memberships_page_does_not_link_a_plan_the_gym_cannot_sell_to_the_checkout(): void
    {
        [, $monthly, $contract] = $this->createPayAtCounterGym();

        $response = $this->get(self::HOST.'/memberships');

        $response->assertOk();
        // The contract is still listed with its price; it just has no Join link.
        $response->assertSee('Twelve months');
        $response->assertSee('memberships/checkout?plan='.$monthly->id, false);
        $response->assertDontSee('memberships/checkout?plan='.$contract->id, false);
    }

    #[Test]
    public function the_checkout_says_so_when_the_requested_plan_cannot_be_bought_online(): void
    {
        [$gym, $monthly, $contract] = $this->createPayAtCounterGym();

        $this->get(self::HOST.'/memberships/checkout?plan='.$contract->id)
            ->assertOk()
            ->assertSee(self::NOTICE);

        $this->get(self::HOST.'/memberships/checkout?plan='.$monthly->id)
            ->assertOk()
            ->assertDontSee(self::NOTICE);

        // No plan asked for: the first plan is picked as before, with no notice.
        $this->get(self::HOST.'/memberships/checkout')
            ->assertOk()
            ->assertDontSee(self::NOTICE);

        $settings = $gym->settings;
        data_set($settings, 'website.template_key', 'boutique');
        $gym->update(['settings' => $settings]);

        $this->get(self::HOST.'/memberships/checkout?plan='.$contract->id)
            ->assertOk()
            ->assertSee(self::NOTICE);
    }

    #[Test]
    public function starting_checkout_for_a_plan_the_gym_cannot_sell_is_refused_and_no_other_plan_is_sold(): void
    {
        [$gym, $monthly, $contract] = $this->createPayAtCounterGym();

        $response = $this
            ->from(self::HOST.'/memberships/checkout?plan='.$contract->id)
            ->post(self::HOST.'/memberships/checkout', $this->checkoutPayload($contract));

        $response->assertRedirect(self::HOST.'/memberships/checkout?plan='.$contract->id);
        $response->assertSessionHasErrors(['plan_id']);
        $this->assertSame(0, Membership::query()->where('gym_id', $gym->id)->count());
        $this->assertDatabaseCount('billing_intents', 0);

        // The plan the gym can sell still goes through.
        $this->post(self::HOST.'/memberships/checkout', $this->checkoutPayload($monthly))
            ->assertStatus(303);
        $this->assertDatabaseHas('memberships', [
            'gym_id' => $gym->id,
            'membership_plan_id' => $monthly->id,
            'status' => Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
        ]);
    }

    #[Test]
    public function starting_checkout_for_an_offer_that_ended_while_the_form_was_open_is_refused(): void
    {
        [$gym] = $this->createPayAtCounterGym();
        $offer = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Summer offer',
            'price' => 15,
            'auto_renew' => false,
            'is_visible' => true,
            'is_active' => true,
            'display_order' => 5,
            'available_until' => now()->subMinute(),
        ]);

        $response = $this
            ->from(self::HOST.'/memberships/checkout?plan='.$offer->id)
            ->post(self::HOST.'/memberships/checkout', $this->checkoutPayload($offer));

        $response->assertSessionHasErrors(['plan_id']);
        $this->assertSame(0, Membership::query()->where('gym_id', $gym->id)->count());
        $this->assertDatabaseCount('billing_intents', 0);
    }

    /**
     * A gym that takes payment at the counter only, with a monthly plan it can
     * sell and a contract left over from when it had a provider connected.
     *
     * @return array{0: Gym, 1: MembershipPlan, 2: MembershipPlan}
     */
    private function createPayAtCounterGym(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'counter-'.strtolower(fake()->unique()->bothify('????##')),
            'name' => 'Website Package',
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

        $gym = Gym::factory()->create([
            'name' => 'Counter Gym',
            'subdomain' => 'countergym',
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
                    ],
                ],
                'payments' => [
                    'providers' => [
                        'cash' => ['enabled' => true],
                    ],
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        // Listed first, so it is the plan the checkout used to fall back to.
        $monthly = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Monthly',
            'price' => 30,
            'billing_period' => 'monthly',
            'auto_renew' => false,
            'commitment_type' => MembershipPlan::COMMITMENT_ROLLING,
            'renewal_collection' => 'member_choice',
            'is_visible' => true,
            'is_active' => true,
            'display_order' => 1,
        ]);

        $contract = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Twelve months',
            'price' => 39.99,
            'billing_period' => 'monthly',
            'commitment_type' => MembershipPlan::COMMITMENT_CONTRACT,
            'minimum_contract_months' => 12,
            'is_visible' => true,
            'is_active' => true,
            'display_order' => 2,
        ]);

        return [$gym, $monthly, $contract];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkoutPayload(MembershipPlan $plan): array
    {
        return [
            'plan_id' => $plan->id,
            'payment_method' => 'cash',
            'first_name' => 'Jordan',
            'last_name' => 'Rivers',
            'name' => 'Jordan Rivers',
            'email' => 'jordan@example.test',
            'phone' => '+447700900111',
            'date_of_birth' => '1993-09-15',
            'emergency_contact_name' => 'Alex Rivers',
            'emergency_contact_phone' => '+447700900222',
            'transactional_consent' => true,
            'marketing_consent' => true,
            'waiver_accepted' => true,
        ];
    }
}
