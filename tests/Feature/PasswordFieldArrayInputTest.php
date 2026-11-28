<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A password field sent as a list (current_password[]=x) is a wrong password,
 * not a server error. The current_password rule hands whatever it is given to
 * password_verify(), which only takes a string.
 */
class PasswordFieldArrayInputTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: string, 4: ?string}>
     */
    public static function passwordRoutes(): array
    {
        $newPassword = ['password' => 'A-new-Passw0rd!x', 'password_confirmation' => 'A-new-Passw0rd!x'];

        return [
            'profile password' => ['put', '/profile/password', ['current_password' => ['x']] + $newPassword, 'current_password', null],
            'account password' => ['put', '/password', ['current_password' => ['x']] + $newPassword, 'current_password', 'updatePassword'],
            'two-factor disable' => ['post', '/two-factor/disable', ['password' => ['x']], 'password', null],
            'two-factor recovery codes' => ['post', '/two-factor/recovery-codes', ['password' => ['x']], 'password', null],
            'confirm password' => ['post', '/confirm-password', ['password' => ['x']], 'password', null],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[Test]
    #[DataProvider('passwordRoutes')]
    public function a_password_sent_as_a_list_is_refused_like_a_wrong_password(
        string $method,
        string $uri,
        array $body,
        string $field,
        ?string $errorBag,
    ): void {
        $owner = $this->owner();
        $hashBefore = (string) $owner->getAttributes()['password'];

        $this->actingAs($owner)
            ->from('/profile')
            ->{$method}($uri, $body)
            ->assertRedirect('/profile')
            ->assertSessionHasErrors([$field], null, $errorBag ?? 'default');

        $owner->refresh();
        $this->assertSame($hashBefore, (string) $owner->getAttributes()['password']);
        $this->assertNull(session('auth.password_confirmed_at'));
    }

    private function owner(): User
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Password test package',
            'description' => 'Password test package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'password' => Hash::make('password'),
        ]);
    }
}
