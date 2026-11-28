<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\User;
use App\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SignInBasicTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
        ]);
    }

    #[Test]
    public function user_can_login_with_valid_credentials()
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'signin-basic',
        ]);
        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        $response = $this->post($this->tenantUrl($gym, '/gym/login'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertRedirect(route('gym.dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function tenant_login_page_uses_public_logo_route_for_guest_branding()
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'signin-branding',
            'logo_path' => 'gyms/1/logo.png',
        ]);

        $response = $this->get($this->tenantUrl($gym, '/gym/login'));

        $response->assertOk();
        $response->assertSee(route('gyms.logo.public', $gym, false), false);
        $response->assertDontSee(route('gyms.logo', $gym, false), false);
    }

    #[Test]
    public function user_cannot_login_with_invalid_credentials()
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'signin-invalid',
        ]);
        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        $response = $this->from($this->tenantUrl($gym, '/gym/login'))->post($this->tenantUrl($gym, '/gym/login'), [
            'email' => $user->email,
            'password' => 'wrongpassword',
        ]);

        $response->assertRedirect($this->tenantUrl($gym, '/gym/login'));
        $this->assertGuest();
    }

    #[Test]
    public function user_cannot_login_with_nonexistent_email()
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'signin-missing',
        ]);

        $response = $this->from($this->tenantUrl($gym, '/gym/login'))->post($this->tenantUrl($gym, '/gym/login'), [
            'email' => 'nonexistent@example.com',
            'password' => 'password',
        ]);

        $response->assertRedirect($this->tenantUrl($gym, '/gym/login'));
        $this->assertGuest();
    }

    #[Test]
    public function login_requires_email_and_password()
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'signin-required',
        ]);

        $response = $this->from($this->tenantUrl($gym, '/gym/login'))->post($this->tenantUrl($gym, '/gym/login'), []);

        $response->assertRedirect($this->tenantUrl($gym, '/gym/login'));
        $this->assertGuest();
    }

    #[Test]
    public function authenticated_user_can_logout()
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'signin-logout',
        ]);
        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $this->actingAs($user);

        $response = $this->post($this->tenantUrl($gym, '/logout'));

        $response->assertRedirect(rtrim($this->tenantUrl($gym, '/'), '/'));
        $this->assertGuest();
    }

    #[Test]
    public function user_can_login_when_email_exists_on_multiple_accounts_if_one_password_matches()
    {
        $sharedEmail = 'shared-login@example.com';
        $gymA = Gym::factory()->create([
            'subdomain' => 'signin-shared-a',
        ]);
        $gymB = Gym::factory()->create([
            'subdomain' => 'signin-shared-b',
        ]);

        User::factory()->member()->create([
            'gym_id' => $gymA->id,
            'email' => $sharedEmail,
            'password' => bcrypt('different-password'),
        ]);

        $expectedUser = User::factory()->gymOwner()->create([
            'gym_id' => $gymB->id,
            'email' => $sharedEmail,
            'password' => bcrypt('correct-password'),
            'approved_at' => now(),
        ]);

        $response = $this->post($this->tenantUrl($gymB, '/gym/login'), [
            'email' => $sharedEmail,
            'password' => 'correct-password',
        ]);

        $response->assertRedirect(route('gym.dashboard', absolute: false));
        $this->assertAuthenticatedAs($expectedUser);
    }

    #[Test]
    public function staff_page_signs_in_the_staff_account_when_a_member_account_has_the_same_email_and_password()
    {
        $sharedEmail = 'jane-shared@example.com';
        $gymA = Gym::factory()->create([
            'subdomain' => 'signin-same-a',
        ]);
        $gymB = Gym::factory()->create([
            'subdomain' => 'signin-same-b',
        ]);

        // The member account is older, so it is the row the database returns first.
        User::factory()->member()->create([
            'gym_id' => $gymA->id,
            'email' => $sharedEmail,
            'password' => bcrypt('same-password'),
            'approved_at' => now(),
        ]);

        $coach = User::factory()->trainer()->create([
            'gym_id' => $gymB->id,
            'email' => $sharedEmail,
            'password' => bcrypt('same-password'),
            'approved_at' => now(),
        ]);

        $response = $this->post($this->tenantUrl($gymB, '/gym/login'), [
            'email' => $sharedEmail,
            'password' => 'same-password',
        ]);

        $response->assertSessionMissing('auth_notice');
        $response->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($coach, 'web');
    }

    #[Test]
    public function member_page_signs_in_the_member_account_of_the_gym_whose_site_it_is()
    {
        $sharedEmail = 'two-gyms@example.com';
        $gymA = Gym::factory()->create([
            'subdomain' => 'signin-two-a',
        ]);
        $gymB = Gym::factory()->create([
            'subdomain' => 'signin-two-b',
        ]);

        // Gym A's account is older, so it is the row the database returns first.
        User::factory()->member()->create([
            'gym_id' => $gymA->id,
            'email' => $sharedEmail,
            'password' => bcrypt('same-password'),
            'approved_at' => now(),
        ]);

        $memberB = User::factory()->member()->create([
            'gym_id' => $gymB->id,
            'email' => $sharedEmail,
            'password' => bcrypt('same-password'),
            'approved_at' => now(),
        ]);

        $this->post($this->tenantUrl($gymB, '/member/login'), [
            'email' => $sharedEmail,
            'password' => 'same-password',
        ])->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($memberB, 'member');
    }

    #[Test]
    public function member_page_still_signs_in_another_gyms_member_account_when_only_its_password_matches()
    {
        $sharedEmail = 'two-gyms-two-passwords@example.com';
        $gymA = Gym::factory()->create([
            'subdomain' => 'signin-diff-a',
        ]);
        $gymB = Gym::factory()->create([
            'subdomain' => 'signin-diff-b',
        ]);

        $memberA = User::factory()->member()->create([
            'gym_id' => $gymA->id,
            'email' => $sharedEmail,
            'password' => bcrypt('password-for-a'),
            'approved_at' => now(),
        ]);

        User::factory()->member()->create([
            'gym_id' => $gymB->id,
            'email' => $sharedEmail,
            'password' => bcrypt('password-for-b'),
            'approved_at' => now(),
        ]);

        $this->post($this->tenantUrl($gymB, '/member/login'), [
            'email' => $sharedEmail,
            'password' => 'password-for-a',
        ])->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($memberA, 'member');
    }

    private function tenantUrl(Gym $gym, string $path): string
    {
        return 'https://' . $gym->subdomain . '.gyms.software' . $path;
    }
}
