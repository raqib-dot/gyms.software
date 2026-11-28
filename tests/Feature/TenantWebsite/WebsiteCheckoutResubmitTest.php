<?php

namespace Tests\Feature\TenantWebsite;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\GymPackageCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * What the website checkout does when its form comes back or is sent twice:
 * the plan the visitor switched to stays selected after a refusal, and a
 * second copy of a pay-at-the-counter submit lands on the same confirmation.
 */
class WebsiteCheckoutResubmitTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://resubmitgym.gyms.software';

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

    public function test_the_plan_switched_to_in_the_form_stays_selected_after_checkout_is_refused(): void
    {
        [$gym, $urlPlan] = $this->createGym();
        $switchedPlan = $this->createPlan($gym, 'Weekend Pass', 35);
        User::factory()->member()->create(['gym_id' => $gym->id, 'email' => 'sarah@example.test']);

        // Opened with one plan in the link, switched to another in the form,
        // then refused (here: the email already belongs to a member).
        $this->followingRedirects()
            ->from(self::HOST.'/en/memberships/checkout?plan='.$urlPlan->id)
            ->post(self::HOST.'/en/memberships/checkout', $this->checkoutPayload($switchedPlan, 'sarah@example.test'))
            ->assertOk()
            ->assertSee('name="plan_id" id="plan_id" value="'.$switchedPlan->id.'"', false)
            ->assertDontSee('name="plan_id" id="plan_id" value="'.$urlPlan->id.'"', false);
    }

    public function test_the_link_still_chooses_the_plan_when_nothing_was_submitted(): void
    {
        [$gym] = $this->createGym();
        $linkedPlan = $this->createPlan($gym, 'Weekend Pass', 35);

        $this->get(self::HOST.'/en/memberships/checkout?plan='.$linkedPlan->id)
            ->assertOk()
            ->assertSee('name="plan_id" id="plan_id" value="'.$linkedPlan->id.'"', false);
    }

    public function test_a_second_copy_of_a_pay_at_the_counter_submit_shows_the_same_confirmation(): void
    {
        [$gym, $plan] = $this->createGym();
        $payload = $this->checkoutPayload($plan, 'newjoiner@example.test');

        $first = $this->from(self::HOST.'/en/memberships/checkout')
            ->post(self::HOST.'/en/memberships/checkout', $payload);
        $first->assertStatus(303)->assertSessionHasNoErrors();
        $confirmationUrl = (string) $first->headers->get('Location');
        $this->assertStringContainsString('/memberships/checkout/return?intent=', $confirmationUrl);

        // The double tap: the same browser sends the same form again.
        $second = $this->withCookie((string) session()->getName(), (string) session()->getId())
            ->from(self::HOST.'/en/memberships/checkout')
            ->post(self::HOST.'/en/memberships/checkout', $payload);

        $second->assertSessionHasNoErrors();
        $second->assertRedirect($confirmationUrl);

        $member = User::query()->where('gym_id', $gym->id)->where('email', 'newjoiner@example.test')->sole();
        $this->assertSame(1, Membership::query()->where('user_id', $member->id)->count());
    }

    public function test_another_browser_using_the_same_email_is_still_told_to_sign_in(): void
    {
        [, $plan] = $this->createGym();
        $payload = $this->checkoutPayload($plan, 'newjoiner@example.test');

        $this->from(self::HOST.'/en/memberships/checkout')
            ->post(self::HOST.'/en/memberships/checkout', $payload)
            ->assertStatus(303);

        // No session cookie is sent, so this request gets a session of its own.
        $this->from(self::HOST.'/en/memberships/checkout')
            ->post(self::HOST.'/en/memberships/checkout', $payload)
            ->assertRedirect(self::HOST.'/en/memberships/checkout')
            ->assertSessionHasErrors('email');
    }

    /**
     * @return array{0: Gym, 1: MembershipPlan}
     */
    private function createGym(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'website-resubmit-'.strtolower(fake()->unique()->bothify('????##')),
            'name' => 'Website Resubmit Package',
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
            'name' => 'Resubmit Gym',
            'subdomain' => 'resubmitgym',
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
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
                'payments' => ['providers' => ['cash' => ['enabled' => true]]],
            ],
        ]);

        // Sorts first by name, so it is the plan the page falls back to.
        return [$gym, $this->createPlan($gym, 'Day Pass', 20)];
    }

    private function createPlan(Gym $gym, string $name, int $price): MembershipPlan
    {
        return MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => $name,
            'price' => $price,
            'billing_period' => 'per_session',
            'auto_renew' => false,
            'is_visible' => true,
            'is_active' => true,
            'is_featured' => false,
            'display_order' => 0,
        ]);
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
