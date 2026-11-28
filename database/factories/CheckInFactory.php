<?php

namespace Database\Factories;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class CheckInFactory extends Factory
{
    protected $model = CheckIn::class;

    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'gym_id' => Gym::factory(),
            'user_id' => User::factory(),
            'membership_id' => null,
            'check_in_method' => 'pin',
            'status' => 'success',
            'failure_reason' => null,
            'checked_in_at' => now(),
            'checked_out_at' => null,
            'duration_minutes' => null,
            'terminal_id' => 'TEST-TERM',
            'ip_address' => '127.0.0.1',
            'location' => 'Front Desk',
            'is_valid' => true,
            'validation_status' => 'valid',
            'validation_message' => null,
            'is_manual_override' => false,
            'override_by' => null,
            'override_reason' => null,
            'is_guest' => false,
        ];
    }
}
