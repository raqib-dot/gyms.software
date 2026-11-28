<?php

namespace Database\Factories;

use App\Models\Gym;
use App\Models\KioskLink;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * @extends Factory<KioskLink>
 */
class KioskLinkFactory extends Factory
{
    protected $model = KioskLink::class;

    public function definition(): array
    {
        $token = Str::random(64);
        $secret = Str::random(32);

        return [
            'gym_id' => Gym::factory(),
            'type' => KioskLink::TYPE_CHECK_IN,
            'settings' => null,
            'token_hash' => hash('sha256', $token),
            'token_encrypted' => Crypt::encryptString($token),
            'token_prefix' => substr($token, 0, 12),
            'secret_hash' => hash('sha256', $secret),
            'secret_encrypted' => Crypt::encryptString($secret),
            'secret_prefix' => substr($secret, 0, 12),
            'revoked_at' => null,
            'created_by' => null,
        ];
    }

    public function revoked(): static
    {
        return $this->state(fn () => [
            'revoked_at' => now(),
        ]);
    }

    public function type(string $type): static
    {
        return $this->state(fn () => [
            'type' => $type,
        ]);
    }
}
