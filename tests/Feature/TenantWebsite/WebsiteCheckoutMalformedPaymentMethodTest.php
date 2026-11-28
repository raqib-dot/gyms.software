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
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The join form's availability check runs after the field rules, even when
 * they have already failed. It used to cast payment_method to a string, so a
 * post with payment_method[]=stripe crashed with a 500 instead of sending the
 * visitor back to the form with the validation error.
 *
 * The list also used to be flashed to the session with the rest of the form,
 * so the form page the visitor was sent back to crashed on it in turn.
 */
class WebsiteCheckoutMalformedPaymentMethodTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://countergym.gyms.software';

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
    public function a_payment_method_sent_as_a_list_is_refused_as_a_validation_error(): void
    {
        [$gym, $plan] = $this->createPayAtCounterGym();

        foreach ([['stripe'], ['cash', 'stripe'], ['method' => 'cash']] as $paymentMethod) {
            $response = $this
                ->from(self::HOST.'/memberships/checkout?plan='.$plan->id)
                ->post(self::HOST.'/memberships/checkout', $this->checkoutPayload($plan, $paymentMethod));

            $response->assertRedirect(self::HOST.'/memberships/checkout?plan='.$plan->id);
            $response->assertSessionHasErrors(['payment_method']);
        }

        $this->assertSame(0, Membership::query()->where('gym_id', $gym->id)->count());
        $this->assertDatabaseCount('billing_intents', 0);
    }

    #[Test]
    public function the_form_opens_again_after_a_payment_method_sent_as_a_list(): void
    {
        [, $plan] = $this->createPayAtCounterGym();

        // What they typed in the other fields is still there.
        $this->assertFormOpensAfterMalformedPost($plan, $this->checkoutPayload($plan, ['stripe']))
            ->assertSee('jordan@example.test');
    }

    #[Test]
    public function the_boutique_form_opens_again_after_a_payment_method_sent_as_a_list(): void
    {
        [, $plan] = $this->createPayAtCounterGym('boutique');

        // What they typed in the other fields is still there.
        $this->assertFormOpensAfterMalformedPost($plan, $this->checkoutPayload($plan, ['stripe']))
            ->assertSee('jordan@example.test');
    }

    #[Test]
    public function the_form_opens_again_when_every_field_is_sent_as_a_list(): void
    {
        [$gym, $plan] = $this->createPayAtCounterGym();

        $this->assertFormOpensAfterMalformedPost($plan, $this->everyFieldAsAList($plan));
        $this->assertSame(0, Membership::query()->where('gym_id', $gym->id)->count());
    }

    #[Test]
    public function the_boutique_form_opens_again_when_every_field_is_sent_as_a_list(): void
    {
        [$gym, $plan] = $this->createPayAtCounterGym('boutique');

        $this->assertFormOpensAfterMalformedPost($plan, $this->everyFieldAsAList($plan));
        $this->assertSame(0, Membership::query()->where('gym_id', $gym->id)->count());
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function everyFieldAsAList(MembershipPlan $plan): array
    {
        return array_map(
            fn (mixed $value): array => [$value],
            $this->checkoutPayload($plan, 'cash')
        );
    }

    /**
     * Post the form, then follow the redirect the way a browser does and
     * check the form page opens. Returns the form page.
     *
     * @param array<string, mixed> $payload
     */
    private function assertFormOpensAfterMalformedPost(MembershipPlan $plan, array $payload): TestResponse
    {
        $formUrl = self::HOST.'/memberships/checkout?plan='.$plan->id;

        $this->from($formUrl)
            ->post(self::HOST.'/memberships/checkout', $payload)
            ->assertRedirect($formUrl)
            ->assertSessionHasErrors(['payment_method']);

        foreach ((array) session()->getOldInput() as $field => $value) {
            $this->assertFalse(is_array($value), "A list was kept for {$field}.");
        }

        return $this->get($formUrl)
            ->assertOk()
            ->assertSee('name="payment_method"', false)
            ->assertSee($plan->name);
    }

    #[Test]
    public function a_payment_method_sent_as_text_still_goes_through(): void
    {
        [$gym, $plan] = $this->createPayAtCounterGym();

        $this->post(self::HOST.'/memberships/checkout', $this->checkoutPayload($plan, 'cash'))
            ->assertStatus(303);

        $this->assertDatabaseHas('memberships', [
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
        ]);
    }

    /**
     * A gym that takes payment at the counter only, with one monthly plan.
     *
     * @return array{0: Gym, 1: MembershipPlan}
     */
    private function createPayAtCounterGym(string $templateKey = 'strength'): array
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
                    'template_key' => $templateKey,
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

        $plan = MembershipPlan::factory()->create([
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

        return [$gym, $plan];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkoutPayload(MembershipPlan $plan, mixed $paymentMethod): array
    {
        return [
            'plan_id' => $plan->id,
            'payment_method' => $paymentMethod,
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
