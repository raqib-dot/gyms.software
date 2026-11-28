<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $first = fake()->firstName();
        $last = fake()->lastName();

        return [
            'uuid' => (string) Str::uuid(),
            'name' => trim("{$first} {$last}"),
            'first_name' => $first,
            'last_name' => $last,
            'email' => fake()->unique()->safeEmail(),
            // Default to an adult DOB so membership-related tests don't accidentally
            // create underage members.
            'date_of_birth' => fake()->dateTimeBetween('-60 years', '-20 years')->format('Y-m-d'),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'role' => 'member',
            'is_active' => true,
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Create a software admin user.
     */
    public function softwareAdmin(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => 'software_admin',
        ]);
    }

    /**
     * Create a gym owner user.
     */
    public function gymOwner(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => 'gym_owner',
        ]);
    }

    /**
     * Create a gym manager user.
     */
    public function gymManager(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => 'gym_admin',
        ]);
    }

    /**
     * Create a front desk user.
     */
    public function frontDesk(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => 'gym_front_desk',
        ]);
    }

    /**
     * Create a trainer user.
     */
    public function trainer(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => 'gym_trainer',
        ]);
    }

    /**
     * Create a member user.
     */
    public function member(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => 'member',
        ]);
    }

    /**
     * The gym and member portal forms write gender capitalised, so fixtures
     * that need one should look like the rows the app actually creates.
     */
    public function female(): static
    {
        return $this->state(fn (array $attributes) => [
            'gender' => 'Female',
        ]);
    }

    public function male(): static
    {
        return $this->state(fn (array $attributes) => [
            'gender' => 'Male',
        ]);
    }
}
