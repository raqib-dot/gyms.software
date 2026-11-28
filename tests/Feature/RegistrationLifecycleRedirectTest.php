<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RegistrationLifecycleRedirectTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function active_trial_owner_visiting_registration_packages_is_redirected_to_dashboard(): void
    {
        config()->set('cluster.node_role', 'admin');

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE_TRIAL,
            'approved_at' => now(),
            'is_active' => true,
            'registration_email_otp_verified_at' => null,
            'onboarding_checkout_completed_at' => null,
        ]);

        $response = $this->actingAs($owner)->get(route('register.packages.show'));

        $response->assertRedirect(route('dashboard'));
    }

    #[Test]
    public function pre_onboarding_owner_with_completed_checkout_but_no_otp_is_redirected_to_awaiting_approval(): void
    {
        config()->set('cluster.node_role', 'admin');

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'approved_at' => null,
            'is_active' => false,
            'registration_email_otp_verified_at' => null,
            'onboarding_checkout_completed_at' => now(),
        ]);

        $response = $this->actingAs($owner)->get(route('register.packages.show'));

        $response->assertRedirect(route('register.awaiting-approval'));
    }

    #[Test]
    public function the_dashboard_does_not_send_an_owner_an_admin_made_by_hand_to_a_package_step_that_refuses_them(): void
    {
        config()->set('cluster.node_role', 'admin');

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'approved_at' => now(),
            'is_active' => true,
            'registration_email_otp_verified_at' => null,
            'onboarding_checkout_completed_at' => null,
        ]);

        // The package step is for owners who signed up themselves; it answers
        // 403 to this one, so nothing may send them there.
        $this->actingAs($owner)->get(route('register.packages.show'))->assertForbidden();

        $this->actingAs($owner)->get('/dashboard')->assertOk();
    }
}
