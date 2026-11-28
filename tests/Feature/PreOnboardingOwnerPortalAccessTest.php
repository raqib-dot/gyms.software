<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A gym owner who has signed up but not paid was able to open Settings and
 * change the gym, even though the dashboard sent them back to the package
 * step. The whole staff portal now keeps them in registration.
 */
class PreOnboardingOwnerPortalAccessTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function an_unpaid_signup_is_sent_from_settings_to_the_package_step(): void
    {
        $owner = $this->preOnboardingOwner();

        $this->actingAs($owner)->get('/settings/gym')->assertRedirect(route('register.packages.show'));
        $this->actingAs($owner)->get('/settings/billing')->assertRedirect(route('register.packages.show'));
        $this->actingAs($owner)->get('/settings')->assertRedirect(route('register.packages.show'));
    }

    #[Test]
    public function an_unpaid_signup_cannot_write_gym_settings(): void
    {
        $owner = $this->preOnboardingOwner();

        $this->actingAs($owner)
            ->putJson('/settings/gym', ['name' => 'Renamed before paying'])
            ->assertForbidden();

        $this->assertDatabaseMissing('gyms', ['name' => 'Renamed before paying']);
    }

    #[Test]
    public function a_signup_that_has_paid_waits_on_the_approval_page_instead(): void
    {
        $owner = $this->preOnboardingOwner(['onboarding_checkout_completed_at' => now()]);

        $this->actingAs($owner)->get('/settings/gym')->assertRedirect(route('register.awaiting-approval'));
    }

    #[Test]
    public function the_registration_steps_themselves_still_open(): void
    {
        $owner = $this->preOnboardingOwner();

        $this->actingAs($owner)->get(route('register.packages.show'))->assertOk();
    }

    #[Test]
    public function an_active_owner_is_not_affected(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'portal-access-'.str()->lower((string) str()->uuid()),
            'name' => 'Portal Access',
            'description' => 'Active package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create(['gym_package_id' => $package->id]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($owner)->get('/settings/gym')->assertOk();
    }

    private function preOnboardingOwner(array $attributes = []): User
    {
        $gym = Gym::factory()->create([
            'gym_package_id' => null,
            'subscription_status' => 'none',
            'is_active' => false,
            'trial_ends_at' => null,
        ]);

        return User::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'registration_email_otp_verified_at' => now(),
            'onboarding_checkout_completed_at' => null,
            'is_active' => false,
            'approved_at' => null,
        ], $attributes));
    }
}
