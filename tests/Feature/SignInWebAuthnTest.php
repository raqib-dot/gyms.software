<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use App\Models\WebAuthnCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Windows Hello sign-in is switched off until it verifies signatures.
 *
 * It used to accept any assertion (the signature check was a placeholder
 * that returned true), and the options endpoint gave an enrolled user's
 * credential ids to anyone who knew their email. Together that let a
 * stranger sign in as that user with no password or two-factor code.
 */
class SignInWebAuthnTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function login_options_do_not_hand_out_anyones_credential_ids(): void
    {
        $user = $this->enrolledUser();

        $response = $this->postJson('/webauthn/login/options', ['email' => $user->email]);

        $response->assertStatus(403)
            ->assertJsonMissingPath('allowCredentials')
            ->assertJsonMissingPath('challenge');
        $this->assertStringNotContainsString('credential_id', $response->getContent());
    }

    #[Test]
    public function a_made_up_assertion_for_an_enrolled_user_does_not_sign_anyone_in(): void
    {
        $user = $this->enrolledUser();

        $this->postJson('/webauthn/login', [
            'email' => $user->email,
            'credential' => [
                'id' => 'credential_id',
                'rawId' => base64_encode('raw_id'),
                'response' => [
                    'authenticatorData' => base64_encode(str_repeat('a', 40)),
                    'clientDataJSON' => base64_encode('{"type":"webauthn.get","challenge":"x"}'),
                    'signature' => base64_encode('AA'),
                ],
            ],
        ])->assertStatus(403);

        $this->assertGuest();
    }

    #[Test]
    public function new_devices_cannot_be_enrolled_meanwhile(): void
    {
        $user = $this->enrolledUser();

        $this->actingAs($user)->getJson('/webauthn/register/options')->assertStatus(403);
        $this->actingAs($user)->postJson('/webauthn/register', ['credential' => ['id' => 'x']])->assertStatus(403);
    }

    private function enrolledUser(): User
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create(['gym_id' => $gym->id]);

        WebAuthnCredential::factory()->create([
            'user_id' => $user->id,
            'credential_id' => 'credential_id',
            'public_key' => 'public_key',
        ]);

        return $user;
    }
}
