<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The kiosk shows a person the packages they can actually buy.
 *
 * Registration cannot know who is standing there until they say, so the
 * screen is sent every plan tagged with who it is for and asks the question
 * on the way through. The submit is checked again on the server, because the
 * tag on its own is only a hint to the screen.
 */
class KioskGenderedPlanVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        config([
            'app.soft_maintenance_mode' => false,
            'app.url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
        ]);
    }

    #[Test]
    public function the_registration_screen_is_told_who_each_plan_is_for(): void
    {
        $gym = $this->gym();
        MembershipPlan::factory()->women()->create(['gym_id' => $gym->id, 'name' => 'Ladies Monthly', 'price' => 29]);
        MembershipPlan::factory()->men()->create(['gym_id' => $gym->id, 'name' => 'Mens Monthly', 'price' => 35]);
        $link = $this->registrationLink($gym);

        $response = $this->withHeaders(['X-Kiosk-Secret' => (string) $link->secret()])
            ->get(route('kiosk.register', ['token' => (string) $link->token()]));

        $response->assertOk();
        // Every plan goes down with its tag: the screen has no gender to
        // filter on until the person answers the question on step one.
        $response->assertSee('"audience":"women"', false);
        $response->assertSee('"audience":"men"', false);
        $response->assertSee('"audience_label":"Women only"', false);
        $response->assertSee('"audience_label":"Men only"', false);
    }

    #[Test]
    public function registering_as_a_man_on_a_womens_plan_is_refused_and_creates_nobody(): void
    {
        $gym = $this->gym();
        $women = MembershipPlan::factory()->women()->create(['gym_id' => $gym->id, 'name' => 'Ladies Monthly', 'price' => 0]);
        $link = $this->registrationLink($gym);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationPayload($women, ['gender' => 'Male', 'email' => 'refused@example.test']),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(422);
        $response->assertJsonPath('success', false);

        $this->assertDatabaseMissing('users', ['email' => 'refused@example.test']);
    }

    #[Test]
    public function registering_as_a_woman_on_a_womens_plan_records_the_answer_she_gave(): void
    {
        $gym = $this->gym();
        $women = MembershipPlan::factory()->women()->create(['gym_id' => $gym->id, 'name' => 'Ladies Monthly', 'price' => 0]);
        $link = $this->registrationLink($gym);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationPayload($women, ['gender' => 'Female', 'email' => 'accepted@example.test']),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertSuccessful();

        // The answer is kept, so the door and the renewal screen never have to
        // ask her again.
        $this->assertDatabaseHas('users', ['email' => 'accepted@example.test', 'gender' => 'Female']);
    }

    #[Test]
    public function someone_who_gives_no_gender_is_still_allowed_to_register(): void
    {
        $gym = $this->gym();
        // A gym with no gendered plans never asks the question, so the field
        // arrives empty and must not stop the sign-up.
        $anyone = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Standard', 'price' => 0]);
        $link = $this->registrationLink($gym);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/register/member',
            $this->registrationPayload($anyone, ['email' => 'noanswer@example.test']),
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertSuccessful();
        $this->assertDatabaseHas('users', ['email' => 'noanswer@example.test']);
    }

    #[Test]
    public function the_till_knows_a_customers_gender_so_it_can_narrow_the_plan_list(): void
    {
        $gym = $this->gym();
        User::factory()->member()->female()->create([
            'gym_id' => $gym->id,
            'first_name' => 'Sarah',
            'last_name' => 'Jenkins',
            'approved_at' => now(),
        ]);
        $link = KioskLink::factory()->create(['gym_id' => $gym->id, 'type' => KioskLink::TYPE_POS, 'settings' => ['enabled' => true]]);

        $response = $this->getJson(
            '/api/kiosk/'.$link->token().'/pos/search-member?q=Sarah',
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertSuccessful();
        // Without this the till's plan filter has nothing to read and quietly
        // offers staff every plan, including the ones for the other gender.
        $response->assertJsonFragment(['gender' => 'Female']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function registrationPayload(MembershipPlan $plan, array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Alex',
            'last_name' => 'Rivers',
            'email' => 'alex.'.strtolower(Str::random(6)).'@example.test',
            'phone' => '+447700900000',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'Sam Rivers',
            'emergency_contact_phone' => '+447700900001',
            'marketing_consent' => false,
            'transactional_consent' => true,
            'waiver_accepted' => true,
            'membership_plan_id' => $plan->id,
            'photo_data' => 'data:image/jpeg;base64,'.base64_encode('fake-image-bytes'),
            'pay_at_reception' => false,
        ], $overrides);
    }

    private function registrationLink(Gym $gym): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'settings' => ['enabled' => true],
        ]);
    }

    private function gym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'kiosk-gender-'.strtolower(Str::random(8)),
            'name' => 'Kiosk gender test package',
            'description' => 'Test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => true,
                'kiosk_register_enabled' => true,
                'kiosk_signin_register_enabled' => true,
                'epos' => true,
            ],
            'limits' => [
                'kiosk_register_licenses' => 1,
                'kiosk_signin_register_licenses' => 1,
            ],
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);
    }
}
