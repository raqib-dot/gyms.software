<?php

namespace Database\Factories;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    public function definition(): array
    {
        $amount = $this->faker->randomFloat(2, 5, 100);

        return [
            'uuid' => (string) Str::uuid(),
            'payment_reference' => 'PAY' . now()->format('ymd') . strtoupper(Str::random(8)),
            'gym_id' => Gym::factory(),
            'user_id' => User::factory(),
            'transaction_id' => null,
            'membership_id' => null,
            'payment_method' => $this->faker->randomElement(['direct_debit', 'card', 'cash']),
            'payment_provider' => $this->faker->randomElement(['gocardless', 'stripe', 'manual']),
            'provider_payment_id' => null,
            'provider_customer_id' => null,
            'provider_mandate_id' => null,
            'amount' => $amount,
            'currency' => 'GBP',
            'status' => $this->faker->randomElement(['pending', 'succeeded', 'failed']),
            'failure_reason' => null,
            'failure_code' => null,
            'scheduled_date' => now()->toDateString(),
            'processed_at' => null,
            'refunded_at' => null,
            'refund_amount' => 0,
            'refund_reason' => null,
            'metadata' => [],
            'idempotency_key' => (string) Str::uuid(),
            'retry_count' => 0,
            'next_retry_at' => null,
            'is_recurring' => false,
            'billing_period_start' => now()->startOfMonth(),
            'billing_period_end' => now()->endOfMonth(),
        ];
    }

    public function forMembership(Membership $membership): static
    {
        return $this->state([
            'gym_id' => $membership->gym_id,
            'membership_id' => $membership->id,
            'user_id' => $membership->user_id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
        ]);
    }

    public function succeeded(): static
    {
        return $this->state([
            'status' => 'succeeded',
            'processed_at' => now(),
        ]);
    }

    public function pending(): static
    {
        return $this->state([
            'status' => 'pending',
            'processed_at' => null,
        ]);
    }
}
