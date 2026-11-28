<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\WebAuthnCredential;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WebAuthnCredential>
 */
class WebAuthnCredentialFactory extends Factory
{
    protected $model = WebAuthnCredential::class;

    public function definition(): array
    {
        // Stored as base64url-like string per migration comment.
        $credId = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        return [
            'user_id' => User::factory(),
            'credential_id' => $credId,
            'public_key' => 'public_key_' . Str::random(32),
            'counter' => 0,
            'transports' => ['internal'],
            'attestation_object' => null,
            'authenticator_type' => 'platform',
            'last_used_at' => null,
        ];
    }
}
