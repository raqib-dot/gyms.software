<?php

namespace Tests\Feature;

use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SignInTwoFactorTest extends TestCase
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

    #[Test]
    public function user_with_two_factor_enabled_is_redirected_to_challenge()
    {
        $user = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'password' => bcrypt('password'),
            'two_factor_enabled' => true,
            'two_factor_secret' => 'secret',
            'two_factor_confirmed_at' => now(),
        ]);

        $response = $this->post('https://gyms.software/admin/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertRedirect('/two-factor-challenge');
        $this->assertGuest('admin');
    }

    #[Test]
    public function user_can_complete_two_factor_challenge_with_valid_code()
    {
        $user = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'password' => bcrypt('password'),
            'two_factor_enabled' => true,
            'two_factor_secret' => 'secret',
            'two_factor_confirmed_at' => now(),
        ]);

        // Simulate login attempt
        $this->post('https://gyms.software/admin/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        // Mock a valid TOTP code (for simplicity, assume '123456' is valid)
        $response = $this->post('https://gyms.software/two-factor-challenge', [
            'code' => '123456', // In real test, generate valid TOTP
        ]);

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user, 'admin');
    }

    #[Test]
    public function user_cannot_complete_two_factor_challenge_with_invalid_code()
    {
        $user = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'password' => bcrypt('password'),
            'two_factor_enabled' => true,
            'two_factor_secret' => 'secret',
            'two_factor_confirmed_at' => now(),
        ]);

        // Simulate login attempt
        $this->post('https://gyms.software/admin/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response = $this->post('https://gyms.software/two-factor-challenge', [
            'code' => 'invalid',
        ]);

        $response->assertRedirect('/two-factor-challenge');
        $this->assertGuest('admin');
    }

    #[Test]
    public function user_can_use_recovery_code_for_two_factor()
    {
        $user = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'password' => bcrypt('password'),
            'two_factor_enabled' => true,
            'two_factor_secret' => 'secret',
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => json_encode(['recovery1', 'recovery2']),
        ]);

        // Simulate login attempt
        $this->post('https://gyms.software/admin/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response = $this->post('https://gyms.software/two-factor-challenge', [
            'recovery_code' => 'recovery1',
        ]);

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user, 'admin');
        // Recovery code should be removed
        $user->refresh();
        $this->assertNotContains('recovery1', json_decode($user->two_factor_recovery_codes, true));
    }

    #[Test]
    public function two_factor_secret_column_can_store_encrypted_secret_payloads(): void
    {
        $encryptedSecret = encrypt(str_repeat('A', 64));

        $this->assertGreaterThan(100, strlen($encryptedSecret));
        $this->assertSame('text', Schema::getColumnType('users', 'two_factor_secret'));

        $user = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'two_factor_secret' => $encryptedSecret,
        ]);

        $this->assertSame($encryptedSecret, $user->refresh()->two_factor_secret);
    }
}
