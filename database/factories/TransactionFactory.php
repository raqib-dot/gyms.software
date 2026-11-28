<?php

namespace Database\Factories;

use App\Models\Gym;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Transaction>
 */
class TransactionFactory extends Factory
{
    protected $model = Transaction::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $subtotal = fake()->randomFloat(2, 1, 200);
        $taxAmount = 0.00;
        $discountAmount = 0.00;
        $totalAmount = $subtotal + $taxAmount - $discountAmount;

        return [
            'uuid' => (string) Str::uuid(),
            'gym_id' => Gym::factory(),
            'user_id' => null,
            'staff_id' => null,
            'membership_id' => null,
            'transaction_number' => 'TXN' . now()->format('ymdHis') . strtoupper(Str::random(6)),
            'receipt_number' => null,
            'type' => 'sale',
            'source' => 'pos',
            'subtotal' => $subtotal,
            'tax_amount' => $taxAmount,
            'discount_amount' => $discountAmount,
            'total_amount' => $totalAmount,
            'currency' => 'GBP',
            'discount_type' => null,
            'discount_value' => null,
            'discount_reason' => null,
            'discount_code' => null,
            'payment_status' => 'pending',
            'amount_paid' => 0.00,
            'amount_due' => $totalAmount,
            'change_given' => 0.00,
            'status' => 'completed',
            'completed_at' => null,
            'voided_at' => null,
            'voided_by' => null,
            'void_reason' => null,
            'original_transaction_id' => null,
            'terminal_id' => null,
            'location' => null,
            'notes' => null,
            'staff_notes' => null,
        ];
    }
}
