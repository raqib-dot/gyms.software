<?php

namespace Tests\Feature;

use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Services\TwoFactorAuthenticationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TwoFactorChallengeHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://gyms.software',
            'app.soft_maintenance_mode' => false,
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
        ]);

        $adminNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin Node',
            'url' => 'https://gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);
    }

    private function adminWithTwoFactor(): User
    {
        return User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'password' => bcrypt('password'),
            'two_factor_enabled' => true,
            'two_factor_secret' => 'secret',
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => json_encode(['recovery1', 'recovery2']),
        ]);
    }

    private function enterPassword(User $user): void
    {
        $this->post('https://gyms.software/admin/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect('/two-factor-challenge');
    }

    #[Test]
    public function disabled_recovery_codes_are_rejected_when_sent_in_the_code_field(): void
    {
        Setting::set('security.two_factor.recovery_codes_enabled', false, 'boolean');

        $user = $this->adminWithTwoFactor();
        $this->enterPassword($user);

        $response = $this->post('https://gyms.software/two-factor-challenge', [
            'code' => 'recovery1',
        ]);

        $response->assertRedirect('/two-factor-challenge');
        $this->assertGuest('admin');
        $this->assertContains('recovery1', json_decode($user->refresh()->two_factor_recovery_codes, true));
    }

    #[Test]
    public function authenticator_codes_still_work_when_recovery_codes_are_disabled(): void
    {
        Setting::set('security.two_factor.recovery_codes_enabled', false, 'boolean');

        $user = $this->adminWithTwoFactor();
        $this->enterPassword($user);

        $this->post('https://gyms.software/two-factor-challenge', ['code' => '123456'])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user, 'admin');
    }

    #[Test]
    public function the_challenge_page_has_a_box_that_takes_a_full_recovery_code(): void
    {
        $recoveryCode = app(TwoFactorAuthenticationService::class)->generateRecoveryCodes(1)[0];

        $user = $this->adminWithTwoFactor();
        $user->update(['two_factor_recovery_codes' => encrypt(json_encode([$recoveryCode]))]);
        $this->enterPassword($user);

        $html = $this->get('https://gyms.software/two-factor-challenge')->assertOk()->getContent();

        // The 6-digit box cannot hold a recovery code, so there has to be a second one.
        $this->assertSame(1, preg_match('/<input[^>]*name="recovery_code"[^>]*>/', $html, $match));
        $this->assertStringNotContainsString('maxlength', $match[0]);
        $this->assertStringNotContainsString('pattern', $match[0]);

        $this->post('https://gyms.software/two-factor-challenge', ['code' => '', 'recovery_code' => $recoveryCode])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user, 'admin');
    }

    #[Test]
    public function the_challenge_page_does_not_offer_recovery_codes_when_they_are_disabled(): void
    {
        Setting::set('security.two_factor.recovery_codes_enabled', false, 'boolean');

        $user = $this->adminWithTwoFactor();
        $this->enterPassword($user);

        $this->get('https://gyms.software/two-factor-challenge')
            ->assertOk()
            ->assertDontSee('name="recovery_code"', false)
            ->assertDontSee(__('auth.two_factor.recovery_hint'));
    }

    #[Test]
    public function five_wrong_codes_end_the_pending_login(): void
    {
        $user = $this->adminWithTwoFactor();
        $this->enterPassword($user);

        for ($i = 0; $i < 4; $i++) {
            $this->post('https://gyms.software/two-factor-challenge', ['code' => '000000'])
                ->assertRedirect('/two-factor-challenge');
        }

        $this->assertTrue(session()->has('2fa:user_id'));

        $this->post('https://gyms.software/two-factor-challenge', ['code' => '000000'])
            ->assertRedirect(route('admin.login'))
            ->assertSessionHasErrors('email');

        $this->assertFalse(session()->has('2fa:user_id'));

        // With the pending login gone, even a right code cannot finish sign-in.
        $this->post('https://gyms.software/two-factor-challenge', ['code' => '123456']);
        $this->assertGuest('admin');
    }

    #[Test]
    public function re_entering_the_password_does_not_reset_the_wrong_code_count(): void
    {
        $user = $this->adminWithTwoFactor();
        $this->enterPassword($user);

        for ($i = 0; $i < 5; $i++) {
            $this->post('https://gyms.software/two-factor-challenge', ['code' => '000000']);
        }

        $this->enterPassword($user);

        $this->post('https://gyms.software/two-factor-challenge', ['code' => '123456'])
            ->assertRedirect(route('admin.login'));
        $this->assertGuest('admin');
    }

    #[Test]
    public function a_right_code_after_a_few_wrong_ones_still_signs_in(): void
    {
        $user = $this->adminWithTwoFactor();
        $this->enterPassword($user);

        for ($i = 0; $i < 4; $i++) {
            $this->post('https://gyms.software/two-factor-challenge', ['code' => '000000']);
        }

        $this->post('https://gyms.software/two-factor-challenge', ['code' => '123456'])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user, 'admin');
    }

    #[Test]
    public function the_challenge_post_route_is_throttled(): void
    {
        $route = Route::getRoutes()->getByName('two-factor.verify');

        $this->assertNotNull($route);
        $this->assertNotEmpty(array_filter(
            $route->gatherMiddleware(),
            fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'throttle:'),
        ));
    }
}
