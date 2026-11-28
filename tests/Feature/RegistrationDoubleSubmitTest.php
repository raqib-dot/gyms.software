<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Double-clicking "Create account" sends the details form twice with one
 * session. It used to make two gyms and two owners on one email; sign-in
 * then found the unpaid one and asked the owner to pay again.
 */
class RegistrationDoubleSubmitTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Password123!';

    public function test_the_second_submit_signs_in_the_owner_the_first_one_made(): void
    {
        config()->set('cluster.node_role', 'admin');

        $this->submitDetails('double@example.test')->assertRedirect(route('register.packages.show'));
        $firstOwner = User::query()->where('email', 'double@example.test')->firstOrFail();

        // The second click arrives with the session as it was before the
        // first one signed the owner in.
        $this->app['session']->invalidate();
        $this->app['auth']->forgetGuards();
        $this->assertGuest();

        $this->submitDetails('double@example.test')->assertRedirect(route('register.packages.show'));

        $this->assertAuthenticatedAs($firstOwner);
        $this->assertSame(1, User::query()->where('email', 'double@example.test')->count());
        $this->assertSame(1, Gym::query()->where('email', 'double@example.test')->count());
    }

    public function test_a_known_email_with_another_password_is_still_sent_to_sign_in(): void
    {
        config()->set('cluster.node_role', 'admin');

        $gym = Gym::factory()->create(['email' => 'known@example.test']);
        User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'email' => 'known@example.test',
            'password' => Hash::make('SomethingElse123!'),
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'onboarding_checkout_completed_at' => null,
        ]);

        $this->submitDetails('known@example.test')
            ->assertRedirect(route('password.request', ['email' => 'known@example.test', 'surface' => 'gym']));

        $this->assertGuest();
        $this->assertSame(1, User::query()->where('email', 'known@example.test')->count());
    }

    public function test_a_paid_owner_on_the_email_is_never_signed_in_from_the_signup_form(): void
    {
        config()->set('cluster.node_role', 'admin');

        $gym = Gym::factory()->create(['email' => 'paid@example.test']);
        User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'email' => 'paid@example.test',
            'password' => Hash::make(self::PASSWORD),
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'onboarding_checkout_completed_at' => now(),
        ]);

        $this->submitDetails('paid@example.test')
            ->assertRedirect(route('password.request', ['email' => 'paid@example.test', 'surface' => 'gym']));

        $this->assertGuest();
    }

    public function test_the_repair_retires_only_the_unpaid_twin_of_a_double_signup(): void
    {
        $paidGym = Gym::factory()->create();
        $paid = $this->owner($paidGym, 'twin@example.test', paid: true, createdAt: now()->subDays(3));

        $twinGym = Gym::factory()->create(['stripe_subscription_id' => null, 'settings' => []]);
        $twin = $this->owner($twinGym, 'Twin@Example.test', paid: false, createdAt: now()->subDays(3)->addSeconds(2));

        // Same email a day apart: not a double-click, left alone.
        $laterGym = Gym::factory()->create(['stripe_subscription_id' => null, 'settings' => []]);
        $later = $this->owner($laterGym, 'twin@example.test', paid: false, createdAt: now()->subDays(2));

        // A twin whose gym has members was used, so it is left alone.
        $usedGym = Gym::factory()->create(['stripe_subscription_id' => null, 'settings' => []]);
        $used = $this->owner($usedGym, 'twin@example.test', paid: false, createdAt: now()->subDays(3)->addMinute());
        User::factory()->create(['gym_id' => $usedGym->id, 'role' => 'member']);

        $migration = require database_path('migrations/2026_09_27_120000_retire_unpaid_double_signup_owners.php');
        $migration->up();
        $migration->up();

        $this->assertSoftDeleted('users', ['id' => $twin->id]);
        $this->assertNotSoftDeleted('users', ['id' => $paid->id]);
        $this->assertNotSoftDeleted('users', ['id' => $later->id]);
        $this->assertNotSoftDeleted('users', ['id' => $used->id]);
    }

    private function submitDetails(string $email): \Illuminate\Testing\TestResponse
    {
        return $this->withSession([
            'registration_wizard.verified_email' => $email,
            'registration_wizard.verified_at' => now()->toIso8601String(),
            'registration_wizard.transactional_consent' => true,
        ])->post(route('register.details'), [
            'gym_name' => 'Double Click Gym',
            'first_name' => 'Owner',
            'last_name' => 'One',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ]);
    }

    private function owner(Gym $gym, string $email, bool $paid, \Illuminate\Support\Carbon $createdAt): User
    {
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'email' => $email,
            'account_status' => $paid ? User::ACCOUNT_STATUS_ONBOARDING : User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'onboarding_checkout_completed_at' => $paid ? $createdAt->copy()->addMinutes(3) : null,
        ]);

        User::query()->whereKey($owner->id)->update(['created_at' => $createdAt]);

        return $owner->fresh();
    }
}
